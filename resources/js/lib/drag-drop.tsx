import {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useRef,
    useState,
} from 'react';
import type { PointerEvent as ReactPointerEvent, ReactNode } from 'react';

/**
 * Drag and drop for mouse and touch alike, built on pointer events: native
 * HTML drag and drop does nothing on phones, where staff run the courts.
 *
 * A drag starts once the pointer has moved a few pixels from a handle, so a
 * tap stays a tap. Drop zones are found under the pointer by their
 * `data-drop-zone` attribute; the page scrolls while the pointer is held near
 * the top or bottom of the screen.
 */

type DragItem = { id: number; label: string };

type DragState = DragItem & { x: number; y: number; over: string | null };

type DragContextValue = {
    dragging: DragState | null;
    start: (item: DragItem, event: ReactPointerEvent) => void;
};

const DragContext = createContext<DragContextValue>({
    dragging: null,
    start: () => {},
});

/** Pixels the pointer moves before a press becomes a drag. */
const THRESHOLD = 6;

/** How close to the screen's edge, in pixels, scrolling starts. */
const EDGE = 72;

const SCROLL_STEP = 14;

function zoneAt(x: number, y: number): string | null {
    const element = document
        .elementFromPoint(x, y)
        ?.closest<HTMLElement>('[data-drop-zone]');

    return element?.dataset.dropZone ?? null;
}

export function DragDropProvider({
    onDrop,
    children,
}: {
    /** A drag ended over a drop zone. */
    onDrop: (id: number, zone: string) => void;
    children: ReactNode;
}) {
    const [dragging, setDragging] = useState<DragState | null>(null);
    const dropRef = useRef(onDrop);

    useEffect(() => {
        dropRef.current = onDrop;
    }, [onDrop]);

    const start = useCallback((item: DragItem, event: ReactPointerEvent) => {
        if (event.button !== 0) {
            return;
        }

        const origin = { x: event.clientX, y: event.clientY };
        let state: DragState | null = null;
        let pointerY = origin.y;
        let frame = 0;

        const scroll = () => {
            if (pointerY < EDGE) {
                window.scrollBy(0, -SCROLL_STEP);
            } else if (pointerY > window.innerHeight - EDGE) {
                window.scrollBy(0, SCROLL_STEP);
            }

            frame = window.requestAnimationFrame(scroll);
        };

        const move = (moved: PointerEvent) => {
            pointerY = moved.clientY;

            if (state === null) {
                if (
                    Math.hypot(
                        moved.clientX - origin.x,
                        moved.clientY - origin.y,
                    ) < THRESHOLD
                ) {
                    return;
                }

                frame = window.requestAnimationFrame(scroll);
            }

            moved.preventDefault();
            state = {
                ...item,
                x: moved.clientX,
                y: moved.clientY,
                over: zoneAt(moved.clientX, moved.clientY),
            };
            setDragging(state);
        };

        const end = (ended: PointerEvent) => {
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', end);
            window.removeEventListener('pointercancel', end);
            window.cancelAnimationFrame(frame);

            if (state !== null && ended.type === 'pointerup') {
                const zone = zoneAt(ended.clientX, ended.clientY);

                if (zone !== null) {
                    dropRef.current(item.id, zone);
                }
            }

            setDragging(null);
        };

        window.addEventListener('pointermove', move, { passive: false });
        window.addEventListener('pointerup', end);
        window.addEventListener('pointercancel', end);
    }, []);

    return (
        <DragContext.Provider value={{ dragging, start }}>
            {children}
            {dragging && (
                <div
                    aria-hidden
                    className="pointer-events-none fixed z-50 -translate-x-1/2 -translate-y-1/2 rounded-full bg-primary px-3 py-1.5 text-sm font-medium text-primary-foreground shadow-lg"
                    style={{ left: dragging.x, top: dragging.y }}
                >
                    {dragging.label}
                </div>
            )}
        </DragContext.Provider>
    );
}

/**
 * Props for the element a drag starts from. `touch-action: none` stops the
 * browser scrolling the page instead.
 */
export function useDraggable(item: DragItem, enabled = true) {
    const { dragging, start } = useContext(DragContext);

    return {
        isDragging: dragging?.id === item.id,
        handleProps: enabled
            ? {
                  onPointerDown: (event: ReactPointerEvent) =>
                      start(item, event),
                  style: { touchAction: 'none' as const },
              }
            : {},
    };
}

/** Props for a place players can be dropped, and whether one is held over it. */
export function useDropZone(zone: string) {
    const { dragging } = useContext(DragContext);

    return {
        isOver: dragging?.over === zone,
        isDragging: dragging !== null,
        zoneProps: { 'data-drop-zone': zone },
    };
}
