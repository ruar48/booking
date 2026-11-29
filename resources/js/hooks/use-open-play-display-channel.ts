import { useEffect, useRef } from 'react';

import { initEcho } from '@/lib/echo';

/** Spreads out a venue's worth of phones reloading after the same change. */
const MAX_DELAY_MS = 1000;

/**
 * Calls back whenever a paddle-stacking queue, court or result changes. The
 * display also polls, so this only makes it instant; without Pusher
 * configured it does nothing.
 */
export function useOpenPlayDisplayChannel(onUpdate: () => void): void {
    const callback = useRef(onUpdate);

    useEffect(() => {
        callback.current = onUpdate;
    }, [onUpdate]);

    useEffect(() => {
        const echo = initEcho();

        if (!echo) {
            return;
        }

        let pending: number | null = null;
        const channel = echo.channel('open-play.display');

        channel.listen('.display.updated', () => {
            pending ??= window.setTimeout(() => {
                pending = null;
                callback.current();
            }, Math.random() * MAX_DELAY_MS);
        });

        return () => {
            if (pending !== null) {
                window.clearTimeout(pending);
            }

            channel.stopListening('.display.updated');
            echo.leave('open-play.display');
        };
    }, []);
}
