import { EvaluationDownloads, GadRemark } from '@/components/gad-remark';
import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import { PageState } from '@/components/page-state';
import { RescoreDialog } from '@/components/rescore-dialog';
import { DocumentPanel, type PanelComment } from '@/components/scoring/document-panel';
import { RatingBadge, StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useConfirm } from '@/contexts/confirm';
import { useFlash } from '@/contexts/flash';
import { useWalkthrough } from '@/contexts/walkthrough';
import { useApi } from '@/hooks/use-api';
import { useForm } from '@/hooks/use-form';
import AppLayout from '@/layouts/app-layout';
import { api, apiUrl, errorMessage } from '@/lib/api';
import { formatDate, formatItemCode, formatPeso, formatScore, MAX_TOTAL, ratingLabels } from '@/lib/gad';
import { cn } from '@/lib/utils';
import { type AiItem, type AiState, type DocSection, type GadRating, type Proposal } from '@/types';
import { type AxiosResponse } from 'axios';
import {
    AlertTriangle,
    ArrowDown,
    Bot,
    Check,
    CheckCheck,
    CheckCircle2,
    FileSpreadsheet,
    FileText,
    History,
    LoaderCircle,
    Lock,
    PauseCircle,
    RefreshCw,
    RotateCcw,
    Send,
    Sparkles,
    UserRound,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router';

interface ScoringQuestion {
    id: number;
    item_code: string;
    parent_code: string | null;
    category: string;
    question_text: string;
    max_score: number;
    allowed_scores: number[];
    is_leaf: boolean;
}

interface Summary {
    itemScores: Record<number, number | null>;
    total: number;
    maxTotal: number;
    leafCount: number;
    scoredCount: number;
    complete: boolean;
    rating: { label: string; value: GadRating; description: string };
    /** Share of the budget attributable to GAD for the current total (HGDG). */
    attributionPercent: number;
    /** The GAD evaluator's comment for the current total, written into the proposal when it is returned. */
    remark: string;
}

type SavedScores = Record<number, { score: number | null; comment: string | null }>;

/** The parts of the page that change while scoring (GET /scoring/{id}/status and every scoring action return them). */
interface ScoringState {
    scores: SavedScores;
    summary: Summary;
    ai: AiState;
}

interface ScoringData extends ScoringState {
    proposal: Proposal;
    questions: ScoringQuestion[];
    sections: DocSection[];
    canScore: boolean;
    /** False for a helper scorer: they submit to the main scorer instead of returning it. */
    canReturn: boolean;
    canSubmitToMain: boolean;
    /** The scorer who returned it may reopen it to score again. */
    canRescore: boolean;
    /** While a re-score is in progress: the evaluation it replaces. */
    rescore: {
        total_score: number | null;
        rating: GadRating | null;
        scoring_notes: string | null;
        reason: string | null;
        returned_at: string | null;
    } | null;
    delegation: {
        main_scorer: { id: number; name: string } | null;
        helper: { id: number; name: string } | null;
        helper_submitted_at: string | null;
    };
}

const POLL_MS = 3000;

const same = (a: number | null | undefined, b: number | null | undefined) =>
    a !== null && a !== undefined && b !== null && b !== undefined && Math.abs(a - b) < 0.001;

export default function ScoreProposal() {
    const { id } = useParams();
    const { data, setData, error, reload } = useApi<ScoringData>(`/scoring/${id}`);

    const applyState = useCallback(
        (state: ScoringState) => setData((d) => (d ? { ...d, scores: state.scores, summary: state.summary, ai: state.ai } : d)),
        [setData],
    );

    if (!data) {
        return (
            <AppLayout breadcrumbs={[{ title: 'To score', href: '/scoring' }]}>
                <Head title="Score proposal" />
                <PageState error={error} onRetry={() => reload()} />
            </AppLayout>
        );
    }

    // Keyed by status too: reopening for re-scoring starts the workspace afresh with the scores kept on the server.
    return (
        <ScoringWorkspace
            key={`${data.proposal.id}-${data.proposal.status}`}
            data={data}
            applyState={applyState}
            onReload={() => reload({ silent: true })}
        />
    );
}

function ScoringWorkspace({ data, applyState, onReload }: { data: ScoringData; applyState: (state: ScoringState) => void; onReload: () => void }) {
    const { proposal, questions, scores, summary, ai, sections, canScore, canReturn, canSubmitToMain, canRescore, rescore, delegation } = data;
    const [rescoring, setRescoring] = useState(false);
    const navigate = useNavigate();
    const flash = useFlash();
    const confirm = useConfirm();

    const [comments, setComments] = useState<Record<number, string>>(() =>
        Object.fromEntries(Object.entries(scores).map(([qid, s]) => [qid, s.comment ?? ''])),
    );
    const [busyItems, setBusyItems] = useState<Set<number>>(() => new Set());
    const [aiBusy, setAiBusy] = useState(false);
    const [itemErrors, setItemErrors] = useState<Record<number, string>>({});
    const [aiError, setAiError] = useState<string | null>(null);
    const [finalizeOpen, setFinalizeOpen] = useState(false);
    const [submitOpen, setSubmitOpen] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [focus, setFocus] = useState<{ section: number; nonce: number } | null>(null);
    const finalizeForm = useForm({ notes: '' });

    // The first time a scorer opens a proposal they can score, a short tour explains the page (Settings → Walkthrough).
    const { startOnce } = useWalkthrough();
    useEffect(() => {
        if (canScore) startOnce('scoring-page');
    }, [canScore, startOnce]);

    /*
     * Every request that reads or changes the scoresheet runs through one queue, in order. Each answer carries the whole
     * state, so a slow earlier answer can never overwrite a newer one, and a comment saved on blur lands before "Return".
     */
    const queue = useRef<Promise<unknown>>(Promise.resolve());
    const enqueue = useCallback(<T,>(task: () => Promise<T>): Promise<T> => {
        const next = queue.current.then(task);
        queue.current = next.catch(() => undefined);
        return next;
    }, []);

    const aiActive = ai.status === 'queued' || ai.status === 'running';
    const leaves = useMemo(() => questions.filter((q) => q.is_leaf), [questions]);
    const aiItems = leaves.map((q) => ai.items[q.id]).filter((i): i is AiItem => !!i);
    const aiScored = aiItems.filter((i) => i.status === 'scored').length;
    const aiUnscored = leaves.filter((q) => ai.items[q.id]?.status !== 'scored').length;
    const awaitingReview = leaves.filter((q) => ai.items[q.id]?.status === 'scored' && (scores[q.id]?.score ?? null) === null).length;

    // Pick up AI results as they arrive.
    const polling = useRef(false);
    useEffect(() => {
        if (!aiActive) return;
        const timer = setInterval(() => {
            if (polling.current) return;
            polling.current = true;
            enqueue(async () => {
                try {
                    const res = await api.get<ScoringState>(`/scoring/${proposal.id}/status`);
                    applyState(res.data);
                } catch {
                    // the next tick tries again
                } finally {
                    polling.current = false;
                }
            });
        }, POLL_MS);
        return () => clearInterval(timer);
    }, [aiActive, proposal.id, enqueue, applyState]);

    const setItemBusy = (questionId: number, busy: boolean) =>
        setBusyItems((b) => {
            const next = new Set(b);
            if (busy) next.add(questionId);
            else next.delete(questionId);
            return next;
        });

    const itemRequest = (question: ScoringQuestion, request: () => Promise<AxiosResponse<ScoringState>>, onSuccess?: () => void) => {
        setItemBusy(question.id, true);
        setItemErrors((errors) => {
            const next = { ...errors };
            delete next[question.id];
            return next;
        });
        enqueue(async () => {
            try {
                const res = await request();
                applyState(res.data);
                onSuccess?.();
            } catch (e) {
                setItemErrors((errors) => ({ ...errors, [question.id]: errorMessage(e, 'Could not save.') }));
            } finally {
                setItemBusy(question.id, false);
            }
        });
    };

    const save = (question: ScoringQuestion, score: number | null) =>
        itemRequest(question, () =>
            api.put<ScoringState>(`/scoring/${proposal.id}/scores/${question.id}`, { score, comment: comments[question.id] ?? '' }),
        );

    const accept = async (question: ScoringQuestion) => {
        const ok = await confirm({
            title: `Use the WGAD Assistant's score for item ${formatItemCode(question.item_code)}?`,
            description: 'Its suggested score and reason become your score and comment for this item. You can still change them.',
            confirmLabel: 'Use suggestion',
        });
        if (ok) itemRequest(question, () => api.post<ScoringState>(`/scoring/${proposal.id}/ai/accept/${question.id}`));
    };

    const reset = async (question: ScoringQuestion) => {
        const ok = await confirm({
            title: `Clear your score for item ${formatItemCode(question.item_code)}?`,
            description: 'Your score and comment for this item are discarded.',
            confirmLabel: 'Clear',
            tone: 'destructive',
        });
        if (!ok) return;
        itemRequest(
            question,
            () => api.post<ScoringState>(`/scoring/${proposal.id}/scores/${question.id}/reset`),
            () => setComments((c) => ({ ...c, [question.id]: '' })),
        );
    };

    const saveComment = (question: ScoringQuestion) => {
        const current = scores[question.id];
        if ((current?.comment ?? '') === (comments[question.id] ?? '')) return;
        save(question, current?.score ?? null);
    };

    const aiRequest = (request: () => Promise<AxiosResponse<ScoringState & { message?: string }>>) => {
        setAiBusy(true);
        setAiError(null);
        enqueue(async () => {
            try {
                const res = await request();
                applyState(res.data);
                flash.success(res.data.message);
            } catch (e) {
                setAiError(errorMessage(e, 'Could not start AI scoring.'));
            } finally {
                setAiBusy(false);
            }
        });
    };

    const runAi = async (target: 'all' | 'unscored') => {
        const ok = await confirm({
            title: target === 'all' ? 'Ask the WGAD Assistant to score every item?' : 'Ask the WGAD Assistant to score the remaining items?',
            description:
                'The proposal text is sent to the AI provider. Its suggestions are recommendations only: your own scores are kept until you accept a suggestion.',
            confirmLabel: 'Use WGAD Assistant',
        });
        if (ok) aiRequest(() => api.post(`/scoring/${proposal.id}/ai/run`, { target }));
    };
    const rerunItem = async (question: ScoringQuestion) => {
        const ok = await confirm({
            title: `Ask the WGAD Assistant again for item ${formatItemCode(question.item_code)}?`,
            description: 'Its previous suggestion for this item is replaced. Your own score is kept.',
            confirmLabel: 'Ask again',
        });
        if (ok) aiRequest(() => api.post(`/scoring/${proposal.id}/ai/run`, { target: 'question', question_id: question.id }));
    };
    const acceptAll = async () => {
        const ok = await confirm({
            title: 'Use every WGAD Assistant suggestion?',
            description: 'Items you have not scored yet take the suggested score and reason. Items you already scored keep your score.',
            confirmLabel: 'Use suggestions',
        });
        if (ok) aiRequest(() => api.post(`/scoring/${proposal.id}/ai/accept-all`));
    };

    const finalize = async () => {
        const ok = await confirm({
            title: `Finish scoring and return "${proposal.title}"?`,
            description:
                'The scores become final. The proponent gets their proposal with the GAD comment and the GAD Score Form (Excel), with your note.',
            confirmLabel: 'Finished, return it',
        });
        if (!ok) return;
        enqueue(() =>
            finalizeForm.post<{ message: string }>(`/scoring/${proposal.id}/finalize`, {
                onSuccess: (res) => {
                    setFinalizeOpen(false);
                    flash.success(res.data.message);
                    navigate(`/proposals/${proposal.id}/results`);
                },
            }),
        );
    };

    const submitToMain = async () => {
        const ok = await confirm({
            title: 'Submit your scores to the main scorer?',
            description: 'The main scorer reviews them and returns the proposal to the proponent. You can no longer change the scores.',
            confirmLabel: 'Submit',
        });
        if (!ok) return;
        setSubmitting(true);
        try {
            const res = await api.post<{ message: string }>(`/scoring/${proposal.id}/submit-to-main`);
            setSubmitOpen(false);
            flash.success(res.data.message);
            navigate('/scoring/proposals');
        } catch (e) {
            flash.error(errorMessage(e));
        } finally {
            setSubmitting(false);
        }
    };

    const panelComments: PanelComment[] = leaves.map((q) => ({
        itemCode: q.item_code,
        comment: scores[q.id]?.comment ?? null,
        recommendation: ai.items[q.id]?.status === 'scored' ? ai.items[q.id].recommendation : null,
    }));

    const pct = summary.leafCount ? Math.round((summary.scoredCount / summary.leafCount) * 100) : 0;

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'To score', href: '/scoring' },
                { title: proposal.title, href: `/scoring/${proposal.id}` },
            ]}
        >
            <Head title={`Score: ${proposal.title}`} />

            <div className="bg-background/95 z-10 flex flex-wrap items-center gap-x-6 gap-y-3 border-b px-3 py-3 backdrop-blur sm:sticky sm:top-14 sm:px-4">
                <div className="min-w-0 flex-1 max-sm:basis-full">
                    <h1 className="text-base font-semibold sm:truncate">{proposal.title}</h1>
                    <p className="text-muted-foreground text-xs">
                        From {proposal.sender?.name}
                        <span className="max-sm:hidden"> ({proposal.sender?.email})</span>
                        {proposal.office && <span title={proposal.office.name}> · {proposal.office.code}</span>}
                        {proposal.budget !== null && <> · Budget {formatPeso(proposal.budget)}</>}
                        {proposal.revision > 1 && <> · Revision {proposal.revision}</>}
                    </p>
                </div>
                <div data-tour="score-summary" className="flex items-center gap-3 max-sm:w-full max-sm:justify-between">
                    <div className="sm:text-right">
                        <p className="text-xl leading-none font-semibold tabular-nums">
                            {formatScore(summary.total)}
                            <span className="text-muted-foreground text-sm font-normal"> / {formatScore(summary.maxTotal)}</span>
                        </p>
                        <p className="text-muted-foreground mt-1 text-xs tabular-nums">
                            {summary.scoredCount} / {summary.leafCount} criteria scored
                        </p>
                    </div>
                    <RatingBadge rating={summary.scoredCount > 0 ? summary.rating.value : null} />
                </div>
                <div data-tour="score-actions" className="flex flex-wrap items-center gap-2 max-sm:w-full max-sm:[&>*]:flex-1">
                    <Button variant="outline" size="sm" asChild>
                        <Link to={`/proposals/${proposal.id}/results`}>
                            <FileText className="size-4" /> Results
                        </Link>
                    </Button>
                    {proposal.status !== 'pending' && (
                        <Button variant="outline" size="sm" asChild>
                            <a
                                href={apiUrl(`/proposals/${proposal.id}/score-form`)}
                                title={
                                    proposal.status === 'finished'
                                        ? 'The GAD Score Form locked in when the proposal was returned'
                                        : 'A copy of the GAD Score Form with the scores saved so far'
                                }
                            >
                                <FileSpreadsheet className="size-4" /> Excel
                            </a>
                        </Button>
                    )}
                    {canScore && canSubmitToMain ? (
                        <Button
                            onClick={() => setSubmitOpen(true)}
                            disabled={!summary.complete}
                            title={summary.complete ? undefined : 'Accept or score every criterion first'}
                        >
                            <Send className="size-4" /> Submit to main scorer
                        </Button>
                    ) : canScore && canReturn ? (
                        <Button
                            onClick={() => setFinalizeOpen(true)}
                            disabled={!summary.complete}
                            title={summary.complete ? undefined : 'Accept or score every criterion first'}
                        >
                            <CheckCircle2 className="size-4" /> Finished, return to proponent
                        </Button>
                    ) : (
                        <>
                            <StatusBadge status={proposal.status} />
                            <EvaluationDownloads
                                baseUrl={`/proposals/${proposal.id}`}
                                hasScoreForm={false}
                                hasReviewedDocument={proposal.has_reviewed_document}
                            />
                            {canRescore && (
                                <Button size="sm" onClick={() => setRescoring(true)}>
                                    <History className="size-4" /> Re-score
                                </Button>
                            )}
                        </>
                    )}
                </div>
                <div className="bg-muted h-1 w-full overflow-hidden rounded-full" aria-hidden>
                    <div className="bg-primary h-full transition-all" style={{ width: `${pct}%` }} />
                </div>
            </div>

            <div className="grid flex-1 grid-cols-1 gap-4 p-3 sm:p-4 xl:grid-cols-2">
                <section
                    className="flex min-h-[60vh] min-w-0 flex-col xl:sticky xl:top-[10.5rem] xl:h-[calc(100vh-11.5rem)]"
                    aria-label="Proposal document"
                >
                    <DocumentPanel
                        url={apiUrl(`/proposals/${proposal.id}/file`)}
                        mimeType={proposal.mime_type}
                        filename={proposal.original_filename}
                        sections={sections}
                        comments={panelComments}
                        focus={focus}
                        proposalId={proposal.id}
                        historyVersion={`${proposal.status}-${summary.total}-${summary.scoredCount}`}
                    />
                </section>

                <section aria-label="GAD checklist" className="flex flex-col gap-3">
                    {canSubmitToMain && delegation.main_scorer && (
                        <p className="flex items-start gap-2 rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950 dark:text-sky-100">
                            <UserRound className="mt-0.5 size-4 shrink-0" />
                            <span>
                                {delegation.main_scorer.name} passed this proposal to you. Score every criterion, then press{' '}
                                <strong>Submit to main scorer</strong>; they review the scores and return it to the proponent.
                            </span>
                        </p>
                    )}
                    {canReturn && delegation.helper && delegation.helper_submitted_at && (
                        <p className="flex items-start gap-2 rounded-lg border border-violet-200 bg-violet-50 px-3 py-2 text-sm text-violet-900 dark:border-violet-900 dark:bg-violet-950 dark:text-violet-100">
                            <UserRound className="mt-0.5 size-4 shrink-0" />
                            <span>
                                Scored by {delegation.helper.name} and submitted to you. Review the scores, change any you disagree with, then return
                                it to the proponent.
                            </span>
                        </p>
                    )}
                    {rescore && (
                        <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100">
                            <p className="flex items-center gap-2 font-medium">
                                <History className="size-4 shrink-0" /> Re-scoring this proposal
                            </p>
                            <p className="mt-1">
                                Earlier result: {formatScore(rescore.total_score)} / {MAX_TOTAL}
                                {rescore.rating && ` · ${ratingLabels[rescore.rating]}`}
                                {rescore.returned_at && `, returned ${formatDate(rescore.returned_at)}`}. It stays in the proposal's history.
                            </p>
                            {rescore.reason && <p className="mt-1">Reason: {rescore.reason}</p>}
                        </div>
                    )}
                    {!canScore && (
                        <p className="text-muted-foreground flex items-center gap-2 rounded-lg border px-3 py-2 text-sm">
                            <Lock className="size-4" />
                            {canRescore
                                ? 'Returned to the proponent. Click Re-score to score it again.'
                                : 'Read-only. This proposal is not open for scoring.'}
                        </p>
                    )}
                    {proposal.scoring_notes && !canScore && (
                        <div className="rounded-lg border p-3 text-sm">
                            <p className="text-muted-foreground mb-1 text-xs font-medium">Notes to proponent</p>
                            <p className="whitespace-pre-line">{proposal.scoring_notes}</p>
                        </div>
                    )}

                    <div data-tour="score-ai">
                        <AiPanel
                            ai={ai}
                            canScore={canScore}
                            busy={aiBusy}
                            error={aiError}
                            scored={aiScored}
                            total={leaves.length}
                            unscored={aiUnscored}
                            awaitingReview={awaitingReview}
                            onRun={runAi}
                            onAcceptAll={acceptAll}
                        />
                    </div>

                    <div data-tour="score-overview">
                        <CriteriaOverview leaves={leaves} ai={ai} scores={scores} />
                    </div>

                    {questions.map((q) =>
                        q.is_leaf ? (
                            <CriterionCard
                                key={q.id}
                                question={q}
                                item={ai.items[q.id]}
                                saved={scores[q.id]}
                                comment={comments[q.id] ?? ''}
                                canScore={canScore}
                                aiAvailable={ai.configured && ai.supported && !aiActive}
                                busy={busyItems.has(q.id)}
                                error={itemErrors[q.id] ?? null}
                                onScore={(value) => save(q, value)}
                                onAccept={() => accept(q)}
                                onReset={() => reset(q)}
                                onRerun={() => rerunItem(q)}
                                onCommentChange={(text) => setComments((c) => ({ ...c, [q.id]: text }))}
                                onCommentBlur={() => canScore && saveComment(q)}
                                onShowSection={(section) => setFocus({ section, nonce: Date.now() })}
                            />
                        ) : (
                            <article
                                key={q.id}
                                className="bg-card border-l-primary mt-2 overflow-hidden rounded-xl border-2 border-l-[6px] shadow-sm"
                                aria-labelledby={`q-${q.id}`}
                            >
                                <header className="bg-muted/50 flex items-center gap-3 border-b px-4 py-2.5">
                                    <span className="bg-primary text-primary-foreground rounded-md px-2.5 py-1 text-sm font-bold tabular-nums">
                                        {formatItemCode(q.item_code)}
                                    </span>
                                    <span className="text-muted-foreground truncate text-xs font-medium">{q.category}</span>
                                    <span className="text-muted-foreground ml-auto shrink-0 text-xs font-medium tabular-nums">
                                        max {formatScore(q.max_score)}
                                    </span>
                                </header>
                                <div className="p-4">
                                    <p id={`q-${q.id}`} className="text-sm whitespace-pre-line">
                                        {q.question_text}
                                    </p>
                                    <p className="text-muted-foreground mt-2 text-xs">
                                        Score = sum of its sub-items:{' '}
                                        <span className="text-foreground font-semibold tabular-nums">{formatScore(summary.itemScores[q.id])}</span>
                                    </p>
                                </div>
                            </article>
                        ),
                    )}
                </section>
            </div>

            {/* The total so far stays in view at the bottom while the scorer works down the checklist. */}
            <div
                className="bg-background/95 sticky bottom-0 z-10 flex flex-wrap items-center gap-x-5 gap-y-1 border-t px-4 py-2.5 shadow-[0_-4px_12px_-6px_rgb(0_0_0/0.15)] backdrop-blur"
                aria-live="polite"
                data-tour="score-total"
            >
                <span className="text-muted-foreground text-xs font-semibold tracking-wide uppercase">Total GAD score</span>
                <span key={summary.total} className="animate-in fade-in text-2xl leading-none font-bold tabular-nums">
                    {formatScore(summary.total)}
                    <span className="text-muted-foreground text-sm font-normal"> / {formatScore(summary.maxTotal)}</span>
                </span>
                <RatingBadge rating={summary.scoredCount > 0 ? summary.rating.value : null} />
                <span className="text-muted-foreground text-xs tabular-nums">
                    {summary.scoredCount} / {summary.leafCount} criteria scored · GAD budget attribution {summary.attributionPercent}%
                </span>
            </div>

            <Dialog open={submitOpen} onOpenChange={(open) => !submitting && setSubmitOpen(open)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Submit to the main scorer?</DialogTitle>
                        <DialogDescription>
                            Your scores ({formatScore(summary.total)} / {formatScore(summary.maxTotal)}) go to{' '}
                            {delegation.main_scorer?.name ?? 'the main scorer'}, who reviews them and returns the proposal to the proponent. It leaves
                            your To score list.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="outline" disabled={submitting}>
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button onClick={submitToMain} disabled={submitting}>
                            {submitting ? <LoaderCircle className="size-4 animate-spin" /> : <Send className="size-4" />} Submit
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={finalizeOpen} onOpenChange={setFinalizeOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Finished scoring? Return it to the proponent</DialogTitle>
                        <DialogDescription>
                            Final score {formatScore(summary.total)} / {formatScore(summary.maxTotal)}: {summary.rating.label}.{' '}
                            {summary.rating.description} The proponent gets back their proposal with the GAD comment and the filled GAD Score Form
                            (Excel), together with your note, and is notified. Scores are locked afterwards.
                        </DialogDescription>
                        <GadRemark remark={summary.remark} />
                        <p className="bg-muted rounded-md px-3 py-2 text-sm">
                            GAD budget attribution: <span className="font-semibold">{summary.attributionPercent}%</span>
                            {proposal.budget !== null && (
                                <>
                                    {' '}
                                    = {formatPeso((proposal.budget * summary.attributionPercent) / 100)} of {formatPeso(proposal.budget)}
                                </>
                            )}
                        </p>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="notes">Scorer's note to the proponent (optional)</Label>
                        <Textarea
                            id="notes"
                            value={finalizeForm.data.notes}
                            onChange={(e) => finalizeForm.setData('notes', e.target.value)}
                            rows={4}
                            placeholder="e.g. What to improve in the next revision, or what the proposal did well."
                        />
                        <InputError message={finalizeForm.errors.notes ?? finalizeForm.errors.scores ?? finalizeForm.errors.form} />
                    </div>
                    <DialogFooter className="gap-2">
                        <DialogClose asChild>
                            <Button variant="outline">Cancel</Button>
                        </DialogClose>
                        <Button onClick={finalize} disabled={finalizeForm.processing}>
                            {finalizeForm.processing ? <LoaderCircle className="size-4 animate-spin" /> : <CheckCircle2 className="size-4" />}
                            Finished, return it
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            <RescoreDialog
                proposal={rescoring ? { id: proposal.id, title: proposal.title, total_score: proposal.total_score } : null}
                onClose={() => setRescoring(false)}
                onReopened={() => {
                    setRescoring(false);
                    onReload();
                }}
            />
        </AppLayout>
    );
}

function AiPanel({
    ai,
    canScore,
    busy,
    error,
    scored,
    total,
    unscored,
    awaitingReview,
    onRun,
    onAcceptAll,
}: {
    ai: AiState;
    canScore: boolean;
    busy: boolean;
    error: string | null;
    scored: number;
    total: number;
    unscored: number;
    awaitingReview: number;
    onRun: (target: 'all' | 'unscored') => void;
    onAcceptAll: () => void;
}) {
    const active = ai.status === 'queued' || ai.status === 'running';

    let icon = <Bot className="size-5" />;
    let title: string;
    let detail: string | null = ai.message;

    if (!ai.supported) {
        title = 'AI scoring needs a .docx file';
        detail = 'This proposal was uploaded in another format. Score it manually.';
    } else if (!ai.configured && ai.status === null) {
        title = 'WGAD Assistant is not available';
        detail = 'An administrator can enable it (an AI provider key on the server and AI scoring under Settings). You can still score manually.';
    } else if (ai.status === null) {
        title = 'WGAD Assistant is ready when you are';
        detail =
            'Score on your own, or let the WGAD Assistant read the proposal and suggest a score, analysis and recommendation for every criterion. You review and decide each one.';
    } else if (active) {
        icon = <LoaderCircle className="size-5 animate-spin" />;
        title = ai.status === 'queued' ? 'Waiting for the AI to start…' : `AI is scoring… ${scored} / ${total}`;
        detail = 'The AI is reading the proposal against every criterion. Results appear below as they arrive.';
    } else if (ai.status === 'paused') {
        icon = <PauseCircle className="size-5" />;
        title = `AI scoring paused · ${scored} / ${total} scored`;
    } else if (ai.status === 'failed') {
        icon = <AlertTriangle className="text-destructive size-5" />;
        title = 'AI scoring failed';
    } else {
        icon = <Sparkles className="size-5" />;
        title = `AI scored ${scored} of ${total} criteria`;
        detail = ai.message ?? (awaitingReview ? `${awaitingReview} AI score(s) waiting for your review.` : 'All AI scores have been reviewed.');
    }

    const canRun = canScore && ai.supported && ai.configured && !active;

    return (
        <div className="rounded-lg border p-4">
            <div className="flex flex-wrap items-start gap-3">
                <div className="text-muted-foreground mt-0.5">{icon}</div>
                <div className="min-w-0 flex-1">
                    <p className="text-sm font-medium">{title}</p>
                    {detail && <p className="text-muted-foreground mt-0.5 text-xs">{detail}</p>}
                    {ai.status && <p className="text-muted-foreground mt-1 text-xs">Model: {ai.model}</p>}
                    {ai.status && ai.supported && !ai.configured && (
                        <p className="mt-1 text-xs text-amber-700 dark:text-amber-400">
                            AI scoring is turned off on the server, so it cannot be re-run.
                        </p>
                    )}
                </div>
                {canScore && (
                    <div className="flex flex-wrap gap-2">
                        {canRun && ai.status === null && (
                            <Button size="sm" onClick={() => onRun('all')} disabled={busy}>
                                {busy ? <LoaderCircle className="size-4 animate-spin" /> : <Sparkles className="size-4" />} Use WGAD Assistant
                            </Button>
                        )}
                        {canRun && ai.status !== null && unscored > 0 && (
                            <Button size="sm" variant="outline" onClick={() => onRun('unscored')} disabled={busy}>
                                <RefreshCw className="size-4" /> {ai.status === 'paused' ? 'Resume' : `Re-run ${unscored} unscored`}
                            </Button>
                        )}
                        {canRun && ai.status !== null && (
                            <Button size="sm" variant="ghost" onClick={() => onRun('all')} disabled={busy}>
                                <RotateCcw className="size-4" /> Re-run all
                            </Button>
                        )}
                        {awaitingReview > 0 && (
                            <Button size="sm" onClick={onAcceptAll} disabled={busy}>
                                <CheckCheck className="size-4" /> Accept all {awaitingReview}
                            </Button>
                        )}
                    </div>
                )}
            </div>
            {error && <InputError className="mt-2" message={error} />}
        </div>
    );
}

/**
 * Where the checklist stands, in three states only: scored, an AI suggestion waiting for the scorer, not scored yet.
 * Each chip jumps to its item; "Next to score" jumps to the first item without a score.
 */
function CriteriaOverview({ leaves, ai, scores }: { leaves: ScoringQuestion[]; ai: AiState; scores: SavedScores }) {
    const state = (q: ScoringQuestion): 'done' | 'review' | 'todo' => {
        if ((scores[q.id]?.score ?? null) !== null) return 'done';
        return ai.items[q.id]?.status === 'scored' ? 'review' : 'todo';
    };
    const done = leaves.filter((q) => state(q) === 'done').length;
    const review = leaves.filter((q) => state(q) === 'review').length;
    const next = leaves.find((q) => state(q) !== 'done');
    const pct = leaves.length ? Math.round((done / leaves.length) * 100) : 0;

    const styles = {
        done: 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-100',
        review: 'border-blue-300 bg-background text-blue-800 border-dashed dark:border-blue-700 dark:text-blue-200',
        todo: 'bg-background text-muted-foreground',
    };

    const jump = (q: ScoringQuestion) => document.getElementById(`criterion-${q.id}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' });

    return (
        <div className="rounded-xl border-2 p-4">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                <p className="text-sm font-semibold">Checklist progress</p>
                <span className="text-muted-foreground text-xs tabular-nums">
                    {done} of {leaves.length} scored{review > 0 && ` · ${review} AI suggestion${review === 1 ? '' : 's'} to review`}
                </span>
                {next ? (
                    <Button size="sm" variant="outline" className="ml-auto" onClick={() => jump(next)}>
                        <ArrowDown className="size-4" /> Next to score: {formatItemCode(next.item_code)}
                    </Button>
                ) : (
                    <span className="ml-auto inline-flex items-center gap-1 text-xs font-medium text-emerald-700 dark:text-emerald-400">
                        <CheckCircle2 className="size-4" /> All items scored
                    </span>
                )}
            </div>
            <div className="bg-muted mt-3 h-1.5 overflow-hidden rounded-full" aria-hidden>
                <div className="h-full bg-emerald-500 transition-all" style={{ width: `${pct}%` }} />
            </div>
            <div className="mt-3 flex flex-wrap gap-1.5">
                {leaves.map((q) => {
                    const s = state(q);
                    const busy = ai.items[q.id]?.status === 'scoring';
                    return (
                        <button
                            key={q.id}
                            type="button"
                            onClick={() => jump(q)}
                            title={`Item ${formatItemCode(q.item_code)}: ${s === 'done' ? 'scored' : s === 'review' ? 'AI suggestion to review' : 'not scored yet'}`}
                            className={cn(
                                'inline-flex min-w-12 items-center justify-center gap-1 rounded-md border px-1.5 py-1 text-xs font-semibold tabular-nums transition-colors hover:brightness-95',
                                styles[s],
                            )}
                        >
                            {busy ? (
                                <LoaderCircle className="size-3 animate-spin" />
                            ) : s === 'done' ? (
                                <Check className="size-3" />
                            ) : (
                                s === 'review' && <Sparkles className="size-3" />
                            )}
                            {formatItemCode(q.item_code)}
                        </button>
                    );
                })}
            </div>
            <div className="text-muted-foreground mt-3 flex flex-wrap gap-x-4 gap-y-1 text-xs">
                <span className="inline-flex items-center gap-1">
                    <Check className="size-3 text-emerald-600" /> Scored
                </span>
                <span className="inline-flex items-center gap-1">
                    <Sparkles className="size-3 text-blue-600" /> AI suggestion to review
                </span>
                <span className="inline-flex items-center gap-1">
                    <span className="size-2.5 rounded-sm border" /> Not scored yet
                </span>
            </div>
        </div>
    );
}

function CriterionCard({
    question: q,
    item,
    saved,
    comment,
    canScore,
    aiAvailable,
    busy,
    error,
    onScore,
    onAccept,
    onReset,
    onRerun,
    onCommentChange,
    onCommentBlur,
    onShowSection,
}: {
    question: ScoringQuestion;
    item: AiItem | undefined;
    saved: { score: number | null; comment: string | null } | undefined;
    comment: string;
    canScore: boolean;
    aiAvailable: boolean;
    busy: boolean;
    error: string | null;
    onScore: (value: number) => void;
    onAccept: () => void;
    onReset: () => void;
    onRerun: () => void;
    onCommentChange: (text: string) => void;
    onCommentBlur: () => void;
    onShowSection: (section: number) => void;
}) {
    const final = saved?.score ?? null;
    const aiScore = item?.status === 'scored' ? item.ai_score : null;
    const overridden = final !== null && aiScore !== null && !same(final, aiScore);
    const accepted = final !== null && aiScore !== null && !overridden;
    const hasChanges = final !== null || !!saved?.comment;

    // Left edge by state, the same colours as the criteria overview: scored (green), changed from the AI's score
    // (violet), AI score waiting for review (blue), not scored yet (plain).
    const tone = overridden
        ? 'border-l-violet-500'
        : final !== null
          ? 'border-l-emerald-500'
          : aiScore !== null
            ? 'border-l-blue-500'
            : 'border-l-border';

    return (
        <article
            id={`criterion-${q.id}`}
            className={cn(
                'bg-card scroll-mt-32 overflow-hidden rounded-xl border-2 border-l-[6px] shadow-sm',
                tone,
                q.parent_code !== null && 'ml-4 sm:ml-8',
            )}
            aria-labelledby={`q-${q.id}`}
        >
            <header className="bg-muted/50 flex items-center gap-3 border-b px-4 py-2.5">
                <span className="bg-primary text-primary-foreground rounded-md px-2.5 py-1 text-sm font-bold tabular-nums">
                    {formatItemCode(q.item_code)}
                </span>
                <span className="text-muted-foreground truncate text-xs font-medium">
                    {q.parent_code !== null ? `Part of item ${formatItemCode(q.parent_code)} · ` : ''}
                    {q.category}
                </span>
                <span className="text-muted-foreground ml-auto shrink-0 text-xs font-medium tabular-nums">
                    {final !== null ? (
                        <span className="text-foreground font-semibold">
                            {formatScore(final)} / {formatScore(q.max_score)}
                        </span>
                    ) : (
                        <>max {formatScore(q.max_score)}</>
                    )}
                </span>
            </header>

            <div className="p-4">
                <p id={`q-${q.id}`} className="text-sm whitespace-pre-line">
                    {q.question_text}
                </p>

                <AiResult item={item} canRerun={canScore && aiAvailable} onRerun={onRerun} onShowSection={onShowSection} maxScore={q.max_score} />

                <div className="mt-3 grid gap-3">
                    <div
                        className="flex flex-wrap items-center gap-2"
                        role="group"
                        aria-label={`Final score for item ${formatItemCode(q.item_code)}`}
                    >
                        <span className="text-muted-foreground mr-1 text-xs font-medium">Final score</span>
                        {q.allowed_scores.map((value) => {
                            const selected = same(final, value);
                            const suggested = same(aiScore, value);
                            return (
                                <Button
                                    key={value}
                                    type="button"
                                    size="sm"
                                    variant={selected ? 'default' : 'outline'}
                                    aria-pressed={selected}
                                    disabled={!canScore || busy}
                                    onClick={() => onScore(value)}
                                    title={suggested ? 'AI suggestion' : undefined}
                                    className={cn('min-w-14 tabular-nums', suggested && !selected && 'border-blue-400 dark:border-blue-600')}
                                >
                                    {selected ? (
                                        <Check className="size-3.5" />
                                    ) : (
                                        suggested && <Sparkles className="size-3.5 text-blue-600 dark:text-blue-400" />
                                    )}
                                    {formatScore(value)}
                                </Button>
                            );
                        })}
                        {busy && <LoaderCircle className="text-muted-foreground size-4 animate-spin" aria-label="Saving" />}
                        {accepted && <span className="text-xs font-medium text-emerald-700 dark:text-emerald-400">Accepted</span>}
                        {overridden && (
                            <span className="text-xs font-medium text-violet-700 dark:text-violet-400">Overridden (AI: {formatScore(aiScore)})</span>
                        )}
                    </div>

                    {canScore && ((aiScore !== null && !accepted) || hasChanges) && (
                        <div className="flex flex-wrap gap-2">
                            {aiScore !== null && !accepted && (
                                <Button size="sm" variant="secondary" onClick={onAccept} disabled={busy}>
                                    <Check className="size-4" /> Accept AI score ({formatScore(aiScore)})
                                </Button>
                            )}
                            {hasChanges && (
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    onClick={onReset}
                                    disabled={busy}
                                    title="Discard your score and comment for this item"
                                >
                                    <RotateCcw className="size-4" /> Reset
                                </Button>
                            )}
                        </div>
                    )}

                    {error && <InputError message={error} />}
                    <Textarea
                        aria-label={`Comment for item ${formatItemCode(q.item_code)}`}
                        placeholder={canScore ? 'Your comment / recommendation (saved when you leave the field)' : 'No comment'}
                        className="min-h-14"
                        value={comment}
                        disabled={!canScore}
                        onChange={(e) => onCommentChange(e.target.value)}
                        onBlur={onCommentBlur}
                    />
                </div>
            </div>
        </article>
    );
}

function AiResult({
    item,
    canRerun,
    onRerun,
    onShowSection,
    maxScore,
}: {
    item: AiItem | undefined;
    canRerun: boolean;
    onRerun: () => void;
    onShowSection: (section: number) => void;
    maxScore: number;
}) {
    if (!item) return null;

    if (item.status === 'pending' || item.status === 'scoring') {
        return (
            <p className="text-muted-foreground mt-3 flex items-center gap-2 rounded-md bg-blue-50/60 px-3 py-2 text-xs dark:bg-blue-950/40">
                {item.status === 'scoring' ? <LoaderCircle className="size-3.5 animate-spin" /> : <Bot className="size-3.5" />}
                {item.status === 'scoring'
                    ? `AI is scoring this item${item.attempts > 1 ? ` (attempt ${item.attempts})` : ''}…`
                    : 'Waiting for the AI'}
                {item.error && <span className="text-amber-700 dark:text-amber-400">· {item.error}</span>}
            </p>
        );
    }

    if (item.status === 'failed') {
        return (
            <div className="border-destructive/30 bg-destructive/5 mt-3 flex flex-wrap items-center gap-2 rounded-md border px-3 py-2 text-xs">
                <AlertTriangle className="text-destructive size-3.5" />
                <span className="flex-1">AI could not score this item: {item.error}</span>
                {canRerun && (
                    <Button size="sm" variant="outline" className="h-7" onClick={onRerun}>
                        <RefreshCw className="size-3.5" /> Re-run
                    </Button>
                )}
            </div>
        );
    }

    return (
        <div className="mt-3 space-y-2 rounded-md bg-blue-50/60 px-3 py-2.5 text-sm dark:bg-blue-950/40">
            <div className="flex flex-wrap items-center gap-2">
                <Sparkles className="size-3.5 text-blue-600 dark:text-blue-400" />
                <span className="text-xs font-semibold">
                    AI score: <span className="tabular-nums">{formatScore(item.ai_score)}</span>
                    <span className="text-muted-foreground font-normal"> / {formatScore(maxScore)}</span>
                </span>
                {item.evidence_sections.length > 0 && (
                    <span className="text-muted-foreground flex flex-wrap items-center gap-1 text-xs">
                        · Evidence:
                        {item.evidence_sections.map((n) => (
                            <button
                                key={n}
                                type="button"
                                onClick={() => onShowSection(n)}
                                className="text-foreground underline-offset-2 hover:underline"
                            >
                                §{n}
                            </button>
                        ))}
                    </span>
                )}
            </div>
            <p className="text-sm leading-relaxed">{item.analysis}</p>
            <p className="text-sm leading-relaxed">
                <span className="font-medium">Recommendation:</span> {item.recommendation}
            </p>
        </div>
    );
}
