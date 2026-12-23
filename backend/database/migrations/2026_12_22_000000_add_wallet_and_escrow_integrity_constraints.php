<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Database-level backstops for the wallet/escrow invariants that the
 * application enforces with row locks:
 *
 *  - a wallet balance can never go negative, nor lock more than it holds;
 *  - a bid can have at most one successful payment;
 *  - a bid can have at most one held escrow.
 *
 * If existing data already violates a rule, the migration stops with a clear
 * message instead of silently skipping the constraint — fix the data
 * (it means money was already mis-recorded) and re-run.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        $this->assertClean(
            'SELECT COUNT(*) AS n FROM wallets WHERE balance < 0 OR locked_balance < 0 OR locked_balance > balance',
            'wallets with a negative balance or more locked than held'
        );
        $this->assertClean(
            "SELECT COUNT(*) AS n FROM (SELECT bid_id FROM payments WHERE status = 'successful' GROUP BY bid_id HAVING COUNT(*) > 1) d",
            'bids with more than one successful payment'
        );
        $this->assertClean(
            "SELECT COUNT(*) AS n FROM (SELECT bid_id FROM escrow_transactions WHERE status = 'held' GROUP BY bid_id HAVING COUNT(*) > 1) d",
            'bids with more than one held escrow'
        );

        // CHECK constraints: Postgres + MySQL 8.0.16+. (SQLite can't add a
        // CHECK to an existing table; it is only used for local tests.)
        if (in_array($driver, ['pgsql', 'mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE wallets ADD CONSTRAINT wallets_balance_non_negative CHECK (balance >= 0)');
            DB::statement('ALTER TABLE wallets ADD CONSTRAINT wallets_locked_non_negative CHECK (locked_balance >= 0)');
            DB::statement('ALTER TABLE wallets ADD CONSTRAINT wallets_locked_within_balance CHECK (locked_balance <= balance)');
        }

        // Partial unique indexes: Postgres + SQLite (MySQL has no partial indexes).
        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement("CREATE UNIQUE INDEX payments_one_successful_per_bid ON payments (bid_id) WHERE status = 'successful'");
            DB::statement("CREATE UNIQUE INDEX escrow_one_held_per_bid ON escrow_transactions (bid_id) WHERE status = 'held'");
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS payments_one_successful_per_bid');
            DB::statement('DROP INDEX IF EXISTS escrow_one_held_per_bid');
        }

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE wallets DROP CONSTRAINT IF EXISTS wallets_balance_non_negative');
            DB::statement('ALTER TABLE wallets DROP CONSTRAINT IF EXISTS wallets_locked_non_negative');
            DB::statement('ALTER TABLE wallets DROP CONSTRAINT IF EXISTS wallets_locked_within_balance');
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE wallets DROP CHECK wallets_balance_non_negative');
            DB::statement('ALTER TABLE wallets DROP CHECK wallets_locked_non_negative');
            DB::statement('ALTER TABLE wallets DROP CHECK wallets_locked_within_balance');
        }
    }

    private function assertClean(string $countSql, string $what): void
    {
        $n = (int) (DB::selectOne($countSql)->n ?? 0);

        if ($n > 0) {
            throw new \RuntimeException(
                "Cannot add wallet/escrow integrity constraints: found {$n} {$what}. "
                . 'Correct these records (they indicate money was mis-recorded) and run the migration again.'
            );
        }
    }
};
