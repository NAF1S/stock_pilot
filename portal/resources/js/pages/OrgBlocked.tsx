import { Clock, CreditCard, LogOut, ShieldAlert } from 'lucide-react';
import { useNavigate } from 'react-router-dom';
import { useAuth, type OrgStatus } from '../lib/auth';
import { Logo } from '../components/Logo';
import { ThemeToggle } from '../components/ThemeToggle';
import { Button } from '../components/ui';

const COPY: Record<OrgStatus, { title: string; body: string; icon: typeof Clock }> = {
    pending: {
        title: 'Awaiting approval',
        body: 'Your workspace has been created but is not active yet. Our team reviews every new workspace before it goes live.',
        icon: Clock,
    },
    on_hold: {
        title: 'Account on hold',
        body: 'Access is paused on this workspace, usually because a subscription payment is outstanding.',
        icon: CreditCard,
    },
    cancelled: {
        title: 'Subscription cancelled',
        body: 'This workspace is no longer active. Reactivate to regain access to your inventory data.',
        icon: ShieldAlert,
    },
    active: {
        title: 'Workspace active',
        body: 'This workspace is active.',
        icon: Clock,
    },
};

/**
 * Shown instead of the app whenever the master has not approved this
 * workspace. The API enforces the same rule, so this is a courtesy screen,
 * not the gate itself.
 */
export default function OrgBlocked() {
    const { user, logout } = useAuth();
    const navigate = useNavigate();
    const org = user?.organization;

    const status = (org?.status ?? 'pending') as OrgStatus;
    const copy = COPY[status] ?? COPY.pending;
    const Icon = copy.icon;

    const signOut = async () => {
        await logout();
        navigate('/login', { replace: true });
    };

    return (
        <div className="flex min-h-screen flex-col bg-surface-sunken">
            <header className="flex h-14 items-center justify-between border-b-2 border-line-strong bg-surface px-4 sm:px-6">
                <Logo size="sm" />
                <ThemeToggle />
            </header>

            <main className="flex flex-1 items-center justify-center px-4 py-10">
                <div className="w-full max-w-md border-2 border-line-strong bg-surface">
                    <div className="border-b-2 border-line-strong p-5">
                        <span className="grid size-10 place-items-center border-2 border-line-strong text-ink-muted">
                            <Icon className="size-5" aria-hidden="true" />
                        </span>
                        <h1 className="mt-3 text-xl font-bold tracking-tight text-ink">{copy.title}</h1>
                        <p className="mt-1.5 text-sm text-ink-muted">{copy.body}</p>
                    </div>

                    <div className="space-y-3 p-5">
                        <dl className="divide-y divide-line border border-line">
                            <div className="flex items-center justify-between gap-3 px-3 py-2">
                                <dt className="text-xs text-ink-subtle">Workspace</dt>
                                <dd className="truncate text-sm font-medium text-ink">{org?.name ?? '—'}</dd>
                            </div>
                            <div className="flex items-center justify-between gap-3 px-3 py-2">
                                <dt className="text-xs text-ink-subtle">Status</dt>
                                <dd className="sp-code text-sm uppercase text-ink">{status}</dd>
                            </div>
                            {org?.status_reason && (
                                <div className="px-3 py-2">
                                    <dt className="text-xs text-ink-subtle">Note from our team</dt>
                                    <dd className="mt-1 text-sm text-ink">{org.status_reason}</dd>
                                </div>
                            )}
                        </dl>

                        <a
                            href="mailto:stockpilot@apigateway.live"
                            className="flex min-h-10 w-full items-center justify-center gap-2 border-2 border-line-strong px-4 text-sm font-semibold text-ink hover:bg-surface-sunken"
                        >
                            Contact support
                        </a>

                        <Button variant="secondary" className="w-full" onClick={signOut}>
                            <LogOut className="size-4" aria-hidden="true" />
                            Sign out
                        </Button>
                    </div>
                </div>
            </main>
        </div>
    );
}
