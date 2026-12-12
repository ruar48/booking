<?php

namespace App\Models;

use App\Enums\OpenPlayStackStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One player's place in a paddle-stacking session: in line, on a court, or
 * sitting out.
 *
 * @property int $id
 * @property int $open_play_session_id
 * @property int $player_id
 * @property OpenPlayStackStatus $status
 * @property int|null $resource_id
 * @property int $position
 * @property Carbon|null $waiting_since
 * @property int $times_skipped
 * @property int $games_played
 * @property int $games_credit
 * @property int|null $rests_through_game
 * @property int|null $partner_entry_id Locked-in partner, who points back.
 * @property int|null $won_game_id While waiting to face another winning team: the game they won.
 * @property bool $on_hold In line, but not ready to be called yet: staff's "Not yet".
 * @property int|null $missed_draw_game Number of the game they were in the draw for but not picked, until they play.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'open_play_session_id',
    'player_id',
    'status',
    'resource_id',
    'position',
    'waiting_since',
    'times_skipped',
    'games_played',
    'games_credit',
    'rests_through_game',
    'partner_entry_id',
    'won_game_id',
    'on_hold',
    'missed_draw_game',
])]
class OpenPlayStackEntry extends Model
{
    protected function casts(): array
    {
        return [
            'status' => OpenPlayStackStatus::class,
            'position' => 'integer',
            'waiting_since' => 'datetime',
            'times_skipped' => 'integer',
            'games_played' => 'integer',
            'games_credit' => 'integer',
            'rests_through_game' => 'integer',
            'won_game_id' => 'integer',
            'on_hold' => 'boolean',
            'missed_draw_game' => 'integer',
        ];
    }

    /** Games played for queueing: the real ones, plus a latecomer's credit when it counts. */
    public function queueCount(bool $withCredit = true): int
    {
        return $this->games_played + ($withCredit ? $this->games_credit : 0);
    }

    /**
     * Whether the player's own last game is still the latest one.
     *
     * @param  int  $latestGame  The session's latest game called.
     */
    public function isResting(int $latestGame): bool
    {
        return $this->rests_through_game !== null && $this->rests_through_game >= $latestGame;
    }

    /** Left out of a draw, so the next game they may play must include them. */
    public function missedDraw(): bool
    {
        return $this->missed_draw_game !== null;
    }

    public function openPlaySession(): BelongsTo
    {
        return $this->belongsTo(OpenPlaySession::class);
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }

    /** The court the player is on while playing. */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }
}
