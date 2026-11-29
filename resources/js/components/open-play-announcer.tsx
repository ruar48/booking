import { Megaphone, Volume2 } from 'lucide-react';
import { useSyncExternalStore } from 'react';

import { announcer } from '@/lib/announcer';

/**
 * The announcement in writing, for noisy courts and devices with no voice —
 * and, until the page has been tapped once, how to hear it.
 */
export function AnnouncementCaption() {
    const { on, unlocked, current } = useSyncExternalStore(
        announcer.subscribe,
        announcer.getState,
        announcer.getServerState,
    );

    return (
        <div className="pointer-events-none fixed inset-x-0 bottom-0 z-40 flex flex-col items-center gap-2 p-3 sm:p-5">
            {on && !unlocked && (
                <p className="flex items-center gap-2 rounded-full bg-black/70 px-4 py-2 text-sm font-semibold text-white 2xl:text-xl">
                    <Volume2 className="size-4 2xl:size-6" />
                    Tap anywhere to hear announcements
                </p>
            )}
            <div aria-live="polite" className="w-full">
                {current && (
                    <p className="mx-auto flex max-w-5xl items-start gap-3 rounded-2xl bg-brand-navy px-5 py-4 text-base font-bold text-white shadow-2xl sm:text-xl 2xl:text-3xl">
                        <Megaphone className="mt-0.5 size-6 shrink-0 text-brand-lime 2xl:size-9" />
                        {current}
                    </p>
                )}
            </div>
        </div>
    );
}
