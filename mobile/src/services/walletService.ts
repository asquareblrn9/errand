import { Platform } from 'react-native';
import api from './api';
import type { ApiResponse } from '../types/api';
import type { WalletData, Transaction, WalletBankAccountStatus } from '../types/wallet';

export type WalletFundingGateway = 'paystack' | 'flutterwave';

export interface FundWalletResult {
  reference: string;
  authorization_url: string;
  access_code?: string;
  provider: WalletFundingGateway;
}

export interface VerifyFundingResult {
  amount?: number;
  reference?: string;
  balance_after?: number;
  already_verified?: boolean;
  status?: 'pending';
}

export interface WithdrawResult {
  withdrawal_id: string;
  amount: number;
  fee: number;
  net_amount: number;
  reference?: string;
  status?: string;
  replayed?: boolean;
}

export interface PublicSettings {
  min_withdrawal: number;
  withdrawal_fee_pct: number;
  withdrawal_fee_cap: number;
}

/** Unique per attempt; the server accepts [A-Za-z0-9_-]{8,100}. */
export function newIdempotencyKey(): string {
  const rand = () => Math.random().toString(36).slice(2, 12);
  return `${Date.now().toString(36)}-${rand()}${rand()}`;
}

export const walletService = {
  get: () => api.get<ApiResponse<WalletData>>('/wallet'),
  // platform tells the backend to use the mobile deep-link completion page
  // (olujise://wallet) instead of the web frontend redirect
  fund: (data: { amount: number; payment_gateway: WalletFundingGateway }) =>
    api.post<ApiResponse<FundWalletResult>>('/wallet/fund', { ...data, platform: Platform.OS }),
  verifyPayment: (reference: string, provider: WalletFundingGateway) =>
    api.post<ApiResponse<VerifyFundingResult>>('/wallet/verify-payment', { reference, provider }),
  transactions: () => api.get<ApiResponse<Transaction[]>>('/wallet/transactions'),
  // Payouts go to the saved verified bank account — no bank fields needed
  // Reuse the same idempotencyKey when retrying one attempt: the server then
  // returns the first result instead of debiting again.
  // 201 = transfer started, 202 = outcome unknown (settled later), 200 = key already used.
  withdraw: (data: { amount: number; provider?: string }, idempotencyKey: string) =>
    api.post<ApiResponse<WithdrawResult>>('/wallet/withdraw', data, {
      headers: { 'Idempotency-Key': idempotencyKey },
    }),
  /** Admin-set fees and limits (same source as the web). */
  publicSettings: () => api.get<ApiResponse<PublicSettings>>('/settings/public'),
  getBankAccount: () => api.get<ApiResponse<WalletBankAccountStatus>>('/wallet/bank-account'),
  banks: (provider = 'flutterwave') =>
    api.get<ApiResponse<{ name: string; code: string }[]>>(`/wallet/banks?provider=${provider}`),
  resolveAccount: (account_number: string, bank_code: string) =>
    api.post<ApiResponse<{ account_name: string }>>('/wallet/resolve-account', { account_number, bank_code, provider: 'flutterwave' }),
};
