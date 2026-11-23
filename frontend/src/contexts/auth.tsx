import { api, ensureCsrfCookie } from '@/lib/api';
import { type AppNotification, type Role, type User } from '@/types';
import { createContext, type ReactNode, useCallback, useContext, useEffect, useRef, useState } from 'react';

interface Notifications {
    unread: number;
    /** Unread notifications per page path they link to (for the sidebar badges). */
    by_path?: Record<string, number>;
    items: AppNotification[];
}

interface AuthPayload {
    user: User;
    notifications: Notifications;
}

/** Step 1 either signs in, or (two-factor sign-in on) asks for the code e-mailed to `email`. */
export type LoginResult = { user: User } | { twoFactor: { email: string; expiresIn: number } };

interface AuthContextValue {
    user: User | null;
    notifications: Notifications | null;
    /** True until the first GET /api/v1/user has answered. */
    loading: boolean;
    login: (credentials: { email: string; password: string; remember: boolean }) => Promise<LoginResult>;
    /** Step 2 of two-factor sign-in: the 6-digit code from the e-mail. */
    verifyTwoFactor: (code: string) => Promise<User>;
    resendTwoFactor: () => Promise<void>;
    logout: () => Promise<void>;
    /** Re-read the user and notifications (after navigation or a profile change). */
    refresh: (options?: { force?: boolean }) => Promise<void>;
    setUser: (user: User) => void;
}

const AuthContext = createContext<AuthContextValue | null>(null);

/** Where a signed-in user belongs: choosing their own password first, otherwise their role's home page. */
export function homePathFor(user: User): string {
    return user.must_change_password ? '/set-password' : homePathByRole[user.role];
}

export const homePathByRole: Record<Role, string> = {
    admin: '/admin',
    scorer: '/scoring',
    sender: '/sender',
};

export function AuthProvider({ children }: { children: ReactNode }) {
    const [user, setUserState] = useState<User | null>(null);
    const [notifications, setNotifications] = useState<Notifications | null>(null);
    const [loading, setLoading] = useState(true);

    const apply = (payload: AuthPayload | null) => {
        setUserState(payload?.user ?? null);
        setNotifications(payload?.notifications ?? null);
    };

    const lastLoaded = useRef(0);
    const pending = useRef<Promise<void> | null>(null);

    /**
     * Reload the user and notifications. Calls that overlap share one request, and a call within a few seconds of
     * the last load is skipped (pass force to always ask), so page changes do not each wait on /user.
     */
    const refresh = useCallback(async ({ force = false }: { force?: boolean } = {}) => {
        if (pending.current) return pending.current;
        if (!force && Date.now() - lastLoaded.current < 5000) return;

        pending.current = (async () => {
            try {
                const res = await api.get<AuthPayload>('/user');
                apply(res.data);
            } catch {
                apply(null);
            } finally {
                lastLoaded.current = Date.now();
                pending.current = null;
            }
        })();
        return pending.current;
    }, []);

    useEffect(() => {
        refresh({ force: true }).finally(() => setLoading(false));

        // Any 401 from the API (expired session, deactivated account) signs the user out locally.
        const onUnauthenticated = () => apply(null);
        window.addEventListener('auth:unauthenticated', onUnauthenticated);
        return () => window.removeEventListener('auth:unauthenticated', onUnauthenticated);
    }, [refresh]);

    const login = async (credentials: { email: string; password: string; remember: boolean }) => {
        await ensureCsrfCookie(true);
        const res = await api.post<AuthPayload | { two_factor: true; email: string; expires_in: number }>('/login', credentials);
        if ('two_factor' in res.data) {
            return { twoFactor: { email: res.data.email, expiresIn: res.data.expires_in } };
        }
        apply(res.data);
        return { user: res.data.user };
    };

    const verifyTwoFactor = async (code: string) => {
        const res = await api.post<AuthPayload>('/login/two-factor', { code });
        apply(res.data);
        return res.data.user;
    };

    const resendTwoFactor = async () => {
        await api.post('/login/two-factor/resend');
    };

    const logout = async () => {
        try {
            await api.post('/logout');
        } finally {
            apply(null);
        }
    };

    return (
        <AuthContext.Provider
            value={{ user, notifications, loading, login, verifyTwoFactor, resendTwoFactor, logout, refresh, setUser: setUserState }}
        >
            {children}
        </AuthContext.Provider>
    );
}

export function useAuth(): AuthContextValue {
    const ctx = useContext(AuthContext);
    if (!ctx) throw new Error('useAuth must be used inside <AuthProvider>');
    return ctx;
}

/** For components that only render for signed-in users (inside <RequireAuth>). */
export function useUser(): User {
    const { user } = useAuth();
    if (!user) throw new Error('useUser called outside an authenticated route');
    return user;
}
