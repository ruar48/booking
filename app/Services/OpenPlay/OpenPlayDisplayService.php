<?php

namespace App\Services\OpenPlay;

use App\Enums\MatchStatus;
use App\Enums\OpenPlayFormat;
use App\Enums\OpenPlayStackStatus;
use App\Enums\SkillLevel;
use App\Events\OpenPlayDisplayUpdated;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Services\OpenPlayStackService;
use App\Support\OpenPlayAnnouncementSettings;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * What the public live display shows. Anyone can open it, so players appear
 * by first name and last initial, and nothing else about them leaves here but
 * their photo, level and results.
 */
class OpenPlayDisplayService
{
    public const CACHE_KEY = 'open-play.display';

    /**
     * Shared by every phone at the venue. Forgotten on each queue change, so
     * this only bounds how stale names, courts or the clock can get.
     */
    private const CACHE_SECONDS = 5;

    private const RECENT_GAMES = 20;

    /** How long an overrunning session stays up while games are still on. */
    private const OVERRUN_HOURS = 3;

    public function __construct(
        private readonly OpenPlayStackService $stackService,
        private readonly PaddleGameService $games,
        private readonly OpenPlayLeaderboard $leaderboard,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function current(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): array => $this->build());
    }

    /** Turns the voice on or off on every open display. */
    public function setAnnouncements(bool $enabled): void
    {
        OpenPlayAnnouncementSettings::save($enabled);

        Cache::forget(self::CACHE_KEY);
        OpenPlayDisplayUpdated::broadcastSafely();
    }

    /**
     * Finished games from every session, latest first.
     */
    public function history(?SkillLevel $level): LengthAwarePaginator
    {
        return OpenPlayMatch::query()
            ->with([...PaddleGameService::RELATIONS, 'openPlaySession:id,title'])
            ->whereNotNull('game_number')
            ->where('status', MatchStatus::Completed)
            ->when($level !== null, fn ($query) => $query
                ->whereHas('players', fn ($query) => $query->where('skill_level', $level)))
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->paginate(self::RECENT_GAMES)
            ->withQueryString()
            ->through(fn (OpenPlayMatch $game): array => [
                ...$this->publicGame($this->games->summary($game)),
                'session' => $game->openPlaySession?->title,
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function build(): array
    {
        $session = $this->session();

        if ($session === null) {
            return [
                'session' => null,
                'announcements' => OpenPlayAnnouncementSettings::enabled(),
                'playersPerCourt' => 4,
                'courts' => [],
                'queue' => [],
                'games' => [],
                'leaderboards' => ['session' => $this->publicStandings(null), 'allTime' => $this->publicStandings(null)],
            ];
        }

        $board = $this->stackService->board($session);
        $ended = $this->status($session) === 'ended';
        $next = $ended ? [] : $board['nextUp'];

        // With several courts free at once, each takes the next group in turn.
        $groups = $next;
        $waiting = collect($board['waiting'])->keyBy('id');
        $courts = [];

        foreach ($board['courts'] as $court) {
            $free = $court['players'] === [];
            $group = $free ? (array_shift($groups) ?? []) : [];

            $courts[] = [
                'id' => $court['id'],
                'name' => $court['name'],
                'status' => match (true) {
                    ! $free => 'in_progress',
                    $group !== [] => 'next_up',
                    default => 'available',
                },
                'game' => $court['game'],
                'players' => array_map($this->publicPlayer(...), $court['players']),
                'nextUp' => array_map(fn (int $id): array => $this->publicPlayer($waiting->get($id)), $group),
            ];
        }

        $firstGroup = $next[0] ?? [];

        return [
            'session' => [
                'title' => $session->title,
                'location' => $session->location,
                'startsAt' => $session->starts_at?->toIso8601String(),
                'endsAt' => $session->ends_at?->toIso8601String(),
                'status' => $this->status($session),
            ],
            'announcements' => OpenPlayAnnouncementSettings::enabled(),
            'playersPerCourt' => $board['playersPerCourt'],
            'courts' => $courts,
            'queue' => $ended ? [] : array_map(fn (array $player): array => [
                ...$this->publicPlayer($player),
                'nextUp' => in_array($player['id'], $firstGroup, true),
                'resting' => $player['resting'],
                'gamesCredit' => $player['gamesCredit'],
            ], $board['waiting']),
            'games' => array_map($this->publicGame(...), $this->games->history($session, self::RECENT_GAMES)),
            'leaderboards' => [
                'session' => $this->publicStandings($session),
                'allTime' => $this->publicStandings(null),
            ],
        ];
    }

    /**
     * The session to show: the one running now; else one running over with
     * games still on; else today's finished one; else the next one; else the
     * last one, for its results.
     */
    private function session(): ?OpenPlaySession
    {
        $sessions = fn () => OpenPlaySession::query()
            ->where('format', OpenPlayFormat::PaddleStacking)
            // A draft without a start time has nothing to show.
            ->whereNotNull('starts_at');

        return $sessions()
            ->where('starts_at', '<=', now()->addMinutes(OpenPlaySession::SELF_STACK_OPENS_MINUTES))
            ->where('ends_at', '>', now())
            ->orderBy('starts_at')
            ->first()
            ?? $sessions()
                ->whereBetween('ends_at', [now()->subHours(self::OVERRUN_HOURS), now()])
                ->whereHas('stackEntries', fn ($query) => $query->where('status', OpenPlayStackStatus::Playing))
                ->orderByDesc('ends_at')
                ->first()
            ?? $sessions()
                ->whereBetween('ends_at', [now()->startOfDay(), now()])
                ->orderByDesc('ends_at')
                ->first()
            ?? $sessions()
                ->where('starts_at', '>', now())
                ->orderBy('starts_at')
                ->first()
            ?? $sessions()
                ->orderByDesc('starts_at')
                ->first();
    }

    /**
     * @return 'live'|'upcoming'|'ended'
     */
    private function status(OpenPlaySession $session): string
    {
        $inPlay = $session->stackEntries()->where('status', OpenPlayStackStatus::Playing)->exists();

        return match (true) {
            $inPlay => 'live',
            $session->starts_at->isFuture() => 'upcoming',
            ($session->ends_at ?? $session->starts_at->copy()->endOfDay())->isPast() => 'ended',
            default => 'live',
        };
    }

    /**
     * @param  array<string, mixed>  $player  From OpenPlayStackService::board().
     * @return array<string, mixed>
     */
    private function publicPlayer(array $player): array
    {
        return [
            'id' => $player['id'],
            'name' => $this->publicName($player['name']),
            'avatar' => $player['avatar'],
            'level' => $player['skillLevel'],
            'team' => $player['team'],
            'waitingSince' => $player['waitingSince'],
            'gamesPlayed' => $player['gamesPlayed'],
        ];
    }

    /**
     * @param  array<string, mixed>  $game  From PaddleGameService::summary().
     * @return array<string, mixed>
     */
    private function publicGame(array $game): array
    {
        $game['teams'] = array_map(fn (array $team): array => array_map(
            fn (array $player): array => [...$player, 'name' => $this->publicName($player['name'])],
            $team,
        ), $game['teams']);

        return $game;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function publicStandings(?OpenPlaySession $session): array
    {
        return array_map(
            fn (array $row): array => [...$row, 'name' => $this->publicName($row['name'])],
            $this->leaderboard->standings($session),
        );
    }

    /** "Sarah Jane Mendoza" → "Sarah M." */
    private function publicName(string $name): string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($words) < 2) {
            return $words[0] ?? __('Player');
        }

        return $words[0].' '.Str::upper(Str::substr($words[count($words) - 1], 0, 1)).'.';
    }
}
