<?php

namespace Tests\Integration;

use App\Actions\Rewards\RedeemReward;
use App\Actions\Rewards\ResolveRedemption;
use App\Models\Redemption;
use App\Models\Reward;
use App\Models\User;
use App\Models\Wallet;
use DomainException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\IsolatedMySqlTestCase;

class ConcurrentResolutionTest extends IsolatedMySqlTestCase
{
    use DatabaseMigrations;

    public static function outcomes(): array
    {
        return ['double refund' => ['cancelled'], 'delivery vs refund' => ['delivered']];
    }

    #[DataProvider('outcomes')]
    public function test_one_resolution_wins(string $second): void
    {
        $wallet = Wallet::factory()->create(['balance' => 10]);
        $reward = Reward::factory()->create(['is_active' => true]);
        $claim = (new RedeemReward)->execute($wallet->user_id, $reward->id, (string) Str::uuid(), 10);
        $id = $claim->id;
        $barrier = sys_get_temp_dir().'/resolve-'.Str::uuid();
        $worker = static function ($slot, $admin, $status) use ($id, $barrier) {
            return static function () use ($slot, $admin, $status, $id, $barrier) {
                if (! app()->environment('testing') || DB::getDatabaseName() !== 'watchstream_test'
                    || DB::connection()->getConfig('host') !== 'mysql-test') {
                    throw new RuntimeException('Expected the isolated test database.');
                }

                return DB::transaction(static function () use ($slot, $admin, $status, $id, $barrier) {
                    if (Redemption::findOrFail($id)->status !== 'pending') {
                        throw new RuntimeException('Expected both admins to see the pending request.');
                    }
                    touch($barrier.$slot);
                    $deadline = microtime(true) + 10;
                    while (! file_exists($barrier.(1 - $slot))) {
                        if (microtime(true) > $deadline) {
                            throw new RuntimeException('The other admin did not arrive.');
                        }
                        usleep(10000);
                    }
                    try {
                        return (new ResolveRedemption)->execute(User::findOrFail($admin), $id, $status, 'Out of stock')->status;
                    } catch (DomainException $e) {
                        return $e->getMessage();
                    }
                });
            };
        };

        try {
            $results = Concurrency::driver('process')->run([
                $worker(0, User::factory()->create(['is_admin' => true])->id, 'cancelled'),
                $worker(1, User::factory()->create(['is_admin' => true])->id, $second),
            ]);
            $status = $claim->refresh()->status;
            $this->assertContains($status, ['delivered', 'cancelled']);
            $this->assertEqualsCanonicalizing([$status, $second === 'cancelled' ? 'cancelled' : "Request #{$id} was already {$status}."], $results);
            $refunds = $status === 'cancelled' ? 1 : 0;
            $this->assertSame($refunds, $claim->ledgerEntries()->where('type', 'refund')->count());
            $this->assertSame($refunds, $reward->fresh()->stock);
            $this->assertSame(10 * $refunds, $wallet->fresh()->balance);
        } finally {
            foreach (glob($barrier.'*') as $file) {
                unlink($file);
            }
        }
    }
}
