import { Head, Link, router, usePoll } from '@inertiajs/react';
import { Layers, QrCode as QrCodeIcon } from 'lucide-react';
import { useEffect, useState } from 'react';

import {
    CourtPanel,
    DisplayPanel,
    GameLog,
    GameLogIcon,
    LeaderboardPanel,
    LevelFilter,
    Pill,
    QueueList,
} from '@/components/open-play-display';
import { QrCode } from '@/components/qr-code';
import { useNow } from '@/hooks/use-now';
import { useOpenPlayDisplayChannel } from '@/hooks/use-open-play-display-channel';
import { brand } from '@/lib/brand';
import { formatDateTime } from '@/lib/format';
import { skillLevelLabels } from '@/lib/skill-level';
import type { SkillLevel } from '@/lib/skill-level';
import { cn } from '@/lib/utils';
import { display as displayRoute } from '@/routes/open-play';
import { history } from '@/routes/open-play/display';
import type { OpenPlayDisplay } from '@/types/booking';

type Props = {
    level: SkillLevel | null;
    display: OpenPlayDisplay;
};

/** Pusher makes changes instant; this covers it being off or disconnected. */
const POLL_MS = 15000;

const refresh = () => router.reload({ only: ['display'] });

export default function OpenPlayDisplayPage({ level: initialLevel, display }: Props) {
    const [level, setLevel] = useState<SkillLevel | null>(initialLevel);
    const [online, setOnline] = useState(true);
    const [showQr, setShowQr] = useState(false);

    usePoll(POLL_MS, { only: ['display'] });
    useOpenPlayDisplayChannel(refresh);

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
        router.replace({
            url: displayRoute({ query: next ? { level: next } : {} }).url,
            preserveState: true,
            preserveScroll: true,
        });
    };

    const { session, courts, queue, games, leaderboards, playersPerCourt } = display;
    const hasNextUp = queue.some((player) => player.nextUp);

    return (
        <div className="min-h-svh bg-brand-navy-dark text-white">
            <Head title="Pickleball Open Play — live">
                <meta name="robots" content="noindex" />
            </Head>

            <div className="mx-auto flex max-w-[2400px] flex-col gap-4 p-3 sm:p-5 2xl:gap-6 2xl:p-8">
                <header className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
                    <div className="flex min-w-0 items-center gap-3">
                        <img src={brand.logo} alt="" className="size-12 shrink-0 object-contain 2xl:size-20" />
                        <div className="min-w-0">
                            <h1 className="text-xl font-extrabold sm:text-2xl 2xl:text-5xl">Pickleball Open Play</h1>
                            <p className="truncate text-sm text-slate-300 2xl:text-xl">
                                {session ? session.title : brand.name}
                                {' · '}
                                {level ? skillLevelLabels[level] : 'All levels'}
                            </p>
                        </div>
                    </div>
                    <div className="flex items-center gap-3">
                        <LiveStatus status={session?.status ?? null} online={online} />
                        <DisplayClock />
                        <button
                            type="button"
                            onClick={() => setShowQr(!showQr)}
                            aria-expanded={showQr}
                            className="flex items-center gap-1.5 rounded-full bg-white/10 px-3 py-2 text-sm font-semibold hover:bg-white/20 2xl:hidden"
                        >
                            <QrCodeIcon className="size-4" />
                            Share
                        </button>
                    </div>
                </header>

                {showQr && <DisplayQr className="2xl:hidden" />}

                <LevelFilter level={level} onChange={chooseLevel} />

                {session === null ? (
                    <p className="rounded-2xl bg-white/5 p-10 text-center text-slate-300 2xl:text-2xl">
                        No open play session has been scheduled yet.
                    </p>
                ) : (
                    <>
                        {session.status !== 'live' && (
                            <p className="rounded-2xl bg-white/5 p-4 text-center text-slate-200 2xl:text-2xl">
                                {session.status === 'upcoming'
                                    ? `Next session starts ${formatDateTime(session.startsAt)}.`
                                    : 'This session has ended. Here are its results.'}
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
                                    <p className="rounded-2xl bg-white/5 p-6 text-center text-slate-300 sm:col-span-2">
                                        Courts appear here once the organizer sets them up.
                                    </p>
                                )}
                            </div>

                            <div className="grid content-start gap-4 lg:col-span-4 lg:row-span-2 lg:row-start-1 2xl:gap-6">
                                <DisplayPanel
                                    title="Live paddle queue"
                                    icon={<Layers className="size-5 text-brand-lime 2xl:size-7" />}
                                    aside={<Pill tone="gray">{queue.length} waiting</Pill>}
                                >
                                    {queue.length >= playersPerCourt && !hasNextUp && (
                                        <p className="mb-3 rounded-xl bg-white/5 px-3 py-2 text-xs text-slate-300 2xl:text-base">
                                            Waiting for enough players of compatible levels. Everyone keeps their place in
                                            line.
                                        </p>
                                    )}
                                    <QueueList queue={queue} level={level} />
                                </DisplayPanel>
                                <DisplayQr className="hidden 2xl:flex" />
                            </div>

                            <div className="grid content-start gap-4 lg:col-span-8 lg:col-start-5 xl:grid-cols-2 2xl:gap-6">
                                <DisplayPanel
                                    title="Match log"
                                    icon={<GameLogIcon />}
                                    aside={
                                        <Link
                                            href={history({ query: level ? { level } : {} }).url}
                                            className="text-xs font-semibold text-brand-lime hover:underline 2xl:text-base"
                                        >
                                            All past matches
                                        </Link>
                                    }
                                >
                                    <div className="max-h-[32rem] overflow-y-auto">
                                        <GameLog games={games} level={level} />
                                    </div>
                                </DisplayPanel>
                                <LeaderboardPanel leaderboards={leaderboards} level={level} />
                            </div>
                        </div>
                    </>
                )}
            </div>
        </div>
    );
}

function LiveStatus({ status, online }: { status: 'live' | 'upcoming' | 'ended' | null; online: boolean }) {
    if (!online) {
        return <Pill tone="gold">Reconnecting…</Pill>;
    }

    if (status === 'live') {
        return (
            <Pill tone="green">
                <span className="size-2 animate-pulse rounded-full bg-emerald-400" />
                LIVE
            </Pill>
        );
    }

    return <Pill tone="gray">{status === 'upcoming' ? 'Starting soon' : status === 'ended' ? 'Ended' : 'No session'}</Pill>;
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
            <p className="text-xs text-slate-400 2xl:text-lg">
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
        <div className={cn('flex items-center gap-4 rounded-2xl bg-white p-4 text-brand-navy', className)}>
            <QrCode value={url} size={120} className="shrink-0" />
            <div className="min-w-0">
                <p className="font-bold 2xl:text-xl">Follow along on your phone</p>
                <p className="text-sm break-all text-slate-600">{url}</p>
            </div>
        </div>
    );
}
