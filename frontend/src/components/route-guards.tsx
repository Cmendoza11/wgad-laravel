import { PageState } from '@/components/page-state';
import { homePathByRole, useAuth } from '@/contexts/auth';
import { type Role } from '@/types';
import { type ReactNode } from 'react';
import { Navigate, useLocation } from 'react-router';

/** Only signed-in users (optionally only some roles); others go to the login page or their own home. */
export function RequireAuth({ roles, children }: { roles?: Role[]; children: ReactNode }) {
    const { user, loading } = useAuth();
    const location = useLocation();

    if (loading) return <PageState />;
    if (!user) return <Navigate to="/login" replace state={{ from: location.pathname + location.search }} />;
    if (roles && !roles.includes(user.role)) return <Navigate to={homePathByRole[user.role]} replace />;

    return children;
}

/** Login / register pages: a signed-in user is sent to their home page. */
export function GuestOnly({ children }: { children: ReactNode }) {
    const { user, loading } = useAuth();

    if (loading) return <PageState />;
    if (user) return <Navigate to={homePathByRole[user.role]} replace />;

    return children;
}

/** "/" and "/dashboard": each role has its own home page. */
export function HomeRedirect() {
    const { user, loading } = useAuth();

    if (loading) return <PageState />;

    return <Navigate to={user ? homePathByRole[user.role] : '/login'} replace />;
}
