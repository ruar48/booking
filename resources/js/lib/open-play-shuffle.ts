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
 * Random teams around the players staff pinned. Players picked by hand stay in
 * the game; empty places are drawn from the line. Null when no allowed game
 * can be made.
 */
export function shuffleTeams({ picks, players, size, matching, override }: ShuffleOptions): CourtPick[] | null {
    const byId = new Map(players.map((player) => [player.id, player]));
    const kept = picks.filter((pick) => (pick.pinned || !pick.drawn) && byId.has(pick.id));
    const keptIds = new Set(kept.map((pick) => pick.id));
    const previous = pairing(picks);
    const perTeam = size / 2;

    const pool = shuffled(
        players.filter(
            (player) => !keptIds.has(player.id) && (override || matching.allow_back_to_back || !player.resting),
        ),
    );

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

            if (!allowed(side(1), side(2), matching, override)) {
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

            if (ranks.some((value) => Math.abs(value - rank(candidate)) > 1)) {
                continue;
            }

            const game = draw([...group, { id: candidate.id, team: null, pinned: false, drawn: true }], index + 1);

            if (game) {
                return game;
            }
        }

        return null;
    };

    return draw(kept, 0) ?? unchanged;
}

/** Pin a player to a team, or unpin them when they are pinned to it already. */
export function pinToTeam(picks: CourtPick[], id: number, team: Team, perTeam: number): CourtPick[] {
    const target = picks.find((pick) => pick.id === id);

    if (!target) {
        return picks;
    }

    if (target.pinned && target.team === team) {
        return picks.map((pick) => (pick.id === id ? { ...pick, pinned: false } : pick));
    }

    const others = picks.filter((pick) => pick.id !== id && pick.team === team);
    const displaced = others.length >= perTeam ? others.find((pick) => !pick.pinned) : undefined;

    return picks.map((pick) => {
        if (pick.id === id) {
            return { ...pick, team, pinned: true };
        }

        // Whoever makes way takes the place left behind.
        return pick === displaced ? { ...pick, team: target.team } : pick;
    });
}

/** Whether a team is full of players pinned to it. */
export function isTeamPinned(picks: CourtPick[], team: Team, perTeam: number): boolean {
    return picks.filter((pick) => pick.pinned && pick.team === team).length >= perTeam;
}
