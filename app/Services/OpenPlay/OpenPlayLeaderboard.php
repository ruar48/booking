<?php

namespace App\Services\OpenPlay;

use App\Enums\MatchStatus;
use App\Enums\SkillLevel;
use App\Models\OpenPlayMatchPlayer;
use App\Models\OpenPlaySession;
use App\Models\Player;
use Illuminate\Database\Query\JoinClause;

/**
 * Paddle-stacking rankings, worked out from the recorded games every time, so
 * a corrected score corrects the ranking and nothing can be counted twice.
 *
 * A player is ranked with their registered level, mixed games included. Games
 * finished without a score have no winner and don't count.
 */
class OpenPlayLeaderboard
{
    private const LIMIT = 20;

    /**
     * Rankings by level: for one session, or for all sessions.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function standings(?OpenPlaySession $session = null): array
    {
        $totals = OpenPlayMatchPlayer::query()
            ->join('open_play_matches as games', function (JoinClause $join) use ($session): void {
                $join->on('games.id', '=', 'open_play_match_players.open_play_match_id')
                    ->whereNotNull('games.game_number')
                    ->where('games.status', MatchStatus::Completed->value)
                    ->whereNotNull('games.entry1_score')
                    ->whereNotNull('games.entry2_score');

                if ($session !== null) {
                    $join->where('games.open_play_session_id', $session->id);
                }
            })
            ->groupBy('open_play_match_players.player_id')
            ->selectRaw('open_play_match_players.player_id as player_id')
            ->selectRaw('COUNT(*) as games')
            ->selectRaw('SUM(CASE WHEN (open_play_match_players.team = 1 AND games.entry1_score > games.entry2_score) OR (open_play_match_players.team = 2 AND games.entry2_score > games.entry1_score) THEN 1 ELSE 0 END) as wins')
            ->selectRaw('SUM(CASE WHEN open_play_match_players.team = 1 THEN games.entry1_score ELSE games.entry2_score END) as points')
            ->toBase()
            ->get();

        $players = Player::query()
            ->whereKey($totals->pluck('player_id')->all())
            ->with('user:id,name,avatar')
            ->get(['id', 'user_id', 'experience_level'])
            ->keyBy('id');

        $rows = $totals
            ->filter(fn (object $row): bool => $players->has($row->player_id))
            ->map(function (object $row) use ($players): array {
                $player = $players->get($row->player_id);
                $games = (int) $row->games;
                $wins = (int) $row->wins;

                return [
                    'level' => $player->skillLevel()->value,
                    'name' => $player->user?->name ?? __('Player #:id', ['id' => $player->id]),
                    'avatar' => PaddleGameService::avatarUrl($player->user?->avatar),
                    'points' => (int) $row->points,
                    'games' => $games,
                    'wins' => $wins,
                    'losses' => $games - $wins,
                    'winRate' => (int) round($wins / $games * 100),
                ];
            })
            // Wins first, as in the bracket standings.
            ->sort(fn (array $a, array $b): int => [$b['wins'], $b['winRate'], $b['points'], $a['name']]
                <=> [$a['wins'], $a['winRate'], $a['points'], $b['name']])
            ->groupBy('level');

        $standings = [];

        foreach (SkillLevel::cases() as $level) {
            $standings[$level->value] = $rows->get($level->value, collect())
                ->take(self::LIMIT)
                ->values()
                ->map(fn (array $row, int $index): array => ['rank' => $index + 1, ...$row])
                ->all();
        }

        return $standings;
    }
}
