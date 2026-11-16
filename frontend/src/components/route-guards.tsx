import { PageState } from '@/components/page-state';
import { homePathByRole, homePathFor, useAuth } from '@/contexts/auth';
import { type Role } from '@/types';
import { type ReactNode } from 'react';
import { Navigate, useLocation } from 'react-router';

/**
 * Only signed-in users (optionally only some roles); others go to the login page or their own home. An account
 * still on its one-time password is held on /set-password (passwordSetup marks that page).
 */
export function RequireAuth({ roles, passwordSetup = false, children }: { roles?: Role[]; passwordSetup?: boolean; children: ReactNode }) {
    const { user, loading } = useAuth();
    const location = useLocation();

    if (loading) return <PageState />;
    if (!user) return <Navigate to="/login" replace state={{ from: location.pathname + location.search }} />;
    if (user.must_change_password && !passwordSetup) return <Navigate to="/set-password" replace />;
    if (roles && !roles.includes(user.role)) return <Navigate to={homePathByRole[user.role]} replace />;

    return children;
}

/** Login / register pages: a signed-in user is sent to their home page. */
export function GuestOnly({ children }: { children: ReactNode }) {
    const { user, loading } = useAuth();

    if (loading) return <PageState />;
    if (user) return <Navigate to={homePathFor(user)} replace />;

    return children;
}

/** "/" and "/dashboard": each role has its own home page. */
export function HomeRedirect() {
    const { user, loading } = useAuth();

    if (loading) return <PageState />;

    return <Navigate to={user ? homePathFor(user) : '/login'} replace />;
}
