import { cn } from '@/lib/utils';
import { type Paginated } from '@/types';

/** Page number in one of Laravel's paginator links (…?page=3). */
function pageOf(url: string): number | null {
    const page = new URL(url, window.location.origin).searchParams.get('page');
    return page ? Number(page) : null;
}

export function Pagination<T>({ page, onPage }: { page: Paginated<T>; onPage: (page: number) => void }) {
    if (page.last_page <= 1) {
        return page.total > 0 ? <p className="text-muted-foreground px-1 text-sm">{page.total} result(s)</p> : null;
    }

    return (
        <div className="flex flex-col items-center justify-between gap-3 px-1 sm:flex-row">
            <p className="text-muted-foreground text-sm">
                Showing {page.from}–{page.to} of {page.total}
            </p>
            <nav className="flex flex-wrap gap-1" aria-label="Pagination">
                {page.links.map((link, i) => {
                    const label = link.label.replace('&laquo;', '‹').replace('&raquo;', '›');
                    const target = link.url ? pageOf(link.url) : null;
                    return (
                        <button
                            key={i}
                            type="button"
                            disabled={target === null || link.active}
                            aria-current={link.active ? 'page' : undefined}
                            onClick={() => target !== null && onPage(target)}
                            className={cn(
                                'h-8 min-w-8 cursor-pointer rounded-md border px-2.5 text-center text-sm font-medium shadow-xs transition-colors',
                                link.active ? 'bg-primary text-primary-foreground border-primary' : 'bg-background hover:bg-accent',
                                target === null && 'pointer-events-none opacity-40',
                            )}
                        >
                            {label}
                        </button>
                    );
                })}
            </nav>
        </div>
    );
}
