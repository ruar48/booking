<?php

namespace App\Services\OpenPlay;

use App\Models\OpenPlayStackEntry;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Who each player in line was with in their last game, so the next one can
 * mix people up: by stack entry id, everyone else in that game, and their
 * partner(s) in it.
 *
 * Also the seed games and teams are drawn with. It changes with every game called, so
 * the board shows the very teams that will be called, until something changes.
 */
final readonly class RecentGames
{
    /**
     * @param  array<int, list<int>>  $with  Entry id => entry ids in the same game.
     * @param  array<int, list<int>>  $partners  Entry id => entry ids on the same team.
     */
    public function __construct(
        private array $with = [],
        private array $partners = [],
        private int $seed = 0,
    ) {}

    /** The same, with the seed there will be once this many more games are called. */
    public function after(int $games): self
    {
        return new self($this->with, $this->partners, $this->seed + $games);
    }

    /**
     * These in an order that is random, but the same for the same seed and
     * the same group.
     *
     * @template T
     *
     * @param  list<T>  $items
     * @param  list<OpenPlayStackEntry>  $group
     * @return list<T>
     */
    public function shuffle(array $items, array $group): array
    {
        $ids = array_map(fn (OpenPlayStackEntry $entry): int => $entry->id, $group);
        sort($ids);

        $randomizer = new Randomizer(new Mt19937(crc32($this->seed.':'.implode(',', $ids))));

        return $randomizer->shuffleArray($items);
    }

    /**
     * Pairs in this group who were in the same game last time.
     *
     * @param  list<OpenPlayStackEntry>  $entries
     */
    public function repeats(array $entries): int
    {
        return $this->pairs($entries, $this->with);
    }

    /**
     * Whether these are the very players of someone's last game, locked-in
     * partners included.
     *
     * @param  list<OpenPlayStackEntry>  $entries
     */
    public function sameGame(array $entries): bool
    {
        $ids = array_map(fn (OpenPlayStackEntry $entry): int => $entry->id, $entries);

        foreach ($ids as $id) {
            $others = array_values(array_diff($ids, [$id]));
            $with = $this->with[$id] ?? [];

            if (count($with) === count($others) && array_diff($others, $with) === []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Partners on these teams who were partners last time.
     *
     * @param  array{list<OpenPlayStackEntry>, list<OpenPlayStackEntry>}  $teams
     */
    public function repeatPartners(array $teams): int
    {
        return $this->pairs($teams[0], $this->partners) + $this->pairs($teams[1], $this->partners);
    }

    /**
     * @param  list<OpenPlayStackEntry>  $entries
     * @param  array<int, list<int>>  $known
     */
    private function pairs(array $entries, array $known): int
    {
        $count = 0;

        foreach ($entries as $index => $entry) {
            foreach (array_slice($entries, $index + 1) as $other) {
                // Locked-in partners are meant to stay together.
                if ($entry->partner_entry_id === $other->id) {
                    continue;
                }

                if (in_array($other->id, $known[$entry->id] ?? [], true)) {
                    $count++;
                }
            }
        }

        return $count;
    }
}
