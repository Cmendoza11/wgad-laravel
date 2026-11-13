import { FilterBar, NativeSelect, SearchInput, useFilters } from '@/components/filter-bar';
import { Head } from '@/components/head';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { formatDate } from '@/lib/gad';
import { type AuditLog, type Paginated } from '@/types';
import { Printer } from 'lucide-react';
import { Link } from 'react-router';

interface AuditData {
    logs: Paginated<AuditLog>;
    actions: string[];
}

type Filters = { search?: string; action?: string; from?: string; to?: string; page?: string };

export default function AuditLogs() {
    const { filters, query, setFilter, setPage } = useFilters<Filters>();
    const { data, error, reload } = useApi<AuditData>(`/admin/audit-logs${query ? `?${query}` : ''}`);

    const reportQuery = new URLSearchParams(Object.entries(filters).filter(([k, v]) => k !== 'page' && v) as [string, string][]).toString();

    return (
        <AppLayout breadcrumbs={[{ title: 'Audit Logs', href: '/admin/audit-logs' }]}>
            <Head title="Audit Logs" />
            <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    eyebrow="System"
                    title="Audit trail"
                    description="Every login, submission, assignment, scoring and admin change."
                    actions={
                        <Button variant="outline" asChild>
                            <Link to={`/admin/report${reportQuery ? `?${reportQuery}` : ''}`} target="_blank">
                                <Printer className="size-4" /> Print report
                            </Link>
                        </Button>
                    }
                />
                <Card className="overflow-hidden">
                    <div className="bg-muted/30 border-b px-5 py-4">
                        <FilterBar>
                            <SearchInput value={filters.search} onSearch={(v) => setFilter('search', v)} placeholder="Search user or details" />
                            <NativeSelect
                                label="All actions"
                                value={filters.action}
                                options={(data?.actions ?? []).map((a) => ({ value: a, label: a }))}
                                onChange={(v) => setFilter('action', v)}
                            />
                            <label className="text-muted-foreground flex items-center gap-2 text-sm">
                                From
                                <Input type="date" className="w-40" value={filters.from ?? ''} onChange={(e) => setFilter('from', e.target.value)} />
                            </label>
                            <label className="text-muted-foreground flex items-center gap-2 text-sm">
                                To
                                <Input type="date" className="w-40" value={filters.to ?? ''} onChange={(e) => setFilter('to', e.target.value)} />
                            </label>
                        </FilterBar>
                    </div>

                    {!data ? (
                        <PageState error={error} onRetry={() => reload()} />
                    ) : (
                        <>
                            <div className="overflow-x-auto">
                                <table className="data-table">
                                    <thead className="text-muted-foreground border-b text-left text-xs">
                                        <tr>
                                            <th className="py-2 pr-4 font-medium">When</th>
                                            <th className="py-2 pr-4 font-medium">User</th>
                                            <th className="py-2 pr-4 font-medium">Action</th>
                                            <th className="py-2 pr-4 font-medium">Details</th>
                                            <th className="py-2 font-medium">IP</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {data.logs.data.map((log) => (
                                            <tr key={log.id} className="align-top">
                                                <td className="py-2 pr-4 whitespace-nowrap tabular-nums">{formatDate(log.created_at, true)}</td>
                                                <td className="py-2 pr-4">
                                                    {log.user ? (
                                                        <>
                                                            <p>{log.user.name}</p>
                                                            <p className="text-muted-foreground text-xs capitalize">{log.user.role}</p>
                                                        </>
                                                    ) : (
                                                        <span className="text-muted-foreground">System</span>
                                                    )}
                                                </td>
                                                <td className="py-2 pr-4">
                                                    <code className="bg-muted rounded px-1.5 py-0.5 text-xs">{log.action}</code>
                                                </td>
                                                <td className="py-2 pr-4">
                                                    {log.details}
                                                    {log.proposal && (
                                                        <span className="text-muted-foreground block text-xs">Proposal: {log.proposal.title}</span>
                                                    )}
                                                </td>
                                                <td className="text-muted-foreground py-2 text-xs tabular-nums">{log.ip_address ?? '—'}</td>
                                            </tr>
                                        ))}
                                        {data.logs.data.length === 0 && (
                                            <tr>
                                                <td colSpan={5} className="text-muted-foreground py-8 text-center">
                                                    No log entries match these filters.
                                                </td>
                                            </tr>
                                        )}
                                    </tbody>
                                </table>
                            </div>
                            <div className="border-t px-5 py-3">
                                <Pagination page={data.logs} onPage={setPage} />
                            </div>
                        </>
                    )}
                </Card>
            </div>
        </AppLayout>
    );
}
