import { Clock, Crown, Swords, Trophy } from 'lucide-react';
import { useState } from 'react';

import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { useInitials } from '@/hooks/use-initials';
import { formatElapsed, secondsSince, useNow } from '@/hooks/use-now';
import { formatDateTime, formatTime } from '@/lib/format';
import { gameLevelLabel, skillLevelLabels, skillLevels } from '@/lib/skill-level';
import type { SkillLevel } from '@/lib/skill-level';
import { cn } from '@/lib/utils';
import type { DisplayCourt, DisplayPlayer, DisplayQueuePlayer, LeaderboardRow, Leaderboards, PaddleGame } from '@/types/booking';

/**
 * The parts of the public live display. Always dark, whatever the visitor's
 * theme: it is a scoreboard. The colours mean one thing each — green in
 * progress, blue next up, gray waiting, gold winner, purple mixed level.
 */

export function DisplayPanel({
    title,
    icon,
    aside,
    className,
    children,
}: {
    title: string;
    icon: React.ReactNode;
    aside?: React.ReactNode;
    className?: string;
    children: React.ReactNode;
}) {
    return (
        <section className={cn('rounded-2xl border border-white/10 bg-white/5 p-4 2xl:p-6', className)}>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <h2 className="flex items-center gap-2 text-base font-bold tracking-wide uppercase 2xl:text-2xl">
                    {icon}
                    {title}
                </h2>
                {aside}
            </div>
            {children}
        </section>
    );
}

export function Pill({ tone, children }: { tone: 'green' | 'blue' | 'gray' | 'gold' | 'purple'; children: React.ReactNode }) {
    return (
        <span
            className={cn(
                'inline-flex shrink-0 items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-bold whitespace-nowrap 2xl:text-base',
                tone === 'green' && 'bg-emerald-500/20 text-emerald-300',
                tone === 'blue' && 'bg-sky-500/25 text-sky-200',
                tone === 'gray' && 'bg-white/10 text-slate-300',
                tone === 'gold' && 'bg-amber-400/20 text-amber-300',
                tone === 'purple' && 'bg-purple-500/30 text-purple-200',
            )}
        >
            {children}
        </span>
    );
}

function PlayerPhoto({ name, avatar, className }: { name: string; avatar: string | null; className?: string }) {
    const getInitials = useInitials();

    return (
        <Avatar className={cn('size-9 shrink-0 2xl:size-12', className)}>
            <AvatarImage src={avatar ?? undefined} alt="" className="object-cover" />
            <AvatarFallback className="bg-white/15 text-xs font-semibold text-white 2xl:text-base">
                {getInitials(name)}
            </AvatarFallback>
        </Avatar>
    );
}

function LevelText({ level }: { level: SkillLevel }) {
    return <span className="text-xs text-slate-400 2xl:text-base">{skillLevelLabels[level]}</span>;
}

function Empty({ children }: { children: React.ReactNode }) {
    return <p className="py-4 text-center text-sm text-slate-400 2xl:text-lg">{children}</p>;
}

const courtStatus = {
    in_progress: { label: 'In progress', tone: 'green', frame: 'border-emerald-500/50' },
    next_up: { label: 'Next up', tone: 'blue', frame: 'border-sky-500/50' },
    available: { label: 'Available', tone: 'gray', frame: 'border-white/10' },
} as const;

export function CourtPanel({ court, playersPerCourt }: { court: DisplayCourt; playersPerCourt: number }) {
    const now = useNow();
    const status = courtStatus[court.status];
    const elapsed = secondsSince(court.game?.startedAt ?? null, now);
    const levels = court.game?.levels ?? [];
    const teams = [1, 2].map((team) => court.players.filter((player) => player.team === team));
    // A game called before teams were recorded, or just after an update.
    const unsorted = court.players.filter((player) => player.team === null);

    return (
        <section className={cn('flex flex-col rounded-2xl border-2 bg-white/5 p-4 2xl:p-6', status.frame)}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-xl font-extrabold 2xl:text-4xl">{court.name}</h2>
                <div className="flex flex-wrap items-center gap-2">
                    {levels.length > 1 && <Pill tone="purple">Mixed match</Pill>}
                    <Pill tone={status.tone}>{status.label}</Pill>
                </div>
            </div>

            {court.status === 'in_progress' && (
                <>
                    <div className="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-slate-300 2xl:text-xl">
                        {court.game?.startedAt && (
                            <>
                                <span>Started {formatTime(court.game.startedAt)}</span>
                                <span className="flex items-center gap-1 font-semibold text-emerald-300 tabular-nums">
                                    <Clock className="size-4 2xl:size-5" />
                                    {elapsed === null ? '–:––' : formatElapsed(elapsed)}
                                </span>
                            </>
                        )}
                        {levels.length > 0 && <span>{gameLevelLabel(levels)}</span>}
                    </div>

                    {unsorted.length > 0 ? (
                        <ul className="mt-4 grid flex-1 gap-3 sm:grid-cols-2">
                            {unsorted.map((player) => (
                                <CourtPlayer key={player.id} player={player} />
                            ))}
                        </ul>
                    ) : (
                        <div className="mt-4 grid flex-1 grid-cols-[1fr_auto_1fr] items-center gap-3">
                            <TeamList players={teams[0]} score={court.game?.score?.[0]} />
                            <span className="text-sm font-black text-slate-500 2xl:text-2xl">VS</span>
                            <TeamList players={teams[1]} score={court.game?.score?.[1]} />
                        </div>
                    )}
                </>
            )}

            {court.status === 'next_up' && (
                <ul className="mt-4 grid flex-1 gap-3 sm:grid-cols-2">
                    {court.nextUp.map((player) => (
                        <CourtPlayer key={player.id} player={player} />
                    ))}
                </ul>
            )}

            {court.status === 'available' && (
                <Empty>Open — waiting for {playersPerCourt} compatible players.</Empty>
            )}
        </section>
    );
}

function TeamList({ players, score }: { players: DisplayPlayer[]; score?: number }) {
    return (
        <div className="min-w-0">
            {score !== undefined && (
                <p className="mb-2 text-center text-4xl font-black tabular-nums 2xl:text-7xl">{score}</p>
            )}
            <ul className="grid gap-3">
                {players.map((player) => (
                    <CourtPlayer key={player.id} player={player} />
                ))}
            </ul>
        </div>
    );
}

function CourtPlayer({ player }: { player: DisplayPlayer }) {
    return (
        <li className="flex min-w-0 items-center gap-2 2xl:gap-3">
            <PlayerPhoto name={player.name} avatar={player.avatar} />
            <div className="min-w-0">
                <p className="truncate font-semibold 2xl:text-2xl">{player.name}</p>
                <LevelText level={player.level} />
            </div>
        </li>
    );
}

export function QueueList({ queue, level }: { queue: DisplayQueuePlayer[]; level: SkillLevel | null }) {
    const now = useNow();
    const shown = level === null ? queue : queue.filter((player) => player.level === level);

    if (shown.length === 0) {
        return <Empty>No paddles waiting{level && ` in ${skillLevelLabels[level]}`}.</Empty>;
    }

    return (
        <ol className="space-y-1.5">
            {shown.map((player, index) => {
                const waited = secondsSince(player.waitingSince, now);

                return (
                    <li
                        key={player.id}
                        className={cn(
                            'flex items-center gap-3 rounded-xl px-3 py-2',
                            player.nextUp ? 'bg-sky-500/20 ring-1 ring-sky-400/60' : 'bg-white/5',
                        )}
                    >
                        <span className="w-6 shrink-0 text-right text-lg font-black text-slate-400 tabular-nums 2xl:w-10 2xl:text-2xl">
                            {index + 1}
                        </span>
                        <PlayerPhoto name={player.name} avatar={player.avatar} />
                        <div className="min-w-0 flex-1">
                            <p className="truncate font-semibold 2xl:text-2xl">{player.name}</p>
                            <p className="text-xs text-slate-400 2xl:text-base">
                                {skillLevelLabels[player.level]} · {player.gamesPlayed}{' '}
                                {player.gamesPlayed === 1 ? 'game' : 'games'}
                            </p>
                            {player.gamesCredit > 0 && (
                                <p className="text-xs text-amber-300/90 2xl:text-base">
                                    Counted as {player.gamesPlayed + player.gamesCredit}{' '}
                                    {player.gamesPlayed + player.gamesCredit === 1 ? 'game' : 'games'} in line
                                </p>
                            )}
                        </div>
                        <div className="flex flex-col items-end gap-1">
                            <Pill tone={player.nextUp ? 'blue' : 'gray'}>{player.nextUp ? 'Next up' : player.resting ? 'Resting' : 'Waiting'}</Pill>
                            {waited !== null && (
                                <span className="text-xs text-slate-400 tabular-nums 2xl:text-base">
                                    {formatElapsed(waited)}
                                </span>
                            )}
                        </div>
                    </li>
                );
            })}
        </ol>
    );
}

export function GameLog({ games, level }: { games: (PaddleGame & { session?: string | null })[]; level: SkillLevel | null }) {
    const shown = level === null ? games : games.filter((game) => game.levels.includes(level));

    if (shown.length === 0) {
        return <Empty>No finished games yet.</Empty>;
    }

    return (
        <ol className="space-y-2">
            {shown.map((game) => (
                <GameLogItem key={game.id} game={game} />
            ))}
        </ol>
    );
}

function GameLogItem({ game }: { game: PaddleGame & { session?: string | null } }) {
    const [team1, team2] = game.teams.map((team) => team.map((player) => player.name).join(' & ') || 'Unknown');

    return (
        <li className="rounded-xl bg-white/5 px-3 py-2.5 2xl:px-5 2xl:py-4">
            <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-400 2xl:text-base">
                <span>
                    {game.session && `${game.session} · `}Game #{game.number}
                    {game.court && ` · ${game.court}`} · {formatDateTime(game.completedAt)}
                    {game.durationSeconds !== null && ` · ${formatElapsed(game.durationSeconds)}`}
                </span>
                <Pill tone={game.levels.length > 1 ? 'purple' : 'gray'}>{gameLevelLabel(game.levels)}</Pill>
            </div>
            <div className="mt-1.5 grid grid-cols-[1fr_auto] items-center gap-x-3 gap-y-0.5 2xl:text-2xl">
                {[team1, team2].map((names, index) => {
                    const won = game.winner === index + 1;

                    return (
                        <div key={index} className="contents">
                            <p
                                className={cn(
                                    'flex min-w-0 items-center gap-1.5',
                                    won ? 'font-bold text-amber-300' : game.winner === null ? '' : 'text-slate-400',
                                )}
                            >
                                {won && <Trophy className="size-4 shrink-0 2xl:size-6" aria-label="Winner" />}
                                <span className="truncate">{names}</span>
                            </p>
                            <span
                                className={cn(
                                    'text-right text-lg font-black tabular-nums 2xl:text-3xl',
                                    won && 'text-amber-300',
                                )}
                            >
                                {game.score ? game.score[index] : ''}
                            </span>
                        </div>
                    );
                })}
            </div>
            {game.score === null && <p className="mt-1 text-xs text-slate-400 2xl:text-base">No score recorded</p>}
        </li>
    );
}

/** A two-way switch in a panel's corner. */
export function Toggle<T extends string>({
    options,
    value,
    onChange,
}: {
    options: { value: T; label: string }[];
    value: T;
    onChange: (value: T) => void;
}) {
    return (
        <div className="flex rounded-full bg-white/10 p-0.5 text-xs font-semibold 2xl:text-base">
            {options.map((option) => (
                <button
                    key={option.value}
                    type="button"
                    aria-pressed={value === option.value}
                    onClick={() => onChange(option.value)}
                    className={cn(
                        'rounded-full px-3 py-1',
                        value === option.value ? 'bg-brand-lime text-brand-navy' : 'text-slate-300',
                    )}
                >
                    {option.label}
                </button>
            ))}
        </div>
    );
}

export function LeaderboardPanel({
    leaderboards,
    level,
    hasSession,
}: {
    leaderboards: Leaderboards;
    level: SkillLevel | null;
    hasSession: boolean;
}) {
    const [chosen, setPeriod] = useState<keyof Leaderboards>('session');
    const period = hasSession ? chosen : 'allTime';
    const shown = level === null ? [...skillLevels].reverse() : [level];

    return (
        <DisplayPanel
            title="Leaderboard"
            icon={<Crown className="size-5 text-amber-300 2xl:size-7" />}
            aside={
                hasSession && (
                    <Toggle
                        value={period}
                        onChange={setPeriod}
                        options={[
                            { value: 'session', label: 'This session' },
                            { value: 'allTime', label: 'All time' },
                        ]}
                    />
                )
            }
        >
            <div className="space-y-5">
                {shown.map((option) => (
                    <div key={option}>
                        <h3 className="mb-1.5 text-sm font-bold text-brand-lime 2xl:text-xl">{skillLevelLabels[option]}</h3>
                        <LeaderboardTable rows={leaderboards[period][option]} />
                    </div>
                ))}
            </div>
        </DisplayPanel>
    );
}

function LeaderboardTable({ rows }: { rows: LeaderboardRow[] }) {
    if (rows.length === 0) {
        return <Empty>No ranked games yet.</Empty>;
    }

    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm 2xl:text-xl">
                <thead>
                    <tr className="text-xs text-slate-400 2xl:text-base">
                        <th className="py-1 pr-2 text-left font-medium">#</th>
                        <th className="py-1 text-left font-medium">Player</th>
                        <th className="px-2 py-1 text-right font-medium">Pts</th>
                        <th className="px-2 py-1 text-right font-medium">Games</th>
                        <th className="px-2 py-1 text-right font-medium">Win</th>
                        <th className="px-2 py-1 text-right font-medium">Lose</th>
                        <th className="py-1 pl-2 text-right font-medium">Win %</th>
                    </tr>
                </thead>
                <tbody className="tabular-nums">
                    {rows.map((row) => (
                        <tr key={row.rank} className="border-t border-white/10">
                            <td className={cn('py-1.5 pr-2 font-black', row.rank === 1 ? 'text-amber-300' : 'text-slate-400')}>
                                {row.rank}
                            </td>
                            <td className="py-1.5">
                                <span className="flex items-center gap-2">
                                    <PlayerPhoto name={row.name} avatar={row.avatar} className="size-7 2xl:size-10" />
                                    <span className={cn('font-semibold', row.rank === 1 && 'text-amber-300')}>{row.name}</span>
                                </span>
                            </td>
                            <td className="px-2 text-right font-semibold">{row.points}</td>
                            <td className="px-2 text-right">{row.games}</td>
                            <td className="px-2 text-right font-semibold text-emerald-300">{row.wins}</td>
                            <td className="px-2 text-right font-semibold text-red-300">{row.losses}</td>
                            <td className="pl-2 text-right">{row.winRate}%</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

export function LevelFilter({ level, onChange }: { level: SkillLevel | null; onChange: (level: SkillLevel | null) => void }) {
    return (
        <div role="group" aria-label="Skill level" className="flex flex-wrap gap-1.5">
            {[...skillLevels, null].map((option) => (
                <button
                    key={option ?? 'all'}
                    type="button"
                    aria-pressed={level === option}
                    onClick={() => onChange(option)}
                    className={cn(
                        'rounded-full px-4 py-2 text-sm font-bold transition-colors 2xl:text-xl',
                        level === option ? 'bg-brand-lime text-brand-navy' : 'bg-white/10 text-slate-200 hover:bg-white/20',
                    )}
                >
                    {option === null ? 'All levels' : skillLevelLabels[option]}
                </button>
            ))}
        </div>
    );
}

export function GameLogIcon() {
    return <Swords className="size-5 text-brand-lime 2xl:size-7" />;
}
