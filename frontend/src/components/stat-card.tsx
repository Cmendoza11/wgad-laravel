import { Card } from '@/components/ui/card';
import { cn } from '@/lib/utils';
import { ArrowUpRight, type LucideIcon } from 'lucide-react';
import { type ReactNode } from 'react';
import { Link } from 'react-router';

const tones = {
    violet: 'bg-violet-500/10 text-violet-600 ring-violet-500/20 dark:text-violet-300',
    blue: 'bg-blue-500/10 text-blue-600 ring-blue-500/20 dark:text-blue-300',
    amber: 'bg-amber-500/10 text-amber-600 ring-amber-500/20 dark:text-amber-300',
    emerald: 'bg-emerald-500/10 text-emerald-600 ring-emerald-500/20 dark:text-emerald-300',
    sky: 'bg-sky-500/10 text-sky-600 ring-sky-500/20 dark:text-sky-300',
    rose: 'bg-rose-500/10 text-rose-600 ring-rose-500/20 dark:text-rose-300',
    slate: 'bg-slate-500/10 text-slate-600 ring-slate-500/20 dark:text-slate-300',
} as const;

export type StatTone = keyof typeof tones;

/** A key figure with an icon. With `href` the whole card links to the matching list. */
export function StatCard({
    label,
    value,
    icon: Icon,
    tone = 'violet',
    hint,
    href,
}: {
    label: string;
    value: ReactNode;
    icon: LucideIcon;
    tone?: StatTone;
    hint?: ReactNode;
    href?: string | null;
}) {
    const body = (
        <Card
            className={cn(
                'group relative h-full gap-0 p-3.5 sm:p-5',
                href && 'hover:border-primary/40 transition-[border-color,box-shadow] hover:shadow-md',
            )}
        >
            <div className="flex items-start justify-between gap-3">
                <p className="text-muted-foreground text-xs leading-snug font-medium sm:text-sm">{label}</p>
                <span className={cn('flex size-8 shrink-0 items-center justify-center rounded-lg ring-1 ring-inset sm:size-9', tones[tone])}>
                    <Icon className="size-4 sm:size-[18px]" aria-hidden />
                </span>
            </div>
            <p className="mt-2 text-xl font-semibold tracking-tight break-words tabular-nums sm:text-2xl">{value}</p>
            {(hint || href) && (
                <p className="text-muted-foreground mt-1 flex items-center gap-1 text-xs">
                    {hint}
                    {href && (
                        <ArrowUpRight className="group-hover:text-primary ml-auto size-4 transition-transform group-hover:translate-x-0.5 group-hover:-translate-y-0.5" />
                    )}
                </p>
            )}
        </Card>
    );

    return href ? (
        <Link to={href} className="focus-visible:ring-ring rounded-xl focus-visible:ring-2 focus-visible:outline-none">
            {body}
        </Link>
    ) : (
        body
    );
}
