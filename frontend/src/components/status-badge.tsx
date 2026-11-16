import { ratingLabels, stageLabels, statusLabels } from '@/lib/gad';
import { cn } from '@/lib/utils';
import { type GadRating, type ProposalStage, type ProposalStatus } from '@/types';
import { CheckCircle2, CircleDashed, Clock, ListChecks, LoaderCircle, ThumbsUp, XCircle } from 'lucide-react';

const statusStyles: Record<ProposalStatus, { className: string; icon: typeof Clock }> = {
    pending: { className: 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200', icon: Clock },
    now_grading: {
        className: 'border-blue-200 bg-blue-50 text-blue-800 dark:border-blue-900 dark:bg-blue-950 dark:text-blue-200',
        icon: LoaderCircle,
    },
    finished: {
        className: 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200',
        icon: CheckCircle2,
    },
    rejected: { className: 'border-red-200 bg-red-50 text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200', icon: XCircle },
};

const stageStyles: Record<ProposalStage, { className: string; icon: typeof Clock }> = {
    pending: statusStyles.pending,
    accepted: { className: 'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-900 dark:bg-sky-950 dark:text-sky-200', icon: ThumbsUp },
    now_scoring: statusStyles.now_grading,
    scored: {
        className: 'border-violet-200 bg-violet-50 text-violet-800 dark:border-violet-900 dark:bg-violet-950 dark:text-violet-200',
        icon: ListChecks,
    },
    finished: statusStyles.finished,
    rejected: statusStyles.rejected,
};

/**
 * The review stage of a proposal: pending, accepted, now scoring, scored, finished or rejected.
 */
export function StageBadge({ stage }: { stage: ProposalStage }) {
    const { className, icon: Icon } = stageStyles[stage];
    return (
        <span className={cn('inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-medium whitespace-nowrap', className)}>
            <Icon className="size-3.5" aria-hidden />
            {stageLabels[stage]}
        </span>
    );
}

export function StatusBadge({ status }: { status: ProposalStatus }) {
    const { className, icon: Icon } = statusStyles[status];
    return (
        <span className={cn('inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-medium whitespace-nowrap', className)}>
            <Icon className="size-3.5" aria-hidden />
            {statusLabels[status]}
        </span>
    );
}

const ratingStyles: Record<GadRating, string> = {
    invisible: 'border-red-200 bg-red-50 text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200',
    conditional_pass: 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-200',
    gender_sensitive: 'border-blue-200 bg-blue-50 text-blue-800 dark:border-blue-900 dark:bg-blue-950 dark:text-blue-200',
    gender_responsive: 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200',
};

export function RatingBadge({ rating }: { rating: GadRating | null }) {
    if (!rating) {
        return (
            <span className="text-muted-foreground inline-flex items-center gap-1 text-xs">
                <CircleDashed className="size-3.5" aria-hidden />
                Not rated
            </span>
        );
    }
    return (
        <span className={cn('inline-flex rounded-full border px-2.5 py-0.5 text-xs font-medium whitespace-nowrap', ratingStyles[rating])}>
            {ratingLabels[rating]}
        </span>
    );
}
