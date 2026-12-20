import React, { useCallback, useEffect, useState } from 'react';
import {
  ActivityIndicator,
  RefreshControl,
  SafeAreaView,
  ScrollView,
  StatusBar,
  StyleSheet,
  Text,
  TextInput,
  TouchableOpacity,
  View,
} from 'react-native';
import { api } from '../services/api';
import { ResellerTransaction, ResellerWallet } from '../types/reseller-api';

interface ResellerDashboardScreenProps {
  resellerId: number;
  tenantId?: number;
  onLogout: () => void;
}

function formatBdt(amount: number): string {
  return `BDT ${Number(amount).toLocaleString('en-US', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })}`;
}

export const ResellerDashboardScreen: React.FC<ResellerDashboardScreenProps> = ({
  resellerId,
  tenantId,
  onLogout,
}) => {
  const [wallet, setWallet] = useState<ResellerWallet | null>(null);
  const [transactions, setTransactions] = useState<ResellerTransaction[]>([]);
  const [loading, setLoading] = useState<boolean>(true);
  const [refreshing, setRefreshing] = useState<boolean>(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  // Quick Subscriber Activation form state
  const [activateSubId, setActivateSubId] = useState<string>('');
  const [activateAmount, setActivateAmount] = useState<string>('');
  const [activating, setActivating] = useState<boolean>(false);
  const [activateError, setActivateError] = useState<string | null>(null);

  // Wallet Top-Up form state
  const [topupAmount, setTopupAmount] = useState<string>('');
  const [topupReference, setTopupReference] = useState<string>('');
  const [topupDescription, setTopupDescription] = useState<string>('');
  const [toppingUp, setToppingUp] = useState<boolean>(false);
  const [topupError, setTopupError] = useState<string | null>(null);

  const loadResellerData = useCallback(async () => {
    try {
      setError(null);
      const walletRes = await api.getResellerWallet(resellerId, tenantId);
      setWallet(walletRes.data);

      const txRes = await api.getResellerTransactions(walletRes.data.wallet_id);
      setTransactions(Array.isArray(txRes.data) ? txRes.data : []);
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Failed to load reseller wallet data.');
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, [resellerId, tenantId]);

  useEffect(() => {
    loadResellerData();
  }, [loadResellerData]);

  const onRefresh = () => {
    setRefreshing(true);
    setNotice(null);
    loadResellerData();
  };

  const handleActivateSubscriber = async () => {
    setActivateError(null);
    setNotice(null);

    if (!wallet) {
      setActivateError('Wallet is not loaded yet.');
      return;
    }

    const cleanSubId = activateSubId.trim();
    if (cleanSubId.length === 0) {
      setActivateError('Subscriber ID is required.');
      return;
    }

    const parsedAmount = Number(activateAmount.trim());
    if (!Number.isFinite(parsedAmount) || parsedAmount < 1) {
      setActivateError('Plan amount must be at least BDT 1.00.');
      return;
    }

    setActivating(true);
    try {
      const res = await api.debitResellerActivation(wallet.wallet_id, {
        subscriber_id: cleanSubId,
        plan_amount_bdt: parsedAmount,
      });
      setActivateSubId('');
      setActivateAmount('');
      setNotice(
        `Activated subscriber ${cleanSubId}. New balance: ${formatBdt(res.data.balance_after_bdt)}.`
      );
      await loadResellerData();
    } catch (err: unknown) {
      setActivateError(
        err instanceof Error ? err.message : 'Subscriber activation failed.'
      );
    } finally {
      setActivating(false);
    }
  };

  const handleTopupWallet = async () => {
    setTopupError(null);
    setNotice(null);

    if (!wallet) {
      setTopupError('Wallet is not loaded yet.');
      return;
    }

    const parsedAmount = Number(topupAmount.trim());
    if (!Number.isFinite(parsedAmount) || parsedAmount < 1) {
      setTopupError('Top-up amount must be at least BDT 1.00.');
      return;
    }

    const cleanRef = topupReference.trim();
    if (cleanRef.length < 3) {
      setTopupError('Reference ID is required (minimum 3 characters).');
      return;
    }

    setToppingUp(true);
    try {
      const res = await api.topupResellerWallet(wallet.wallet_id, {
        amount_bdt: parsedAmount,
        reference_id: cleanRef,
        description: topupDescription.trim() || undefined,
      });
      setTopupAmount('');
      setTopupReference('');
      setTopupDescription('');
      setNotice(
        `Wallet credited ${formatBdt(parsedAmount)}. New balance: ${formatBdt(res.data.balance_after_bdt)}.`
      );
      await loadResellerData();
    } catch (err: unknown) {
      setTopupError(err instanceof Error ? err.message : 'Wallet top-up failed.');
    } finally {
      setToppingUp(false);
    }
  };

  if (loading) {
    return (
      <SafeAreaView style={styles.centerContainer}>
        <ActivityIndicator size="large" color="#3b82f6" />
        <Text style={styles.loadingText}>Loading Reseller Wallet...</Text>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={styles.container}>
      <StatusBar barStyle="light-content" />
      <ScrollView
        contentContainerStyle={styles.scrollContent}
        refreshControl={
          <RefreshControl refreshing={refreshing} onRefresh={onRefresh} tintColor="#3b82f6" />
        }
        keyboardShouldPersistTaps="handled"
      >
        {/* Header */}
        <View style={styles.headerCard}>
          <View style={styles.headerLeft}>
            <Text style={styles.eyebrow}>RESELLER AGENT CONSOLE</Text>
            <Text style={styles.title}>Reseller #{resellerId}</Text>
            <Text style={styles.metaText}>
              Wallet: {wallet?.wallet_id ?? 'Unavailable'}
            </Text>
          </View>
          <TouchableOpacity style={styles.logoutButton} onPress={onLogout}>
            <Text style={styles.logoutText}>Sign Out</Text>
          </TouchableOpacity>
        </View>

        {error && (
          <View style={styles.errorBanner}>
            <Text style={styles.errorText}>{error}</Text>
          </View>
        )}

        {notice && (
          <View style={styles.successBanner}>
            <Text style={styles.successText}>{notice}</Text>
          </View>
        )}

        {/* Wallet Summary */}
        <View style={styles.card}>
          <View style={styles.cardHeaderRow}>
            <Text style={styles.cardTitle}>Prepaid Wallet Balance</Text>
            <View
              style={[
                styles.statusPill,
                wallet?.status === 'active' ? styles.activePill : styles.inactivePill,
              ]}
            >
              <Text style={styles.statusPillText}>
                {(wallet?.status ?? 'UNKNOWN').toUpperCase()}
              </Text>
            </View>
          </View>
          <Text style={styles.balanceValue}>
            {formatBdt(wallet?.balance_bdt ?? 0)}
          </Text>
          <View style={styles.metricsRow}>
            <View style={styles.metricBox}>
              <Text style={styles.metricLabel}>Credit Limit</Text>
              <Text style={styles.metricValue}>
                {formatBdt(wallet?.credit_limit_bdt ?? 0)}
              </Text>
            </View>
            <View style={styles.metricBox}>
              <Text style={styles.metricLabel}>Commission</Text>
              <Text style={styles.metricValue}>
                {Number(wallet?.commission_rate_pct ?? 0).toFixed(2)}%
              </Text>
            </View>
          </View>
        </View>

        {/* Quick Subscriber Activation */}
        <View style={styles.card}>
          <Text style={styles.cardTitle}>Quick Subscriber Activation</Text>
          <Text style={styles.cardSubtitle}>
            Debits your prepaid wallet to activate a subscriber package.
          </Text>

          <Text style={styles.label}>Subscriber ID</Text>
          <TextInput
            style={styles.input}
            value={activateSubId}
            onChangeText={setActivateSubId}
            placeholder="Subscriber UUID or ID"
            placeholderTextColor="#64748b"
            autoCapitalize="none"
            autoCorrect={false}
          />

          <Text style={styles.label}>Plan Amount (BDT)</Text>
          <TextInput
            style={styles.input}
            value={activateAmount}
            onChangeText={setActivateAmount}
            placeholder="e.g. 1000"
            placeholderTextColor="#64748b"
            keyboardType="decimal-pad"
          />

          {activateError && (
            <View style={styles.inlineError}>
              <Text style={styles.errorText}>{activateError}</Text>
            </View>
          )}

          <TouchableOpacity
            style={[styles.primaryButton, activating && styles.buttonDisabled]}
            onPress={handleActivateSubscriber}
            disabled={activating}
          >
            <Text style={styles.primaryButtonText}>
              {activating ? 'Activating...' : 'Debit & Activate Subscriber'}
            </Text>
          </TouchableOpacity>
        </View>

        {/* Wallet Top-Up */}
        <View style={styles.card}>
          <Text style={styles.cardTitle}>Wallet Top-Up</Text>
          <Text style={styles.cardSubtitle}>
            Credit wallet with a verified payment or deposit reference.
          </Text>

          <Text style={styles.label}>Amount (BDT)</Text>
          <TextInput
            style={styles.input}
            value={topupAmount}
            onChangeText={setTopupAmount}
            placeholder="e.g. 5000"
            placeholderTextColor="#64748b"
            keyboardType="decimal-pad"
          />

          <Text style={styles.label}>Reference ID</Text>
          <TextInput
            style={styles.input}
            value={topupReference}
            onChangeText={setTopupReference}
            placeholder="e.g. BKASH-TRX-9001"
            placeholderTextColor="#64748b"
            autoCapitalize="characters"
            autoCorrect={false}
          />

          <Text style={styles.label}>Description (optional)</Text>
          <TextInput
            style={styles.input}
            value={topupDescription}
            onChangeText={setTopupDescription}
            placeholder="Prepaid wallet deposit"
            placeholderTextColor="#64748b"
          />

          {topupError && (
            <View style={styles.inlineError}>
              <Text style={styles.errorText}>{topupError}</Text>
            </View>
          )}

          <TouchableOpacity
            style={[styles.secondaryButton, toppingUp && styles.buttonDisabled]}
            onPress={handleTopupWallet}
            disabled={toppingUp}
          >
            <Text style={styles.secondaryButtonText}>
              {toppingUp ? 'Submitting...' : 'Credit Wallet'}
            </Text>
          </TouchableOpacity>
        </View>

        {/* Recent Transactions */}
        <View style={styles.card}>
          <Text style={styles.cardTitle}>Recent Transactions</Text>
          {transactions.length === 0 ? (
            <Text style={styles.emptyText}>No wallet transactions recorded yet.</Text>
          ) : (
            transactions.map((tx) => {
              const isCredit = tx.type.toLowerCase().includes('topup') || tx.type.toLowerCase().includes('credit');
              return (
                <View key={tx.transaction_id} style={styles.txRow}>
                  <View style={styles.txLeft}>
                    <Text style={styles.txType}>
                      {tx.type.replace(/_/g, ' ').toUpperCase()}
                    </Text>
                    <Text style={styles.txMeta}>
                      Ref: {tx.reference_id ?? '—'}
                      {tx.description ? ` • ${tx.description}` : ''}
                    </Text>
                    <Text style={styles.txMeta}>
                      {tx.created_at ? new Date(tx.created_at).toLocaleString() : 'Pending timestamp'}
                    </Text>
                  </View>
                  <View style={styles.txRight}>
                    <Text style={[styles.txAmount, isCredit ? styles.txCredit : styles.txDebit]}>
                      {isCredit ? '+' : '-'}
                      {formatBdt(Math.abs(tx.amount_bdt))}
                    </Text>
                    <Text style={styles.txBalance}>
                      Bal: {formatBdt(tx.balance_after_bdt)}
                    </Text>
                  </View>
                </View>
              );
            })
          )}
        </View>
      </ScrollView>
    </SafeAreaView>
  );
};

const styles = StyleSheet.create({
  container: {
    flex: 1,
    backgroundColor: '#020617',
  },
  centerContainer: {
    flex: 1,
    backgroundColor: '#020617',
    justifyContent: 'center',
    alignItems: 'center',
  },
  loadingText: {
    marginTop: 12,
    color: '#94a3b8',
    fontSize: 14,
  },
  scrollContent: {
    padding: 16,
    paddingBottom: 40,
  },
  headerCard: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    backgroundColor: '#0f172a',
    borderRadius: 16,
    padding: 16,
    marginBottom: 12,
    borderWidth: 1,
    borderColor: '#1e293b',
  },
  headerLeft: {
    flex: 1,
    marginRight: 12,
  },
  eyebrow: {
    fontSize: 11,
    fontWeight: '700',
    color: '#3b82f6',
    letterSpacing: 1,
  },
  title: {
    fontSize: 22,
    fontWeight: '800',
    color: '#f8fafc',
    marginTop: 2,
  },
  metaText: {
    fontSize: 11,
    color: '#64748b',
    marginTop: 4,
  },
  logoutButton: {
    backgroundColor: '#1e293b',
    borderColor: '#334155',
    borderWidth: 1,
    borderRadius: 10,
    paddingHorizontal: 12,
    paddingVertical: 8,
  },
  logoutText: {
    color: '#e2e8f0',
    fontSize: 12,
    fontWeight: '600',
  },
  card: {
    backgroundColor: '#0f172a',
    borderRadius: 16,
    padding: 16,
    marginBottom: 12,
    borderWidth: 1,
    borderColor: '#1e293b',
  },
  cardHeaderRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  cardTitle: {
    fontSize: 15,
    fontWeight: '700',
    color: '#f8fafc',
  },
  cardSubtitle: {
    fontSize: 12,
    color: '#94a3b8',
    marginTop: 4,
  },
  statusPill: {
    paddingHorizontal: 10,
    paddingVertical: 4,
    borderRadius: 12,
  },
  activePill: {
    backgroundColor: '#064e3b',
  },
  inactivePill: {
    backgroundColor: '#7f1d1d',
  },
  statusPillText: {
    fontSize: 10,
    fontWeight: '700',
    color: '#6ee7b7',
  },
  balanceValue: {
    fontSize: 28,
    fontWeight: '800',
    color: '#f8fafc',
    marginTop: 10,
  },
  metricsRow: {
    flexDirection: 'row',
    gap: 10,
    marginTop: 12,
  },
  metricBox: {
    flex: 1,
    backgroundColor: '#020617',
    borderRadius: 10,
    borderWidth: 1,
    borderColor: '#1e293b',
    padding: 10,
  },
  metricLabel: {
    fontSize: 11,
    color: '#94a3b8',
  },
  metricValue: {
    fontSize: 13,
    fontWeight: '700',
    color: '#e2e8f0',
    marginTop: 4,
  },
  label: {
    color: '#cbd5e1',
    fontSize: 12,
    fontWeight: '600',
    marginTop: 12,
    marginBottom: 6,
  },
  input: {
    backgroundColor: '#020617',
    borderColor: '#334155',
    borderWidth: 1,
    borderRadius: 10,
    color: '#f8fafc',
    paddingHorizontal: 12,
    paddingVertical: 10,
    fontSize: 14,
  },
  primaryButton: {
    backgroundColor: '#2563eb',
    borderRadius: 10,
    paddingVertical: 12,
    alignItems: 'center',
    marginTop: 14,
  },
  primaryButtonText: {
    color: '#f8fafc',
    fontSize: 13,
    fontWeight: '700',
  },
  secondaryButton: {
    backgroundColor: '#065f46',
    borderRadius: 10,
    paddingVertical: 12,
    alignItems: 'center',
    marginTop: 14,
  },
  secondaryButtonText: {
    color: '#ecfdf5',
    fontSize: 13,
    fontWeight: '700',
  },
  buttonDisabled: {
    opacity: 0.6,
  },
  errorBanner: {
    backgroundColor: '#7f1d1d55',
    borderColor: '#ef4444',
    borderWidth: 1,
    borderRadius: 10,
    padding: 10,
    marginBottom: 12,
  },
  inlineError: {
    backgroundColor: '#7f1d1d55',
    borderColor: '#ef4444',
    borderWidth: 1,
    borderRadius: 8,
    padding: 8,
    marginTop: 10,
  },
  errorText: {
    color: '#fecaca',
    fontSize: 12,
  },
  successBanner: {
    backgroundColor: '#064e3b88',
    borderColor: '#10b981',
    borderWidth: 1,
    borderRadius: 10,
    padding: 10,
    marginBottom: 12,
  },
  successText: {
    color: '#a7f3d0',
    fontSize: 12,
  },
  emptyText: {
    color: '#64748b',
    fontSize: 12,
    marginTop: 10,
  },
  txRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    borderTopWidth: 1,
    borderTopColor: '#1e293b',
    paddingTop: 10,
    marginTop: 10,
  },
  txLeft: {
    flex: 1,
    marginRight: 10,
  },
  txRight: {
    alignItems: 'flex-end',
  },
  txType: {
    color: '#e2e8f0',
    fontSize: 12,
    fontWeight: '700',
  },
  txMeta: {
    color: '#94a3b8',
    fontSize: 11,
    marginTop: 2,
  },
  txAmount: {
    fontSize: 12,
    fontWeight: '700',
  },
  txCredit: {
    color: '#34d399',
  },
  txDebit: {
    color: '#f87171',
  },
  txBalance: {
    color: '#94a3b8',
    fontSize: 10,
    marginTop: 2,
  },
});
