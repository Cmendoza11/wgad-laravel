import { Head } from '@/components/head';
import { PageState } from '@/components/page-state';
import { useApi } from '@/hooks/use-api';
import { formatDate, formatPeso, formatScore, MAX_TOTAL, ratingLabels, statusLabels } from '@/lib/gad';
import { OfficeBreakdown, RatingDistribution, type DashboardStats } from '@/pages/admin/dashboard';
import { type AuditLog, type Office, type Proposal } from '@/types';
import { Printer } from 'lucide-react';
import { useSearchParams } from 'react-router';

interface ReportData extends DashboardStats {
    institution: { name: string; campus: string; office: string };
    generatedAt: string;
    generatedBy: string;
    proposals: Proposal[];
    logs: AuditLog[];
    filters: { search?: string; action?: string; from?: string; to?: string; office_id?: string };
    officeName: string | null;
}

/**
 * Stand-alone printable page (no app shell) so the browser's print/PDF output is clean.
 * Filters: ?from=&to= (submission dates, also applied to the audit trail), ?office_id=, and the audit log's ?search=&action=.
 */
export default function Report() {
    const [params, setParams] = useSearchParams();
    params.delete('page');
    const query = params.toString();
    const { data, error, reload } = useApi<ReportData>(`/admin/report${query ? `?${query}` : ''}`);
    const offices = useApi<{ offices: Office[] }>('/admin/offices');

    const setFilter = (key: string, value: string) => {
        const next = new URLSearchParams(params);
        if (value) next.set(key, value);
        else next.delete(key);
        setParams(next, { replace: true });
    };

    if (!data) {
        return (
            <div className="flex min-h-screen flex-col bg-white text-neutral-900">
                <Head title="GAD Report" />
                <PageState error={error} onRetry={() => reload()} />
            </div>
        );
    }

    const { institution, kpis, ratings, workload, offices: byOffice, generatedAt, generatedBy, proposals, logs, filters, officeName } = data;
    const period =
        filters.from || filters.to
            ? `${filters.from ? formatDate(filters.from) : 'start'} – ${filters.to ? formatDate(filters.to) : 'today'}`
            : 'All dates';
    const auditFilters = [filters.search && `search: ${filters.search}`, filters.action && `action: ${filters.action}`].filter(Boolean).join(', ');

    return (
        <div className="mx-auto max-w-5xl bg-white p-8 text-sm text-neutral-900 print:p-0">
            <Head title="GAD Report" />
            <style>{`@media print { @page { margin: 14mm; } .no-print { display: none !important; } table { page-break-inside: auto; } tr { page-break-inside: avoid; } }`}</style>

            <div className="no-print mb-6 flex flex-wrap items-end gap-3 rounded-md border border-neutral-200 bg-neutral-50 p-3">
                <label className="grid gap-1 text-xs font-medium">
                    Submitted from
                    <input
                        type="date"
                        value={filters.from ?? ''}
                        onChange={(e) => setFilter('from', e.target.value)}
                        className="h-9 rounded-md border border-neutral-300 bg-white px-2 text-sm"
                    />
                </label>
                <label className="grid gap-1 text-xs font-medium">
                    to
                    <input
                        type="date"
                        value={filters.to ?? ''}
                        onChange={(e) => setFilter('to', e.target.value)}
                        className="h-9 rounded-md border border-neutral-300 bg-white px-2 text-sm"
                    />
                </label>
                <label className="grid gap-1 text-xs font-medium">
                    College / office
                    <select
                        value={filters.office_id ?? ''}
                        onChange={(e) => setFilter('office_id', e.target.value)}
                        className="h-9 rounded-md border border-neutral-300 bg-white px-2 text-sm"
                    >
                        <option value="">All</option>
                        {(offices.data?.offices ?? []).map((o) => (
                            <option key={o.id} value={o.id}>
                                {o.code} – {o.name}
                            </option>
                        ))}
                    </select>
                </label>
                <button
                    type="button"
                    onClick={() => window.print()}
                    className="ml-auto inline-flex h-9 items-center gap-2 rounded-md bg-neutral-900 px-4 text-white hover:bg-neutral-700"
                >
                    <Printer className="size-4" /> Print / Save as PDF
                </button>
            </div>

            <header className="mb-6 border-b pb-4 text-center">
                <p className="text-xs tracking-wide text-neutral-600 uppercase">Republic of the Philippines</p>
                <p className="text-lg font-bold">{institution.name}</p>
                <p className="text-neutral-700">{institution.campus}</p>
                <p className="font-medium">{institution.office}</p>
                <h1 className="mt-3 text-xl font-bold">GAD Proposal Evaluation Report</h1>
                <p className="text-neutral-600">
                    {period} · {officeName ?? 'All colleges and offices'}
                </p>
                <p className="mt-1 text-xs text-neutral-500">
                    Generated {formatDate(generatedAt, true)} by {generatedBy}
                </p>
            </header>

            <section className="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-4">
                {[
                    ['Proposals', kpis.proposals],
                    ['Pending', kpis.pending],
                    ['Grading', kpis.grading],
                    ['Returned', kpis.finished],
                    ['Avg. score', formatScore(kpis.averageScore)],
                    ['Budget (returned)', formatPeso(kpis.totalBudget)],
                    ['GAD-attributable budget', formatPeso(kpis.gadBudget)],
                    ['Avg. turnaround', kpis.averageTurnaroundDays === null ? '—' : `${kpis.averageTurnaroundDays} days`],
                ].map(([label, value]) => (
                    <div key={label} className="rounded border p-3">
                        <p className="text-xs text-neutral-600">{label}</p>
                        <p className="text-lg font-semibold tabular-nums">{value}</p>
                    </div>
                ))}
            </section>

            <section className="mb-6 grid gap-6 sm:grid-cols-2">
                <div>
                    <h2 className="mb-3 font-semibold">HGDG rating distribution</h2>
                    <RatingDistribution ratings={ratings} />
                </div>
                <div>
                    <h2 className="mb-3 font-semibold">Scorer workload</h2>
                    <table className="w-full">
                        <thead className="border-b text-left text-xs text-neutral-600">
                            <tr>
                                <th className="py-1">Scorer</th>
                                <th className="py-1 text-right">Grading</th>
                                <th className="py-1 text-right">Finished</th>
                                <th className="py-1 text-right">Avg.</th>
                            </tr>
                        </thead>
                        <tbody>
                            {workload.map((s) => (
                                <tr key={s.id} className="border-b">
                                    <td className="py-1">{s.name}</td>
                                    <td className="py-1 text-right tabular-nums">{s.in_progress}</td>
                                    <td className="py-1 text-right tabular-nums">{s.finished}</td>
                                    <td className="py-1 text-right tabular-nums">{formatScore(s.average_score)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>

            <section className="mb-6">
                <h2 className="mb-2 font-semibold">By college / office</h2>
                <OfficeBreakdown offices={byOffice} compact />
            </section>

            <section className="mb-6">
                <h2 className="mb-2 font-semibold">Proposals ({proposals.length})</h2>
                {/* Nine columns do not fit a tablet screen: scroll sideways there, print at full width */}
                <div className="overflow-x-auto print:overflow-visible">
                    <table className="w-full">
                        <thead className="border-b text-left text-xs text-neutral-600">
                            <tr>
                                <th className="py-1 pr-2">Title</th>
                                <th className="py-1 pr-2">Office</th>
                                <th className="py-1 pr-2">Proponent</th>
                                <th className="py-1 pr-2">Status</th>
                                <th className="py-1 pr-2 text-right">Score</th>
                                <th className="py-1 pr-2">Rating</th>
                                <th className="py-1 pr-2 text-right">Budget</th>
                                <th className="py-1 pr-2 text-right">GAD</th>
                                <th className="py-1">Submitted</th>
                            </tr>
                        </thead>
                        <tbody>
                            {proposals.map((p) => (
                                <tr key={p.id} className="border-b align-top">
                                    <td className="py-1 pr-2">
                                        {p.title}
                                        {p.revision > 1 && <span className="text-neutral-500"> (rev. {p.revision})</span>}
                                    </td>
                                    <td className="py-1 pr-2">{p.office?.code ?? '—'}</td>
                                    <td className="py-1 pr-2">{p.sender?.name}</td>
                                    <td className="py-1 pr-2">{statusLabels[p.status]}</td>
                                    <td className="py-1 pr-2 text-right tabular-nums">
                                        {p.total_score !== null ? `${formatScore(p.total_score)}/${MAX_TOTAL}` : '—'}
                                    </td>
                                    <td className="py-1 pr-2">{p.rating ? ratingLabels[p.rating] : '—'}</td>
                                    <td className="py-1 pr-2 text-right whitespace-nowrap tabular-nums">{formatPeso(p.budget)}</td>
                                    <td className="py-1 pr-2 text-right whitespace-nowrap tabular-nums">
                                        {p.gad_attribution_percent !== null ? `${formatPeso(p.gad_budget)} (${p.gad_attribution_percent}%)` : '—'}
                                    </td>
                                    <td className="py-1 whitespace-nowrap">{formatDate(p.submitted_at ?? p.created_at)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </section>

            <section>
                <h2 className="mb-2 font-semibold">
                    Audit trail (latest {logs.length}){auditFilters && <span className="font-normal text-neutral-600">: {auditFilters}</span>}
                </h2>
                <table className="w-full">
                    <thead className="border-b text-left text-xs text-neutral-600">
                        <tr>
                            <th className="py-1 pr-2">When</th>
                            <th className="py-1 pr-2">User</th>
                            <th className="py-1 pr-2">Action</th>
                            <th className="py-1">Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        {logs.map((l) => (
                            <tr key={l.id} className="border-b align-top">
                                <td className="py-1 pr-2 whitespace-nowrap tabular-nums">{formatDate(l.created_at, true)}</td>
                                <td className="py-1 pr-2">{l.user?.name ?? 'System'}</td>
                                <td className="py-1 pr-2">{l.action}</td>
                                <td className="py-1">{l.details}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </section>

            <footer className="mt-10 grid grid-cols-2 gap-10 text-center text-xs text-neutral-600 print:mt-16">
                <div>
                    <div className="mx-auto mb-1 w-56 border-t border-neutral-400" />
                    Prepared by
                </div>
                <div>
                    <div className="mx-auto mb-1 w-56 border-t border-neutral-400" />
                    Noted by (GAD Focal Person / Director)
                </div>
            </footer>
        </div>
    );
}
