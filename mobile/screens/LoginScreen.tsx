import React, { useState } from 'react';
import {
  ActivityIndicator,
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
  userName?: string;
  userEmail?: string;
}

interface LoginScreenProps {
  onAuthenticated: (session: MobileSession) => void;
}

type AuthMode = 'credentials' | 'token';

function isValidHttpUrl(value: string): boolean {
  return /^https?:\/\/[^/\s]+/i.test(value.trim());
}

export const LoginScreen: React.FC<LoginScreenProps> = ({ onAuthenticated }) => {
  const [authMode, setAuthMode] = useState<AuthMode>('credentials');
  const [apiOrigin, setApiOrigin] = useState<string>(api.getApiOrigin());

  // Standard email/password mode
  const [email, setEmail] = useState<string>('');
  const [password, setPassword] = useState<string>('');
  const [showPassword, setShowPassword] = useState<boolean>(false);
  const [submitting, setSubmitting] = useState<boolean>(false);

  // Optional pre-issued Bearer token mode
  const [role, setRole] = useState<MobileUserRole>('subscriber');
  const [token, setToken] = useState<string>('');
  const [showToken, setShowToken] = useState<boolean>(false);
  const [resellerIdInput, setResellerIdInput] = useState<string>('');
  const [tenantIdInput, setTenantIdInput] = useState<string>('');

  const [error, setError] = useState<string | null>(null);

  const handleCredentialLogin = async () => {
    setError(null);

    const cleanOrigin = apiOrigin.trim().replace(/\/+$/, '');
    if (!isValidHttpUrl(cleanOrigin)) {
      setError('Enter a valid API base URL starting with http:// or https://.');
      return;
    }

    const cleanEmail = email.trim();
    if (!cleanEmail || !cleanEmail.includes('@')) {
      setError('Enter a valid email address.');
      return;
    }

    if (password.length === 0) {
      setError('Enter your password.');
      return;
    }

    api.setBaseUrl(cleanOrigin);
    setSubmitting(true);

    try {
      const res = await api.login({
        email: cleanEmail,
        password,
        device_name: `carrier-mobile-${Platform.OS}`,
      });

      const derivedRole: MobileUserRole =
        res.user.role === 'ResellerAgent' ? 'reseller' : 'subscriber';

      onAuthenticated({
        role: derivedRole,
        apiOrigin: api.getApiOrigin(),
        token: res.token,
        resellerId: derivedRole === 'reseller' ? res.user.id : undefined,
        tenantId: res.user.tenant_id ?? undefined,
        userName: res.user.name,
        userEmail: res.user.email,
      });
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Sign in failed.');
    } finally {
      setSubmitting(false);
    }
  };

  const handleTokenLogin = () => {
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

  const handleSubmit = () => {
    if (authMode === 'credentials') {
      void handleCredentialLogin();
    } else {
      handleTokenLogin();
    }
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
              Sign in with your account credentials or switch to a pre-issued Bearer API token.
            </Text>
          </View>

          <View style={styles.card}>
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

            <View style={styles.modeToggleRow}>
              <TouchableOpacity
                style={[styles.modeTab, authMode === 'credentials' && styles.modeTabActive]}
                onPress={() => {
                  setAuthMode('credentials');
                  setError(null);
                }}
              >
                <Text
                  style={[
                    styles.modeTabText,
                    authMode === 'credentials' && styles.modeTabTextActive,
                  ]}
                >
                  Email & Password
                </Text>
              </TouchableOpacity>
              <TouchableOpacity
                style={[styles.modeTab, authMode === 'token' && styles.modeTabActive]}
                onPress={() => {
                  setAuthMode('token');
                  setError(null);
                }}
              >
                <Text style={[styles.modeTabText, authMode === 'token' && styles.modeTabTextActive]}>
                  Use Pre-Issued API Token
                </Text>
              </TouchableOpacity>
            </View>

            {authMode === 'credentials' ? (
              <>
                <Text style={styles.label}>Email Address</Text>
                <TextInput
                  style={styles.input}
                  value={email}
                  onChangeText={setEmail}
                  placeholder="agent@isp.example"
                  placeholderTextColor="#64748b"
                  autoCapitalize="none"
                  autoCorrect={false}
                  keyboardType="email-address"
                />

                <View style={styles.labelRow}>
                  <Text style={styles.label}>Password</Text>
                  <TouchableOpacity onPress={() => setShowPassword((prev) => !prev)}>
                    <Text style={styles.toggleText}>{showPassword ? 'Hide' : 'Show'}</Text>
                  </TouchableOpacity>
                </View>
                <TextInput
                  style={styles.input}
                  value={password}
                  onChangeText={setPassword}
                  placeholder="Enter your password"
                  placeholderTextColor="#64748b"
                  autoCapitalize="none"
                  autoCorrect={false}
                  secureTextEntry={!showPassword}
                />
              </>
            ) : (
              <>
                <Text style={styles.label}>Portal Mode</Text>
                <View style={styles.roleRow}>
                  <TouchableOpacity
                    style={[styles.roleButton, role === 'subscriber' && styles.roleButtonActive]}
                    onPress={() => {
                      setRole('subscriber');
                      setError(null);
                    }}
                  >
                    <Text
                      style={[
                        styles.roleButtonText,
                        role === 'subscriber' && styles.roleButtonTextActive,
                      ]}
                    >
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
                    <Text
                      style={[
                        styles.roleButtonText,
                        role === 'reseller' && styles.roleButtonTextActive,
                      ]}
                    >
                      Reseller Agent
                    </Text>
                  </TouchableOpacity>
                </View>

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
              </>
            )}

            {error && (
              <View style={styles.errorBox}>
                <Text style={styles.errorText}>{error}</Text>
              </View>
            )}

            <TouchableOpacity
              style={[styles.submitButton, submitting && styles.buttonDisabled]}
              onPress={handleSubmit}
              disabled={submitting}
            >
              {submitting ? (
                <ActivityIndicator color="#f8fafc" />
              ) : (
                <Text style={styles.submitButtonText}>
                  {authMode === 'credentials'
                    ? 'Sign In'
                    : role === 'reseller'
                      ? 'Open Reseller Console'
                      : 'Open Self-Care Dashboard'}
                </Text>
              )}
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
  modeToggleRow: {
    flexDirection: 'row',
    gap: 8,
    marginTop: 16,
  },
  modeTab: {
    flex: 1,
    borderRadius: 10,
    borderWidth: 1,
    borderColor: '#334155',
    backgroundColor: '#020617',
    paddingVertical: 10,
    paddingHorizontal: 8,
    alignItems: 'center',
  },
  modeTabActive: {
    backgroundColor: '#1e3a8a',
    borderColor: '#3b82f6',
  },
  modeTabText: {
    color: '#94a3b8',
    fontSize: 11,
    fontWeight: '700',
    textAlign: 'center',
  },
  modeTabTextActive: {
    color: '#f8fafc',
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
  buttonDisabled: {
    opacity: 0.65,
  },
  submitButtonText: {
    color: '#f8fafc',
    fontSize: 14,
    fontWeight: '700',
  },
});
