<?php

namespace App\Actions\Rewards;

use App\Models\Redemption;
use App\Models\Reward;
use App\Models\Wallet;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class RedeemReward
{
    public function execute(int $userId, int $rewardId, string $key, int $expectedPrice): Redemption
    {
        if (! Str::isUuid($key)) {
            throw new InvalidArgumentException('A request UUID is required.');
        }
        $key = strtolower($key);

        return DB::transaction(function () use ($userId, $rewardId, $key, $expectedPrice) {
            // All purchases take locks in the same order, including repeat requests.
            $wallet = Wallet::where('user_id', $userId)->lockForUpdate()->firstOrFail();
            $reward = Reward::lockForUpdate()->findOrFail($rewardId);
            $previous = Redemption::where('user_id', $userId)->where('idempotency_key', $key)
                ->lockForUpdate()->first();

            if ($previous) {
                if ($previous->reward_id !== $rewardId || $previous->price !== $expectedPrice) {
                    throw new DomainException('This request ID was already used for a different purchase.');
                }

                return $previous;
            }

            if (! $reward->is_active || $reward->stock < 1) {
                throw new DomainException('This reward is no longer available.');
            }
            if ($reward->price !== $expectedPrice) {
                throw new DomainException('The price changed. Review the new price before redeeming.');
            }
            if ($wallet->balance < $reward->price) {
                throw new DomainException('You need more points to redeem this reward.');
            }

            $claim = Redemption::create([
                'user_id' => $userId,
                'reward_id' => $rewardId,
                'idempotency_key' => $key,
                'price' => $reward->price,
                'reward_title' => $reward->title,
                'reward_description' => $reward->description,
                'reward_conditions' => $reward->conditions,
                'status' => 'pending',
            ]);
            if (! $claim->exists || $reward->decrement('stock') !== 1 || $wallet->decrement('balance', $claim->price) !== 1) {
                throw new RuntimeException('Could not reserve the reward and points.');
            }

            $entry = $wallet->ledgerEntries()->create([
                'redemption_id' => $claim->id,
                'amount' => -$claim->price,
                'type' => 'debit',
                'origin_key' => "redemption:{$claim->id}:debit",
            ]);
            if (! $entry->exists) {
                throw new RuntimeException('Could not record the debit.');
            }

            return $claim;
        }, attempts: 3);
    }
}
