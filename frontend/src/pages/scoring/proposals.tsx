import { FilterBar, NativeSelect, SearchInput, useFilters } from '@/components/filter-bar';
import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { RatingBadge, StageBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useUser } from '@/contexts/auth';
import { useConfirm } from '@/contexts/confirm';
import { useFlash } from '@/contexts/flash';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { api, apiUrl, errorMessage, validationErrors } from '@/lib/api';
import { formatDate, formatPeso, formatScore, MAX_TOTAL, stageLabels } from '@/lib/gad';
import { cn } from '@/lib/utils';
import { type Office, type Paginated, type Proposal, type ProposalStage } from '@/types';
import {
    ArrowLeft,
    Check,
    CheckCheck,
    ClipboardCheck,
    ExternalLink,
    FileText,
    Inbox,
    ListChecks,
    LoaderCircle,
    type LucideIcon,
    PenLine,
    Send,
    UserRound,
    X,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router';

interface ProposalsData {
    proposals: Paginated<Proposal>;
    counts: Record<ProposalStage | 'all', number>;
    leafCount: number;
    offices: Office[];
    reasons: Reason[];
    /** The main scorer (and admins) can pass proposals to other scorers. */
    canDistribute: boolean;
    scorers: ScorerOption[];
    mainScorerId: number | null;
}

/** GET /scoring/proposals/board: a page of every stage plus the shared lookups. */
type BoardData = Omit<ProposalsData, 'proposals'> & { groups: Record<ProposalStage, Paginated<Proposal>> };

interface ScorerOption {
    id: number;
    name: string;
    open_count: number;
}

interface Reason {
    value: string;
    label: string;
}

type Filters = { search?: string; office_id?: string; sort?: string };

/** The review in order: each proposal moves left to right; rejected ones leave the line. */
const pipeline: ProposalStage[] = ['pending', 'accepted', 'now_scoring', 'scored', 'finished'];

const stageInfo: Record<ProposalStage, string> = {
    pending: 'New proposals waiting for you to accept or reject.',
    accepted: 'Accepted and waiting to be scored.',
    now_scoring: 'Some criteria scored so far.',
    scored: 'Every criterion scored; ready to return to the proponent.',
    finished: 'Returned to the proponent with the GAD Score Form.',
    rejected: 'Sent back to the proponent with a reason; they can submit a revision.',
};

/** One icon per status, so the status cards show no numbers besides their counts. */
const stageIcons: Record<ProposalStage, LucideIcon> = {
    pending: Inbox,
    accepted: CheckCheck,
    now_scoring: PenLine,
    scored: ClipboardCheck,
    finished: Send,
    rejected: X,
};

const sortOptions = [
    { value: 'oldest', label: 'Oldest submission first' },
    { value: 'title', label: 'Title A–Z' },
];

/**
 * The scorer's "Proposals": one status card per stage in the order of the review (pending → accepted → now scoring →
 * scored → finished, and rejected apart). The chosen card lists that stage's proposals with their progress and
 * actions; each row opens a review modal.
 */
export default function ScorerProposals() {
    const { filters, setFilter } = useFilters<Filters>();
    const shared = new URLSearchParams(Object.entries(filters).filter(([, v]) => v) as [string, string][]).toString();
    const [pages, setPages] = useState<Partial<Record<ProposalStage, number>>>({});
    const pageQuery = Object.entries(pages)
        .filter(([, page]) => page && page > 1)
        .map(([stage, page]) => `&pages[${stage}]=${page}`)
        .join('');
    // The whole page in one request: a small page of every stage, the counts and the lookups.
    const { data: meta, error, reload } = useApi<BoardData>(`/scoring/proposals/board?per_page=10${shared ? `&${shared}` : ''}${pageQuery}`);

    useEffect(() => setPages({}), [shared]);
    const [open, setOpen] = useState<Proposal | null>(null);
    // The status tab whose proposals are listed: chosen by the scorer, else the first stage that has work in it.
    const [chosenStage, setActiveStage] = useState<ProposalStage | null>(null);
    const activeStage: ProposalStage = chosenStage ?? [...pipeline, 'rejected' as const].find((stage) => (meta?.counts[stage] ?? 0) > 0) ?? 'pending';
    const [selected, setSelected] = useState<Proposal[]>([]);
    const [transferring, setTransferring] = useState<Proposal[] | null>(null);

    const refresh = () => reload({ silent: true });
    const toggle = (p: Proposal) => setSelected((s) => (s.some((x) => x.id === p.id) ? s.filter((x) => x.id !== p.id) : [...s, p]));

    return (
        <AppLayout breadcrumbs={[{ title: 'Proposals', href: '/scoring/proposals' }]}>
            <Head title="Proposals" />
            <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-5 p-4 md:p-6">
                <PageHeader
                    eyebrow="Evaluation"
                    title="Proposals"
                    description={
                        meta?.canDistribute
                            ? 'Choose a status to list its proposals. Accept or reject new ones, and tick proposals to pass them to other scorers.'
                            : 'Choose a status to list its proposals. Open a pending proposal to accept or reject it.'
                    }
                />

                <Card className="gap-0 py-0">
                    <div role="tablist" aria-label="Review stages" className="grid grid-cols-2 gap-2 p-3 sm:grid-cols-3 xl:grid-cols-6">
                        {[...pipeline, 'rejected' as const].map((stage) => {
                            const Icon = stageIcons[stage];
                            const rejected = stage === 'rejected';
                            const active = stage === activeStage;
                            return (
                                <button
                                    key={stage}
                                    type="button"
                                    role="tab"
                                    id={`tab-${stage}`}
                                    aria-selected={active}
                                    aria-controls="stage-panel"
                                    onClick={() => setActiveStage(stage)}
                                    className={cn(
                                        'flex items-center gap-3 rounded-lg border px-3 py-2.5 text-left transition-colors',
                                        active
                                            ? rejected
                                                ? 'border-red-400 bg-red-50 ring-1 ring-red-400 dark:border-red-700 dark:bg-red-950/60 dark:ring-red-700'
                                                : 'border-primary bg-primary/10 ring-primary ring-1'
                                            : 'hover:bg-muted/50 bg-background',
                                    )}
                                >
                                    <span
                                        className={cn(
                                            'flex size-8 shrink-0 items-center justify-center rounded-full border text-sm font-semibold',
                                            rejected
                                                ? 'border-red-200 bg-red-50 text-red-700 dark:border-red-900 dark:bg-red-950 dark:text-red-300'
                                                : active
                                                  ? 'border-primary bg-primary text-primary-foreground'
                                                  : 'border-primary/30 bg-primary/10 text-primary',
                                        )}
                                    >
                                        <Icon className="size-4" />
                                    </span>
                                    <span className="min-w-0">
                                        <span className="block truncate text-xs font-medium">{stageLabels[stage]}</span>
                                        <span className="block text-xl leading-tight font-semibold tabular-nums">{meta?.counts[stage] ?? '–'}</span>
                                    </span>
                                </button>
                            );
                        })}
                    </div>
                    <div className="bg-muted/30 border-t px-5 py-3">
                        <FilterBar>
                            <SearchInput value={filters.search} onSearch={(v) => setFilter('search', v)} placeholder="Search title or proponent" />
                            <NativeSelect
                                label="All colleges & offices"
                                value={filters.office_id}
                                options={(meta?.offices ?? []).map((o) => ({ value: String(o.id), label: `${o.code} – ${o.name}` }))}
                                onChange={(v) => setFilter('office_id', v)}
                            />
                            <NativeSelect
                                label="Recent activity first"
                                value={filters.sort}
                                options={sortOptions}
                                onChange={(v) => setFilter('sort', v)}
                            />
                        </FilterBar>
                    </div>
                </Card>

                {!meta && <PageState error={error} onRetry={() => reload()} />}

                {meta && (
                    <StageSection
                        key={activeStage}
                        stage={activeStage}
                        group={meta.groups[activeStage]}
                        leafCount={meta.leafCount}
                        canDistribute={meta.canDistribute}
                        selected={selected}
                        onToggle={toggle}
                        onOpen={setOpen}
                        onPage={(page) => setPages((p) => ({ ...p, [activeStage]: page }))}
                    />
                )}

                {meta?.canDistribute && selected.length > 0 && (
                    <div className="bg-background/95 sticky bottom-4 z-20 mx-auto flex items-center gap-3 rounded-full border px-4 py-2 shadow-lg backdrop-blur">
                        <span className="text-sm font-medium tabular-nums">{selected.length} selected</span>
                        <Button size="sm" className="rounded-full" onClick={() => setTransferring(selected)}>
                            <Send className="size-4" /> Pass to scorer
                        </Button>
                        <Button size="sm" variant="ghost" className="rounded-full" onClick={() => setSelected([])}>
                            Clear
                        </Button>
                    </div>
                )}

                <ProposalModal
                    proposal={open}
                    leafCount={meta?.leafCount ?? 0}
                    reasons={meta?.reasons ?? []}
                    onClose={() => setOpen(null)}
                    onChanged={refresh}
                    onTransfer={meta?.canDistribute ? (p) => setTransferring([p]) : undefined}
                />
                <TransferDialog
                    proposals={transferring}
                    scorers={meta?.scorers ?? []}
                    mainScorerId={meta?.mainScorerId ?? null}
                    onClose={() => setTransferring(null)}
                    onDone={() => {
                        setSelected([]);
                        refresh();
                    }}
                />
            </div>
        </AppLayout>
    );
}

/**
 * The proposals of the chosen status, with their progress and actions. Every stage uses the same fixed columns.
 */
function StageSection({
    stage,
    group,
    leafCount,
    canDistribute,
    selected,
    onToggle,
    onOpen,
    onPage,
}: {
    stage: ProposalStage;
    group: Paginated<Proposal>;
    leafCount: number;
    canDistribute: boolean;
    selected: Proposal[];
    onToggle: (p: Proposal) => void;
    onOpen: (p: Proposal) => void;
    onPage: (page: number) => void;
}) {
    const user = useUser();
    const Icon = stageIcons[stage];
    const total = group.total;
    const empty = total === 0;
    const rows = group.data;
    const isSelected = (p: Proposal) => selected.some((x) => x.id === p.id);

    return (
        <Card id="stage-panel" role="tabpanel" aria-labelledby={`tab-${stage}`} className="gap-0 overflow-hidden py-0">
            <div className="flex w-full items-center gap-3 px-5 py-3">
                <span
                    className={cn(
                        'flex size-7 shrink-0 items-center justify-center rounded-full',
                        stage === 'rejected' ? 'bg-red-100 text-red-700 dark:bg-red-950 dark:text-red-300' : 'bg-primary/10 text-primary',
                    )}
                >
                    <Icon className="size-4" />
                </span>
                <span className="font-semibold">{stageLabels[stage]}</span>
                <span className="bg-muted rounded-full px-2 py-0.5 text-xs font-medium tabular-nums">{total}</span>
                <span className="text-muted-foreground hidden truncate text-sm md:inline">· {stageInfo[stage]}</span>
            </div>

            {empty && (
                <p className="text-muted-foreground border-t px-5 py-10 text-center text-sm">No {stageLabels[stage].toLowerCase()} proposals.</p>
            )}

            {!empty && (
                <div className="border-t">
                    {
                        <>
                            <div className="overflow-x-auto">
                                <table className="stage-table w-full min-w-[46rem] table-fixed border-collapse text-sm">
                                    <colgroup>
                                        {canDistribute && <col className="w-12" />}
                                        <col />
                                        <col className="w-52" />
                                        <col className="w-48" />
                                        <col className="w-32" />
                                    </colgroup>
                                    <thead className="bg-muted/30 text-muted-foreground text-left text-xs">
                                        <tr>
                                            {canDistribute && (
                                                <th className="py-2 pl-5" data-tour="inbox-transfer">
                                                    <span className="sr-only">Select</span>
                                                </th>
                                            )}
                                            <th className={cn('py-2 pr-4 font-medium', !canDistribute && 'pl-5')}>Proposal</th>
                                            <th className="py-2 pr-4 font-medium">{stage === 'finished' ? 'GAD score' : 'Progress'}</th>
                                            <th className="py-2 pr-4 font-medium">Last update</th>
                                            <th className="py-2 pr-5">
                                                <span className="sr-only">Action</span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y border-t">
                                        {rows.map((p) => (
                                            <tr
                                                key={p.id}
                                                className={cn('hover:bg-muted/40 cursor-pointer align-middle', isSelected(p) && 'bg-primary/5')}
                                                onClick={() => onOpen(p)}
                                            >
                                                {canDistribute && (
                                                    <td className="stage-select py-3 pl-5" onClick={(e) => e.stopPropagation()}>
                                                        <Checkbox
                                                            aria-label={`Select ${p.title}`}
                                                            checked={isSelected(p)}
                                                            disabled={!p.can_transfer}
                                                            onCheckedChange={() => onToggle(p)}
                                                        />
                                                    </td>
                                                )}
                                                <td className={cn('stage-title py-3 pr-4', !canDistribute && 'pl-5')}>
                                                    <p className="truncate font-medium" title={p.title}>
                                                        {p.title}
                                                        {p.revision > 1 && (
                                                            <span className="bg-secondary ml-2 rounded px-1.5 py-0.5 align-middle text-xs font-semibold">
                                                                Rev {p.revision}
                                                            </span>
                                                        )}
                                                    </p>
                                                    <p className="text-muted-foreground mt-0.5 truncate text-xs">
                                                        {p.sender?.name}
                                                        {p.office && <span title={p.office.name}> · {p.office.code}</span>}
                                                        {user.role === 'admin' && p.scorer && ` · ${p.scorer.name}`}
                                                    </p>
                                                    <DelegationNote proposal={p} />
                                                    {stage === 'rejected' && p.rejection_text && (
                                                        <p className="mt-1 truncate text-xs text-red-700 dark:text-red-300" title={p.rejection_text}>
                                                            {p.rejection_text}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="stage-progress py-3 pr-4">
                                                    <ProgressCell proposal={p} leafCount={leafCount} />
                                                </td>
                                                <td className="stage-updated text-muted-foreground py-3 pr-4 text-xs">
                                                    {formatDate(p.updated_at ?? p.created_at, true)}
                                                </td>
                                                <td className="stage-action py-3 pr-5 text-right">
                                                    <Button
                                                        size="sm"
                                                        variant={stage === 'pending' ? 'default' : 'outline'}
                                                        className="w-24"
                                                        onClick={(e) => {
                                                            e.stopPropagation();
                                                            onOpen(p);
                                                        }}
                                                    >
                                                        {stage === 'pending' ? 'Review' : 'Open'}
                                                    </Button>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            {group.last_page > 1 && (
                                <div className="border-t px-5 py-2.5">
                                    <Pagination page={group} onPage={onPage} />
                                </div>
                            )}
                        </>
                    }
                </div>
            )}
        </Card>
    );
}

/**
 * Who has the proposal when the main scorer shared it out: "With <helper>", or "Scored by <helper>" once submitted back.
 */
function DelegationNote({ proposal: p }: { proposal: Proposal }) {
    if (p.with_helper && p.scorer) {
        return (
            <span className="mt-1 inline-flex items-center gap-1 rounded-full border border-sky-200 bg-sky-50 px-2 py-0.5 text-xs text-sky-800 dark:border-sky-900 dark:bg-sky-950 dark:text-sky-200">
                <UserRound className="size-3" /> With {p.scorer.name}
            </span>
        );
    }
    if (p.helper && p.helper_submitted_at && p.stage !== 'finished') {
        return (
            <span className="mt-1 inline-flex items-center gap-1 rounded-full border border-violet-200 bg-violet-50 px-2 py-0.5 text-xs text-violet-800 dark:border-violet-900 dark:bg-violet-950 dark:text-violet-200">
                <UserRound className="size-3" /> Scored by {p.helper.name}, ready for your review
            </span>
        );
    }
    return null;
}

/**
 * Pass one or many proposals to another scorer (the main scorer shares out the work). Picking yourself takes them back.
 */
function TransferDialog({
    proposals,
    scorers,
    mainScorerId,
    onClose,
    onDone,
}: {
    proposals: Proposal[] | null;
    scorers: ScorerOption[];
    mainScorerId: number | null;
    onClose: () => void;
    onDone: () => void;
}) {
    const flash = useFlash();
    const confirm = useConfirm();
    const [scorerId, setScorerId] = useState<number | null>(null);
    const [note, setNote] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);

    const close = () => {
        if (busy) return;
        setScorerId(null);
        setNote('');
        setErrors({});
        onClose();
    };

    const submit = async () => {
        if (!proposals || scorerId === null) return;
        const target = scorers.find((s) => s.id === scorerId)?.name ?? 'this scorer';
        const what = proposals.length === 1 ? `"${proposals[0].title}"` : `${proposals.length} proposals`;
        const ok = await confirm({
            title: `Pass ${what} to ${target}?`,
            description: `${target} is notified and continues from the scores already saved.`,
            confirmLabel: 'Pass on',
        });
        if (!ok) return;
        setBusy(true);
        setErrors({});
        try {
            const res = await api.post<{ message: string }>('/scoring/proposals/transfer', {
                proposal_ids: proposals.map((p) => p.id),
                scorer_id: scorerId,
                note: note.trim() || null,
            });
            flash.success(res.data.message);
            setBusy(false);
            close();
            onDone();
        } catch (e) {
            setErrors(validationErrors(e) ?? { form: errorMessage(e) });
            setBusy(false);
        }
    };

    const count = proposals?.length ?? 0;

    return (
        <Dialog open={proposals !== null} onOpenChange={(isOpen) => !isOpen && close()}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{count === 1 ? 'Pass this proposal to a scorer' : `Pass ${count} proposals to a scorer`}</DialogTitle>
                    <DialogDescription className="break-words">
                        {count === 1 ? `"${proposals?.[0]?.title}"` : 'The selected proposals'} will move to the scorer's lists. When they finish
                        scoring, they submit it back to you to review and return to the proponent.
                    </DialogDescription>
                </DialogHeader>

                {count > 1 && (
                    <ul className="bg-muted/40 max-h-28 overflow-y-auto rounded-md border px-3 py-2 text-xs">
                        {proposals?.map((p) => (
                            <li key={p.id} className="truncate">
                                {p.title}
                            </li>
                        ))}
                    </ul>
                )}

                <fieldset className="grid gap-2">
                    <legend className="mb-1 text-sm font-medium">Scorer</legend>
                    {scorers.map((s) => (
                        <label
                            key={s.id}
                            className={cn(
                                'flex cursor-pointer items-center gap-2.5 rounded-md border px-3 py-2 text-sm transition-colors',
                                scorerId === s.id ? 'border-primary bg-primary/5' : 'hover:bg-muted/50',
                            )}
                        >
                            <input
                                type="radio"
                                name="scorer"
                                checked={scorerId === s.id}
                                onChange={() => setScorerId(s.id)}
                                className="accent-primary"
                            />
                            <span className="flex-1">
                                {s.name}
                                {s.id === mainScorerId && <span className="text-muted-foreground"> (main scorer: take back)</span>}
                            </span>
                            <span className="text-muted-foreground text-xs tabular-nums">{s.open_count} open</span>
                        </label>
                    ))}
                    {scorers.length <= 1 && (
                        <p className="text-muted-foreground text-xs">No other active scorer yet. An administrator can add one under Users.</p>
                    )}
                    <InputError message={errors.scorer_id ?? errors.proposal_ids} />
                </fieldset>

                <div className="grid gap-2">
                    <Label htmlFor="transfer-note">Note to the scorer (optional)</Label>
                    <Textarea
                        id="transfer-note"
                        rows={2}
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        placeholder="e.g. Please finish these by Friday."
                        maxLength={500}
                    />
                    <InputError message={errors.note ?? errors.form} />
                </div>

                <DialogFooter className="gap-2">
                    <Button variant="outline" onClick={close} disabled={busy}>
                        Cancel
                    </Button>
                    <Button onClick={submit} disabled={busy || scorerId === null}>
                        {busy ? <LoaderCircle className="size-4 animate-spin" /> : <Send className="size-4" />} Pass{' '}
                        {count > 1 ? `${count} proposals` : 'proposal'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function ProgressCell({ proposal: p, leafCount }: { proposal: Proposal; leafCount: number }) {
    if (p.stage === 'finished') {
        return (
            <span className="flex flex-wrap items-center gap-2">
                <span className="text-sm font-medium tabular-nums">
                    {formatScore(p.total_score)} / {MAX_TOTAL}
                </span>
                <RatingBadge rating={p.rating} />
            </span>
        );
    }
    if (p.stage === 'accepted' || p.stage === 'now_scoring' || p.stage === 'scored') {
        const scored = p.scored_items ?? 0;
        const pct = leafCount ? Math.round((scored / leafCount) * 100) : 0;
        return (
            <div className="grid gap-1">
                <span className="text-muted-foreground text-xs tabular-nums">
                    {scored} / {leafCount} criteria
                </span>
                <div className="bg-muted h-1.5 w-32 overflow-hidden rounded-full">
                    <div className="bg-primary h-full rounded-full" style={{ width: `${pct}%` }} />
                </div>
            </div>
        );
    }
    return <span className="text-muted-foreground text-xs">—</span>;
}

/**
 * Details of one proposal and the actions for its stage. Rejecting switches the modal to the reason form.
 */
function ProposalModal({
    proposal: p,
    leafCount,
    reasons,
    onClose,
    onChanged,
    onTransfer,
}: {
    proposal: Proposal | null;
    leafCount: number;
    reasons: Reason[];
    onClose: () => void;
    onChanged: () => void;
    onTransfer?: (proposal: Proposal) => void;
}) {
    const flash = useFlash();
    const confirm = useConfirm();
    const navigate = useNavigate();
    const [view, setView] = useState<'details' | 'reject'>('details');
    const [reason, setReason] = useState('');
    const [note, setNote] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState<'accept' | 'reject' | null>(null);

    const close = () => {
        if (busy) return;
        setView('details');
        setReason('');
        setNote('');
        setErrors({});
        onClose();
    };

    const done = (message: string) => {
        flash.success(message);
        setBusy(null);
        close();
        onChanged();
    };

    const accept = async () => {
        if (!p) return;
        const ok = await confirm({
            title: `Accept "${p.title}"?`,
            description: 'It moves to To score, and the proponent sees that it is being evaluated.',
            confirmLabel: 'Accept',
        });
        if (!ok) return;
        setBusy('accept');
        try {
            const res = await api.post<{ message: string }>(`/scoring/proposals/${p.id}/accept`);
            done(res.data.message);
        } catch (e) {
            setErrors({ form: errorMessage(e) });
            setBusy(null);
        }
    };

    const reject = async () => {
        if (!p) return;
        const ok = await confirm({
            title: `Reject "${p.title}"?`,
            description: 'The proponent is notified with your reason and note, and can submit a revised document.',
            confirmLabel: 'Reject proposal',
            tone: 'destructive',
        });
        if (!ok) return;
        setBusy('reject');
        setErrors({});
        try {
            const res = await api.post<{ message: string }>(`/scoring/proposals/${p.id}/reject`, { reason, note: note.trim() || null });
            done(res.data.message);
        } catch (e) {
            setErrors(validationErrors(e) ?? { form: errorMessage(e) });
            setBusy(null);
        }
    };

    const scoring = p?.stage === 'accepted' || p?.stage === 'now_scoring' || p?.stage === 'scored';

    return (
        <Dialog open={p !== null} onOpenChange={(isOpen) => !isOpen && close()}>
            <DialogContent className="sm:max-w-lg">
                {p && view === 'details' && (
                    <>
                        <DialogHeader>
                            <div className="flex items-center gap-2">{p.stage && <StageBadge stage={p.stage} />}</div>
                            <DialogTitle className="pr-6 break-words">{p.title}</DialogTitle>
                            <DialogDescription>
                                {p.stage === 'pending'
                                    ? 'Check the document, then accept it to start scoring or reject it with a reason for the proponent.'
                                    : 'Proposal details.'}
                            </DialogDescription>
                        </DialogHeader>

                        <dl className="grid grid-cols-[8.5rem_1fr] gap-x-4 gap-y-2 rounded-lg border p-4 text-sm">
                            <dt className="text-muted-foreground">Proponent</dt>
                            <dd className="break-words">{p.sender?.name ?? '—'}</dd>
                            <dt className="text-muted-foreground">College / office</dt>
                            <dd className="break-words">{p.office ? `${p.office.name} (${p.office.code})` : '—'}</dd>
                            <dt className="text-muted-foreground">Proposed budget</dt>
                            <dd>{formatPeso(p.budget)}</dd>
                            <dt className="text-muted-foreground">Revision</dt>
                            <dd>{p.revision}</dd>
                            <dt className="text-muted-foreground">Submitted</dt>
                            <dd>{formatDate(p.submitted_at ?? p.created_at, true)}</dd>
                            {scoring && (
                                <>
                                    <dt className="text-muted-foreground">Progress</dt>
                                    <dd className="tabular-nums">
                                        {p.scored_items ?? 0} / {leafCount} criteria scored
                                    </dd>
                                </>
                            )}
                            {p.stage === 'finished' && (
                                <>
                                    <dt className="text-muted-foreground">GAD score</dt>
                                    <dd className="flex flex-wrap items-center gap-2">
                                        <span className="tabular-nums">
                                            {formatScore(p.total_score)} / {MAX_TOTAL}
                                        </span>
                                        <RatingBadge rating={p.rating} />
                                    </dd>
                                </>
                            )}
                            <dt className="text-muted-foreground">Document</dt>
                            <dd className="min-w-0">
                                <a
                                    href={apiUrl(`/proposals/${p.id}/file`)}
                                    target="_blank"
                                    rel="noopener"
                                    className="text-primary inline-flex max-w-full items-center gap-1 hover:underline"
                                >
                                    <FileText className="size-3.5 shrink-0" />
                                    <span className="truncate">{p.original_filename}</span>
                                    <ExternalLink className="size-3 shrink-0" />
                                </a>
                            </dd>
                        </dl>

                        {p.stage === 'rejected' && p.rejection_text && (
                            <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-900 dark:border-red-900 dark:bg-red-950 dark:text-red-100">
                                <p className="font-medium">Reason sent to the proponent</p>
                                <p className="mt-0.5">{p.rejection_text}</p>
                            </div>
                        )}

                        <InputError message={errors.form} />

                        <DialogFooter className="gap-2">
                            {onTransfer && p.can_transfer && (
                                <Button
                                    variant="ghost"
                                    className="sm:mr-auto"
                                    onClick={() => {
                                        const target = p;
                                        close();
                                        onTransfer(target);
                                    }}
                                    disabled={busy !== null}
                                >
                                    <Send className="size-4" /> Pass to scorer
                                </Button>
                            )}
                            {p.stage === 'pending' ? (
                                <>
                                    <Button variant="outline" onClick={() => setView('reject')} disabled={busy !== null}>
                                        <X className="size-4" /> Reject
                                    </Button>
                                    <Button onClick={accept} disabled={busy !== null}>
                                        {busy === 'accept' ? <LoaderCircle className="size-4 animate-spin" /> : <Check className="size-4" />} Accept
                                    </Button>
                                </>
                            ) : scoring ? (
                                <Button onClick={() => navigate(`/scoring/${p.id}`)}>
                                    <PenLine className="size-4" /> {p.stage === 'accepted' ? 'Start scoring' : 'Continue scoring'}
                                </Button>
                            ) : p.stage === 'finished' ? (
                                <Button variant="outline" asChild>
                                    <Link to={`/proposals/${p.id}/results`}>
                                        <ListChecks className="size-4" /> View results
                                    </Link>
                                </Button>
                            ) : (
                                <Button variant="outline" onClick={close}>
                                    Close
                                </Button>
                            )}
                        </DialogFooter>
                    </>
                )}

                {p && view === 'reject' && (
                    <>
                        <DialogHeader>
                            <DialogTitle>Reject this proposal?</DialogTitle>
                            <DialogDescription className="break-words">
                                "{p.title}" goes back to the proponent without a score. They will see the reason and can submit a revision.
                            </DialogDescription>
                        </DialogHeader>

                        <fieldset className="grid gap-2">
                            <legend className="mb-1 text-sm font-medium">Reason</legend>
                            {reasons.map((r) => (
                                <label
                                    key={r.value}
                                    className={cn(
                                        'flex cursor-pointer items-start gap-2.5 rounded-md border px-3 py-2 text-sm transition-colors',
                                        reason === r.value ? 'border-primary bg-primary/5' : 'hover:bg-muted/50',
                                    )}
                                >
                                    <input
                                        type="radio"
                                        name="reason"
                                        value={r.value}
                                        checked={reason === r.value}
                                        onChange={() => setReason(r.value)}
                                        className="accent-primary mt-0.5"
                                    />
                                    <span>{r.label}</span>
                                </label>
                            ))}
                            <InputError message={errors.reason} />
                        </fieldset>

                        <div className="grid gap-2">
                            <Label htmlFor="reject-note">Note to the proponent {reason === 'other' ? '' : '(optional)'}</Label>
                            <Textarea
                                id="reject-note"
                                rows={3}
                                value={note}
                                onChange={(e) => setNote(e.target.value)}
                                placeholder="e.g. Please attach the full budget table and the monitoring plan."
                                maxLength={1000}
                            />
                            <InputError message={errors.note ?? errors.form} />
                        </div>

                        <DialogFooter className="gap-2">
                            <Button variant="outline" onClick={() => setView('details')} disabled={busy !== null}>
                                <ArrowLeft className="size-4" /> Back
                            </Button>
                            <Button variant="destructive" onClick={reject} disabled={busy !== null || !reason}>
                                {busy === 'reject' ? <LoaderCircle className="size-4 animate-spin" /> : <X className="size-4" />} Reject proposal
                            </Button>
                        </DialogFooter>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
