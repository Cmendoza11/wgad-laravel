import { api, ensureCsrfCookie } from '@/lib/api';
import { type AppNotification, type Role, type User } from '@/types';
import { createContext, type ReactNode, useCallback, useContext, useEffect, useState } from 'react';

interface Notifications {
    unread: number;
    items: AppNotification[];
}

interface AuthPayload {
    user: User;
    notifications: Notifications;
}

interface AuthContextValue {
    user: User | null;
    notifications: Notifications | null;
    /** True until the first GET /api/user has answered. */
    loading: boolean;
    login: (credentials: { email: string; password: string; remember: boolean }) => Promise<User>;
    logout: () => Promise<void>;
    /** Re-read the user and notifications (after navigation or a profile change). */
    refresh: () => Promise<void>;
    setUser: (user: User) => void;
}

const AuthContext = createContext<AuthContextValue | null>(null);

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

    const refresh = useCallback(async () => {
        try {
            const res = await api.get<AuthPayload>('/user');
            apply(res.data);
        } catch {
            apply(null);
        }
    }, []);

    useEffect(() => {
        refresh().finally(() => setLoading(false));

        // Any 401 from the API (expired session, deactivated account) signs the user out locally.
        const onUnauthenticated = () => apply(null);
        window.addEventListener('auth:unauthenticated', onUnauthenticated);
        return () => window.removeEventListener('auth:unauthenticated', onUnauthenticated);
    }, [refresh]);

    const login = async (credentials: { email: string; password: string; remember: boolean }) => {
        await ensureCsrfCookie(true);
        const res = await api.post<AuthPayload>('/login', credentials);
        apply(res.data);
        return res.data.user;
    };

    const logout = async () => {
        try {
            await api.post('/logout');
        } finally {
            apply(null);
        }
    };

    return (
        <AuthContext.Provider value={{ user, notifications, loading, login, logout, refresh, setUser: setUserState }}>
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
