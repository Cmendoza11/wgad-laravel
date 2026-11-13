import { Button } from '@/components/ui/button';
import { AlertTriangle, LoaderCircle } from 'lucide-react';

/** Placeholder while a page's data loads, or the error if it could not be loaded. */
export function PageState({ error, onRetry }: { error?: string | null; onRetry?: () => void }) {
    if (error) {
        return (
            <div className="flex flex-1 flex-col items-center justify-center gap-3 p-10 text-center" role="alert">
                <AlertTriangle className="text-destructive size-8" />
                <p className="text-sm">{error}</p>
                {onRetry && (
                    <Button variant="outline" size="sm" onClick={onRetry}>
                        Try again
                    </Button>
                )}
            </div>
        );
    }

    return (
        <div className="text-muted-foreground flex flex-1 items-center justify-center gap-2 p-10 text-sm" role="status">
            <LoaderCircle className="size-4 animate-spin" /> Loading…
        </div>
    );
}
