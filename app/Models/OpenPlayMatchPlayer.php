<?php

namespace App\Models;

use App\Enums\SkillLevel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One player in a paddle-stacking game, and the team they were on.
 *
 * @property int $id
 * @property int $open_play_match_id
 * @property int $player_id
 * @property int $team
 * @property SkillLevel $skill_level
 */
#[Fillable([
    'open_play_match_id',
    'player_id',
    'team',
    'skill_level',
])]
class OpenPlayMatchPlayer extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'team' => 'integer',
            'skill_level' => SkillLevel::class,
        ];
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(OpenPlayMatch::class, 'open_play_match_id');
    }

    /** Includes removed players: past games still name who played. */
    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class)->withTrashed();
    }
}
