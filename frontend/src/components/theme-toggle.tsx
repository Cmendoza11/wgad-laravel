import { Button } from '@/components/ui/button';
import { useAppearance } from '@/hooks/use-appearance';
import { switchThemeWithReveal } from '@/lib/theme-transition';
import { cn } from '@/lib/utils';
import { Moon, Sun } from 'lucide-react';
import { type MouseEvent, useEffect, useState } from 'react';

/** Whether the page is dark right now (an explicit choice, or "system" on a dark device). */
function useIsDark(): boolean {
    const [isDark, setIsDark] = useState(() => document.documentElement.classList.contains('dark'));

    useEffect(() => {
        const observer = new MutationObserver(() => setIsDark(document.documentElement.classList.contains('dark')));
        observer.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
        return () => observer.disconnect();
    }, []);

    return isDark;
}

/**
 * Light/dark switch. The new theme spreads from the button in a growing circle; the icon spins between the sun
 * and the moon. "System" can still be chosen under Settings → Appearance.
 */
export default function ThemeToggle({ className }: { className?: string }) {
    const { updateAppearance } = useAppearance();
    const isDark = useIsDark();
    const next = isDark ? 'light' : 'dark';

    const toggle = (event: MouseEvent<HTMLButtonElement>) => {
        const box = event.currentTarget.getBoundingClientRect();
        switchThemeWithReveal(() => updateAppearance(next), { x: box.left + box.width / 2, y: box.top + box.height / 2 });
    };

    return (
        <Button
            variant="ghost"
            size="icon"
            onClick={toggle}
            aria-label={`Switch to ${next} mode`}
            title={`Switch to ${next} mode`}
            className={cn('relative size-9 overflow-hidden rounded-full', className)}
        >
            <Sun
                aria-hidden
                data-theme-icon
                className={cn(
                    'absolute size-[1.15rem] transition-all duration-700 ease-[cubic-bezier(0.4,0,0.2,1)]',
                    isDark ? 'scale-100 rotate-0 opacity-100' : 'scale-0 -rotate-90 opacity-0',
                )}
            />
            <Moon
                aria-hidden
                data-theme-icon
                className={cn(
                    'absolute size-[1.15rem] transition-all duration-700 ease-[cubic-bezier(0.4,0,0.2,1)]',
                    isDark ? 'scale-0 rotate-90 opacity-0' : 'scale-100 rotate-0 opacity-100',
                )}
            />
        </Button>
    );
}
