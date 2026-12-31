<?php

namespace Tests\Integration;

use App\Actions\Points\AwardPoints;
use App\Actions\Rewards\RedeemReward;
use App\Jobs\ProcessChatEvent;
use App\Models\LedgerEntry;
use App\Models\Reward;
use App\Models\Wallet;
use DomainException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\MySqlTestCase;

class RedeemRewardTest extends MySqlTestCase
{
    public function test_snapshot_and_debit_survive_a_retry_after_a_catalog_change(): void
    {
        $wallet = Wallet::factory()->create(['balance' => 15]);
        $reward = Reward::factory()->create(['is_active' => true, 'conditions' => 'Original']);
        $key = (string) Str::uuid();
        $action = new RedeemReward;
        $claim = $action->execute($wallet->user_id, $reward->id, $key, 10);
        $reward->update(['title' => 'Changed', 'price' => 20, 'conditions' => null]);
        $retry = $action->execute($wallet->user_id, $reward->id, $key, 10);

        $this->assertTrue($claim->is($retry));
        $this->assertSame('Original', $retry->reward_conditions);
        $this->assertSame(10, $retry->price);
        $this->assertSame('pending', $retry->status);
        $this->assertSame(5, $wallet->refresh()->balance);
        $this->assertSame(0, $reward->refresh()->stock);
        $entry = LedgerEntry::sole();
        $this->assertSame($claim->id, $entry->redemption_id);
        $this->assertSame($wallet->id, $entry->wallet_id);
        $this->assertSame(-10, $entry->amount);
        $this->expectException(DomainException::class);
        $action->execute($wallet->user_id, Reward::factory()->create(['is_active' => true])->id, $key, 10);
    }

    public static function rejectedOrders(): array
    {
        return [
            'inactive' => [false, 1, 10, 10],
            'sold out' => [true, 0, 10, 10],
            'insufficient points' => [true, 1, 9, 10],
            'stale price' => [true, 1, 10, 5],
        ];
    }

    #[DataProvider('rejectedOrders')]
    public function test_invalid_orders_leave_no_side_effects(bool $active, int $stock, int $balance, int $quote): void
    {
        $wallet = Wallet::factory()->create(['balance' => $balance]);
        $reward = Reward::factory()->create(['is_active' => $active, 'stock' => $stock]);
        try {
            (new RedeemReward)->execute($wallet->user_id, $reward->id, (string) Str::uuid(), $quote);
            $this->fail('Expected the purchase to be rejected.');
        } catch (DomainException) {
            $this->assertSame($balance, $wallet->refresh()->balance);
            $this->assertSame($stock, $reward->refresh()->stock);
            $this->assertDatabaseCount('redemptions', 0);
            $this->assertDatabaseCount('ledger_entries', 0);
        }
    }

    public function test_failed_debit_rolls_back_stock_wallet_and_claim(): void
    {
        $wallet = Wallet::factory()->create(['balance' => 15]);
        $reward = Reward::factory()->create(['is_active' => true]);
        LedgerEntry::creating(fn () => false);
        try {
            (new RedeemReward)->execute($wallet->user_id, $reward->id, (string) Str::uuid(), 10);
            $this->fail('Expected the debit to fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('Could not record the debit.', $e->getMessage());
            $this->assertSame(15, $wallet->refresh()->balance);
            $this->assertSame(1, $reward->refresh()->stock);
            $this->assertDatabaseCount('redemptions', 0);
            $this->assertDatabaseCount('ledger_entries', 0);
        }
    }

    public function test_simulator_scopes_orders_to_the_current_wallet_and_demo_catalog(): void
    {
        Queue::fake();
        $order = ['action' => 'redeem', 'sku' => 'demo-moon', 'price' => 10, 'key' => (string) Str::uuid()];
        $this->postJson('/simulator', $order)->assertConflict();
        $this->postJson('/simulator', ['action' => 'send', 'message' => 'Hi'])->assertOk();
        Queue::pushed(ProcessChatEvent::class)->first()->handle(new AwardPoints);
        Reward::factory()->create(['sku' => 'private', 'is_active' => true]);
        $this->postJson('/simulator', ['sku' => 'private'] + $order)->assertNotFound();
        $this->postJson('/simulator', ['price' => 1] + $order)->assertConflict()->assertJsonPath('balance', 10);
        $receipt = $this->postJson('/simulator', $order)->assertOk()->assertJsonPath('balance', 0)
            ->assertJsonPath('history.0.amount', -10)->json('receipt.id');
        $this->postJson('/simulator', $order)->assertOk()->assertJsonPath('receipt.id', $receipt)
            ->assertJsonPath('rewards.0.stock', 11);
    }
}
