import { router } from '@inertiajs/react';
import { GripVertical, Megaphone, RotateCcw, Shuffle, X } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import type { ReactNode } from 'react';

import { SkillLevelBadge } from '@/components/skill-level-badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useDraggable, useDropZone } from '@/lib/drag-drop';
import { shuffleTeams, withPartner } from '@/lib/open-play-shuffle';
import type { CourtPick } from '@/lib/open-play-shuffle';
import { cn } from '@/lib/utils';
import {
    assign as assignCourt,
    call as callNext,
} from '@/routes/open-play/courts';
import type {
    OpenPlayStackBoard as Board,
    StackCourt,
    StackPlayer,
} from '@/types/booking';

/** Entry ids on each team. */
type Teams = [number[], number[]];

/** Who staff are lining up for one free court. */
export type NextGame = {
    courtId: number;
    teams: Teams;
    /** Staff changed it: it is no longer the group the server would call. */
    edited: boolean;
};

export type NextGames = {
    games: NextGame[];
    /** Move a player (and a locked-in partner) to a court's team, or back to the line. */
    drop: (id: number, zone: string) => void;
    /** Mix the teams, filling empty places from the line. False when no allowed game can be made. */
    shuffle: (courtId: number, override: boolean) => boolean;
    /** Back to the server's suggestion. */
    reset: (courtId: number) => void;
    /** The free court a waiting player is lined up for. */
    courtOf: (id: number) => StackCourt | undefined;
};

export const LINE_ZONE = 'line';

const teamZone = (courtId: number, team: 1 | 2) =>
    `court-${courtId}-team-${team}`;

function parseZone(zone: string): { courtId: number; team: 0 | 1 } | null {
    const match = /^court-(\d+)-team-([12])$/.exec(zone);

    return match
        ? { courtId: Number(match[1]), team: match[2] === '1' ? 0 : 1 }
        : null;
}

/**
 * The next game for each free court, which staff can rearrange by dragging
 * before calling it. Each starts as the group the server would call — the
 * first half of a group is team 1, as PaddleMatchmaker splits it — and
 * becomes staff's own as soon as they change it.
 *
 * Only on this device: the server knows nothing of a draft until it is called.
 */
export function useNextGames(board: Board, enabled: boolean): NextGames {
    const [edited, setEdited] = useState<Record<number, Teams>>({});
    const perTeam = board.playersPerCourt / 2;
    const doubles = perTeam > 1;

    const freeCourts = useMemo(
        () =>
            enabled && board.status === 'live'
                ? board.courts.filter((court) => court.players.length === 0)
                : [],
        [enabled, board.status, board.courts],
    );

    // A court that has been called, here or on another device, starts afresh
    // next time it is free. Adjusted while rendering, as React recommends.
    const freeKey = freeCourts.map((court) => court.id).join(',');
    const [seenFree, setSeenFree] = useState(freeKey);

    if (seenFree !== freeKey) {
        const free = new Set(freeCourts.map((court) => court.id));

        setSeenFree(freeKey);
        setEdited((current) =>
            Object.fromEntries(
                Object.entries(current).filter(([courtId]) =>
                    free.has(Number(courtId)),
                ),
            ),
        );
    }

    const games = useMemo((): NextGame[] => {
        const waiting = new Set(board.waiting.map((player) => player.id));
        const groups = [...board.nextUp];
        const taken = new Set(
            freeCourts.flatMap((court) =>
                edited[court.id] ? edited[court.id].flat() : [],
            ),
        );

        return freeCourts.map((court) => {
            const suggestion = groups.shift() ?? [];
            const own = edited[court.id];

            if (own) {
                return {
                    courtId: court.id,
                    teams: [
                        own[0].filter((id) => waiting.has(id)),
                        own[1].filter((id) => waiting.has(id)),
                    ],
                    edited: true,
                };
            }

            const teams: Teams = [
                suggestion.slice(0, perTeam).filter((id) => !taken.has(id)),
                suggestion.slice(perTeam).filter((id) => !taken.has(id)),
            ];

            return {
                courtId: court.id,
                teams,
                edited: teams[0].length + teams[1].length !== suggestion.length,
            };
        });
    }, [board.waiting, board.nextUp, freeCourts, edited, perTeam]);

    const unitOf = useCallback(
        (id: number) => (doubles ? withPartner(id, board.waiting) : [id]),
        [doubles, board.waiting],
    );

    const drop = useCallback(
        (id: number, zone: string) => {
            const target = parseZone(zone);

            if (zone !== LINE_ZONE && target === null) {
                return;
            }

            const unit = unitOf(id);

            if (unit.length > perTeam) {
                return;
            }

            const changes: Record<number, Teams> = {};

            // Out of wherever they were lined up.
            for (const game of games) {
                if (
                    game.courtId === target?.courtId ||
                    game.teams.flat().some((other) => unit.includes(other))
                ) {
                    changes[game.courtId] = [
                        game.teams[0].filter((other) => !unit.includes(other)),
                        game.teams[1].filter((other) => !unit.includes(other)),
                    ];
                }
            }

            if (target !== null && changes[target.courtId]) {
                const teams = changes[target.courtId];
                const side = teams[target.team];
                const otherSide = teams[1 - target.team];

                // Make room: whoever was last on that team moves across, or back to the line.
                while (side.length + unit.length > perTeam) {
                    const bumped = unitOf(side[side.length - 1]).filter(
                        (other) => side.includes(other),
                    );

                    bumped.forEach((other) =>
                        side.splice(side.indexOf(other), 1),
                    );

                    if (otherSide.length + bumped.length <= perTeam) {
                        otherSide.push(...bumped);
                    }
                }

                side.push(...unit);
            }

            setEdited((current) => ({ ...current, ...changes }));
        },
        [games, perTeam, unitOf],
    );

    const shuffle = useCallback(
        (courtId: number, override: boolean): boolean => {
            const game = games.find((other) => other.courtId === courtId);

            if (!game || !board.matching) {
                return false;
            }

            const elsewhere = new Set(
                games
                    .filter((other) => other.courtId !== courtId)
                    .flatMap((other) => other.teams.flat()),
            );
            const picks: CourtPick[] = game.teams.flatMap((ids, index) =>
                ids.map((id): CourtPick => ({
                    id,
                    team: index === 0 ? 1 : 2,
                    pinned: false,
                    drawn: false,
                })),
            );
            const result = shuffleTeams({
                picks,
                players: board.waiting.filter(
                    (player) => !elsewhere.has(player.id),
                ),
                size: board.playersPerCourt,
                matching: board.matching,
                override,
            });

            if (!result) {
                return false;
            }

            setEdited((current) => ({
                ...current,
                [courtId]: [
                    result
                        .filter((pick) => pick.team === 1)
                        .map((pick) => pick.id),
                    result
                        .filter((pick) => pick.team === 2)
                        .map((pick) => pick.id),
                ],
            }));

            return true;
        },
        [games, board.matching, board.waiting, board.playersPerCourt],
    );

    const reset = useCallback((courtId: number) => {
        setEdited((current) => {
            const rest = { ...current };

            delete rest[courtId];

            return rest;
        });
    }, []);

    const courtOf = useCallback(
        (id: number) => {
            const game = games.find((other) => other.teams.flat().includes(id));

            return game
                ? freeCourts.find((court) => court.id === game.courtId)
                : undefined;
        },
        [games, freeCourts],
    );

    return { games, drop, shuffle, reset, courtOf };
}

/** The paddle stack, as a place to drag players back to. */
export function LineDropZone({ children }: { children: ReactNode }) {
    const { zoneProps, isOver, isDragging } = useDropZone(LINE_ZONE);

    return (
        <div
            {...zoneProps}
            className={cn(
                'rounded-lg transition-colors',
                isDragging && 'ring-2 ring-primary/30',
                isOver && 'ring-primary',
            )}
        >
            {children}
        </div>
    );
}

/** The grip a waiting player is dragged by. */
export function DragHandle({ player }: { player: StackPlayer }) {
    const { handleProps, isDragging } = useDraggable({
        id: player.id,
        label: player.name,
    });

    return (
        <span
            {...handleProps}
            role="button"
            tabIndex={-1}
            aria-label={`Drag ${player.name} to a court`}
            className={cn(
                'flex size-7 shrink-0 cursor-grab items-center justify-center rounded text-muted-foreground hover:bg-muted active:cursor-grabbing',
                isDragging && 'opacity-40',
            )}
        >
            <GripVertical className="size-4" />
        </span>
    );
}

const visit = { preserveScroll: true, preserveState: true } as const;

/**
 * A free court's next game as two teams staff can drag players into, out of
 * and between, shuffle, and then call to the court.
 */
export function NextGameBuilder({
    sessionId,
    court,
    board,
    nextGames,
}: {
    sessionId: number;
    court: StackCourt;
    board: Board;
    nextGames: NextGames;
}) {
    const game = nextGames.games.find((other) => other.courtId === court.id);
    const [override, setOverride] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    if (!game) {
        return null;
    }

    const perTeam = board.playersPerCourt / 2;
    const ids = game.teams.flat();
    const full = ids.length === board.playersPerCourt;
    const byId = new Map(board.waiting.map((player) => [player.id, player]));
    const first = board.nextUp[0] ?? [];
    // The server's own first choice: calling it keeps a winners' game a winners' game.
    const serverPick =
        !game.edited &&
        ids.length === first.length &&
        first.every((id) => ids.includes(id));

    const options = {
        ...visit,
        onStart: () => {
            setBusy(true);
            setError(null);
        },
        onSuccess: () => nextGames.reset(court.id),
        onError: (errors: Record<string, string>) =>
            setError(Object.values(errors)[0] ?? null),
        onFinish: () => setBusy(false),
    };

    const call = () => {
        if (serverPick) {
            router.post(callNext([sessionId, court.id]).url, {}, options);

            return;
        }

        router.post(
            assignCourt([sessionId, court.id]).url,
            {
                entry_ids: ids,
                override,
                teams: Object.fromEntries(
                    game.teams.flatMap((team, index) =>
                        team.map((id) => [id, index + 1]),
                    ),
                ),
            },
            options,
        );
    };

    const shuffle = () => {
        setError(
            nextGames.shuffle(court.id, override)
                ? null
                : 'No allowed game can be made with these players and the line.',
        );
    };

    return (
        <div className="mt-3 space-y-2">
            <p className="text-xs font-semibold text-muted-foreground">
                Next game · drag players from the stack, or between teams
            </p>
            <div className="grid grid-cols-2 gap-2">
                {([1, 2] as const).map((team) => (
                    <TeamSlot
                        key={team}
                        zone={teamZone(court.id, team)}
                        label={`Team ${team}`}
                        players={game.teams[team - 1]
                            .map((id) => byId.get(id))
                            .filter((player) => player !== undefined)}
                        places={perTeam}
                        onRemove={(id) => nextGames.drop(id, LINE_ZONE)}
                    />
                ))}
            </div>

            {game.edited && board.matching?.allow_override && (
                <Label className="flex items-center gap-2 text-xs font-normal">
                    <Checkbox
                        checked={override}
                        onCheckedChange={(checked) =>
                            setOverride(checked === true)
                        }
                    />
                    Override the mixing and rest rules
                </Label>
            )}

            {error && <p className="text-sm text-destructive">{error}</p>}

            <div className="flex gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={shuffle}
                    disabled={busy}
                >
                    <Shuffle className="size-4" />
                    Shuffle
                </Button>
                {game.edited && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => nextGames.reset(court.id)}
                        disabled={busy}
                    >
                        <RotateCcw className="size-4" />
                        Reset
                    </Button>
                )}
            </div>
            <Button
                type="button"
                className="w-full"
                onClick={call}
                disabled={busy || !full}
            >
                <Megaphone className="size-4" />
                {busy
                    ? 'Calling…'
                    : `Call to court (${ids.length}/${board.playersPerCourt})`}
            </Button>
        </div>
    );
}

function TeamSlot({
    zone,
    label,
    players,
    places,
    onRemove,
}: {
    zone: string;
    label: string;
    players: StackPlayer[];
    places: number;
    onRemove: (id: number) => void;
}) {
    const { zoneProps, isOver, isDragging } = useDropZone(zone);

    return (
        <div
            {...zoneProps}
            className={cn(
                'space-y-1 rounded-lg border bg-background p-2 transition-colors',
                isDragging && 'border-dashed border-primary/50',
                isOver && 'border-primary bg-primary/10',
            )}
        >
            <p className="text-xs font-semibold text-muted-foreground">
                {label}
            </p>
            {players.map((player) => (
                <SlotChip
                    key={player.id}
                    player={player}
                    onRemove={() => onRemove(player.id)}
                />
            ))}
            {Array.from(
                { length: Math.max(0, places - players.length) },
                (_, index) => (
                    <div
                        key={index}
                        className="flex h-8 items-center justify-center rounded border border-dashed text-xs text-muted-foreground"
                    >
                        Drop here
                    </div>
                ),
            )}
        </div>
    );
}

function SlotChip({
    player,
    onRemove,
}: {
    player: StackPlayer;
    onRemove: () => void;
}) {
    const { handleProps, isDragging } = useDraggable({
        id: player.id,
        label: player.name,
    });

    return (
        <div
            className={cn(
                'flex h-8 items-center gap-1 rounded bg-muted px-1 text-sm',
                isDragging && 'opacity-40',
            )}
        >
            <span
                {...handleProps}
                className="flex min-w-0 flex-1 cursor-grab items-center gap-1 active:cursor-grabbing"
            >
                <GripVertical className="size-3.5 shrink-0 text-muted-foreground" />
                <span className="truncate">{player.name}</span>
            </span>
            <SkillLevelBadge
                level={player.skillLevel}
                className="shrink-0 px-1 text-[10px]"
            />
            <button
                type="button"
                className="shrink-0 rounded p-0.5 text-muted-foreground hover:bg-background"
                aria-label={`Back to the stack: ${player.name}`}
                onClick={onRemove}
            >
                <X className="size-3.5" />
            </button>
        </div>
    );
}
