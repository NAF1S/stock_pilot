import React, { useEffect, useState } from 'react';
import { Navigate, Link } from 'react-router-dom';
import { ArrowLeft, Eye, EyeOff, KeyRound, ShieldCheck } from 'lucide-react';
import { AuthLayout } from '../../layouts/AuthLayout';
import { Button, Flash, Input } from '../../components/ui';
import { errMsg } from '../../lib/api';
import { useAdminAuth } from '../lib/auth';

/** Formats remaining seconds as m:ss. */
function countdown(seconds: number): string {
    const m = Math.floor(Math.max(0, seconds) / 60);
    const s = Math.max(0, seconds) % 60;
    return `${m}:${s.toString().padStart(2, '0')}`;
}

export default function AdminLogin() {
    const { master, challenge, startLogin, verifyOtp, cancelChallenge } = useAdminAuth();

    const [email, setEmail] = useState('jubayernafim@gmail.com');
    const [password, setPassword] = useState('');
    const [showPassword, setShowPassword] = useState(false);
    const [code, setCode] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [loading, setLoading] = useState(false);
    const [remaining, setRemaining] = useState(0);

    useEffect(() => {
        if (!challenge) return;
        setRemaining(challenge.expiresIn);
        const timer = window.setInterval(() => {
            setRemaining((r) => (r > 0 ? r - 1 : 0));
        }, 1000);
        return () => window.clearInterval(timer);
    }, [challenge]);

    if (master) return <Navigate to="/dashboard" replace />;

    const submitPassword = async (e: React.FormEvent) => {
        e.preventDefault();
        setLoading(true);
        setError(null);
        try {
            await startLogin(email.trim(), password);
            setCode('');
        } catch (err) {
            setError(errMsg(err));
        } finally {
            setLoading(false);
        }
    };

    const submitCode = async (e: React.FormEvent) => {
        e.preventDefault();
        setLoading(true);
        setError(null);
        try {
            await verifyOtp(code.trim());
        } catch (err) {
            setError(errMsg(err));
            setCode('');
        } finally {
            setLoading(false);
        }
    };

    if (challenge) {
        return (
            <AuthLayout
                title="Enter your code"
                subtitle={`We emailed a 6-digit code to ${challenge.emailMasked}.`}
                badge="Step 2 of 2"
            >
                <div className="border-2 border-line bg-surface p-4 sm:p-5">
                    <form onSubmit={submitCode} className="space-y-3.5" noValidate>
                        <Flash message={error} tone="red" />

                        <div>
                            <Input
                                label="Verification code"
                                inputMode="numeric"
                                autoComplete="one-time-code"
                                autoFocus
                                maxLength={6}
                                placeholder="000000"
                                value={code}
                                onChange={(e) => setCode(e.target.value.replace(/\D/g, '').slice(0, 6))}
                                className="sp-code text-center text-lg tracking-[0.5em]"
                                required
                            />
                            <p className="mt-1.5 text-xs text-ink-subtle">
                                {remaining > 0 ? (
                                    <>Expires in {countdown(remaining)}</>
                                ) : (
                                    <span className="text-danger">This code has expired. Go back and sign in again.</span>
                                )}
                            </p>
                        </div>

                        <Button type="submit" className="w-full" loading={loading} disabled={code.length !== 6 || remaining <= 0}>
                            <KeyRound className="size-4" aria-hidden="true" />
                            Verify and continue
                        </Button>

                        <button
                            type="button"
                            onClick={() => {
                                cancelChallenge();
                                setError(null);
                                setCode('');
                            }}
                            className="flex w-full items-center justify-center gap-1.5 py-1 text-xs font-semibold text-ink-subtle hover:text-ink"
                        >
                            <ArrowLeft className="size-3.5" aria-hidden="true" />
                            Start over
                        </button>
                    </form>
                </div>
            </AuthLayout>
        );
    }

    return (
        <AuthLayout
            title="Master sign in"
            subtitle="Platform control plane. Authorized operators only."
            badge="Step 1 of 2"
        >
            <div className="border-2 border-line bg-surface p-4 sm:p-5">
                <form onSubmit={submitPassword} className="space-y-3.5" noValidate>
                    <Flash message={error} tone="red" />

                    <Input
                        label="Master email"
                        type="email"
                        autoComplete="username"
                        value={email}
                        onChange={(e) => setEmail(e.target.value)}
                        hint="Only the configured master address can sign in."
                        required
                    />

                    <div className="relative">
                        <Input
                            label="Password"
                            type={showPassword ? 'text' : 'password'}
                            autoComplete="current-password"
                            placeholder="Your password"
                            value={password}
                            onChange={(e) => setPassword(e.target.value)}
                            className="pr-10"
                            required
                        />
                        <button
                            type="button"
                            onClick={() => setShowPassword((v) => !v)}
                            aria-label={showPassword ? 'Hide password' : 'Show password'}
                            className="absolute right-1 bottom-0.5 grid size-8 place-items-center text-ink-subtle hover:bg-surface-sunken hover:text-ink"
                        >
                            {showPassword ? (
                                <EyeOff className="size-4" aria-hidden="true" />
                            ) : (
                                <Eye className="size-4" aria-hidden="true" />
                            )}
                        </button>
                    </div>

                    <div className="flex items-center justify-end">
                        <Link
                            to="/admin/forgot"
                            className="text-xs font-semibold text-brand-600 hover:text-brand-700 dark:text-brand-300"
                        >
                            Forgot password?
                        </Link>
                    </div>

                    <Button type="submit" className="w-full" loading={loading}>
                        <ShieldCheck className="size-4" aria-hidden="true" />
                        Continue
                    </Button>

                    <p className="text-center text-xs text-ink-subtle">
                        Next you will enter a code we email you. Both steps are required.
                    </p>
                </form>
            </div>
        </AuthLayout>
    );
}
