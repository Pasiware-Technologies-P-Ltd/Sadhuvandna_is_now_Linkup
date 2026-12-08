import React, { useEffect, useState, useCallback } from 'react';
import {
    View, Text, TouchableOpacity, ScrollView, ActivityIndicator,
    RefreshControl, Platform, DeviceEventEmitter
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Ionicons } from '@expo/vector-icons';
import AsyncStorage from '@react-native-async-storage/async-storage';
import DateTimePicker from '@react-native-community/datetimepicker';
import { Image } from 'expo-image';
import api, { BASE_URL_ROOT, WEBSITE_URL } from '../../services/api';
import { useTheme } from '../../context/ThemeContext';
import reelRewardSyncService from '../../services/ReelRewardSyncService';

const PHOTO_URL = `${WEBSITE_URL}/uploads/photo/`;
const POST_MEDIA_PATH = `${BASE_URL_ROOT}/uploads/posts/`;

const formatDateYMD = (d: Date) => {
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
};

const formatDisplayDate = (ymd: string) => {
    try {
        const [y, m, d] = ymd.split('-').map(Number);
        const dateObj = new Date(y, m - 1, d);
        const todayYmd = formatDateYMD(new Date());
        const yest = new Date();
        yest.setDate(yest.getDate() - 1);
        const yestYmd = formatDateYMD(yest);
        if (ymd === todayYmd) return 'Today';
        if (ymd === yestYmd) return 'Yesterday';
        return dateObj.toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' });
    } catch {
        return ymd;
    }
};

const ReelsWatchHistoryScreen = ({ navigation }: any) => {
    const { isDarkMode, theme } = useTheme();
    const [userId, setUserId] = useState<string | null>(null);
    const [selectedDate, setSelectedDate] = useState<string>(formatDateYMD(new Date()));
    const [showPicker, setShowPicker] = useState(false);
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);

    const [stats, setStats] = useState({
        total_reels_watched: 0,
        today_reels_watched: 0,
        balance: '0.00',
        total_earned: '0.00',
        selected_date_count: 0,
        selected_date_coins: '0.00',
    });
    const [dailySummary, setDailySummary] = useState<any[]>([]);
    const [watchedReels, setWatchedReels] = useState<any[]>([]);

    const loadHistory = useCallback(async (uid: string, dateStr: string) => {
        try {
            await reelRewardSyncService.flushPending(String(uid));
            const res = await api.get(`get_reel_watch_history.php?user_id=${uid}&date=${dateStr}&t=${Date.now()}`);
            if (res.data?.status === 'success') {
                setStats({
                    total_reels_watched: Number(res.data.total_reels_watched || 0),
                    today_reels_watched: Number(res.data.today_reels_watched || 0),
                    balance: String(res.data.balance || '0.00'),
                    total_earned: String(res.data.total_earned || '0.00'),
                    selected_date_count: Number(res.data.selected_date_count || 0),
                    selected_date_coins: String(res.data.selected_date_coins || '0.00'),
                });
                setDailySummary(Array.isArray(res.data.daily_summary) ? res.data.daily_summary : []);
                setWatchedReels(Array.isArray(res.data.watched_reels) ? res.data.watched_reels : []);
            }
        } catch (e) {
            console.log('[ReelsWatchHistory] load error:', e);
        } finally {
            setLoading(false);
            setRefreshing(false);
        }
    }, []);

    useEffect(() => {
        AsyncStorage.getItem('user').then(u => {
            if (u) {
                const parsed = JSON.parse(u);
                setUserId(String(parsed.id));
                loadHistory(String(parsed.id), selectedDate);
            } else {
                setLoading(false);
            }
        });
    }, []);

    useEffect(() => {
        if (userId) {
            loadHistory(userId, selectedDate);
        }
    }, [userId, selectedDate, loadHistory]);

    useEffect(() => {
        const sub = DeviceEventEmitter.addListener('lc_wallet_updated', () => {
            if (userId) loadHistory(userId, selectedDate);
        });
        return () => sub.remove();
    }, [userId, selectedDate, loadHistory]);

    const handleDatePick = (_event: any, picked?: Date) => {
        if (Platform.OS !== 'ios') setShowPicker(false);
        if (picked) {
            setSelectedDate(formatDateYMD(picked));
        }
    };

    const parsedDateObj = (() => {
        const [y, m, d] = selectedDate.split('-').map(Number);
        return new Date(y, (m || 1) - 1, d || 1);
    })();

    return (
        <SafeAreaView style={{ flex: 1, backgroundColor: theme.background }}>
            {/* Header */}
            <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', padding: 16, borderBottomWidth: 1, borderBottomColor: theme.border, backgroundColor: theme.card }}>
                <View style={{ flexDirection: 'row', alignItems: 'center', gap: 12 }}>
                    <TouchableOpacity onPress={() => navigation.goBack()} style={{ padding: 4 }}>
                        <Ionicons name="arrow-back" size={24} color={theme.text} />
                    </TouchableOpacity>
                    <View>
                        <Text style={{ fontSize: 18, fontWeight: '800', color: theme.text }}>Reels Watch History</Text>
                        <Text style={{ fontSize: 11, color: theme.textMuted, fontWeight: '600' }}>Track daily watched reels & earned LC Coins</Text>
                    </View>
                </View>

                <TouchableOpacity
                    onPress={() => navigation.navigate('CoinWallet')}
                    style={{ backgroundColor: isDarkMode ? '#1E293B' : '#FFFBEB', borderWidth: 1, borderColor: '#F59E0B', paddingHorizontal: 10, paddingVertical: 6, borderRadius: 20, flexDirection: 'row', alignItems: 'center', gap: 5 }}
                >
                    <Ionicons name="wallet" size={14} color="#D97706" />
                    <Text style={{ fontSize: 12, fontWeight: '800', color: isDarkMode ? '#FCD34D' : '#92400E' }}>
                        {stats.balance} LC
                    </Text>
                </TouchableOpacity>
            </View>

            <ScrollView
                contentContainerStyle={{ padding: 16, paddingBottom: 40 }}
                refreshControl={
                    <RefreshControl
                        refreshing={refreshing}
                        onRefresh={() => {
                            if (userId) {
                                setRefreshing(true);
                                loadHistory(userId, selectedDate);
                            }
                        }}
                    />
                }
            >
                {/* Overall Stats Summary Card */}
                <View style={{
                    backgroundColor: isDarkMode ? '#1E293B' : '#EFF6FF',
                    borderRadius: 20,
                    padding: 16,
                    borderWidth: 1,
                    borderColor: isDarkMode ? '#334155' : '#DBEAFE',
                    marginBottom: 16
                }}>
                    <View style={{ flexDirection: 'row', justifyContent: 'space-between', marginBottom: 12 }}>
                        <View style={{ flex: 1 }}>
                            <Text style={{ fontSize: 11, fontWeight: '700', color: theme.textMuted, textTransform: 'uppercase' }}>Overall Reels Watched</Text>
                            <Text style={{ fontSize: 28, fontWeight: '900', color: theme.text, marginTop: 2 }}>{stats.total_reels_watched}</Text>
                        </View>
                        <View style={{ alignItems: 'flex-end' }}>
                            <Text style={{ fontSize: 11, fontWeight: '700', color: theme.textMuted, textTransform: 'uppercase' }}>Total LC Earned</Text>
                            <Text style={{ fontSize: 22, fontWeight: '900', color: '#D97706', marginTop: 2 }}>{stats.total_earned} LC</Text>
                            <Text style={{ fontSize: 11, color: theme.textMuted }}>(₹{stats.total_earned} eq.)</Text>
                        </View>
                    </View>

                    <View style={{ flexDirection: 'row', gap: 10, paddingTop: 12, borderTopWidth: 1, borderTopColor: isDarkMode ? '#334155' : '#DBEAFE' }}>
                        <View style={{ flex: 1, backgroundColor: theme.card, borderRadius: 14, padding: 12, borderWidth: 1, borderColor: theme.border }}>
                            <Text style={{ fontSize: 11, color: theme.textMuted, fontWeight: '600' }}>Today Watched</Text>
                            <Text style={{ fontSize: 18, fontWeight: '800', color: '#2563EB', marginTop: 2 }}>{stats.today_reels_watched} Reels</Text>
                        </View>
                        <View style={{ flex: 1, backgroundColor: theme.card, borderRadius: 14, padding: 12, borderWidth: 1, borderColor: theme.border }}>
                            <Text style={{ fontSize: 11, color: theme.textMuted, fontWeight: '600' }}>{formatDisplayDate(selectedDate)}</Text>
                            <Text style={{ fontSize: 18, fontWeight: '800', color: '#059669', marginTop: 2 }}>{stats.selected_date_count} Reels</Text>
                        </View>
                    </View>
                </View>

                {/* Date Picker Row */}
                <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 10 }}>
                    <Text style={{ fontSize: 14, fontWeight: '800', color: theme.text }}>Select Date Record</Text>
                    <TouchableOpacity
                        onPress={() => setShowPicker(true)}
                        style={{ flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: '#2563EB', paddingHorizontal: 12, paddingVertical: 8, borderRadius: 12 }}
                    >
                        <Ionicons name="calendar-outline" size={16} color="#FFF" />
                        <Text style={{ color: '#FFF', fontSize: 12, fontWeight: '700' }}>{selectedDate}</Text>
                    </TouchableOpacity>
                </View>

                {showPicker && (
                    <DateTimePicker
                        value={parsedDateObj}
                        mode="date"
                        display={Platform.OS === 'ios' ? 'spinner' : 'default'}
                        maximumDate={new Date()}
                        onChange={handleDatePick}
                    />
                )}

                {/* Quick Daily History Pills */}
                {dailySummary.length > 0 && (
                    <ScrollView horizontal showsHorizontalScrollIndicator={false} style={{ marginBottom: 16 }}>
                        <View style={{ flexDirection: 'row', gap: 8 }}>
                            {dailySummary.map((d) => {
                                const isActive = d.watch_date === selectedDate;
                                return (
                                    <TouchableOpacity
                                        key={d.watch_date}
                                        onPress={() => setSelectedDate(d.watch_date)}
                                        style={{
                                            paddingHorizontal: 12,
                                            paddingVertical: 8,
                                            borderRadius: 14,
                                            backgroundColor: isActive ? '#2563EB' : theme.card,
                                            borderWidth: 1,
                                            borderColor: isActive ? '#2563EB' : theme.border,
                                            alignItems: 'center'
                                        }}
                                    >
                                        <Text style={{ fontSize: 11, fontWeight: '700', color: isActive ? '#FFF' : theme.text }}>
                                            {formatDisplayDate(d.watch_date)}
                                        </Text>
                                        <Text style={{ fontSize: 10, fontWeight: '600', color: isActive ? '#DBEAFE' : theme.textMuted, marginTop: 2 }}>
                                            {d.reels_count} reels • +{d.coins_earned} LC
                                        </Text>
                                    </TouchableOpacity>
                                );
                            })}
                        </View>
                    </ScrollView>
                )}

                {/* Selected Date List Header */}
                <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 10 }}>
                    <Text style={{ fontSize: 14, fontWeight: '800', color: theme.text }}>
                        Watched on {formatDisplayDate(selectedDate)} ({stats.selected_date_count})
                    </Text>
                    <Text style={{ fontSize: 12, fontWeight: '700', color: '#D97706' }}>
                        +{stats.selected_date_coins} LC Earned
                    </Text>
                </View>

                {loading ? (
                    <ActivityIndicator size="large" color="#2563EB" style={{ marginTop: 40 }} />
                ) : watchedReels.length === 0 ? (
                    <View style={{ backgroundColor: theme.card, borderRadius: 18, padding: 28, alignItems: 'center', borderWidth: 1, borderColor: theme.border }}>
                        <Ionicons name="film-outline" size={42} color={theme.textMuted} />
                        <Text style={{ fontSize: 15, fontWeight: '700', color: theme.text, marginTop: 10 }}>No reels recorded on this date</Text>
                        <Text style={{ fontSize: 12, color: theme.textMuted, textAlign: 'center', marginTop: 4 }}>
                            Watch at least 50% of any reel in the Reels tab to earn 0.01 LC Coin per reel.
                        </Text>
                    </View>
                ) : (
                    <View style={{ gap: 10 }}>
                        {watchedReels.map((item) => {
                            const durSec = Math.max(1, Math.round(item.reel_duration_ms / 1000));
                            const watchSec = Math.round(item.watched_ms / 1000);
                            const avatarUri = item.creator_photo
                                ? (String(item.creator_photo).startsWith('http') ? item.creator_photo : `${PHOTO_URL}${item.creator_photo}`)
                                : null;
                            return (
                                <TouchableOpacity
                                    key={item.id}
                                    onPress={() => navigation.navigate('ReelsViewer', { startPostId: String(item.post_id), showBack: true })}
                                    activeOpacity={0.8}
                                    style={{
                                        backgroundColor: theme.card,
                                        borderRadius: 16,
                                        padding: 12,
                                        borderWidth: 1,
                                        borderColor: theme.border,
                                        flexDirection: 'row',
                                        alignItems: 'center',
                                        gap: 12
                                    }}
                                >
                                    {avatarUri ? (
                                        <Image source={{ uri: avatarUri }} style={{ width: 44, height: 44, borderRadius: 22, backgroundColor: '#E2E8F0' }} contentFit="cover" />
                                    ) : (
                                        <View style={{ width: 44, height: 44, borderRadius: 22, backgroundColor: '#DBEAFE', alignItems: 'center', justifyContent: 'center' }}>
                                            <Ionicons name="videocam" size={20} color="#2563EB" />
                                        </View>
                                    )}

                                    <View style={{ flex: 1 }}>
                                        <Text style={{ fontSize: 14, fontWeight: '700', color: theme.text }} numberOfLines={1}>
                                            {item.creator_name}
                                        </Text>
                                        <Text style={{ fontSize: 12, color: theme.textSecondary, marginTop: 1 }} numberOfLines={1}>
                                            {item.description}
                                        </Text>
                                        <Text style={{ fontSize: 11, color: theme.textMuted, marginTop: 3 }}>
                                            Watched {watchSec}s / {durSec}s • {item.watched_at}
                                        </Text>
                                    </View>

                                    <View style={{ alignItems: 'flex-end' }}>
                                        <View style={{ backgroundColor: isDarkMode ? '#451A03' : '#FEF3C7', paddingHorizontal: 8, paddingVertical: 4, borderRadius: 10 }}>
                                            <Text style={{ fontSize: 11, fontWeight: '800', color: isDarkMode ? '#FCD34D' : '#B45309' }}>+{item.coins_earned} LC</Text>
                                        </View>
                                    </View>
                                </TouchableOpacity>
                            );
                        })}
                    </View>
                )}
            </ScrollView>
        </SafeAreaView>
    );
};

export default ReelsWatchHistoryScreen;
