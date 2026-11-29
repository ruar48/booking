import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';

import { DisplayPanel, GameLog, GameLogIcon, LevelFilter } from '@/components/open-play-display';
import type { SkillLevel } from '@/lib/skill-level';
import { display } from '@/routes/open-play';
import { history } from '@/routes/open-play/display';
import type { Paginated, PaddleGame } from '@/types/booking';

type Props = {
    level: SkillLevel | null;
    games: Paginated<PaddleGame & { session: string | null }>;
};

/** Every finished game, from every session. */
export default function OpenPlayDisplayHistory({ level, games }: Props) {
    const query = level ? { level } : {};

    return (
        <div className="min-h-svh bg-brand-navy-dark text-white">
            <Head title="Open play match history">
                <meta name="robots" content="noindex" />
            </Head>
            <div className="mx-auto flex max-w-4xl flex-col gap-4 p-3 sm:p-5">
                <Link
                    href={display({ query }).url}
                    className="flex w-fit items-center gap-1.5 text-sm font-semibold text-brand-lime hover:underline"
                >
                    <ArrowLeft className="size-4" />
                    Live display
                </Link>
                <LevelFilter
                    level={level}
                    onChange={(next) => router.get(history({ query: next ? { level: next } : {} }).url)}
                />
                <DisplayPanel title="Match history" icon={<GameLogIcon />}>
                    <GameLog games={games.data} level={null} />
                    {games.last_page > 1 && (
                        <div className="mt-4 flex items-center justify-between text-sm">
                            <PageLink href={games.prev_page_url}>Newer</PageLink>
                            <span className="text-slate-400">
                                Page {games.current_page} of {games.last_page}
                            </span>
                            <PageLink href={games.next_page_url}>Older</PageLink>
                        </div>
                    )}
                </DisplayPanel>
            </div>
        </div>
    );
}

function PageLink({ href, children }: { href: string | null; children: React.ReactNode }) {
    return href ? (
        <Link href={href} className="rounded-full bg-white/10 px-4 py-2 font-semibold hover:bg-white/20">
            {children}
        </Link>
    ) : (
        <span className="px-4 py-2 text-slate-600">{children}</span>
    );
}
