import { useEffect, useRef } from 'react';

import { announcer } from '@/lib/announcer';
import { announcementsFor } from '@/lib/open-play-announcements';
import type { OpenPlayDisplay } from '@/types/booking';

const TICK_MS = 1000;

/** Longer than a hidden tab is ever slowed to, so the device was asleep. */
const ASLEEP_MS = 150000;

/** How long after waking a change still counts as old news. */
const WAKING_MS = 30000;

/**
 * Announces what changes on the live display, unless staff turned it off.
 * Nothing is said for the state the page opened with, nor for what was missed
 * while the device slept.
 */
export function useOpenPlayAnnouncements(display: OpenPlayDisplay): void {
    const previous = useRef(display);
    const wokeAt = useRef(0);

    useEffect(() => {
        let lastTick = Date.now();

        const interval = window.setInterval(() => {
            if (Date.now() - lastTick > ASLEEP_MS) {
                wokeAt.current = Date.now();
            }

            lastTick = Date.now();
        }, TICK_MS);

        return () => {
            window.clearInterval(interval);
        };
    }, []);

    const { enabled } = display.announcements;

    useEffect(() => {
        if (!enabled) {
            return;
        }

        announcer.start();

        return () => announcer.stop();
    }, [enabled]);

    useEffect(() => {
        const before = previous.current;
        previous.current = display;
        announcer.configure(display.announcements);

        if (before !== display && Date.now() - wokeAt.current > WAKING_MS) {
            announcementsFor(before, display).forEach(announcer.say);
        }
    }, [display]);
}
