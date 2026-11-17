import { type BreadcrumbItem, type User } from '@/types';
import { Transition } from '@headlessui/react';
import { FormEventHandler } from 'react';

import { Head } from '@/components/head';
import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useAuth, useUser } from '@/contexts/auth';
import { useConfirm } from '@/contexts/confirm';
import { useForm } from '@/hooks/use-form';
import { useOffices } from '@/hooks/use-offices';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Profile settings',
        href: '/settings/profile',
    },
];

export default function Profile() {
    const user = useUser();
    const { setUser } = useAuth();

    const { offices } = useOffices();

    const { data, setData, patch, errors, processing, recentlySuccessful } = useForm({
        name: user.name,
        email: user.email,
        office_id: user.office_id ? String(user.office_id) : '',
    });

    const confirm = useConfirm();

    const submit: FormEventHandler = async (e) => {
        e.preventDefault();
        const ok = await confirm({
            title: 'Save your profile?',
            description:
                data.email !== user.email
                    ? `Your sign-in e-mail changes to ${data.email}. Use it the next time you sign in.`
                    : 'Your name and college/office are updated everywhere they are shown.',
            confirmLabel: 'Save profile',
        });
        if (!ok) return;

        patch<{ user: User }>('/settings/profile', { onSuccess: (res) => setUser(res.data.user) });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Profile settings" />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall title="Profile information" description="Update your name and email address" />

                    <form onSubmit={submit} className="space-y-6">
                        <div className="grid gap-2">
                            <Label htmlFor="name">Name</Label>

                            <Input
                                id="name"
                                className="mt-1 block w-full"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                required
                                autoComplete="name"
                                placeholder="Full name"
                            />

                            <InputError className="mt-2" message={errors.name} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="email">Email address</Label>

                            <Input
                                id="email"
                                type="email"
                                className="mt-1 block w-full"
                                value={data.email}
                                onChange={(e) => setData('email', e.target.value)}
                                required
                                autoComplete="username"
                                placeholder="Email address"
                            />

                            <InputError className="mt-2" message={errors.email} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="office_id">College / office</Label>

                            <Select value={data.office_id} onValueChange={(v) => setData('office_id', v)}>
                                <SelectTrigger id="office_id" className="mt-1">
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

                            <InputError className="mt-2" message={errors.office_id} />
                        </div>

                        <InputError message={errors.form} />

                        <div className="flex items-center gap-4">
                            <Button disabled={processing}>Save</Button>

                            <Transition
                                show={recentlySuccessful}
                                enter="transition ease-in-out"
                                enterFrom="opacity-0"
                                leave="transition ease-in-out"
                                leaveTo="opacity-0"
                            >
                                <p className="text-muted-foreground text-sm">Saved</p>
                            </Transition>
                        </div>
                    </form>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
