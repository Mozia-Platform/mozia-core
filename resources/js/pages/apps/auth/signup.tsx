import { Head, Link } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import InputError from '@/components/input-error';
import { Button } from '@/ui/button';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';
import { Spinner } from '@/ui/spinner';

type AppInfo = {
    id: number;
    name: string;
    slug: string;
    description: string | null;
};

function getCsrfToken(): string {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

export default function AppSignup({ app }: { app: AppInfo }) {
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const [generalError, setGeneralError] = useState('');

    const [formData, setFormData] = useState({
        name: '',
        email: '',
        password: '',
        password_confirmation: '',
    });

    function updateField(field: string, value: string) {
        setFormData((prev) => ({ ...prev, [field]: value }));
    }

    async function handleSubmit(e: FormEvent) {
        e.preventDefault();
        setIsSubmitting(true);
        setErrors({});
        setGeneralError('');

        try {
            const response = await fetch(`/api/apps/${app.id}/auth/signup`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': getCsrfToken(),
                },
                credentials: 'same-origin',
                body: JSON.stringify(formData),
            });

            const data = await response.json();

            if (!response.ok) {
                if (data.errors) {
                    const flatErrors: Record<string, string[]> = {};
                    for (const [key, value] of Object.entries(data.errors)) {
                        flatErrors[key] = Array.isArray(value)
                            ? value
                            : [String(value)];
                    }
                    setErrors(flatErrors);
                } else {
                    setGeneralError(data.message || 'Signup failed.');
                }
                return;
            }

            // Store the token for API calls
            if (data.data?.token) {
                localStorage.setItem(
                    `mozia_app_${app.id}_token`,
                    data.data.token,
                );
                localStorage.setItem(
                    `mozia_app_${app.id}_user`,
                    JSON.stringify(data.data.user),
                );
            }

            // Redirect to app dashboard
            window.location.href = `/apps/${app.id}`;
        } catch {
            setGeneralError('An unexpected error occurred. Please try again.');
        } finally {
            setIsSubmitting(false);
        }
    }

    return (
        <div className="flex min-h-svh flex-col items-center justify-center gap-6 bg-background p-6 md:p-10">
            <Head title={`Sign up – ${app.name}`} />
            <div className="w-full max-w-sm">
                <div className="flex flex-col gap-8">
                    <div className="flex flex-col items-center gap-4">
                        <div className="mb-1 flex h-9 w-9 items-center justify-center rounded-md">
                            <AppLogoIcon className="size-9 object-contain" />
                        </div>
                        <div className="space-y-2 text-center">
                            <h1 className="text-xl font-medium">
                                Create an account on {app.name}
                            </h1>
                            <p className="text-center text-sm text-muted-foreground">
                                Enter your details below to sign up
                            </p>
                        </div>
                    </div>

                    {generalError && (
                        <div className="rounded-md bg-red-50 p-3 text-center text-sm text-red-600 dark:bg-red-950 dark:text-red-400">
                            {generalError}
                        </div>
                    )}

                    <form
                        onSubmit={handleSubmit}
                        className="flex flex-col gap-6"
                    >
                        <div className="grid gap-6">
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    type="text"
                                    value={formData.name}
                                    onChange={(e) =>
                                        updateField('name', e.target.value)
                                    }
                                    required
                                    autoFocus
                                    tabIndex={1}
                                    autoComplete="name"
                                    placeholder="Full name"
                                />
                                <InputError message={errors.name?.[0]} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>
                                <Input
                                    id="email"
                                    type="email"
                                    value={formData.email}
                                    onChange={(e) =>
                                        updateField('email', e.target.value)
                                    }
                                    required
                                    tabIndex={2}
                                    autoComplete="email"
                                    placeholder="email@example.com"
                                />
                                <InputError message={errors.email?.[0]} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password">Password</Label>
                                <Input
                                    id="password"
                                    type="password"
                                    value={formData.password}
                                    onChange={(e) =>
                                        updateField('password', e.target.value)
                                    }
                                    required
                                    tabIndex={3}
                                    autoComplete="new-password"
                                    placeholder="Password"
                                />
                                <InputError message={errors.password?.[0]} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="password_confirmation">
                                    Confirm password
                                </Label>
                                <Input
                                    id="password_confirmation"
                                    type="password"
                                    value={formData.password_confirmation}
                                    onChange={(e) =>
                                        updateField(
                                            'password_confirmation',
                                            e.target.value,
                                        )
                                    }
                                    required
                                    tabIndex={4}
                                    autoComplete="new-password"
                                    placeholder="Confirm password"
                                />
                                <InputError
                                    message={errors.password_confirmation?.[0]}
                                />
                            </div>

                            <Button
                                type="submit"
                                className="mt-2 w-full"
                                tabIndex={5}
                                disabled={isSubmitting}
                            >
                                {isSubmitting && <Spinner className="mr-2" />}
                                Create account
                            </Button>
                        </div>

                        <div className="text-center text-sm text-muted-foreground">
                            Already have an account?{' '}
                            <Link
                                href={`/apps/${app.id}/auth/login`}
                                className="text-primary underline-offset-4 hover:underline"
                                tabIndex={6}
                            >
                                Log in
                            </Link>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    );
}
