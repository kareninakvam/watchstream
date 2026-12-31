<?php

namespace Tests\Integration;

use App\Actions\Points\AwardPoints;
use App\Jobs\ProcessChatEvent;
use App\Models\ExternalIdentity;
use App\Models\LiveSession;
use App\Models\ReceivedEvent;
use App\Models\Wallet;
use DomainException;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\RedisQueue;
use RuntimeException;
use Tests\MySqlTestCase;

class ChatProcessingTest extends MySqlTestCase
{
    private Wallet $wallet;

    private LiveSession $live;

    private ExternalIdentity $identity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->wallet = Wallet::factory()->create();
        $this->identity = ExternalIdentity::factory()->create(['user_id' => $this->wallet->user_id]);
        $this->live = LiveSession::factory()->create([
            'started_at' => '2026-01-01 12:00:00',
            'ended_at' => '2026-01-01 12:10:00',
            'scoring_rule' => ['points' => 10, 'window_seconds' => 300],
        ]);
    }

    private function message(int $offset, array $overrides = []): ReceivedEvent
    {
        return ReceivedEvent::factory()->create($overrides + [
            'channel_id' => $this->live->channel_id,
            'live_session_id' => $this->live->id,
            'provider_user_id' => $this->identity->provider_user_id,
            'occurred_at' => $this->live->started_at->addSeconds($offset),
        ]);
    }

    public function test_redis_delivery_scores_by_event_time_even_after_the_live_ends(): void
    {
        $this->assertSame('watchstream_tests_', config('database.redis.options.prefix'));
        $this->assertTrue(config('database.redis.default.host') === 'redis-test'
            || str_starts_with(config('database.redis.default.host'), '/'));
        $queue = Queue::connection('redis');
        $this->assertInstanceOf(RedisQueue::class, $queue);
        $events = [$this->message(0), $this->message(299), $this->message(300)];
        $this->artisan('chat:dispatch')->assertSuccessful();
        $this->artisan('chat:dispatch')->assertSuccessful();
        $this->assertSame(3, $queue->size('chat'));
        foreach ($events as $event) {
            $job = $queue->pop('chat');
            $this->assertNotNull($job);
            $job->fire();
            $this->assertSame('processed', $event->refresh()->status);
            $this->assertSame($this->wallet->user_id, $event->user_id);
        }
        $this->assertSame(0, $queue->size('chat'));
        $this->assertSame(20, $this->wallet->refresh()->balance);
        $this->assertDatabaseCount('ledger_entries', 2);
    }

    public function test_out_of_range_and_mismatched_messages_cannot_credit_a_wallet(): void
    {
        Queue::fake();
        $events = [
            $this->message(-1),
            $this->message(600),
            $this->message(1, ['user_id' => Wallet::factory()->create()->user_id]),
            $this->message(2, ['provider' => 'youtube']),
            $this->message(3, ['live_session_id' => null]),
        ];
        $this->artisan('chat:dispatch')->assertSuccessful();
        foreach (Queue::pushed(ProcessChatEvent::class) as $job) {
            $job->handle(new AwardPoints);
        }
        foreach ($events as $event) {
            $this->assertSame('ignored', $event->refresh()->status);
            $this->assertNotNull($event->error_code);
        }
        $this->assertDatabaseCount('ledger_entries', 0);
    }

    public function test_stale_dispatch_is_reclaimed_and_late_jobs_do_nothing(): void
    {
        Queue::fake();
        $event = $this->message(1);
        $this->artisan('chat:dispatch')->assertSuccessful();
        $this->travel(6)->minutes();
        $this->artisan('chat:dispatch')->assertSuccessful();
        [$old, $current] = Queue::pushed(ProcessChatEvent::class)->all();
        $old->handle(new AwardPoints);
        $old->failed(null);
        $this->assertSame('pending', $event->refresh()->status);
        $current->handle(new AwardPoints);
        $current->handle(new AwardPoints);
        $this->assertSame(1, $event->refresh()->attempts);
        $this->assertSame(10, $this->wallet->refresh()->balance);
    }

    public function test_event_save_failure_also_rolls_back_the_credit(): void
    {
        Queue::fake();
        $event = $this->message(0);
        $this->artisan('chat:dispatch')->assertSuccessful();
        ReceivedEvent::updating(fn () => false);

        try {
            Queue::pushed(ProcessChatEvent::class)->first()->handle(new AwardPoints);
            $this->fail('Expected the event update to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Could not persist the chat event outcome.', $exception->getMessage());
            $this->assertSame('pending', $event->refresh()->status);
            $this->assertSame(0, $this->wallet->refresh()->balance);
            $this->assertDatabaseCount('ledger_entries', 0);
        }
    }

    public function test_invalid_rule_fails_without_credit_and_can_be_requeued_after_repair(): void
    {
        Queue::fake();
        $event = $this->message(10);
        $this->live->update(['scoring_rule' => null]);
        $this->artisan('chat:dispatch')->assertSuccessful();
        $job = Queue::pushed(ProcessChatEvent::class)->first();
        try {
            $job->handle(new AwardPoints);
            $this->fail('Expected the invalid rule to stop processing.');
        } catch (DomainException $exception) {
            $job->failed($exception);
        }
        $this->assertSame('failed', $event->refresh()->status);
        $this->assertSame(0, $this->wallet->refresh()->balance);
        $this->live->update(['scoring_rule' => ['points' => 5, 'window_seconds' => 300]]);
        $this->artisan('chat:dispatch', ['--retry' => $event->id])->assertSuccessful();
        Queue::pushed(ProcessChatEvent::class)->last()->handle(new AwardPoints);
        $this->assertSame('processed', $event->refresh()->status);
        $this->assertNull($event->error_code);
        $this->assertSame(5, $this->wallet->refresh()->balance);
    }
}
