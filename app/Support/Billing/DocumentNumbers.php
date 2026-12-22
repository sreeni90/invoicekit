<?php

namespace App\Support\Billing;

use App\Models\NumberSequence;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Hands out the next number in a series. Call inside the transaction that
 * stores the number: the sequence row stays locked until it commits, so two
 * requests can never take the same value, and a rolled-back request gives its
 * value back. A committed number is never reused. Callers run in a
 * transaction with retries, because two first-ever numbers can deadlock.
 */
final class DocumentNumbers
{
    public static function allocate(Workspace $workspace, string $series): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Allocate numbers inside a transaction.');
        }

        $locked = fn () => NumberSequence::query()
            ->where('workspace_id', $workspace->getKey())
            ->where('series', $series)
            ->lockForUpdate()
            ->first();

        // Lock the existing row first. Inserting is only needed for a series' first number;
        // INSERT IGNORE on an existing row would take a shared lock and could deadlock.
        $sequence = $locked();
        if ($sequence === null) {
            NumberSequence::query()->insertOrIgnore([
                'workspace_id' => $workspace->getKey(),
                'series' => $series,
                'next_value' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $sequence = $locked() ?? throw new LogicException('Number sequence missing.');
        }

        $value = $sequence->next_value;
        $sequence->forceFill(['next_value' => $value + 1])->save();

        return $value;
    }

    public static function format(string $prefix, int $value): string
    {
        return $prefix.str_pad((string) $value, 4, '0', STR_PAD_LEFT);
    }
}
