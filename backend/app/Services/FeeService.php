<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Bid;
use App\Models\Payment;
use App\Models\PlatformSetting;

/**
 * FeeService — the single source of truth for how Olujise earns on an errand.
 *
 * Two-sided model:
 *
 *   requester fee  = requester_fee_pct  × (goods + service)   paid on top by the requester
 *   commission     = errander_commission_pct × service fee   kept from the errander's earnings
 *
 *   requester pays   = goods + service + requester fee
 *   errander gets    = goods + service − commission          (goods are always reimbursed in full)
 *   platform keeps   = requester fee + commission
 *
 * Both rates are admin settings. The commission rate is snapshotted into the
 * payment breakdown when the requester pays, so changing the setting later
 * never changes what an errander already agreed to.
 */
class FeeService
{
    public const DEFAULT_REQUESTER_FEE_PCT = 5.0;

    public const DEFAULT_ERRANDER_COMMISSION_PCT = 10.0;

    /** Requester-side fee rate (% of goods + service). */
    public function requesterFeePct(): float
    {
        return (float) PlatformSetting::get('platform_commission_pct', self::DEFAULT_REQUESTER_FEE_PCT);
    }

    /** Errander-side commission rate (% of the service fee only). */
    public function erranderCommissionPct(): float
    {
        return (float) PlatformSetting::get(
            'errander_commission_pct',
            PlatformSetting::get('platform_fee_pct', self::DEFAULT_ERRANDER_COMMISSION_PCT),
        );
    }

    /**
     * Amounts for a new bid.
     *
     * @return array{goods_amount: float, service_fee: float, platform_fee: float, total_amount: float}
     */
    public function quoteBid(float $goodsAmount, float $serviceFee): array
    {
        $platformFee = round(($goodsAmount + $serviceFee) * ($this->requesterFeePct() / 100), 2);

        return [
            'goods_amount' => round($goodsAmount, 2),
            'service_fee' => round($serviceFee, 2),
            'platform_fee' => $platformFee,
            'total_amount' => round($goodsAmount + $serviceFee + $platformFee, 2),
        ];
    }

    /**
     * Payment breakdown to store when the requester pays. Includes the
     * commission rate in force at that moment.
     */
    public function paymentBreakdown(Bid $bid): array
    {
        return [
            'goods_amount' => (float) $bid->goods_amount,
            'service_fee' => (float) $bid->service_fee,
            'platform_fee' => (float) $bid->platform_fee,
            'errander_commission_pct' => $this->erranderCommissionPct(),
        ];
    }

    /**
     * What the errander receives when an errand completes normally.
     *
     * @return array{gross: float, commission: float, payout: float, commission_pct: float}
     *               gross = goods + service (what the errander earned before commission)
     */
    public function erranderSettlement(Payment $payment): array
    {
        $breakdown = $payment->breakdown ?? [];
        $bid = $payment->bid;

        $goods = (float) ($breakdown['goods_amount'] ?? $bid?->goods_amount ?? 0);
        $service = (float) ($breakdown['service_fee'] ?? $bid?->service_fee ?? 0);
        $requesterFee = (float) ($breakdown['platform_fee'] ?? $bid?->platform_fee ?? 0);
        $pct = (float) ($breakdown['errander_commission_pct'] ?? $this->erranderCommissionPct());

        // Older payments may have no itemised breakdown: treat everything
        // except the requester fee as service, so goods logic can't mint money.
        if ($goods <= 0 && $service <= 0) {
            $service = max(0, (float) $payment->amount - $requesterFee);
        }

        $gross = round($goods + $service, 2);
        $commission = round($service * ($pct / 100), 2);

        // Never pay out more than the payment minus the requester fee
        $payout = round(min($gross - $commission, (float) $payment->amount - $requesterFee), 2);

        return [
            'gross' => $gross,
            'commission' => $commission,
            'payout' => max(0, $payout),
            'commission_pct' => $pct,
        ];
    }

    /**
     * Partial dispute outcome: the errander is treated as having earned
     * $erranderPercent of the errand. They receive that share of their normal
     * payout, the platform keeps the same share of its fees, and the requester
     * gets the rest of what they paid back.
     *
     * @return array{refund: float, payout: float}
     */
    public function partialSettlement(Payment $payment, int $erranderPercent): array
    {
        $share = max(0, min(100, $erranderPercent)) / 100;
        $normal = $this->erranderSettlement($payment);

        return [
            'refund' => round((float) $payment->amount * (1 - $share), 2),
            'payout' => round($normal['payout'] * $share, 2),
        ];
    }

    /**
     * Withdrawal fee rules, from the admin-editable platform settings
     * (the same values GET /settings/public shows to clients).
     *
     * @return array{fee_pct: float, fee_cap: float, min: float}
     */
    public function withdrawalRules(): array
    {
        return [
            'fee_pct' => (float) PlatformSetting::get('withdrawal_fee_pct', 1.5),
            'fee_cap' => (float) PlatformSetting::get('withdrawal_fee_cap', 200),
            'min' => (float) PlatformSetting::get('min_withdrawal', 1000),
        ];
    }

    /** @return array{amount: float, fee: float, net_amount: float} */
    public function withdrawalQuote(float $amount): array
    {
        $rules = $this->withdrawalRules();
        $fee = min(round($amount * ($rules['fee_pct'] / 100), 2), $rules['fee_cap']);

        return ['amount' => round($amount, 2), 'fee' => $fee, 'net_amount' => round($amount - $fee, 2)];
    }
}
