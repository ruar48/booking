import { useSyncExternalStore } from 'react';

function subscribe(onTick: () => void): () => void {
    const interval = window.setInterval(onTick, 1000);

    return () => window.clearInterval(interval);
}

/** The current time in whole seconds, ticking. Null while server-rendering. */
export function useNow(): number | null {
    return useSyncExternalStore<number | null>(
        subscribe,
        () => Math.floor(Date.now() / 1000),
        () => null,
    );
}

/** "4:07", or "1:04:07" past an hour. */
export function formatElapsed(totalSeconds: number): string {
    const seconds = Math.max(0, Math.floor(totalSeconds));
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const rest = String(seconds % 60).padStart(2, '0');

    return hours > 0 ? `${hours}:${String(minutes).padStart(2, '0')}:${rest}` : `${minutes}:${rest}`;
}

/** Seconds from an ISO time until now, or null when either is unknown. */
export function secondsSince(since: string | null, now: number | null): number | null {
    return since === null || now === null ? null : Math.max(0, now - Math.floor(Date.parse(since) / 1000));
}
