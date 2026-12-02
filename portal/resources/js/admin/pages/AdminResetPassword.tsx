import React, { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { CheckCircle2, KeyRound, MailCheck, ShieldCheck } from 'lucide-react';
import { AuthLayout } from '../../layouts/AuthLayout';
import { Button, Flash, Input } from '../../components/ui';
import { apiPost, errMsg } from '../../lib/api';
import { getCsrfCookie } from '../../bootstrap';

function countdown(total: number): string {
    const m = Math.floor(Math.max(0, total) / 60);
    const s = Math.max(0, total) % 60;
    return `${m}:${s.toString().padStart(2, '0')}`;
}

/** Mirrors the server rule so the user gets feedback before a round-trip. */
function strengthProblem(pw: string): string | null {
    if (pw.length < 12) return 'At least 12 characters.';
    if (!/[a-z]/.test(pw)) return 'Include a lowercase letter.';
    if (!/[A-Z]/.test(pw)) return 'Include an uppercase letter.';
    if (!/[0-9]/.test(pw)) return 'Include a number.';
    if (!/[^A-Za-z0-9]/.test(pw)) return 'Include a symbol.';
    return null;
}

/**
 * Step 2 of the master password reset: code + new password.
 *
 * The server identifies the challenge from the email, not from anything
 * handed out by the previous screen.
 */
export default function AdminResetPassword() {
    const [params] = useSearchParams();

    const [email, setEmail] = useState(params.get('email') ?? 'jubayernafim@gmail.com');
    const [sent] = useState(params.get('sent') === '1');
    const [code, setCode] = useState('');
    const [password, setPassword] = useState('');
    const [confirmation, setConfirmation] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [done, setDone] = useState(false);
    const [loading, setLoading] = useState(false);
    const [remaining, setRemaining] = useState(600);

    useEffect(() => {
        const timer = window.setInterval(() => setRemaining((r) => (r > 0 ? r - 1 : 0)), 1000);
        return () => window.clearInterval(timer);
    }, []);

    const submit = async (e: React.FormEvent) => {
        e.preventDefault();
        setError(null);

        if (code.length !== 6) {
            setError('Enter the 6-digit code from the email.');
            return;
        }
        if (password !== confirmation) {
            setError('The two passwords do not match.');
            return;
        }
        const problem = strengthProblem(password);
        if (problem) {
            setError(problem);
            return;
        }

        setLoading(true);
        try {
            await getCsrfCookie();
            await apiPost('/admin/auth/reset', {
                email: email.trim(),
                code,
                password,
                password_confirmation: confirmation,
            });
            setDone(true);
        } catch (err) {
            setError(errMsg(err));
            setCode('');
        } finally {
            setLoading(false);
        }
    };

    if (done) {
        return (
            <AuthLayout title="Password updated" subtitle="All master sessions were signed out.">
                <div className="space-y-3 border-2 border-line bg-surface p-4 sm:p-5">
                    <div className="flex size-10 items-center justify-center border border-line border-l-2 border-l-positive bg-surface-sunken text-positive">
                        <CheckCircle2 className="size-5" aria-hidden="true" />
                    </div>
                    <p className="text-sm leading-relaxed text-ink-muted">
                        Your master password has changed. Sign in again with the new password — you will still
                        need the emailed sign-in code.
                    </p>
                    <Link
                        to="/"
                        className="flex min-h-10 w-full items-center justify-center bg-brand-600 text-sm font-semibold text-white hover:bg-brand-700"
                    >
                        Go to sign in
                    </Link>
                </div>
            </AuthLayout>
        );
    }

    return (
        <AuthLayout
            title="Enter your reset code"
            subtitle={sent ? 'A 6-digit code is on its way to your inbox.' : 'Enter the emailed code and a new password.'}
            badge="Password reset"
            backTo="/forgot"
            backLabel="Request a new code"
        >
            <div className="border-2 border-line bg-surface p-4 sm:p-5">
                <form onSubmit={submit} className="space-y-3.5" noValidate>
                    <Flash message={error} tone="red" />

                    {sent && (
                        <div className="flex items-start gap-2 border border-line border-l-2 border-l-positive bg-surface-sunken px-3 py-2 text-xs text-ink-muted">
                            <MailCheck className="mt-0.5 size-3.5 shrink-0 text-positive" aria-hidden="true" />
                            <span>
                                Code sent to <span className="font-semibold text-ink">{email}</span>. It expires in
                                10 minutes.
                            </span>
                        </div>
                    )}

                    <div>
                        <Input
                            label="Reset code"
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            autoFocus
                            maxLength={6}
                            placeholder="000000"
                            value={code}
                            onChange={(e) => setCode(e.target.value.replace(/\D/g, '').slice(0, 6))}
                            className="sp-code text-center text-xl tracking-[0.5em]"
                            required
                        />
                        <p className="mt-1.5 text-xs text-ink-subtle">Expires in {countdown(remaining)}</p>
                    </div>

                    <Input
                        label="New password"
                        type="password"
                        autoComplete="new-password"
                        placeholder="At least 12 characters"
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                        hint="12+ chars, upper and lower case, a number and a symbol"
                        required
                    />

                    <Input
                        label="Confirm new password"
                        type="password"
                        autoComplete="new-password"
                        value={confirmation}
                        onChange={(e) => setConfirmation(e.target.value)}
                        required
                    />

                    <Button type="submit" className="w-full" loading={loading}>
                        <KeyRound className="size-4" aria-hidden="true" />
                        Set new password
                    </Button>

                    <p className="flex items-start gap-1.5 text-xs text-ink-subtle">
                        <ShieldCheck className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                        Changing the password signs out every master session.
                    </p>

                    <Link
                        to="/forgot"
                        className="flex items-center justify-center gap-1.5 py-1 text-xs font-semibold text-ink-subtle hover:text-ink"
                    >
                        Did not get the code? Send another
                    </Link>
                </form>
            </div>
        </AuthLayout>
    );
}
