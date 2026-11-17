import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { AlertTriangle, CircleHelp } from 'lucide-react';
import { createContext, type ReactNode, useCallback, useContext, useRef, useState } from 'react';

export interface ConfirmOptions {
    title: string;
    /** What will happen, in one or two sentences (who is affected, whether it can be undone). */
    description?: ReactNode;
    confirmLabel?: string;
    cancelLabel?: string;
    /** "destructive" for deleting, archiving, rejecting or anything that cannot be taken back. */
    tone?: 'default' | 'destructive';
}

type Confirm = (options: ConfirmOptions) => Promise<boolean>;

const ConfirmContext = createContext<Confirm | null>(null);

/**
 * One confirmation modal for the whole app: every button that changes, sends or deletes something asks first.
 *
 *     const confirm = useConfirm();
 *     if (!(await confirm({ title: 'Delete this office?', tone: 'destructive' }))) return;
 */
export function ConfirmProvider({ children }: { children: ReactNode }) {
    const [options, setOptions] = useState<ConfirmOptions | null>(null);
    const resolver = useRef<((answer: boolean) => void) | null>(null);

    const confirm = useCallback<Confirm>(
        (next) =>
            new Promise<boolean>((resolve) => {
                resolver.current?.(false);
                resolver.current = resolve;
                setOptions(next);
            }),
        [],
    );

    const answer = (value: boolean) => {
        resolver.current?.(value);
        resolver.current = null;
        setOptions(null);
    };

    const destructive = options?.tone === 'destructive';
    const Icon = destructive ? AlertTriangle : CircleHelp;

    return (
        <ConfirmContext.Provider value={confirm}>
            {children}
            <Dialog open={options !== null} onOpenChange={(open) => !open && answer(false)}>
                <DialogContent className="sm:max-w-md" onOpenAutoFocus={(e) => e.preventDefault()}>
                    <DialogHeader>
                        <div className="flex items-start gap-3">
                            <span
                                className={cn(
                                    'flex size-9 shrink-0 items-center justify-center rounded-full',
                                    destructive ? 'bg-red-100 text-red-600 dark:bg-red-950 dark:text-red-400' : 'bg-primary/10 text-primary',
                                )}
                            >
                                <Icon className="size-5" />
                            </span>
                            <div className="grid gap-1.5 text-left">
                                <DialogTitle>{options?.title}</DialogTitle>
                                {options?.description && <DialogDescription>{options.description}</DialogDescription>}
                            </div>
                        </div>
                    </DialogHeader>
                    <DialogFooter className="gap-2 sm:gap-2">
                        <Button variant="outline" onClick={() => answer(false)}>
                            {options?.cancelLabel ?? 'Cancel'}
                        </Button>
                        <Button variant={destructive ? 'destructive' : 'default'} onClick={() => answer(true)} autoFocus>
                            {options?.confirmLabel ?? 'Confirm'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </ConfirmContext.Provider>
    );
}

export function useConfirm(): Confirm {
    const confirm = useContext(ConfirmContext);
    if (!confirm) throw new Error('useConfirm must be used inside <ConfirmProvider>.');
    return confirm;
}
