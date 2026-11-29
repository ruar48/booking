import type { DisplayPlayer, OpenPlayDisplay, PaddleGame } from '@/types/booking';

/**
 * What to say out loud after the live display changed from one state to the
 * next, one announcement per court: the running score staff have just shown, or
 * how its game ended and who plays there now. After a game ends, who is next
 * gets ready. Also when staff start the session, call the last games or end it.
 * Empty when nothing worth saying happened.
 *
 * Built from the display's own data, so every device says the same thing and
 * nothing is said that isn't already on the screen. Staff choose which parts
 * are said.
 */
export function announcementsFor(before: OpenPlayDisplay, after: OpenPlayDisplay): string[] {
    if (!after.session) {
        return [];
    }

    const was = before.session?.id === after.session.id ? before.session.status : 'not_started';
    const now = after.session.status;

    if (now === 'not_started' || (now === 'ended' && was === 'not_started')) {
        return [];
    }

    if (now === 'ended') {
        return was === 'ended' ? [] : ['Open play has ended. Thank you for playing.'];
    }

    const justStarted = was === 'not_started' || was === 'ended';
    const options = after.announcements;
    const say = options.full_names ? withInitial : speakableNames(after);
    const announcements: string[] = [];

    if (justStarted) {
        announcements.push('Open play has started. Welcome, players.');
    }

    let gameDone = false;

    for (const court of after.courts) {
        const previous = justStarted ? { game: null } : before.courts.find((other) => other.id === court.id);

        // A court just added to the session has no history to compare with.
        if (!previous) {
            continue;
        }

        const endedNumber = previous.game && previous.game.number !== court.game?.number ? previous.game.number : null;
        const ended = endedNumber === null ? undefined : after.games.find((game) => game.number === endedNumber);
        const started = court.game !== null && court.game.number !== previous.game?.number;

        if (options.say_score && court.game?.score && !started && court.game.score.join() !== previous.game?.score?.join()) {
            announcements.push(`${court.name}, score ${court.game.score.join(', ')}.`);
        }

        const parts: string[] = [];

        // A game that was called off isn't among the finished ones.
        if (ended) {
            gameDone = true;

            if (options.say_result) {
                parts.push(resultSentence(court.name, ended, say));
            }
        }

        if (options.say_court_call && started) {
            const teams = [1, 2].map((team) => list(court.players.filter((player) => player.team === team).map(say)));

            parts.push(`Now playing on ${court.name}: ${teams[0]}, versus ${teams[1]}. Please proceed to the court.`);
        } else if (options.say_court_call && ended && court.status === 'available') {
            parts.push(`${court.name} is open. Waiting for more players.`);
        }

        if (parts.length > 0) {
            announcements.push(parts.join(' '));
        }
    }

    if (now === 'last_games' && was === 'live') {
        announcements.push('These are the last games. No more groups will be called. Thank you, players.');
    }

    const next = after.queue.filter((player) => player.nextUp);

    if (options.say_next && gameDone && next.length > 0) {
        announcements.push(`${announcements.pop() ?? ''} Next in line, please get ready: ${list(next.map(say))}.`.trim());
    }

    return announcements;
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

        return shared ? withInitial({ name }) : firstName(name);
    };
}

/** "Sarah M." without the full stop, which would end the sentence. */
function withInitial({ name }: { name: string }): string {
    return name.replace(/\.$/, '');
}

/** The display shows "Sarah M."; a single name stays as it is. */
function firstName(name: string): string {
    return name.replace(/\s+\S\.$/u, '');
}

function list(names: string[]): string {
    return names.length <= 1 ? (names[0] ?? '') : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
}
