import { FilterBar, NativeSelect, SearchInput, useFilters } from '@/components/filter-bar';
import { Head } from '@/components/head';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { DeleteProposalDialog } from '@/components/scoring/delete-proposal-dialog';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useUser } from '@/contexts/auth';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { apiUrl } from '@/lib/api';
import { formatDate, formatPeso } from '@/lib/gad';
import { type Office, type Paginated, type Proposal } from '@/types';
import { ExternalLink, FileText, Inbox, PenLine, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useNavigate } from 'react-router';

interface ToScoreData {
    proposals: Paginated<Proposal>;
    leafCount: number;
    offices: Office[];
}

type Filters = { search?: string; office_id?: string; progress?: string; sort?: string; page?: string };

const progressOptions = [
    { value: 'not_started', label: 'Not started' },
    { value: 'in_progress', label: 'In progress' },
    { value: 'ready', label: 'All criteria scored' },
];

const sortOptions = [
    { value: 'oldest', label: 'Oldest first' },
    { value: 'title', label: 'Title A–Z' },
];

/**
 * The proposals the scorer has to score now, filtered and paginated on the server; opening one asks first
 * (StartScoringDialog). Returned ones live under Scored proposals.
 */
export default function ScoringIndex() {
    const user = useUser();
    const isAdmin = user.role === 'admin';
    const { filters, query, setFilter, setPage } = useFilters<Filters>();
    const { data, error, reload } = useApi<ToScoreData>(`/scoring${query ? `?${query}` : ''}`);
    const [selected, setSelected] = useState<Proposal | null>(null);
    const [deleting, setDeleting] = useState<Proposal | null>(null);
    const filtered = Boolean(filters.search || filters.office_id || filters.progress);

    return (
        <AppLayout breadcrumbs={[{ title: 'To score', href: '/scoring' }]}>
            <Head title="To score" />
            <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    eyebrow="Evaluation"
                    title={`To score${data ? ` (${data.proposals.total})` : ''}`}
                    description={
                        isAdmin
                            ? 'All proposals currently being graded.'
                            : 'Proposals you accepted under Proposals. Accept or override each AI suggestion; scores save automatically.'
                    }
                />

                <FilterBar>
                    <SearchInput value={filters.search} onSearch={(v) => setFilter('search', v)} placeholder="Search title or proponent" />
                    <NativeSelect
                        label="All colleges & offices"
                        value={filters.office_id}
                        options={(data?.offices ?? []).map((o) => ({ value: String(o.id), label: `${o.code} – ${o.name}` }))}
                        onChange={(v) => setFilter('office_id', v)}
                    />
                    <NativeSelect
                        label="Any progress"
                        value={filters.progress}
                        options={progressOptions}
                        onChange={(v) => setFilter('progress', v)}
                    />
                    <NativeSelect label="Newest first" value={filters.sort} options={sortOptions} onChange={(v) => setFilter('sort', v)} />
                </FilterBar>

                {!data ? (
                    <PageState error={error} onRetry={() => reload()} />
                ) : data.proposals.data.length === 0 ? (
                    <div
                        data-tour="toscore-list"
                        className="text-muted-foreground flex flex-col items-center gap-3 rounded-xl border border-dashed py-16 text-center text-sm"
                    >
                        <span className="bg-muted flex size-12 items-center justify-center rounded-full">
                            <Inbox className="size-6" />
                        </span>
                        {filtered ? (
                            <span>
                                <span className="text-foreground block font-medium">No proposal matches these filters</span>
                                Clear the search or pick other filters.
                            </span>
                        ) : (
                            <span>
                                <span className="text-foreground block font-medium">You're all caught up</span>
                                Nothing to score right now. Proposals you have returned are in Scored proposals.
                            </span>
                        )}
                    </div>
                ) : (
                    <>
                        <ul data-tour="toscore-list" className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                            {data.proposals.data.map((p) => {
                                const scored = p.scored_items ?? 0;
                                const pct = data.leafCount ? Math.round((scored / data.leafCount) * 100) : 0;
                                return (
                                    <li
                                        key={p.id}
                                        className="hover:border-primary/40 bg-card flex flex-col gap-3 rounded-xl border p-4 shadow-xs transition-[border-color,box-shadow] hover:shadow-md"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <p className="font-medium break-words">{p.title}</p>
                                            <StatusBadge status={p.status} />
                                        </div>
                                        <p className="text-muted-foreground text-xs">
                                            From {p.sender?.name}
                                            {p.office && <span title={p.office.name}> ({p.office.code})</span>} · assigned {formatDate(p.assigned_at)}
                                            {p.revision > 1 && ` · revision ${p.revision}`}
                                            {isAdmin && p.scorer && ` · ${p.scorer.name}`}
                                        </p>
                                        <div>
                                            <div className="text-muted-foreground mb-1 flex justify-between text-xs">
                                                <span>Progress</span>
                                                <span className="tabular-nums">
                                                    {scored} / {data.leafCount} items
                                                </span>
                                            </div>
                                            <div className="bg-muted h-2 overflow-hidden rounded-full">
                                                <div
                                                    className="h-full rounded-full bg-gradient-to-r from-violet-500 to-indigo-500 transition-[width]"
                                                    style={{ width: `${pct}%` }}
                                                />
                                            </div>
                                        </div>
                                        <div className="mt-auto flex gap-2">
                                            <Button className="flex-1" onClick={() => setSelected(p)}>
                                                {scored > 0 ? 'Continue scoring' : 'Start scoring'}
                                            </Button>
                                            <Button
                                                variant="outline"
                                                size="icon"
                                                onClick={() => setDeleting(p)}
                                                aria-label={`Delete ${p.title}`}
                                                title="Delete (you can restore it from Recently deleted)"
                                            >
                                                <Trash2 className="size-4" />
                                            </Button>
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                        <Pagination page={data.proposals} onPage={setPage} />
                    </>
                )}

                <StartScoringDialog proposal={selected} leafCount={data?.leafCount ?? 0} onClose={() => setSelected(null)} />
                <DeleteProposalDialog proposal={deleting} onClose={() => setDeleting(null)} onDeleted={() => reload({ silent: true })} />
            </div>
        </AppLayout>
    );
}

/**
 * A look at the proposal before opening the scoresheet, so a click on the card never drops the scorer
 * straight into scoring.
 */
function StartScoringDialog({ proposal, leafCount, onClose }: { proposal: Proposal | null; leafCount: number; onClose: () => void }) {
    const navigate = useNavigate();
    const scored = proposal?.scored_items ?? 0;
    const resuming = scored > 0;

    return (
        <Dialog open={proposal !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-lg">
                {proposal && (
                    <>
                        <DialogHeader>
                            <DialogTitle className="pr-6 break-words">{proposal.title}</DialogTitle>
                            <DialogDescription>
                                {resuming
                                    ? `You have scored ${scored} of ${leafCount} criteria. Continue where you left off?`
                                    : 'Review the proposal details before you start scoring it against the GAD checklist.'}
                            </DialogDescription>
                        </DialogHeader>

                        <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 rounded-lg border p-4 text-sm">
                            <dt className="text-muted-foreground">Proponent</dt>
                            <dd className="break-words">{proposal.sender?.name ?? '—'}</dd>
                            <dt className="text-muted-foreground">College / office</dt>
                            <dd className="break-words">{proposal.office ? `${proposal.office.name} (${proposal.office.code})` : '—'}</dd>
                            <dt className="text-muted-foreground">Proposed budget</dt>
                            <dd>{formatPeso(proposal.budget)}</dd>
                            <dt className="text-muted-foreground">Revision</dt>
                            <dd>{proposal.revision}</dd>
                            <dt className="text-muted-foreground">Submitted</dt>
                            <dd>{formatDate(proposal.submitted_at ?? proposal.created_at)}</dd>
                            <dt className="text-muted-foreground">Assigned to you</dt>
                            <dd>{formatDate(proposal.assigned_at)}</dd>
                            <dt className="text-muted-foreground">Document</dt>
                            <dd className="min-w-0">
                                <a
                                    href={apiUrl(`/proposals/${proposal.id}/file`)}
                                    target="_blank"
                                    rel="noopener"
                                    className="text-primary inline-flex max-w-full items-center gap-1 hover:underline"
                                >
                                    <FileText className="size-3.5 shrink-0" />
                                    <span className="truncate">{proposal.original_filename}</span>
                                    <ExternalLink className="size-3 shrink-0" />
                                </a>
                            </dd>
                        </dl>

                        <p className="text-muted-foreground text-xs">
                            Scores save automatically as you go, so you can leave and continue later. The proposal goes back to the proponent only
                            when you press "Return to proponent".
                        </p>

                        <DialogFooter className="gap-2">
                            <DialogClose asChild>
                                <Button variant="outline">Cancel</Button>
                            </DialogClose>
                            <Button onClick={() => navigate(`/scoring/${proposal.id}`)}>
                                <PenLine className="size-4" /> {resuming ? 'Continue scoring' : 'Start scoring'}
                            </Button>
                        </DialogFooter>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
