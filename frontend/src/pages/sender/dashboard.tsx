import { EvaluationDownloads, GadRemark } from '@/components/gad-remark';
import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { ProposalProgress } from '@/components/proposal-progress';
import { StatCard } from '@/components/stat-card';
import { RatingBadge, StageBadge, StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useConfirm } from '@/contexts/confirm';
import { useFlash } from '@/contexts/flash';
import { useAction } from '@/hooks/use-action';
import { useApi } from '@/hooks/use-api';
import { useAppInfo } from '@/hooks/use-app-info';
import { useForm } from '@/hooks/use-form';
import AppLayout from '@/layouts/app-layout';
import { api, apiUrl, validationErrors } from '@/lib/api';
import { formatBytes, formatDate, formatPeso, formatScore, MAX_TOTAL, needsRevision } from '@/lib/gad';
import { cn } from '@/lib/utils';
import { type Office, type Proposal } from '@/types';
import {
    CheckCircle2,
    ChevronRight,
    Clock,
    Download,
    FilePen,
    FileStack,
    FileText,
    FileUp,
    History,
    Inbox,
    ListChecks,
    LoaderCircle,
    ShieldAlert,
    Sparkles,
    Undo2,
    Upload,
} from 'lucide-react';
import { type DragEvent, type FormEventHandler, useRef, useState } from 'react';
import { Link } from 'react-router';

interface SenderData {
    proposals: Proposal[];
    stats: { total: number; pending: number; now_grading: number; finished: number; rejected: number };
    offices: Office[];
    defaultOfficeId: number | null;
    maxUploadKb: number;
}

const DOCX_ACCEPT = '.docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document';

export default function SenderDashboard() {
    const { data, error, reload } = useApi<SenderData>('/sender/proposals');

    return (
        <AppLayout breadcrumbs={[{ title: 'My Proposals', href: '/sender' }]}>
            <Head title="My Proposals" />
            {!data ? <PageState error={error} onRetry={() => reload()} /> : <Dashboard {...data} onChange={() => reload({ silent: true })} />}
        </AppLayout>
    );
}

function Dashboard({ proposals, stats, offices, defaultOfficeId, maxUploadKb, onChange }: SenderData & { onChange: () => void }) {
    const [revising, setRevising] = useState<Proposal | null>(null);
    const { run, pending } = useAction();
    const confirm = useConfirm();

    const withdraw = async (p: Proposal) => {
        const ok = await confirm({
            title: `Withdraw "${p.title}"?`,
            description: "It is removed from the GAD office's queue. You can submit it again later as a new proposal.",
            confirmLabel: 'Withdraw',
            tone: 'destructive',
        });
        if (!ok) return;
        run(() => api.delete(`/sender/proposals/${p.id}`), onChange);
    };

    const tiles = [
        { label: 'Total submitted', value: stats.total, icon: FileStack, tone: 'violet', hint: 'All your proposals' },
        { label: 'Pending', value: stats.pending, icon: Clock, tone: 'amber', hint: 'Waiting for the scorer to accept' },
        { label: 'Being scored', value: stats.now_grading, icon: LoaderCircle, tone: 'blue', hint: 'Accepted, now scoring or scored' },
        {
            label: 'Finished',
            value: stats.finished,
            icon: CheckCircle2,
            tone: 'emerald',
            hint: `Results available${stats.rejected ? ` · ${stats.rejected} rejected` : ''}`,
        },
    ] as const;

    return (
        <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
            <PageHeader
                eyebrow="Proponent"
                title="My proposals"
                description="Submit project proposals for GAD evaluation, follow their progress and download your results."
            />

            <div data-tour="sender-stats" className="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4">
                {tiles.map((t) => (
                    <StatCard key={t.label} {...t} />
                ))}
            </div>

            <div className="grid gap-6 lg:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
                <SubmitForm offices={offices} defaultOfficeId={defaultOfficeId} maxUploadKb={maxUploadKb} onSubmitted={onChange} />

                <Card data-tour="sender-list">
                    <CardHeader>
                        <CardTitle>Submitted proposals</CardTitle>
                        <CardDescription>
                            Scores appear here once a GAD scorer returns your proposal. You can revise and resubmit it afterwards.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {proposals.length === 0 ? (
                            <div className="text-muted-foreground flex flex-col items-center gap-3 rounded-lg border border-dashed py-12 text-center text-sm">
                                <span className="bg-muted flex size-12 items-center justify-center rounded-full">
                                    <Inbox className="size-6" />
                                </span>
                                <span>
                                    <span className="text-foreground block font-medium">No proposals yet</span>
                                    Submit your first proposal with the form.
                                </span>
                            </div>
                        ) : (
                            <ul className="divide-y">
                                {proposals.map((p) => (
                                    <ProposalItem
                                        key={p.id}
                                        proposal={p}
                                        busy={pending}
                                        onWithdraw={() => withdraw(p)}
                                        onRevise={() => setRevising(p)}
                                    />
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            </div>

            <ReviseDialog
                proposal={revising}
                maxUploadKb={maxUploadKb}
                onClose={() => setRevising(null)}
                onSubmitted={() => {
                    setRevising(null);
                    onChange();
                }}
            />
        </div>
    );
}

function SubmitForm({
    offices,
    defaultOfficeId,
    maxUploadKb,
    onSubmitted,
}: {
    offices: Office[];
    defaultOfficeId: number | null;
    maxUploadKb: number;
    onSubmitted: () => void;
}) {
    const { success } = useFlash();
    const confirm = useConfirm();
    const { aiLocal, aiProvider } = useAppInfo();
    const initialOffice = offices.some((o) => o.id === defaultOfficeId) ? String(defaultOfficeId) : '';
    const { data, setData, post, processing, errors, reset, progress } = useForm<{
        title: string;
        office_id: string;
        budget: string;
        file: File | null;
    }>({
        title: '',
        office_id: initialOffice,
        budget: '',
        file: null,
    });
    const [fileKey, setFileKey] = useState(0);
    const [reading, setReading] = useState(false);
    const [filled, setFilled] = useState<string[]>([]);
    const [fileError, setFileError] = useState<string | null>(null);
    const latestFile = useRef<File | null>(null);

    /**
     * A picked document is checked by the server right away and its title, college/office and budget are filled
     * in. Every value stays editable; a refused file is cleared with the reason shown.
     */
    const pickFile = async (file: File | null) => {
        latestFile.current = file;
        setData('file', file);
        setFilled([]);
        setFileError(null);
        if (!file) return;

        setReading(true);
        try {
            const body = new FormData();
            body.append('file', file);
            const res = await api.post<{ title: string | null; office_id: number | null; budget: number | null }>('/sender/proposals/autofill', body);
            if (latestFile.current !== file) return;

            const done: string[] = [];
            if (res.data.title) {
                setData('title', res.data.title);
                done.push('title');
            }
            if (res.data.office_id && offices.some((o) => o.id === res.data.office_id)) {
                setData('office_id', String(res.data.office_id));
                done.push('college / office');
            }
            if (res.data.budget) {
                setData('budget', String(res.data.budget));
                done.push('budget');
            }
            setFilled(done);
        } catch (e) {
            if (latestFile.current !== file) return;
            const problems = validationErrors(e);
            if (problems?.file) {
                // The server refused the document: do not keep it selected.
                setFileError(problems.file);
                latestFile.current = null;
                setData('file', null);
                setFileKey((k) => k + 1);
            }
        } finally {
            if (latestFile.current === file || latestFile.current === null) setReading(false);
        }
    };

    const submit: FormEventHandler = async (e) => {
        e.preventDefault();
        const office = offices.find((o) => String(o.id) === data.office_id);
        const ok = await confirm({
            title: `Submit "${data.title || 'this proposal'}" to the GAD office?`,
            description: `It is filed under ${office?.name ?? 'the selected college/office'} with a proposed budget of PHP ${data.budget || '0'}. Check the details: once a scorer accepts it, you can no longer withdraw it.`,
            confirmLabel: 'Submit proposal',
        });
        if (!ok) return;
        post<{ message: string }>('/sender/proposals', {
            forceFormData: true,
            onSuccess: (res) => {
                success(res.data.message);
                reset('title', 'budget', 'file');
                setFileKey((k) => k + 1);
                setFilled([]);
                onSubmitted();
            },
        });
    };

    return (
        <Card data-tour="sender-form">
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <FileUp className="size-5" /> Submit a proposal
                </CardTitle>
                <CardDescription>
                    Pick your Word document (.docx, up to {Math.round(maxUploadKb / 1024)} MB): the title, college/office and budget are filled in
                    from it for you.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="grid gap-5">
                    <div data-tour="sender-upload" className="grid gap-2">
                        <Label htmlFor="file">Proposal document</Label>
                        <DocxDropzone id="file" key={fileKey} file={data.file} onFile={pickFile} />
                        {reading && (
                            <p className="text-muted-foreground flex items-center gap-2 text-xs" role="status">
                                <LoaderCircle className="size-3.5 animate-spin" /> Checking the document and reading its details…
                            </p>
                        )}
                        {!reading && data.file && (
                            <p className="flex items-start gap-2 text-xs text-emerald-700 dark:text-emerald-400" role="status">
                                <Sparkles className="mt-0.5 size-3.5 shrink-0" />
                                {filled.length > 0
                                    ? `Filled in from your document: ${filled.join(', ')}. Check the values before submitting.`
                                    : 'The document passed the security check. Fill in the details below.'}
                            </p>
                        )}
                        <InputError message={fileError ?? errors.file} />
                    </div>

                    <div data-tour="sender-details" className="grid gap-5">
                        <div className="grid gap-2">
                            <Label htmlFor="title">Proposal title</Label>
                            <Input
                                id="title"
                                value={data.title}
                                onChange={(e) => setData('title', e.target.value)}
                                placeholder="e.g. Livelihood training for women farmers"
                                maxLength={255}
                                required
                            />
                            <InputError message={errors.title} />
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="office_id">College / office</Label>
                                <Select value={data.office_id} onValueChange={(v) => setData('office_id', v)}>
                                    <SelectTrigger id="office_id">
                                        <SelectValue placeholder="Select…" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {offices.map((o) => (
                                            <SelectItem key={o.id} value={String(o.id)}>
                                                {o.name} ({o.code})
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors.office_id} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="budget">Proposed budget (PHP)</Label>
                                <Input
                                    id="budget"
                                    type="number"
                                    inputMode="decimal"
                                    min={0}
                                    step="0.01"
                                    value={data.budget}
                                    onChange={(e) => setData('budget', e.target.value)}
                                    placeholder="0.00"
                                    required
                                />
                                <InputError message={errors.budget} />
                            </div>
                        </div>
                    </div>

                    <div data-tour="sender-submit" className="grid gap-5">
                        <p className="text-muted-foreground flex gap-2 rounded-md border px-3 py-2 text-xs">
                            <ShieldAlert className="size-4 shrink-0" aria-hidden />
                            <span>
                                Data privacy notice:{' '}
                                {aiLocal
                                    ? "the text of your proposal is read by an AI model running on the university's own server (it is not sent to an outside AI company) to suggest scores,"
                                    : `the text of your proposal is sent to an external AI service (${aiProvider}) to suggest scores,`}{' '}
                                which a GAD scorer then reviews. Remove personal or confidential information that does not need to be evaluated (RA
                                10173, Data Privacy Act of 2012).
                            </span>
                        </p>

                        {progress !== null && (
                            <div className="bg-muted h-1.5 overflow-hidden rounded-full" aria-label="Upload progress">
                                <div className="bg-primary h-full transition-all" style={{ width: `${progress}%` }} />
                            </div>
                        )}

                        <InputError message={errors.form} />
                        <Button type="submit" disabled={processing || reading || !data.file}>
                            {processing && <LoaderCircle className="size-4 animate-spin" />}
                            Submit proposal
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    );
}

function DocxDropzone({ id, file, onFile }: { id: string; file: File | null; onFile: (file: File | null) => void }) {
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

function ProposalItem({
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
            <div className="flex flex-wrap items-start justify-between gap-3">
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

            {p.revisions && p.revisions.length > 0 && <RevisionHistory proposal={p} />}
        </li>
    );
}

function RevisionHistory({ proposal }: { proposal: Proposal }) {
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
                                <span className="font-semibold">Revision {r.revision}</span>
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
                        </li>
                    ))}
                </ul>
            </CollapsibleContent>
        </Collapsible>
    );
}

function ReviseDialog({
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

function ReviseForm({ proposal, maxUploadKb, onSubmitted }: { proposal: Proposal; maxUploadKb: number; onSubmitted: () => void }) {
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
