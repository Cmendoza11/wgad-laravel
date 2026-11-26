import { FLASH_ERROR_EVENT } from '@/lib/api-file-links';
import { createContext, type ReactNode, useCallback, useContext, useEffect, useState } from 'react';
import { useLocation } from 'react-router';

interface Flash {
    type: 'success' | 'error';
    message: string;
}

interface FlashContextValue {
    flash: Flash | null;
    success: (message: string | null | undefined) => void;
    error: (message: string) => void;
    dismiss: () => void;
}

const FlashContext = createContext<FlashContextValue | null>(null);

/**
 * Page-level success / error banner (shown by <FlashMessages>). Cleared when the user navigates.
 * A message set right before navigate() survives that navigation.
 */
export function FlashProvider({ children }: { children: ReactNode }) {
    const [flash, setFlash] = useState<(Flash & { path: string | null }) | null>(null);
    const location = useLocation();

    useEffect(() => {
        setFlash((f) => {
            if (!f) return f;
            if (f.path === null) return { ...f, path: location.pathname }; // first page it is shown on
            return f.path === location.pathname ? f : null;
        });
    }, [location.pathname]);

    const success = useCallback((message: string | null | undefined) => {
        if (message) setFlash({ type: 'success', message, path: null });
    }, []);
    const error = useCallback((message: string) => setFlash({ type: 'error', message, path: null }), []);
    const dismiss = useCallback(() => setFlash(null), []);

    // Errors from outside React (a failed file download, see lib/api-file-links.ts).
    useEffect(() => {
        const onError = (event: Event) => error(String((event as CustomEvent).detail));
        window.addEventListener(FLASH_ERROR_EVENT, onError);
        return () => window.removeEventListener(FLASH_ERROR_EVENT, onError);
    }, [error]);

    return <FlashContext.Provider value={{ flash, success, error, dismiss }}>{children}</FlashContext.Provider>;
}

export function useFlash(): FlashContextValue {
    const ctx = useContext(FlashContext);
    if (!ctx) throw new Error('useFlash must be used inside <FlashProvider>');
    return ctx;
}
