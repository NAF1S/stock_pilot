import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { useState } from 'react';
import {
    Building2,
    CheckCircle2,
    Clock,
    CreditCard,
    Package,
    ShoppingCart,
    Store,
    TrendingUp,
    Users,
} from 'lucide-react';
import { apiGet, apiPatch, errMsg } from '../../lib/api';
import { Badge, Button, Card, EmptyState, Flash, PageHeader, StatCard } from '../../components/ui';
import { ErrorState, StatSkeleton } from '../../components/ui/States';
import { number } from '../../lib/format';
import { actionLabel, actionTone } from '../lib/status';

interface Totals {
    organizations: number;
    by_status: { pending: number; active: number; on_hold: number; cancelled: number };
    users: number;
    stores: number;
    items: number;
    products: number;
    orders: number;
    orders_30d: number;
}

interface PendingOrg {
    id: number;
    name: string;
    created_at: string;
    users: number;
    stores: number;
    items: number;
}

interface AtRiskOrg {
    id: number;
    name: string;
    stores: number;
    orders: number;
    items: number;
}

interface ActivityRow {
    id: number;
    action: string;
    master: string | null;
    organization: string | null;
    organization_id: number | null;
    created_at: string;
}

interface Overview {
    totals: Totals;
    pending_queue: PendingOrg[];
    at_risk: AtRiskOrg[];
    signups: { date: string; count: number }[];
    recent_activity: ActivityRow[];
}

export default function AdminDashboard() {
    const qc = useQueryClient();
    const navigate = useNavigate();
    const [flash, setFlash] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    const { data, isLoading, error: queryError, refetch } = useQuery({
        queryKey: ['admin', 'overview'],
        queryFn: () => apiGet<Overview>('/admin/overview'),
    });

    const setStatus = useMutation({
        mutationFn: ({ id, status, reason }: { id: number; status: string; reason?: string }) =>
            apiPatch(`/admin/organizations/${id}/status`, { status, reason }),
        onSuccess: (_res, vars) => {
            qc.invalidateQueries({ queryKey: ['admin'] });
            setFlash(vars.status === 'active' ? 'Workspace approved.' : 'Workspace updated.');
        },
        onError: (e) => setError(errMsg(e)),
    });

    const totals = data?.totals;
    const maxSignup = Math.max(1, ...(data?.signups.map((s) => s.count) ?? [1]));

    return (
        <>
            <PageHeader
                title="Control plane"
                subtitle="Every workspace, how much of the product it uses, and what needs your decision."
                actions={
                    <Button variant="secondary" size="sm" onClick={() => navigate('/organizations')}>
                        <Building2 className="size-3.5" aria-hidden="true" />
                        All workspaces
                    </Button>
                }
            />

            <div className="space-y-4">
                <Flash message={flash} tone="green" />
                <Flash message={error} tone="red" />

                {queryError ? (
                    <ErrorState what="the overview" detail={errMsg(queryError)} onRetry={() => refetch()} />
                ) : isLoading || !totals ? (
                    <StatSkeleton count={4} />
                ) : (
                    <>
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <StatCard
                                label="Workspaces"
                                value={number(totals.organizations, 0)}
                                sub={`${totals.by_status.active} active`}
                                tone="blue"
                                icon={<Building2 className="size-4" aria-hidden="true" />}
                            />
                            <StatCard
                                label="Awaiting approval"
                                value={number(totals.by_status.pending, 0)}
                                sub="needs a decision"
                                tone={totals.by_status.pending > 0 ? 'amber' : 'gray'}
                                icon={<Clock className="size-4" aria-hidden="true" />}
                            />
                            <StatCard
                                label="On hold"
                                value={number(totals.by_status.on_hold, 0)}
                                sub={`${totals.by_status.cancelled} cancelled`}
                                tone={totals.by_status.on_hold > 0 ? 'red' : 'gray'}
                                icon={<CreditCard className="size-4" aria-hidden="true" />}
                            />
                            <StatCard
                                label="Orders (30 days)"
                                value={number(totals.orders_30d, 0)}
                                sub={`${number(totals.orders, 0)} all time`}
                                tone="green"
                                icon={<TrendingUp className="size-4" aria-hidden="true" />}
                            />
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <StatCard label="Users" value={number(totals.users, 0)} tone="gray" icon={<Users className="size-4" aria-hidden="true" />} />
                            <StatCard label="Shops connected" value={number(totals.stores, 0)} tone="gray" icon={<Store className="size-4" aria-hidden="true" />} />
                            <StatCard label="Items" value={number(totals.items, 0)} tone="gray" icon={<Package className="size-4" aria-hidden="true" />} />
                            <StatCard label="Products" value={number(totals.products, 0)} tone="gray" icon={<ShoppingCart className="size-4" aria-hidden="true" />} />
                        </div>

                        <div className="grid gap-4 lg:grid-cols-3">
                            <Card
                                className="lg:col-span-2"
                                title="Approval queue"
                                description="New workspaces cannot use the product until you approve them."
                            >
                                {data.pending_queue.length === 0 ? (
                                    <EmptyState
                                        icon={<CheckCircle2 className="size-5" />}
                                        title="Nothing waiting"
                                        hint="Every registered workspace has been reviewed."
                                    />
                                ) : (
                                    <ul className="divide-y divide-line">
                                        {data.pending_queue.map((org) => (
                                            <li key={org.id} className="flex flex-wrap items-center gap-2 py-2.5 first:pt-0 last:pb-0">
                                                <button
                                                    type="button"
                                                    onClick={() => navigate(`/organizations/${org.id}`)}
                                                    className="min-w-0 flex-1 text-left"
                                                >
                                                    <span className="block truncate text-sm font-semibold text-ink">{org.name}</span>
                                                    <span className="sp-code">
                                                        {org.users} users · {org.stores} shops · {org.items} items
                                                    </span>
                                                </button>
                                                <Button
                                                    size="sm"
                                                    loading={setStatus.isPending && setStatus.variables?.id === org.id}
                                                    onClick={() => setStatus.mutate({ id: org.id, status: 'active' })}
                                                >
                                                    Approve
                                                </Button>
                                                <Button
                                                    size="sm"
                                                    variant="secondary"
                                                    onClick={() => navigate(`/organizations/${org.id}`)}
                                                >
                                                    Review
                                                </Button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </Card>

                            <Card title="Signups, last 14 days" description="New workspaces per day.">
                                <div className="flex h-32 items-end gap-1">
                                    {data.signups.map((d) => (
                                        <div key={d.date} className="group flex flex-1 flex-col items-center justify-end gap-1" title={`${d.date}: ${d.count}`}>
                                            <span className="sp-code text-[10px] text-ink-subtle opacity-0 group-hover:opacity-100">
                                                {d.count}
                                            </span>
                                            <div
                                                className="w-full bg-brand-600/80"
                                                style={{ height: `${Math.max(2, (d.count / maxSignup) * 100)}%` }}
                                            />
                                        </div>
                                    ))}
                                </div>
                                <div className="mt-2 flex justify-between text-[10px] text-ink-subtle">
                                    <span>{data.signups[0]?.date.slice(5)}</span>
                                    <span>{data.signups[data.signups.length - 1]?.date.slice(5)}</span>
                                </div>
                            </Card>
                        </div>

                        <div className="grid gap-4 lg:grid-cols-2">
                            <Card title="Needs attention" description="Active workspaces with no shop or no orders.">
                                {data.at_risk.length === 0 ? (
                                    <EmptyState title="All active workspaces are engaged" hint="Every approved workspace has a shop and at least one order." />
                                ) : (
                                    <ul className="divide-y divide-line">
                                        {data.at_risk.map((org) => (
                                            <li key={org.id} className="flex items-center justify-between gap-2 py-2 first:pt-0 last:pb-0">
                                                <button
                                                    type="button"
                                                    onClick={() => navigate(`/organizations/${org.id}`)}
                                                    className="min-w-0 text-left text-sm font-medium text-ink hover:underline"
                                                >
                                                    <span className="truncate">{org.name}</span>
                                                </button>
                                                <span className="flex shrink-0 gap-1">
                                                    {org.stores === 0 && <Badge tone="amber">no shop</Badge>}
                                                    {org.orders === 0 && <Badge tone="amber">no orders</Badge>}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </Card>

                            <Card
                                title="Recent master activity"
                                description="Every action you take is logged."
                                actions={
                                    <Button size="sm" variant="ghost" onClick={() => navigate('/activity')}>
                                        View all
                                    </Button>
                                }
                            >
                                {data.recent_activity.length === 0 ? (
                                    <EmptyState title="No activity yet" hint="Approvals, holds and logins appear here." />
                                ) : (
                                    <ul className="divide-y divide-line">
                                        {data.recent_activity.map((a) => (
                                            <li key={a.id} className="flex items-start justify-between gap-2 py-2 first:pt-0 last:pb-0">
                                                <div className="min-w-0">
                                                    <p className="truncate text-sm text-ink">{actionLabel(a.action)}</p>
                                                    <p className="truncate text-xs text-ink-subtle">
                                                        {a.organization ?? 'platform'}
                                                        {a.master ? ` · ${a.master}` : ''}
                                                    </p>
                                                </div>
                                                <Badge tone={actionTone(a.action)}>{new Date(a.created_at).toLocaleDateString()}</Badge>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </Card>
                        </div>
                    </>
                )}
            </div>
        </>
    );
}
