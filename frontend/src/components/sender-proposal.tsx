import { EvaluationDownloads, GadRemark } from '@/components/gad-remark';
import InputError from '@/components/input-error';
import { ProposalHistory } from '@/components/proposal-history';
import { ProposalProgress } from '@/components/proposal-progress';
import { RatingBadge, StageBadge, StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/contexts/confirm';
import { useFlash } from '@/contexts/flash';
import { useForm } from '@/hooks/use-form';
import { apiUrl } from '@/lib/api';
import { formatBytes, formatDate, formatPeso, formatScore, MAX_TOTAL, needsRevision } from '@/lib/gad';
import { cn } from '@/lib/utils';
import { type Proposal } from '@/types';
import { ChevronRight, Clock, Download, FilePen, FileText, History, ListChecks, LoaderCircle, Undo2, Upload } from 'lucide-react';
import { type DragEvent, type FormEventHandler, useRef, useState } from 'react';
import { Link } from 'react-router';

/**
 * Pieces of the proponent's pages shared by My Proposals and Submitted Proposals: one proposal with its progress,
 * results and actions, its earlier evaluations, the revision form, and the .docx drop zone.
 */

export const DOCX_ACCEPT = '.docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document';

export function DocxDropzone({ id, file, onFile }: { id: string; file: File | null; onFile: (file: File | null) => void }) {
    const input = useRef<HTMLInputElement>(null);
    const [dragging, setDragging] = useState(false);

    const onDrop = (e: DragEvent) => {
        e.preventDefault();
        setDragging(false);
        const dropped = e.dataTransfer.files[0];
        if (dropped) onFile(dropped);
    };

    return (
        <>
            <button
                type="button"
                onClick={() => input.current?.click()}
                onDragOver={(e) => {
                    e.preventDefault();
                    setDragging(true);
                }}
                onDragLeave={() => setDragging(false)}
                onDrop={onDrop}
                className={cn(
                    'flex flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed px-4 py-8 text-center transition-colors',
                    dragging ? 'border-primary bg-accent' : 'hover:bg-accent/50',
                )}
            >
                <Upload className="text-muted-foreground size-6" />
                {file ? (
                    <span className="text-sm font-medium break-all">
                        {file.name} <span className="text-muted-foreground">({formatBytes(file.size)})</span>
                    </span>
                ) : (
                    <span className="text-muted-foreground text-sm">Drag a .docx file here, or click to browse</span>
                )}
            </button>
            <input ref={input} id={id} type="file" accept={DOCX_ACCEPT} className="hidden" onChange={(e) => onFile(e.target.files?.[0] ?? null)} />
        </>
    );
}

export function ProposalItem({
    proposal: p,
    busy,
    onWithdraw,
    onRevise,
}: {
    proposal: Proposal;
    busy: boolean;
    onWithdraw: () => void;
    onRevise: () => void;
}) {
    return (
        <li className="py-4 first:pt-0 last:pb-0">
            {/* Phones: title and details first, then the status and actions; wider screens: side by side. */}
            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div className="min-w-0 flex-1">
                    <p className="font-medium break-words">
                        {p.title}
                        {p.revision > 1 && (
                            <span className="bg-secondary ml-2 rounded px-1.5 py-0.5 align-middle text-xs font-semibold">Revision {p.revision}</span>
                        )}
                    </p>
                    <p className="text-muted-foreground mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs">
                        <span>Submitted {formatDate(p.submitted_at ?? p.created_at)}</span>
                        {p.office && <span title={p.office.name}>{p.office.code}</span>}
                        {p.budget !== null && <span>Budget {formatPeso(p.budget)}</span>}
                        {p.scorer && <span>Scorer: {p.scorer.name}</span>}
                        <a
                            href={apiUrl(`/proposals/${p.id}/file`)}
                            target="_blank"
                            rel="noopener"
                            className="inline-flex items-center gap-1 hover:underline"
                        >
                            <FileText className="size-3.5" /> {p.original_filename}
                        </a>
                    </p>
                </div>
                <div className="flex items-center gap-2">
                    {p.stage ? <StageBadge stage={p.stage} /> : <StatusBadge status={p.status} />}
                    {p.status === 'pending' && (
                        <Button variant="ghost" size="sm" disabled={busy} onClick={onWithdraw} title="Withdraw this proposal">
                            <Undo2 className="size-4" /> Withdraw
                        </Button>
                    )}
                </div>
            </div>

            {p.progress && (
                <div className="bg-muted/30 mt-3 rounded-lg border px-4 py-3">
                    <ProposalProgress steps={p.progress} />
                </div>
            )}

            {p.status === 'rejected' && (
                <div className="mt-3 rounded-lg border border-red-200 bg-red-50 p-3 text-red-900 dark:border-red-900 dark:bg-red-950 dark:text-red-100">
                    <p className="text-sm font-medium">The GAD scorer did not accept this proposal for scoring.</p>
                    {p.rejection_text && <p className="mt-1 text-sm whitespace-pre-line">{p.rejection_text}</p>}
                    <div className="mt-2 flex flex-wrap items-center gap-3">
                        {p.rejected_at && <span className="text-xs opacity-80">Returned {formatDate(p.rejected_at)}</span>}
                        <Button size="sm" className="ml-auto" onClick={onRevise}>
                            <FilePen className="size-4" /> Submit revision
                        </Button>
                    </div>
                </div>
            )}

            {p.status === 'finished' && (
                <div data-tour="sender-results" className="bg-muted/50 mt-3 rounded-lg p-3">
                    <div className="flex flex-wrap items-center gap-3">
                        <p className="text-lg font-semibold tabular-nums">
                            {formatScore(p.total_score)} <span className="text-muted-foreground text-sm font-normal">/ {MAX_TOTAL}</span>
                        </p>
                        <RatingBadge rating={p.rating} />
                        <span className="text-muted-foreground text-xs">Returned {formatDate(p.returned_at)}</span>
                        <div className="ml-auto flex flex-wrap gap-2">
                            <Button variant="outline" size="sm" asChild>
                                <Link to={`/proposals/${p.id}/results`}>
                                    <ListChecks className="size-4" /> Results
                                </Link>
                            </Button>
                            <EvaluationDownloads
                                baseUrl={`/proposals/${p.id}`}
                                hasScoreForm={p.has_graded_excel}
                                hasReviewedDocument={p.has_reviewed_document}
                            />
                            <Button variant={needsRevision(p.rating) ? 'default' : 'outline'} size="sm" onClick={onRevise}>
                                <FilePen className="size-4" /> Submit revision
                            </Button>
                        </div>
                    </div>
                    {p.gad_remark && <GadRemark className="bg-background dark:bg-background mt-3" remark={p.gad_remark} />}
                    {p.gad_attribution_percent !== null && (
                        <p className="text-muted-foreground mt-2 text-xs">
                            GAD budget attribution: <span className="text-foreground font-medium">{p.gad_attribution_percent}%</span>
                            {p.gad_budget !== null && (
                                <>
                                    {' '}
                                    ({formatPeso(p.gad_budget)} of {formatPeso(p.budget)})
                                </>
                            )}
                        </p>
                    )}
                    {needsRevision(p.rating) && (
                        <p className="mt-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100">
                            This proposal did not pass the GAD test (score below 8). Revise it using the evaluator's comments and recommendations in
                            the results, then submit the revised document for another evaluation.
                        </p>
                    )}
                    {p.scoring_notes && <p className="mt-2 border-l-2 pl-3 text-sm whitespace-pre-line">{p.scoring_notes}</p>}
                </div>
            )}

            <HistoryToggle proposal={p} />
            {p.revisions && p.revisions.length > 0 && <RevisionHistory proposal={p} />}
        </li>
    );
}

/** The proposal's history (submitted, accepted, returned, revised...), loaded when opened. */
function HistoryToggle({ proposal }: { proposal: Proposal }) {
    const [open, setOpen] = useState(false);

    return (
        <Collapsible open={open} onOpenChange={setOpen} className="mt-3">
            <CollapsibleTrigger className="text-muted-foreground hover:text-foreground flex items-center gap-1 text-xs font-medium">
                <ChevronRight className={cn('size-3.5 transition-transform', open && 'rotate-90')} />
                <Clock className="size-3.5" /> History
            </CollapsibleTrigger>
            <CollapsibleContent>
                {open && <ProposalHistory proposalId={proposal.id} version={`${proposal.status}-${proposal.revision}`} className="mt-3 pl-2" />}
            </CollapsibleContent>
        </Collapsible>
    );
}

export function RevisionHistory({ proposal }: { proposal: Proposal }) {
    const [open, setOpen] = useState(false);
    const revisions = proposal.revisions ?? [];

    return (
        <Collapsible open={open} onOpenChange={setOpen} className="mt-3">
            <CollapsibleTrigger className="text-muted-foreground hover:text-foreground flex items-center gap-1 text-xs font-medium">
                <ChevronRight className={cn('size-3.5 transition-transform', open && 'rotate-90')} />
                <History className="size-3.5" /> Earlier evaluations ({revisions.length})
            </CollapsibleTrigger>
            <CollapsibleContent>
                <ul className="mt-2 grid gap-2">
                    {revisions.map((r) => (
                        <li key={r.id} className="rounded-md border px-3 py-2 text-xs">
                            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <span className="font-semibold">
                                    Revision {r.revision}
                                    {r.kind === 'rescore' && <span className="font-normal"> · result before re-scoring</span>}
                                </span>
                                <span className="tabular-nums">
                                    {formatScore(r.total_score)} / {MAX_TOTAL}
                                </span>
                                <RatingBadge rating={r.rating} />
                                <span className="text-muted-foreground">Returned {formatDate(r.returned_at)}</span>
                                {r.scorer && <span className="text-muted-foreground">by {r.scorer.name}</span>}
                                <span className="ml-auto flex gap-3">
                                    <a
                                        href={apiUrl(`/proposals/${proposal.id}/revisions/${r.id}/file`)}
                                        target="_blank"
                                        rel="noopener"
                                        className="inline-flex items-center gap-1 hover:underline"
                                    >
                                        <FileText className="size-3.5" /> Document
                                    </a>
                                    {r.has_reviewed_document && (
                                        <a
                                            href={apiUrl(`/proposals/${proposal.id}/revisions/${r.id}/reviewed`)}
                                            className="inline-flex items-center gap-1 hover:underline"
                                        >
                                            <Download className="size-3.5" /> Proposal with GAD comment
                                        </a>
                                    )}
                                    {r.has_graded_excel && (
                                        <a
                                            href={apiUrl(`/proposals/${proposal.id}/revisions/${r.id}/graded`)}
                                            className="inline-flex items-center gap-1 hover:underline"
                                        >
                                            <Download className="size-3.5" /> GAD Score Form
                                        </a>
                                    )}
                                </span>
                            </div>
                            {r.scoring_notes && <p className="text-muted-foreground mt-1 whitespace-pre-line">{r.scoring_notes}</p>}
                            {r.kind === 'rescore' && r.reason && (
                                <p className="mt-1 text-amber-800 dark:text-amber-300">The GAD scorer re-scored it: {r.reason}</p>
                            )}
                        </li>
                    ))}
                </ul>
            </CollapsibleContent>
        </Collapsible>
    );
}

export function ReviseDialog({
    proposal,
    maxUploadKb,
    onClose,
    onSubmitted,
}: {
    proposal: Proposal | null;
    maxUploadKb: number;
    onClose: () => void;
    onSubmitted: () => void;
}) {
    return (
        <Dialog open={proposal !== null} onOpenChange={(isOpen) => !isOpen && onClose()}>
            <DialogContent>
                {proposal && <ReviseForm key={proposal.id} proposal={proposal} maxUploadKb={maxUploadKb} onSubmitted={onSubmitted} />}
            </DialogContent>
        </Dialog>
    );
}

export function ReviseForm({ proposal, maxUploadKb, onSubmitted }: { proposal: Proposal; maxUploadKb: number; onSubmitted: () => void }) {
    const { success } = useFlash();
    const confirm = useConfirm();
    const { data, setData, post, processing, errors, progress } = useForm<{ title: string; budget: string; file: File | null }>({
        title: proposal.title,
        budget: proposal.budget !== null ? String(proposal.budget) : '',
        file: null,
    });

    const submit: FormEventHandler = async (e) => {
        e.preventDefault();
        const ok = await confirm({
            title: `Submit a revised version of "${proposal.title}"?`,
            description: 'The GAD office evaluates the new document again. The earlier version and its result stay in your revision history.',
            confirmLabel: 'Submit revision',
        });
        if (!ok) return;
        post<{ message: string }>(`/sender/proposals/${proposal.id}/revisions`, {
            forceFormData: true,
            onSuccess: (res) => {
                success(res.data.message);
                onSubmitted();
            },
        });
    };

    return (
        <form onSubmit={submit} className="grid gap-4">
            <DialogHeader>
                <DialogTitle>Submit revision {proposal.revision + 1}</DialogTitle>
                <DialogDescription>
                    Upload the revised .docx (up to {Math.round(maxUploadKb / 1024)} MB). The current evaluation is kept in the proposal's history and
                    the revised document is evaluated again.
                </DialogDescription>
            </DialogHeader>
            <div className="grid gap-2">
                <Label htmlFor="revise-title">Proposal title</Label>
                <Input id="revise-title" value={data.title} onChange={(e) => setData('title', e.target.value)} maxLength={255} required />
                <InputError message={errors.title} />
            </div>
            <div className="grid gap-2 sm:w-56">
                <Label htmlFor="revise-budget">Proposed budget (PHP)</Label>
                <Input
                    id="revise-budget"
                    type="number"
                    inputMode="decimal"
                    min={0}
                    step="0.01"
                    value={data.budget}
                    onChange={(e) => setData('budget', e.target.value)}
                    required
                />
                <InputError message={errors.budget} />
            </div>
            <div className="grid gap-2">
                <Label htmlFor="revise-file">Revised document</Label>
                <DocxDropzone id="revise-file" file={data.file} onFile={(file) => setData('file', file)} />
                <InputError message={errors.file} />
            </div>
            {progress !== null && (
                <div className="bg-muted h-1.5 overflow-hidden rounded-full" aria-label="Upload progress">
                    <div className="bg-primary h-full transition-all" style={{ width: `${progress}%` }} />
                </div>
            )}
            <InputError message={errors.form} />
            <DialogFooter className="gap-2">
                <DialogClose asChild>
                    <Button type="button" variant="outline">
                        Cancel
                    </Button>
                </DialogClose>
                <Button type="submit" disabled={processing || !data.file}>
                    {processing && <LoaderCircle className="size-4 animate-spin" />}
                    Submit revision
                </Button>
            </DialogFooter>
        </form>
    );
}
