import React, { useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { ArrowLeft, MailCheck } from 'lucide-react';
import { AuthLayout } from '../../layouts/AuthLayout';
import { Button, Flash, Input } from '../../components/ui';
import { apiPost, errMsg } from '../../lib/api';
import { getCsrfCookie } from '../../bootstrap';

/**
 * Step 1 of the master password reset: request a code.
 *
 * On success it goes straight to the code-entry screen rather than parking the
 * user on a "we sent an email" page — the next thing they need is the field
 * for the code that just arrived.
 *
 * The response is intentionally identical whether or not the address belongs
 * to the master account, so this page can never be used to discover which
 * address owns the panel.
 */
export default function AdminForgotPassword() {
    const navigate = useNavigate();

    const [email, setEmail] = useState('jubayernafim@gmail.com');
    const [error, setError] = useState<string | null>(null);
    const [mailFailed, setMailFailed] = useState(false);
    const [loading, setLoading] = useState(false);

    const submit = async (e: React.FormEvent) => {
        e.preventDefault();
        setLoading(true);
        setError(null);
        setMailFailed(false);
        try {
            await getCsrfCookie();
            const res = await apiPost<{ ok: boolean; message?: string; mail_failed?: boolean }>(
                '/admin/auth/forgot',
                { email: email.trim() },
            );

            if (res.mail_failed) {
                setMailFailed(true);
                setError('The email could not be delivered. Use the command-line fallback below.');
                return;
            }

            // Straight to the OTP + new-password screen.
            navigate(`/reset?email=${encodeURIComponent(email.trim())}&sent=1`, { replace: true });
        } catch (err) {
            setError(errMsg(err));
        } finally {
            setLoading(false);
        }
    };

    return (
        <AuthLayout
            title="Reset master password"
            subtitle="We will email a 6-digit code to the master address."
            badge="Password reset"
            backTo="/"
            backLabel="Back to sign in"
        >
            <div className="border-2 border-line bg-surface p-4 sm:p-5">
                <form onSubmit={submit} className="space-y-3.5" noValidate>
                    <Flash message={error} tone="red" />

                    {mailFailed && (
                        <div className="border border-line border-l-2 border-l-danger bg-surface px-3 py-2.5 text-sm">
                            <p className="font-semibold text-ink">Reset directly on the server instead:</p>
                            <code className="sp-code mt-1.5 block break-all text-xs">
                                php artisan master:provision --password='your-new-password'
                            </code>
                        </div>
                    )}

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
                        to="/"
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
