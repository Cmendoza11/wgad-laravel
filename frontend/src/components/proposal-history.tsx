import { PageState } from '@/components/page-state';
import { useApi } from '@/hooks/use-api';
import { formatDate } from '@/lib/gad';
import { cn } from '@/lib/utils';
import {
    ArchiveX,
    Bot,
    CheckCircle2,
    FilePen,
    FileUp,
    History,
    type LucideIcon,
    PenLine,
    RotateCcw,
    Send,
    Undo2,
    UserRound,
    XCircle,
} from 'lucide-react';
import { useState } from 'react';

export interface HistoryEvent {
    id: number;
    action: string;
    title: string;
    details: string | null;
    at: string;
    by: { name: string; role: string | null } | null;
}

/** Icon and colour of each kind of step; anything else uses the plain history icon. */
const looks: Record<string, { icon: LucideIcon; tone: string }> = {
    proposal_submitted: { icon: FileUp, tone: 'bg-primary/10 text-primary' },
    proposal_revised: { icon: FilePen, tone: 'bg-primary/10 text-primary' },
    proposal_replaced: { icon: FilePen, tone: 'bg-primary/10 text-primary' },
    scorer_assigned: { icon: UserRound, tone: 'bg-sky-100 text-sky-700 dark:bg-sky-950 dark:text-sky-300' },
    proposal_transferred: { icon: UserRound, tone: 'bg-sky-100 text-sky-700 dark:bg-sky-950 dark:text-sky-300' },
    proposal_accepted: { icon: CheckCircle2, tone: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' },
    proposal_rejected: { icon: XCircle, tone: 'bg-red-100 text-red-700 dark:bg-red-950 dark:text-red-300' },
    ai_scoring_started: { icon: Bot, tone: 'bg-blue-100 text-blue-700 dark:bg-blue-950 dark:text-blue-300' },
    ai_scoring_finished: { icon: Bot, tone: 'bg-blue-100 text-blue-700 dark:bg-blue-950 dark:text-blue-300' },
    ai_scoring_failed: { icon: Bot, tone: 'bg-red-100 text-red-700 dark:bg-red-950 dark:text-red-300' },
    score_changed: { icon: PenLine, tone: 'bg-violet-100 text-violet-700 dark:bg-violet-950 dark:text-violet-300' },
    proposal_submitted_to_main: { icon: Send, tone: 'bg-sky-100 text-sky-700 dark:bg-sky-950 dark:text-sky-300' },
    proposal_returned: { icon: Send, tone: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300' },
    proposal_rescore_started: { icon: RotateCcw, tone: 'bg-amber-100 text-amber-700 dark:bg-amber-950 dark:text-amber-300' },
    proposal_withdrawn: { icon: Undo2, tone: 'bg-muted text-muted-foreground' },
    proposal_deleted: { icon: ArchiveX, tone: 'bg-muted text-muted-foreground' },
    proposal_archived: { icon: ArchiveX, tone: 'bg-muted text-muted-foreground' },
};

const roleLabels: Record<string, string> = { admin: 'Administrator', scorer: 'GAD scorer', sender: 'Proponent' };

function dayOf(iso: string): string {
    return new Date(iso).toLocaleDateString(undefined, { weekday: 'short', year: 'numeric', month: 'short', day: 'numeric' });
}

function timeOf(iso: string): string {
    return new Date(iso).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
}

/**
 * The history of one proposal, newest first and grouped by day: who did what and when. The server decides what
 * each viewer sees (the proponent: the steps of their proposal; the GAD office: also assignments, AI runs and every
 * score change). `version` reloads it after a change on the page.
 */
export function ProposalHistory({ proposalId, version, className }: { proposalId: number; version?: string | number; className?: string }) {
    const { data, error, reload } = useApi<{ events: HistoryEvent[] }>(
        `/proposals/${proposalId}/history${version !== undefined ? `?v=${encodeURIComponent(String(version))}` : ''}`,
    );
    const [withScores, setWithScores] = useState(true);

    if (!data) return <PageState error={error} onRetry={() => reload()} />;

    const scoreChanges = data.events.filter((e) => e.action === 'score_changed').length;
    const events = withScores ? data.events : data.events.filter((e) => e.action !== 'score_changed');

    if (data.events.length === 0) {
        return (
            <div className={cn('text-muted-foreground flex flex-col items-center gap-2 py-10 text-center text-sm', className)}>
                <History className="size-6" />
                No history yet.
            </div>
        );
    }

    const days: { day: string; events: HistoryEvent[] }[] = [];
    for (const event of events) {
        const day = dayOf(event.at);
        const last = days[days.length - 1];
        if (last?.day === day) last.events.push(event);
        else days.push({ day, events: [event] });
    }

    return (
        <div className={cn('space-y-4', className)}>
            {scoreChanges > 0 && (
                <div className="flex items-center gap-1 text-xs" role="group" aria-label="What to show">
                    {[
                        { value: true, label: `All activity (${data.events.length})` },
                        { value: false, label: 'Hide score changes' },
                    ].map((option) => (
                        <button
                            key={option.label}
                            type="button"
                            aria-pressed={withScores === option.value}
                            onClick={() => setWithScores(option.value)}
                            className={cn(
                                'rounded-full border px-2.5 py-1 font-medium transition-colors',
                                withScores === option.value ? 'border-primary bg-primary/10 text-primary' : 'text-muted-foreground hover:bg-muted',
                            )}
                        >
                            {option.label}
                        </button>
                    ))}
                </div>
            )}

            {days.map(({ day, events: dayEvents }) => (
                <section key={day}>
                    <h4 className="text-muted-foreground mb-2 text-xs font-semibold tracking-wide uppercase">{day}</h4>
                    <ol className="relative space-y-3 border-l pl-5">
                        {dayEvents.map((event) => {
                            const look = looks[event.action] ?? { icon: History, tone: 'bg-muted text-muted-foreground' };
                            const Icon = look.icon;
                            return (
                                <li key={event.id} className="relative">
                                    <span
                                        className={cn(
                                            'ring-background absolute top-0 -left-[1.95rem] flex size-6 items-center justify-center rounded-full ring-4',
                                            look.tone,
                                        )}
                                    >
                                        <Icon className="size-3.5" />
                                    </span>
                                    <p className="text-sm font-medium">{event.title}</p>
                                    {event.details && <p className="text-muted-foreground mt-0.5 text-sm break-words">{event.details}</p>}
                                    <p className="text-muted-foreground mt-0.5 text-xs" title={formatDate(event.at, true)}>
                                        {timeOf(event.at)}
                                        {event.by && (
                                            <>
                                                {' '}
                                                · {event.by.name}
                                                {event.by.role && roleLabels[event.by.role] && ` (${roleLabels[event.by.role]})`}
                                            </>
                                        )}
                                    </p>
                                </li>
                            );
                        })}
                    </ol>
                </section>
            ))}
        </div>
    );
}
