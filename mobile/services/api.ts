/**
 * Carrier Mobile API Client
 * Manages communication with backend:
 *  - /api/v1/mobile/selfcare/* (Subscriber Self-Care)
 *  - /api/v1/reseller/* (Reseller Prepaid Wallet & Activation)
 *
 * Configure base origin via EXPO_PUBLIC_API_URL (e.g. https://billing.example.com).
 */

import {
  SubscriberProfileResponse,
  BandwidthUsageResponse,
  OntDiagnosticsResponse,
  SpeedBoostRequest,
  SpeedBoostResponse,
  DeviceRegistrationRequest,
} from '../types/selfcare-api';
import {
  AuthLoginRequest,
  AuthLoginResponse,
  AuthLogoutResponse,
  AuthMeResponse,
  ResellerWalletResponse,
  ResellerTransactionsResponse,
  ResellerTransactionResponse,
  ResellerTopupRequest,
  ResellerActivationRequest,
} from '../types/reseller-api';

const DEFAULT_API_ORIGIN = 'http://localhost:8000';

function normalizeOrigin(rawUrl: string): string {
  const trimmed = rawUrl.trim().replace(/\/+$/, '');
  return trimmed
    .replace(/\/api\/v1\/mobile\/selfcare$/i, '')
    .replace(/\/api\/v1\/reseller$/i, '')
    .replace(/\/api\/v1$/i, '');
}

function resolveEnvApiOrigin(): string {
  const envUrl =
    typeof process !== 'undefined' && process.env
      ? process.env.EXPO_PUBLIC_API_URL
      : undefined;

  return envUrl && envUrl.trim().length > 0
    ? normalizeOrigin(envUrl)
    : DEFAULT_API_ORIGIN;
}

export class SelfCareApiClient {
  private apiOrigin: string;
  private authToken: string | null;

  constructor(baseUrl?: string, authToken: string | null = null) {
    this.apiOrigin = baseUrl ? normalizeOrigin(baseUrl) : resolveEnvApiOrigin();
    this.authToken = authToken;
  }

  public getApiOrigin(): string {
    return this.apiOrigin;
  }

  public getBaseUrl(): string {
    return `${this.apiOrigin}/api/v1/mobile/selfcare`;
  }

  public getResellerBaseUrl(): string {
    return `${this.apiOrigin}/api/v1/reseller`;
  }

  public getAuthBaseUrl(): string {
    return `${this.apiOrigin}/api/v1/auth`;
  }

  public setBaseUrl(url: string): void {
    this.apiOrigin = normalizeOrigin(url);
  }

  public setAuthToken(token: string | null): void {
    const trimmed = token?.trim() ?? '';
    this.authToken = trimmed.length > 0 ? trimmed : null;
  }

  public getAuthToken(): string | null {
    return this.authToken;
  }

  public buildAuthHeaders(extraHeaders?: HeadersInit): Record<string, string> {
    const headers: Record<string, string> = {
      'Content-Type': 'application/json',
      Accept: 'application/json',
    };

    if (this.authToken) {
      headers.Authorization = `Bearer ${this.authToken}`;
    }

    if (extraHeaders && !Array.isArray(extraHeaders)) {
      Object.entries(extraHeaders as Record<string, string>).forEach(([key, value]) => {
        headers[key] = value;
      });
    }

    return headers;
  }

  private async requestUrl<T>(url: string, options: RequestInit = {}): Promise<T> {
    const response = await fetch(url, {
      ...options,
      headers: this.buildAuthHeaders(options.headers),
    });

    if (!response.ok) {
      const errorBody = await response
        .json()
        .catch(() => ({ message: 'Network request failed' }));
      const message =
        (typeof errorBody?.message === 'string' && errorBody.message) ||
        (typeof errorBody?.error === 'string' && errorBody.error) ||
        `HTTP error ${response.status}`;
      throw new Error(message);
    }

    return (await response.json()) as T;
  }

  private async request<T>(endpoint: string, options: RequestInit = {}): Promise<T> {
    return this.requestUrl<T>(`${this.getBaseUrl()}${endpoint}`, options);
  }

  private async requestReseller<T>(endpoint: string, options: RequestInit = {}): Promise<T> {
    return this.requestUrl<T>(`${this.getResellerBaseUrl()}${endpoint}`, options);
  }

  private async requestAuth<T>(endpoint: string, options: RequestInit = {}): Promise<T> {
    return this.requestUrl<T>(`${this.getAuthBaseUrl()}${endpoint}`, options);
  }

  // --- Token Authentication ---

  /**
   * Authenticates with email + password and stores the returned Bearer token.
   */
  public async login(payload: AuthLoginRequest): Promise<AuthLoginResponse> {
    const res = await this.requestAuth<AuthLoginResponse>('/login', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
    this.setAuthToken(res.token);
    return res;
  }

  /**
   * Returns the authenticated user profile for the active Bearer token.
   */
  public async me(): Promise<AuthMeResponse> {
    return this.requestAuth<AuthMeResponse>('/me');
  }

  /**
   * Revokes the active Bearer token on the backend.
   */
  public async logout(): Promise<AuthLogoutResponse> {
    return this.requestAuth<AuthLogoutResponse>('/logout', {
      method: 'POST',
    });
  }

  // --- Subscriber Self-Care ---

  /**
   * Fetches subscriber profile, package details, and due status
   */
  public async getDashboard(subscriberId?: string): Promise<SubscriberProfileResponse> {
    const query = subscriberId ? `?subscriber_id=${encodeURIComponent(subscriberId)}` : '';
    return this.request<SubscriberProfileResponse>(`/dashboard${query}`);
  }

  /**
   * Fetches real-time FUP bandwidth consumption and daily trend
   */
  public async getUsage(subscriberId?: string): Promise<BandwidthUsageResponse> {
    const query = subscriberId ? `?subscriber_id=${encodeURIComponent(subscriberId)}` : '';
    return this.request<BandwidthUsageResponse>(`/usage${query}`);
  }

  /**
   * Fetches live TR-069 optical light diagnostics and WiFi telemetry
   */
  public async getOpticalDiagnostics(subscriberId?: string): Promise<OntDiagnosticsResponse> {
    const query = subscriberId ? `?subscriber_id=${encodeURIComponent(subscriberId)}` : '';
    return this.request<OntDiagnosticsResponse>(`/optical-diagnostics${query}`);
  }

  /**
   * Requests dynamic Speed Boost turbo multiplier via RFC 5176 CoA
   */
  public async triggerSpeedBoost(payload: SpeedBoostRequest): Promise<SpeedBoostResponse> {
    return this.request<SpeedBoostResponse>('/speed-boost', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }

  /**
   * Registers mobile device push token (FCM v1 / APNs)
   */
  public async registerDevice(
    payload: DeviceRegistrationRequest
  ): Promise<{ status: string; message: string }> {
    return this.request<{ status: string; message: string }>('/device/register', {
      method: 'POST',
      body: JSON.stringify(payload),
    });
  }

  // --- Reseller Prepaid Wallet & Activations ---

  /**
   * Fetches (or initializes) a reseller prepaid wallet by reseller ID.
   */
  public async getResellerWallet(
    resellerId: number,
    tenantId?: number
  ): Promise<ResellerWalletResponse> {
    const query =
      typeof tenantId === 'number' && Number.isInteger(tenantId) && tenantId > 0
        ? `?tenant_id=${encodeURIComponent(String(tenantId))}`
        : '';
    return this.requestReseller<ResellerWalletResponse>(
      `/wallets/${encodeURIComponent(String(resellerId))}${query}`
    );
  }

  /**
   * Lists transactions for a reseller wallet.
   */
  public async getResellerTransactions(
    walletId: string
  ): Promise<ResellerTransactionsResponse> {
    return this.requestReseller<ResellerTransactionsResponse>(
      `/wallets/${encodeURIComponent(walletId)}/transactions`
    );
  }

  /**
   * Credits a reseller prepaid wallet with a top-up reference.
   */
  public async topupResellerWallet(
    walletId: string,
    payload: ResellerTopupRequest
  ): Promise<ResellerTransactionResponse> {
    return this.requestReseller<ResellerTransactionResponse>(
      `/wallets/${encodeURIComponent(walletId)}/topup`,
      {
        method: 'POST',
        body: JSON.stringify(payload),
      }
    );
  }

  /**
   * Debits a reseller wallet to activate a subscriber plan.
   */
  public async debitResellerActivation(
    walletId: string,
    payload: ResellerActivationRequest
  ): Promise<ResellerTransactionResponse> {
    return this.requestReseller<ResellerTransactionResponse>(
      `/wallets/${encodeURIComponent(walletId)}/activate`,
      {
        method: 'POST',
        body: JSON.stringify(payload),
      }
    );
  }
}

export const api = new SelfCareApiClient();
