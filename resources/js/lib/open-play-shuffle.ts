import { skillLevels } from '@/lib/skill-level';
import type { MatchingSettings, StackPlayer } from '@/types/booking';

export type Team = 1 | 2;

/** A player staff have picked for a court. */
export type CourtPick = {
    id: number;
    /** Null: the server balances them onto a team. */
    team: Team | null;
    /** Staff put them on this team, so shuffling leaves them there. */
    pinned: boolean;
    /** Came from a shuffle, so the next one may swap them for someone else. */
    drawn: boolean;
};

type ShuffleOptions = {
    picks: CourtPick[];
    /** Everyone picked, and everyone who may be drawn. */
    players: StackPlayer[];
    size: number;
    matching: MatchingSettings;
    override: boolean;
};

const rank = (player: StackPlayer) => skillLevels.indexOf(player.skillLevel);

function shuffled<T>(items: T[]): T[] {
    const result = [...items];

    for (let i = result.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [result[i], result[j]] = [result[j], result[i]];
    }

    return result;
}

/** Mirror of PaddleMatchmaker::refusal(), so shuffled teams aren't refused. */
function allowed(team1: StackPlayer[], team2: StackPlayer[], matching: MatchingSettings, override: boolean): boolean {
    if (matching.mix_all_levels) {
        return true;
    }

    const ranks = [...team1, ...team2].map(rank);
    const top = Math.max(...ranks);
    const bottom = Math.min(...ranks);

    if (top - bottom > 1) {
        return false;
    }

    if (override || top === bottom) {
        return true;
    }

    const mixes = bottom === 1 ? matching.mix_advanced_intermediate : matching.mix_intermediate_beginner;
    const total = (team: StackPlayer[]) => team.reduce((sum, player) => sum + rank(player), 0);

    return (
        mixes &&
        ranks.filter((value) => value === top).length <= ranks.length / 2 &&
        Math.abs(total(team1) - total(team2)) <= matching.max_team_gap
    );
}

/** Whether every locked-in pair among these picks shares a team. */
function keepsPartners(picks: CourtPick[], byId: Map<number, StackPlayer>): boolean {
    return picks.every((pick) => {
        const partner = picks.find((other) => other.id === byId.get(pick.id)?.partnerId);

        return !partner || partner.team === pick.team;
    });
}

/** A player and, when they are locked in with one, their partner. */
export function withPartner(id: number, players: StackPlayer[]): number[] {
    const partnerId = players.find((player) => player.id === id)?.partnerId;

    return players.some((player) => player.id === partnerId) ? [id, partnerId as number] : [id];
}

/** Who partners whom, whichever team number they have. */
function pairing(picks: CourtPick[]): string {
    const side = (team: Team) =>
        picks
            .filter((pick) => pick.team === team)
            .map((pick) => pick.id)
            .sort((a, b) => a - b)
            .join('+');

    return [side(1), side(2)].sort().join('|');
}

/**
 * Random teams around the players staff pinned, with locked-in partners kept
 * together. Players picked by hand stay in the game; empty places are drawn from the line. Null when no allowed game
 * can be made.
 */
export function shuffleTeams({ picks, players, size, matching, override }: ShuffleOptions): CourtPick[] | null {
    const byId = new Map(players.map((player) => [player.id, player]));
    const kept = picks.filter((pick) => (pick.pinned || !pick.drawn) && byId.has(pick.id));
    const keptIds = new Set(kept.map((pick) => pick.id));
    const partnered = size === 4;
    const previous = pairing(picks);
    const perTeam = size / 2;

    const pool = shuffled(
        players.filter(
            (player) => !keptIds.has(player.id) && (override || matching.allow_back_to_back || !player.resting),
        ),
    );
    const poolIds = new Set(pool.map((player) => player.id));

    // Only used when every other game is ruled out.
    let unchanged: CourtPick[] | null = null;

    const deal = (group: CourtPick[]): CourtPick[] | null => {
        const loose = shuffled(group.filter((pick) => !pick.pinned));
        const open = perTeam - group.filter((pick) => pick.pinned && pick.team === 1).length;
        const combinations = Array.from({ length: 2 ** loose.length }, (_, mask) =>
            loose.filter((_, index) => mask & (1 << index)),
        );

        for (const team1 of shuffled(combinations)) {
            if (team1.length !== open) {
                continue;
            }

            const dealt = group.map((pick): CourtPick =>
                pick.pinned ? pick : { ...pick, team: team1.includes(pick) ? 1 : 2 },
            );
            const side = (team: Team) =>
                dealt.filter((pick) => pick.team === team).map((pick) => byId.get(pick.id) as StackPlayer);

            if ((partnered && !keepsPartners(dealt, byId)) || !allowed(side(1), side(2), matching, override)) {
                continue;
            }

            if (pairing(dealt) !== previous) {
                return dealt;
            }

            unchanged ??= dealt;
        }

        return null;
    };

    const draw = (group: CourtPick[], from: number): CourtPick[] | null => {
        if (group.length === size) {
            return deal(group);
        }

        const ranks = group.map((pick) => rank(byId.get(pick.id) as StackPlayer));

        for (let index = from; index < pool.length; index++) {
            const candidate = pool[index];

            if (group.some((pick) => pick.id === candidate.id)) {
                continue;
            }

            // Locked-in partners come together or not at all.
            const partner = partnered && candidate.partnerId !== null ? byId.get(candidate.partnerId) : undefined;
            const joining = partner ? [candidate, partner] : [candidate];

            if (
                group.length + joining.length > size ||
                (partner && !poolIds.has(partner.id)) ||
                (partner && group.some((pick) => pick.id === partner.id)) ||
                (!matching.mix_all_levels &&
                    joining.some((player) => ranks.some((value) => Math.abs(value - rank(player)) > 1)))
            ) {
                continue;
            }

            const game = draw(
                [...group, ...joining.map(({ id }): CourtPick => ({ id, team: null, pinned: false, drawn: true }))],
                index + 1,
            );

            if (game) {
                return game;
            }
        }

        return null;
    };

    return draw(kept, 0) ?? unchanged;
}

/**
 * Teams that respect the pins and the locked-in partners, changing as little
 * as possible. Null when there are none.
 */
function settle(picks: CourtPick[], byId: Map<number, StackPlayer>, perTeam: number, complete = false): CourtPick[] | null {
    let best: CourtPick[] | null = null;
    let bestCost = Infinity;

    const place = (index: number, placed: CourtPick[], cost: number) => {
        if (cost >= bestCost) {
            return;
        }

        if (index === picks.length) {
            if (keepsPartners(placed, byId)) {
                best = placed;
                bestCost = cost;
            }

            return;
        }

        const pick = picks[index];
        const options: (Team | null)[] = pick.pinned ? [pick.team] : complete ? [1, 2] : [1, 2, null];

        for (const team of options) {
            if (team !== null && placed.filter((other) => other.team === team).length >= perTeam) {
                continue;
            }

            // Leaving a player unplaced is worse than moving them.
            const change = team === pick.team ? 0 : team === null ? 1.5 : 1;

            place(index + 1, [...placed, { ...pick, team }], cost + change);
        }
    };

    place(0, [], 0);

    return best;
}

/**
 * Pin a player (and their locked-in partner) to a team, or unpin them when
 * they are pinned to it already. Null when the team is full of pinned players.
 */
export function pinToTeam(
    picks: CourtPick[],
    id: number,
    team: Team,
    perTeam: number,
    players: StackPlayer[],
): CourtPick[] | null {
    const ids = withPartner(id, players);
    const target = picks.find((pick) => pick.id === id);

    if (target?.pinned && target.team === team) {
        return picks.map((pick) => (ids.includes(pick.id) ? { ...pick, pinned: false } : pick));
    }

    const pinned = picks.map((pick): CourtPick => (ids.includes(pick.id) ? { ...pick, team, pinned: true } : pick));

    return settle(pinned, new Map(players.map((player) => [player.id, player])), perTeam);
}

/** Add players by hand. Teams already shown make way where a locked-in pair needs them to. */
export function addPicks(picks: CourtPick[], ids: number[], perTeam: number, players: StackPlayer[]): CourtPick[] {
    const byId = new Map(players.map((player) => [player.id, player]));
    const added = [...picks, ...ids.map((id): CourtPick => ({ id, team: null, pinned: false, drawn: false }))];

    // Whether the server can still place everyone without a team.
    const fits = (candidate: CourtPick[]) =>
        settle(
            candidate.map((pick) => ({ ...pick, pinned: pick.team !== null })),
            byId,
            perTeam,
            true,
        ) !== null;

    const loosened = added.map((pick) => (pick.pinned ? pick : { ...pick, team: null }));
    const free = added.map((pick) => ({ ...pick, team: null, pinned: false }));

    return [added, loosened].find(fits) ?? free;
}
