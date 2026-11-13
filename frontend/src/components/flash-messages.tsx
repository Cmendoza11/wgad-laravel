import { useFlash } from '@/contexts/flash';
import { AlertCircle, CheckCircle2, X } from 'lucide-react';

/**
 * The page-level success / error banner (see contexts/flash).
 */
export function FlashMessages() {
    const { flash, dismiss } = useFlash();
    if (!flash) return null;

    const isError = flash.type === 'error';

    return (
        <div
            role={isError ? 'alert' : 'status'}
            className={
                isError
                    ? 'mx-4 mt-4 flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 shadow-xs md:mx-6 dark:border-red-900 dark:bg-red-950 dark:text-red-200'
                    : 'mx-4 mt-4 flex items-start gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 shadow-xs md:mx-6 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200'
            }
        >
            {isError ? <AlertCircle className="mt-0.5 size-4 shrink-0" /> : <CheckCircle2 className="mt-0.5 size-4 shrink-0" />}
            <span className="flex-1">{flash.message}</span>
            <button type="button" onClick={dismiss} aria-label="Dismiss" className="opacity-60 hover:opacity-100">
                <X className="size-4" />
            </button>
        </div>
    );
}
