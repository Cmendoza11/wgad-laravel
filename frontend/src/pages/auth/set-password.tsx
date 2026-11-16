import { LoaderCircle } from 'lucide-react';
import { FormEventHandler } from 'react';
import { Navigate, useNavigate } from 'react-router';

import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import PasswordHint from '@/components/password-hint';
import { PasswordInput } from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { homePathFor, useAuth, useUser } from '@/contexts/auth';
import { useForm } from '@/hooks/use-form';
import AuthLayout from '@/layouts/auth-layout';
import { meetsPasswordRules } from '@/lib/password-rules';
import { type User } from '@/types';

/**
 * First sign-in with the e-mailed one-time password: the user must choose their own password before anything else
 * (the API refuses every other request until then).
 */
export default function SetPassword() {
    const user = useUser();
    const { setUser, logout } = useAuth();
    const navigate = useNavigate();
    const { data, setData, put, processing, errors, reset } = useForm({ password: '', password_confirmation: '' });

    if (!user.must_change_password) return <Navigate to={homePathFor(user)} replace />;

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        put<{ message: string; user: User }>('/password/first', {
            onSuccess: (res) => {
                setUser(res.data.user);
                navigate(homePathFor(res.data.user), { replace: true, state: { status: res.data.message } });
            },
            onError: () => reset('password', 'password_confirmation'),
        });
    };

    return (
        <AuthLayout title="Choose your password" description={`Welcome, ${user.name}! Replace your one-time password with one only you know.`}>
            <Head title="Choose your password" />

            <form className="flex flex-col gap-6" onSubmit={submit}>
                <div className="grid gap-2">
                    <Label htmlFor="password">New password</Label>
                    <PasswordInput
                        id="password"
                        autoComplete="new-password"
                        aria-describedby="password-rules"
                        value={data.password}
                        onChange={(e) => setData('password', e.target.value)}
                        placeholder="New password"
                        autoFocus
                        required
                    />
                    <PasswordHint id="password-rules" password={data.password} confirmation={data.password_confirmation} />
                    <InputError message={errors.password} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="password_confirmation">Confirm password</Label>
                    <PasswordInput
                        id="password_confirmation"
                        autoComplete="new-password"
                        value={data.password_confirmation}
                        onChange={(e) => setData('password_confirmation', e.target.value)}
                        placeholder="Confirm password"
                        required
                    />
                    <InputError message={errors.password_confirmation ?? errors.form} />
                </div>

                <Button
                    type="submit"
                    size="lg"
                    className="w-full"
                    disabled={processing || !meetsPasswordRules(data.password) || data.password !== data.password_confirmation}
                >
                    {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                    Save password and continue
                </Button>

                <button
                    type="button"
                    className="text-muted-foreground hover:text-foreground text-sm underline-offset-4 hover:underline"
                    onClick={logout}
                >
                    Sign out
                </button>
            </form>
        </AuthLayout>
    );
}
