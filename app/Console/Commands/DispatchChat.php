<?php

namespace App\Console\Commands;

use App\Jobs\ProcessChatEvent;
use App\Models\ReceivedEvent;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class DispatchChat extends Command
{
    protected $signature = 'chat:dispatch {--retry= : Requeue one failed event by ID}';

    protected $description = 'Send pending chat messages to Horizon, reclaiming abandoned dispatches.';

    public function handle(): int
    {
        $retry = $this->option('retry');
        $now = now('UTC')->startOfSecond();
        $ready = ReceivedEvent::where('type', 'chat_message');

        if ($retry !== null) {
            if (! ctype_digit((string) $retry) || (int) $retry < 1) {
                return self::INVALID;
            }
            $ready->whereKey($retry)->where('status', 'failed');
        } else {
            $ready->where('status', 'pending')->where(function (Builder $query) use ($now) {
                $query->whereNull('claimed_at')->orWhere('claimed_at', '<=', $now->copy()->subMinutes(5));
            });
        }

        $count = 0;
        foreach ((clone $ready)->orderBy('id')->limit(100)->pluck('id') as $id) {
            // Repeat the eligibility predicate atomically in case another scheduler won.
            if ((clone $ready)->whereKey($id)->update([
                'status' => 'pending', 'claimed_at' => $now, 'error_code' => null,
            ]) === 1) {
                ProcessChatEvent::dispatch($id, $now->toDateTimeString());
                $count++;
            }
        }

        $this->info("Dispatched {$count} chat event(s).");

        return $retry !== null && ! $count ? self::FAILURE : self::SUCCESS;
    }
}
