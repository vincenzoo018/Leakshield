import { ArrowDown, ArrowUp, ChevronLeft, ChevronRight } from 'lucide-react';
import type { RefObject } from 'react';
import { useCallback, useEffect, useRef, useState } from 'react';

/**
 * Page scrolling helpers, mounted once by TrackngoLayout for every page.
 *
 * Wide tables: every table wider than its box (an `.overflow-x-auto` with a <table> inside) gets
 *  - a fade on the side that has more columns,
 *  - ◀ ▶ buttons on its edges (middle of the part on screen) that move it by most of a screen,
 *  - a copy of its horizontal scrollbar pinned to the bottom of the screen while its own scrollbar is further
 *    down the page, so nobody scrolls to the end of a long table just to reach the scrollbar.
 *
 * Page sections ("2 parts"): the page scroll settles at the top of the page or at a section marked `.tng-snap`
 * (CSS scroll snapping, see app.css), and a floating button jumps between them.
 */

type Rect = { top: number; bottom: number; left: number; width: number };

type WideState = {
    el: HTMLElement;
    rect: Rect;
    /** middle of the part of the table that is on screen (for the ◀ ▶ buttons) */
    middle: number;
    left: boolean;
    right: boolean;
    /** the table's own scrollbar is below the screen: show the pinned copy */
    pinned: boolean;
    scrollWidth: number;
    clientWidth: number;
    scrollLeft: number;
    viewportBottom: number;
};

const MIN_VISIBLE = 90;

function wideTables(root: HTMLElement): HTMLElement[] {
    return Array.from(root.querySelectorAll<HTMLElement>('.overflow-x-auto')).filter(
        (el) => el.offsetParent !== null && el.querySelector('table') !== null,
    );
}

export function WideTableScroller({ scrollRef }: { scrollRef: RefObject<HTMLElement | null> }) {
    const [state, setState] = useState<WideState | null>(null);
    const barRef = useRef<HTMLDivElement>(null);
    const activeRef = useRef<HTMLElement | null>(null);

    useEffect(() => {
        const main = scrollRef.current;

        if (!main) {
            return;
        }

        let frame = 0;
        const update = () => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => {
                const view = main.getBoundingClientRect();
                let best: WideState | null = null;
                let bestVisible = 0;

                for (const el of wideTables(main)) {
                    const overflow = el.scrollWidth > el.clientWidth + 1;
                    const left = overflow && el.scrollLeft > 1;
                    const right = overflow && el.scrollLeft + el.clientWidth < el.scrollWidth - 1;
                    el.classList.add('tng-wide');
                    el.dataset.moreLeft = String(left);
                    el.dataset.moreRight = String(right);

                    if (!overflow) {
                        continue;
                    }

                    const r = el.getBoundingClientRect();
                    const top = Math.max(r.top, view.top);
                    const bottom = Math.min(r.bottom, view.bottom);
                    const visible = bottom - top;

                    if (visible > Math.max(bestVisible, MIN_VISIBLE)) {
                        bestVisible = visible;
                        best = {
                            el,
                            rect: { top: r.top, bottom: r.bottom, left: r.left, width: r.width },
                            middle: (top + bottom) / 2,
                            left,
                            right,
                            pinned: r.bottom > view.bottom + 4,
                            scrollWidth: el.scrollWidth,
                            clientWidth: el.clientWidth,
                            scrollLeft: el.scrollLeft,
                            viewportBottom: window.innerHeight - view.bottom,
                        };
                    }
                }

                activeRef.current = best?.el ?? null;
                setState(best);
            });
        };

        // Scroll events do not bubble: capturing on the page also catches each table's own horizontal scroll
        main.addEventListener('scroll', update, { capture: true, passive: true });
        window.addEventListener('resize', update);
        const observer = new MutationObserver(update);
        observer.observe(main, { childList: true, subtree: true });
        const resize = new ResizeObserver(update);
        resize.observe(main);
        update();

        return () => {
            cancelAnimationFrame(frame);
            main.removeEventListener('scroll', update, { capture: true });
            window.removeEventListener('resize', update);
            observer.disconnect();
            resize.disconnect();
        };
    }, [scrollRef]);

    // The pinned copy follows the table
    useEffect(() => {
        if (barRef.current && state?.pinned && barRef.current.scrollLeft !== state.scrollLeft) {
            barRef.current.scrollLeft = state.scrollLeft;
        }
    }, [state?.pinned, state?.scrollLeft]);

    const move = useCallback((direction: -1 | 1) => {
        const el = activeRef.current;

        if (el) {
            el.scrollBy({ left: direction * Math.max(160, el.clientWidth * 0.8), behavior: 'smooth' });
        }
    }, []);

    if (!state) {
        return null;
    }

    const button = 'fixed z-20 flex h-9 w-9 -translate-y-1/2 items-center justify-center rounded-full border border-slate-300 bg-white/95 text-slate-700 shadow-md transition hover:bg-[#0066cc] hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-[#0066cc]';

    return (
        <>
            {state.left && (
                <button type="button" aria-label="Scroll the table left" title="Scroll left" onClick={() => move(-1)} className={button} style={{ top: state.middle, left: state.rect.left + 6 }}>
                    <ChevronLeft className="h-5 w-5" />
                </button>
            )}
            {state.right && (
                <button type="button" aria-label="Scroll the table right" title="Scroll right" onClick={() => move(1)} className={button} style={{ top: state.middle, left: state.rect.left + state.rect.width - 42 }}>
                    <ChevronRight className="h-5 w-5" />
                </button>
            )}
            {state.pinned && (
                <div
                    ref={barRef}
                    aria-hidden="true"
                    onScroll={(e) => {
                        const el = activeRef.current;

                        if (el && el.scrollLeft !== e.currentTarget.scrollLeft) {
                            el.scrollLeft = e.currentTarget.scrollLeft;
                        }
                    }}
                    className="tng-pinned-scrollbar fixed z-20 overflow-x-scroll overflow-y-hidden border-t border-slate-200 bg-white/95"
                    style={{ left: state.rect.left, width: state.rect.width, bottom: state.viewportBottom }}
                >
                    <div style={{ width: state.rect.width + (state.scrollWidth - state.clientWidth), height: 1 }} />
                </div>
            )}
        </>
    );
}

/** Offset of an element inside the scrolling page, as a scrollTop value (minus the page's top padding) */
function offsetIn(main: HTMLElement, el: HTMLElement): number {
    const padding = parseFloat(getComputedStyle(main).scrollPaddingTop) || 0;

    return Math.max(0, el.getBoundingClientRect().top - main.getBoundingClientRect().top + main.scrollTop - padding);
}

export function SectionJumpButton({ scrollRef }: { scrollRef: RefObject<HTMLElement | null> }) {
    const [target, setTarget] = useState<{ top: number; label: string; down: boolean } | null>(null);

    useEffect(() => {
        const main = scrollRef.current;

        if (!main) {
            return;
        }

        let frame = 0;
        const update = () => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => {
                const sections = Array.from(main.querySelectorAll<HTMLElement>('.tng-snap')).filter((el) => el.offsetParent !== null);

                if (sections.length === 0 || main.scrollHeight <= main.clientHeight + 80) {
                    setTarget(null);

                    return;
                }

                // The next marked section below what is on screen, otherwise back to the top
                const next = sections
                    .map((el) => ({ top: offsetIn(main, el), label: el.dataset.snapLabel || (el.querySelector('table') ? 'the list' : 'the next section') }))
                    .find((s) => s.top > main.scrollTop + 8 && s.top < main.scrollHeight - 8);

                setTarget(next ? { ...next, down: true } : main.scrollTop > 8 ? { top: 0, label: 'top', down: false } : null);
            });
        };

        main.addEventListener('scroll', update, { passive: true });
        window.addEventListener('resize', update);
        const observer = new MutationObserver(update);
        observer.observe(main, { childList: true, subtree: true });
        update();

        return () => {
            cancelAnimationFrame(frame);
            main.removeEventListener('scroll', update);
            window.removeEventListener('resize', update);
            observer.disconnect();
        };
    }, [scrollRef]);

    if (!target) {
        return null;
    }

    const label = target.down ? `Go to ${target.label}` : 'Back to top';

    return (
        <button
            type="button"
            aria-label={label}
            title={label}
            onClick={() => scrollRef.current?.scrollTo({ top: target.top, behavior: 'smooth' })}
            className="fixed bottom-14 right-5 z-30 flex h-10 w-10 items-center justify-center rounded-full bg-[#0066cc] text-white shadow-lg transition hover:bg-[#0055b3] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#0066cc] focus-visible:ring-offset-2 lg:right-7"
        >
            {target.down ? <ArrowDown className="h-5 w-5" /> : <ArrowUp className="h-5 w-5" />}
        </button>
    );
}
