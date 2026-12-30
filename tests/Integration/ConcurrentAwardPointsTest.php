<?php

namespace Tests\Integration;

use App\Actions\Points\AwardPoints;
use App\Models\LiveSession;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\IsolatedMySqlTestCase;

class ConcurrentAwardPointsTest extends IsolatedMySqlTestCase
{
    // Fixtures must be committed so both child processes can see them.
    use DatabaseMigrations;

    public function test_two_workers_credit_the_same_window_once(): void
    {
        $wallet = Wallet::factory()->create();
        $userId = $wallet->user_id;
        $liveId = LiveSession::factory()->create()->id;
        $barrier = sys_get_temp_dir().'/award-'.bin2hex(random_bytes(12));
        $worker = static function (int $id) use ($barrier, $userId, $liveId) {
            return static function () use ($id, $barrier, $userId, $liveId) {
                if (! app()->environment('testing') || DB::getDatabaseName() !== 'watchstream_test'
                    || DB::connection()->getConfig('host') !== 'mysql-test') {
                    throw new RuntimeException('Expected the isolated test database.');
                }

                return DB::transaction(static function () use ($id, $barrier, $userId, $liveId) {
                    // Both transactions must see the initial balance before either writes.
                    if (Wallet::where('user_id', $userId)->sole()->balance !== 0) {
                        throw new RuntimeException('Expected an empty wallet.');
                    }
                    touch($barrier.$id);
                    $deadline = microtime(true) + 10;
                    while (! file_exists($barrier.(1 - $id))) {
                        if (microtime(true) > $deadline) {
                            throw new RuntimeException('The other worker did not start.');
                        }
                        usleep(10000);
                    }

                    return (new AwardPoints)->execute($userId, $liveId, 0, 10)->id;
                });
            };
        };

        try {
            [$first, $second] = Concurrency::driver('process')->run([$worker(0), $worker(1)]);
            $this->assertSame($first, $second);
            $this->assertSame(10, $wallet->refresh()->balance);
            $this->assertDatabaseCount('ledger_entries', 1);
        } finally {
            foreach (glob($barrier.'*') as $file) {
                unlink($file);
            }
        }
    }
}
