<?php

namespace Tests\Integration;

use App\Actions\Rewards\RedeemReward;
use App\Models\LedgerEntry;
use App\Models\Redemption;
use App\Models\Reward;
use App\Models\Wallet;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\IsolatedMySqlTestCase;

class ConcurrentRedemptionTest extends IsolatedMySqlTestCase
{
    use DatabaseMigrations;

    public static function races(): array
    {
        return [
            'last unit' => [false, false],
            'last ten points' => [true, false],
            'same request' => [true, true],
        ];
    }

    #[DataProvider('races')]
    public function test_only_one_debit_commits(bool $sameWallet, bool $retry): void
    {
        $wallet = Wallet::factory()->create(['balance' => 10]);
        $other = $sameWallet ? $wallet : Wallet::factory()->create(['balance' => 10]);
        $reward = Reward::factory()->create(['is_active' => true]);
        $second = $sameWallet && ! $retry ? Reward::factory()->create(['is_active' => true]) : $reward;
        $barrier = sys_get_temp_dir().'/redeem-'.Str::uuid();
        $key = (string) Str::uuid();

        $worker = static function ($id, $user, $item, $uuid) use ($barrier) {
            return static function () use ($id, $user, $item, $uuid, $barrier) {
                if (! app()->environment('testing') || DB::getDatabaseName() !== 'watchstream_test'
                    || DB::connection()->getConfig('host') !== 'mysql-test') {
                    throw new RuntimeException('Expected the isolated test database.');
                }

                return DB::transaction(static function () use ($id, $user, $item, $uuid, $barrier) {
                    // Both transactions see stock and funds before either reserves them.
                    if (Reward::findOrFail($item)->stock !== 1 || Wallet::where('user_id', $user)->sole()->balance !== 10) {
                        throw new RuntimeException('Unexpected starting state.');
                    }
                    touch($barrier.$id);
                    $deadline = microtime(true) + 10;
                    while (! file_exists($barrier.(1 - $id))) {
                        if (microtime(true) > $deadline) {
                            throw new RuntimeException('Timed out waiting for the other buyer.');
                        }
                        usleep(10000);
                    }
                    try {
                        return (new RedeemReward)->execute($user, $item, $uuid, 10)->id;
                    } catch (DomainException $e) {
                        return $e->getMessage();
                    }
                });
            };
        };

        try {
            $results = Concurrency::driver('process')->run([
                $worker(0, $wallet->user_id, $reward->id, $key),
                $worker(1, $other->user_id, $second->id, $retry ? $key : (string) Str::uuid()),
            ]);
            $claim = Redemption::sole();
            $this->assertEqualsCanonicalizing([$claim->id, $retry ? $claim->id : ($sameWallet
                ? 'You need more points to redeem this reward.' : 'This reward is no longer available.')], $results);
            $this->assertSame(-10, LedgerEntry::sole()->amount);
            $this->assertSame(0, $claim->user->wallet->balance);
            $this->assertSame(0, $claim->reward->stock);
            $this->assertEquals($sameWallet ? 0 : 10, Wallet::sum('balance'));
            $this->assertEquals($second->is($reward) ? 0 : 1, Reward::sum('stock'));
        } finally {
            foreach (glob($barrier.'*') as $file) {
                unlink($file);
            }
        }
    }
}
