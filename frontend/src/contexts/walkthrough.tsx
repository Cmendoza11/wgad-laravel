import { Button } from '@/components/ui/button';
import { useAuth } from '@/contexts/auth';
import { api } from '@/lib/api';
import { tourForRole, TOURS, type TourId, type TourStep } from '@/lib/tours';
import { cn } from '@/lib/utils';
import { X } from 'lucide-react';
import { createContext, useCallback, useContext, useEffect, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { useLocation, useNavigate } from 'react-router';

interface WalkthroughContextValue {
    /** Start a tour from its first step, on its home page (Settings → Walkthrough). */
    start: (tour: TourId) => void;
    /** Start a tour once: only if the user has not finished or skipped it and tours start by themselves. */
    startOnce: (tour: TourId) => void;
    /** Start a page's tour the next time that page opens (the scoring page needs a proposal to show). */
    startNextTime: (tour: TourId) => void;
    active: TourId | null;
}

const NEXT_KEY = 'wgad:walkthrough:next';

const WalkthroughContext = createContext<WalkthroughContextValue | null>(null);

/** How long to wait for a step's element after moving to its page before showing the step without a highlight. */
const FIND_TIMEOUT_MS = 4000;

/**
 * Guided tours (walkthroughs). A tour is a list of steps (lib/tours.ts); each step can move to a page and highlights
 * one element there with a short explanation. Finished or skipped tours are remembered on the account, so they start
 * by themselves only once; Settings → Walkthrough starts them again.
 */
export function WalkthroughProvider({ children }: { children: ReactNode }) {
    const { user, setUser } = useAuth();
    const navigate = useNavigate();
    const { pathname } = useLocation();
    const [active, setActive] = useState<TourId | null>(null);
    const [index, setIndex] = useState(0);

    const completed = useMemo(() => (user?.walkthrough as { completed?: string[] } | undefined)?.completed ?? [], [user]);
    const autoStart = (user?.walkthrough as { auto_start?: boolean } | undefined)?.auto_start ?? true;

    const start = useCallback(
        (tour: TourId) => {
            const home = TOURS[tour].home;
            if (home && window.location.pathname !== home) navigate(home);
            setIndex(0);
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
        // Remember it right away on screen; the server keeps it for the next sign-in and other devices.
        setUser({ ...user, walkthrough: { completed: [...new Set([...completed, tour])], auto_start: autoStart } });
        api.post(`/walkthrough/${tour}/complete`).catch(() => {});
    }, [active, user, setUser, completed, autoStart]);

    // The role's main tour starts the first time the user lands on their home page.
    useEffect(() => {
        if (!user || user.must_change_password) return;
        const tour = tourForRole(user.role);
        if (pathname === TOURS[tour].home) startOnce(tour);
    }, [user, pathname, startOnce]);

    const steps = active ? TOURS[active].steps : [];
    const step = steps[index];

    // Move to the step's page when it has one.
    useEffect(() => {
        if (step?.route && pathname !== step.route) navigate(step.route);
    }, [step, pathname, navigate]);

    const value = useMemo(() => ({ start, startOnce, startNextTime, active }), [start, startOnce, startNextTime, active]);

    return (
        <WalkthroughContext.Provider value={value}>
            {children}
            {active && step && (
                <TourOverlay
                    key={`${active}-${index}`}
                    tourTitle={TOURS[active].title}
                    step={step}
                    index={index}
                    total={steps.length}
                    waitForPage={Boolean(step.route && pathname !== step.route)}
                    onBack={() => setIndex((i) => Math.max(0, i - 1))}
                    onNext={() => (index + 1 < steps.length ? setIndex(index + 1) : finish())}
                    onSkip={finish}
                    onMissing={() => {
                        // An optional step whose element is not on this account's screen (e.g. main-scorer tools).
                        if (step.optional) setIndex((i) => (i + 1 < steps.length ? i + 1 : i));
                    }}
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

/** The first visible element matching the step's target. */
function findTarget(selector: string): HTMLElement | null {
    for (const el of document.querySelectorAll<HTMLElement>(selector)) {
        const rect = el.getBoundingClientRect();
        if (rect.width > 0 && rect.height > 0 && getComputedStyle(el).visibility !== 'hidden') return el;
    }
    return null;
}

type Box = { top: number; left: number; width: number; height: number };

function TourOverlay({
    tourTitle,
    step,
    index,
    total,
    waitForPage,
    onBack,
    onNext,
    onSkip,
    onMissing,
}: {
    tourTitle: string;
    step: TourStep;
    index: number;
    total: number;
    waitForPage: boolean;
    onBack: () => void;
    onNext: () => void;
    onSkip: () => void;
    onMissing: () => void;
}) {
    const [box, setBox] = useState<Box | null>(null);
    const [searching, setSearching] = useState(Boolean(step.target));
    const cardRef = useRef<HTMLDivElement>(null);
    const missingRef = useRef(onMissing);
    missingRef.current = onMissing;
    const last = index === total - 1;

    // Find the element (it may still be loading), bring it into view, and follow it on scroll and resize.
    useEffect(() => {
        if (!step.target || waitForPage) return;
        // The sidebar is folded away on phones: explain the menu item without a highlight instead of waiting for it.
        if (step.target.includes('data-sidebar') && window.innerWidth < 768) {
            setSearching(false);
            return;
        }
        let element: HTMLElement | null = null;
        const startedAt = Date.now();
        const measure = () => {
            if (!element) return;
            const r = element.getBoundingClientRect();
            setBox({ top: r.top, left: r.left, width: r.width, height: r.height });
        };
        const look = window.setInterval(() => {
            element = findTarget(step.target!);
            if (element) {
                window.clearInterval(look);
                element.scrollIntoView({ block: 'center', inline: 'nearest' });
                window.setTimeout(() => {
                    measure();
                    setSearching(false);
                }, 250);
            } else if (Date.now() - startedAt > FIND_TIMEOUT_MS) {
                window.clearInterval(look);
                setSearching(false);
                missingRef.current();
            }
        }, 150);
        // Plain timers rather than animation frames: frames pause in background tabs.
        const follow = window.setInterval(measure, 300);
        window.addEventListener('resize', measure);
        window.addEventListener('scroll', measure, true);
        return () => {
            window.clearInterval(look);
            window.clearInterval(follow);
            window.removeEventListener('resize', measure);
            window.removeEventListener('scroll', measure, true);
        };
    }, [step.target, waitForPage]);

    // Keyboard: → / Enter next, ← back, Esc skip. Focus the card so screen readers announce the step.
    useEffect(() => {
        cardRef.current?.focus();
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') onSkip();
            else if (e.key === 'ArrowRight' || e.key === 'Enter') onNext();
            else if (e.key === 'ArrowLeft' && index > 0) onBack();
            else return;
            e.preventDefault();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [index, onBack, onNext, onSkip]);

    const pad = 6;
    const highlight =
        box && !searching ? { top: box.top - pad, left: box.left - pad, width: box.width + pad * 2, height: box.height + pad * 2 } : null;

    return createPortal(
        <div className="fixed inset-0 z-[100]" role="presentation">
            {/* The dimmed page with a hole over the highlighted element; clicks outside the card are caught here. */}
            {highlight ? (
                <div
                    aria-hidden
                    className="ring-primary pointer-events-none fixed rounded-lg ring-2 transition-all duration-200"
                    style={{ ...highlight, boxShadow: '0 0 0 9999px rgb(0 0 0 / 0.55)' }}
                />
            ) : (
                <div aria-hidden className="fixed inset-0 bg-black/55" />
            )}
            <div className="fixed inset-0" onClick={(e) => e.stopPropagation()} />

            <TourCard
                ref={cardRef}
                highlight={highlight}
                tourTitle={tourTitle}
                step={step}
                index={index}
                total={total}
                last={last}
                searching={searching && !waitForPage}
                onBack={onBack}
                onNext={onNext}
                onSkip={onSkip}
            />
        </div>,
        document.body,
    );
}

function TourCard({
    ref,
    highlight,
    tourTitle,
    step,
    index,
    total,
    last,
    searching,
    onBack,
    onNext,
    onSkip,
}: {
    ref: React.RefObject<HTMLDivElement | null>;
    highlight: Box | null;
    tourTitle: string;
    step: TourStep;
    index: number;
    total: number;
    last: boolean;
    searching: boolean;
    onBack: () => void;
    onNext: () => void;
    onSkip: () => void;
}) {
    const [position, setPosition] = useState<React.CSSProperties>({});
    const narrow = typeof window !== 'undefined' && window.innerWidth < 640;

    // Beside the highlighted element when there is room: below it, else above it, else centred. Phones: bottom sheet.
    useLayoutEffect(() => {
        const card = ref.current;
        if (!card || narrow) return setPosition({});
        if (!highlight) return setPosition({ top: '50%', left: '50%', transform: 'translate(-50%, -50%)' });
        const gap = 14;
        const width = card.offsetWidth;
        const height = card.offsetHeight;
        const left = Math.min(Math.max(16, highlight.left + highlight.width / 2 - width / 2), window.innerWidth - width - 16);
        const below = highlight.top + highlight.height + gap;
        const above = highlight.top - gap - height;
        const beside = highlight.left + highlight.width + gap;
        if (below + height <= window.innerHeight - 16) setPosition({ top: below, left });
        else if (above >= 16) setPosition({ top: above, left });
        else if (beside + width <= window.innerWidth - 16)
            setPosition({ top: Math.max(16, Math.min(highlight.top, window.innerHeight - height - 16)), left: beside });
        else setPosition({ top: '50%', left: '50%', transform: 'translate(-50%, -50%)' });
    }, [highlight, narrow, ref, step]);

    return (
        <div
            ref={ref}
            role="dialog"
            aria-modal="true"
            aria-labelledby="tour-step-title"
            aria-describedby="tour-step-body"
            tabIndex={-1}
            className={cn(
                'bg-popover text-popover-foreground fixed z-[101] w-[min(24rem,calc(100vw-2rem))] rounded-xl border p-5 shadow-2xl outline-none',
                narrow && 'right-4 bottom-4 left-4 w-auto',
            )}
            style={narrow ? undefined : position}
        >
            <div className="mb-2 flex items-start justify-between gap-3">
                <p className="text-primary text-xs font-semibold tracking-wide uppercase">
                    {tourTitle} · {index + 1} of {total}
                </p>
                <button
                    type="button"
                    onClick={onSkip}
                    className="text-muted-foreground hover:text-foreground -m-1 rounded p-1"
                    aria-label="Close the walkthrough"
                >
                    <X className="size-4" />
                </button>
            </div>
            <h2 id="tour-step-title" className="text-base font-semibold">
                {step.title}
            </h2>
            <p id="tour-step-body" className="text-muted-foreground mt-1.5 text-sm leading-relaxed">
                {searching ? 'Opening…' : step.body}
            </p>

            <div className="mt-4 flex items-center gap-1.5" aria-hidden>
                {Array.from({ length: total }, (_, i) => (
                    <span
                        key={i}
                        className={cn(
                            'h-1.5 rounded-full transition-all',
                            i === index ? 'bg-primary w-5' : i < index ? 'bg-primary/50 w-1.5' : 'bg-border w-1.5',
                        )}
                    />
                ))}
            </div>

            <div className="mt-4 flex items-center justify-between gap-2">
                <Button variant="ghost" size="sm" onClick={onSkip}>
                    Skip tour
                </Button>
                <div className="flex gap-2">
                    {index > 0 && (
                        <Button variant="outline" size="sm" onClick={onBack}>
                            Back
                        </Button>
                    )}
                    <Button size="sm" onClick={onNext}>
                        {last ? 'Finish' : 'Next'}
                    </Button>
                </div>
            </div>
        </div>
    );
}
