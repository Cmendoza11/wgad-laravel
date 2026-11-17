import axios from 'axios';
import { LoaderCircle, Lock, MailCheck } from 'lucide-react';
import { FormEventHandler, useEffect, useState } from 'react';
import { useLocation, useNavigate, useSearchParams } from 'react-router';

import GoogleButton from '@/components/google-button';
import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import { PasswordInput } from '@/components/password-input';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { homePathFor, useAuth } from '@/contexts/auth';
import AuthLayout from '@/layouts/auth-layout';
import { errorMessage, validationErrors } from '@/lib/api';
import { type User } from '@/types';

/** Seconds the server says to wait (body retry_after from the account lockout, or the Retry-After header). */
function lockoutSeconds(error: unknown): number | null {
    if (!axios.isAxiosError(error) || error.response?.status !== 429) return null;
    const fromBody = (error.response.data as { retry_after?: number } | undefined)?.retry_after;
    const seconds = Number(fromBody ?? error.response.headers['retry-after']);
    return Number.isFinite(seconds) && seconds > 0 ? seconds : 60;
}

/** Why "Continue with Google" sent the user back here (?google=… from GoogleSignInController). */
const GOOGLE_ERRORS: Record<string, string> = {
    failed: 'Google sign-in was cancelled or did not complete. Please try again.',
    unverified: 'Your Google account e-mail is not verified, so it cannot be used to sign in.',
    pending: 'Your account is awaiting approval by the administrator.',
    mismatch: 'This e-mail is linked to a different Google account. Sign in with that one, or use your password.',
    removed: 'This account was removed by the administrator. Contact the GAD office if you need access again.',
};

/** The account a lock belongs to: the server matches e-mail addresses without regard to case or spaces around them. */
function accountKey(email: string): string {
    return email.trim().toLowerCase();
}

function formatWait(seconds: number): string {
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

export default function Login() {
    const { login } = useAuth();
    // Two-factor sign-in: after the password, the code e-mailed to this (masked) address.
    const [twoFactorEmail, setTwoFactorEmail] = useState<string | null>(null);
    const navigate = useNavigate();
    const location = useLocation();
    const state = location.state as { status?: string; from?: string } | null;
    const [params] = useSearchParams();
    const googleError = GOOGLE_ERRORS[params.get('google') ?? ''];

    const [data, setData] = useState({ email: '', password: '', remember: false });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    // Wrong passwords lock one e-mail address (the server enforces it per account); this only shows the countdown,
    // and only while that address is typed in: another account can still sign in.
    const [locks, setLocks] = useState<Record<string, number>>({});
    const [now, setNow] = useState(() => Date.now());
    const lockedUntil = locks[accountKey(data.email)];
    const secondsLeft = lockedUntil ? Math.max(0, Math.ceil((lockedUntil - now) / 1000)) : 0;
    const anyLock = Object.keys(locks).length > 0;

    useEffect(() => {
        if (!anyLock) return;
        const timer = setInterval(() => {
            const current = Date.now();
            setNow(current);
            setLocks((all) => {
                const active = Object.fromEntries(Object.entries(all).filter(([, until]) => until > current));
                return Object.keys(active).length === Object.keys(all).length ? all : active;
            });
        }, 1000);
        return () => clearInterval(timer);
    }, [anyLock]);

    const submit: FormEventHandler = async (e) => {
        e.preventDefault();
        setProcessing(true);
        setErrors({});
        try {
            const result = await login(data);
            if ('twoFactor' in result) {
                setTwoFactorEmail(result.twoFactor.email);
            } else {
                goHome(result.user);
            }
        } catch (err) {
            const wait = lockoutSeconds(err);
            if (wait) {
                const at = Date.now();
                setNow(at);
                setLocks((all) => ({ ...all, [accountKey(data.email)]: at + wait * 1000 }));
                setErrors({});
            } else {
                setErrors(validationErrors(err) ?? { email: errorMessage(err) });
            }
            setData((d) => ({ ...d, password: '' }));
        } finally {
            setProcessing(false);
        }
    };

    const goHome = (user: User) => navigate(user.must_change_password ? '/set-password' : (state?.from ?? homePathFor(user)), { replace: true });

    if (twoFactorEmail) {
        return <TwoFactorStep email={twoFactorEmail} onSignedIn={goHome} onCancel={() => setTwoFactorEmail(null)} />;
    }

    return (
        <AuthLayout title="Welcome back" description="Sign in with your registered email address to continue.">
            <Head title="Log in" />

            {state?.status && (
                <div
                    role="status"
                    className="mb-6 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-200"
                >
                    {state.status}
                </div>
            )}

            {googleError && (
                <div
                    role="alert"
                    className="mb-6 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100"
                >
                    {googleError}
                </div>
            )}

            {secondsLeft > 0 && (
                <div
                    role="alert"
                    className="mb-6 flex items-start gap-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200"
                >
                    <Lock className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                    <div>
                        <p className="font-medium">Sign-in temporarily locked for this account</p>
                        <p>
                            Too many failed attempts. Try again in <span className="font-mono tabular-nums">{formatWait(secondsLeft)}</span>, or sign
                            in with a different email address.
                        </p>
                    </div>
                </div>
            )}

            <div className="mb-6">
                <GoogleButton />
            </div>

            <form className="flex flex-col gap-6" onSubmit={submit}>
                <div className="grid gap-6">
                    <div className="grid gap-2">
                        <Label htmlFor="email">Email address</Label>
                        <Input
                            id="email"
                            type="email"
                            required
                            autoFocus
                            tabIndex={1}
                            autoComplete="email"
                            value={data.email}
                            onChange={(e) => setData({ ...data, email: e.target.value })}
                            placeholder="email@example.com"
                        />
                        <InputError message={errors.email ?? errors.form} />
                    </div>

                    <div className="grid gap-2">
                        <div className="flex items-center">
                            <Label htmlFor="password">Password</Label>
                            <TextLink to="/forgot-password" className="ml-auto text-sm" tabIndex={5}>
                                Forgot password?
                            </TextLink>
                        </div>
                        <PasswordInput
                            id="password"
                            required
                            tabIndex={2}
                            autoComplete="current-password"
                            value={data.password}
                            onChange={(e) => setData({ ...data, password: e.target.value })}
                            placeholder="Password"
                        />
                        <InputError message={errors.password} />
                    </div>

                    <div className="flex items-center space-x-3">
                        <Checkbox
                            id="remember"
                            name="remember"
                            tabIndex={3}
                            checked={data.remember}
                            onCheckedChange={(v) => setData({ ...data, remember: v === true })}
                        />
                        <Label htmlFor="remember">Remember me</Label>
                    </div>

                    <Button type="submit" size="lg" className="mt-2 w-full" tabIndex={4} disabled={processing || secondsLeft > 0}>
                        {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                        {secondsLeft > 0 ? `Locked (${formatWait(secondsLeft)})` : 'Sign in'}
                    </Button>
                </div>

                <div className="text-muted-foreground text-center text-sm">
                    Don't have an account?{' '}
                    <TextLink to="/register" tabIndex={5}>
                        Sign up
                    </TextLink>
                </div>
            </form>
        </AuthLayout>
    );
}

const RESEND_COOLDOWN_SECONDS = 60;

/** Step 2 of two-factor sign-in: the 6-digit code e-mailed after the password was accepted. */
function TwoFactorStep({ email, onSignedIn, onCancel }: { email: string; onSignedIn: (user: User) => void; onCancel: () => void }) {
    const { verifyTwoFactor, resendTwoFactor } = useAuth();
    const [code, setCode] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);
    const [resendAt, setResendAt] = useState(() => Date.now() + RESEND_COOLDOWN_SECONDS * 1000);
    const [now, setNow] = useState(() => Date.now());
    const resendIn = Math.max(0, Math.ceil((resendAt - now) / 1000));
    const mustRestart = error?.includes('sign in again') ?? false;

    useEffect(() => {
        const timer = setInterval(() => setNow(Date.now()), 1000);
        return () => clearInterval(timer);
    }, []);

    const submit: FormEventHandler = async (e) => {
        e.preventDefault();
        setProcessing(true);
        setError(null);
        setNotice(null);
        try {
            onSignedIn(await verifyTwoFactor(code));
        } catch (err) {
            setError(validationErrors(err)?.code ?? errorMessage(err));
            setCode('');
        } finally {
            setProcessing(false);
        }
    };

    const resend = async () => {
        setError(null);
        setNotice(null);
        try {
            await resendTwoFactor();
            setNotice('A new code has been sent. The previous code no longer works.');
            setResendAt(Date.now() + RESEND_COOLDOWN_SECONDS * 1000);
        } catch (err) {
            const wait = lockoutSeconds(err);
            if (wait) {
                setResendAt(Date.now() + wait * 1000);
            } else {
                setError(validationErrors(err)?.code ?? errorMessage(err));
            }
        }
    };

    return (
        <AuthLayout title="Check your e-mail" description="Enter the 6-digit sign-in code to finish signing in.">
            <Head title="Sign-in code" />

            <div className="mb-6 flex items-start gap-3 rounded-lg border px-4 py-3 text-sm">
                <MailCheck className="text-primary mt-0.5 size-4 shrink-0" aria-hidden="true" />
                <p>
                    We sent a code to <span className="font-medium">{email}</span>. It expires in 10 minutes.
                </p>
            </div>

            <form className="flex flex-col gap-6" onSubmit={submit}>
                <div className="grid gap-2">
                    <Label htmlFor="code">Sign-in code</Label>
                    <Input
                        id="code"
                        value={code}
                        onChange={(e) => setCode(e.target.value.replace(/\D/g, '').slice(0, 6))}
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        pattern="\d{6}"
                        maxLength={6}
                        placeholder="000000"
                        className="h-12 text-center font-mono text-2xl tracking-[0.5em]"
                        autoFocus
                        required
                        disabled={mustRestart}
                    />
                    <InputError message={error ?? undefined} />
                    {notice && (
                        <p role="status" className="text-sm text-emerald-700 dark:text-emerald-400">
                            {notice}
                        </p>
                    )}
                </div>

                {mustRestart ? (
                    <Button type="button" size="lg" className="w-full" onClick={onCancel}>
                        Back to sign in
                    </Button>
                ) : (
                    <Button type="submit" size="lg" className="w-full" disabled={processing || code.length !== 6}>
                        {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                        Verify and sign in
                    </Button>
                )}

                <div className="text-muted-foreground flex items-center justify-between text-sm">
                    <button type="button" className="hover:text-foreground underline-offset-4 hover:underline" onClick={onCancel}>
                        Use a different account
                    </button>
                    <button
                        type="button"
                        className="text-primary disabled:text-muted-foreground underline-offset-4 hover:underline disabled:no-underline"
                        onClick={resend}
                        disabled={resendIn > 0 || mustRestart}
                    >
                        {resendIn > 0 ? `Resend code (${resendIn}s)` : 'Resend code'}
                    </button>
                </div>
            </form>
        </AuthLayout>
    );
}
