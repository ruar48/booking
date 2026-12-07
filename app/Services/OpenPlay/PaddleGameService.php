<?php

namespace App\Services\OpenPlay;

use App\Enums\MatchStatus;
use App\Enums\SkillLevel;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayMatchPlayer;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayStackEntry;
use App\Models\Resource;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * The record of paddle-stacking games: who played whom, where, and the score.
 *
 * Writes are only made by OpenPlayStackService, while it holds the session
 * lock, so the record always agrees with who is on the courts.
 */
class PaddleGameService
{
    /** What summary() needs loaded. */
    public const RELATIONS = [
        'resource:id,name',
        'players.player:id,user_id',
        'players.player.user:id,name,avatar',
    ];

    /**
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams  With players loaded.
     * @param  bool  $winnersMatch  Two teams that each just won.
     */
    public function start(OpenPlaySession $session, Resource $court, array $teams, bool $winnersMatch = false): void
    {
        $game = $session->stackGames()->create([
            'game_number' => (int) $session->stackGames()->max('game_number') + 1,
            'winners_match' => $winnersMatch,
            'resource_id' => $court->id,
            'status' => MatchStatus::InProgress,
            'started_at' => now(),
        ]);

        foreach ($teams as $index => $team) {
            foreach ($team as $entry) {
                $game->players()->create([
                    'player_id' => $entry->player_id,
                    'team' => $index + 1,
                    'skill_level' => $entry->player->skillLevel(),
                ]);
            }
        }
    }

    /** The latest game called, not counting any called off. */
    public function latestNumber(OpenPlaySession $session): int
    {
        return (int) $session->stackGames()
            ->where('status', '!=', MatchStatus::Cancelled)
            ->max('game_number');
    }

    /** The game on a court right now. */
    public function current(OpenPlaySession $session, Resource $court): ?OpenPlayMatch
    {
        return $session->stackGames()
            ->where('resource_id', $court->id)
            ->where('status', MatchStatus::InProgress)
            ->latest('id')
            ->first();
    }

    /**
     * Without a score the game goes down as played, with no winner.
     */
    public function finish(OpenPlayMatch $game, ?int $team1Score, ?int $team2Score): void
    {
        $game->update([
            'entry1_score' => $team1Score,
            'entry2_score' => $team2Score,
            'status' => MatchStatus::Completed,
            'completed_at' => now(),
        ]);
    }

    public function recordScore(OpenPlayMatch $game, int $team1Score, int $team2Score): void
    {
        $game->update(['entry1_score' => $team1Score, 'entry2_score' => $team2Score]);
    }

    public function cancel(OpenPlayMatch $game): void
    {
        $game->update(['status' => MatchStatus::Cancelled, 'completed_at' => now()]);
    }

    /** A player who leaves mid-game gets neither the win nor the loss. */
    public function withdraw(OpenPlayMatch $game, int $playerId): void
    {
        $game->players()->where('player_id', $playerId)->delete();
    }

    /**
     * Games on court right now, keyed by court.
     *
     * @return Collection<int, OpenPlayMatch>
     */
    public function inProgress(OpenPlaySession $session): Collection
    {
        return $session->stackGames()
            ->with('players')
            ->where('status', MatchStatus::InProgress)
            ->orderBy('id')
            ->get()
            ->keyBy('resource_id')
            ->toBase();
    }

    /**
     * A session's finished games, latest first.
     *
     * @return list<array<string, mixed>>
     */
    public function history(OpenPlaySession $session, int $limit): array
    {
        return $session->stackGames()
            ->with(self::RELATIONS)
            ->where('status', MatchStatus::Completed)
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (OpenPlayMatch $game): array => $this->summary($game))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(OpenPlayMatch $game): array
    {
        return [
            'id' => $game->id,
            'number' => $game->game_number,
            'court' => $game->resource?->name,
            'startedAt' => $game->started_at?->toIso8601String(),
            'completedAt' => $game->completed_at?->toIso8601String(),
            'durationSeconds' => $game->started_at !== null && $game->completed_at !== null
                ? max(0, $game->completed_at->getTimestamp() - $game->started_at->getTimestamp())
                : null,
            'score' => $game->entry1_score !== null && $game->entry2_score !== null
                ? [$game->entry1_score, $game->entry2_score]
                : null,
            'winner' => $game->winningTeam(),
            'levels' => $this->levels($game),
            'teams' => array_map(
                fn (int $team): array => $game->players
                    ->where('team', $team)
                    ->map(fn (OpenPlayMatchPlayer $player): array => [
                        'name' => $player->player?->user?->name ?? __('Player #:id', ['id' => $player->player_id]),
                        'avatar' => self::avatarUrl($player->player?->user?->avatar),
                        'level' => $player->skill_level->value,
                    ])
                    ->values()
                    ->all(),
                [1, 2],
            ),
        ];
    }

    /**
     * The skill levels in a game, highest first. More than one means mixed.
     *
     * @return list<string>
     */
    public function levels(OpenPlayMatch $game): array
    {
        return $game->players
            ->map(fn (OpenPlayMatchPlayer $player): SkillLevel => $player->skill_level)
            ->unique()
            ->sortByDesc(fn (SkillLevel $level): int => $level->rank())
            ->map(fn (SkillLevel $level): string => $level->value)
            ->values()
            ->all();
    }

    public static function avatarUrl(?string $path): ?string
    {
        return $path !== null && $path !== '' ? Storage::disk('avatars')->url($path) : null;
    }
}
