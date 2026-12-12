<?php

namespace App\Services;

use App\Enums\MatchStatus;
use App\Enums\OpenPlayBoardStatus;
use App\Enums\OpenPlayFormat;
use App\Enums\OpenPlayStackStatus;
use App\Enums\PaymentStatus;
use App\Enums\SkillLevel;
use App\Events\OpenPlayDisplayUpdated;
use App\Exceptions\OpenPlayStackException;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayRegistration;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayStackEntry;
use App\Models\Player;
use App\Models\Resource;
use App\Models\User;
use App\Services\OpenPlay\OpenPlayDisplayService;
use App\Services\OpenPlay\PaddleGameService;
use App\Services\OpenPlay\PaddleMatchmaker;
use App\Services\OpenPlay\RecentGames;
use App\Support\OpenPlayAnnouncementSettings;
use App\Support\OpenPlayMatchingSettings;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Runs a paddle-stacking open play session.
 *
 * Players "stack their paddle" to join the line. Whenever a reserved court
 * is free, PaddleMatchmaker picks the next fair group from the line (4 for
 * doubles, 2 for singles) and they are sent to it. When a game ends, everyone
 * on that court goes to the back of the line and the next group is called.
 *
 * Every change runs under a lock on the session row (and any other running
 * one), so two staff phones, or a player and staff, tapping at once can't put
 * a player on two courts.
 */
class OpenPlayStackService
{
    /** Finished games listed on the staff board, for correcting results. */
    private const STAFF_GAMES = 30;

    /** A session may run this long past its end before it is cleared away. */
    private const CLOSE_AFTER_HOURS = 3;

    public function __construct(
        private readonly PaddleMatchmaker $matchmaker,
        private readonly PaddleGameService $games,
    ) {}

    /**
     * Put a registered player at the back of the line, then fill free courts.
     *
     * Staff may stack any player on the session's list, paid or not — they
     * settle payment at the counter. Players stacking themselves go through
     * stackSelf(), which requires a paid spot.
     *
     * @throws OpenPlayStackException
     */
    public function stack(OpenPlaySession $session, Player $player): void
    {
        $this->assertPaddleStacking($session);

        if (! $this->registeredPlayerIds($session)->contains($player->id)) {
            throw new OpenPlayStackException(__('Register this player for the session first.'));
        }

        $this->locked($session, function () use ($session, $player): void {
            $this->placeAtBack($session, $player->id);
            $this->fillCourts($session);
        });
    }

    /**
     * Stack every paid player who hasn't been stacked yet, in the order they
     * registered. Players sitting out stay out.
     *
     * @return int How many players were stacked.
     *
     * @throws OpenPlayStackException
     */
    public function stackEveryone(OpenPlaySession $session): int
    {
        $this->assertPaddleStacking($session);

        return $this->locked($session, function () use ($session): int {
            $this->assertNotEnded($session);

            $stacked = $session->stackEntries()->pluck('player_id');
            $newcomers = $this->registeredPlayerIds($session, paidOnly: true)->diff($stacked)->values();
            $position = $this->nextPosition($session);
            $players = Player::query()->whereKey($newcomers)->get()->keyBy('id');
            $active = $this->activeEntries($session);

            foreach ($newcomers as $playerId) {
                $session->stackEntries()->create([
                    'player_id' => $playerId,
                    'status' => OpenPlayStackStatus::Waiting,
                    'position' => $position++,
                    'waiting_since' => now(),
                    'games_credit' => $this->startingCount($active, $players->get($playerId)),
                ]);
            }

            $this->fillCourts($session);

            return $newcomers->count();
        });
    }

    /**
     * A player stacking their own paddle from their phone.
     *
     * @throws OpenPlayStackException
     */
    public function stackSelf(OpenPlaySession $session, User $user): void
    {
        $playerId = $this->selfPlayerId($session, $user);

        $this->locked($session, function () use ($session, $playerId): void {
            $this->placeAtBack($session, $playerId);
            $this->fillCourts($session);
        });
    }

    /**
     * "Not yet": a waiting player who isn't ready to play keeps their place in
     * line, but isn't called — the next player who may fills in. "Ready" lets
     * them be called again; their wait starts over, so the time they asked to
     * sit doesn't make them overdue.
     *
     * @throws OpenPlayStackException
     */
    public function hold(OpenPlaySession $session, OpenPlayStackEntry $entry, bool $onHold): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($session, $entry, $onHold): void {
            if ($entry->refresh()->status !== OpenPlayStackStatus::Waiting) {
                throw new OpenPlayStackException(__('Only players waiting in line can be held back.'));
            }

            if ($entry->on_hold === $onHold) {
                return;
            }

            $entry->update([
                'on_hold' => $onHold,
                'times_skipped' => 0,
                'waiting_since' => $onHold ? $entry->waiting_since : now(),
            ]);

            $this->fillCourts($session);
        });
    }

    /**
     * Take a player out of the line (or off a court). Their games played are
     * kept, and stacking them again puts them at the back.
     *
     * @throws OpenPlayStackException
     */
    public function sitOut(OpenPlaySession $session, OpenPlayStackEntry $entry): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($session, $entry): void {
            $court = $entry->refresh()->resource;

            $entry->update([
                'status' => OpenPlayStackStatus::SittingOut,
                'resource_id' => null,
            ]);

            $unlocked = $this->unlock($session, $entry);

            if ($court !== null) {
                $this->leaveGame($session, $court, $entry->player_id);
            }

            // Whoever they were locked in with can be called without them.
            if ($unlocked) {
                $this->fillCourts($session);
            }
        });
    }

    /**
     * A player pulling their own paddle from the line. Not while they're on a
     * court: the other players there are counting on them to finish.
     *
     * @throws OpenPlayStackException
     */
    public function sitOutSelf(OpenPlaySession $session, User $user): void
    {
        $playerId = $this->selfPlayerId($session, $user);

        $this->locked($session, function () use ($session, $playerId): void {
            $entry = $session->stackEntries()->where('player_id', $playerId)->first();

            if ($entry === null || $entry->status === OpenPlayStackStatus::SittingOut) {
                throw new OpenPlayStackException(__('Your paddle is not in the stack.'));
            }

            if ($entry->status === OpenPlayStackStatus::Playing) {
                throw new OpenPlayStackException(__('Finish your game first — you are on court right now.'));
            }

            $entry->update(['status' => OpenPlayStackStatus::SittingOut]);

            if ($this->unlock($session, $entry)) {
                $this->fillCourts($session);
            }
        });
    }

    /**
     * Lock two waiting players in as partners: until they are unlocked, or one
     * of them sits out, they are called together and play on the same team.
     * They wait at whichever of their two places is further back.
     *
     * @throws OpenPlayStackException
     */
    public function lockPartners(OpenPlaySession $session, OpenPlayStackEntry $entry, int $partnerEntryId): void
    {
        $this->assertPaddleStacking($session);

        if ($session->team_size->playersPerCourt() !== 4) {
            throw new OpenPlayStackException(__('Partners can only be locked in for doubles.'));
        }

        $this->locked($session, function () use ($session, $entry, $partnerEntryId): void {
            $pair = $session->stackEntries()
                ->with('player.user:id,name')
                ->whereKey([$entry->id, $partnerEntryId])
                ->where('status', OpenPlayStackStatus::Waiting)
                ->get();

            if ($pair->count() !== 2) {
                throw new OpenPlayStackException(__('Pick two players who are waiting in line.'));
            }

            $taken = $pair->first(fn (OpenPlayStackEntry $member): bool => $member->partner_entry_id !== null);

            if ($taken !== null) {
                throw new OpenPlayStackException(__(':name is already locked in with a partner.', ['name' => $this->name($taken)]));
            }

            [$one, $two] = $pair->all();

            // Advanced and Beginner: no setting or override lets them play.
            $refusal = $this->matchmaker->refusal([[$one], [$two]], OpenPlayMatchingSettings::current(), override: true);

            if ($refusal !== null) {
                throw new OpenPlayStackException($refusal);
            }

            $one->update(['partner_entry_id' => $two->id]);
            $two->update(['partner_entry_id' => $one->id]);
        });
    }

    /**
     * @throws OpenPlayStackException
     */
    public function unlockPartners(OpenPlaySession $session, OpenPlayStackEntry $entry): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($session, $entry): void {
            if (! $this->unlock($session, $entry)) {
                throw new OpenPlayStackException(__('That player isn\'t locked in with a partner.'));
            }

            $this->fillCourts($session);
        });
    }

    /**
     * Correct the level a player said they play at. It is their profile's
     * level, so it holds for later sessions too; games already called keep the
     * levels they were called with.
     *
     * @throws OpenPlayStackException
     */
    public function changeLevel(OpenPlaySession $session, Player $player, SkillLevel $level): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($session, $player, $level): void {
            $entry = $session->stackEntries()->where('player_id', $player->id)->first();

            if ($entry === null && ! $this->registeredPlayerIds($session)->contains($player->id)) {
                throw new OpenPlayStackException(__('Register this player for the session first.'));
            }

            // A professional already plays as Advanced: keep their own level.
            if ($player->refresh()->skillLevel() === $level) {
                return;
            }

            $player->update(['experience_level' => $level->value]);

            if ($entry !== null) {
                $this->unlockIfNoLongerCompatible($session, $entry);
            }

            // The new level may be what a waiting group was short of.
            $this->fillCourts($session);
        });
    }

    /**
     * The game on a court has ended: its result is recorded (with no score,
     * as a game with no winner), its players go to the back of the line
     * (see inReturnOrder()), and the next group is called. When winners
     * play winners, the winning team waits there to face the next one.
     *
     * @throws OpenPlayStackException
     */
    public function finishGame(OpenPlaySession $session, Resource $court, ?int $team1Score = null, ?int $team2Score = null): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($session, $court, $team1Score, $team2Score): void {
            $players = $this->onCourt($session, $court);

            if ($players->isEmpty()) {
                throw new OpenPlayStackException(__('There is no game on :court right now.', ['court' => $court->name]));
            }

            $game = $this->games->current($session, $court);

            if ($game !== null) {
                $this->games->finish($game, $team1Score, $team2Score);
            } elseif ($team1Score !== null) {
                // Called before games were recorded: no teams to score.
                throw new OpenPlayStackException(__('This game has no recorded teams. Finish it without a score.'));
            }

            $settings = OpenPlayMatchingSettings::current();
            $position = $this->nextPosition($session);
            $latestGame = $this->games->latestNumber($session);

            foreach ($this->inReturnOrder($game, $players, $settings) as $entry) {
                $entry->update([
                    'status' => OpenPlayStackStatus::Waiting,
                    'rests_through_game' => $latestGame,
                    'resource_id' => null,
                    'position' => $position++,
                    'waiting_since' => now(),
                    'times_skipped' => 0,
                    'games_played' => $entry->games_played + 1,
                ]);
            }

            if ($game !== null && $settings->winnersPlayWinners) {
                $this->holdWinners($session, $game, $players);
                $this->releaseStaleWinners($session, $settings);
            }

            // Filling several courts at once must not bring them straight back.
            $this->fillCourts($session, justFinished: $players->pluck('id')->all());
        });
    }

    /**
     * The running score of the game on a court.
     *
     * @throws OpenPlayStackException
     */
    public function updateScore(OpenPlaySession $session, Resource $court, int $team1Score, int $team2Score): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($session, $court, $team1Score, $team2Score): void {
            $game = $this->games->current($session, $court)
                ?? throw new OpenPlayStackException(__('There is no game on :court right now.', ['court' => $court->name]));

            $this->games->recordScore($game, $team1Score, $team2Score);
        });
    }

    /**
     * Enter or correct the result of a finished game. Rankings are worked out
     * from the games, so they follow.
     *
     * @throws OpenPlayStackException
     */
    public function correctResult(OpenPlaySession $session, OpenPlayMatch $game, int $team1Score, int $team2Score): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($game, $team1Score, $team2Score): void {
            if ($game->refresh()->status !== MatchStatus::Completed) {
                throw new OpenPlayStackException(__('That game has not finished.'));
            }

            $this->games->recordScore($game, $team1Score, $team2Score);
        });
    }

    /**
     * Call the next group to a free court — for staff, when courts aren't
     * filled automatically.
     *
     * @throws OpenPlayStackException
     */
    public function callNext(OpenPlaySession $session, Resource $court): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($session, $court): void {
            if ($this->onCourt($session, $court)->isNotEmpty()) {
                throw new OpenPlayStackException(__('There is already a game on :court.', ['court' => $court->name]));
            }

            $this->assertCallingGroups($session);

            if (! $this->callNextGroup($session, $court, OpenPlayMatchingSettings::current())) {
                throw new OpenPlayStackException(__('No compatible group is waiting.'));
            }
        });
    }

    /**
     * Staff choosing who plays on a court. On a court already in play, the
     * game there is called off and its players get their old place in line
     * back, so one of them can be swapped for someone else.
     *
     * @param  list<int>  $entryIds
     * @param  array<int, int>  $chosenTeams  Team 1 or 2 by entry id; the rest are balanced.
     *
     * @throws OpenPlayStackException
     */
    public function assign(OpenPlaySession $session, Resource $court, array $entryIds, bool $override, array $chosenTeams = []): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($session, $court, $entryIds, $override, $chosenTeams): void {
            $settings = OpenPlayMatchingSettings::current();
            $override = $override && $settings->allowOverride;

            if (! $settings->allowManualAssignment) {
                throw new OpenPlayStackException(__('Manual court assignment is turned off.'));
            }

            $current = $this->onCourt($session, $court);

            // Swapping someone in a game already on is fine to the end.
            if ($current->isEmpty()) {
                $this->assertCallingGroups($session);
            }

            if ($current->isNotEmpty() && ! $override) {
                throw new OpenPlayStackException(__('There is already a game on :court.', ['court' => $court->name]));
            }

            foreach ($current as $entry) {
                $entry->update(['status' => OpenPlayStackStatus::Waiting, 'resource_id' => null]);
            }

            if (($game = $this->games->current($session, $court)) !== null) {
                $this->games->cancel($game);
            }

            $line = $this->callablePlayers($session, $settings);
            $chosen = $line->whereIn('id', $entryIds)->values();
            $size = $session->team_size->playersPerCourt();

            if ($chosen->count() !== count($entryIds)) {
                throw new OpenPlayStackException(__('Someone you picked is no longer waiting. Try again.'));
            }

            if ($chosen->count() !== $size) {
                throw new OpenPlayStackException(__('Pick :count players for a game.', ['count' => $size]));
            }

            $chosenIds = $chosen->pluck('id');
            $alone = $chosen->first(fn (OpenPlayStackEntry $entry): bool => $size === 4
                && $entry->partner_entry_id !== null
                && ! $chosenIds->contains($entry->partner_entry_id));

            if ($alone !== null) {
                throw new OpenPlayStackException(__(':name is locked in with a partner. Pick both, or unlock them first.', [
                    'name' => $this->name($alone),
                ]));
            }

            $teams = $this->matchmaker->split($chosen->all(), $chosenTeams)
                ?? throw new OpenPlayStackException(__('Those teams can\'t be made: each side has :count, and locked-in partners stay together.', ['count' => intdiv($size, 2)]));

            if (($refusal = $this->matchmaker->refusal($teams, $settings, $override)) !== null) {
                throw new OpenPlayStackException($refusal);
            }

            $latestGame = $this->games->latestNumber($session);
            $resting = $chosen->first(fn (OpenPlayStackEntry $entry): bool => ! $settings->allowBackToBack && $entry->isResting($latestGame));

            if ($resting !== null && ! $override) {
                throw new OpenPlayStackException(__(':name has just played and is resting for a game.', [
                    'name' => $this->name($resting),
                ]));
            }

            $rested = $this->rested($session, $line, $settings);
            $ready = $rested->reject(fn (OpenPlayStackEntry $entry): bool => $entry->on_hold);
            $held = collect($this->heldWinners($session, $ready, $settings))->flatten(1)->pluck('id');

            $this->promiseNextGame($session, $ready->whereNotIn('id', $held)->values(), $teams, $settings);
            $this->putOnCourt($session, $court, $teams, $rested);
            $this->fillCourts($session);
        });
    }

    /**
     * Save the matching rules, and call whoever they now allow to play here.
     *
     * @param  array<string, bool|int>  $settings
     *
     * @throws OpenPlayStackException
     */
    public function updateMatching(OpenPlaySession $session, array $settings): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($session, $settings): void {
            OpenPlayMatchingSettings::save($settings);

            // Teams that won while it was on must not reappear when it's back on.
            if (! OpenPlayMatchingSettings::current()->winnersPlayWinners) {
                OpenPlayStackEntry::query()->whereNotNull('won_game_id')->update(['won_game_id' => null]);
            }

            $this->fillCourts($session);
        });
    }

    /**
     * Make the board public and call the first groups. Also picks a session
     * back up after its last games, or after it was ended by mistake.
     *
     * @throws OpenPlayStackException
     */
    public function startBoard(OpenPlaySession $session): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($session): void {
            $current = $session->fresh();

            if ($current->ends_at?->isPast()) {
                throw new OpenPlayStackException(__('The session\'s end time has passed. Edit the end time first.'));
            }

            if ($current->board_status === OpenPlayBoardStatus::Live) {
                throw new OpenPlayStackException(__('This session has already started.'));
            }

            $current->update([
                'board_status' => OpenPlayBoardStatus::Live,
                'board_started_at' => $current->board_status === OpenPlayBoardStatus::LastGames
                    ? $current->board_started_at
                    : now(),
            ]);

            $this->fillCourts($session);
        });
    }

    /**
     * Let the games on court finish, and call no more.
     *
     * @throws OpenPlayStackException
     */
    public function lastGames(OpenPlaySession $session): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($session): void {
            $current = $session->fresh();

            if ($current->board_status !== OpenPlayBoardStatus::Live) {
                throw new OpenPlayStackException(__('This session isn\'t live.'));
            }

            $current->update(['board_status' => OpenPlayBoardStatus::LastGames]);
        });
    }

    /**
     * Clear the line and leave the results on the display.
     *
     * @param  bool  $callOff  Call off games still on court, without a result.
     *
     * @throws OpenPlayStackException
     */
    public function endBoard(OpenPlaySession $session, bool $callOff): void
    {
        $this->assertPaddleStacking($session);

        $this->locked($session, function () use ($session, $callOff): void {
            $status = $session->fresh()->board_status;

            if (! in_array($status, [OpenPlayBoardStatus::Live, OpenPlayBoardStatus::LastGames], true)) {
                throw new OpenPlayStackException(__('This session isn\'t running.'));
            }

            if (! $callOff && $session->stackEntries()->where('status', OpenPlayStackStatus::Playing)->exists()) {
                throw new OpenPlayStackException(__('Games are still on court. Finish them first, or call them off.'));
            }

            $this->clearAway($session);
        });
    }

    /**
     * @return int How many running sessions were checked.
     */
    public function fillRunningSessions(): int
    {
        $sessions = OpenPlaySession::query()
            ->where('format', OpenPlayFormat::PaddleStacking)
            ->where('board_status', OpenPlayBoardStatus::Live)
            ->where('ends_at', '>', now())
            ->get();

        foreach ($sessions as $session) {
            $this->locked($session, fn () => $this->fillCourts($session));
        }

        return $sessions->count();
    }

    /**
     * Clear the line and the courts of sessions that are long over, calling
     * off games nobody finished. Nothing that was recorded is removed.
     *
     * @return int How many sessions were cleared.
     */
    public function closeFinishedSessions(): int
    {
        $sessions = OpenPlaySession::query()
            ->where('format', OpenPlayFormat::PaddleStacking)
            ->where('ends_at', '<', now()->subHours(self::CLOSE_AFTER_HOURS))
            ->where(fn ($query) => $query
                ->whereIn('board_status', [OpenPlayBoardStatus::Live, OpenPlayBoardStatus::LastGames])
                ->orWhereHas('stackEntries', fn ($query) => $query->where('status', '!=', OpenPlayStackStatus::SittingOut)))
            ->get();

        foreach ($sessions as $session) {
            $this->locked($session, fn () => $this->clearAway($session));
        }

        return $sessions->count();
    }

    /**
     * What the courts and the line look like right now, or null for a
     * bracket session.
     *
     * Players see the courts and the line. Staff also get who is sitting out
     * and who has registered but not stacked yet, to stack them.
     *
     * @return array<string, mixed>|null
     */
    public function board(OpenPlaySession $session, bool $forStaff = false): ?array
    {
        if (! $session->isPaddleStacking()) {
            return null;
        }

        $entries = $session->stackEntries()
            ->with(['player:id,user_id,gender,experience_level,skill_rating', 'player.user:id,name,avatar'])
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $byStatus = $entries->groupBy(fn (OpenPlayStackEntry $entry): string => $entry->status->value);
        $playing = $byStatus->get(OpenPlayStackStatus::Playing->value, collect())->groupBy('resource_id');

        $games = $this->games->inProgress($session);

        $courts = $this->courts($session)->map(function (Resource $court) use ($playing, $games): array {
            $game = $games->get($court->id);
            $teams = $game?->players->pluck('team', 'player_id') ?? collect();

            return [
                'id' => $court->id,
                'name' => $court->name,
                'players' => $playing->get($court->id, collect())
                    ->map(fn (OpenPlayStackEntry $entry): array => $this->present($entry, $teams->get($entry->player_id)))
                    ->sortBy('team')
                    ->values()
                    ->all(),
                'game' => $game === null ? null : [
                    'number' => $game->game_number,
                    'startedAt' => $game->started_at?->toIso8601String(),
                    'score' => $game->entry1_score !== null && $game->entry2_score !== null
                        ? [$game->entry1_score, $game->entry2_score]
                        : null,
                    'levels' => $this->games->levels($game),
                    'winnersMatch' => $game->winners_match,
                ],
            ];
        });

        $settings = OpenPlayMatchingSettings::current();
        $size = $session->team_size->playersPerCourt();
        $latestGame = $this->games->latestNumber($session);
        $byId = $entries->keyBy('id');

        $inLine = $this->inCallingOrder($byStatus->get(OpenPlayStackStatus::Waiting->value, collect()), $settings);
        $callable = $this->matchable($session, $inLine)->reject(fn (OpenPlayStackEntry $entry): bool => $entry->on_hold)->values();
        $held = $this->heldWinners($session, $callable, $settings);
        $heldIds = collect($held)->flatten(1)->pluck('id');
        $winner = fn (OpenPlayStackEntry $entry): bool => $heldIds->contains($entry->id);

        // While one locked-in partner rests, both wait. Winners waiting don't rest.
        $resting = fn (OpenPlayStackEntry $entry): bool => ! $settings->allowBackToBack
            && ! $winner($entry)
            && ($entry->isResting($latestGame) || $byId->get($entry->partner_entry_id)?->isResting($latestGame));

        $overdue = fn (OpenPlayStackEntry $entry): bool => ! $entry->on_hold
            && ! $winner($entry)
            && ! $resting($entry)
            && $this->matchmaker->isOverdue($entry, $settings)
            // First games go by check-in order, however long the wait.
            && (! $settings->mixUpPlayers || $entry->games_played > 0 || $entry->times_skipped >= PaddleMatchmaker::MAX_SKIPS);

        $playsNext = fn (OpenPlayStackEntry $entry): bool => $settings->mixUpPlayers
            && $entry->missedDraw()
            && ! $entry->on_hold
            && ! $winner($entry)
            && ! $resting($entry);

        // The order they would be called in: whoever goes ahead of the line
        // (see PaddleMatchmaker::drawOrder(); without a draw, whoever waited
        // too long); then winners waiting; players resting last.
        $drawOrder = $this->matchmaker->drawOrder($inLine->reject($winner)->reject($resting), $settings);
        $waiting = $inLine
            ->sortBy(fn (OpenPlayStackEntry $entry): array => match (true) {
                $winner($entry) => [2, PHP_INT_MAX],
                $resting($entry) => [4, 0],
                $entry->on_hold && $entry->games_played > 0 => [3, 0],
                $settings->mixUpPlayers => $drawOrder($entry),
                $overdue($entry) => [2, $entry->waiting_since?->getTimestamp() ?? 0],
                default => [3, 0],
            })
            ->values();
        $phase = $session->boardPhase();
        $freeCourts = max(1, $courts->filter(fn (array $court): bool => $court['players'] === [])->count());
        $next = $phase === OpenPlayBoardStatus::Live
            ? array_map(
                fn (array $game): array => array_merge(...$game['teams']),
                $this->upcoming(
                    $callable->reject($resting)->values(),
                    $held,
                    $size,
                    $freeCourts,
                    $latestGame,
                    $settings,
                    $this->recentGames($session, $callable, $settings),
                ),
            )
            : [];

        $board = [
            'status' => $phase->value,
            'playersPerCourt' => $size,
            'selfStackOpen' => $session->acceptsSelfStacking(),
            'courts' => $courts->values()->all(),
            'waiting' => $waiting->map(fn (OpenPlayStackEntry $entry): array => [
                ...$this->present($entry),
                'resting' => $resting($entry),
                'winner' => $winner($entry),
                'overdue' => $overdue($entry),
                'playsNext' => $playsNext($entry),
                'onHold' => $entry->on_hold,
                'gamesCredit' => $settings->fewestGamesFirst && $settings->averageLatecomers ? $entry->games_credit : 0,
            ])->values()->all(),
            // Entry ids of the groups the next free courts would get.
            'nextUp' => array_map(
                fn (array $group): array => array_map(fn (OpenPlayStackEntry $entry): int => $entry->id, $group),
                $next,
            ),
        ];

        if (! $forStaff) {
            return $board;
        }

        return [
            ...$board,
            'sittingOut' => $byStatus->get(OpenPlayStackStatus::SittingOut->value, collect())->map(fn (OpenPlayStackEntry $entry): array => $this->present($entry))->values()->all(),
            'notStacked' => $this->notStacked($session, $entries->pluck('player_id')),
            'games' => $this->games->history($session, self::STAFF_GAMES),
            'matching' => $settings->toArray(),
            'announcements' => OpenPlayAnnouncementSettings::current(),
        ];
    }

    /**
     * @throws OpenPlayStackException
     */
    private function selfPlayerId(OpenPlaySession $session, User $user): int
    {
        $this->assertPaddleStacking($session);

        if (! $session->acceptsSelfStacking()) {
            throw new OpenPlayStackException(__('The paddle stack opens :minutes minutes before the session starts.', [
                'minutes' => OpenPlaySession::SELF_STACK_OPENS_MINUTES,
            ]));
        }

        return $session->seatedPlayerIdFor($user)
            ?? throw new OpenPlayStackException(__('Only registered players can stack a paddle in this session.'));
    }

    /**
     * @throws OpenPlayStackException
     */
    private function placeAtBack(OpenPlaySession $session, int $playerId): void
    {
        $this->assertNotEnded($session);

        $entry = $session->stackEntries()->firstOrNew(['player_id' => $playerId]);

        if ($entry->exists && $entry->status === OpenPlayStackStatus::Waiting) {
            throw new OpenPlayStackException(__('That paddle is already in the stack.'));
        }

        if ($entry->exists && $entry->status === OpenPlayStackStatus::Playing) {
            throw new OpenPlayStackException(__('That player is on court right now.'));
        }

        // Level with the others, but never ahead of their own earlier count.
        $count = max(
            $entry->exists ? $entry->queueCount() : 0,
            $this->startingCount($this->activeEntries($session), Player::query()->find($playerId)),
        );

        $entry->fill([
            'status' => OpenPlayStackStatus::Waiting,
            'games_credit' => $count - (int) $entry->games_played,
            'resource_id' => null,
            'position' => $this->nextPosition($session),
            'waiting_since' => now(),
            'times_skipped' => 0,
            'won_game_id' => null,
            'on_hold' => false,
            'missed_draw_game' => null,
        ])->save();
    }

    /**
     * Send the next group to each free court, while the line makes up a fair
     * game — unless staff call the groups themselves.
     *
     * @param  list<int>  $justFinished  Entries that are to stay off this time.
     */
    private function fillCourts(OpenPlaySession $session, array $justFinished = []): void
    {
        $settings = OpenPlayMatchingSettings::current();

        if (! $settings->autoAssign || $session->fresh()->boardPhase() !== OpenPlayBoardStatus::Live) {
            return;
        }

        $busy = $session->stackEntries()
            ->where('status', OpenPlayStackStatus::Playing)
            ->whereNotNull('resource_id')
            ->distinct()
            ->pluck('resource_id');

        foreach ($this->courts($session)->reject(fn (Resource $court): bool => $busy->contains($court->id)) as $court) {
            if (! $this->callNextGroup($session, $court, $settings, $justFinished)) {
                return;
            }
        }
    }

    /**
     * @param  list<int>  $justFinished
     * @return bool False when nobody in line makes up a fair game.
     */
    private function callNextGroup(OpenPlaySession $session, Resource $court, OpenPlayMatchingSettings $settings, array $justFinished = []): bool
    {
        $callable = $this->callablePlayers($session, $settings)->reject(fn (OpenPlayStackEntry $entry): bool => $entry->on_hold)->values();
        $held = $this->heldWinners($session, $callable, $settings);
        $line = $this->rested($session, $callable, $settings);

        if (! $settings->allowBackToBack) {
            $line = $line->whereNotIn('id', $justFinished)->values();
        }

        $size = $session->team_size->playersPerCourt();
        $game = $this->upcoming($line, $held, $size, 1, $this->games->latestNumber($session), $settings, $this->recentGames($session, $callable, $settings))[0] ?? null;

        if ($game === null) {
            return false;
        }

        $others = $line->whereNotIn('id', collect($held)->flatten(1)->pluck('id'))->values();

        if (! $game['winners']) {
            $this->promiseNextGame($session, $others, $game['teams'], $settings);
        }

        $this->putOnCourt($session, $court, $game['teams'], $game['winners'] ? collect() : $others, $game['winners']);

        return true;
    }

    /**
     * The games the next free courts would get, in the order they'd be called.
     * Two winning teams go on before the line, straight from their wins —
     * unless someone in line has waited too long: they play first.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $line  Rested players who may be called, in calling order.
     * @param  list<list<OpenPlayStackEntry>>  $held  Whole winning teams waiting; they need no rest.
     * @param  int  $latestGame  The session's latest game called.
     * @return list<array{teams: array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}, winners: bool}>
     */
    private function upcoming(Collection $line, array $held, int $size, int $courts, int $latestGame, OpenPlayMatchingSettings $settings, RecentGames $recent): array
    {
        $games = [];

        while (count($games) < $courts) {
            $heldIds = collect($held)->flatten(1)->pluck('id');
            $others = $line->whereNotIn('id', $heldIds)->values();
            $overdue = $others->contains(fn (OpenPlayStackEntry $entry): bool => $this->matchmaker->isOverdue($entry, $settings));
            $winners = $this->matchmaker->winnersMatch($held, $settings);
            $teams = $winners === null || $overdue ? $this->matchmaker->next($others, $size, $settings, $recent->after(count($games))) : null;

            if ($teams !== null) {
                $line = $this->withPromises($line, $others, $teams, $latestGame + count($games) + 1, $size, $settings);
                $games[] = ['teams' => $teams, 'winners' => false];
            } elseif ($winners !== null) {
                $games[] = ['teams' => $winners, 'winners' => true];
            } else {
                break;
            }

            $called = collect(end($games)['teams'])->flatten(1)->pluck('id');
            $line = $line->whereNotIn('id', $called)->values();
            $held = array_values(array_filter($held, fn (array $team): bool => ! $called->contains($team[0]->id)));
        }

        return $games;
    }

    /**
     * The line as it will stand once a game is called (see
     * promiseNextGame()), without saving anything.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $line
     * @param  Collection<int, OpenPlayStackEntry>  $drawnFrom
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams
     * @return Collection<int, OpenPlayStackEntry>
     */
    private function withPromises(Collection $line, Collection $drawnFrom, array $teams, int $gameNumber, int $size, OpenPlayMatchingSettings $settings): Collection
    {
        $leftOut = $this->leftOut($drawnFrom, $teams, $size, $settings);

        return $line->map(fn (OpenPlayStackEntry $entry): OpenPlayStackEntry => $leftOut->contains($entry->id)
            ? (clone $entry)->setAttribute('missed_draw_game', $entry->missed_draw_game ?? $gameNumber)
            : $entry);
    }

    /**
     * Whoever the game could have been drawn from, but who isn't in it, plays
     * in the next one. Also when staff picked the players themselves.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $line  Everyone who could have been called, in order.
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams  Who was called.
     */
    private function promiseNextGame(OpenPlaySession $session, Collection $line, array $teams, OpenPlayMatchingSettings $settings): void
    {
        $leftOut = $this->leftOut($line, $teams, $session->team_size->playersPerCourt(), $settings);

        $session->stackEntries()
            ->whereKey($leftOut)
            ->whereNull('missed_draw_game')
            ->update(['missed_draw_game' => $this->games->latestNumber($session) + 1]);
    }

    /**
     * Entry ids the game could have been drawn from, but that aren't in it.
     * Not players yet to play their first game: those go on in the order they
     * checked in, with no draw to miss.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $line
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams
     * @return Collection<int, int>
     */
    private function leftOut(Collection $line, array $teams, int $size, OpenPlayMatchingSettings $settings): Collection
    {
        if (! $settings->mixUpPlayers) {
            return collect();
        }

        return $this->matchmaker->drawPool($line, $size, $settings)
            ->filter(fn (OpenPlayStackEntry $entry): bool => $entry->games_played > 0)
            ->pluck('id')
            ->diff(collect($teams)->flatten(1)->pluck('id'))
            ->values();
    }

    /**
     * Who the players in line were with in their last game, when the venue
     * mixes players up. The seed changes with every game called.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $entries
     */
    private function recentGames(OpenPlaySession $session, Collection $entries, OpenPlayMatchingSettings $settings): RecentGames
    {
        $seed = $session->id * 100000 + $this->games->latestNumber($session);

        if (! $settings->mixUpPlayers || $entries->isEmpty()) {
            return new RecentGames(seed: $seed);
        }

        $entryOf = $entries->pluck('id', 'player_id');
        $with = [];
        $partners = [];

        $games = $session->stackGames()
            ->with('players:id,open_play_match_id,player_id,team')
            ->where('status', MatchStatus::Completed)
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->limit(max(10, $entries->count()))
            ->get();

        // Newest first: each player's first game seen is their last one.
        foreach ($games as $game) {
            foreach ($game->players as $player) {
                $id = $entryOf->get($player->player_id);

                if ($id === null || isset($with[$id])) {
                    continue;
                }

                $others = $game->players->where('player_id', '!=', $player->player_id);
                $toEntries = fn (Collection $players): array => $players->map(fn ($other): ?int => $entryOf->get($other->player_id))->filter()->values()->all();

                $with[$id] = $toEntries($others);
                $partners[$id] = $toEntries($others->where('team', $player->team));
            }
        }

        return new RecentGames($with, $partners, $seed);
    }

    /**
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams
     * @param  Collection<int, OpenPlayStackEntry>  $line  Everyone who could have been called, in order.
     * @param  bool  $winnersMatch  Two winning teams, as they won.
     */
    private function putOnCourt(OpenPlaySession $session, Resource $court, array $teams, Collection $line, bool $winnersMatch = false): void
    {
        $called = collect($teams)->flatten(1);
        $calledIds = $called->pluck('id');

        // A winning team split up by staff is no longer one: the rest rejoin the line.
        $wonGames = $called->pluck('won_game_id')->filter()->unique()->values();

        if ($wonGames->isNotEmpty()) {
            $session->stackEntries()->whereIn('won_game_id', $wonGames)->update(['won_game_id' => null]);
        }

        $session->stackEntries()->whereKey($calledIds)->update([
            'status' => OpenPlayStackStatus::Playing,
            'resource_id' => $court->id,
            'times_skipped' => 0,
            'won_game_id' => null,
            'on_hold' => false,
            'missed_draw_game' => null,
        ]);

        // Everyone in line ahead of the last player called was passed over.
        $lineIds = $line->pluck('id')->values();
        $lastPlace = (int) $lineIds->intersect($calledIds)->keys()->max();
        $skipped = $lineIds->take($lastPlace)->diff($calledIds);

        $session->stackEntries()->whereKey($skipped)->increment('times_skipped');

        $this->games->start($session, $court, $teams, $winnersMatch);
    }

    /**
     * The order a finished game's players rejoin the line in: a winner, then
     * a loser, then the other winner and the other loser. Within each team,
     * whoever has played fewer games goes first. Without a winner they keep
     * the order they came on.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $players  Who was on court, in the order they came on.
     * @return Collection<int, OpenPlayStackEntry>
     */
    private function inReturnOrder(?OpenPlayMatch $game, Collection $players, OpenPlayMatchingSettings $settings): Collection
    {
        $team = $game?->winningTeam();

        if ($team === null) {
            return $players;
        }

        $winnerIds = $game->players()->where('team', $team)->pluck('player_id');

        [$winners, $losers] = $players
            ->sortBy(fn (OpenPlayStackEntry $entry): int => $entry->queueCount($settings->averageLatecomers))
            ->partition(fn (OpenPlayStackEntry $entry): bool => $winnerIds->contains($entry->player_id));

        // Padded, as a team is short when someone left mid-game.
        return $winners->values()
            ->pad($losers->count(), null)
            ->zip($losers->values())
            ->flatten(1)
            ->filter()
            ->values();
    }

    /**
     * The winning team of a game called from the line waits, as a team, to
     * face another winning team. Winners of a winners' game don't: they go
     * back to the line like everyone else, so no team keeps a court.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $players  Who was on court.
     */
    private function holdWinners(OpenPlaySession $session, OpenPlayMatch $game, Collection $players): void
    {
        $team = $game->winningTeam();

        if ($team === null || $game->winners_match) {
            return;
        }

        $winners = $game->players()->where('team', $team)->pluck('player_id');

        $session->stackEntries()
            ->whereKey($players->pluck('id'))
            ->whereIn('player_id', $winners)
            ->update(['won_game_id' => $game->id]);
    }

    /**
     * Whole winning teams waiting to face another, longest waiting first. A
     * team missing a player isn't one any more: whoever is left waits in the
     * line as usual.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting  Callable players, with players loaded.
     * @return list<list<OpenPlayStackEntry>>
     */
    private function heldWinners(OpenPlaySession $session, Collection $waiting, OpenPlayMatchingSettings $settings): array
    {
        if (! $settings->winnersPlayWinners) {
            return [];
        }

        $side = intdiv($session->team_size->playersPerCourt(), 2);

        return $waiting
            ->whereNotNull('won_game_id')
            ->groupBy('won_game_id')
            ->filter(fn (Collection $team): bool => $team->count() === $side)
            ->sortBy(fn (Collection $team): int => (int) $team->min('position'))
            ->map(fn (Collection $team): array => $team->sortBy('position')->values()->all())
            ->values()
            ->all();
    }

    /**
     * A winning team that no other waiting winners may play, and that has sat
     * through a new game on every court since it won, goes back to the line:
     * to the place it got when its game ended, so it loses nothing.
     */
    private function releaseStaleWinners(OpenPlaySession $session, OpenPlayMatchingSettings $settings): void
    {
        $held = $this->heldWinners($session, $this->callablePlayers($session, $settings), $settings);
        $latestGame = $this->games->latestNumber($session);
        $courts = max(1, $this->courts($session)->count());

        foreach ($held as $index => $team) {
            $waited = $latestGame - (int) $team[0]->rests_through_game;

            $hasOpponent = collect($held)->contains(fn (array $other, int $otherIndex): bool => $otherIndex !== $index
                && $this->matchmaker->refusal([$team, $other], $settings, override: false) === null);

            if ($waited >= $courts && ! $hasOpponent) {
                $session->stackEntries()->where('won_game_id', $team[0]->won_game_id)->update(['won_game_id' => null]);
            }
        }
    }

    /**
     * Who is here to be called, in calling order — including players resting
     * after a game (see rested()).
     *
     * @return Collection<int, OpenPlayStackEntry>
     */
    private function callablePlayers(OpenPlaySession $session, OpenPlayMatchingSettings $settings): Collection
    {
        $waiting = $session->stackEntries()
            ->with('player')
            ->where('status', OpenPlayStackStatus::Waiting)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return $this->matchable($session, $this->inCallingOrder($waiting, $settings));
    }

    /**
     * Fewest games first, when that is the rule, then place in line. Locked-in
     * partners come one after the other, at the place of the later one.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $entries
     * @return Collection<int, OpenPlayStackEntry>
     */
    private function inCallingOrder(Collection $entries, OpenPlayMatchingSettings $settings): Collection
    {
        $byId = $entries->keyBy('id');

        $own = fn (OpenPlayStackEntry $entry): array => [
            $settings->fewestGamesFirst ? $entry->queueCount($settings->averageLatecomers) : 0,
            $entry->position,
            $entry->id,
        ];

        $order = function (OpenPlayStackEntry $entry) use ($byId, $own): array {
            $partner = $byId->get($entry->partner_entry_id);

            return [...($partner !== null ? max($own($entry), $own($partner)) : $own($entry)), ...$own($entry)];
        };

        return $entries
            ->sort(fn (OpenPlayStackEntry $a, OpenPlayStackEntry $b): int => $order($a) <=> $order($b))
            ->values()
            ->toBase();
    }

    /**
     * Leaves out players who have just finished: they sit out until another
     * game has been called.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $line
     * @return Collection<int, OpenPlayStackEntry>
     */
    private function rested(OpenPlaySession $session, Collection $line, OpenPlayMatchingSettings $settings): Collection
    {
        if ($settings->allowBackToBack) {
            return $line;
        }

        $latestGame = $this->games->latestNumber($session);

        return $line->reject(fn (OpenPlayStackEntry $entry): bool => $entry->isResting($latestGame))->values();
    }

    /**
     * Players in the rotation now: waiting or on a court.
     *
     * @return Collection<int, OpenPlayStackEntry>
     */
    private function activeEntries(OpenPlaySession $session): Collection
    {
        return $session->stackEntries()
            ->with('player')
            ->whereIn('status', [OpenPlayStackStatus::Waiting, OpenPlayStackStatus::Playing])
            ->get()
            ->filter(fn (OpenPlayStackEntry $entry): bool => $entry->player !== null)
            ->toBase();
    }

    /**
     * The count someone joining the line starts from: the average of their
     * level, or of everyone when they are the first of it. Zero at the start.
     * Always recorded, so the rule can be switched on mid-session.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $active
     */
    private function startingCount(Collection $active, ?Player $player): int
    {
        if ($player === null) {
            return 0;
        }

        $sameLevel = $active->filter(fn (OpenPlayStackEntry $entry): bool => $entry->player->skillLevel() === $player->skillLevel());
        $others = $sameLevel->isNotEmpty() ? $sameLevel : $active;

        return (int) round((float) $others->avg(fn (OpenPlayStackEntry $entry): int => $entry->queueCount()));
    }

    /**
     * Leaves out removed players and anyone on court in another session.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting
     * @return Collection<int, OpenPlayStackEntry>
     */
    private function matchable(OpenPlaySession $session, Collection $waiting): Collection
    {
        $playingElsewhere = OpenPlayStackEntry::query()
            ->whereIn('player_id', $waiting->pluck('player_id'))
            ->where('open_play_session_id', '!=', $session->id)
            ->where('status', OpenPlayStackStatus::Playing)
            ->whereHas('openPlaySession', fn ($query) => $query->where('ends_at', '>', now()))
            ->pluck('player_id');

        return $waiting
            ->reject(fn (OpenPlayStackEntry $entry): bool => $entry->player === null || $playingElsewhere->contains($entry->player_id))
            ->values()
            ->toBase();
    }

    /**
     * Who is on a court, in the order they were called.
     *
     * @return Collection<int, OpenPlayStackEntry>
     */
    private function onCourt(OpenPlaySession $session, Resource $court): Collection
    {
        return $session->stackEntries()
            ->where('status', OpenPlayStackStatus::Playing)
            ->where('resource_id', $court->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /** Ends the session: nobody in line or on court, unfinished games called off. */
    private function clearAway(OpenPlaySession $session): void
    {
        $this->games->inProgress($session)->each($this->games->cancel(...));

        $session->stackEntries()->update([
            'status' => OpenPlayStackStatus::SittingOut,
            'resource_id' => null,
            'partner_entry_id' => null,
            'won_game_id' => null,
            'on_hold' => false,
        ]);

        $session->fresh()->update(['board_status' => OpenPlayBoardStatus::Ended]);
    }

    /**
     * @throws OpenPlayStackException
     */
    private function assertNotEnded(OpenPlaySession $session): void
    {
        if ($session->fresh()->board_status === OpenPlayBoardStatus::Ended) {
            throw new OpenPlayStackException(__('This session has ended.'));
        }
    }

    /**
     * @throws OpenPlayStackException
     */
    private function assertCallingGroups(OpenPlaySession $session): void
    {
        $message = match ($session->fresh()->boardPhase()) {
            OpenPlayBoardStatus::Live => null,
            OpenPlayBoardStatus::NotStarted => __('Start the session first.'),
            OpenPlayBoardStatus::LastGames => __('These are the last games. Press Keep playing to call more groups.'),
            OpenPlayBoardStatus::Ended => __('This session has ended.'),
        };

        if ($message !== null) {
            throw new OpenPlayStackException($message);
        }
    }

    /**
     * @return bool Whether they were locked in with anyone.
     */
    private function unlock(OpenPlaySession $session, OpenPlayStackEntry $entry): bool
    {
        return $session->stackEntries()
            ->whereNotNull('partner_entry_id')
            ->where(fn ($query) => $query->whereKey($entry->id)->orWhere('partner_entry_id', $entry->id))
            ->update(['partner_entry_id' => null]) > 0;
    }

    /** Partners who can never share a game would never be called. */
    private function unlockIfNoLongerCompatible(OpenPlaySession $session, OpenPlayStackEntry $entry): void
    {
        $partner = $session->stackEntries()->whereKey($entry->partner_entry_id)->first();

        if ($partner !== null
            && $this->matchmaker->refusal([[$entry], [$partner]], OpenPlayMatchingSettings::current(), override: true) !== null) {
            $this->unlock($session, $entry);
        }
    }

    private function name(OpenPlayStackEntry $entry): string
    {
        return $entry->player?->user?->name ?? __('That player');
    }

    /**
     * A player taken off a court mid-game. When they were the last one, the
     * game is off and the court goes to the next group.
     */
    private function leaveGame(OpenPlaySession $session, Resource $court, int $playerId): void
    {
        $game = $this->games->current($session, $court);

        if ($game !== null) {
            $this->games->withdraw($game, $playerId);
        }

        if ($this->onCourt($session, $court)->isNotEmpty()) {
            return;
        }

        if ($game !== null) {
            $this->games->cancel($game);
        }

        $this->fillCourts($session);
    }

    /**
     * The session's reserved courts, in court-number order.
     *
     * @return Collection<int, resource>
     */
    private function courts(OpenPlaySession $session): Collection
    {
        return $session->resources()
            ->orderBy('resource_number')
            ->orderBy('name')
            ->get(['resources.id', 'resources.name'])
            ->toBase();
    }

    private function nextPosition(OpenPlaySession $session): int
    {
        return (int) $session->stackEntries()->max('position') + 1;
    }

    /**
     * Everyone on the session's list: each registration's player and their
     * named partner.
     *
     * @return Collection<int, int>
     */
    private function registeredPlayerIds(OpenPlaySession $session, bool $paidOnly = false): Collection
    {
        return $session->registrations()
            ->when($paidOnly, fn ($query) => $query->where('payment_status', PaymentStatus::Paid))
            ->orderBy('id')
            ->get(['player_id', 'partner_player_id'])
            ->flatMap(fn (OpenPlayRegistration $registration): array => [$registration->player_id, $registration->partner_player_id])
            ->filter()
            ->unique()
            ->values()
            ->toBase();
    }

    /**
     * Registered players with no stack entry yet, for staff to stack.
     *
     * @param  Collection<int, int>  $stackedPlayerIds
     * @return list<array<string, mixed>>
     */
    private function notStacked(OpenPlaySession $session, Collection $stackedPlayerIds): array
    {
        $registrations = $session->registrations()
            ->with(['player:id,user_id,gender,experience_level', 'player.user:id,name,avatar', 'partner:id,user_id,gender,experience_level', 'partner.user:id,name,avatar'])
            ->orderBy('id')
            ->get();

        return $registrations
            ->flatMap(fn (OpenPlayRegistration $registration): array => array_filter([
                [$registration->player, $registration->payment_status],
                $registration->partner !== null ? [$registration->partner, $registration->payment_status] : null,
            ]))
            ->reject(fn (array $pair): bool => $pair[0] === null || $stackedPlayerIds->contains($pair[0]->id))
            ->unique(fn (array $pair): int => $pair[0]->id)
            ->map(fn (array $pair): array => [
                'playerId' => $pair[0]->id,
                'name' => $pair[0]->user?->name ?? __('Player #:id', ['id' => $pair[0]->id]),
                'avatar' => PaddleGameService::avatarUrl($pair[0]->user?->avatar),
                'gender' => $pair[0]->gender,
                'skillLevel' => $pair[0]->skillLevel()->value,
                'paid' => $pair[1] === PaymentStatus::Paid,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(OpenPlayStackEntry $entry, ?int $team = null): array
    {
        return [
            'id' => $entry->id,
            'playerId' => $entry->player_id,
            'name' => $entry->player?->user?->name ?? __('Player #:id', ['id' => $entry->player_id]),
            'avatar' => PaddleGameService::avatarUrl($entry->player?->user?->avatar),
            'gender' => $entry->player?->gender,
            'skillLevel' => ($entry->player?->skillLevel() ?? SkillLevel::Beginner)->value,
            'team' => $team,
            'partnerId' => $entry->partner_entry_id,
            'waitingSince' => $entry->status === OpenPlayStackStatus::Waiting ? $entry->waiting_since?->toIso8601String() : null,
            'gamesPlayed' => $entry->games_played,
        ];
    }

    /**
     * @throws OpenPlayStackException
     */
    private function assertPaddleStacking(OpenPlaySession $session): void
    {
        if (! $session->isPaddleStacking()) {
            throw new OpenPlayStackException(__('This session runs as a bracket, not paddle stacking.'));
        }
    }

    /**
     * Run a stack change while holding the session row, so concurrent taps
     * apply one after the other instead of racing, then refresh the displays.
     *
     * Every running session is held, always in id order: someone stacked in
     * two overlapping sessions must not be called by both at once. The ids are
     * read before the transaction so that its first read is the lock itself,
     * and what it reads next is what the previous holder committed.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function locked(OpenPlaySession $session, Closure $callback): mixed
    {
        $sessionIds = OpenPlaySession::query()
            ->where('format', OpenPlayFormat::PaddleStacking)
            ->where('ends_at', '>', now())
            ->pluck('id')
            ->push($session->id)
            ->unique();

        $result = DB::transaction(function () use ($sessionIds, $callback): mixed {
            OpenPlaySession::query()->whereKey($sessionIds)->orderBy('id')->lockForUpdate()->get(['id']);

            return $callback();
        });

        Cache::forget(OpenPlayDisplayService::CACHE_KEY);
        OpenPlayDisplayUpdated::broadcastSafely();

        return $result;
    }
}
