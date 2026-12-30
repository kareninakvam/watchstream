<?php

namespace Tests\Integration;

use App\Actions\Points\AwardPoints;
use App\Models\LedgerEntry;
use App\Models\LiveSession;
use App\Models\Wallet;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\MySqlTestCase;

class AwardPointsTest extends MySqlTestCase
{
    public function test_retry_returns_the_same_credit_and_only_increments_once(): void
    {
        $wallet = Wallet::factory()->create(['balance' => 25]);
        $live = LiveSession::factory()->create();
        $award = new AwardPoints;
        $first = $award->execute($wallet->user_id, $live->id, 0, 10);
        $retry = $award->execute($wallet->user_id, $live->id, 0, 10);

        $this->assertTrue($first->is($retry));
        $this->assertSame(35, $wallet->refresh()->balance);
        $this->assertDatabaseCount('ledger_entries', 1);
        $this->assertDatabaseHas('ledger_entries', [
            'wallet_id' => $wallet->id,
            'live_session_id' => $live->id,
            'window_index' => 0,
            'amount' => 10,
            'type' => 'credit',
            'origin_key' => "live:{$live->id}:window:0:user:{$wallet->user_id}",
        ]);
    }

    public function test_distinct_windows_sessions_and_viewers_can_earn_independently(): void
    {
        $alice = Wallet::factory()->create();
        $bob = Wallet::factory()->create();
        $live = LiveSession::factory()->create();
        $award = new AwardPoints;
        $award->execute($alice->user_id, $live->id, 0, 10);
        $award->execute($alice->user_id, $live->id, 1, 5);
        $award->execute($alice->user_id, LiveSession::factory()->create()->id, 0, 7);
        $award->execute($bob->user_id, $live->id, 0, 10);

        $this->assertSame(22, $alice->refresh()->balance);
        $this->assertSame(10, $bob->refresh()->balance);
        $this->assertDatabaseCount('ledger_entries', 4);
    }

    public function test_retry_with_a_different_amount_is_a_conflict(): void
    {
        $wallet = Wallet::factory()->create();
        $live = LiveSession::factory()->create();
        $award = new AwardPoints;
        $award->execute($wallet->user_id, $live->id, 0, 10);

        try {
            $award->execute($wallet->user_id, $live->id, 0, 20);
            $this->fail('Expected a conflicting credit to be rejected.');
        } catch (DomainException) {
            $this->assertSame(10, $wallet->refresh()->balance);
            $this->assertSame(10, LedgerEntry::sole()->amount);
        }
    }

    public function test_failure_after_balance_update_rolls_back_both_writes(): void
    {
        $wallet = Wallet::factory()->create(['balance' => 7]);
        $live = LiveSession::factory()->create();
        Wallet::updated(function () {
            throw new RuntimeException('Simulated failure after UPDATE');
        });

        try {
            (new AwardPoints)->execute($wallet->user_id, $live->id, 0, 10);
            $this->fail('Expected the simulated failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated failure after UPDATE', $exception->getMessage());
            $this->assertSame(7, $wallet->refresh()->balance);
            $this->assertDatabaseCount('ledger_entries', 0);
        }
    }

    public static function invalidAwards(): array
    {
        return [[-1, 10], [4294967296, 10], [0, 0], [0, -10]];
    }

    #[DataProvider('invalidAwards')]
    public function test_rejects_invalid_awards(int $window, int $points): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new AwardPoints)->execute(1, 1, $window, $points);
    }
}
