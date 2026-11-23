import axios, { AxiosError, type InternalAxiosRequestConfig } from 'axios';

/**
 * Base URL of the Laravel API. Empty in development: Vite proxies /api and /sanctum to the backend,
 * so requests (and the session cookie) stay same-origin.
 */
export const API_URL = (import.meta.env.VITE_API_URL ?? '').replace(/\/$/, '');

/** Every API endpoint is versioned. */
export const API_PREFIX = '/api/v1';

export const api = axios.create({
    baseURL: `${API_URL}${API_PREFIX}`,
    withCredentials: true,
    withXSRFToken: true,
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});

/** Absolute URL of an API endpoint, for links and downloads (<a href>, fetch). */
export function apiUrl(path: string): string {
    return `${API_URL}${API_PREFIX}${path}`;
}

let csrfRequest: Promise<unknown> | null = null;

/** Laravel Sanctum: fetch the XSRF-TOKEN cookie before the first state-changing request. */
export function ensureCsrfCookie(force = false): Promise<unknown> {
    const hasToken = document.cookie.split('; ').some((c) => c.startsWith('XSRF-TOKEN='));
    if (hasToken && !force) return Promise.resolve();
    csrfRequest ??= axios.get(`${API_URL}/sanctum/csrf-cookie`, { withCredentials: true }).finally(() => (csrfRequest = null));
    return csrfRequest;
}

api.interceptors.request.use(async (config) => {
    if (config.method && config.method.toLowerCase() !== 'get') {
        await ensureCsrfCookie();
    }
    return config;
});

api.interceptors.response.use(undefined, async (error: AxiosError) => {
    const config = error.config as (InternalAxiosRequestConfig & { _retried?: boolean }) | undefined;

    // 419 = expired CSRF token / session: refresh the cookie and retry once.
    if (error.response?.status === 419 && config && !config._retried) {
        config._retried = true;
        await ensureCsrfCookie(true);
        return api.request(config);
    }

    if (error.response?.status === 401) {
        window.dispatchEvent(new Event('auth:unauthenticated'));
    }

    return Promise.reject(error);
});

/** Laravel 422 response → first message per field, the shape forms display. */
export function validationErrors(error: unknown): Record<string, string> | null {
    if (axios.isAxiosError(error) && error.response?.status === 422) {
        const errors = (error.response.data as { errors?: Record<string, string[]> }).errors ?? {};
        return Object.fromEntries(Object.entries(errors).map(([field, messages]) => [field, messages[0]]));
    }
    return null;
}

/** A human-readable message for any failed request. */
export function errorMessage(error: unknown, fallback = 'Something went wrong. Please try again.'): string {
    const fields = validationErrors(error);
    if (fields && Object.keys(fields).length) return Object.values(fields)[0];
    if (axios.isAxiosError(error)) {
        if (!error.response) return 'Cannot reach the server. Is the backend running?';
        if (error.response.status === 429) {
            const seconds = Number(error.response.headers['retry-after']);
            return Number.isFinite(seconds) && seconds > 0
                ? `Too many attempts. Please wait ${seconds} second${seconds === 1 ? '' : 's'} and try again.`
                : 'Too many attempts. Please wait a moment and try again.';
        }
        // A server error: give the user the reference the administrator finds it by in Admin → Error Logs.
        if (error.response.status >= 500) {
            const reference = String(error.response.headers['x-request-id'] ?? '').slice(0, 8);
            return `Something went wrong on the server.${reference ? ` Reference: ${reference}` : ''} Please try again or report it to the GAD office.`;
        }
        const message = (error.response.data as { message?: string } | undefined)?.message;
        if (message) return message;
        if (error.response.status === 403) return 'You are not allowed to do that.';
        if (error.response.status === 404) return 'Not found.';
    }
    return fallback;
}

/** Notification links may be stored as absolute URLs from the old server-rendered app; keep only the path. */
export function toAppPath(url: string): string {
    try {
        const parsed = new URL(url, window.location.origin);
        return parsed.pathname + parsed.search;
    } catch {
        return url;
    }
}
