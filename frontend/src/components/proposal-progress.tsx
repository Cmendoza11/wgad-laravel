import { formatDate } from '@/lib/gad';
import { cn } from '@/lib/utils';
import { type ProgressStep } from '@/types';
import { Check, X } from 'lucide-react';

/**
 * Where a proposal is in the review: Submitted → Received by a GAD scorer → Accepted → Scoring → Results returned.
 * The steps come from the server (App\Services\Gad\ProposalProgress), so the proponent and the admin see the same.
 *
 * Full: a stepper, horizontal from tablet width up and vertical on phones.
 * Compact: a five-part bar with the current step in words, for table rows.
 */
export function ProposalProgress({ steps, compact = false, className }: { steps: ProgressStep[]; compact?: boolean; className?: string }) {
    if (compact) return <CompactProgress steps={steps} className={className} />;

    return (
        <ol aria-label="Proposal progress" className={cn('grid grid-cols-1 gap-0 sm:grid-cols-5 sm:gap-2', className)}>
            {steps.map((step, i) => (
                <li
                    key={step.key}
                    aria-current={step.state === 'current' ? 'step' : undefined}
                    className="relative flex gap-3 pb-4 last:pb-0 sm:flex-col sm:items-center sm:gap-2 sm:pb-0 sm:text-center"
                >
                    {/* The line to the next step: below the dot on phones, to the right of it on wider screens. */}
                    {i < steps.length - 1 && (
                        <span
                            aria-hidden
                            className={cn(
                                'absolute top-7 bottom-0 left-[13px] w-0.5 sm:top-[13px] sm:right-[calc(-50%+18px)] sm:bottom-auto sm:left-[calc(50%+18px)] sm:h-0.5 sm:w-auto',
                                step.state === 'done' ? 'bg-emerald-500' : 'bg-border',
                            )}
                        />
                    )}
                    <StepDot state={step.state} number={i + 1} />
                    <div className="min-w-0 pt-0.5 sm:pt-0">
                        <p
                            className={cn(
                                'text-sm leading-tight font-medium',
                                step.state === 'upcoming' && 'text-muted-foreground',
                                step.state === 'failed' && 'text-red-700 dark:text-red-400',
                            )}
                        >
                            {step.label}
                            <span className="sr-only">{` (${STATE_LABEL[step.state]})`}</span>
                        </p>
                        {step.detail && <p className="text-muted-foreground mt-0.5 text-xs break-words">{step.detail}</p>}
                        {step.at && <p className="text-muted-foreground mt-0.5 text-xs tabular-nums">{formatDate(step.at, true)}</p>}
                    </div>
                </li>
            ))}
        </ol>
    );
}

const STATE_LABEL: Record<ProgressStep['state'], string> = { done: 'done', current: 'in progress', upcoming: 'not yet', failed: 'not accepted' };

function StepDot({ state, number }: { state: ProgressStep['state']; number: number }) {
    return (
        <span
            aria-hidden
            className={cn(
                'relative z-10 flex size-7 shrink-0 items-center justify-center rounded-full border-2 text-xs font-semibold',
                state === 'done' && 'border-emerald-500 bg-emerald-500 text-white',
                state === 'current' && 'border-primary bg-background text-primary ring-primary/20 ring-4',
                state === 'upcoming' && 'border-border bg-background text-muted-foreground',
                state === 'failed' && 'border-red-500 bg-red-500 text-white',
            )}
        >
            {state === 'done' ? <Check className="size-4" /> : state === 'failed' ? <X className="size-4" /> : number}
        </span>
    );
}

function CompactProgress({ steps, className }: { steps: ProgressStep[]; className?: string }) {
    const active =
        steps.find((s) => s.state === 'failed') ?? steps.find((s) => s.state === 'current') ?? [...steps].reverse().find((s) => s.state === 'done');
    const finished = steps.every((s) => s.state === 'done');

    return (
        <div className={cn('min-w-36', className)} title={steps.map((s) => `${s.label}: ${STATE_LABEL[s.state]}`).join('\n')}>
            <div className="flex gap-1" aria-hidden>
                {steps.map((s) => (
                    <span
                        key={s.key}
                        className={cn(
                            'h-1.5 flex-1 rounded-full',
                            s.state === 'done' && 'bg-emerald-500',
                            s.state === 'current' && 'bg-primary',
                            s.state === 'upcoming' && 'bg-border',
                            s.state === 'failed' && 'bg-red-500',
                        )}
                    />
                ))}
            </div>
            {active && (
                <p className={cn('mt-1 text-xs', active.state === 'failed' ? 'text-red-700 dark:text-red-400' : 'text-muted-foreground')}>
                    {finished ? (
                        <span className="text-foreground font-medium">Returned</span>
                    ) : active.state === 'current' && active.detail?.startsWith('Waiting') ? (
                        // "Waiting for the scorer to accept" says it all; "Accepted for scoring · Waiting…" reads as done.
                        <span className="text-foreground font-medium">{active.detail}</span>
                    ) : (
                        <>
                            <span className="text-foreground font-medium">{active.label}</span>
                            {active.detail && ` · ${active.detail}`}
                        </>
                    )}
                </p>
            )}
        </div>
    );
}
