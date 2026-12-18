<?php

declare(strict_types=1);

namespace Modules\Inventory\Support;

use Illuminate\Support\Facades\DB;
use Modules\Inventory\Models\Transfer;

/**
 * Transfer references `TR-{YYYY}-{0001}` (contracts §2): one sequence per
 * year in `inventory_transfer_sequences`, restarting each January. The
 * year's row is created if missing and then locked until the caller's
 * transaction ends, so two concurrent creates never take the same number;
 * a number already used by a transfer is skipped, and the unique index on
 * `reference` stays the last guard. Call it inside the transaction that
 * inserts the transfer, as late as possible, so the lock is held briefly.
 */
final class TransferReference
{
    public function next(): string
    {
        return DB::transaction(function (): string {
            $year = (int) now()->format('Y');

            DB::table('inventory_transfer_sequences')->insertOrIgnore([
                'year' => $year,
                'last_number' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $sequence = DB::table('inventory_transfer_sequences')->where('year', $year)->lockForUpdate()->first(['id', 'last_number']);
            $number = (int) $sequence?->last_number;

            do {
                $number++;
                $reference = sprintf('TR-%d-%04d', $year, $number);
            } while (Transfer::query()->where('reference', $reference)->exists());

            DB::table('inventory_transfer_sequences')->where('id', $sequence?->id)->update(['last_number' => $number, 'updated_at' => now()]);

            return $reference;
        });
    }
}
