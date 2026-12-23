/**
 * Reseller Mobile API Contracts
 * Matches backend App\Http\Controllers\Api\V1\CommercialAndResellerController
 * and App\Models\ResellerWallet / App\Models\ResellerTransaction.
 */

export type MobileUserRole = 'subscriber' | 'reseller';

export interface AuthUser {
  id: number;
  name: string;
  email: string;
  role: string | null;
  tenant_id: number | null;
}

export interface AuthLoginRequest {
  email: string;
  password: string;
  device_name?: string;
}

export interface AuthLoginResponse {
  token: string;
  token_type: 'Bearer';
  user: AuthUser;
}

export interface AuthMeResponse {
  user: AuthUser;
}

export interface AuthLogoutResponse {
  status: 'success';
  message: string;
}

export interface ResellerWallet {
  wallet_id: string;
  tenant_id: number;
  reseller_id: number;
  balance_bdt: number;
  credit_limit_bdt: number;
  commission_rate_pct: number;
  status: string;
  updated_at: string | null;
}

export interface ResellerTransaction {
  transaction_id: string;
  wallet_id: string;
  tenant_id: number;
  type: string;
  amount_bdt: number;
  balance_after_bdt: number;
  reference_id: string | null;
  description: string | null;
  created_at: string | null;
}

export interface ResellerWalletResponse {
  status: 'success';
  data: ResellerWallet;
}

export interface ResellerTransactionsResponse {
  status: 'success';
  data: ResellerTransaction[];
}

export interface ResellerTransactionResponse {
  status: 'success';
  data: ResellerTransaction;
}

export interface ResellerTopupRequest {
  amount_bdt: number;
  reference_id: string;
  description?: string;
}

export interface ResellerActivationRequest {
  subscriber_id: string;
  plan_amount_bdt: number;
}
