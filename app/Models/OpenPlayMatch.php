<?php

namespace App\Models;

use App\Enums\BracketSide;
use App\Enums\MatchStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $open_play_session_id
 * @property int|null $entry1_id
 * @property int|null $entry2_id
 * @property int|null $entry1_score
 * @property int|null $entry2_score
 * @property int|null $winner_registration_id
 * @property int $round
 * @property int|null $bracket_position
 * @property BracketSide|null $bracket_side
 * @property MatchStatus $status
 * @property int|null $game_number Set on paddle-stacking games, null on bracket matches.
 * @property bool $winners_match A paddle-stacking game between two teams that each just won.
 * @property int|null $resource_id The court a paddle-stacking game is on.
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'open_play_session_id',
    'entry1_id',
    'entry2_id',
    'entry1_score',
    'entry2_score',
    'winner_registration_id',
    'round',
    'bracket_position',
    'bracket_side',
    'status',
    'game_number',
    'winners_match',
    'resource_id',
    'started_at',
    'completed_at',
])]
class OpenPlayMatch extends Model
{
    protected function casts(): array
    {
        return [
            'status' => MatchStatus::class,
            'bracket_side' => BracketSide::class,
            'game_number' => 'integer',
            'winners_match' => 'boolean',
            'entry1_score' => 'integer',
            'entry2_score' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function openPlaySession(): BelongsTo
    {
        return $this->belongsTo(OpenPlaySession::class);
    }

    public function entry1(): BelongsTo
    {
        return $this->belongsTo(OpenPlayRegistration::class, 'entry1_id');
    }

    public function entry2(): BelongsTo
    {
        return $this->belongsTo(OpenPlayRegistration::class, 'entry2_id');
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(OpenPlayRegistration::class, 'winner_registration_id');
    }

    /** Who played a paddle-stacking game. Bracket matches have none. */
    public function players(): HasMany
    {
        return $this->hasMany(OpenPlayMatchPlayer::class);
    }

    /** The court a paddle-stacking game is on. */
    public function resource(): BelongsTo
    {
        return $this->belongsTo(Resource::class);
    }

    /** The winning team (1 or 2) of a finished paddle-stacking game with a score. */
    public function winningTeam(): ?int
    {
        if ($this->status !== MatchStatus::Completed || $this->entry1_score === null || $this->entry2_score === null) {
            return null;
        }

        return match ($this->entry1_score <=> $this->entry2_score) {
            1 => 1,
            -1 => 2,
            default => null,
        };
    }
}
