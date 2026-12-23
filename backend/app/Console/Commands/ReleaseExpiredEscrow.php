<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\RequestStatus;
use App\Models\Request;
use App\Services\ErrandStateMachine;
use App\Models\Payment;
use App\Services\EscrowService;
use App\Services\FeeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReleaseExpiredEscrow extends Command
{
    protected $signature = 'errand:release-expired-escrow';
    protected $description = 'Release escrow funds for deliveries whose dispute window has expired.';

    public function handle(EscrowService $escrowService): int
    {
        $requests = Request::where('status', RequestStatus::EscrowHold->value)
            ->whereHas('delivery', function ($q) {
                $q->whereNotNull('dispute_window_closes_at')
                  ->where('dispute_window_closes_at', '<=', now());
            })
            ->with(['delivery', 'delivery.bid', 'delivery.bid.errander'])
            ->get();

        $stateMachine = app(ErrandStateMachine::class);
        $count = 0;

        foreach ($requests as $request) {
            try {
                $this->release($request, $escrowService, $stateMachine);
                $count++;
            } catch (\Throwable $e) {
                // One broken request must not stop the rest of the batch.
                Log::error('Escrow release failed', [
                    'request_id' => $request->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->info("Released escrow for {$count} deliveries.");

        return self::SUCCESS;
    }

    /**
     * Release a single request's escrow: pay the errander (after platform
     * fee) through EscrowService, then move the request through
     * funds_released → completed. All in one transaction, with the request
     * row locked, so overlapping runs can never pay out twice.
     */
    private function release(Request $request, EscrowService $escrowService, ErrandStateMachine $stateMachine): void
    {
        DB::transaction(function () use ($request, $escrowService, $stateMachine): void {
            $request = Request::whereKey($request->id)->lockForUpdate()->first();

            // Another run (or an admin) already moved it on
            if (! $request || $request->status !== RequestStatus::EscrowHold) {
                return;
            }

            $delivery = $request->delivery;
            $bid = $delivery?->bid;

            if (! $bid || ! $bid->errander || ! $request->requester) {
                return;
            }

            $payment = Payment::where('bid_id', $bid->id)->where('status', 'successful')->first();
            if (! $payment) {
                Log::warning('Escrow release skipped: no successful payment for bid', [
                    'request_id' => $request->id,
                    'bid_id' => $bid->id,
                ]);

                return;
            }

            // Goods reimbursed in full; commission on the service fee only
            $settlement = app(FeeService::class)->erranderSettlement($payment);

            // No-op if this bid's escrow was already settled
            $escrowService->settle($bid->id, 0, $settlement['payout'], 'auto', (string) $delivery->id, context: $settlement);

            $stateMachine->transition($request, RequestStatus::FundsReleased);
            $stateMachine->transition($request, RequestStatus::Completed);
        });
    }
}
