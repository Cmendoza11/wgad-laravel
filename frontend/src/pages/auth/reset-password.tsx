import { LoaderCircle } from 'lucide-react';
import { FormEventHandler } from 'react';
import { useNavigate, useParams, useSearchParams } from 'react-router';

import { Head } from '@/components/head';
import { useForm } from '@/hooks/use-form';

import InputError from '@/components/input-error';
import PasswordHint from '@/components/password-hint';
import { PasswordInput } from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';
import { meetsPasswordRules } from '@/lib/password-rules';

type ResetPasswordForm = {
    token: string;
    email: string;
    password: string;
    password_confirmation: string;
};

/** Opened from the link in the password reset e-mail: /reset-password/{token}?email=… */
export default function ResetPassword() {
    const navigate = useNavigate();
    const { token = '' } = useParams();
    const [params] = useSearchParams();
    const { data, setData, post, processing, errors, reset } = useForm<ResetPasswordForm>({
        token,
        email: params.get('email') ?? '',
        password: '',
        password_confirmation: '',
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post<{ message: string }>('/reset-password', {
            onSuccess: (res) => navigate('/login', { state: { status: res.data.message } }),
            onFinish: () => reset('password', 'password_confirmation'),
        });
    };

    return (
        <AuthLayout title="Reset password" description="Please enter your new password below">
            <Head title="Reset password" />

            <form onSubmit={submit}>
                <div className="grid gap-6">
                    <div className="grid gap-2">
                        <Label htmlFor="email">Email</Label>
                        <Input
                            id="email"
                            type="email"
                            name="email"
                            autoComplete="email"
                            value={data.email}
                            className="mt-1 block w-full"
                            readOnly
                            onChange={(e) => setData('email', e.target.value)}
                        />
                        <InputError message={errors.email ?? errors.form} className="mt-2" />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="password">Password</Label>
                        <PasswordInput
                            id="password"
                            aria-describedby="password-rules"
                            name="password"
                            autoComplete="new-password"
                            value={data.password}
                            className="mt-1 block w-full"
                            autoFocus
                            onChange={(e) => setData('password', e.target.value)}
                            placeholder="Password"
                        />
                        <PasswordHint id="password-rules" password={data.password} confirmation={data.password_confirmation} />
                        <InputError message={errors.password} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="password_confirmation">Confirm password</Label>
                        <PasswordInput
                            id="password_confirmation"
                            name="password_confirmation"
                            autoComplete="new-password"
                            value={data.password_confirmation}
                            className="mt-1 block w-full"
                            onChange={(e) => setData('password_confirmation', e.target.value)}
                            placeholder="Confirm password"
                        />
                        <InputError message={errors.password_confirmation} className="mt-2" />
                    </div>

                    <Button
                        type="submit"
                        className="mt-4 w-full"
                        disabled={processing || !meetsPasswordRules(data.password) || data.password !== data.password_confirmation}
                    >
                        {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                        Reset password
                    </Button>
                </div>
            </form>
        </AuthLayout>
    );
}
