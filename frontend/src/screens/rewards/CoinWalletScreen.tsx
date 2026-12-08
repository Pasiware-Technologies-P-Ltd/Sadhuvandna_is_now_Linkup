import React, { useEffect, useState, useCallback } from 'react';
import {
    View, Text, TouchableOpacity, ScrollView, ActivityIndicator,
    RefreshControl, TextInput, Alert, DeviceEventEmitter
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Ionicons } from '@expo/vector-icons';
import AsyncStorage from '@react-native-async-storage/async-storage';
import api from '../../services/api';
import { useTheme } from '../../context/ThemeContext';
import reelRewardSyncService from '../../services/ReelRewardSyncService';

const CoinWalletScreen = ({ navigation }: any) => {
    const { isDarkMode, theme } = useTheme();
    const [userId, setUserId] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [activeTab, setActiveTab] = useState<'transactions' | 'withdrawals'>('transactions');

    const [wallet, setWallet] = useState<any>({
        balance: 0,
        balance_exact: '0.0000',
        pending_withdrawal: 0,
        total_earned: 0,
        total_earned_exact: '0.0000',
        total_withdrawn: 0,
        total_reels_watched: 0,
        today_reels_watched: 0,
        min_withdrawal: 100,
        can_withdraw: false,
    });
    const [savedAccount, setSavedAccount] = useState<any>(null);
    const [transactions, setTransactions] = useState<any[]>([]);
    const [withdrawals, setWithdrawals] = useState<any[]>([]);
    const [withdrawAmount, setWithdrawAmount] = useState('');

    const loadWallet = useCallback(async (uid: string) => {
        try {
            await reelRewardSyncService.flushPending(String(uid));
            const res = await api.get(`get_lc_wallet.php?user_id=${uid}&t=${Date.now()}`);
            if (res.data?.status === 'success') {
                setWallet(res.data.wallet);
                setSavedAccount(res.data.saved_account || null);
                setTransactions(Array.isArray(res.data.transactions) ? res.data.transactions : []);
                setWithdrawals(Array.isArray(res.data.withdrawals) ? res.data.withdrawals : []);
            }
        } catch (e) {
            console.log('[CoinWallet] load error:', e);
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
                setUserId(String(parsed.id));
                loadWallet(String(parsed.id));
            } else {
                setLoading(false);
            }
        };
        init();

        const focusUnsub = navigation.addListener('focus', () => {
            AsyncStorage.getItem('user').then(u => {
                if (u) loadWallet(String(JSON.parse(u).id));
            });
        });

        const sub = DeviceEventEmitter.addListener('lc_wallet_updated', () => {
            AsyncStorage.getItem('user').then(u => {
                if (u) loadWallet(String(JSON.parse(u).id));
            });
        });

        return () => {
            focusUnsub();
            sub.remove();
        };
    }, [navigation, loadWallet]);

    const handleSubmitWithdrawal = async () => {
        if (!userId || submitting) return;

        if (!wallet.can_withdraw) {
            Alert.alert(
                'Minimum Balance Required',
                `You need a minimum available balance of ₹${wallet.min_withdrawal} (${wallet.min_withdrawal} LC Coins) to withdraw.`
            );
            return;
        }

        if (!savedAccount) {
            Alert.alert(
                'Payout Settings Required',
                'Please add your Bank Account or UPI ID in Withdrawal Account Settings first.',
                [
                    { text: 'Cancel', style: 'cancel' },
                    { text: 'Configure Now', onPress: () => navigation.navigate('WithdrawalSettings') }
                ]
            );
            return;
        }

        const amt = parseFloat(withdrawAmount);
        if (isNaN(amt) || amt < wallet.min_withdrawal) {
            Alert.alert('Invalid Amount', `Please enter at least ₹${wallet.min_withdrawal} to withdraw.`);
            return;
        }
        if (amt > wallet.balance) {
            Alert.alert('Insufficient Balance', `You can withdraw up to ₹${Number(wallet.balance).toFixed(2)}.`);
            return;
        }

        setSubmitting(true);
        try {
            const res = await api.post('submit_withdrawal_request.php', {
                user_id: userId,
                amount: amt,
                payment_method: savedAccount.preferred_method || 'upi',
            });

            if (res.data?.status === 'success') {
                Alert.alert('Request Submitted', res.data.message || 'Withdrawal request submitted!');
                setWithdrawAmount('');
                loadWallet(userId);
                DeviceEventEmitter.emit('lc_wallet_updated');
            } else {
                Alert.alert('Withdrawal Failed', res.data?.message || 'Could not submit withdrawal request.');
            }
        } catch (e: any) {
            Alert.alert('Error', e?.response?.data?.message || 'Network error while submitting withdrawal request.');
        } finally {
            setSubmitting(false);
        }
    };

    const progressPct = Math.min(100, Math.round((Number(wallet.balance || 0) / Number(wallet.min_withdrawal || 100)) * 100));
    const remainingToMin = Math.max(0, Number(wallet.min_withdrawal || 100) - Number(wallet.balance || 0));

    const getStatusStyle = (status: string) => {
        switch (status) {
            case 'Paid':
                return { bg: '#DCFCE7', text: '#166534' };
            case 'Approved':
                return { bg: '#DBEAFE', text: '#1E40AF' };
            case 'Rejected':
                return { bg: '#FEE2E2', text: '#991B1B' };
            default:
                return { bg: '#FEF3C7', text: '#92400E' };
        }
    };

    return (
        <SafeAreaView style={{ flex: 1, backgroundColor: theme.background }}>
            {/* Header */}
            <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', padding: 16, borderBottomWidth: 1, borderBottomColor: theme.border, backgroundColor: theme.card }}>
                <View style={{ flexDirection: 'row', alignItems: 'center', gap: 12 }}>
                    <TouchableOpacity onPress={() => navigation.goBack()} style={{ padding: 4 }}>
                        <Ionicons name="arrow-back" size={24} color={theme.text} />
                    </TouchableOpacity>
                    <View>
                        <Text style={{ fontSize: 18, fontWeight: '800', color: theme.text }}>LC Coin Wallet</Text>
                        <Text style={{ fontSize: 11, color: theme.textMuted, fontWeight: '600' }}>1 Reel = 0.01 LC Coin • 1 LC = ₹1</Text>
                    </View>
                </View>

                <TouchableOpacity
                    onPress={() => navigation.navigate('ReelsWatchHistory')}
                    style={{ backgroundColor: isDarkMode ? '#1E293B' : '#EFF6FF', paddingHorizontal: 10, paddingVertical: 6, borderRadius: 12, flexDirection: 'row', alignItems: 'center', gap: 5 }}
                >
                    <Ionicons name="time-outline" size={15} color="#2563EB" />
                    <Text style={{ fontSize: 11.5, fontWeight: '700', color: '#2563EB' }}>History</Text>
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
                                loadWallet(userId);
                            }
                        }}
                    />
                }
            >
                {loading ? (
                    <ActivityIndicator size="large" color="#2563EB" style={{ marginTop: 40 }} />
                ) : (
                    <>
                        {/* Hero Wallet Balance Card */}
                        <View style={{
                            backgroundColor: '#0F172A',
                            borderRadius: 22,
                            padding: 20,
                            marginBottom: 16,
                            borderWidth: 1,
                            borderColor: '#1E293B'
                        }}>
                            <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'flex-start' }}>
                                <View>
                                    <Text style={{ fontSize: 11, fontWeight: '700', color: '#94A3B8', textTransform: 'uppercase', letterSpacing: 0.7 }}>
                                        Available Wallet Balance
                                    </Text>
                                    <Text style={{ fontSize: 34, fontWeight: '900', color: '#FDE68A', marginTop: 4 }}>
                                        {Number(wallet.balance || 0).toFixed(2)} LC
                                    </Text>
                                    <Text style={{ fontSize: 13, fontWeight: '700', color: '#10B981', marginTop: 2 }}>
                                        Equivalent: ₹{Number(wallet.balance || 0).toFixed(2)}
                                    </Text>
                                </View>
                                <View style={{ width: 48, height: 48, borderRadius: 24, backgroundColor: 'rgba(245, 158, 11, 0.2)', alignItems: 'center', justifyContent: 'center', borderWidth: 1, borderColor: '#F59E0B' }}>
                                    <Ionicons name="logo-bitcoin" size={26} color="#FBBF24" />
                                </View>
                            </View>

                            {/* Progress toward Minimum Withdrawal ₹100 */}
                            <View style={{ marginTop: 16 }}>
                                <View style={{ flexDirection: 'row', justifyContent: 'space-between', marginBottom: 6 }}>
                                    <Text style={{ fontSize: 11, color: '#CBD5E1', fontWeight: '600' }}>
                                        Min. Withdrawal Progress (₹100)
                                    </Text>
                                    <Text style={{ fontSize: 11, color: '#FDE68A', fontWeight: '800' }}>{progressPct}%</Text>
                                </View>
                                <View style={{ height: 8, backgroundColor: '#1E293B', borderRadius: 4, overflow: 'hidden' }}>
                                    <View style={{ height: '100%', width: `${progressPct}%`, backgroundColor: wallet.can_withdraw ? '#10B981' : '#F59E0B', borderRadius: 4 }} />
                                </View>
                                {!wallet.can_withdraw && (
                                    <Text style={{ fontSize: 11, color: '#94A3B8', marginTop: 6 }}>
                                        Earn ₹{remainingToMin.toFixed(2)} more ({Math.ceil(remainingToMin * 100)} more reels) to unlock withdrawal.
                                    </Text>
                                )}
                            </View>

                            {/* Mini KPIs */}
                            <View style={{ flexDirection: 'row', gap: 10, marginTop: 16, paddingTop: 14, borderTopWidth: 1, borderTopColor: '#1E293B' }}>
                                <View style={{ flex: 1 }}>
                                    <Text style={{ fontSize: 10, color: '#94A3B8', fontWeight: '600' }}>TOTAL EARNED</Text>
                                    <Text style={{ fontSize: 14, fontWeight: '800', color: '#FFFFFF', marginTop: 2 }}>{Number(wallet.total_earned || 0).toFixed(2)} LC</Text>
                                </View>
                                <View style={{ flex: 1 }}>
                                    <Text style={{ fontSize: 10, color: '#94A3B8', fontWeight: '600' }}>PENDING</Text>
                                    <Text style={{ fontSize: 14, fontWeight: '800', color: '#FBBF24', marginTop: 2 }}>₹{Number(wallet.pending_withdrawal || 0).toFixed(2)}</Text>
                                </View>
                                <View style={{ flex: 1 }}>
                                    <Text style={{ fontSize: 10, color: '#94A3B8', fontWeight: '600' }}>REELS WATCHED</Text>
                                    <Text style={{ fontSize: 14, fontWeight: '800', color: '#60A5FA', marginTop: 2 }}>{wallet.total_reels_watched || 0}</Text>
                                </View>
                            </View>
                        </View>

                        {/* Withdrawal Section */}
                        <View style={{ backgroundColor: theme.card, borderRadius: 20, padding: 16, borderWidth: 1, borderColor: theme.border, marginBottom: 16 }}>
                            <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 12 }}>
                                <Text style={{ fontSize: 15, fontWeight: '800', color: theme.text }}>Withdraw Funds</Text>
                                <TouchableOpacity onPress={() => navigation.navigate('WithdrawalSettings')} style={{ flexDirection: 'row', alignItems: 'center', gap: 4 }}>
                                    <Ionicons name="settings-outline" size={15} color="#2563EB" />
                                    <Text style={{ fontSize: 12, fontWeight: '700', color: '#2563EB' }}>Account Settings</Text>
                                </TouchableOpacity>
                            </View>

                            {savedAccount ? (
                                <View style={{ backgroundColor: isDarkMode ? '#1E293B' : '#F8FAFC', borderRadius: 12, padding: 12, borderWidth: 1, borderColor: theme.border, marginBottom: 12 }}>
                                    <Text style={{ fontSize: 11, fontWeight: '700', color: theme.textMuted, textTransform: 'uppercase' }}>
                                        Preferred Method: {savedAccount.preferred_method === 'bank' ? 'Bank Transfer' : 'UPI'}
                                    </Text>
                                    {savedAccount.preferred_method === 'bank' ? (
                                        <Text style={{ fontSize: 13, fontWeight: '700', color: theme.text, marginTop: 3 }}>
                                            {savedAccount.account_holder_name} • A/C {savedAccount.bank_account_number} ({savedAccount.ifsc_code})
                                        </Text>
                                    ) : (
                                        <Text style={{ fontSize: 13, fontWeight: '700', color: theme.text, marginTop: 3 }}>
                                            UPI ID: {savedAccount.upi_id}
                                        </Text>
                                    )}
                                </View>
                            ) : (
                                <TouchableOpacity
                                    onPress={() => navigation.navigate('WithdrawalSettings')}
                                    style={{ backgroundColor: isDarkMode ? '#451A03' : '#FEF3C7', borderRadius: 12, padding: 12, borderWidth: 1, borderColor: '#F59E0B', marginBottom: 12, flexDirection: 'row', alignItems: 'center', gap: 8 }}
                                >
                                    <Ionicons name="alert-circle" size={18} color="#D97706" />
                                    <Text style={{ flex: 1, fontSize: 12, fontWeight: '700', color: isDarkMode ? '#FDE68A' : '#92400E' }}>
                                        Tap here to add your Bank Account or UPI ID before withdrawing.
                                    </Text>
                                    <Ionicons name="chevron-forward" size={16} color="#D97706" />
                                </TouchableOpacity>
                            )}

                            <View style={{ flexDirection: 'row', gap: 10, alignItems: 'center', opacity: wallet.can_withdraw ? 1 : 0.55 }}>
                                <TextInput
                                    value={withdrawAmount}
                                    onChangeText={setWithdrawAmount}
                                    editable={wallet.can_withdraw}
                                    keyboardType="decimal-pad"
                                    placeholder={wallet.can_withdraw ? `Enter amount (Min ₹${wallet.min_withdrawal})` : `Locked until ₹${wallet.min_withdrawal}`}
                                    placeholderTextColor={theme.textMuted}
                                    style={{
                                        flex: 1,
                                        backgroundColor: isDarkMode ? '#1E293B' : '#F8FAFC',
                                        borderWidth: 1,
                                        borderColor: theme.border,
                                        borderRadius: 12,
                                        paddingHorizontal: 14,
                                        paddingVertical: 11,
                                        color: theme.text,
                                        fontWeight: '700',
                                        fontSize: 14
                                    }}
                                />
                                {wallet.can_withdraw && (
                                    <TouchableOpacity
                                        onPress={() => setWithdrawAmount(String(Number(wallet.balance).toFixed(2)))}
                                        style={{ paddingHorizontal: 12, paddingVertical: 11, borderRadius: 12, backgroundColor: isDarkMode ? '#1E293B' : '#EFF6FF', borderWidth: 1, borderColor: '#BFDBFE' }}
                                    >
                                        <Text style={{ fontSize: 12, fontWeight: '800', color: '#2563EB' }}>MAX</Text>
                                    </TouchableOpacity>
                                )}
                            </View>

                            <TouchableOpacity
                                onPress={handleSubmitWithdrawal}
                                disabled={!wallet.can_withdraw || submitting}
                                style={{
                                    marginTop: 12,
                                    paddingVertical: 13,
                                    borderRadius: 14,
                                    backgroundColor: wallet.can_withdraw ? '#2563EB' : (isDarkMode ? '#1E293B' : '#E2E8F0'),
                                    alignItems: 'center',
                                    justifyContent: 'center',
                                    flexDirection: 'row',
                                    gap: 8
                                }}
                            >
                                {submitting ? (
                                    <ActivityIndicator size="small" color="#FFF" />
                                ) : (
                                    <>
                                        <Ionicons name={wallet.can_withdraw ? 'cash-outline' : 'lock-closed'} size={17} color={wallet.can_withdraw ? '#FFF' : theme.textMuted} />
                                        <Text style={{ fontSize: 14, fontWeight: '800', color: wallet.can_withdraw ? '#FFF' : theme.textMuted }}>
                                            {wallet.can_withdraw ? 'Submit Withdrawal Request' : `Withdraw Unavailable (Min ₹${wallet.min_withdrawal})`}
                                        </Text>
                                    </>
                                )}
                            </TouchableOpacity>
                        </View>

                        {/* History Tabs */}
                        <View style={{ flexDirection: 'row', backgroundColor: isDarkMode ? '#1E293B' : '#F1F5F9', borderRadius: 14, padding: 4, marginBottom: 14 }}>
                            <TouchableOpacity
                                onPress={() => setActiveTab('transactions')}
                                style={{ flex: 1, paddingVertical: 10, borderRadius: 10, alignItems: 'center', backgroundColor: activeTab === 'transactions' ? theme.card : 'transparent' }}
                            >
                                <Text style={{ fontSize: 13, fontWeight: '800', color: activeTab === 'transactions' ? '#2563EB' : theme.textMuted }}>
                                    Coin History ({transactions.length})
                                </Text>
                            </TouchableOpacity>
                            <TouchableOpacity
                                onPress={() => setActiveTab('withdrawals')}
                                style={{ flex: 1, paddingVertical: 10, borderRadius: 10, alignItems: 'center', backgroundColor: activeTab === 'withdrawals' ? theme.card : 'transparent' }}
                            >
                                <Text style={{ fontSize: 13, fontWeight: '800', color: activeTab === 'withdrawals' ? '#2563EB' : theme.textMuted }}>
                                    Withdrawals ({withdrawals.length})
                                </Text>
                            </TouchableOpacity>
                        </View>

                        {activeTab === 'transactions' ? (
                            transactions.length === 0 ? (
                                <View style={{ backgroundColor: theme.card, borderRadius: 16, padding: 24, alignItems: 'center', borderWidth: 1, borderColor: theme.border }}>
                                    <Text style={{ fontSize: 14, fontWeight: '700', color: theme.textMuted }}>No coin transactions yet.</Text>
                                </View>
                            ) : (
                                <View style={{ gap: 8 }}>
                                    {transactions.map((t) => {
                                        const isDebit = t.type === 'debit';
                                        return (
                                            <View key={t.id} style={{ backgroundColor: theme.card, borderRadius: 14, padding: 14, borderWidth: 1, borderColor: theme.border, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }}>
                                                <View style={{ flex: 1, paddingRight: 10 }}>
                                                    <Text style={{ fontSize: 13.5, fontWeight: '700', color: theme.text }}>{t.description}</Text>
                                                    <Text style={{ fontSize: 11, color: theme.textMuted, marginTop: 2 }}>{t.date_formatted}</Text>
                                                </View>
                                                <View style={{ alignItems: 'flex-end' }}>
                                                    <Text style={{ fontSize: 14, fontWeight: '800', color: isDebit ? '#EF4444' : '#10B981' }}>
                                                        {isDebit ? '-' : '+'}{t.amount} LC
                                                    </Text>
                                                    <Text style={{ fontSize: 10.5, color: theme.textMuted }}>Bal: {t.balance_after} LC</Text>
                                                </View>
                                            </View>
                                        );
                                    })}
                                </View>
                            )
                        ) : (
                            withdrawals.length === 0 ? (
                                <View style={{ backgroundColor: theme.card, borderRadius: 16, padding: 24, alignItems: 'center', borderWidth: 1, borderColor: theme.border }}>
                                    <Text style={{ fontSize: 14, fontWeight: '700', color: theme.textMuted }}>No withdrawal requests yet.</Text>
                                </View>
                            ) : (
                                <View style={{ gap: 10 }}>
                                    {withdrawals.map((w) => {
                                        const st = getStatusStyle(w.status);
                                        return (
                                            <View key={w.id} style={{ backgroundColor: theme.card, borderRadius: 16, padding: 14, borderWidth: 1, borderColor: theme.border }}>
                                                <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
                                                    <Text style={{ fontSize: 13, fontWeight: '800', color: theme.text }}>{w.request_code || `WD #${w.id}`}</Text>
                                                    <View style={{ backgroundColor: st.bg, paddingHorizontal: 10, paddingVertical: 3, borderRadius: 999 }}>
                                                        <Text style={{ fontSize: 11, fontWeight: '800', color: st.text }}>{w.status}</Text>
                                                    </View>
                                                </View>
                                                <View style={{ flexDirection: 'row', justifyContent: 'space-between', marginTop: 6 }}>
                                                    <Text style={{ fontSize: 16, fontWeight: '900', color: theme.text }}>₹{w.amount}</Text>
                                                    <Text style={{ fontSize: 12, fontWeight: '600', color: theme.textSecondary }}>
                                                        {w.payment_method === 'bank' ? `Bank: ${w.bank_account_number}` : `UPI: ${w.upi_id}`}
                                                    </Text>
                                                </View>
                                                <Text style={{ fontSize: 11, color: theme.textMuted, marginTop: 4 }}>{w.date_formatted}</Text>
                                                {w.transaction_ref ? (
                                                    <Text style={{ fontSize: 11.5, color: '#059669', fontWeight: '700', marginTop: 4 }}>Ref/UTR: {w.transaction_ref}</Text>
                                                ) : null}
                                                {w.admin_remarks ? (
                                                    <Text style={{ fontSize: 11.5, color: theme.textSecondary, marginTop: 4 }}>Note: {w.admin_remarks}</Text>
                                                ) : null}
                                            </View>
                                        );
                                    })}
                                </View>
                            )
                        )}
                    </>
                )}
            </ScrollView>
        </SafeAreaView>
    );
};

export default CoinWalletScreen;
