import { PageState } from '@/components/page-state';
import { GuestOnly, HomeRedirect, RequireAuth } from '@/components/route-guards';
import { lazy, Suspense } from 'react';
import { Navigate, Route, Routes } from 'react-router';

// Every page is its own chunk, so the first load only downloads the page being opened.
const AdminAuditLogs = lazy(() => import('@/pages/admin/audit-logs'));
const AdminErrorLogs = lazy(() => import('@/pages/admin/error-logs'));
const AdminDashboard = lazy(() => import('@/pages/admin/dashboard'));
const AdminFiles = lazy(() => import('@/pages/admin/files'));
const AdminOffices = lazy(() => import('@/pages/admin/offices'));
const AdminProposals = lazy(() => import('@/pages/admin/proposals'));
const AdminQuestions = lazy(() => import('@/pages/admin/questions'));
const AdminRecycleBin = lazy(() => import('@/pages/admin/recycle-bin'));
const AdminReport = lazy(() => import('@/pages/admin/report'));
const AdminSettings = lazy(() => import('@/pages/admin/settings'));
const AdminUsers = lazy(() => import('@/pages/admin/users'));
const ForgotPassword = lazy(() => import('@/pages/auth/forgot-password'));
const Login = lazy(() => import('@/pages/auth/login'));
const Register = lazy(() => import('@/pages/auth/register'));
const RegisterGoogle = lazy(() => import('@/pages/auth/register-google'));
const ResetPassword = lazy(() => import('@/pages/auth/reset-password'));
const SetPassword = lazy(() => import('@/pages/auth/set-password'));
const NotFound = lazy(() => import('@/pages/not-found'));
const ScoringIndex = lazy(() => import('@/pages/scoring/index'));
const ScoringHistory = lazy(() => import('@/pages/scoring/history'));
const RecentlyDeleted = lazy(() => import('@/pages/scoring/deleted'));
const ScorerProposals = lazy(() => import('@/pages/scoring/proposals'));
const TeamReview = lazy(() => import('@/pages/scoring/team'));
const EvaluationResults = lazy(() => import('@/pages/scoring/results'));
const ScoreProposal = lazy(() => import('@/pages/scoring/show'));
const SenderDashboard = lazy(() => import('@/pages/sender/dashboard'));
const SenderProposals = lazy(() => import('@/pages/sender/proposals'));
const Appearance = lazy(() => import('@/pages/settings/appearance'));
const Walkthrough = lazy(() => import('@/pages/settings/walkthrough'));
const Password = lazy(() => import('@/pages/settings/password'));
const Profile = lazy(() => import('@/pages/settings/profile'));

/**
 * Every page of the app. Data comes from the Laravel API (../backend); role checks here only decide
 * what to show; the API enforces the same rules.
 */
export function AppRoutes() {
    return (
        <Suspense fallback={<PageState />}>
            <Routes>
                <Route path="/" element={<HomeRedirect />} />
                <Route path="/dashboard" element={<HomeRedirect />} />

                <Route
                    path="/login"
                    element={
                        <GuestOnly>
                            <Login />
                        </GuestOnly>
                    }
                />
                <Route
                    path="/register"
                    element={
                        <GuestOnly>
                            <Register />
                        </GuestOnly>
                    }
                />
                <Route
                    path="/register/google"
                    element={
                        <GuestOnly>
                            <RegisterGoogle />
                        </GuestOnly>
                    }
                />
                <Route
                    path="/forgot-password"
                    element={
                        <GuestOnly>
                            <ForgotPassword />
                        </GuestOnly>
                    }
                />
                <Route
                    path="/reset-password/:token"
                    element={
                        <GuestOnly>
                            <ResetPassword />
                        </GuestOnly>
                    }
                />
                <Route
                    path="/set-password"
                    element={
                        <RequireAuth passwordSetup>
                            <SetPassword />
                        </RequireAuth>
                    }
                />

                <Route
                    path="/sender"
                    element={
                        <RequireAuth roles={['sender']}>
                            <SenderDashboard />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/sender/proposals"
                    element={
                        <RequireAuth roles={['sender']}>
                            <SenderProposals />
                        </RequireAuth>
                    }
                />

                <Route
                    path="/scoring"
                    element={
                        <RequireAuth roles={['scorer']}>
                            <ScoringIndex />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/scoring/history"
                    element={
                        <RequireAuth roles={['scorer']}>
                            <ScoringHistory />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/scoring/proposals"
                    element={
                        <RequireAuth roles={['scorer']}>
                            <ScorerProposals />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/scoring/team"
                    element={
                        <RequireAuth roles={['scorer']}>
                            <TeamReview />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/scoring/deleted"
                    element={
                        <RequireAuth roles={['scorer']}>
                            <RecentlyDeleted />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/scoring/:id"
                    element={
                        <RequireAuth roles={['scorer']}>
                            <ScoreProposal />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/proposals/:id/results"
                    element={
                        <RequireAuth>
                            <EvaluationResults />
                        </RequireAuth>
                    }
                />

                <Route
                    path="/admin"
                    element={
                        <RequireAuth roles={['admin']}>
                            <AdminDashboard />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/admin/files"
                    element={
                        <RequireAuth roles={['admin']}>
                            <AdminFiles />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/admin/proposals"
                    element={
                        <RequireAuth roles={['admin']}>
                            <AdminProposals />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/admin/users"
                    element={
                        <RequireAuth roles={['admin']}>
                            <AdminUsers />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/admin/offices"
                    element={
                        <RequireAuth roles={['admin']}>
                            <AdminOffices />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/admin/questions"
                    element={
                        <RequireAuth roles={['admin']}>
                            <AdminQuestions />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/admin/settings"
                    element={
                        <RequireAuth roles={['admin']}>
                            <AdminSettings />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/admin/audit-logs"
                    element={
                        <RequireAuth roles={['admin']}>
                            <AdminAuditLogs />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/admin/error-logs"
                    element={
                        <RequireAuth roles={['admin']}>
                            <AdminErrorLogs />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/admin/recycle-bin"
                    element={
                        <RequireAuth roles={['admin']}>
                            <AdminRecycleBin />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/admin/report"
                    element={
                        <RequireAuth roles={['admin']}>
                            <AdminReport />
                        </RequireAuth>
                    }
                />

                <Route path="/settings" element={<Navigate to="/settings/profile" replace />} />
                <Route
                    path="/settings/profile"
                    element={
                        <RequireAuth>
                            <Profile />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/settings/password"
                    element={
                        <RequireAuth>
                            <Password />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/settings/appearance"
                    element={
                        <RequireAuth>
                            <Appearance />
                        </RequireAuth>
                    }
                />
                <Route
                    path="/settings/walkthrough"
                    element={
                        <RequireAuth>
                            <Walkthrough />
                        </RequireAuth>
                    }
                />

                <Route path="*" element={<NotFound />} />
            </Routes>
        </Suspense>
    );
}
