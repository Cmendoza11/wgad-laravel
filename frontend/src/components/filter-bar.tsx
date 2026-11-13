import { Input } from '@/components/ui/input';
import { Search } from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { useSearchParams } from 'react-router';

/**
 * List filters live in the URL (?search=…&status=…), so they survive reloads and can be shared.
 * Changing a filter goes back to page 1.
 */
export function useFilters<T extends Record<string, string | undefined>>() {
    const [params, setParams] = useSearchParams();
    const filters = Object.fromEntries(params) as T;

    const applyFilters = (next: Record<string, string | number | undefined | null>) => {
        const clean = Object.entries(next).filter(([, v]) => v !== undefined && v !== null && v !== '');
        setParams(new URLSearchParams(clean.map(([k, v]) => [k, String(v)])), { replace: true });
    };

    return {
        filters,
        /** Query string for the API request, e.g. "status=pending&page=2". */
        query: params.toString(),
        setFilter: (key: string, value: string | undefined) => applyFilters({ ...filters, [key]: value, page: undefined }),
        setPage: (page: number) => applyFilters({ ...filters, page }),
    };
}

/**
 * Debounced search box.
 */
export function SearchInput({ value, onSearch, placeholder }: { value?: string; onSearch: (term: string | undefined) => void; placeholder: string }) {
    const [term, setTerm] = useState(value ?? '');
    const first = useRef(true);

    useEffect(() => {
        if (first.current) {
            first.current = false;
            return;
        }
        const t = setTimeout(() => onSearch(term || undefined), 350);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [term]);

    return (
        <div className="relative w-full sm:w-72">
            <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
            <Input value={term} onChange={(e) => setTerm(e.target.value)} placeholder={placeholder} className="pl-9" aria-label={placeholder} />
        </div>
    );
}

export function FilterBar({ children }: { children: ReactNode }) {
    return <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">{children}</div>;
}

export function NativeSelect({
    value,
    onChange,
    label,
    options,
}: {
    value?: string;
    onChange: (value: string) => void;
    label: string;
    options: { value: string; label: string }[];
}) {
    return (
        <select aria-label={label} value={value ?? ''} onChange={(e) => onChange(e.target.value)} className="native-select">
            <option value="">{label}</option>
            {options.map((o) => (
                <option key={o.value} value={o.value}>
                    {o.label}
                </option>
            ))}
        </select>
    );
}
