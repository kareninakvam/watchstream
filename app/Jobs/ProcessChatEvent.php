<?php

namespace App\Jobs;

use App\Actions\Points\AwardPoints;
use App\Models\ExternalIdentity;
use App\Models\ReceivedEvent;
use DomainException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class ProcessChatEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [5, 30];

    public function __construct(public int $eventId, public string $claim)
    {
        $this->onConnection('redis')->onQueue('chat')->afterCommit();
    }

    public function handle(AwardPoints $award): void
    {
        DB::transaction(function () use ($award) {
            $event = ReceivedEvent::whereKey($this->eventId)
                ->where('status', 'pending')->where('claimed_at', $this->claim)
                ->lockForUpdate()->first();
            if (! $event) {
                return;
            }

            $reason = $this->score($event, $award);
            $event->fill([
                'status' => $reason ? 'ignored' : 'processed',
                'error_code' => $reason,
                'processed_at' => now('UTC'),
                'attempts' => $event->attempts + $this->attempts(),
            ]);
            if (! $event->save()) {
                throw new RuntimeException('Could not persist the chat event outcome.');
            }
        });
    }

    private function score(ReceivedEvent $event, AwardPoints $award): ?string
    {
        $live = $event->liveSession;
        if ($event->type !== 'chat_message' || ! $live || $live->channel_id !== $event->channel_id
            || $event->provider !== $event->channel->provider) {
            return 'invalid_source';
        }

        $at = $event->occurred_at;
        if ($at < $live->started_at || ($live->ended_at && $at >= $live->ended_at)) {
            return 'outside_live';
        }

        $userId = ExternalIdentity::where('provider', $event->provider)
            ->where('provider_user_id', $event->provider_user_id)->value('user_id');
        if (! $userId || ($event->user_id !== null && $userId !== $event->user_id)) {
            return 'unmatched_identity';
        }

        $seconds = $live->scoring_rule['window_seconds'] ?? null;
        $points = $live->scoring_rule['points'] ?? null;
        if (! is_int($seconds) || $seconds < 1 || ! is_int($points) || $points < 1) {
            throw new DomainException('Missing or invalid live scoring rule.');
        }

        $event->user_id = $userId;
        $window = intdiv($at->timestamp - $live->started_at->timestamp, $seconds);
        $award->execute($userId, $live->id, $window, $points);

        return null;
    }

    public function failed(?Throwable $exception): void
    {
        ReceivedEvent::whereKey($this->eventId)->where('status', 'pending')
            ->where('claimed_at', $this->claim)->update([
                'status' => 'failed',
                'attempts' => DB::raw('attempts + '.$this->tries),
                'error_code' => $exception instanceof DomainException ? 'scoring_conflict' : 'processing_failed',
            ]);
    }
}
