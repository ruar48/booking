<?php

namespace App\Services\OpenPlay;

use App\Enums\MatchStatus;
use App\Models\OpenPlayMatchPlayer;
use App\Models\OpenPlaySession;
use App\Models\Player;
use Illuminate\Database\Query\JoinClause;

/**
 * Paddle-stacking rankings, worked out from the recorded games every time, so
 * a corrected score corrects the ranking and nothing can be counted twice.
 *
 * One ranking for every skill level. Games finished without a score have no
 * winner and don't count.
 */
class OpenPlayLeaderboard
{
    private const LIMIT = 50;

    /**
     * Rankings for one session, or for all sessions.
     *
     * @return list<array<string, mixed>>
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
            ->toBase()
            ->get();

        $players = Player::query()
            ->whereKey($totals->pluck('player_id')->all())
            ->with('user:id,name,avatar')
            ->get(['id', 'user_id'])
            ->keyBy('id');

        return $totals
            ->filter(fn (object $row): bool => $players->has($row->player_id))
            ->map(function (object $row) use ($players): array {
                $player = $players->get($row->player_id);
                $games = (int) $row->games;
                $wins = (int) $row->wins;

                return [
                    'name' => $player->user?->name ?? __('Player #:id', ['id' => $player->id]),
                    'avatar' => PaddleGameService::avatarUrl($player->user?->avatar),
                    'games' => $games,
                    'wins' => $wins,
                    'losses' => $games - $wins,
                    'winRate' => (int) round($wins / $games * 100),
                ];
            })
            // Most wins, as in the bracket standings, then the fewest losses.
            ->sort(fn (array $a, array $b): int => [$b['wins'], $a['losses'], $a['name']]
                <=> [$a['wins'], $b['losses'], $b['name']])
            ->take(self::LIMIT)
            ->values()
            ->map(fn (array $row, int $index): array => ['rank' => $index + 1, ...$row])
            ->all();
    }
}
