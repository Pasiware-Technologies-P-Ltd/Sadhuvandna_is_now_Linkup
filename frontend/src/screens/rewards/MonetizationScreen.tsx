import React, { useCallback, useEffect, useState } from 'react';
import {
    View, Text, TouchableOpacity, ScrollView, Switch, TextInput,
    Alert, ActivityIndicator, RefreshControl, DeviceEventEmitter
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Ionicons } from '@expo/vector-icons';
import AsyncStorage from '@react-native-async-storage/async-storage';
import api from '../../services/api';
import { useTheme } from '../../context/ThemeContext';

const MonetizationScreen = ({ navigation }: any) => {
    const { isDarkMode, theme } = useTheme();

    const [userId, setUserId] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [toggling, setToggling] = useState(false);

    const [followersCount, setFollowersCount] = useState(0);
    const [minFollowers, setMinFollowers] = useState(2000);
    const [manualEligible, setManualEligible] = useState(false);
    const [eligible, setEligible] = useState(false);
    const [isEnabled, setIsEnabled] = useState(false);
    const [ratePerView, setRatePerView] = useState(0.01);

    const [monStats, setMonStats] = useState({
        total_monetized_views: 0,
        total_all_reel_views: 0,
        reel_views_earned: 0,
        brand_promo_earned: 0,
    });
    const [wallet, setWallet] = useState({
        balance: 0,
        total_earned: 0,
        min_withdrawal: 100,
    });

    // Account Setup State (UPI & Bank)
    const [accountSetupComplete, setAccountSetupComplete] = useState(false);
    const [editingPayout, setEditingPayout] = useState(false);
    const [savingPayout, setSavingPayout] = useState(false);
    const [preferredMethod, setPreferredMethod] = useState<'upi' | 'bank'>('upi');
    const [upiId, setUpiId] = useState('');
    const [accountHolderName, setAccountHolderName] = useState('');
    const [bankAccountNumber, setBankAccountNumber] = useState('');
    const [ifscCode, setIfscCode] = useState('');

    // Income Streams Lists & Active Tab
    const [activeTab, setActiveTab] = useState<'promos' | 'views'>('promos');
    const [promotions, setPromotions] = useState<any[]>([]);
    const [reels, setReels] = useState<any[]>([]);

    // Per-promotion submission inputs
    const [proofLinks, setProofLinks] = useState<Record<number, string>>({});
    const [creatorNotes, setCreatorNotes] = useState<Record<number, string>>({});
    const [promoActionId, setPromoActionId] = useState<number | null>(null);

    const loadMonetization = useCallback(async (uid: string) => {
        try {
            const res = await api.get(`monetization_status.php?user_id=${uid}&t=${Date.now()}`);
            if (res.data?.status === 'success') {
                setFollowersCount(Number(res.data.followers_count || 0));
                setMinFollowers(Number(res.data.min_followers || 2000));
                setManualEligible(Boolean(res.data.manual_eligible));
                setEligible(Boolean(res.data.eligible));
                setRatePerView(Number(res.data.rate_per_view || 0.01));

                const mon = res.data.monetization || {};
                const enabledNow = Boolean(mon.is_enabled);
                setIsEnabled(enabledNow);
                setMonStats({
                    total_monetized_views: Number(mon.total_monetized_views || 0),
                    total_all_reel_views: Number(mon.total_all_reel_views || 0),
                    reel_views_earned: Number(mon.reel_views_earned || 0),
                    brand_promo_earned: Number(mon.brand_promo_earned || 0),
                });

                const acc = res.data.payout_account || {};
                const setupDone = Boolean(res.data.account_setup_complete);
                setAccountSetupComplete(setupDone);
                setPreferredMethod(acc.preferred_method === 'bank' ? 'bank' : 'upi');
                setUpiId(acc.upi_id || '');
                setAccountHolderName(acc.account_holder_name || '');
                setBankAccountNumber(acc.bank_account_number || '');
                setIfscCode(acc.ifsc_code || '');

                if (enabledNow && !setupDone) {
                    setEditingPayout(true);
                }

                if (res.data.wallet) {
                    setWallet({
                        balance: Number(res.data.wallet.balance || 0),
                        total_earned: Number(res.data.wallet.total_earned || 0),
                        min_withdrawal: Number(res.data.wallet.min_withdrawal || 100),
                    });
                }

                setPromotions(Array.isArray(res.data.promotions) ? res.data.promotions : []);
                setReels(Array.isArray(res.data.reels) ? res.data.reels : []);
            }
        } catch (e) {
            console.log('[Monetization] load error:', e);
        } finally {
            setLoading(false);
            setRefreshing(false);
        }
    }, []);

    useEffect(() => {
        const init = async () => {
            const u = await AsyncStorage.getItem('user');
            if (u) {
                const parsed = JSON.parse(u);
                const uid = String(parsed.id);
                setUserId(uid);
                loadMonetization(uid);
            } else {
                setLoading(false);
            }
        };
        init();
    }, [loadMonetization]);

    const onRefresh = () => {
        if (!userId) return;
        setRefreshing(true);
        loadMonetization(userId);
    };

    const handleToggleMonetization = async (nextVal: boolean) => {
        if (!userId || toggling) return;
        if (nextVal && !eligible) {
            const remaining = Math.max(0, minFollowers - followersCount);
            Alert.alert(
                '2,000 Followers Required',
                `You need at least ${minFollowers.toLocaleString()} followers to turn on profile monetization.\n\nCurrent Followers: ${followersCount.toLocaleString()}\nRemaining Needed: ${remaining.toLocaleString()}`
            );
            return;
        }

        setToggling(true);
        try {
            const res = await api.post('toggle_monetization.php', {
                user_id: Number(userId),
                enabled: nextVal,
            });
            if (res.data?.status === 'success') {
                const enabledNow = Boolean(res.data.is_enabled);
                setIsEnabled(enabledNow);
                const setupDone = Boolean(res.data.account_setup_complete);
                setAccountSetupComplete(setupDone);
                if (enabledNow && !setupDone) {
                    setEditingPayout(true);
                }
                Alert.alert('Monetization Updated', res.data.message || 'Status updated');
                loadMonetization(userId);
            } else {
                Alert.alert('Unable to Update', res.data?.message || 'Minimum 2,000 followers required.');
            }
        } catch (e) {
            Alert.alert('Network Error', 'Failed to update monetization status.');
        } finally {
            setToggling(false);
        }
    };

    const handleSaveAccountSetup = async () => {
        if (!userId || savingPayout) return;

        if (preferredMethod === 'bank') {
            if (!accountHolderName.trim()) {
                Alert.alert('Required', 'Please enter Account Holder Name.');
                return;
            }
            if (!/^[0-9]{6,25}$/.test(bankAccountNumber.trim())) {
                Alert.alert('Invalid Account Number', 'Bank account number must be 6-25 digits.');
                return;
            }
            if (!/^[A-Z]{4}0[A-Z0-9]{6}$/.test(ifscCode.trim().toUpperCase())) {
                Alert.alert('Invalid IFSC', 'Please enter a valid 11-character IFSC code (e.g., SBIN0001234).');
                return;
            }
        } else {
            if (!/^[a-zA-Z0-9.\-_]{2,100}@[a-zA-Z]{2,50}$/.test(upiId.trim())) {
                Alert.alert('Invalid UPI ID', 'Please enter a valid UPI ID (e.g., yourname@okicici).');
                return;
            }
        }

        setSavingPayout(true);
        try {
            const res = await api.post('withdrawal_account_settings.php', {
                user_id: Number(userId),
                preferred_method: preferredMethod,
                account_holder_name: accountHolderName.trim(),
                bank_account_number: bankAccountNumber.trim(),
                ifsc_code: ifscCode.trim().toUpperCase(),
                upi_id: upiId.trim(),
            });
            if (res.data?.status === 'success') {
                setAccountSetupComplete(true);
                setEditingPayout(false);
                Alert.alert('Account Setup Saved', 'Your UPI & Bank payout details are saved.');
                loadMonetization(userId);
            } else {
                Alert.alert('Validation Error', res.data?.message || 'Failed to save payout details.');
            }
        } catch (e) {
            Alert.alert('Network Error', 'Unable to reach server.');
        } finally {
            setSavingPayout(false);
        }
    };

    const handlePromotionAction = async (promoId: number, action: 'accept' | 'decline' | 'submit') => {
        if (!userId || promoActionId) return;

        const proofLink = (proofLinks[promoId] || '').trim();
        const note = (creatorNotes[promoId] || '').trim();

        if (action === 'submit' && !proofLink && !note) {
            Alert.alert('Proof Required', 'Please enter your promoted Reel/Video link or short description before submitting.');
            return;
        }

        setPromoActionId(promoId);
        try {
            const res = await api.post('respond_brand_promotion.php', {
                user_id: Number(userId),
                promotion_id: promoId,
                action,
                proof_link: proofLink,
                creator_note: note,
            });
            if (res.data?.status === 'success') {
                Alert.alert('Success', res.data.message);
                DeviceEventEmitter.emit('lc_wallet_updated');
                loadMonetization(userId);
            } else {
                Alert.alert('Error', res.data?.message || 'Action failed.');
            }
        } catch (e) {
            Alert.alert('Network Error', 'Could not submit promotion update.');
        } finally {
            setPromoActionId(null);
        }
    };

    const progressPct = Math.min(100, Math.round((followersCount / Math.max(1, minFollowers)) * 100));

    const getStatusBadgeStyle = (st: string) => {
        switch (st) {
            case 'pending_acceptance':
                return { bg: '#FEF3C7', text: '#B45309', label: 'New Offer' };
            case 'accepted':
                return { bg: '#DBEAFE', text: '#1D4ED8', label: 'Accepted' };
            case 'submitted':
                return { bg: '#E0E7FF', text: '#4338CA', label: 'Submitted' };
            case 'credited':
                return { bg: '#D1FAE5', text: '#047857', label: 'Credited' };
            case 'declined':
            case 'cancelled':
                return { bg: '#FEE2E2', text: '#B91C1C', label: st === 'declined' ? 'Declined' : 'Cancelled' };
            default:
                return { bg: '#F1F5F9', text: '#475569', label: st };
        }
    };

    if (loading) {
        return (
            <SafeAreaView style={{ flex: 1, backgroundColor: theme.background, justifyContent: 'center', alignItems: 'center' }}>
                <ActivityIndicator size="large" color={theme.primary} />
            </SafeAreaView>
        );
    }

    return (
        <SafeAreaView style={{ flex: 1, backgroundColor: theme.background }}>
            {/* Header */}
            <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', padding: 16, borderBottomWidth: 1, borderBottomColor: theme.border, backgroundColor: theme.card }}>
                <View style={{ flexDirection: 'row', alignItems: 'center' }}>
                    <TouchableOpacity onPress={() => navigation.goBack()} style={{ padding: 4 }}>
                        <Ionicons name="arrow-back" size={24} color={theme.text} />
                    </TouchableOpacity>
                    <Text style={{ fontSize: 19, fontWeight: '700', marginLeft: 12, color: theme.text }}>
                        Creator Monetization
                    </Text>
                </View>
                <TouchableOpacity onPress={onRefresh} style={{ padding: 6 }}>
                    <Ionicons name="refresh" size={21} color={theme.primary} />
                </TouchableOpacity>
            </View>

            <ScrollView
                contentContainerStyle={{ padding: 16, paddingBottom: 42 }}
                refreshControl={<RefreshControl refreshing={refreshing} onRefresh={onRefresh} tintColor={theme.primary} />}
            >
                {/* 1. Monetize Your Profile Toggle + 2000 Followers Requirement */}
                <View style={{ backgroundColor: theme.card, borderRadius: 18, padding: 18, borderWidth: 1, borderColor: eligible ? '#10B98155' : theme.border, marginBottom: 16 }}>
                    <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }}>
                        <View style={{ flex: 1, paddingRight: 12 }}>
                            <View style={{ flexDirection: 'row', alignItems: 'center', gap: 6 }}>
                                <Ionicons name={isEnabled ? 'checkmark-circle' : 'sparkles-outline'} size={20} color={isEnabled ? '#10B981' : '#F59E0B'} />
                                <Text style={{ fontSize: 17, fontWeight: '800', color: theme.text }}>
                                    Monetize Your Profile
                                </Text>
                            </View>
                            <Text style={{ fontSize: 12.5, color: theme.textMuted, marginTop: 4, lineHeight: 18 }}>
                                {eligible
                                    ? (manualEligible && followersCount < minFollowers
                                        ? 'Unlocked by Admin! Toggle ON to set up your UPI/Bank account and start earning from Brand Promotions & Reel Views.'
                                        : 'You have unlocked Creator Monetization! Toggle ON to earn from Brand Promotions & Reel Views.')
                                    : `Reach ${minFollowers.toLocaleString()} followers to activate monetization on your profile.`}
                            </Text>
                        </View>

                        {toggling ? (
                            <ActivityIndicator size="small" color={theme.primary} />
                        ) : (
                            <TouchableOpacity
                                activeOpacity={0.8}
                                onPress={() => {
                                    if (!eligible) {
                                        handleToggleMonetization(true);
                                    }
                                }}
                            >
                                <Switch
                                    value={isEnabled}
                                    onValueChange={handleToggleMonetization}
                                    disabled={!eligible}
                                    trackColor={{ false: '#CBD5E1', true: '#10B981' }}
                                    thumbColor="#FFFFFF"
                                />
                            </TouchableOpacity>
                        )}
                    </View>

                    {/* Follower Progress Bar */}
                    <View style={{ marginTop: 14, paddingTop: 12, borderTopWidth: 1, borderTopColor: theme.border }}>
                        <View style={{ flexDirection: 'row', justifyContent: 'space-between', marginBottom: 6 }}>
                            <Text style={{ fontSize: 12.5, fontWeight: '700', color: theme.text }}>
                                Followers Progress
                            </Text>
                            <Text style={{ fontSize: 12.5, fontWeight: '800', color: eligible ? '#10B981' : '#F59E0B' }}>
                                {followersCount.toLocaleString()} / {minFollowers.toLocaleString()} ({progressPct}%)
                            </Text>
                        </View>
                        <View style={{ height: 8, backgroundColor: isDarkMode ? '#334155' : '#E2E8F0', borderRadius: 99, overflow: 'hidden' }}>
                            <View style={{ width: `${progressPct}%`, height: '100%', backgroundColor: eligible ? '#10B981' : '#F59E0B', borderRadius: 99 }} />
                        </View>
                        {!eligible && (
                            <Text style={{ fontSize: 11.5, color: '#D97706', fontWeight: '600', marginTop: 6 }}>
                                {(minFollowers - followersCount).toLocaleString()} more followers needed to unlock monetization.
                            </Text>
                        )}
                    </View>
                </View>

                {/* 2. Account Setup Section (shown after turning ON monetization) */}
                {isEnabled && (
                    <View style={{ backgroundColor: theme.card, borderRadius: 18, padding: 16, borderWidth: 1, borderColor: accountSetupComplete ? '#10B98155' : '#F59E0B88', marginBottom: 16 }}>
                        <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 10 }}>
                            <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                                <View style={{ width: 32, height: 32, borderRadius: 10, backgroundColor: accountSetupComplete ? '#10B98120' : '#F59E0B20', alignItems: 'center', justifyContent: 'center' }}>
                                    <Ionicons name="card-outline" size={18} color={accountSetupComplete ? '#10B981' : '#D97706'} />
                                </View>
                                <View>
                                    <Text style={{ fontSize: 15, fontWeight: '800', color: theme.text }}>
                                        Payout Account Setup
                                    </Text>
                                    <Text style={{ fontSize: 11.5, color: accountSetupComplete ? '#10B981' : '#D97706', fontWeight: '600' }}>
                                        {accountSetupComplete ? 'UPI / Bank Details Configured' : 'Required: Add your UPI ID & Bank Details'}
                                    </Text>
                                </View>
                            </View>
                            {accountSetupComplete && !editingPayout && (
                                <TouchableOpacity onPress={() => setEditingPayout(true)} style={{ paddingHorizontal: 10, paddingVertical: 5, borderRadius: 8, backgroundColor: isDarkMode ? '#1E293B' : '#F1F5F9' }}>
                                    <Text style={{ fontSize: 12, fontWeight: '700', color: theme.primary }}>Edit</Text>
                                </TouchableOpacity>
                            )}
                        </View>

                        {accountSetupComplete && !editingPayout ? (
                            <View style={{ backgroundColor: isDarkMode ? '#0F172A' : '#F8FAFC', borderRadius: 12, padding: 12 }}>
                                <Text style={{ fontSize: 12.5, fontWeight: '700', color: theme.text }}>
                                    Preferred Method: {preferredMethod === 'bank' ? 'Bank Transfer' : 'UPI ID'}
                                </Text>
                                {upiId ? (
                                    <Text style={{ fontSize: 12, color: theme.textMuted, marginTop: 3 }}>UPI: {upiId}</Text>
                                ) : null}
                                {bankAccountNumber ? (
                                    <Text style={{ fontSize: 12, color: theme.textMuted, marginTop: 2 }}>
                                        Bank: {accountHolderName} · A/C {bankAccountNumber} ({ifscCode})
                                    </Text>
                                ) : null}
                            </View>
                        ) : (
                            <View style={{ marginTop: 4 }}>
                                {/* Preferred Method Toggle */}
                                <View style={{ flexDirection: 'row', gap: 10, marginBottom: 12 }}>
                                    {(['upi', 'bank'] as const).map((m) => (
                                        <TouchableOpacity
                                            key={m}
                                            onPress={() => setPreferredMethod(m)}
                                            style={{
                                                flex: 1, paddingVertical: 10, borderRadius: 10, alignItems: 'center',
                                                borderWidth: 1.5,
                                                borderColor: preferredMethod === m ? theme.primary : theme.border,
                                                backgroundColor: preferredMethod === m ? `${theme.primary}15` : 'transparent',
                                            }}
                                        >
                                            <Text style={{ fontSize: 13, fontWeight: '700', color: preferredMethod === m ? theme.primary : theme.textMuted }}>
                                                {m === 'upi' ? 'UPI Transfer' : 'Bank Account'}
                                            </Text>
                                        </TouchableOpacity>
                                    ))}
                                </View>

                                <Text style={{ fontSize: 12, fontWeight: '700', color: theme.textMuted, marginBottom: 4 }}>
                                    UPI ID {preferredMethod === 'upi' ? '*' : '(Optional)'}
                                </Text>
                                <TextInput
                                    value={upiId}
                                    onChangeText={setUpiId}
                                    placeholder="e.g. yourname@okicici"
                                    placeholderTextColor={theme.textMuted}
                                    autoCapitalize="none"
                                    style={{ backgroundColor: isDarkMode ? '#0F172A' : '#F8FAFC', borderWidth: 1, borderColor: theme.border, borderRadius: 10, padding: 11, color: theme.text, marginBottom: 10, fontSize: 14 }}
                                />

                                <Text style={{ fontSize: 12, fontWeight: '700', color: theme.textMuted, marginBottom: 4 }}>
                                    Account Holder Name {preferredMethod === 'bank' ? '*' : '(Optional)'}
                                </Text>
                                <TextInput
                                    value={accountHolderName}
                                    onChangeText={setAccountHolderName}
                                    placeholder="Full Name on Bank Account"
                                    placeholderTextColor={theme.textMuted}
                                    style={{ backgroundColor: isDarkMode ? '#0F172A' : '#F8FAFC', borderWidth: 1, borderColor: theme.border, borderRadius: 10, padding: 11, color: theme.text, marginBottom: 10, fontSize: 14 }}
                                />

                                <View style={{ flexDirection: 'row', gap: 10 }}>
                                    <View style={{ flex: 1.3 }}>
                                        <Text style={{ fontSize: 12, fontWeight: '700', color: theme.textMuted, marginBottom: 4 }}>
                                            Account Number {preferredMethod === 'bank' ? '*' : ''}
                                        </Text>
                                        <TextInput
                                            value={bankAccountNumber}
                                            onChangeText={setBankAccountNumber}
                                            placeholder="Bank Account No."
                                            placeholderTextColor={theme.textMuted}
                                            keyboardType="numeric"
                                            style={{ backgroundColor: isDarkMode ? '#0F172A' : '#F8FAFC', borderWidth: 1, borderColor: theme.border, borderRadius: 10, padding: 11, color: theme.text, marginBottom: 12, fontSize: 14 }}
                                        />
                                    </View>
                                    <View style={{ flex: 1 }}>
                                        <Text style={{ fontSize: 12, fontWeight: '700', color: theme.textMuted, marginBottom: 4 }}>
                                            IFSC Code {preferredMethod === 'bank' ? '*' : ''}
                                        </Text>
                                        <TextInput
                                            value={ifscCode}
                                            onChangeText={(txt) => setIfscCode(txt.toUpperCase())}
                                            placeholder="SBIN0001234"
                                            placeholderTextColor={theme.textMuted}
                                            autoCapitalize="characters"
                                            maxLength={11}
                                            style={{ backgroundColor: isDarkMode ? '#0F172A' : '#F8FAFC', borderWidth: 1, borderColor: theme.border, borderRadius: 10, padding: 11, color: theme.text, marginBottom: 12, fontSize: 14 }}
                                        />
                                    </View>
                                </View>

                                <View style={{ flexDirection: 'row', gap: 10 }}>
                                    {accountSetupComplete && (
                                        <TouchableOpacity
                                            onPress={() => setEditingPayout(false)}
                                            style={{ flex: 1, paddingVertical: 12, borderRadius: 12, borderWidth: 1, borderColor: theme.border, alignItems: 'center' }}
                                        >
                                            <Text style={{ color: theme.text, fontWeight: '700' }}>Cancel</Text>
                                        </TouchableOpacity>
                                    )}
                                    <TouchableOpacity
                                        onPress={handleSaveAccountSetup}
                                        disabled={savingPayout}
                                        style={{ flex: 2, paddingVertical: 12, borderRadius: 12, backgroundColor: theme.primary, alignItems: 'center' }}
                                    >
                                        {savingPayout ? (
                                            <ActivityIndicator size="small" color="#FFF" />
                                        ) : (
                                            <Text style={{ color: '#FFF', fontWeight: '800', fontSize: 14 }}>Save Account Setup</Text>
                                        )}
                                    </TouchableOpacity>
                                </View>
                            </View>
                        )}
                    </View>
                )}

                {/* 3. Two Income Streams Summary + Wallet Shortcut */}
                <View style={{ flexDirection: 'row', gap: 12, marginBottom: 12 }}>
                    <View style={{ flex: 1, backgroundColor: theme.card, borderRadius: 16, padding: 14, borderWidth: 1, borderColor: theme.border }}>
                        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 6 }}>
                            <Ionicons name="megaphone-outline" size={17} color="#6366F1" />
                            <Text style={{ fontSize: 12, fontWeight: '700', color: theme.textMuted }}>Brand Promotions</Text>
                        </View>
                        <Text style={{ fontSize: 20, fontWeight: '800', color: '#6366F1', marginTop: 6 }}>
                            ₹{monStats.brand_promo_earned.toFixed(2)}
                        </Text>
                        <Text style={{ fontSize: 11, color: theme.textMuted, marginTop: 2 }}>
                            {promotions.length} total campaign{promotions.length === 1 ? '' : 's'}
                        </Text>
                    </View>

                    <View style={{ flex: 1, backgroundColor: theme.card, borderRadius: 16, padding: 14, borderWidth: 1, borderColor: theme.border }}>
                        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 6 }}>
                            <Ionicons name="play-circle-outline" size={17} color="#9333EA" />
                            <Text style={{ fontSize: 12, fontWeight: '700', color: theme.textMuted }}>Reels Views Income</Text>
                        </View>
                        <Text style={{ fontSize: 20, fontWeight: '800', color: '#9333EA', marginTop: 6 }}>
                            ₹{monStats.reel_views_earned.toFixed(2)}
                        </Text>
                        <Text style={{ fontSize: 11, color: theme.textMuted, marginTop: 2 }}>
                            {monStats.total_monetized_views.toLocaleString()} views @ {ratePerView} LC
                        </Text>
                    </View>
                </View>

                <TouchableOpacity
                    onPress={() => navigation.navigate('CoinWallet')}
                    style={{
                        backgroundColor: isDarkMode ? '#1E293B' : '#FFFBEB',
                        borderWidth: 1,
                        borderColor: '#F59E0B55',
                        borderRadius: 14,
                        padding: 14,
                        flexDirection: 'row',
                        alignItems: 'center',
                        justifyContent: 'space-between',
                        marginBottom: 18,
                    }}
                >
                    <View>
                        <Text style={{ fontSize: 12, fontWeight: '700', color: '#B45309' }}>LC Coin Wallet Balance</Text>
                        <Text style={{ fontSize: 18, fontWeight: '800', color: theme.text, marginTop: 2 }}>
                            ₹{wallet.balance.toFixed(2)} ({wallet.balance.toFixed(2)} LC)
                        </Text>
                    </View>
                    <View style={{ flexDirection: 'row', alignItems: 'center', backgroundColor: '#D97706', paddingHorizontal: 12, paddingVertical: 8, borderRadius: 10 }}>
                        <Text style={{ color: '#FFF', fontWeight: '700', fontSize: 12.5, marginRight: 4 }}>Withdraw</Text>
                        <Ionicons name="arrow-forward" size={14} color="#FFF" />
                    </View>
                </TouchableOpacity>

                {/* 4. Tabs: Brand Promotions vs Reels Views Income */}
                <View style={{ flexDirection: 'row', backgroundColor: isDarkMode ? '#1E293B' : '#E2E8F0', borderRadius: 12, padding: 4, marginBottom: 14 }}>
                    <TouchableOpacity
                        onPress={() => setActiveTab('promos')}
                        style={{
                            flex: 1, paddingVertical: 10, borderRadius: 9, alignItems: 'center',
                            backgroundColor: activeTab === 'promos' ? theme.card : 'transparent',
                        }}
                    >
                        <Text style={{ fontWeight: '700', fontSize: 13, color: activeTab === 'promos' ? theme.primary : theme.textMuted }}>
                            Brand Promotions ({promotions.length})
                        </Text>
                    </TouchableOpacity>
                    <TouchableOpacity
                        onPress={() => setActiveTab('views')}
                        style={{
                            flex: 1, paddingVertical: 10, borderRadius: 9, alignItems: 'center',
                            backgroundColor: activeTab === 'views' ? theme.card : 'transparent',
                        }}
                    >
                        <Text style={{ fontWeight: '700', fontSize: 13, color: activeTab === 'views' ? theme.primary : theme.textMuted }}>
                            Reels Views ({reels.length})
                        </Text>
                    </TouchableOpacity>
                </View>

                {activeTab === 'promos' ? (
                    <View>
                        {promotions.length === 0 ? (
                            <View style={{ backgroundColor: theme.card, borderRadius: 16, padding: 24, alignItems: 'center', borderWidth: 1, borderColor: theme.border }}>
                                <Ionicons name="megaphone-outline" size={38} color={theme.textMuted} />
                                <Text style={{ fontSize: 15, fontWeight: '700', color: theme.text, marginTop: 10 }}>
                                    No Brand Promotions Yet
                                </Text>
                                <Text style={{ fontSize: 12.5, color: theme.textMuted, textAlign: 'center', marginTop: 4, lineHeight: 18 }}>
                                    When Admin assigns a paid brand promotion campaign to your profile, it will appear here for you to accept and earn.
                                </Text>
                            </View>
                        ) : (
                            promotions.map((pr) => {
                                const badge = getStatusBadgeStyle(pr.status);
                                const isBusy = promoActionId === pr.id;
                                return (
                                    <View key={pr.id} style={{ backgroundColor: theme.card, borderRadius: 16, padding: 16, borderWidth: 1, borderColor: theme.border, marginBottom: 12 }}>
                                        <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'flex-start' }}>
                                            <View style={{ flex: 1, paddingRight: 10 }}>
                                                <Text style={{ fontSize: 11, fontWeight: '700', color: theme.textMuted }}>{pr.promo_code}</Text>
                                                <Text style={{ fontSize: 16, fontWeight: '800', color: theme.text, marginTop: 2 }}>{pr.brand_name}</Text>
                                                <Text style={{ fontSize: 13, fontWeight: '700', color: '#6366F1', marginTop: 2 }}>{pr.campaign_title}</Text>
                                            </View>
                                            <View style={{ alignItems: 'flex-end' }}>
                                                <View style={{ backgroundColor: badge.bg, paddingHorizontal: 10, paddingVertical: 4, borderRadius: 99 }}>
                                                    <Text style={{ fontSize: 11, fontWeight: '800', color: badge.text }}>{badge.label}</Text>
                                                </View>
                                                <Text style={{ fontSize: 17, fontWeight: '800', color: '#10B981', marginTop: 6 }}>
                                                    ₹{Number(pr.payout_amount || 0).toFixed(2)}
                                                </Text>
                                            </View>
                                        </View>

                                        <View style={{ backgroundColor: isDarkMode ? '#0F172A' : '#F8FAFC', borderRadius: 10, padding: 11, marginTop: 10 }}>
                                            <Text style={{ fontSize: 11.5, fontWeight: '700', color: theme.textMuted, marginBottom: 4 }}>Promotion Brief / Details:</Text>
                                            <Text style={{ fontSize: 13, color: theme.text, lineHeight: 19 }}>{pr.promotion_details}</Text>
                                        </View>

                                        {pr.admin_note ? (
                                            <Text style={{ fontSize: 12, color: theme.textMuted, marginTop: 8 }}>
                                                Admin Note: {pr.admin_note}
                                            </Text>
                                        ) : null}

                                        {pr.status === 'pending_acceptance' && (
                                            <View style={{ flexDirection: 'row', gap: 10, marginTop: 14 }}>
                                                <TouchableOpacity
                                                    disabled={isBusy}
                                                    onPress={() => handlePromotionAction(pr.id, 'decline')}
                                                    style={{ flex: 1, paddingVertical: 11, borderRadius: 10, borderWidth: 1, borderColor: '#EF4444', alignItems: 'center' }}
                                                >
                                                    <Text style={{ color: '#EF4444', fontWeight: '700', fontSize: 13 }}>Decline</Text>
                                                </TouchableOpacity>
                                                <TouchableOpacity
                                                    disabled={isBusy}
                                                    onPress={() => handlePromotionAction(pr.id, 'accept')}
                                                    style={{ flex: 2, paddingVertical: 11, borderRadius: 10, backgroundColor: '#10B981', alignItems: 'center' }}
                                                >
                                                    {isBusy ? (
                                                        <ActivityIndicator size="small" color="#FFF" />
                                                    ) : (
                                                        <Text style={{ color: '#FFF', fontWeight: '800', fontSize: 13 }}>Accept Promotion</Text>
                                                    )}
                                                </TouchableOpacity>
                                            </View>
                                        )}

                                        {pr.status === 'accepted' && (
                                            <View style={{ marginTop: 12, paddingTop: 12, borderTopWidth: 1, borderTopColor: theme.border }}>
                                                <Text style={{ fontSize: 12, fontWeight: '700', color: theme.text, marginBottom: 6 }}>
                                                    Done Promoting? Submit Video/Reel Link for Admin Credit:
                                                </Text>
                                                <TextInput
                                                    value={proofLinks[pr.id] ?? ''}
                                                    onChangeText={(val) => setProofLinks((prev) => ({ ...prev, [pr.id]: val }))}
                                                    placeholder="Paste promoted video/reel link (or post URL)"
                                                    placeholderTextColor={theme.textMuted}
                                                    autoCapitalize="none"
                                                    style={{ backgroundColor: isDarkMode ? '#0F172A' : '#F8FAFC', borderWidth: 1, borderColor: theme.border, borderRadius: 10, padding: 10, color: theme.text, fontSize: 13, marginBottom: 8 }}
                                                />
                                                <TextInput
                                                    value={creatorNotes[pr.id] ?? ''}
                                                    onChangeText={(val) => setCreatorNotes((prev) => ({ ...prev, [pr.id]: val }))}
                                                    placeholder="Optional note (e.g. Uploaded Reel today)"
                                                    placeholderTextColor={theme.textMuted}
                                                    style={{ backgroundColor: isDarkMode ? '#0F172A' : '#F8FAFC', borderWidth: 1, borderColor: theme.border, borderRadius: 10, padding: 10, color: theme.text, fontSize: 13, marginBottom: 10 }}
                                                />
                                                <TouchableOpacity
                                                    disabled={isBusy}
                                                    onPress={() => handlePromotionAction(pr.id, 'submit')}
                                                    style={{ paddingVertical: 11, borderRadius: 10, backgroundColor: '#6366F1', alignItems: 'center' }}
                                                >
                                                    {isBusy ? (
                                                        <ActivityIndicator size="small" color="#FFF" />
                                                    ) : (
                                                        <Text style={{ color: '#FFF', fontWeight: '800', fontSize: 13 }}>Submit Completed Promotion</Text>
                                                    )}
                                                </TouchableOpacity>
                                            </View>
                                        )}

                                        {pr.status === 'submitted' && (
                                            <View style={{ marginTop: 10, padding: 10, borderRadius: 10, backgroundColor: '#EEF2FF' }}>
                                                <Text style={{ fontSize: 12, fontWeight: '700', color: '#4338CA' }}>
                                                    Submitted! Waiting for Admin to review & credit ₹{Number(pr.payout_amount || 0).toFixed(2)} to your wallet.
                                                </Text>
                                            </View>
                                        )}

                                        {pr.status === 'credited' && (
                                            <View style={{ marginTop: 10, padding: 10, borderRadius: 10, backgroundColor: '#ECFDF5', flexDirection: 'row', alignItems: 'center', gap: 6 }}>
                                                <Ionicons name="checkmark-circle" size={16} color="#047857" />
                                                <Text style={{ fontSize: 12, fontWeight: '700', color: '#047857' }}>
                                                    ₹{Number(pr.payout_amount || 0).toFixed(2)} Credited to your LC Wallet!
                                                </Text>
                                            </View>
                                        )}
                                    </View>
                                );
                            })
                        )}
                    </View>
                ) : (
                    <View>
                        <View style={{ backgroundColor: isDarkMode ? '#1E293B' : '#F5F3FF', borderRadius: 14, padding: 14, borderWidth: 1, borderColor: '#8B5CF644', marginBottom: 12 }}>
                            <Text style={{ fontSize: 13, fontWeight: '800', color: '#7C3AED' }}>
                                Reel Views Earning Rule: +0.01 LC Coin per View
                            </Text>
                            <Text style={{ fontSize: 12, color: theme.textMuted, marginTop: 4, lineHeight: 17 }}>
                                When your profile monetization is ON, every unique view on your reels earns you 0.01 LC Coin (100 views = ₹1), credited automatically to your LC Wallet. Total Views across all reels: {monStats.total_all_reel_views.toLocaleString()}.
                            </Text>
                        </View>

                        {reels.length === 0 ? (
                            <View style={{ backgroundColor: theme.card, borderRadius: 16, padding: 24, alignItems: 'center', borderWidth: 1, borderColor: theme.border }}>
                                <Ionicons name="film-outline" size={38} color={theme.textMuted} />
                                <Text style={{ fontSize: 15, fontWeight: '700', color: theme.text, marginTop: 10 }}>
                                    No Reels Uploaded Yet
                                </Text>
                                <Text style={{ fontSize: 12.5, color: theme.textMuted, textAlign: 'center', marginTop: 4 }}>
                                    Upload reels from your profile to start earning 0.01 LC Coin per view once monetized.
                                </Text>
                            </View>
                        ) : (
                            reels.map((reel) => (
                                <View key={reel.post_id} style={{ backgroundColor: theme.card, borderRadius: 14, padding: 14, borderWidth: 1, borderColor: theme.border, marginBottom: 10, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }}>
                                    <View style={{ flex: 1, paddingRight: 10 }}>
                                        <Text numberOfLines={2} style={{ fontSize: 13.5, fontWeight: '700', color: theme.text }}>
                                            {reel.caption?.trim() ? reel.caption : `Reel #${reel.post_id}`}
                                        </Text>
                                        <Text style={{ fontSize: 11.5, color: theme.textMuted, marginTop: 4 }}>
                                            Total Views: {Number(reel.total_views || 0).toLocaleString()} · Monetized: {Number(reel.monetized_views || 0).toLocaleString()}
                                        </Text>
                                    </View>
                                    <View style={{ alignItems: 'flex-end' }}>
                                        <Text style={{ fontSize: 15, fontWeight: '800', color: '#9333EA' }}>
                                            +₹{Number(reel.coins_earned || 0).toFixed(2)}
                                        </Text>
                                        <Text style={{ fontSize: 10.5, color: theme.textMuted }}>
                                            {Number(reel.coins_earned || 0).toFixed(2)} LC
                                        </Text>
                                    </View>
                                </View>
                            ))
                        )}
                    </View>
                )}
            </ScrollView>
        </SafeAreaView>
    );
};

export default MonetizationScreen;
