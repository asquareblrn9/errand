import { apiClient, extractData } from "./client";
import type { ApiResponse } from "@/types/api/common";

/** GET /settings/public — admin-editable fees and limits. */
export interface PublicSettings {
  platform_name: string;
  currency: string;
  platform_commission_pct: number;
  errander_commission_pct: number;
  urgent_fee: number;
  withdrawal_fee_pct: number;
  withdrawal_fee_cap: number;
  min_withdrawal: number;
  min_service_fee: number;
}

export const settingsApi = {
  getPublic: () =>
    apiClient.get<ApiResponse<PublicSettings>>("/settings/public").then(extractData),
};

/** Mirrors FeeService::withdrawalQuote on the API. */
export function withdrawalQuote(amount: number, s: Pick<PublicSettings, "withdrawal_fee_pct" | "withdrawal_fee_cap">) {
  const fee = Math.min(Math.round(amount * s.withdrawal_fee_pct) / 100, s.withdrawal_fee_cap);
  return { fee, net: Math.round((amount - fee) * 100) / 100 };
}
