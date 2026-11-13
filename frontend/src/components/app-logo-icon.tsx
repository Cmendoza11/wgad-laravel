import { cn } from '@/lib/utils';
import { ShieldCheck } from 'lucide-react';

/** The WGAD brand mark: a shield with a check on the GAD violet gradient. */
export default function AppLogoIcon({ className }: { className?: string }) {
    return (
        <span
            aria-hidden
            className={cn(
                'flex aspect-square shrink-0 items-center justify-center rounded-lg bg-gradient-to-br from-violet-500 via-violet-600 to-indigo-700 text-white shadow-sm ring-1 ring-white/15 ring-inset',
                className,
            )}
        >
            <ShieldCheck className="size-[58%]" strokeWidth={2.25} />
        </span>
    );
}
