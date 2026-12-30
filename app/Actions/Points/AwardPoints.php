<?php

namespace App\Actions\Points;

use App\Models\LedgerEntry;
use App\Models\Wallet;
use DomainException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class AwardPoints
{
    /** Award an already eligible window. Retries return the original credit. */
    public function execute(int $userId, int $liveSessionId, int $windowIndex, int $points): LedgerEntry
    {
        if ($points <= 0 || $windowIndex < 0 || $windowIndex > 4294967295) {
            throw new InvalidArgumentException('Expected positive points and an unsigned 32-bit window index.');
        }

        $origin = "live:{$liveSessionId}:window:{$windowIndex}:user:{$userId}";

        return DB::transaction(function () use ($userId, $liveSessionId, $windowIndex, $points, $origin) {
            // Serialize writers per wallet. Locking reads also see commits made while waiting.
            $wallet = Wallet::where('user_id', $userId)->lockForUpdate()->firstOrFail();
            $credit = $wallet->ledgerEntries()
                ->where('live_session_id', $liveSessionId)
                ->where('window_index', $windowIndex)
                ->lockForUpdate()
                ->first();

            if ($credit !== null) {
                if ($credit->type !== 'credit' || $credit->origin_key !== $origin || $credit->amount !== $points) {
                    throw new DomainException('The recorded window credit conflicts with this request.');
                }

                return $credit;
            }

            $credit = $wallet->ledgerEntries()->create([
                'live_session_id' => $liveSessionId,
                'window_index' => $windowIndex,
                'origin_key' => $origin,
                'type' => 'credit',
                'amount' => $points,
            ]);

            if (! $credit->exists || $wallet->increment('balance', $points) !== 1) {
                throw new RuntimeException('Could not persist the credit and wallet balance.');
            }

            return $credit;
        }, attempts: 3);
    }
}
