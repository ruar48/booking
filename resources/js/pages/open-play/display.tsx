import { Head, Link, router, usePoll } from '@inertiajs/react';
import { Layers, QrCode as QrCodeIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';

import { AnnouncementCaption } from '@/components/open-play-announcer';
import {
    CourtPanel,
    DisplayPanel,
    GameLog,
    GameLogIcon,
    LeaderboardPanel,
    LevelFilter,
    PanelScroll,
    Pill,
    QueueList,
    Toggle,
} from '@/components/open-play-display';
import { QrCode } from '@/components/qr-code';
import { useNow } from '@/hooks/use-now';
import { useOpenPlayAnnouncements } from '@/hooks/use-open-play-announcements';
import { useOpenPlayDisplayChannel } from '@/hooks/use-open-play-display-channel';
import { brand } from '@/lib/brand';
import { formatDateTime } from '@/lib/format';
import { skillLevelLabels } from '@/lib/skill-level';
import type { SkillLevel } from '@/lib/skill-level';
import { cn } from '@/lib/utils';
import { display as displayRoute } from '@/routes/open-play';
import type { OpenPlayBoardStatus, OpenPlayDisplay, PaddleGame, Paginated } from '@/types/booking';

type Props = {
    level: SkillLevel | null;
    display: OpenPlayDisplay;
    /** Every finished game, from every session, on the chosen level. */
    history: Paginated<PaddleGame & { session: string | null }>;
};

/** Pusher makes changes instant; this covers it being off or disconnected. */
const POLL_MS = 15000;

const refresh = () => router.reload({ only: ['display'] });

export default function OpenPlayDisplayPage({ level: initialLevel, display, history }: Props) {
    const [level, setLevel] = useState<SkillLevel | null>(initialLevel);
    const [online, setOnline] = useState(true);
    const [showQr, setShowQr] = useState(false);

    usePoll(POLL_MS, { only: ['display'] });
    useOpenPlayDisplayChannel(refresh);
    useOpenPlayAnnouncements(display);

    // This stays open on a TV all day: a failed refresh must not cover the
    // board with an error. It says it is reconnecting and tries again.
    useEffect(() => {
        const stop = [
            router.on('httpException', () => {
                setOnline(false);

                return false;
            }),
            router.on('networkError', () => {
                setOnline(false);

                return false;
            }),
            router.on('success', () => setOnline(true)),
        ];

        return () => stop.forEach((remove) => remove());
    }, []);

    // Kept in the address, so a bookmark opens on the same level.
    const chooseLevel = (next: SkillLevel | null) => {
        setLevel(next);
        router.get(
            displayRoute({ query: next ? { level: next } : {} }).url,
            {},
            { only: ['history'], preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const { session, courts, queue, games, leaderboards, playersPerCourt } = display;
    // Until staff start it, a session has nothing of its own to show.
    const started = session !== null && session.status !== 'not_started';
    const results = (
        <>
            <MatchLogPanel games={games} history={history} level={level} hasSession={started} />
            <LeaderboardPanel leaderboards={leaderboards} hasSession={started} />
        </>
    );
    const hasNextUp = queue.some((player) => player.nextUp);

    return (
        <div className="min-h-svh bg-slate-100 text-brand-navy">
            <Head title="Pickleball Open Play — live">
                <meta name="robots" content="noindex" />
            </Head>

            <div className="mx-auto flex max-w-[2400px] flex-col gap-4 p-3 pt-8 sm:p-5 sm:pt-12 2xl:gap-6 2xl:p-8 2xl:pt-16">
                <header className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 2xl:flex-nowrap">
                    <div className="flex min-w-0 items-center gap-3">
                        <img src={brand.logo} alt="" className="size-12 shrink-0 object-contain 2xl:size-20" />
                        <div className="min-w-0">
                            <h1 className="text-xl font-extrabold sm:text-3xl 2xl:text-4xl min-[112.5rem]:pb-2 min-[112.5rem]:text-6xl">{brand.name}</h1>
                            <p className="text-sm font-bold text-brand-court sm:text-base 2xl:text-2xl">Pickleball Open Play</p>
                            <p className="truncate text-sm text-slate-600 2xl:text-xl">
                                {session && `${session.title} · `}
                                {level ? skillLevelLabels[level] : 'All levels'}
                            </p>
                        </div>
                    </div>
                    <DisplayQr className="hidden shrink-0 2xl:flex" />
                    <div className="flex items-center gap-3 2xl:shrink-0">
                        <LiveStatus status={session?.status ?? null} online={online} />
                        <DisplayClock />
                        <button
                            type="button"
                            onClick={() => setShowQr(!showQr)}
                            aria-expanded={showQr}
                            className="flex items-center gap-1.5 rounded-full bg-slate-200 px-3 py-2 text-sm font-semibold hover:bg-slate-300 2xl:hidden"
                        >
                            <QrCodeIcon className="size-4" />
                            Share
                        </button>
                    </div>
                </header>

                {showQr && <DisplayQr className="2xl:hidden" />}

                <LevelFilter level={level} onChange={chooseLevel} />

                {session === null || session.status === 'not_started' || session.status === 'ended' ? (
                    <>
                        <p className="rounded-2xl border border-slate-200 bg-white p-10 text-center text-slate-600 2xl:text-2xl">
                            {session === null
                                ? 'No open play session has been scheduled yet.'
                                : session.status === 'ended'
                                  ? 'This session has ended. Here are its results.'
                                  : `${session.title} has not started yet. It is scheduled for ${formatDateTime(session.startsAt)}.`}
                        </p>
                        <div className="grid content-start gap-4 lg:grid-cols-2 2xl:gap-6">{results}</div>
                    </>
                ) : (
                    <>
                        {session.status === 'last_games' && (
                            <p className="rounded-2xl border border-yellow-300 bg-yellow-50 p-4 text-center font-semibold text-yellow-800 2xl:text-2xl">
                                Last games. No more groups will be called. Thank you for playing!
                            </p>
                        )}

                        <div className="grid gap-4 lg:grid-cols-12 lg:grid-rows-[auto_1fr] 2xl:gap-6">
                            {/* Phones read top to bottom: courts, queue, results. Wider
                                screens put the queue in its own column on the left. */}
                            <div className="grid content-start gap-4 sm:grid-cols-2 lg:col-span-8 lg:col-start-5 lg:row-start-1 2xl:gap-6">
                                {courts.map((court) => (
                                    <CourtPanel key={court.id} court={court} playersPerCourt={playersPerCourt} />
                                ))}
                                {courts.length === 0 && (
                                    <p className="rounded-2xl border border-slate-200 bg-white p-6 text-center text-slate-600 sm:col-span-2">
                                        Courts appear here once the organizer sets them up.
                                    </p>
                                )}
                            </div>

                            <div className="grid lg:col-span-4 lg:row-span-2 lg:row-start-1">
                                <DisplayPanel
                                    title="Live paddle queue"
                                    icon={<Layers className="size-5 text-brand-court 2xl:size-7" />}
                                    aside={<Pill tone="gray">{queue.length} waiting</Pill>}
                                >
                                    {session.status === 'live' && queue.length >= playersPerCourt && !hasNextUp && (
                                        <p className="mb-3 rounded-xl bg-slate-100 px-3 py-2 text-xs text-slate-600 2xl:text-base">
                                            {queue.some((player) => player.resting)
                                                ? 'Waiting for more players: those who just finished sit out a game.'
                                                : 'Waiting for enough players of compatible levels. Everyone keeps their place in line.'}
                                        </p>
                                    )}
                                    <QueueList queue={queue} level={level} />
                                </DisplayPanel>
                            </div>

                            <div className="grid content-start gap-4 lg:col-span-8 lg:col-start-5 xl:grid-cols-2 xl:content-stretch 2xl:gap-6">
                                {results}
                            </div>
                        </div>
                    </>
                )}
            </div>
            <AnnouncementCaption />
        </div>
    );
}

/** This session's games, or every past one a page at a time. */
function MatchLogPanel({
    games,
    history,
    level,
    hasSession,
}: {
    games: PaddleGame[];
    history: Props['history'];
    level: SkillLevel | null;
    hasSession: boolean;
}) {
    const [chosen, setView] = useState<'session' | 'past'>('session');
    const view = hasSession ? chosen : 'past';
    const latestGame = games[0]?.id;

    // The live refresh leaves past matches alone; fetch them again when they
    // come into view and whenever another game finishes.
    useEffect(() => {
        if (view === 'past') {
            router.reload({ only: ['history'] });
        }
    }, [view, latestGame]);

    return (
        <DisplayPanel
            title="Match log"
            icon={<GameLogIcon />}
            aside={
                hasSession && (
                    <Toggle
                        value={view}
                        onChange={setView}
                        options={[
                            { value: 'session', label: 'This session' },
                            { value: 'past', label: 'Past matches' },
                        ]}
                    />
                )
            }
        >
            <PanelScroll>
                {/* Past matches come from the server already on the chosen level. */}
                {view === 'session' ? (
                    <GameLog games={games} level={level} />
                ) : (
                    <GameLog games={history.data} level={null} />
                )}
            </PanelScroll>
            {view === 'past' && history.last_page > 1 && (
                <div className="mt-3 flex items-center justify-between text-sm 2xl:text-lg">
                    <PageLink href={history.prev_page_url}>Newer</PageLink>
                    <span className="text-slate-500">
                        Page {history.current_page} of {history.last_page}
                    </span>
                    <PageLink href={history.next_page_url}>Older</PageLink>
                </div>
            )}
        </DisplayPanel>
    );
}

function PageLink({ href, children }: { href: string | null; children: ReactNode }) {
    return href ? (
        <Link
            href={href}
            only={['history']}
            preserveState
            preserveScroll
            replace
            className="rounded-full bg-slate-200 px-4 py-1.5 font-semibold hover:bg-slate-300"
        >
            {children}
        </Link>
    ) : (
        <span className="px-4 py-1.5 text-slate-400">{children}</span>
    );
}

function LiveStatus({ status, online }: { status: OpenPlayBoardStatus | null; online: boolean }) {
    if (!online) {
        return <Pill tone="gold">Reconnecting…</Pill>;
    }

    if (status === 'live') {
        return (
            <Pill tone="green">
                <span className="size-2 animate-pulse rounded-full bg-emerald-600" />
                LIVE
            </Pill>
        );
    }

    if (status === 'last_games') {
        return <Pill tone="gold">Last games</Pill>;
    }

    return (
        <Pill tone="gray">{status === 'not_started' ? 'Not started' : status === 'ended' ? 'Ended' : 'No session'}</Pill>
    );
}

function DisplayClock() {
    const now = useNow();

    if (now === null) {
        return null;
    }

    const date = new Date(now * 1000);

    return (
        <div className="text-right leading-tight">
            <p className="text-lg font-bold tabular-nums 2xl:text-4xl">
                {date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}
            </p>
            <p className="text-xs text-slate-500 2xl:text-lg">
                {date.toLocaleDateString([], { weekday: 'short', month: 'short', day: 'numeric' })}
            </p>
        </div>
    );
}

/** Always the bare link, whatever level this screen is on. */
function DisplayQr({ className }: { className?: string }) {
    const path = displayRoute().url;
    const url = typeof window === 'undefined' ? path : `${window.location.origin}${path}`;

    return (
        <div className={cn('flex items-center gap-4 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm 2xl:p-2 2xl:pr-5', className)}>
            <QrCode value={url} size={112} className="shrink-0" />
            <div className="min-w-0">
                <p className="font-bold 2xl:text-xl">Follow along on your phone</p>
                <p className="text-sm break-all text-slate-600">{url}</p>
            </div>
        </div>
    );
}
