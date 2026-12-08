import React, { useEffect, useState } from 'react';
import {
    View, Text, TouchableOpacity, ScrollView, TextInput, Alert, ActivityIndicator
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Ionicons } from '@expo/vector-icons';
import AsyncStorage from '@react-native-async-storage/async-storage';
import api from '../../services/api';
import { useTheme } from '../../context/ThemeContext';

const WithdrawalSettingsScreen = ({ navigation }: any) => {
    const { isDarkMode, theme } = useTheme();
    const [userId, setUserId] = useState<string | null>(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);

    const [preferredMethod, setPreferredMethod] = useState<'upi' | 'bank'>('upi');
    const [accountHolderName, setAccountHolderName] = useState('');
    const [bankAccountNumber, setBankAccountNumber] = useState('');
    const [ifscCode, setIfscCode] = useState('');
    const [upiId, setUpiId] = useState('');

    useEffect(() => {
        const loadSettings = async () => {
            try {
                const u = await AsyncStorage.getItem('user');
                if (u) {
                    const parsed = JSON.parse(u);
                    const uid = String(parsed.id);
                    setUserId(uid);

                    const res = await api.get(`withdrawal_account_settings.php?user_id=${uid}&t=${Date.now()}`);
                    if (res.data?.status === 'success' && res.data.account) {
                        const acc = res.data.account;
                        setPreferredMethod(acc.preferred_method === 'bank' ? 'bank' : 'upi');
                        setAccountHolderName(acc.account_holder_name || '');
                        setBankAccountNumber(acc.bank_account_number || '');
                        setIfscCode(acc.ifsc_code || '');
                        setUpiId(acc.upi_id || '');
                    }
                }
            } catch (e) {
                console.log('[WithdrawalSettings] load error:', e);
            } finally {
                setLoading(false);
            }
        };
        loadSettings();
    }, []);

    const handleSave = async () => {
        if (!userId || saving) return;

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
                Alert.alert('Invalid UPI ID', 'Please enter a valid UPI ID (e.g., name@okaxis).');
                return;
            }
        }

        setSaving(true);
        try {
            const res = await api.post('withdrawal_account_settings.php', {
                user_id: userId,
                preferred_method: preferredMethod,
                account_holder_name: accountHolderName.trim(),
                bank_account_number: bankAccountNumber.trim(),
                ifsc_code: ifscCode.trim().toUpperCase(),
                upi_id: upiId.trim(),
            });

            if (res.data?.status === 'success') {
                Alert.alert('Saved', 'Withdrawal account settings updated successfully!', [
                    { text: 'OK', onPress: () => navigation.goBack() }
                ]);
            } else {
                Alert.alert('Error', res.data?.message || 'Failed to save withdrawal settings.');
            }
        } catch (e: any) {
            Alert.alert('Error', e?.response?.data?.message || 'Network error while saving settings.');
        } finally {
            setSaving(false);
        }
    };

    const inputStyle = {
        backgroundColor: isDarkMode ? '#1E293B' : '#F8FAFC',
        borderWidth: 1,
        borderColor: theme.border,
        borderRadius: 14,
        paddingHorizontal: 14,
        paddingVertical: 12,
        color: theme.text,
        fontSize: 15,
        fontWeight: '600' as const,
    };

    return (
        <SafeAreaView style={{ flex: 1, backgroundColor: theme.background }}>
            <View style={{ flexDirection: 'row', alignItems: 'center', padding: 16, borderBottomWidth: 1, borderBottomColor: theme.border, backgroundColor: theme.card }}>
                <TouchableOpacity onPress={() => navigation.goBack()} style={{ padding: 4 }}>
                    <Ionicons name="arrow-back" size={24} color={theme.text} />
                </TouchableOpacity>
                <View style={{ marginLeft: 12 }}>
                    <Text style={{ fontSize: 18, fontWeight: '800', color: theme.text }}>Withdrawal Account Settings</Text>
                    <Text style={{ fontSize: 11, color: theme.textMuted, fontWeight: '600' }}>Configure Bank Transfer or UPI payout details</Text>
                </View>
            </View>

            {loading ? (
                <ActivityIndicator size="large" color="#2563EB" style={{ marginTop: 50 }} />
            ) : (
                <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 40 }}>
                    {/* Preferred Method Selector */}
                    <View style={{ backgroundColor: theme.card, borderRadius: 20, padding: 16, borderWidth: 1, borderColor: theme.border, marginBottom: 16 }}>
                        <Text style={{ fontSize: 12, fontWeight: '800', color: theme.textMuted, textTransform: 'uppercase', marginBottom: 10 }}>
                            Preferred Withdrawal Method
                        </Text>
                        <View style={{ flexDirection: 'row', gap: 10 }}>
                            <TouchableOpacity
                                onPress={() => setPreferredMethod('upi')}
                                style={{
                                    flex: 1,
                                    padding: 14,
                                    borderRadius: 14,
                                    borderWidth: 1.5,
                                    borderColor: preferredMethod === 'upi' ? '#2563EB' : theme.border,
                                    backgroundColor: preferredMethod === 'upi' ? (isDarkMode ? '#1E3A8A33' : '#EFF6FF') : theme.surface,
                                    alignItems: 'center',
                                    gap: 6
                                }}
                            >
                                <Ionicons name="flash" size={22} color={preferredMethod === 'upi' ? '#2563EB' : theme.textMuted} />
                                <Text style={{ fontSize: 13.5, fontWeight: '800', color: preferredMethod === 'upi' ? '#2563EB' : theme.text }}>UPI Transfer</Text>
                            </TouchableOpacity>

                            <TouchableOpacity
                                onPress={() => setPreferredMethod('bank')}
                                style={{
                                    flex: 1,
                                    padding: 14,
                                    borderRadius: 14,
                                    borderWidth: 1.5,
                                    borderColor: preferredMethod === 'bank' ? '#2563EB' : theme.border,
                                    backgroundColor: preferredMethod === 'bank' ? (isDarkMode ? '#1E3A8A33' : '#EFF6FF') : theme.surface,
                                    alignItems: 'center',
                                    gap: 6
                                }}
                            >
                                <Ionicons name="business" size={22} color={preferredMethod === 'bank' ? '#2563EB' : theme.textMuted} />
                                <Text style={{ fontSize: 13.5, fontWeight: '800', color: preferredMethod === 'bank' ? '#2563EB' : theme.text }}>Bank Transfer</Text>
                            </TouchableOpacity>
                        </View>
                    </View>

                    {/* UPI Details Card */}
                    <View style={{ backgroundColor: theme.card, borderRadius: 20, padding: 16, borderWidth: 1, borderColor: preferredMethod === 'upi' ? '#2563EB' : theme.border, marginBottom: 16 }}>
                        <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 10 }}>
                            <Text style={{ fontSize: 15, fontWeight: '800', color: theme.text }}>UPI Details</Text>
                            {preferredMethod === 'upi' && (
                                <View style={{ backgroundColor: '#DBEAFE', paddingHorizontal: 8, paddingVertical: 2, borderRadius: 8 }}>
                                    <Text style={{ fontSize: 10, fontWeight: '800', color: '#1D4ED8' }}>PRIMARY</Text>
                                </View>
                            )}
                        </View>
                        <Text style={{ fontSize: 12, fontWeight: '700', color: theme.textSecondary, marginBottom: 6 }}>UPI ID</Text>
                        <TextInput
                            value={upiId}
                            onChangeText={setUpiId}
                            autoCapitalize="none"
                            placeholder="yourname@okaxis / yournumber@paytm"
                            placeholderTextColor={theme.textMuted}
                            style={inputStyle}
                        />
                    </View>

                    {/* Bank Account Details Card */}
                    <View style={{ backgroundColor: theme.card, borderRadius: 20, padding: 16, borderWidth: 1, borderColor: preferredMethod === 'bank' ? '#2563EB' : theme.border, marginBottom: 20, gap: 12 }}>
                        <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }}>
                            <Text style={{ fontSize: 15, fontWeight: '800', color: theme.text }}>Bank Account Details</Text>
                            {preferredMethod === 'bank' && (
                                <View style={{ backgroundColor: '#DBEAFE', paddingHorizontal: 8, paddingVertical: 2, borderRadius: 8 }}>
                                    <Text style={{ fontSize: 10, fontWeight: '800', color: '#1D4ED8' }}>PRIMARY</Text>
                                </View>
                            )}
                        </View>

                        <View>
                            <Text style={{ fontSize: 12, fontWeight: '700', color: theme.textSecondary, marginBottom: 6 }}>Account Holder Name</Text>
                            <TextInput
                                value={accountHolderName}
                                onChangeText={setAccountHolderName}
                                placeholder="Full name as per bank passbook"
                                placeholderTextColor={theme.textMuted}
                                style={inputStyle}
                            />
                        </View>

                        <View>
                            <Text style={{ fontSize: 12, fontWeight: '700', color: theme.textSecondary, marginBottom: 6 }}>Bank Account Number</Text>
                            <TextInput
                                value={bankAccountNumber}
                                onChangeText={setBankAccountNumber}
                                keyboardType="number-pad"
                                placeholder="Enter bank account number"
                                placeholderTextColor={theme.textMuted}
                                style={inputStyle}
                            />
                        </View>

                        <View>
                            <Text style={{ fontSize: 12, fontWeight: '700', color: theme.textSecondary, marginBottom: 6 }}>IFSC Code</Text>
                            <TextInput
                                value={ifscCode}
                                onChangeText={(v) => setIfscCode(v.toUpperCase())}
                                autoCapitalize="characters"
                                maxLength={11}
                                placeholder="e.g., SBIN0001234"
                                placeholderTextColor={theme.textMuted}
                                style={inputStyle}
                            />
                        </View>
                    </View>

                    <TouchableOpacity
                        onPress={handleSave}
                        disabled={saving}
                        style={{
                            backgroundColor: '#2563EB',
                            paddingVertical: 15,
                            borderRadius: 16,
                            alignItems: 'center',
                            justifyContent: 'center',
                            flexDirection: 'row',
                            gap: 8
                        }}
                    >
                        {saving ? (
                            <ActivityIndicator size="small" color="#FFF" />
                        ) : (
                            <>
                                <Ionicons name="checkmark-circle" size={20} color="#FFF" />
                                <Text style={{ color: '#FFF', fontSize: 15, fontWeight: '800' }}>Save Withdrawal Settings</Text>
                            </>
                        )}
                    </TouchableOpacity>
                </ScrollView>
            )}
        </SafeAreaView>
    );
};

export default WithdrawalSettingsScreen;
