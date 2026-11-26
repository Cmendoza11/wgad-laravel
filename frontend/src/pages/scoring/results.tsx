import { EvaluationDownloads, GadRemark } from '@/components/gad-remark';
import { Head } from '@/components/head';
import { PageState } from '@/components/page-state';
import { RatingBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { useUser } from '@/contexts/auth';
import { useApi } from '@/hooks/use-api';
import { useAppInfo } from '@/hooks/use-app-info';
import { apiUrl } from '@/lib/api';
import { formatDate, formatItemCode, formatPeso, formatScore, statusLabels } from '@/lib/gad';
import { cn } from '@/lib/utils';
import { type GadRating, type Proposal } from '@/types';
import { ArrowLeft, FileSpreadsheet, Printer } from 'lucide-react';
import { Link, useParams } from 'react-router';

interface Row {
    id: number;
    item_code: string;
    parent_code: string | null;
    question_text: string;
    max_score: number;
    is_leaf: boolean;
    ai_score: number | null;
    final_score: number | null;
    is_overridden: boolean;
    comment: string | null;
    ai_analysis: string | null;
    ai_recommendation: string | null;
}

interface Results {
    proposal: Proposal;
    rows: Row[];
    summary: {
        total: number;
        maxTotal: number;
        leafCount: number;
        scoredCount: number;
        complete: boolean;
        rating: { label: string; value: GadRating; description: string };
        attributionPercent: number;
        remark: string;
    };
    aiModel: string | null;
    generatedAt: string;
}

/**
 * Structured evaluation results. Scorers and admins save the scores as the GAD Score Form (.xlsx);
 * proponents can print the page ("Print / Save as PDF").
 */
export default function EvaluationResults() {
    const { id } = useParams();
    const user = useUser();
    const appInfo = useAppInfo();
    const { data, error, reload } = useApi<Results>(`/proposals/${id}/results`);
    const backHref = { sender: '/sender', admin: '/admin/proposals', scorer: `/scoring/${id}` }[user.role];
    /** Scorers and admins keep the scores as the GAD Score Form (.xlsx); proponents print this page. */
    const gadOffice = user.role !== 'sender';

    if (!data) {
        return (
            <div className="bg-background text-foreground flex min-h-screen flex-col">
                <Head title="Evaluation results" />
                <PageState error={error} onRetry={() => reload()} />
            </div>
        );
    }

    const { proposal, rows, summary, aiModel, generatedAt } = data;
    const overridden = rows.filter((r) => r.is_overridden).length;

    return (
        <div className="bg-background text-foreground min-h-screen print:bg-white print:text-black">
            <Head title={`Results: ${proposal.title}`} />

            <div className="mx-auto max-w-5xl px-4 py-6 print:max-w-none print:p-0">
                <div className="mb-6 flex flex-wrap items-center justify-between gap-2 print:hidden">
                    <Button variant="ghost" size="sm" asChild>
                        <Link to={backHref}>
                            <ArrowLeft className="size-4" /> Back
                        </Link>
                    </Button>
                    <div className="flex flex-wrap gap-2">
                        <EvaluationDownloads
                            baseUrl={`/proposals/${proposal.id}`}
                            // The GAD office has its own Excel button next to this; the proponent gets the returned form here.
                            hasScoreForm={!gadOffice && proposal.has_graded_excel}
                            hasReviewedDocument={proposal.has_reviewed_document}
                        />
                        {gadOffice ? (
                            proposal.status !== 'pending' && (
                                <Button size="sm" asChild>
                                    <a
                                        href={apiUrl(`/proposals/${proposal.id}/score-form`)}
                                        title={
                                            proposal.status === 'finished'
                                                ? 'The GAD Score Form locked in when the proposal was returned'
                                                : 'A copy of the GAD Score Form with the scores saved so far'
                                        }
                                    >
                                        <FileSpreadsheet className="size-4" /> Save as Excel (.xlsx)
                                    </a>
                                </Button>
                            )
                        ) : (
                            <Button size="sm" onClick={() => window.print()}>
                                <Printer className="size-4" /> Print / Save as PDF
                            </Button>
                        )}
                    </div>
                </div>

                <header className="border-b pb-4">
                    <p className="text-muted-foreground text-xs font-medium">
                        {appInfo.institution} · {appInfo.campus} · {appInfo.office}
                    </p>
                    <p className="text-muted-foreground text-xs font-medium tracking-wide uppercase">
                        GAD Evaluation Results · HGDG Project Design Checklist
                    </p>
                    <h1 className="mt-1 text-2xl font-semibold break-words">{proposal.title}</h1>
                    <dl className="text-muted-foreground mt-3 grid gap-x-6 gap-y-1 text-sm sm:grid-cols-2">
                        <div>
                            <dt className="inline font-medium">Proponent: </dt>
                            <dd className="inline">{proposal.sender?.name}</dd>
                        </div>
                        <div>
                            <dt className="inline font-medium">College / office: </dt>
                            <dd className="inline">{proposal.office ? `${proposal.office.name} (${proposal.office.code})` : '—'}</dd>
                        </div>
                        <div>
                            <dt className="inline font-medium">Evaluator: </dt>
                            <dd className="inline">{proposal.scorer?.name ?? '—'}</dd>
                        </div>
                        <div>
                            <dt className="inline font-medium">Proposed budget: </dt>
                            <dd className="inline">{formatPeso(proposal.budget)}</dd>
                        </div>
                        <div>
                            <dt className="inline font-medium">Revision: </dt>
                            <dd className="inline">{proposal.revision}</dd>
                        </div>
                        <div>
                            <dt className="inline font-medium">Status: </dt>
                            <dd className="inline">{statusLabels[proposal.status]}</dd>
                        </div>
                        <div>
                            <dt className="inline font-medium">Returned: </dt>
                            <dd className="inline">{formatDate(proposal.returned_at)}</dd>
                        </div>
                        <div>
                            <dt className="inline font-medium">File: </dt>
                            <dd className="inline break-all">{proposal.original_filename}</dd>
                        </div>
                        <div>
                            <dt className="inline font-medium">AI model: </dt>
                            <dd className="inline">{aiModel ?? 'Not used'}</dd>
                        </div>
                    </dl>
                </header>

                <section className="mt-5 flex flex-wrap items-center gap-x-8 gap-y-3 rounded-lg border p-4 print:break-inside-avoid">
                    <div>
                        <p className="text-muted-foreground text-xs font-medium">Total GAD score</p>
                        <p className="text-3xl font-semibold tabular-nums">
                            {formatScore(summary.total)}
                            <span className="text-muted-foreground text-base font-normal"> / {formatScore(summary.maxTotal)}</span>
                        </p>
                    </div>
                    <div className="min-w-0 flex-1">
                        <RatingBadge rating={summary.scoredCount > 0 ? summary.rating.value : null} />
                        <p className="text-muted-foreground mt-1 text-sm">{summary.rating.description}</p>
                    </div>
                    <div className="text-muted-foreground text-sm tabular-nums">
                        <p>
                            {summary.scoredCount} / {summary.leafCount} criteria scored
                        </p>
                        <p>{overridden} AI score(s) overridden</p>
                        <p>
                            GAD budget attribution: <span className="text-foreground font-medium">{summary.attributionPercent}%</span>
                            {proposal.budget !== null && <> ({formatPeso((proposal.budget * summary.attributionPercent) / 100)})</>}
                        </p>
                    </div>
                </section>

                {summary.scoredCount > 0 && (
                    <GadRemark
                        className="mt-3 print:break-inside-avoid"
                        remark={summary.remark}
                        label={
                            summary.complete
                                ? "GAD evaluator's comment (written in the proposal's Reviewed and Checked by block)"
                                : "GAD evaluator's comment (provisional)"
                        }
                    />
                )}

                {!summary.complete && (
                    <p className="mt-3 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">
                        Provisional: not every criterion has a final score yet.
                    </p>
                )}

                {proposal.scoring_notes && (
                    <section className="mt-5 print:break-inside-avoid">
                        <h2 className="text-sm font-semibold">Notes from the evaluator</h2>
                        <p className="mt-1 text-sm whitespace-pre-line">{proposal.scoring_notes}</p>
                    </section>
                )}

                <section className="mt-6">
                    <h2 className="mb-2 text-sm font-semibold">Per-criterion results</h2>
                    <div className="overflow-x-auto">
                        <table className="w-full border-collapse text-sm">
                            <thead>
                                <tr className="text-muted-foreground border-b text-left text-xs">
                                    <th className="py-2 pr-3 font-medium">Item</th>
                                    <th className="py-2 pr-3 font-medium">Criterion</th>
                                    <th className="py-2 pr-3 text-right font-medium">AI</th>
                                    <th className="py-2 pr-3 text-right font-medium">Final</th>
                                    <th className="py-2 text-right font-medium">Max</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr
                                        key={r.id}
                                        className={cn('border-b align-top print:break-inside-avoid', !r.is_leaf && 'bg-muted/50 font-medium')}
                                    >
                                        <td className={cn('py-2 pr-3 tabular-nums', r.parent_code && 'pl-3')}>{formatItemCode(r.item_code)}</td>
                                        <td className="py-2 pr-3">
                                            <p className="whitespace-pre-line">{r.question_text}</p>
                                            {r.is_leaf && (r.comment || r.ai_recommendation) && (
                                                <div className="mt-1.5 space-y-1 text-xs font-normal">
                                                    {r.comment && (
                                                        <p>
                                                            <span className="font-semibold">Evaluator: </span>
                                                            {r.comment}
                                                        </p>
                                                    )}
                                                    {r.ai_recommendation && (
                                                        <p className="text-muted-foreground">
                                                            <span className="font-semibold">AI recommendation: </span>
                                                            {r.ai_recommendation}
                                                        </p>
                                                    )}
                                                </div>
                                            )}
                                        </td>
                                        <td className="text-muted-foreground py-2 pr-3 text-right tabular-nums">
                                            {r.is_leaf ? formatScore(r.ai_score) : ''}
                                        </td>
                                        <td className="py-2 pr-3 text-right font-semibold tabular-nums">
                                            {formatScore(r.final_score)}
                                            {r.is_overridden && (
                                                <span className="block text-[10px] font-normal text-violet-700 dark:text-violet-400 print:text-black">
                                                    overridden
                                                </span>
                                            )}
                                        </td>
                                        <td className="text-muted-foreground py-2 text-right tabular-nums">{formatScore(r.max_score)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>

                <footer className="text-muted-foreground mt-6 text-xs">
                    Generated {formatDate(generatedAt, true)}. AI scores are suggestions; final scores were accepted or overridden by the evaluator.
                </footer>
            </div>
        </div>
    );
}
