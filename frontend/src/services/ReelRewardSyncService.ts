import AsyncStorage from '@react-native-async-storage/async-storage';
import { DeviceEventEmitter } from 'react-native';
import api from './api';

export interface QueuedReelWatch {
    post_id: string;
    duration_ms: number;
    watched_ms: number;
    watch_date: string;
}

const PENDING_KEY_PREFIX = 'lc_pending_reels_';
const WATCHED_IDS_KEY_PREFIX = 'lc_watched_reel_ids_';
const BATCH_FLUSH_THRESHOLD = 15; // Sync once every 15 reels during long sessions, or on exit/background

const getLocalYmd = () => {
    const d = new Date();
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
};

class ReelRewardSyncService {
    private watchedIdsMemory: Record<string, Set<string>> = {};
    private flushInFlight: Record<string, Promise<any> | null> = {};

    private async getWatchedSet(userId: string): Promise<Set<string>> {
        if (this.watchedIdsMemory[userId]) {
            return this.watchedIdsMemory[userId];
        }
        try {
            const raw = await AsyncStorage.getItem(`${WATCHED_IDS_KEY_PREFIX}${userId}`);
            const parsed: string[] = raw ? JSON.parse(raw) : [];
            const set = new Set<string>(Array.isArray(parsed) ? parsed.map(String) : []);
            this.watchedIdsMemory[userId] = set;
            return set;
        } catch {
            const set = new Set<string>();
            this.watchedIdsMemory[userId] = set;
            return set;
        }
    }

    private async saveWatchedSet(userId: string, set: Set<string>) {
        try {
            // Keep most recent 500 reel IDs locally
            const arr = Array.from(set).slice(-500);
            this.watchedIdsMemory[userId] = new Set(arr);
            await AsyncStorage.setItem(`${WATCHED_IDS_KEY_PREFIX}${userId}`, JSON.stringify(arr));
        } catch { }
    }

    public async hasLocallyWatched(userId: string, postId: string): Promise<boolean> {
        if (!userId || !postId) return false;
        const set = await this.getWatchedSet(String(userId));
        return set.has(String(postId));
    }

    public async getPendingQueue(userId: string): Promise<QueuedReelWatch[]> {
        try {
            const raw = await AsyncStorage.getItem(`${PENDING_KEY_PREFIX}${userId}`);
            const list = raw ? JSON.parse(raw) : [];
            return Array.isArray(list) ? list : [];
        } catch {
            return [];
        }
    }

    /**
     * Queue a >=50% watched reel strictly in local storage (0 API calls per reel).
     * Automatically flushes in one batch only if pending queue hits BATCH_FLUSH_THRESHOLD.
     */
    public async queueWatchedReel(
        userId: string,
        postId: string,
        durationMs: number,
        watchedMs: number
    ): Promise<{ queued: boolean; pendingCount: number }> {
        const uid = String(userId);
        const pid = String(postId);
        if (!uid || !pid) return { queued: false, pendingCount: 0 };

        const watchedSet = await this.getWatchedSet(uid);
        if (watchedSet.has(pid)) {
            return { queued: false, pendingCount: (await this.getPendingQueue(uid)).length };
        }

        const queue = await this.getPendingQueue(uid);
        if (queue.some(q => String(q.post_id) === pid)) {
            return { queued: false, pendingCount: queue.length };
        }

        const item: QueuedReelWatch = {
            post_id: pid,
            duration_ms: Math.round(durationMs),
            watched_ms: Math.round(watchedMs),
            watch_date: getLocalYmd(),
        };

        const updatedQueue = [...queue, item];
        await AsyncStorage.setItem(`${PENDING_KEY_PREFIX}${uid}`, JSON.stringify(updatedQueue));

        watchedSet.add(pid);
        await this.saveWatchedSet(uid, watchedSet);

        if (updatedQueue.length >= BATCH_FLUSH_THRESHOLD) {
            this.flushPending(uid).catch(() => { });
        }

        return { queued: true, pendingCount: updatedQueue.length };
    }

    /**
     * Flush all locally accumulated reel watches in ONE single bulk API call.
     * Safe against concurrent calls (deduplicated per userId).
     */
    public async flushPending(userId: string): Promise<any> {
        const uid = String(userId);
        if (!uid) return null;

        if (this.flushInFlight[uid]) {
            return this.flushInFlight[uid];
        }

        const runFlush = async () => {
            try {
                const queue = await this.getPendingQueue(uid);
                if (queue.length === 0) {
                    return null;
                }

                const sentIds = new Set(queue.map(q => String(q.post_id)));
                const res = await api.post('track_reel_watch_batch.php', {
                    user_id: uid,
                    watches: queue,
                });

                if (res.data?.status === 'success') {
                    // Remove only flushed IDs so anything queued concurrently during upload stays safe
                    const latestQueue = await this.getPendingQueue(uid);
                    const remaining = latestQueue.filter(q => !sentIds.has(String(q.post_id)));
                    await AsyncStorage.setItem(`${PENDING_KEY_PREFIX}${uid}`, JSON.stringify(remaining));

                    DeviceEventEmitter.emit('lc_wallet_updated', res.data);
                    return res.data;
                }
                return null;
            } catch (e) {
                // Keep locally in AsyncStorage to retry on next exit/open
                return null;
            } finally {
                this.flushInFlight[uid] = null;
            }
        };

        this.flushInFlight[uid] = runFlush();
        return this.flushInFlight[uid];
    }
}

export const reelRewardSyncService = new ReelRewardSyncService();
export default reelRewardSyncService;
