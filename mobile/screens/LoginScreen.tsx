import React, { useState } from 'react';
import {
  KeyboardAvoidingView,
  Platform,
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
import { MobileUserRole } from '../types/reseller-api';

export interface MobileSession {
  role: MobileUserRole;
  apiOrigin: string;
  token: string;
  resellerId?: number;
  tenantId?: number;
}

interface LoginScreenProps {
  onAuthenticated: (session: MobileSession) => void;
}

function isValidHttpUrl(value: string): boolean {
  return /^https?:\/\/[^/\s]+/i.test(value.trim());
}

export const LoginScreen: React.FC<LoginScreenProps> = ({ onAuthenticated }) => {
  const [role, setRole] = useState<MobileUserRole>('subscriber');
  const [apiOrigin, setApiOrigin] = useState<string>(api.getApiOrigin());
  const [token, setToken] = useState<string>('');
  const [showToken, setShowToken] = useState<boolean>(false);
  const [resellerIdInput, setResellerIdInput] = useState<string>('');
  const [tenantIdInput, setTenantIdInput] = useState<string>('');
  const [error, setError] = useState<string | null>(null);

  const handleSubmit = () => {
    setError(null);

    const cleanOrigin = apiOrigin.trim().replace(/\/+$/, '');
    if (!isValidHttpUrl(cleanOrigin)) {
      setError('Enter a valid API base URL starting with http:// or https://.');
      return;
    }

    const cleanToken = token.trim();
    if (cleanToken.length < 8) {
      setError('Enter a valid Bearer API token (minimum 8 characters).');
      return;
    }

    let resellerId: number | undefined;
    let tenantId: number | undefined;

    if (role === 'reseller') {
      const parsedReseller = Number(resellerIdInput.trim());
      if (!Number.isInteger(parsedReseller) || parsedReseller <= 0) {
        setError('Reseller ID must be a positive whole number.');
        return;
      }
      resellerId = parsedReseller;

      const cleanTenant = tenantIdInput.trim();
      if (cleanTenant.length > 0) {
        const parsedTenant = Number(cleanTenant);
        if (!Number.isInteger(parsedTenant) || parsedTenant <= 0) {
          setError('Tenant ID must be a positive whole number when provided.');
          return;
        }
        tenantId = parsedTenant;
      }
    }

    api.setBaseUrl(cleanOrigin);
    api.setAuthToken(cleanToken);

    onAuthenticated({
      role,
      apiOrigin: api.getApiOrigin(),
      token: cleanToken,
      resellerId,
      tenantId,
    });
  };

  return (
    <SafeAreaView style={styles.container}>
      <StatusBar barStyle="light-content" />
      <KeyboardAvoidingView
        style={styles.flex}
        behavior={Platform.OS === 'ios' ? 'padding' : undefined}
      >
        <ScrollView contentContainerStyle={styles.scrollContent} keyboardShouldPersistTaps="handled">
          <View style={styles.brandHeader}>
            <Text style={styles.brandEyebrow}>CARRIER BSS / OSS</Text>
            <Text style={styles.brandTitle}>Mobile Portal Sign In</Text>
            <Text style={styles.brandSubtitle}>
              Authenticate with a backend-issued Bearer API token and select your portal role.
            </Text>
          </View>

          <View style={styles.card}>
            <Text style={styles.label}>Portal Mode</Text>
            <View style={styles.roleRow}>
              <TouchableOpacity
                style={[styles.roleButton, role === 'subscriber' && styles.roleButtonActive]}
                onPress={() => {
                  setRole('subscriber');
                  setError(null);
                }}
              >
                <Text style={[styles.roleButtonText, role === 'subscriber' && styles.roleButtonTextActive]}>
                  Subscriber
                </Text>
              </TouchableOpacity>
              <TouchableOpacity
                style={[styles.roleButton, role === 'reseller' && styles.roleButtonActive]}
                onPress={() => {
                  setRole('reseller');
                  setError(null);
                }}
              >
                <Text style={[styles.roleButtonText, role === 'reseller' && styles.roleButtonTextActive]}>
                  Reseller Agent
                </Text>
              </TouchableOpacity>
            </View>

            <Text style={styles.label}>API Base URL</Text>
            <TextInput
              style={styles.input}
              value={apiOrigin}
              onChangeText={setApiOrigin}
              placeholder="https://billing.example.com"
              placeholderTextColor="#64748b"
              autoCapitalize="none"
              autoCorrect={false}
              keyboardType="url"
            />
            <Text style={styles.helperText}>
              Defaults from EXPO_PUBLIC_API_URL when configured.
            </Text>

            <View style={styles.labelRow}>
              <Text style={styles.label}>Bearer API Token</Text>
              <TouchableOpacity onPress={() => setShowToken((prev) => !prev)}>
                <Text style={styles.toggleText}>{showToken ? 'Hide' : 'Show'}</Text>
              </TouchableOpacity>
            </View>
            <TextInput
              style={styles.input}
              value={token}
              onChangeText={setToken}
              placeholder="Paste issued API token"
              placeholderTextColor="#64748b"
              autoCapitalize="none"
              autoCorrect={false}
              secureTextEntry={!showToken}
            />

            {role === 'reseller' && (
              <>
                <Text style={styles.label}>Reseller ID</Text>
                <TextInput
                  style={styles.input}
                  value={resellerIdInput}
                  onChangeText={setResellerIdInput}
                  placeholder="e.g. 101"
                  placeholderTextColor="#64748b"
                  keyboardType="number-pad"
                />

                <Text style={styles.label}>Tenant ID (optional)</Text>
                <TextInput
                  style={styles.input}
                  value={tenantIdInput}
                  onChangeText={setTenantIdInput}
                  placeholder="Derived from token if omitted"
                  placeholderTextColor="#64748b"
                  keyboardType="number-pad"
                />
              </>
            )}

            {error && (
              <View style={styles.errorBox}>
                <Text style={styles.errorText}>{error}</Text>
              </View>
            )}

            <TouchableOpacity style={styles.submitButton} onPress={handleSubmit}>
              <Text style={styles.submitButtonText}>
                {role === 'reseller' ? 'Open Reseller Console' : 'Open Self-Care Dashboard'}
              </Text>
            </TouchableOpacity>
          </View>
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
};

const styles = StyleSheet.create({
  flex: {
    flex: 1,
  },
  container: {
    flex: 1,
    backgroundColor: '#020617',
  },
  scrollContent: {
    flexGrow: 1,
    justifyContent: 'center',
    padding: 20,
  },
  brandHeader: {
    marginBottom: 20,
  },
  brandEyebrow: {
    color: '#3b82f6',
    fontSize: 12,
    fontWeight: '700',
    letterSpacing: 1.2,
  },
  brandTitle: {
    color: '#f8fafc',
    fontSize: 28,
    fontWeight: '800',
    marginTop: 4,
  },
  brandSubtitle: {
    color: '#94a3b8',
    fontSize: 13,
    lineHeight: 19,
    marginTop: 6,
  },
  card: {
    backgroundColor: '#0f172a',
    borderRadius: 16,
    borderWidth: 1,
    borderColor: '#1e293b',
    padding: 18,
  },
  labelRow: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  label: {
    color: '#cbd5e1',
    fontSize: 12,
    fontWeight: '600',
    marginTop: 14,
    marginBottom: 6,
  },
  toggleText: {
    color: '#60a5fa',
    fontSize: 12,
    fontWeight: '600',
    marginTop: 14,
    marginBottom: 6,
  },
  roleRow: {
    flexDirection: 'row',
    gap: 10,
  },
  roleButton: {
    flex: 1,
    borderRadius: 10,
    borderWidth: 1,
    borderColor: '#334155',
    backgroundColor: '#020617',
    paddingVertical: 12,
    alignItems: 'center',
  },
  roleButtonActive: {
    backgroundColor: '#1d4ed8',
    borderColor: '#3b82f6',
  },
  roleButtonText: {
    color: '#94a3b8',
    fontSize: 13,
    fontWeight: '700',
  },
  roleButtonTextActive: {
    color: '#f8fafc',
  },
  input: {
    backgroundColor: '#020617',
    borderColor: '#334155',
    borderWidth: 1,
    borderRadius: 10,
    color: '#f8fafc',
    paddingHorizontal: 12,
    paddingVertical: 11,
    fontSize: 14,
  },
  helperText: {
    color: '#64748b',
    fontSize: 11,
    marginTop: 4,
  },
  errorBox: {
    backgroundColor: '#7f1d1d55',
    borderColor: '#ef4444',
    borderWidth: 1,
    borderRadius: 10,
    padding: 10,
    marginTop: 14,
  },
  errorText: {
    color: '#fecaca',
    fontSize: 12,
  },
  submitButton: {
    backgroundColor: '#2563eb',
    borderRadius: 12,
    paddingVertical: 14,
    alignItems: 'center',
    marginTop: 18,
  },
  submitButtonText: {
    color: '#f8fafc',
    fontSize: 14,
    fontWeight: '700',
  },
});
