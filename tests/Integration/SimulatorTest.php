<?php

namespace Tests\Integration;

use App\Actions\Points\AwardPoints;
use App\Jobs\ProcessChatEvent;
use Illuminate\Support\Facades\Queue;
use Tests\MySqlTestCase;

class SimulatorTest extends MySqlTestCase
{
    public function test_demo_replays_the_same_event_then_credits_the_next_window(): void
    {
        Queue::fake();
        $this->freezeTime();
        $this->postJson('/simulator', ['action' => 'state'])->assertJsonPath('balance', 0);
        $this->assertDatabaseCount('users', 0);

        $this->postJson('/simulator', ['action' => 'send', 'message' => 'hello'])
            ->assertOk()->assertJsonPath('messages.0.status', 'pending');
        $job = Queue::pushed(ProcessChatEvent::class)->sole();
        $job->handle(new AwardPoints);
        $this->postJson('/simulator', ['action' => 'replay'])->assertJsonPath('balance', 10);
        $retry = Queue::pushed(ProcessChatEvent::class)->last();
        $this->assertSame($job->eventId, $retry->eventId);
        $retry->handle(new AwardPoints);

        $this->postJson('/simulator', ['action' => 'next'])->assertJsonPath('elapsed', 300);
        $this->postJson('/simulator', ['action' => 'send', 'message' => 'again'])->assertOk();
        Queue::pushed(ProcessChatEvent::class)->last()->handle(new AwardPoints);
        $this->postJson('/simulator', ['action' => 'state'])->assertJsonPath('balance', 20)
            ->assertJsonCount(2, 'credits');
        $this->postJson('/simulator', ['action' => 'reset'])->assertJsonPath('balance', 0);
        $this->postJson('/simulator', ['action' => 'replay'])->assertStatus(409);
        $this->assertDatabaseCount('ledger_entries', 2);
    }

    public function test_invalid_messages_and_arbitrary_events_are_rejected(): void
    {
        Queue::fake();
        $this->postJson('/simulator', ['action' => 'replay', 'eventId' => 42])->assertStatus(409);
        $this->postJson('/simulator', ['action' => 'send', 'message' => str_repeat('x', 181)])
            ->assertUnprocessable();
        $this->assertDatabaseCount('users', 0);
        Queue::assertNothingPushed();
    }
}
