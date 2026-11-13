import { useFlash } from '@/contexts/flash';
import { errorMessage } from '@/lib/api';
import { type AxiosResponse } from 'axios';
import { useCallback, useState } from 'react';

/**
 * One-off API calls behind buttons (approve, assign, archive…): shows the API's message in the page banner,
 * then runs `onDone` (usually a silent reload). Resolves to false when the request failed.
 */
export function useAction() {
    const { success, error } = useFlash();
    const [pending, setPending] = useState(false);

    const run = useCallback(
        async <R extends { message?: string | null }>(request: () => Promise<AxiosResponse<R>>, onDone?: (data: R) => void): Promise<boolean> => {
            setPending(true);
            try {
                const res = await request();
                success(res.data?.message);
                onDone?.(res.data);
                return true;
            } catch (e) {
                error(errorMessage(e));
                return false;
            } finally {
                setPending(false);
            }
        },
        [success, error],
    );

    return { run, pending };
}
