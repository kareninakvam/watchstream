<?php

namespace App\Actions\Rewards;

use App\Models\Redemption;
use App\Models\Reward;
use App\Models\User;
use App\Models\Wallet;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

final class ResolveRedemption
{
    public function execute(User $actor, int $id, string $status, ?string $reason = null): Redemption
    {
        Gate::forUser($actor)->authorize('access-admin');
        $reason = trim($reason ?? '');
        if (! in_array($status, ['delivered', 'cancelled'], true)
            || ($status === 'cancelled' && ($reason === '' || mb_strlen($reason) > 500))) {
            throw new DomainException('Choose a valid outcome and give a reason for cancellation.');
        }

        return DB::transaction(function () use ($actor, $id, $status, $reason) {
            // Match the purchase lock order. Re-read the claim under lock after waiting.
            $reference = Redemption::findOrFail($id);
            $wallet = Wallet::where('user_id', $reference->user_id)->lockForUpdate()->firstOrFail();
            $reward = Reward::lockForUpdate()->findOrFail($reference->reward_id);
            $claim = Redemption::lockForUpdate()->findOrFail($id);
            if ($claim->status === $status) {
                return $claim;
            }
            if ($claim->status !== 'pending') {
                throw new DomainException("Request #{$id} was already {$claim->status}.");
            }

            $debit = $claim->ledgerEntries()->where('type', 'debit')->lockForUpdate()->first();
            if ($wallet->user_id !== $claim->user_id || $reward->id !== $claim->reward_id
                || $debit?->wallet_id !== $wallet->id || $debit->amount !== -$claim->price) {
                throw new DomainException('The original debit could not be verified. Review the ledger.');
            }

            if ($status === 'cancelled') {
                $entry = $wallet->ledgerEntries()->create([
                    'type' => 'refund', 'redemption_id' => $id,
                    'amount' => $claim->price, 'origin_key' => "redemption:{$id}:refund",
                ]);
                if (! $entry->exists || $wallet->increment('balance', $claim->price) !== 1
                    || $reward->increment('stock') !== 1) {
                    throw new RuntimeException('Could not refund the points and restore stock.');
                }
            }

            if (! $claim->update([
                'status' => $status, 'resolved_by' => $actor->id, 'resolved_at' => now('UTC'),
                'cancellation_reason' => $status === 'cancelled' ? $reason : null,
            ])) {
                throw new RuntimeException('Could not save the resolution.');
            }

            return $claim;
        }, attempts: 3);
    }
}
