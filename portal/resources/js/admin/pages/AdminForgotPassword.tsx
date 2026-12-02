import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowLeft, MailCheck } from 'lucide-react';
import { AuthLayout } from '../../layouts/AuthLayout';
import { Button, Flash, Input } from '../../components/ui';
import { apiPost, errMsg } from '../../lib/api';
import { getCsrfCookie } from '../../bootstrap';

/**
 * Step 1 of the master password reset: request a code.
 *
 * The response is intentionally identical whether or not the address belongs
 * to the master account, so this page can never be used to discover which
 * address owns the panel.
 */
export default function AdminForgotPassword() {
    const [email, setEmail] = useState('jubayernafim@gmail.com');
    const [sent, setSent] = useState(false);
    const [notice, setNotice] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [mailFailed, setMailFailed] = useState(false);
    const [loading, setLoading] = useState(false);

    const submit = async (e: React.FormEvent) => {
        e.preventDefault();
        setLoading(true);
        setError(null);
        try {
            await getCsrfCookie();
            const res = await apiPost<{ ok: boolean; message?: string; mail_failed?: boolean }>(
                '/admin/auth/forgot',
                { email: email.trim() },
            );
            setNotice(res.message ?? 'If that address belongs to the master account, a reset code is on its way.');
            setMailFailed(Boolean(res.mail_failed));
            setSent(true);
        } catch (err) {
            setError(errMsg(err));
        } finally {
            setLoading(false);
        }
    };

    if (sent) {
        return (
            <AuthLayout
                title="Check your email"
                subtitle="If the address is the master account, a 6-digit code is on its way."
                badge="Password reset"
                backTo="/admin"
                backLabel="Back to sign in"
            >
                <div className="space-y-3 border-2 border-line bg-surface p-4 sm:p-5">
                    <div className="flex size-10 items-center justify-center border border-line border-l-2 border-l-positive bg-surface-sunken text-positive">
                        <MailCheck className="size-5" aria-hidden="true" />
                    </div>

                    <Flash message={notice} tone="info" />

                    {mailFailed ? (
                        <div className="border border-line border-l-2 border-l-danger bg-surface px-3 py-2.5 text-sm">
                            <p className="font-semibold text-ink">The email could not be sent.</p>
                            <p className="mt-1 text-ink-muted">
                                Reset directly on the server instead:
                            </p>
                            <code className="sp-code mt-1.5 block break-all text-xs">
                                php artisan master:provision --password='your-new-password'
                            </code>
                        </div>
                    ) : (
                        <p className="text-sm text-ink-muted">
                            Enter the code on the next screen along with your new password. The code expires
                            in 10 minutes and can only be used once.
                        </p>
                    )}

                    <Link
                        to={`/admin/reset?email=${encodeURIComponent(email.trim())}`}
                        className="flex min-h-10 w-full items-center justify-center gap-1.5 bg-brand-600 text-sm font-semibold text-white hover:bg-brand-700"
                    >
                        I have a code
                    </Link>

                    <Link
                        to="/admin"
                        className="flex items-center justify-center gap-1.5 py-1 text-xs font-semibold text-ink-subtle hover:text-ink"
                    >
                        <ArrowLeft className="size-3.5" aria-hidden="true" />
                        Back to sign in
                    </Link>
                </div>
            </AuthLayout>
        );
    }

    return (
        <AuthLayout
            title="Reset master password"
            subtitle="We will email a 6-digit code to the master address."
            badge="Password reset"
            backTo="/admin"
            backLabel="Back to sign in"
        >
            <div className="border-2 border-line bg-surface p-4 sm:p-5">
                <form onSubmit={submit} className="space-y-3.5" noValidate>
                    <Flash message={error} tone="red" />

                    <Input
                        label="Master email"
                        type="email"
                        autoComplete="username"
                        value={email}
                        onChange={(e) => setEmail(e.target.value)}
                        required
                    />

                    <Button type="submit" className="w-full" loading={loading}>
                        <MailCheck className="size-4" aria-hidden="true" />
                        Send reset code
                    </Button>

                    <Link
                        to="/admin"
                        className="flex items-center justify-center gap-1.5 py-1 text-xs font-semibold text-ink-subtle hover:text-ink"
                    >
                        <ArrowLeft className="size-3.5" aria-hidden="true" />
                        Back to sign in
                    </Link>
                </form>
            </div>
        </AuthLayout>
    );
}
