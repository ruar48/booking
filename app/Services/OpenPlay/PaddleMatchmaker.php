<?php

namespace App\Services\OpenPlay;

use App\Enums\SkillLevel;
use App\Models\OpenPlayStackEntry;
use App\Support\OpenPlayMatchingSettings;
use Illuminate\Support\Collection;

/**
 * Decides who from the paddle stack plays together, and on which team. Reads
 * the line it is given and changes nothing: OpenPlayStackService owns the
 * queue and the courts.
 *
 * Players only ever move down a level, and only one: a mixed game belongs to
 * the lower of its two levels, so the players moving down can be at most half
 * of it. Within a level the order of the line is never changed: it arrives
 * already sorted, and only with players who may be called.
 *
 * The game is built around whoever is first in line, with the next players
 * who may join them — or, when same level comes first, with their own level if
 * it can fill the court. Only when no fair game includes them does the next
 * person in line get to lead one.
 *
 * Every entry passed in must have its player loaded.
 */
class PaddleMatchmaker
{
    /**
     * How many groups may be called past a waiting player before the next
     * game they are allowed to play in has to include them.
     */
    public const MAX_SKIPS = 3;

    /**
     * The group to call next, split into its two teams, or null when nobody
     * in line makes up a fair game.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting  Front of the line first.
     * @param  int  $size  Players per court.
     * @return array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}|null
     */
    public function next(Collection $waiting, int $size, OpenPlayMatchingSettings $settings): ?array
    {
        $candidates = $this->candidates($waiting, $size, $settings);

        if ($candidates === []) {
            return null;
        }

        usort($candidates, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        [$overdue, $others] = $waiting->partition(fn (OpenPlayStackEntry $entry): bool => $entry->times_skipped >= self::MAX_SKIPS);

        foreach ($overdue->concat($others) as $leader) {
            foreach ($candidates as $candidate) {
                if (in_array($leader, $candidate['entries'], true)) {
                    return $candidate['teams'];
                }
            }
        }

        return null;
    }

    /**
     * The groups that would be called if this many courts came free now.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting  Front of the line first.
     * @return list<list<OpenPlayStackEntry>>
     */
    public function plan(Collection $waiting, int $size, int $courts, OpenPlayMatchingSettings $settings): array
    {
        $groups = [];

        while (count($groups) < $courts && ($teams = $this->next($waiting, $size, $settings)) !== null) {
            $group = array_merge(...$teams);
            $groups[] = $group;
            $waiting = $waiting->reject(fn (OpenPlayStackEntry $entry): bool => in_array($entry, $group, true))->values();
        }

        return $groups;
    }

    /**
     * Why staff may not put these teams on a court together, or null when they
     * may. An override lifts the mixing rules, but never the last one:
     * Advanced players and Beginners don't share a game.
     *
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams
     */
    public function refusal(array $teams, OpenPlayMatchingSettings $settings, bool $override): ?string
    {
        $entries = array_merge(...$teams);
        $ranks = array_map(fn (OpenPlayStackEntry $entry): int => $this->level($entry)->rank(), $entries);
        $top = max($ranks);
        $bottom = min($ranks);

        if ($top - $bottom > 1) {
            return __('Advanced players can never be placed in a game with Beginners.');
        }

        if ($override || $top === $bottom) {
            return null;
        }

        [$high, $low] = $bottom === SkillLevel::Intermediate->rank()
            ? [SkillLevel::Advanced, SkillLevel::Intermediate]
            : [SkillLevel::Intermediate, SkillLevel::Beginner];

        if (! $this->mixes($high, $settings)) {
            return __(':high and :low mixing is turned off.', ['high' => $high->label(), 'low' => $low->label()]);
        }

        if (count(array_keys($ranks, $top, true)) > intdiv(count($ranks), 2)) {
            return __('That would move :low players up into a :high game.', ['high' => $high->label(), 'low' => $low->label()]);
        }

        if ($this->levelGap($teams) > $settings->maxTeamGap) {
            return __('Those teams are too uneven.');
        }

        return null;
    }

    /**
     * The fairest two teams from a group: closest by skill level, then by
     * skill rating. Players whose team was chosen for them stay on it; null
     * when a team was chosen for too many of them.
     *
     * @param  list<OpenPlayStackEntry>  $entries
     * @param  array<int, int>  $chosen  Team 1 or 2, by entry id.
     * @return array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}|null
     */
    public function split(array $entries, array $chosen = []): ?array
    {
        if (count($entries) === 4) {
            [$a, $b, $c, $d] = $entries;
            $splits = [[[$a, $b], [$c, $d]], [[$a, $c], [$b, $d]], [[$a, $d], [$b, $c]]];
        } else {
            $half = intdiv(count($entries), 2);
            $splits = [[array_slice($entries, 0, $half), array_slice($entries, $half)]];
        }

        if ($chosen !== []) {
            $splits = array_filter(
                [...$splits, ...array_map(array_reverse(...), $splits)],
                fn (array $teams): bool => collect($teams)->every(
                    fn (array $team, int $index): bool => collect($team)->every(
                        fn (OpenPlayStackEntry $entry): bool => ($chosen[$entry->id] ?? $index + 1) === $index + 1,
                    ),
                ),
            );
        }

        usort($splits, fn (array $one, array $two): int => [$this->levelGap($one), $this->ratingGap($one)]
            <=> [$this->levelGap($two), $this->ratingGap($two)]);

        return $splits[0] ?? null;
    }

    /**
     * Every fair game the line can make up, always from the front of each
     * level's own line. "order" sorts a player's best one first: same level before
     * mixed and then the most even teams (when same level comes first), then
     * the fewest games played (when that is the rule), then place in line.
     *
     * @param  Collection<int, OpenPlayStackEntry>  $waiting
     * @return list<array{entries: list<OpenPlayStackEntry>, teams: array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}, order: list<int>}>
     */
    private function candidates(Collection $waiting, int $size, OpenPlayMatchingSettings $settings): array
    {
        $lines = [];
        $places = $waiting->values()->mapWithKeys(fn (OpenPlayStackEntry $entry, int $place): array => [$entry->id => $place])->all();

        foreach (SkillLevel::cases() as $level) {
            $lines[$level->value] = $waiting
                ->filter(fn (OpenPlayStackEntry $entry): bool => $this->level($entry) === $level)
                ->values();
        }

        $candidates = [];

        foreach ($lines as $line) {
            if ($line->count() >= $size) {
                $candidates[] = $this->candidate($line->take($size), $places, mixed: false, settings: $settings);
            }
        }

        foreach ([[SkillLevel::Advanced, SkillLevel::Intermediate], [SkillLevel::Intermediate, SkillLevel::Beginner]] as [$high, $low]) {
            if (! $this->mixes($high, $settings)) {
                continue;
            }

            for ($movingDown = 1; $movingDown <= intdiv($size, 2); $movingDown++) {
                $stayers = $size - $movingDown;

                if ($lines[$high->value]->count() < $movingDown || $lines[$low->value]->count() < $stayers) {
                    continue;
                }

                $group = $lines[$high->value]->take($movingDown)->concat($lines[$low->value]->take($stayers));
                $candidate = $this->candidate($group, $places, mixed: true, settings: $settings);

                if ($this->levelGap($candidate['teams']) <= $settings->maxTeamGap) {
                    $candidates[] = $candidate;
                }
            }
        }

        return $candidates;
    }

    /**
     * @param  Collection<int, OpenPlayStackEntry>  $group
     * @param  array<int, int>  $places  Place in line, by entry id.
     * @return array{entries: list<OpenPlayStackEntry>, teams: array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}, order: list<int>}
     */
    private function candidate(Collection $group, array $places, bool $mixed, OpenPlayMatchingSettings $settings): array
    {
        $entries = $group->sortBy(fn (OpenPlayStackEntry $entry): int => $places[$entry->id])->values()->all();
        $teams = $this->split($entries);

        return [
            'entries' => $entries,
            'teams' => $teams,
            'order' => [
                $settings->prioritizeSameLevel && $mixed ? 1 : 0,
                $settings->prioritizeSameLevel ? $this->levelGap($teams) : 0,
                $settings->fewestGamesFirst ? $group->sum(fn (OpenPlayStackEntry $entry): int => $entry->queueCount($settings->averageLatecomers)) : 0,
                ...array_map(fn (OpenPlayStackEntry $entry): int => $places[$entry->id], $entries),
            ],
        ];
    }

    /** Whether players of this level may move down a level to play. */
    private function mixes(SkillLevel $high, OpenPlayMatchingSettings $settings): bool
    {
        return match ($high) {
            SkillLevel::Advanced => $settings->mixAdvancedIntermediate,
            SkillLevel::Intermediate => $settings->mixIntermediateBeginner,
            SkillLevel::Beginner => false,
        };
    }

    /**
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams
     */
    private function levelGap(array $teams): int
    {
        $sum = fn (array $team): int => array_sum(array_map(fn (OpenPlayStackEntry $entry): int => $this->level($entry)->rank(), $team));

        return abs($sum($teams[0]) - $sum($teams[1]));
    }

    /**
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams
     */
    private function ratingGap(array $teams): int
    {
        $sum = fn (array $team): int => array_sum(array_map(fn (OpenPlayStackEntry $entry): int => (int) $entry->player->skill_rating, $team));

        return abs($sum($teams[0]) - $sum($teams[1]));
    }

    private function level(OpenPlayStackEntry $entry): SkillLevel
    {
        return $entry->player->skillLevel();
    }
}
