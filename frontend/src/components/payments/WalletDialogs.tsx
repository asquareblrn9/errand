"use client";

import { useRef, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { ArrowDown, ArrowUp, Check, Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { walletApi } from "@/services/api/wallet.api";
import { useWalletBankAccount } from "@/hooks/queries/wallet/use-wallet";
import { usePublicSettings } from "@/hooks/queries/settings/use-public-settings";
import { withdrawalQuote } from "@/services/api/settings.api";
import { toast } from "@/store/toastStore";
import { handleApiError } from "@/lib/error-handler";
import type { PaymentGateway } from "@/types/api/wallet";

// ── Fund Dialog ────────────────────────────────────────────

export function FundDialog() {
  const [amount, setAmount] = useState("");
  const [gateway, setGateway] = useState<PaymentGateway>("paystack");
  const [open, setOpen] = useState(false);
  const [loading, setLoading] = useState(false);

  const handleFund = async () => {
    if (!amount || parseFloat(amount) < 1000) return;
    setLoading(true);
    try {
      const result = await walletApi.fund({ amount: parseFloat(amount), payment_gateway: gateway });
      window.location.href = result.authorization_url;
    } catch (err) {
      handleApiError(err, "Failed to initialize payment.");
      setLoading(false);
    }
  };

  return (
    <>
      <Button onClick={() => setOpen(true)} className="rounded-[11px] bg-[#00A86B] font-heading text-xs font-bold text-white hover:bg-[#008554]">
        <ArrowDown className="mr-1.5 h-4 w-4" />Fund Wallet
      </Button>
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Fund Wallet</DialogTitle>
          </DialogHeader>
          <div className="space-y-4">
            <div className="space-y-2">
              <Label>Amount (₦)</Label>
              <Input type="number" value={amount} onChange={(e) => setAmount(e.target.value)} placeholder="5000" min="1000" max="500000" />
            </div>
            <div className="space-y-2">
              <Label>Payment Method</Label>
              <div className="grid grid-cols-2 gap-3">
                <button type="button" onClick={() => setGateway("paystack")}
                  className={`p-3 rounded-xl border-2 text-sm font-medium transition-all ${gateway === "paystack" ? "border-primary bg-primary/5 text-primary" : "border-border hover:border-primary/30"}`}>
                  <div className="flex items-center justify-center gap-2">{gateway === "paystack" && <Check className="w-4 h-4" />} Paystack</div>
                  <span className="text-xs text-muted-foreground">Card, Bank, USSD</span>
                </button>
                <button type="button" onClick={() => setGateway("flutterwave")}
                  className={`p-3 rounded-xl border-2 text-sm font-medium transition-all ${gateway === "flutterwave" ? "border-primary bg-primary/5 text-primary" : "border-border hover:border-primary/30"}`}>
                  <div className="flex items-center justify-center gap-2">{gateway === "flutterwave" && <Check className="w-4 h-4" />} Flutterwave</div>
                  <span className="text-xs text-muted-foreground">Card, Bank, USSD</span>
                </button>
              </div>
            </div>
            <Button className="w-full" disabled={loading || !amount || parseFloat(amount) < 1000} onClick={handleFund}>
              {loading ? <><Loader2 className="w-4 h-4 animate-spin mr-2" /> Initializing...</> : "Continue to Payment"}
            </Button>
          </div>
        </DialogContent>
      </Dialog>
    </>
  );
}

// ── Withdraw Dialog ─────────────────────────────────────────

export function WithdrawDialog() {
  const queryClient = useQueryClient();
  const { data: bankStatus, isLoading: bankLoading } = useWalletBankAccount();
  const { data: settings } = usePublicSettings();
  const minWithdrawal = settings?.min_withdrawal ?? 1000;
  const feePct = settings?.withdrawal_fee_pct ?? 1.5;
  const feeCap = settings?.withdrawal_fee_cap ?? 200;
  const [amount, setAmount] = useState("");
  const [open, setOpen] = useState(false);
  const [loading, setLoading] = useState(false);
  const [noBankError, setNoBankError] = useState("");
  const [validationErrors, setValidationErrors] = useState<Record<string, string>>({});
  const [withdrawProvider, setWithdrawProvider] = useState<PaymentGateway>("paystack");
  // One key per attempt: retrying the same amount after a network error reuses
  // it, so the server can't debit twice. Cleared once the server has answered.
  const attemptRef = useRef<{ key: string; sig: string } | null>(null);

  const bank = bankStatus?.bank_account;

  const handleWithdraw = async () => {
    if (!amount || parseFloat(amount) < minWithdrawal) {
      setValidationErrors({ amount: `Minimum ₦${minWithdrawal.toLocaleString()}` });
      return;
    }
    if (loading) return;
    setValidationErrors({});
    setLoading(true);
    const sig = `${parseFloat(amount)}|${withdrawProvider}`;
    if (attemptRef.current?.sig !== sig) {
      attemptRef.current = { key: crypto.randomUUID(), sig };
    }
    try {
      const result = await walletApi.withdraw(
        { amount: parseFloat(amount), provider: withdrawProvider },
        attemptRef.current.key,
      );
      attemptRef.current = null;
      if (result.pending) {
        toast.warning("Withdrawal processing", `${result.message ?? "We'll confirm it shortly."} Ref: ${result.reference}`);
      } else {
        toast.success("Withdrawal initiated", "Funds will arrive within 24 hours.");
      }
      // Balance and history changed either way
      queryClient.invalidateQueries({ queryKey: ["wallet"] });
      setOpen(false);
      setAmount("");
      setNoBankError("");
    } catch (err) {
      // No response (network/timeout): keep the key so a retry is the same attempt
      if ((err as { response?: unknown })?.response) attemptRef.current = null;
      const code = (err as { response?: { data?: { code?: string } } })?.response?.data?.code;
      if (code === "no_bank_account") {
        setNoBankError("You need a verified bank account to withdraw. Add your bank account first.");
      } else {
        handleApiError(err, "Failed to withdraw.");
        // A rejected transfer is refunded server-side; show the real balance
        queryClient.invalidateQueries({ queryKey: ["wallet"] });
      }
    } finally { setLoading(false); }
  };

  const isReady = !!bank && !!amount && parseFloat(amount) >= minWithdrawal && !loading;

  return (
    <>
      <Button
        variant="outline"
        onClick={() => setOpen(true)}
        className="rounded-[11px] font-heading text-xs font-bold"
      >
        <ArrowUp className="mr-1.5 h-4 w-4" />Withdraw
      </Button>
      <Dialog open={open} onOpenChange={(v) => { setOpen(v); if (!v) { setValidationErrors({}); setNoBankError(""); } }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Withdraw to Bank</DialogTitle>
          </DialogHeader>
          <div className="space-y-4">
            {/* Provider */}
            <div className="space-y-2">
              <Label>Payment Provider</Label>
              <div className="flex rounded-xl border border-input p-1 bg-muted/50">
                <button type="button" onClick={() => setWithdrawProvider("paystack")}
                  className={`flex-1 py-2 rounded-lg text-sm font-medium transition-all ${withdrawProvider === "paystack" ? "bg-background text-foreground shadow-sm" : "text-muted-foreground hover:text-foreground"}`}>
                  Paystack
                </button>
                <button type="button" onClick={() => setWithdrawProvider("flutterwave")}
                  className={`flex-1 py-2 rounded-lg text-sm font-medium transition-all ${withdrawProvider === "flutterwave" ? "bg-background text-foreground shadow-sm" : "text-muted-foreground hover:text-foreground"}`}>
                  Flutterwave
                </button>
              </div>
            </div>

            {/* Payout destination — the verified bank saved during KYC */}
            <div className="space-y-2">
              <Label>Payout Account</Label>
              {bankLoading ? (
                <div className="rounded-xl border border-border bg-muted/30 p-3 text-sm text-muted-foreground">
                  Loading your bank account…
                </div>
              ) : bank ? (
                <div className="rounded-xl border border-border bg-muted/30 p-3 text-sm">
                  <div className="flex items-center justify-between">
                    <span className="font-medium text-foreground">{bank.bank_name}</span>
                    <span className="font-mono text-foreground">{bank.account_number}</span>
                  </div>
                  <p className="mt-1 text-xs text-muted-foreground">{bank.account_name} · Payouts go to your verified bank account</p>
                </div>
              ) : (
                <div className="rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-sm">
                  <p className="text-destructive">No verified bank account yet.</p>
                  <Link href="/verification" className="mt-1 inline-block text-xs font-bold text-[#00A86B] hover:text-[#008554]">
                    Add your bank account →
                  </Link>
                </div>
              )}
            </div>

            {/* Amount */}
            <div className="space-y-2">
              <Label>Amount (₦)</Label>
              <Input
                type="number"
                value={amount}
                onChange={(e) => {
                  setAmount(e.target.value);
                  setValidationErrors((prev) => ({ ...prev, amount: "" }));
                }}
                placeholder="5000"
                min={minWithdrawal}
              />
              {validationErrors.amount && <p className="text-sm text-destructive">{validationErrors.amount}</p>}
              {/* Fee breakdown */}
              {amount && parseFloat(amount) >= minWithdrawal && (
                <div className="p-3 rounded-xl bg-muted/30 text-xs space-y-1">
                  {(() => {
                    const amt = parseFloat(amount);
                    const { fee, net } = withdrawalQuote(amt, { withdrawal_fee_pct: feePct, withdrawal_fee_cap: feeCap });
                    return (
                      <>
                        <div className="flex justify-between"><span>Amount</span><span>₦{amt.toLocaleString()}</span></div>
                        <div className="flex justify-between text-muted-foreground"><span>Fee ({feePct}%, capped at ₦{feeCap.toLocaleString()})</span><span>-₦{fee.toFixed(2)}</span></div>
                        <div className="flex justify-between font-medium pt-1 border-t border-border"><span>You receive</span><span className="text-[#00A86B]">₦{net.toLocaleString()}</span></div>
                      </>
                    );
                  })()}
                </div>
              )}
            </div>

            {noBankError && <p className="text-sm text-destructive">{noBankError}</p>}

            {/* Fee notice */}
            <div className="bg-muted rounded-xl p-3 text-xs text-muted-foreground space-y-0.5">
              <p>• Withdrawal fee: {feePct}% (cap ₦{feeCap.toLocaleString()})</p>
              <p>• Funds arrive within 24 hours</p>
              <p>• Minimum withdrawal: ₦{minWithdrawal.toLocaleString()}</p>
            </div>

            <Button className="w-full" disabled={!isReady} onClick={handleWithdraw}>
              {loading ? (
                <><Loader2 className="w-4 h-4 animate-spin mr-2" /> Processing...</>
              ) : (
                `Withdraw ₦${amount ? parseFloat(amount).toLocaleString() : "0"}`
              )}
            </Button>
          </div>
        </DialogContent>
      </Dialog>
    </>
  );
}
