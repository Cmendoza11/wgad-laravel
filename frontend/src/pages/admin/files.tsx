import { FilterBar, NativeSelect, SearchInput } from '@/components/filter-bar';
import { Head } from '@/components/head';
import { PageHeader } from '@/components/page-header';
import { PageState } from '@/components/page-state';
import { Pagination } from '@/components/pagination';
import { StatusBadge } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { useApi } from '@/hooks/use-api';
import AppLayout from '@/layouts/app-layout';
import { api, apiUrl, errorMessage } from '@/lib/api';
import { formatBytes, formatDate, formatScore } from '@/lib/gad';
import { cn } from '@/lib/utils';
import { type Paginated, type ProposalStatus } from '@/types';
import { ChevronRight, Download, FileCheck2, FileSpreadsheet, FileText, Folder, FolderOpen, HardDrive, LoaderCircle } from 'lucide-react';
import { useState } from 'react';
import { useSearchParams } from 'react-router';

type FileKind = 'proposal' | 'reviewed' | 'score_form';

interface StoredFile {
    kind: FileKind;
    label: string;
    name: string;
    size: number | null;
    url: string;
}

interface Version {
    revision: number;
    /** e.g. "Version 2", or "Version 1 (before re-score 1)" for the result a re-score replaced. */
    label: string;
    kind: 'revision' | 'rescore' | 'current';
    reason: string | null;
    current: boolean;
    submitted_at: string | null;
    returned_at: string | null;
    total_score: number | null;
    files: StoredFile[];
}

interface ProposalFolder {
    id: number;
    title: string;
    status: ProposalStatus;
    proponent: string | null;
    office: { id: number; name: string; code: string | null } | null;
    folder: string;
    submitted_at: string | null;
    versions: Version[];
}

interface YearFolder {
    year: number;
    count: number;
    offices: { id: number | null; name: string; code: string | null; count: number }[];
}

interface FilesData {
    folders: YearFolder[];
    proposals: Paginated<ProposalFolder>;
}

const FILE_ICONS: Record<FileKind, typeof FileText> = { proposal: FileText, reviewed: FileCheck2, score_form: FileSpreadsheet };

const STATUSES: { value: ProposalStatus; label: string }[] = [
    { value: 'pending', label: 'Pending' },
    { value: 'now_grading', label: 'Now grading' },
    { value: 'finished', label: 'Finished' },
    { value: 'rejected', label: 'Rejected' },
];

/**
 * Admin → File Manager: every file kept for a proposal (each version's document, the reviewed document with the GAD
 * comment, and the GAD Score Form), organised by year → college/office → proposal → version. Read and download only.
 */
export default function FileManager() {
    const [params, setParams] = useSearchParams();
    const filters = Object.fromEntries(params) as { year?: string; office_id?: string; status?: string; search?: string; page?: string };
    const query = params.toString();
    const { data, error, reload } = useApi<FilesData>(`/admin/files${query ? `?${query}` : ''}`);
    const [zipping, setZipping] = useState<string | null>(null);
    const [zipError, setZipError] = useState<string | null>(null);

    const apply = (next: Record<string, string | number | null | undefined>) => {
        const merged = { ...filters, page: undefined, ...next };
        setParams(new URLSearchParams(Object.entries(merged).filter(([, v]) => v !== undefined && v !== null && v !== '') as [string, string][]), {
            replace: true,
        });
    };
    const openFolder = (year?: number, officeId?: number | null) => apply({ year, office_id: officeId === undefined ? undefined : (officeId ?? 0) });

    /** Downloads as a file, and shows the server's reason instead of a JSON page when the folder cannot be zipped. */
    const downloadZip = async (key: string, zipParams: Record<string, string | number | undefined>) => {
        setZipping(key);
        setZipError(null);
        try {
            const clean = Object.fromEntries(Object.entries(zipParams).filter(([, v]) => v !== undefined && v !== ''));
            const res = await api.get<Blob>('/admin/files/archive', { params: clean, responseType: 'blob' });
            const name = /filename="?([^";]+)"?/.exec(res.headers['content-disposition'] ?? '')?.[1] ?? 'WGAD-files.zip';
            const link = document.createElement('a');
            link.href = URL.createObjectURL(res.data);
            link.download = name;
            link.click();
            URL.revokeObjectURL(link.href);
        } catch (err) {
            const body = (err as { response?: { data?: Blob } }).response?.data;
            const parsed =
                body instanceof Blob
                    ? await body
                          .text()
                          .then((t) => JSON.parse(t) as { errors?: { archive?: string[] } })
                          .catch(() => null)
                    : null;
            setZipError(parsed?.errors?.archive?.[0] ?? errorMessage(err));
        } finally {
            setZipping(null);
        }
    };

    const selectedYear = filters.year ? Number(filters.year) : undefined;
    const selectedOffice = filters.office_id !== undefined ? Number(filters.office_id) : undefined;
    const yearFolder = data?.folders.find((f) => f.year === selectedYear);
    const officeFolder = yearFolder?.offices.find((o) => (o.id ?? 0) === selectedOffice);
    const total = data?.folders.reduce((sum, f) => sum + f.count, 0) ?? 0;

    return (
        <AppLayout breadcrumbs={[{ title: 'File Manager', href: '/admin/files' }]}>
            <Head title="File Manager" />
            <div className="mx-auto flex w-full max-w-7xl flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    eyebrow="Monitoring"
                    title="File Manager"
                    description="Every proposal document, reviewed document and GAD Score Form, organised by year, college/office, proposal and version. Download single files or whole folders as a ZIP."
                />

                <div className="grid gap-6 lg:grid-cols-[260px_minmax(0,1fr)]">
                    <Card className="h-fit p-2">
                        <nav aria-label="Folders" className="flex flex-col gap-0.5 text-sm">
                            <FolderButton icon={HardDrive} label="All files" count={total} active={!selectedYear} onClick={() => openFolder()} />
                            {data?.folders.map((y) => (
                                <div key={y.year}>
                                    <FolderButton
                                        icon={selectedYear === y.year ? FolderOpen : Folder}
                                        label={String(y.year)}
                                        count={y.count}
                                        active={selectedYear === y.year && selectedOffice === undefined}
                                        onClick={() => openFolder(y.year)}
                                    />
                                    {selectedYear === y.year &&
                                        y.offices.map((o) => (
                                            <FolderButton
                                                key={o.id ?? 0}
                                                nested
                                                icon={Folder}
                                                label={o.code ?? o.name}
                                                title={o.name}
                                                count={o.count}
                                                active={selectedOffice === (o.id ?? 0)}
                                                onClick={() => openFolder(y.year, o.id)}
                                            />
                                        ))}
                                </div>
                            ))}
                        </nav>
                    </Card>

                    <div className="flex min-w-0 flex-col gap-4">
                        <Card className="gap-3 p-4">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <p className="text-muted-foreground flex flex-wrap items-center gap-1 text-sm" aria-label="Current folder">
                                    <button type="button" className="hover:text-foreground" onClick={() => openFolder()}>
                                        All files
                                    </button>
                                    {selectedYear && (
                                        <>
                                            <ChevronRight className="size-3.5" />
                                            <button type="button" className="hover:text-foreground" onClick={() => openFolder(selectedYear)}>
                                                {selectedYear}
                                            </button>
                                        </>
                                    )}
                                    {officeFolder && (
                                        <>
                                            <ChevronRight className="size-3.5" />
                                            <span className="text-foreground font-medium">{officeFolder.name}</span>
                                        </>
                                    )}
                                </p>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={zipping !== null || !data?.proposals.total}
                                    onClick={() =>
                                        downloadZip('folder', {
                                            year: filters.year,
                                            office_id: filters.office_id,
                                            status: filters.status,
                                            search: filters.search,
                                        })
                                    }
                                >
                                    {zipping === 'folder' ? <LoaderCircle className="size-4 animate-spin" /> : <Download className="size-4" />}
                                    Download folder (.zip)
                                </Button>
                            </div>
                            <FilterBar>
                                <SearchInput value={filters.search} onSearch={(v) => apply({ search: v })} placeholder="Search title or proponent" />
                                <NativeSelect label="Any status" value={filters.status} options={STATUSES} onChange={(v) => apply({ status: v })} />
                            </FilterBar>
                            {zipError && (
                                <p role="alert" className="text-sm text-red-600 dark:text-red-400">
                                    {zipError}
                                </p>
                            )}
                        </Card>

                        {!data ? (
                            <PageState error={error} onRetry={() => reload()} />
                        ) : data.proposals.data.length === 0 ? (
                            <Card className="text-muted-foreground p-10 text-center text-sm">No proposals in this folder.</Card>
                        ) : (
                            <>
                                {data.proposals.data.map((p) => (
                                    <Card key={p.id} className="gap-0 overflow-hidden p-0">
                                        <div className="flex flex-wrap items-start justify-between gap-3 border-b px-5 py-4">
                                            <div className="min-w-0">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <FolderOpen className="text-primary size-4 shrink-0" />
                                                    <h3 className="font-semibold">{p.title}</h3>
                                                    <StatusBadge status={p.status} />
                                                </div>
                                                <p className="text-muted-foreground mt-1 text-xs">
                                                    {p.proponent ?? 'Unknown proponent'} · {p.office?.name ?? 'No college/office'} · submitted{' '}
                                                    {formatDate(p.submitted_at)}
                                                </p>
                                                <p className="text-muted-foreground mt-0.5 font-mono text-[11px] break-all">{p.folder}</p>
                                            </div>
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                disabled={zipping !== null}
                                                onClick={() => downloadZip(`p${p.id}`, { proposal_id: p.id })}
                                            >
                                                {zipping === `p${p.id}` ? (
                                                    <LoaderCircle className="size-4 animate-spin" />
                                                ) : (
                                                    <Download className="size-4" />
                                                )}
                                                .zip
                                            </Button>
                                        </div>
                                        <div className="divide-y">
                                            {[...p.versions].reverse().map((v) => (
                                                <div key={v.label} className="px-5 py-3">
                                                    <p className="mb-2 flex flex-wrap items-center gap-2 text-xs font-medium">
                                                        <Folder className="text-muted-foreground size-3.5" />
                                                        {v.label}
                                                        {v.current && (
                                                            <span className="bg-primary/10 text-primary rounded px-1.5 py-0.5 text-[10px]">
                                                                current
                                                            </span>
                                                        )}
                                                        {v.total_score !== null && (
                                                            <span className="text-muted-foreground font-normal">
                                                                · GAD score {formatScore(v.total_score)}
                                                            </span>
                                                        )}
                                                        {v.returned_at && (
                                                            <span className="text-muted-foreground font-normal">
                                                                · returned {formatDate(v.returned_at)}
                                                            </span>
                                                        )}
                                                    </p>
                                                    {v.files.length === 0 ? (
                                                        <p className="text-muted-foreground pl-5 text-xs">No files kept for this version.</p>
                                                    ) : (
                                                        <ul className="flex flex-col gap-1 pl-5">
                                                            {v.files.map((f) => {
                                                                const Icon = FILE_ICONS[f.kind];
                                                                return (
                                                                    <li
                                                                        key={f.kind}
                                                                        className="hover:bg-muted/50 flex items-center gap-3 rounded-md px-2 py-1.5 text-sm"
                                                                    >
                                                                        <Icon
                                                                            className={cn(
                                                                                'size-4 shrink-0',
                                                                                f.kind === 'score_form' ? 'text-emerald-600' : 'text-blue-600',
                                                                            )}
                                                                        />
                                                                        <span className="min-w-0 flex-1">
                                                                            <span className="block truncate" title={f.name}>
                                                                                {f.name}
                                                                            </span>
                                                                            <span className="text-muted-foreground text-xs">{f.label}</span>
                                                                        </span>
                                                                        <span className="text-muted-foreground hidden text-xs tabular-nums sm:inline">
                                                                            {f.size !== null ? formatBytes(f.size) : ''}
                                                                        </span>
                                                                        <Button size="icon" variant="ghost" asChild>
                                                                            <a
                                                                                href={apiUrl(f.url)}
                                                                                aria-label={`Download ${f.name}`}
                                                                                title="Download"
                                                                            >
                                                                                <Download className="size-4" />
                                                                            </a>
                                                                        </Button>
                                                                    </li>
                                                                );
                                                            })}
                                                        </ul>
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                    </Card>
                                ))}
                                <Pagination page={data.proposals} onPage={(page) => apply({ page })} />
                            </>
                        )}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}

function FolderButton({
    icon: Icon,
    label,
    title,
    count,
    active,
    nested = false,
    onClick,
}: {
    icon: typeof Folder;
    label: string;
    title?: string;
    count: number;
    active: boolean;
    nested?: boolean;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            title={title}
            aria-current={active ? 'true' : undefined}
            onClick={onClick}
            className={cn(
                'flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left',
                nested && 'pl-7',
                active ? 'bg-primary/10 text-primary font-medium' : 'hover:bg-muted',
            )}
        >
            <Icon className="size-4 shrink-0" />
            <span className="min-w-0 flex-1 truncate">{label}</span>
            <span className="text-muted-foreground text-xs tabular-nums">{count}</span>
        </button>
    );
}
