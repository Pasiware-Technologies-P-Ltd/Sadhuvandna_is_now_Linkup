import React, { useCallback, useEffect, useRef, useState } from 'react';
import {
    Modal, View, Text, TouchableOpacity, Linking, Platform, AppState
} from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import * as Application from 'expo-application';
import Constants from 'expo-constants';
import api from '../services/api';
import { useTheme } from '../context/ThemeContext';

interface UpdateInfo {
    latestVersionCode: number;
    latestVersionName: string;
    currentVersionName: string;
    forceUpdate: boolean;
    title: string;
    message: string;
    playStoreUrl: string;
    marketUrl: string;
}

const AppUpdateChecker = () => {
    const { isDarkMode, theme } = useTheme();
    const [visible, setVisible] = useState(false);
    const [updateInfo, setUpdateInfo] = useState<UpdateInfo | null>(null);
    const dismissedForSessionRef = useRef(false);

    const checkForUpdate = useCallback(async () => {
        if (Platform.OS !== 'android') return;

        try {
            const rawBuild = Application.nativeBuildVersion;
            const versionCode = Number(rawBuild || Constants.expoConfig?.android?.versionCode || 0);
            const versionName = String(
                Application.nativeApplicationVersion || Constants.expoConfig?.version || ''
            );

            const res = await api.get(
                `check_app_update.php?platform=android&version_code=${versionCode}&version_name=${encodeURIComponent(versionName)}&t=${Date.now()}`
            );

            if (res.data?.status === 'success' && res.data.update_available === true) {
                const isForce = Boolean(res.data.force_update);
                if (!isForce && dismissedForSessionRef.current) {
                    return;
                }

                setUpdateInfo({
                    latestVersionCode: Number(res.data.latest_version_code || 0),
                    latestVersionName: String(res.data.latest_version_name || ''),
                    currentVersionName: versionName,
                    forceUpdate: isForce,
                    title: String(res.data.title || 'New Update Available!'),
                    message: String(
                        res.data.message ||
                            'A new version of Linkup is available on Google Play Store. Please update now.'
                    ),
                    playStoreUrl: String(
                        res.data.play_store_url ||
                            'https://play.google.com/store/apps/details?id=com.sadhuvandna.app'
                    ),
                    marketUrl: String(
                        res.data.market_url || 'market://details?id=com.sadhuvandna.app'
                    ),
                });
                setVisible(true);
            } else {
                setVisible(false);
            }
        } catch (e) {
            // Silently ignore network errors on startup so app usability isn't blocked
        }
    }, []);

    useEffect(() => {
        const timer = setTimeout(() => {
            checkForUpdate();
        }, 600);

        const sub = AppState.addEventListener('change', (nextState) => {
            if (nextState === 'active') {
                checkForUpdate();
            }
        });

        return () => {
            clearTimeout(timer);
            sub.remove();
        };
    }, [checkForUpdate]);

    const handleUpdateNow = async () => {
        if (!updateInfo) return;
        try {
            const canOpenMarket = await Linking.canOpenURL(updateInfo.marketUrl);
            if (canOpenMarket) {
                await Linking.openURL(updateInfo.marketUrl);
            } else {
                await Linking.openURL(updateInfo.playStoreUrl);
            }
        } catch (e) {
            Linking.openURL(updateInfo.playStoreUrl).catch(() => {});
        }
    };

    const handleLater = () => {
        if (updateInfo?.forceUpdate) return;
        dismissedForSessionRef.current = true;
        setVisible(false);
    };

    if (!visible || !updateInfo) return null;

    return (
        <Modal
            visible={visible}
            transparent
            animationType="fade"
            statusBarTranslucent
            onRequestClose={() => {
                if (!updateInfo.forceUpdate) {
                    handleLater();
                }
            }}
        >
            <View
                style={{
                    flex: 1,
                    backgroundColor: 'rgba(15, 23, 42, 0.72)',
                    justifyContent: 'center',
                    alignItems: 'center',
                    padding: 24,
                }}
            >
                <View
                    style={{
                        width: '100%',
                        maxWidth: 360,
                        backgroundColor: theme.card,
                        borderRadius: 24,
                        padding: 24,
                        borderWidth: 1,
                        borderColor: theme.border,
                        alignItems: 'center',
                    }}
                >
                    <View
                        style={{
                            width: 68,
                            height: 68,
                            borderRadius: 34,
                            backgroundColor: isDarkMode ? '#1E3A8A' : '#EFF6FF',
                            alignItems: 'center',
                            justifyContent: 'center',
                            marginBottom: 16,
                        }}
                    >
                        <Ionicons name="cloud-download-outline" size={34} color="#2563EB" />
                    </View>

                    <Text
                        style={{
                            fontSize: 20,
                            fontWeight: '800',
                            color: theme.text,
                            textAlign: 'center',
                        }}
                    >
                        {updateInfo.title}
                    </Text>

                    {updateInfo.latestVersionName ? (
                        <View
                            style={{
                                marginTop: 8,
                                paddingHorizontal: 12,
                                paddingVertical: 4,
                                borderRadius: 99,
                                backgroundColor: isDarkMode ? '#0F172A' : '#F1F5F9',
                            }}
                        >
                            <Text
                                style={{
                                    fontSize: 12,
                                    fontWeight: '700',
                                    color: '#2563EB',
                                }}
                            >
                                {updateInfo.currentVersionName
                                    ? `v${updateInfo.currentVersionName}  →  v${updateInfo.latestVersionName}`
                                    : `Latest: v${updateInfo.latestVersionName}`}
                            </Text>
                        </View>
                    ) : null}

                    <Text
                        style={{
                            fontSize: 14,
                            color: theme.textMuted,
                            textAlign: 'center',
                            marginTop: 12,
                            lineHeight: 20,
                        }}
                    >
                        {updateInfo.message}
                    </Text>

                    <TouchableOpacity
                        onPress={handleUpdateNow}
                        activeOpacity={0.85}
                        style={{
                            width: '100%',
                            marginTop: 22,
                            backgroundColor: '#2563EB',
                            paddingVertical: 14,
                            borderRadius: 14,
                            flexDirection: 'row',
                            alignItems: 'center',
                            justifyContent: 'center',
                            gap: 8,
                        }}
                    >
                        <Ionicons name="logo-google-playstore" size={18} color="#FFFFFF" />
                        <Text style={{ color: '#FFFFFF', fontSize: 15, fontWeight: '800' }}>
                            Update Now on Play Store
                        </Text>
                    </TouchableOpacity>

                    {!updateInfo.forceUpdate && (
                        <TouchableOpacity
                            onPress={handleLater}
                            activeOpacity={0.7}
                            style={{
                                width: '100%',
                                marginTop: 10,
                                paddingVertical: 10,
                                alignItems: 'center',
                            }}
                        >
                            <Text style={{ color: theme.textMuted, fontSize: 13.5, fontWeight: '700' }}>
                                Later
                            </Text>
                        </TouchableOpacity>
                    )}
                </View>
            </View>
        </Modal>
    );
};

export default AppUpdateChecker;
