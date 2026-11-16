import { KeyRound, LoaderCircle } from 'lucide-react';
import { FormEventHandler } from 'react';
import { useNavigate } from 'react-router';

import { Head } from '@/components/head';
import InputError from '@/components/input-error';
import { PageState } from '@/components/page-state';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useApi } from '@/hooks/use-api';
import { useForm } from '@/hooks/use-form';
import { useOffices } from '@/hooks/use-offices';
import AuthLayout from '@/layouts/auth-layout';
import { type Option } from '@/types';

type GoogleRegisterForm = { role: string; office_id: string; privacy_consent: boolean };

/**
 * After "Continue with Google" found no account: name and e-mail come from the verified Google profile (kept on
 * the server), the user only picks a role and office and gives consent. The account then waits for approval.
 */
export default function RegisterGoogle() {
    const navigate = useNavigate();
    const profile = useApi<{ name: string; email: string }>('/register/google');
    const options = useApi<{ roles: Option[] }>('/register');
    const roles = options.data?.roles ?? [];
    const { offices } = useOffices();
    const { data, setData, post, processing, errors } = useForm<GoogleRegisterForm>({ role: '', office_id: '', privacy_consent: false });

    if (!profile.data) {
        return (
            <AuthLayout title="Finish signing up" description="Continue with your Google account">
                <Head title="Sign up with Google" />
                {profile.error ? (
                    <div className="grid gap-4 text-sm">
                        <p className="text-muted-foreground">
                            Your Google sign-in expired or was not started here. Please continue with Google again.
                        </p>
                        <TextLink to="/register">Back to sign up</TextLink>
                    </div>
                ) : (
                    <PageState />
                )}
            </AuthLayout>
        );
    }

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post<{ message: string }>('/register/google', {
            onSuccess: (res) => navigate('/login', { state: { status: res.data.message } }),
        });
    };

    return (
        <AuthLayout title="Finish signing up" description="A few details, then the administrator reviews your account">
            <Head title="Sign up with Google" />
            <form className="flex flex-col gap-6" onSubmit={submit}>
                <div className="grid gap-6">
                    <div className="grid gap-2">
                        <Label htmlFor="name">Name</Label>
                        <Input id="name" value={profile.data.name} readOnly className="bg-muted" />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="email">Email address (from Google)</Label>
                        <Input id="email" value={profile.data.email} readOnly className="bg-muted" />
                        <InputError message={errors.email} />
                    </div>

                    <div className="flex items-start gap-3 rounded-md border border-sky-200 bg-sky-50 p-3 text-xs text-sky-900 dark:border-sky-900 dark:bg-sky-950 dark:text-sky-100">
                        <KeyRound className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                        <p>
                            Once the administrator approves your account, we e-mail a one-time password to{' '}
                            <span className="font-medium">{profile.data.email}</span>. Sign in with it (or with Google), then choose your own
                            password.
                        </p>
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="role">I am a…</Label>
                        <Select value={data.role} onValueChange={(v) => setData('role', v)} disabled={processing}>
                            <SelectTrigger id="role">
                                <SelectValue placeholder="Select your role" />
                            </SelectTrigger>
                            <SelectContent>
                                {roles.map((r) => (
                                    <SelectItem key={r.value} value={r.value}>
                                        {r.value === 'sender' ? 'Proponent: I submit proposals' : 'GAD Scorer: I evaluate proposals'}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={errors.role} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="office_id">College / office{data.role === 'sender' ? '' : ' (optional)'}</Label>
                        <Select value={data.office_id} onValueChange={(v) => setData('office_id', v)} disabled={processing}>
                            <SelectTrigger id="office_id">
                                <SelectValue placeholder="Select your college or office" />
                            </SelectTrigger>
                            <SelectContent>
                                {offices.map((o) => (
                                    <SelectItem key={o.id} value={String(o.id)}>
                                        {o.name} ({o.code})
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={errors.office_id} />
                    </div>

                    <div className="grid gap-2">
                        <div className="flex items-start gap-3 rounded-md border p-3">
                            <Checkbox
                                id="privacy_consent"
                                checked={data.privacy_consent}
                                onCheckedChange={(v) => setData('privacy_consent', v === true)}
                                disabled={processing}
                                className="mt-0.5"
                            />
                            <Label htmlFor="privacy_consent" className="text-muted-foreground text-xs leading-relaxed font-normal">
                                I agree that my name, e-mail address and the proposals I submit are processed by the GAD office to evaluate proposals,
                                in line with the Data Privacy Act of 2012 (RA 10173). Proposal text is sent to an AI service to suggest scores, which
                                a GAD scorer reviews.
                            </Label>
                        </div>
                        <InputError message={errors.privacy_consent} />
                    </div>

                    <InputError message={errors.form} />
                    <Button type="submit" className="mt-2 w-full" disabled={processing || !data.privacy_consent}>
                        {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                        Create account
                    </Button>
                </div>

                <div className="text-muted-foreground text-center text-sm">
                    Not you? <TextLink to="/register">Use a different sign-up</TextLink>
                </div>
            </form>
        </AuthLayout>
    );
}
