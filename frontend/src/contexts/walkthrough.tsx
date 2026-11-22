import { Button } from '@/components/ui/button';
import { useAuth } from '@/contexts/auth';
import { api } from '@/lib/api';
import { TOURS, toursForRole, type TourId, type TourStep } from '@/lib/tours';
import { cn } from '@/lib/utils';
import { Compass, X } from 'lucide-react';
import { createContext, useCallback, useContext, useEffect, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { useLocation, useNavigate } from 'react-router';

interface WalkthroughContextValue {
    /** Start a tour from its first step, on its own page (Settings → Walkthrough). */
    start: (tour: TourId) => void;
    /** Start a tour once: only if the user has not finished or skipped it and tours start by themselves. */
    startOnce: (tour: TourId) => void;
    /** Start a page's tour the next time that page opens (the scoring page needs a proposal to show). */
    startNextTime: (tour: TourId) => void;
    active: TourId | null;
}

const WalkthroughContext = createContext<WalkthroughContextValue | null>(null);

const NEXT_KEY = 'wgad:walkthrough:next';
/** Let the page render its content before a tour that starts by itself appears. */
const AUTO_START_DELAY_MS = 700;

/**
 * Guided tours (walkthroughs). A tour is a short list of steps on one page (lib/tours.ts); each step highlights one
 * part of the page with a short explanation. Finished or skipped tours are remembered on the account, so a tour starts
 * by itself only once; Settings → Walkthrough starts it again.
 */
export function WalkthroughProvider({ children }: { children: ReactNode }) {
    const { user, setUser } = useAuth();
    const navigate = useNavigate();
    const { pathname } = useLocation();
    const [active, setActive] = useState<TourId | null>(null);
    const [index, setIndex] = useState(0);
    const [direction, setDirection] = useState<1 | -1>(1);

    const completed = useMemo(() => (user?.walkthrough as { completed?: string[] } | undefined)?.completed ?? [], [user]);
    const autoStart = (user?.walkthrough as { auto_start?: boolean } | undefined)?.auto_start ?? true;

    const start = useCallback(
        (tour: TourId) => {
            const home = TOURS[tour].home;
            if (home && window.location.pathname !== home) navigate(home);
            setIndex(0);
            setDirection(1);
            setActive(tour);
        },
        [navigate],
    );

    const startOnce = useCallback(
        (tour: TourId) => {
            if (active !== null) return;
            let asked = false;
            try {
                asked = sessionStorage.getItem(NEXT_KEY) === tour;
                if (asked) sessionStorage.removeItem(NEXT_KEY);
            } catch {
                // Storage blocked: the tour simply follows the normal rule.
            }
            if (asked || (autoStart && !completed.includes(tour))) start(tour);
        },
        [autoStart, completed, active, start],
    );

    const startNextTime = useCallback((tour: TourId) => {
        try {
            sessionStorage.setItem(NEXT_KEY, tour);
        } catch {
            // Storage blocked: Settings also clears the tour on the server, so it shows when tours start by themselves.
        }
    }, []);

    const finish = useCallback(() => {
        const tour = active;
        setActive(null);
        if (!tour || !user) return;
        // Remember it on screen right away; the server keeps it for the next sign-in and other devices.
        setUser({ ...user, walkthrough: { completed: [...new Set([...completed, tour])], auto_start: autoStart } });
        api.post(`/walkthrough/${tour}/complete`).catch(() => {});
    }, [active, user, setUser, completed, autoStart]);

    // A tour starts by itself the first time its page opens, once the page has had a moment to render.
    useEffect(() => {
        if (!user || user.must_change_password || active) return;
        const tour = toursForRole(user.role).find((id) => TOURS[id].home === pathname);
        if (!tour) return;
        const timer = window.setTimeout(() => startOnce(tour), AUTO_START_DELAY_MS);
        return () => window.clearTimeout(timer);
    }, [user, pathname, active, startOnce]);

    // Leaving the tour's page (a link in the menu, the back button) ends the tour without marking it seen.
    useEffect(() => {
        const home = active ? TOURS[active].home : null;
        if (home && pathname !== home) {
            const timer = window.setTimeout(() => setActive((current) => (current && TOURS[current].home === home ? null : current)), 300);
            return () => window.clearTimeout(timer);
        }
    }, [active, pathname]);

    const steps = active ? TOURS[active].steps : [];

    const next = useCallback(() => {
        setDirection(1);
        if (index + 1 < steps.length) setIndex(index + 1);
        else finish();
    }, [index, steps.length, finish]);

    const back = useCallback(() => {
        setDirection(-1);
        setIndex((i) => Math.max(0, i - 1));
    }, []);

    // An optional step whose part is not on this screen (e.g. no returned proposal yet): keep going the same way.
    const missing = useCallback(() => {
        if (direction === 1) next();
        else if (index > 0) back();
        else setDirection(1);
    }, [direction, index, next, back]);

    const value = useMemo(() => ({ start, startOnce, startNextTime, active }), [start, startOnce, startNextTime, active]);

    return (
        <WalkthroughContext.Provider value={value}>
            {children}
            {active && steps.length > 0 && (
                <TourLayer
                    key={active}
                    tourTitle={TOURS[active].title}
                    intro={Boolean(TOURS[active].intro)}
                    steps={steps}
                    index={index}
                    onBack={back}
                    onNext={next}
                    onSkip={finish}
                    onMissing={missing}
                />
            )}
        </WalkthroughContext.Provider>
    );
}

export function useWalkthrough(): WalkthroughContextValue {
    const context = useContext(WalkthroughContext);
    if (!context) throw new Error('useWalkthrough must be used inside WalkthroughProvider');
    return context;
}

type Box = { top: number; left: number; width: number; height: number };

const PAD = 8;
const prefersReducedMotion = () => typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const isNarrow = () => window.innerWidth < 640;

/** The first visible element matching the selector. */
function findVisible(selector: string | undefined): HTMLElement | null {
    if (!selector) return null;
    for (const el of document.querySelectorAll<HTMLElement>(selector)) {
        const r = el.getBoundingClientRect();
        if (r.width > 0 && r.height > 0 && getComputedStyle(el).visibility !== 'hidden') return el;
    }
    return null;
}

function boxOf(el: HTMLElement): Box {
    const r = el.getBoundingClientRect();
    return { top: r.top - PAD, left: r.left - PAD, width: r.width + PAD * 2, height: r.height + PAD * 2 };
}

/**
 * How far down the page sticky or fixed bars reach (the app header, the scoring page's score bar), so a highlighted
 * part is never scrolled underneath them.
 */
function stickyTop(target: HTMLElement): number {
    const bars: DOMRect[] = [];
    for (const el of document.querySelectorAll<HTMLElement>('header, [class*="sticky"], [class*="fixed"]')) {
        if (el.contains(target) || target.contains(el) || el.closest('[data-walkthrough]')) continue;
        const position = getComputedStyle(el).position;
        if (position !== 'sticky' && position !== 'fixed') continue;
        const r = el.getBoundingClientRect();
        if (r.height > 0 && r.bottom < window.innerHeight / 2 && r.width > window.innerWidth / 3) bars.push(r);
    }
    // Bars stack: the app header at the top, then a page's own sticky bar right under it.
    let bottom = 0;
    for (const r of bars.sort((a, b) => a.top - b.top)) {
        if (r.top <= bottom + 4) bottom = Math.max(bottom, r.bottom);
    }
    return bottom;
}

/** Resolves once the element has stopped moving (a smooth scroll has finished), or after a short limit. */
function settled(el: HTMLElement, cancelled: () => boolean): Promise<void> {
    return new Promise((resolve) => {
        let last = el.getBoundingClientRect().top;
        let still = 0;
        const startedAt = Date.now();
        const check = () => {
            if (cancelled()) return resolve();
            const top = el.getBoundingClientRect().top;
            still = Math.abs(top - last) < 0.5 ? still + 1 : 0;
            last = top;
            if (still >= 2 || Date.now() - startedAt > 900) resolve();
            else window.setTimeout(check, 50);
        };
        window.setTimeout(check, 50);
    });
}

/**
 * The dimmed page, the spotlight and the step card. It stays mounted for the whole tour, so the spotlight and the
 * card glide from one step to the next instead of disappearing and reappearing. A new step is shown only once its
 * part of the page has been found and scrolled into view, so nothing flickers.
 */
function TourLayer({
    tourTitle,
    intro,
    steps,
    index,
    onBack,
    onNext,
    onSkip,
    onMissing,
}: {
    tourTitle: string;
    intro: boolean;
    steps: TourStep[];
    index: number;
    onBack: () => void;
    onNext: () => void;
    onSkip: () => void;
    onMissing: () => void;
}) {
    const [shown, setShown] = useState<{ index: number; box: Box | null; viaMenu: boolean } | null>(null);
    const [busy, setBusy] = useState(true);
    const elementRef = useRef<HTMLElement | null>(null);
    const missingRef = useRef(onMissing);
    missingRef.current = onMissing;
    const reduced = useMemo(prefersReducedMotion, []);

    // Find the step's part of the page (it may still be loading), bring it into view, then show the step.
    useEffect(() => {
        const step = steps[index];
        let cancelled = false;
        setBusy(true);
        elementRef.current = null;

        const show = (el: HTMLElement | null, viaMenu = false) => {
            if (cancelled) return;
            elementRef.current = el;
            setShown({ index, box: el ? boxOf(el) : null, viaMenu });
            setBusy(false);
        };

        if (!step.target) {
            show(null);
            return () => {
                cancelled = true;
            };
        }

        const startedAt = Date.now();
        const look = async () => {
            if (cancelled) return;
            const main = findVisible(step.target);
            const el = main ?? findVisible(step.mobileTarget);
            if (!el) {
                if (Date.now() - startedAt < 3000) return void window.setTimeout(look, 100);
                if (step.optional) return missingRef.current();
                return show(null);
            }
            const r = el.getBoundingClientRect();
            const top = stickyTop(el) + PAD + 8;
            // On phones the card sits at the bottom, so the part goes near the top; elsewhere it is centred.
            const room = isNarrow() ? window.innerHeight * 0.5 : window.innerHeight;
            if (r.top < top || r.bottom > room - 16 || r.height > room - top) {
                el.style.scrollMarginTop = `${top}px`;
                el.scrollIntoView({ block: isNarrow() || r.height > (room - top) * 0.7 ? 'start' : 'center', behavior: reduced ? 'auto' : 'smooth' });
                await settled(el, () => cancelled);
            }
            show(el, !main);
        };
        look();

        return () => {
            cancelled = true;
        };
    }, [index, steps, reduced]);

    // Follow the highlighted part when the page scrolls, resizes or the part changes size.
    useEffect(() => {
        const el = elementRef.current;
        if (!el || busy) return;
        const update = () => setShown((s) => (s && el.isConnected ? { ...s, box: boxOf(el) } : s));
        const observer = new ResizeObserver(update);
        observer.observe(el);
        window.addEventListener('resize', update);
        window.addEventListener('scroll', update, true);
        return () => {
            observer.disconnect();
            window.removeEventListener('resize', update);
            window.removeEventListener('scroll', update, true);
        };
    }, [busy, shown?.index]);

    // Keyboard: → next, ← back, Esc closes. Ignored while the next step is still being found.
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') onSkip();
            else if (busy) return;
            else if (e.key === 'ArrowRight') onNext();
            else if (e.key === 'ArrowLeft' && index > 0) onBack();
            else return;
            e.preventDefault();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [busy, index, onBack, onNext, onSkip]);

    // Keep the page from scrolling under a centred card (the welcome), and restore it afterwards.
    useEffect(() => {
        const overflow = document.documentElement.style.overflow;
        if (shown && !shown.box) document.documentElement.style.overflow = 'hidden';
        return () => {
            document.documentElement.style.overflow = overflow;
        };
    }, [shown]);

    if (!shown) {
        // Waiting for the first step: a quiet dim, no card yet.
        return createPortal(<div className="animate-in fade-in-0 fixed inset-0 z-[100] bg-slate-950/40 duration-300" aria-hidden />, document.body);
    }

    const step = steps[shown.index];
    const box = shown.box;
    const viewportCentre = { top: window.innerHeight / 2, left: window.innerWidth / 2, width: 0, height: 0 };
    const hole = box ?? viewportCentre;
    const motion = reduced ? '' : 'transition-[top,left,width,height,border-radius] duration-300 ease-out';

    return createPortal(
        <div className="fixed inset-0 z-[100]" data-walkthrough>
            {/* Clicks outside the card do nothing, so a stray tap cannot lose the tour or press something behind it. */}
            <div className="fixed inset-0" aria-hidden onClick={(e) => e.stopPropagation()} />
            <div
                aria-hidden
                className={cn('pointer-events-none fixed', motion, box && 'ring-primary/80 ring-2 ring-offset-2 ring-offset-transparent')}
                style={{
                    ...hole,
                    borderRadius: box ? 12 : 9999,
                    boxShadow: '0 0 0 200vmax rgb(15 23 42 / 0.62)',
                }}
            />
            <TourCard
                box={box}
                reduced={reduced}
                tourTitle={tourTitle}
                step={step}
                index={shown.index}
                total={steps.length}
                intro={intro && shown.index === 0}
                viaMenu={shown.viaMenu}
                busy={busy}
                onBack={onBack}
                onNext={onNext}
                onSkip={onSkip}
            />
        </div>,
        document.body,
    );
}

function TourCard({
    box,
    reduced,
    tourTitle,
    step,
    index,
    total,
    intro,
    viaMenu,
    busy,
    onBack,
    onNext,
    onSkip,
}: {
    box: Box | null;
    reduced: boolean;
    tourTitle: string;
    step: TourStep;
    index: number;
    total: number;
    intro: boolean;
    /** The menu is folded away on this screen, so its button is highlighted instead. */
    viaMenu: boolean;
    busy: boolean;
    onBack: () => void;
    onNext: () => void;
    onSkip: () => void;
}) {
    const cardRef = useRef<HTMLDivElement>(null);
    const primaryRef = useRef<HTMLButtonElement>(null);
    const [place, setPlace] = useState<{ style: React.CSSProperties; arrow: 'top' | 'bottom' | 'left' | 'right' | null }>({ style: {}, arrow: null });
    const [narrow, setNarrow] = useState(isNarrow);
    const last = index === total - 1;

    useEffect(() => {
        const onResize = () => setNarrow(isNarrow());
        window.addEventListener('resize', onResize);
        return () => window.removeEventListener('resize', onResize);
    }, []);

    // Beside the highlighted part, on the side with the most room; centred when there is none. Phones: bottom sheet.
    useLayoutEffect(() => {
        const card = cardRef.current;
        if (!card || narrow) return;
        if (!box) return setPlace({ style: { top: '50%', left: '50%', transform: 'translate(-50%, -50%)' }, arrow: null });

        const gap = 14;
        const margin = 16;
        const w = card.offsetWidth;
        const h = card.offsetHeight;
        const vw = window.innerWidth;
        const vh = window.innerHeight;
        const clampX = (x: number) => Math.min(Math.max(margin, x), vw - w - margin);
        const clampY = (y: number) => Math.min(Math.max(margin, y), vh - h - margin);
        const centreX = clampX(box.left + box.width / 2 - w / 2);
        const centreY = clampY(box.top + box.height / 2 - h / 2);

        const options = [
            { fits: box.top + box.height + gap + h <= vh - margin, style: { top: box.top + box.height + gap, left: centreX }, arrow: 'top' as const },
            { fits: box.top - gap - h >= margin, style: { top: box.top - gap - h, left: centreX }, arrow: 'bottom' as const },
            {
                fits: box.left + box.width + gap + w <= vw - margin,
                style: { top: centreY, left: box.left + box.width + gap },
                arrow: 'left' as const,
            },
            { fits: box.left - gap - w >= margin, style: { top: centreY, left: box.left - gap - w }, arrow: 'right' as const },
        ];
        // A tall part (a whole panel) reads better with the card beside it than below it.
        const order = box.height > vh * 0.45 ? [2, 3, 0, 1] : [0, 1, 2, 3];
        const pick = order.map((i) => options[i]).find((o) => o.fits);
        setPlace(pick ? { style: pick.style, arrow: pick.arrow } : { style: { bottom: margin, left: clampX(vw / 2 - w / 2) }, arrow: null });
    }, [box, narrow, index]);

    // Focus the main button on every step, so Enter or Space moves on and screen readers read the new step.
    useEffect(() => {
        if (!busy) primaryRef.current?.focus({ preventScroll: true });
    }, [index, busy]);

    // Keep Tab inside the card while the tour is open.
    const trapFocus = (e: React.KeyboardEvent) => {
        if (e.key !== 'Tab' || !cardRef.current) return;
        const items = [...cardRef.current.querySelectorAll<HTMLElement>('button:not([disabled])')];
        if (items.length === 0) return;
        const first = items[0];
        const lastItem = items[items.length - 1];
        if (e.shiftKey && document.activeElement === first) {
            e.preventDefault();
            lastItem.focus();
        } else if (!e.shiftKey && document.activeElement === lastItem) {
            e.preventDefault();
            first.focus();
        }
    };

    const glide = reduced || narrow ? '' : 'transition-[top,left,transform] duration-300 ease-out';
    const progress = ((index + 1) / total) * 100;

    return (
        <div
            ref={cardRef}
            role="dialog"
            aria-modal="true"
            aria-labelledby="tour-step-title"
            aria-describedby="tour-step-body"
            onKeyDown={trapFocus}
            className={cn(
                'bg-popover text-popover-foreground fixed z-[101] overflow-visible rounded-2xl border shadow-2xl',
                narrow ? 'inset-x-3 bottom-3 pb-[env(safe-area-inset-bottom)]' : 'w-[22rem]',
                glide,
            )}
            style={narrow ? undefined : place.style}
        >
            {!narrow && place.arrow && <Arrow side={place.arrow} />}

            {/* The content fades in on every step; the frame itself glides to its new place. */}
            <div key={index} className={cn('p-5', !reduced && 'animate-in fade-in-0 slide-in-from-bottom-1 duration-300')}>
                <div className="mb-3 flex items-center justify-between gap-3">
                    <p className="text-primary flex items-center gap-1.5 text-xs font-semibold tracking-wide uppercase">
                        <Compass className="size-3.5" aria-hidden />
                        {tourTitle}
                    </p>
                    <button
                        type="button"
                        onClick={onSkip}
                        className="text-muted-foreground hover:text-foreground hover:bg-muted -m-1.5 rounded-md p-1.5 transition-colors"
                        aria-label="Close the walkthrough"
                    >
                        <X className="size-4" />
                    </button>
                </div>
                <h2 id="tour-step-title" className="text-base leading-snug font-semibold">
                    {step.title}
                </h2>
                <p id="tour-step-body" className="text-muted-foreground mt-1.5 text-sm leading-relaxed">
                    {step.body}
                    {viaMenu && ' Tap the menu button to open it.'}
                </p>
            </div>

            <div className="flex items-center justify-between gap-3 px-5 pb-5">
                {intro ? (
                    <>
                        <Button variant="ghost" size="sm" onClick={onSkip}>
                            Not now
                        </Button>
                        <Button ref={primaryRef} size="sm" onClick={onNext} disabled={busy}>
                            Start the tour
                        </Button>
                    </>
                ) : (
                    <>
                        <div className="flex min-w-0 flex-1 items-center gap-2" aria-hidden>
                            <div className="bg-muted h-1 w-full max-w-24 overflow-hidden rounded-full">
                                <div
                                    className={cn('bg-primary h-full rounded-full', !reduced && 'transition-[width] duration-300')}
                                    style={{ width: `${progress}%` }}
                                />
                            </div>
                            <span className="text-muted-foreground text-xs tabular-nums">
                                {index + 1}/{total}
                            </span>
                        </div>
                        <span className="sr-only" aria-live="polite">
                            Step {index + 1} of {total}
                        </span>
                        <div className="flex shrink-0 gap-2">
                            {index > 0 && (
                                <Button variant="ghost" size="sm" onClick={onBack} disabled={busy}>
                                    Back
                                </Button>
                            )}
                            <Button ref={primaryRef} size="sm" onClick={onNext} disabled={busy}>
                                {last ? 'Done' : 'Next'}
                            </Button>
                        </div>
                    </>
                )}
            </div>
        </div>
    );
}

/** The little pointer from the card to the highlighted part. */
function Arrow({ side }: { side: 'top' | 'bottom' | 'left' | 'right' }) {
    return (
        <span
            aria-hidden
            className={cn(
                'bg-popover absolute size-3 rotate-45 border',
                side === 'top' && '-top-1.5 left-1/2 -translate-x-1/2 border-r-0 border-b-0',
                side === 'bottom' && '-bottom-1.5 left-1/2 -translate-x-1/2 border-t-0 border-l-0',
                side === 'left' && 'top-1/2 -left-1.5 -translate-y-1/2 border-t-0 border-r-0',
                side === 'right' && 'top-1/2 -right-1.5 -translate-y-1/2 border-b-0 border-l-0',
            )}
        />
    );
}
