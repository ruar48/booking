import { useEffect, useRef } from 'react';

import { announcer } from '@/lib/announcer';
import { announcementsFor } from '@/lib/open-play-announcements';
import type { AnnounceState } from '@/lib/open-play-announcements';

const TICK_MS = 1000;

/** Longer than a hidden tab is ever slowed to, so the device was asleep. */
const ASLEEP_MS = 150000;

/** How long after waking a change still counts as old news. */
const WAKING_MS = 30000;

/**
 * Announces what changes on the staff board, unless staff turned it off
 * (or, with `here` false, turned it off on this device only).
 * Nothing is said for the state the page opened with, nor for what was missed
 * while the device slept.
 */
export function useOpenPlayAnnouncements(display: AnnounceState, here = true): void {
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

    const on = display.announcements.enabled && here;

    useEffect(() => {
        if (!on) {
            return;
        }

        announcer.start();

        return () => announcer.stop();
    }, [on]);

    useEffect(() => {
        const before = previous.current;
        previous.current = display;

        if (on && before !== display && Date.now() - wokeAt.current > WAKING_MS) {
            announcer.configure(display.announcements);
            announcementsFor(before, display).forEach(announcer.say);
        }
    }, [display, on]);
}
