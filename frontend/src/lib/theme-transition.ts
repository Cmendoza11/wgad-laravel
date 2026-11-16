/** Gentle start, even middle, soft landing: the circle visibly grows across the screen and glides to a stop. */
export const THEME_EASING = 'cubic-bezier(0.4, 0, 0.2, 1)';

/**
 * Switch light/dark with a circle that grows from the point the user clicked until it covers the screen
 * (the View Transitions API: the browser snapshots the old page and reveals the new one through a clip-path).
 *
 * For a smooth reveal, every CSS transition on the page is paused while the circle grows (html.theme-switching
 * in app.css): otherwise buttons and inputs fade their own colours inside the circle and it flickers.
 * The circle always plays; with "reduce motion" on (Windows: Animation effects off) it is a little quicker.
 * Browsers without the API get an instant switch.
 */
export function switchThemeWithReveal(apply: () => void, origin: { x: number; y: number }): void {
    const root = document.documentElement;

    if (!document.startViewTransition) {
        apply();
        return;
    }

    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    // The radius that reaches the farthest corner from the click.
    const radius = Math.hypot(Math.max(origin.x, window.innerWidth - origin.x), Math.max(origin.y, window.innerHeight - origin.y));

    root.classList.add('theme-switching');
    const transition = document.startViewTransition(apply);

    transition.ready
        .then(() => {
            root.animate(
                {
                    clipPath: [`circle(0px at ${origin.x}px ${origin.y}px)`, `circle(${radius}px at ${origin.x}px ${origin.y}px)`],
                },
                {
                    duration: reduceMotion ? 650 : 900,
                    easing: THEME_EASING,
                    fill: 'both',
                    pseudoElement: '::view-transition-new(root)',
                },
            );
        })
        // The switch itself already happened; only the animation could not start.
        .catch(() => undefined);

    transition.finished.finally(() => root.classList.remove('theme-switching'));
}
