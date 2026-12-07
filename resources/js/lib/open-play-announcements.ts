import type {
    AnnouncementSettings,
    DisplayCourt,
    DisplayPlayer,
    OpenPlayDisplay,
    OpenPlayStackBoard,
    PaddleGame,
} from '@/types/booking';

/**
 * What announcing needs to know. The live display has all of it; the staff
 * board can supply it too, so the device staff tap on speaks at once instead
 * of waiting for the displays to hear of the change.
 */
export type AnnounceState = {
    session: Pick<NonNullable<OpenPlayDisplay['session']>, 'id' | 'status'> | null;
    announcements: AnnouncementSettings;
    courts: (Pick<DisplayCourt, 'id' | 'name' | 'status' | 'game'> & {
        players: Pick<DisplayPlayer, 'id' | 'name' | 'team'>[];
    })[];
    queue: (Pick<DisplayPlayer, 'id' | 'name'> & { nextUp: boolean })[];
    games: PaddleGame[];
};

/**
 * The staff board as the live display would show it, so both say exactly the
 * same thing. Mirrors OpenPlayDisplayService::build().
 */
export function announceStateFromStack(
    sessionId: number,
    board: OpenPlayStackBoard,
    announcements: AnnouncementSettings,
): AnnounceState {
    // Who is here is only shown while the session runs.
    const running = board.status === 'live' || board.status === 'last_games';
    const groups = running ? [...board.nextUp] : [];
    const firstGroup = groups[0] ?? [];

    return {
        session: { id: sessionId, status: board.status },
        announcements,
        courts: (running ? board.courts : []).map((court) => {
            const free = court.players.length === 0;
            // With several courts free at once, each takes the next group in turn.
            const group = free ? (groups.shift() ?? []) : [];

            return {
                id: court.id,
                name: court.name,
                status: !free ? 'in_progress' : group.length > 0 ? 'next_up' : 'available',
                game: court.game,
                players: court.players.map(({ id, name, team }) => ({ id, name: publicName(name), team })),
            };
        }),
        queue: (running ? board.waiting : []).map(({ id, name }) => ({
            id,
            name: publicName(name),
            nextUp: firstGroup.includes(id),
        })),
        games: (board.games ?? []).map((game) => ({
            ...game,
            teams: game.teams.map((team) => team.map((player) => ({ ...player, name: publicName(player.name) }))),
        })),
    };
}

/** "Sarah Jane Mendoza" → "Sarah M.", as OpenPlayDisplayService::publicName(). */
function publicName(name: string): string {
    const words = name.trim().split(/\s+/u).filter(Boolean);

    if (words.length < 2) {
        return words[0] ?? 'Player';
    }

    return `${words[0]} ${(Array.from(words[words.length - 1])[0] ?? '').toUpperCase()}.`;
}

/**
 * What to say out loud after the live display changed from one state to the
 * next, one announcement per court: who won its game (never the score) and who
 * plays there now. After a game ends, who is next
 * gets ready. Also when staff start the session, call the last games or end it.
 * Empty when nothing worth saying happened.
 *
 * Built from the display's own data, so every device says the same thing and
 * nothing is said that isn't already on the screen. Staff choose which parts
 * are said.
 */
export function announcementsFor(before: AnnounceState, after: AnnounceState): string[] {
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
    if (game.winner === null) {
        return `${court} is done. Thank you, players.`;
    }

    const winners = game.teams[game.winner - 1];
    const others = game.teams[2 - game.winner];

    // Who beat whom, never the score: "Ana and Sarah win against Ben and Cris on Blue Court."
    return `${list(winners.map(say))} ${winners.length > 1 ? 'win' : 'wins'} against ${list(others.map(say))} on ${court}.`;
}

/**
 * First names only, with the last initial for those sharing a first name with
 * someone else on the display: "Sarah", or "Sarah M" beside another Sarah.
 */
function speakableNames(display: AnnounceState): (player: { name: string }) => string {
    const people = new Map<string, Set<string>>();

    const add = (name: string, identity: string) => {
        const key = firstName(name).toLowerCase();

        people.set(key, (people.get(key) ?? new Set()).add(identity));
    };

    const here: { id: number; name: string }[] = [...display.courts.flatMap((court) => court.players), ...display.queue];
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
