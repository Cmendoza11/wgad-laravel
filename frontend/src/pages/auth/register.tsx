import { LoaderCircle } from 'lucide-react';
import { FormEventHandler } from 'react';
import { useNavigate } from 'react-router';

import { Head } from '@/components/head';
import { useApi } from '@/hooks/use-api';
import { useForm } from '@/hooks/use-form';

import InputError from '@/components/input-error';
import PasswordHint from '@/components/password-hint';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useOffices } from '@/hooks/use-offices';
import AuthLayout from '@/layouts/auth-layout';
import { type Option } from '@/types';

type RegisterForm = {
    name: string;
    email: string;
    role: string;
    office_id: string;
    password: string;
    password_confirmation: string;
    privacy_consent: boolean;
};

export default function Register() {
    const navigate = useNavigate();
    const options = useApi<{ roles: Option[] }>('/register');
    const roles = options.data?.roles ?? [];
    const { offices } = useOffices();
    const { data, setData, post, processing, errors, reset } = useForm<RegisterForm>({
        name: '',
        email: '',
        role: '',
        office_id: '',
        password: '',
        password_confirmation: '',
        privacy_consent: false,
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post<{ message: string }>('/register', {
            onSuccess: (res) => navigate('/login', { state: { status: res.data.message } }),
            onFinish: () => reset('password', 'password_confirmation'),
        });
    };

    return (
        <AuthLayout title="Create an account" description="New accounts are reviewed by the administrator before first login">
            <Head title="Register" />
            <form className="flex flex-col gap-6" onSubmit={submit}>
                <div className="grid gap-6">
                    <div className="grid gap-2">
                        <Label htmlFor="name">Name</Label>
                        <Input
                            id="name"
                            type="text"
                            required
                            autoFocus
                            autoComplete="name"
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            disabled={processing}
                            placeholder="Full name"
                        />
                        <InputError message={errors.name} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="email">Email address</Label>
                        <Input
                            id="email"
                            type="email"
                            required
                            autoComplete="email"
                            value={data.email}
                            onChange={(e) => setData('email', e.target.value)}
                            disabled={processing}
                            placeholder="email@example.com"
                        />
                        <InputError message={errors.email} />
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
                        <InputError message={errors.role ?? options.error ?? undefined} />
                        {options.loading && (
                            <p className="text-muted-foreground flex items-center gap-1.5 text-xs" role="status">
                                <LoaderCircle className="size-3.5 animate-spin" /> Loading roles…
                            </p>
                        )}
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
                        <Label htmlFor="password">Password</Label>
                        <Input
                            id="password"
                            type="password"
                            required
                            autoComplete="new-password"
                            value={data.password}
                            onChange={(e) => setData('password', e.target.value)}
                            disabled={processing}
                            placeholder="Password"
                        />
                        <PasswordHint />
                        <InputError message={errors.password} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="password_confirmation">Confirm password</Label>
                        <Input
                            id="password_confirmation"
                            type="password"
                            required
                            autoComplete="new-password"
                            value={data.password_confirmation}
                            onChange={(e) => setData('password_confirmation', e.target.value)}
                            disabled={processing}
                            placeholder="Confirm password"
                        />
                        <InputError message={errors.password_confirmation} />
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
                    Already have an account? <TextLink to="/login">Log in</TextLink>
                </div>
            </form>
        </AuthLayout>
    );
}
