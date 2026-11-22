import { FilterBar, NativeSelect, SearchInput, useFilters } from '@/components/filter-bar';
import { Head } from '@/components/head';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { RescoreDialog, type RescoreTarget } from '@/components/rescore-dialog';
import { DeleteProposalDialog } from '@/components/scoring/delete-proposal-dialog';
import { StatCard } from '@/components/stat-card';
import { RatingBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { useUser } from '@/contexts/auth';
import { useFlash } from '@/contexts/flash';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { apiUrl } from '@/lib/api';
import { formatDate, formatScore, MAX_TOTAL, ratingLabels } from '@/lib/gad';
import { type GadRating, type Office, type Paginated } from '@/types';
import { CheckCircle2, ChevronDown, Copy, FileSpreadsheet, FileText, Gauge, History, ListChecks, MessageSquareText, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { Link, useNavigate } from 'react-router';

/**
 * One returned evaluation: the current round of a proposal ("current"), an earlier revision of it, or the result it
 * had before the scorer reopened it to score again ("rescore").
 */
interface ScoredRecord {
    kind: 'current' | 'revision' | 'rescore';
    id: number;
    proposal_id: number;
    title: string;
    revision: number;
    proponent: string | null;
    office: Office | null;
    scorer: string | null;
    total_score: number | null;
    rating: GadRating | null;
    gad_remark: string | null;
    returned_at: string | null;
    has_graded_excel: boolean;
    has_reviewed_document: boolean;
    /** Why it was re-scored (rescore rows). */
    rescore_reason: string | null;
    /** The latest evaluation, returned by this scorer: it can be reopened. */
    can_rescore: boolean;
}

interface ScoredData {
    records: Paginated<ScoredRecord>;
    stats: { count: number; average: number | null };
    offices: Office[];
}

type Filters = { search?: string; office_id?: string; rating?: string; from?: string; to?: string; page?: string };

/**
 * Every evaluation the scorer has returned, current and earlier revisions alike, filtered and paginated on the
 * server, with the files of each in a Files menu.
 */
export default function ScoredProposals() {
    const user = useUser();
    const isAdmin = user.role === 'admin';
    const { filters, query, setFilter, setPage } = useFilters<Filters>();
    const { data, error, reload } = useApi<ScoredData>(`/scoring/history${query ? `?${query}` : ''}`);
    const [deleting, setDeleting] = useState<{ id: number; title: string } | null>(null);
    const [rescoring, setRescoring] = useState<RescoreTarget | null>(null);
    const navigate = useNavigate();
    const filtered = Boolean(filters.search || filters.office_id || filters.rating || filters.from || filters.to);

    return (
        <AppLayout breadcrumbs={[{ title: 'Scored proposals', href: '/scoring/history' }]}>
            <Head title="Scored proposals" />
            <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    eyebrow="Evaluation"
                    title="Scored proposals"
                    description={
                        isAdmin
                            ? 'Every returned evaluation, including earlier revisions, with its files.'
                            : 'Every proposal you have scored, including earlier revisions. Open the files of each from the Files menu.'
                    }
                />

                <div className="grid grid-cols-2 gap-3 sm:gap-4">
                    <StatCard
                        label="Scored"
                        value={data?.stats.count ?? '—'}
                        icon={CheckCircle2}
                        tone="emerald"
                        hint="Returned evaluations, incl. earlier revisions"
                    />
                    <StatCard label="Average score" value={formatScore(data?.stats.average ?? null)} icon={Gauge} tone="violet" hint="Out of 20" />
                </div>

                <Card className="overflow-hidden">
                    <div className="bg-muted/30 border-b px-5 py-4">
                        <FilterBar>
                            <SearchInput value={filters.search} onSearch={(v) => setFilter('search', v)} placeholder="Search title or proponent" />
                            <NativeSelect
                                label="All colleges & offices"
                                value={filters.office_id}
                                options={(data?.offices ?? []).map((o) => ({ value: String(o.id), label: `${o.code} – ${o.name}` }))}
                                onChange={(v) => setFilter('office_id', v)}
                            />
                            <NativeSelect
                                label="All ratings"
                                value={filters.rating}
                                options={Object.entries(ratingLabels).map(([value, label]) => ({ value, label }))}
                                onChange={(v) => setFilter('rating', v)}
                            />
                            <label className="text-muted-foreground flex items-center gap-2 text-xs">
                                Returned from
                                <Input
                                    type="date"
                                    className="w-auto"
                                    value={filters.from ?? ''}
                                    onChange={(e) => setFilter('from', e.target.value || undefined)}
                                />
                            </label>
                            <label className="text-muted-foreground flex items-center gap-2 text-xs">
                                to
                                <Input
                                    type="date"
                                    className="w-auto"
                                    value={filters.to ?? ''}
                                    onChange={(e) => setFilter('to', e.target.value || undefined)}
                                />
                            </label>
                        </FilterBar>
                    </div>

                    {!data ? (
                        <PageState error={error} onRetry={() => reload()} />
                    ) : data.records.data.length === 0 ? (
                        <div className="text-muted-foreground flex flex-col items-center gap-3 py-12 text-center text-sm">
                            <span className="bg-muted flex size-12 items-center justify-center rounded-full">
                                <History className="size-6" />
                            </span>
                            {filtered ? (
                                <span>
                                    <span className="text-foreground block font-medium">No evaluation matches these filters</span>
                                    Clear the search or pick other filters.
                                </span>
                            ) : (
                                <span>
                                    <span className="text-foreground block font-medium">No scored proposals yet</span>
                                    Proposals you return to their proponents are kept here.
                                </span>
                            )}
                        </div>
                    ) : (
                        <>
                            <div className="overflow-x-auto">
                                <table className="data-table">
                                    <thead className="text-muted-foreground border-b text-left text-xs">
                                        <tr>
                                            <th className="py-2 pr-4 font-medium">Proposal</th>
                                            <th className="py-2 pr-4 font-medium">Proponent</th>
                                            <th className="py-2 pr-4 text-right font-medium">Score</th>
                                            <th className="py-2 pr-4 font-medium">Rating</th>
                                            <th className="py-2 pr-4 font-medium">Returned</th>
                                            <th className="py-2 font-medium">
                                                <span className="sr-only">Files</span>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {data.records.data.map((r) => (
                                            <tr key={`${r.kind}-${r.id}`}>
                                                <td className="py-3 pr-4">
                                                    {r.kind === 'current' ? (
                                                        <Link to={`/scoring/${r.proposal_id}`} className="font-medium break-words hover:underline">
                                                            {r.title}
                                                        </Link>
                                                    ) : (
                                                        <span className="font-medium break-words">{r.title}</span>
                                                    )}
                                                    <span className="text-muted-foreground mt-0.5 block text-xs">
                                                        Revision {r.revision}
                                                        {r.kind === 'revision' && ' (earlier version)'}
                                                        {r.kind === 'rescore' && ' (before re-score)'}
                                                        {r.office && <span title={r.office.name}> · {r.office.code}</span>}
                                                        {isAdmin && r.scorer && ` · by ${r.scorer}`}
                                                    </span>
                                                    {r.rescore_reason && (
                                                        <span className="mt-1 block text-xs text-amber-800 dark:text-amber-300">
                                                            Re-scored: {r.rescore_reason}
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="py-3 pr-4">{r.proponent}</td>
                                                <td className="py-3 pr-4 text-right whitespace-nowrap tabular-nums">
                                                    {formatScore(r.total_score)} / {MAX_TOTAL}
                                                </td>
                                                <td className="py-3 pr-4">
                                                    <RatingBadge rating={r.rating} />
                                                </td>
                                                <td className="py-3 pr-4 whitespace-nowrap">{formatDate(r.returned_at)}</td>
                                                <td className="py-3 text-right">
                                                    <div className="flex justify-end gap-2">
                                                        {r.can_rescore && (
                                                            <Button
                                                                variant="outline"
                                                                size="sm"
                                                                onClick={() =>
                                                                    setRescoring({ id: r.proposal_id, title: r.title, total_score: r.total_score })
                                                                }
                                                            >
                                                                <History className="size-4" /> Re-score
                                                            </Button>
                                                        )}
                                                        <FilesMenu record={r} onDelete={() => setDeleting({ id: r.proposal_id, title: r.title })} />
                                                    </div>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <div className="border-t px-5 py-3">
                                <Pagination page={data.records} onPage={setPage} />
                            </div>
                        </>
                    )}
                </Card>

                <DeleteProposalDialog proposal={deleting} onClose={() => setDeleting(null)} onDeleted={() => reload({ silent: true })} />
                <RescoreDialog proposal={rescoring} onClose={() => setRescoring(null)} onReopened={(id) => navigate(`/scoring/${id}`)} />
            </div>
        </AppLayout>
    );
}

function FilesMenu({ record: r, onDelete }: { record: ScoredRecord; onDelete: () => void }) {
    const flash = useFlash();
    const base = r.kind === 'current' ? `/proposals/${r.proposal_id}` : `/proposals/${r.proposal_id}/revisions/${r.id}`;

    const copyRemark = async () => {
        if (!r.gad_remark) return;
        try {
            await navigator.clipboard.writeText(r.gad_remark);
            flash.success('GAD comment copied.');
        } catch {
            flash.error('Could not copy the GAD comment.');
        }
    };

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="outline" size="sm" aria-label={`Files of ${r.title}`}>
                    Files <ChevronDown className="size-3.5" />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-60">
                <DropdownMenuItem asChild>
                    <a href={apiUrl(`${base}/file`)} target="_blank" rel="noopener">
                        <FileText /> Proposal document
                    </a>
                </DropdownMenuItem>
                {r.has_graded_excel && (
                    <DropdownMenuItem asChild>
                        <a href={apiUrl(r.kind === 'current' ? `${base}/score-form` : `${base}/graded`)}>
                            <FileSpreadsheet /> GAD Score Form (.xlsx)
                        </a>
                    </DropdownMenuItem>
                )}
                {r.has_reviewed_document && (
                    <DropdownMenuItem asChild>
                        <a href={apiUrl(`${base}/reviewed`)}>
                            <MessageSquareText /> Proposal with GAD comment
                        </a>
                    </DropdownMenuItem>
                )}
                {(r.kind === 'current' || r.gad_remark) && <DropdownMenuSeparator />}
                {r.kind === 'current' && (
                    <DropdownMenuItem asChild>
                        <Link to={`/proposals/${r.proposal_id}/results`}>
                            <ListChecks /> View results
                        </Link>
                    </DropdownMenuItem>
                )}
                {r.gad_remark && (
                    <DropdownMenuItem onSelect={copyRemark}>
                        <Copy /> Copy GAD comment
                    </DropdownMenuItem>
                )}
                {r.kind === 'current' && (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem onSelect={onDelete} className="text-destructive focus:text-destructive [&_svg]:text-destructive">
                            <Trash2 /> Delete proposal
                        </DropdownMenuItem>
                    </>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
