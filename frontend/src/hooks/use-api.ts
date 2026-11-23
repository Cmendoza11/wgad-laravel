import { api, errorMessage } from '@/lib/api';
import { type AxiosResponse } from 'axios';
import { useCallback, useEffect, useRef, useState } from 'react';

/** First loads of the same URL that overlap share one request. */
const inFlight = new Map<string, Promise<AxiosResponse>>();

function sharedGet(url: string): Promise<AxiosResponse> {
    let request = inFlight.get(url);
    if (!request) {
        request = api.get(url).finally(() => inFlight.delete(url));
        inFlight.set(url, request);
    }
    return request;
}

/**
 * Load JSON from the API (`url` is relative to /api/v1). Pass null to skip.
 * `reload()` refetches; `reload({ silent: true })` keeps the current data on screen while it loads.
 */
export function useApi<T>(url: string | null) {
    const [data, setData] = useState<T | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(url !== null);
    const latest = useRef(url);
    latest.current = url;

    const reload = useCallback(
        async ({ silent = false }: { silent?: boolean } = {}) => {
            if (url === null) return;
            if (!silent) setLoading(true);
            try {
                // A silent reload follows a change, so it always asks the server again.
                const res = (silent ? await api.get<T>(url) : await sharedGet(url)) as AxiosResponse<T>;
                // ignore answers for a URL the component has moved away from
                if (latest.current === url) {
                    setData(res.data);
                    setError(null);
                }
            } catch (e) {
                if (latest.current === url && !silent) setError(errorMessage(e));
            } finally {
                if (latest.current === url) setLoading(false);
            }
        },
        [url],
    );

    useEffect(() => {
        reload();
    }, [reload]);

    return { data, setData, error, loading, reload };
}
