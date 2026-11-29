import type { DisplayPlayer, OpenPlayDisplay, PaddleGame } from '@/types/booking';

/**
 * What to say out loud after the live display changed from one state to the
 * next: one announcement per court (how its game ended, then who plays there
 * now), then who should get ready. Empty when nothing worth saying happened.
 *
 * Built from the display's own data, so every device says the same thing and
 * nothing is said that isn't already on the screen.
 */
export function announcementsFor(before: OpenPlayDisplay, after: OpenPlayDisplay): string[] {
    if (!before.session || !after.session || sessionKey(before) !== sessionKey(after)) {
        return [];
    }

    const say = speakableNames(after);
    const announcements: string[] = [];

    for (const court of after.courts) {
        const previous = before.courts.find((other) => other.id === court.id);

        // A court just added to the session has no history to compare with.
        if (!previous) {
            continue;
        }

        const endedNumber = previous.game && previous.game.number !== court.game?.number ? previous.game.number : null;
        const ended = endedNumber === null ? undefined : after.games.find((game) => game.number === endedNumber);
        const started = court.game !== null && court.game.number !== previous.game?.number;
        const parts: string[] = [];

        // A game that was called off isn't among the finished ones.
        if (ended) {
            parts.push(resultSentence(court.name, ended, say));
        }

        if (started) {
            const teams = [1, 2].map((team) => list(court.players.filter((player) => player.team === team).map(say)));

            parts.push(`Now playing on ${court.name}: ${teams[0]}, versus ${teams[1]}. Please proceed to the court.`);
        } else if (ended && court.status === 'available') {
            parts.push(`${court.name} is open. Waiting for more players.`);
        }

        if (parts.length > 0) {
            announcements.push(parts.join(' '));
        }
    }

    const next = after.queue.filter((player) => player.nextUp);

    if (announcements.length > 0 && next.length > 0) {
        announcements[announcements.length - 1] += ` Next in line, please get ready: ${list(next.map(say))}.`;
    }

    return announcements;
}

/** Who is next right now, for trying out the voice. */
export function nextInLine(display: OpenPlayDisplay): string | null {
    const next = display.queue.filter((player) => player.nextUp);

    return next.length === 0 ? null : `Next in line, please get ready: ${list(next.map(speakableNames(display)))}.`;
}

function resultSentence(court: string, game: PaddleGame, say: (player: { name: string }) => string): string {
    if (game.winner === null || game.score === null) {
        return `${court} is done. Thank you, players.`;
    }

    const winners = game.teams[game.winner - 1];
    const others = game.teams[2 - game.winner];
    const high = Math.max(...game.score);
    const low = Math.min(...game.score);

    return `${court} is done. ${winners.length > 1 ? 'Winners' : 'Winner'}: ${list(winners.map(say))}, ${high} to ${low}, over ${list(others.map(say))}.`;
}

/**
 * First names only, with the last initial for those sharing a first name with
 * someone else on the display: "Sarah", or "Sarah M" beside another Sarah.
 */
function speakableNames(display: OpenPlayDisplay): (player: { name: string }) => string {
    const people = new Map<string, Set<string>>();

    const add = (name: string, identity: string) => {
        const key = firstName(name).toLowerCase();

        people.set(key, (people.get(key) ?? new Set()).add(identity));
    };

    const here: DisplayPlayer[] = [...display.courts.flatMap((court) => court.players), ...display.queue];
    const hereNames = new Set(here.map((player) => player.name));

    // By entry, so two people both shown as "Sarah M." still count as two.
    here.forEach((player) => add(player.name, `entry-${player.id}`));

    // Someone who has played but is sitting out is only in the game list.
    display.games
        .flatMap((game) => game.teams.flat())
        .filter((player) => !hereNames.has(player.name))
        .forEach((player) => add(player.name, player.name));

    return ({ name }) => {
        const shared = (people.get(firstName(name).toLowerCase())?.size ?? 0) > 1;

        return shared ? name.replace(/\.$/, '') : firstName(name);
    };
}

/** The display shows "Sarah M."; a single name stays as it is. */
function firstName(name: string): string {
    return name.replace(/\s+\S\.$/u, '');
}

function list(names: string[]): string {
    return names.length <= 1 ? (names[0] ?? '') : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
}

function sessionKey(display: OpenPlayDisplay): string {
    return `${display.session?.title}|${display.session?.startsAt}`;
}
