import { api, errorMessage, validationErrors } from '@/lib/api';
import { type AxiosResponse } from 'axios';
import { useCallback, useRef, useState } from 'react';

type Method = 'post' | 'put' | 'patch' | 'delete';

interface SubmitOptions<R> {
    /** Send as multipart/form-data (file uploads). */
    forceFormData?: boolean;
    onSuccess?: (response: AxiosResponse<R>) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
}

/**
 * Form state + submission against the API: field values, Laravel validation errors (422),
 * a processing flag, upload progress and a short-lived "saved" flag.
 */
export function useForm<T extends Record<string, unknown>>(initial: T) {
    const defaults = useRef(initial);
    const [data, setDataState] = useState<T>(initial);
    const [errors, setErrors] = useState<Partial<Record<keyof T | string, string>>>({});
    const [processing, setProcessing] = useState(false);
    const [progress, setProgress] = useState<number | null>(null);
    const [recentlySuccessful, setRecentlySuccessful] = useState(false);

    const setData = useCallback(<K extends keyof T>(keyOrValues: K | Partial<T>, value?: T[K]) => {
        setDataState((d) => (typeof keyOrValues === 'object' ? { ...d, ...keyOrValues } : { ...d, [keyOrValues]: value }));
    }, []);

    const reset = useCallback((...fields: (keyof T)[]) => {
        setDataState((d) => {
            if (!fields.length) return defaults.current;
            const next = { ...d };
            fields.forEach((f) => (next[f] = defaults.current[f]));
            return next;
        });
    }, []);

    const clearErrors = useCallback(() => setErrors({}), []);

    const submit = async <R = unknown>(method: Method, url: string, options: SubmitOptions<R> = {}) => {
        setProcessing(true);
        setErrors({});
        let body: unknown = data;
        if (options.forceFormData) {
            const form = new FormData();
            Object.entries(data).forEach(([k, v]) => {
                if (v === null || v === undefined) return;
                form.append(k, v instanceof Blob ? v : typeof v === 'boolean' ? (v ? '1' : '0') : String(v));
            });
            body = form;
        }
        try {
            const response = await api.request<R>({
                method,
                url,
                data: body,
                onUploadProgress: options.forceFormData ? (e) => setProgress(e.total ? Math.round((e.loaded / e.total) * 100) : null) : undefined,
            });
            setRecentlySuccessful(true);
            setTimeout(() => setRecentlySuccessful(false), 2000);
            options.onSuccess?.(response);
        } catch (e) {
            const fields = validationErrors(e) ?? { form: errorMessage(e) };
            setErrors(fields as Partial<Record<keyof T | string, string>>);
            options.onError?.(fields);
        } finally {
            setProcessing(false);
            setProgress(null);
            options.onFinish?.();
        }
    };

    return {
        data,
        setData,
        errors,
        processing,
        progress,
        recentlySuccessful,
        reset,
        clearErrors,
        post: <R = unknown>(url: string, options?: SubmitOptions<R>) => submit<R>('post', url, options),
        put: <R = unknown>(url: string, options?: SubmitOptions<R>) => submit<R>('put', url, options),
        patch: <R = unknown>(url: string, options?: SubmitOptions<R>) => submit<R>('patch', url, options),
    };
}
