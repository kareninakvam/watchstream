<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessChatEvent;
use App\Models\Channel;
use App\Models\LiveSession;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SimulatorController extends Controller
{
    private const WINDOW = 300;

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => 'required|in:state,send,next,replay,reset',
            'message' => 'required_if:action,send|string|max:180',
        ]);
        $action = $data['action'];
        $session = $request->session();
        if ($action === 'reset') {
            $session->forget('simulator');
        }

        // Only create demo records on the first message. IDs never come from the browser.
        $demo = $session->get('simulator', ['start' => time(), 'skip' => 0, 'messages' => []]);
        if ($action === 'send' && ! isset($demo['live'])) {
            $demo += DB::transaction(function () use ($demo) {
                $id = (string) Str::uuid();
                $user = User::create(['name' => 'Demo viewer']);
                $user->wallet()->create(['balance' => 0]);
                $user->externalIdentities()->create(['provider' => 'simulator', 'provider_user_id' => $id]);
                $channel = Channel::create(['provider' => 'simulator', 'provider_channel_id' => $id, 'name' => 'Luna']);
                $live = LiveSession::create([
                    'channel_id' => $channel->id, 'provider_stream_id' => $id,
                    'started_at' => gmdate('Y-m-d H:i:s', $demo['start']),
                    'scoring_rule' => ['points' => 10, 'window_seconds' => self::WINDOW],
                ]);

                return ['live' => $live->id, 'viewer' => $id, 'user' => $user->id];
            });
        }

        $elapsed = max(0, time() - $demo['start']) + $demo['skip'];
        if ($action === 'next') {
            $skip = self::WINDOW - $elapsed % self::WINDOW;
            $demo['skip'] += $skip;
            $elapsed += $skip;
        }

        $live = isset($demo['live']) ? LiveSession::findOrFail($demo['live']) : null;
        if ($action === 'send') {
            $event = $live->receivedEvents()->create([
                'channel_id' => $live->channel_id, 'provider' => 'simulator',
                'provider_event_id' => (string) Str::uuid(), 'provider_user_id' => $demo['viewer'],
                'occurred_at' => $live->started_at->addSeconds($elapsed),
                'received_at' => now(), 'claimed_at' => now(),
            ]);
            $demo['messages'][$event->id] = ['text' => $data['message'], 'time' => $elapsed];
            $demo['messages'] = array_slice($demo['messages'], -30, null, true);
        } elseif ($action === 'replay') {
            abort_unless($live && $demo['messages'], 409);
            $event = $live->receivedEvents()->where('status', 'processed')
                ->findOrFail(array_key_last($demo['messages']));
        }

        $session->put('simulator', $demo);
        if (isset($event)) {
            ProcessChatEvent::dispatch($event->id, $event->claimed_at->toDateTimeString());
        }

        $messages = $demo['messages'];
        if ($live) {
            foreach ($live->receivedEvents()->whereKey(array_keys($messages))->get() as $row) {
                $messages[$row->id] += ['id' => $row->id, 'status' => $row->status];
            }
        }

        return response()->json([
            'elapsed' => $elapsed, 'messages' => array_values($messages),
            'credits' => $live ? $live->ledgerEntries()->latest('id')->limit(20)->get(['amount', 'window_index']) : [],
            'balance' => $live ? (int) Wallet::where('user_id', $demo['user'])->value('balance') : 0,
        ]);
    }
}
