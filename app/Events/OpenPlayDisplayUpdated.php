<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells open live displays that a paddle-stacking queue, court or result
 * changed, so they reload. The channel is public, so it carries no data.
 */
class OpenPlayDisplayUpdated implements ShouldBroadcastNow
{
    use Dispatchable;

    /**
     * Broadcasting is a convenience — displays also poll — so a Pusher outage
     * must never fail the court change that triggered it.
     */
    public static function broadcastSafely(): void
    {
        try {
            event(new self);
        } catch (Throwable $e) {
            Log::warning('open_play.display_broadcast_failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [new Channel('open-play.display')];
    }

    public function broadcastAs(): string
    {
        return 'display.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [];
    }
}
