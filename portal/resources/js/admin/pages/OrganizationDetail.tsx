import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useParams } from 'react-router-dom';
import { useState } from 'react';
import { ArrowLeft, Plug, Store } from 'lucide-react';
import { apiGet, apiPatch, errMsg } from '../../lib/api';
import { Badge, Button, Card, EmptyState, Flash, Modal, PageHeader, StatCard, Switch, Textarea } from '../../components/ui';
import { ErrorState, StatSkeleton } from '../../components/ui/States';
import { date, dateTime, number } from '../../lib/format';
import { actionLabel, actionTone, orgStatusLabel, orgStatusTone, type OrgStatus } from '../lib/status';

interface OrgDetail {
    organization: {
        id: number;
        name: string;
        status: OrgStatus;
        status_reason: string | null;
        status_changed_at: string | null;
        approved_at: string | null;
        cancelled_at: string | null;
        currency: string;
        created_at: string;
        usage: {
            users: number;
            stores: number;
            items: number;
            products: number;
            orders: number;
            orders_30d: number;
        };
    };
    users: {
        id: number;
        name: string;
        email: string;
        role: string;
        is_active: boolean;
        last_login_at: string | null;
    }[];
    stores: {
        id: number;
        name: string;
        store_url: string | null;
        plugin_version: string | null;
        is_active: boolean;
        revoked_at: string | null;
        last_seen_at: string | null;
        last_sync_at: string | null;
        last_error: string | null;
        sync_count: number;
    }[];
    activity: {
        id: number;
        action: string;
        master: string | null;
        before: Record<string, unknown> | null;
        after: Record<string, unknown> | null;
        ip: string | null;
        created_at: string;
    }[];
}

export default function OrganizationDetail() {
    const { id } = useParams<{ id: string }>();
    const qc = useQueryClient();

    const [flash, setFlash] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [holdOpen, setHoldOpen] = useState(false);
    const [cancelOpen, setCancelOpen] = useState(false);
    const [reason, setReason] = useState('');

    const { data, isLoading, error: queryError, refetch } = useQuery({
        queryKey: ['admin', 'organization', id],
        queryFn: () => apiGet<OrgDetail>(`/admin/organizations/${id}`),
        enabled: Boolean(id),
    });

    const invalidate = () => {
        qc.invalidateQueries({ queryKey: ['admin'] });
    };

    const setStatus = useMutation({
        mutationFn: ({ status, reason }: { status: string; reason?: string }) =>
            apiPatch(`/admin/organizations/${id}/status`, { status, reason }),
        onSuccess: (_r, vars) => {
            invalidate();
            setHoldOpen(false);
            setCancelOpen(false);
            setReason('');
            setFlash(`Workspace ${orgStatusLabel(vars.status).toLowerCase()}.`);
        },
        onError: (e) => setError(errMsg(e)),
    });

    const setUserActive = useMutation({
        mutationFn: ({ userId, isActive }: { userId: number; isActive: boolean }) =>
            apiPatch(`/admin/organizations/${id}/users/${userId}/active`, { is_active: isActive }),
        onSuccess: (_r, vars) => {
            invalidate();
            setFlash(vars.isActive ? 'Member re-enabled.' : 'Member disabled.');
        },
        onError: (e) => setError(errMsg(e)),
    });

    if (queryError) {
        return (
            <>
                <PageHeader title="Workspace" breadcrumb={<BackLink />} />
                <ErrorState what="this workspace" detail={errMsg(queryError)} onRetry={() => refetch()} />
            </>
        );
    }

    if (isLoading || !data) {
        return (
            <>
                <PageHeader title="Workspace" breadcrumb={<BackLink />} />
                <StatSkeleton count={4} />
            </>
        );
    }

    const { organization: org, users, stores, activity } = data;
    const u = org.usage;

    return (
        <>
            <PageHeader
                title={org.name}
                breadcrumb={<BackLink />}
                subtitle={`Workspace #${org.id} · joined ${date(org.created_at)}${org.approved_at ? ` · approved ${date(org.approved_at)}` : ''}`}
                actions={
                    <div className="flex flex-wrap items-center gap-2">
                        <Badge tone={orgStatusTone(org.status)} dot>
                            {orgStatusLabel(org.status)}
                        </Badge>
                        {org.status === 'pending' && (
                            <Button size="sm" onClick={() => setStatus.mutate({ status: 'active' })}>
                                Approve
                            </Button>
                        )}
                        {org.status === 'active' && (
                            <Button size="sm" variant="secondary" onClick={() => setHoldOpen(true)}>
                                Put on hold
                            </Button>
                        )}
                        {(org.status === 'on_hold' || org.status === 'cancelled') && (
                            <Button size="sm" onClick={() => setStatus.mutate({ status: 'active' })}>
                                Reactivate
                            </Button>
                        )}
                        {org.status !== 'cancelled' && (
                            <Button size="sm" variant="ghost" onClick={() => setCancelOpen(true)}>
                                Cancel
                            </Button>
                        )}
                    </div>
                }
            />

            <div className="space-y-4">
                <Flash message={flash} tone="green" />
                <Flash message={error} tone="red" />

                {org.status_reason && (
                    <div className="border border-line border-l-2 border-l-danger bg-surface px-3 py-2.5 text-sm">
                        <span className="font-semibold text-ink">Reason on file: </span>
                        <span className="text-ink-muted">{org.status_reason}</span>
                    </div>
                )}

                <div className="grid gap-3 sm:grid-cols-3 lg:grid-cols-6">
                    <StatCard label="Users" value={number(u.users, 0)} tone="gray" />
                    <StatCard label="Shops" value={number(u.stores, 0)} tone="gray" />
                    <StatCard label="Items" value={number(u.items, 0)} tone="gray" />
                    <StatCard label="Products" value={number(u.products, 0)} tone="gray" />
                    <StatCard label="Orders" value={number(u.orders, 0)} tone="gray" />
                    <StatCard label="Orders 30d" value={number(u.orders_30d, 0)} tone="blue" />
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Card title="Team" description="Disable one member without halting the whole workspace.">
                        {users.length === 0 ? (
                            <EmptyState title="No users" hint="This workspace has no member accounts." />
                        ) : (
                            <ul className="divide-y divide-line">
                                {users.map((member) => (
                                    <li key={member.id} className="py-2.5 first:pt-0 last:pb-0">
                                        <Switch
                                            checked={member.is_active}
                                            disabled={setUserActive.isPending}
                                            onChange={(next) => setUserActive.mutate({ userId: member.id, isActive: next })}
                                            label={member.name}
                                            description={`${member.email} · ${member.role}${member.last_login_at ? ` · last seen ${dateTime(member.last_login_at)}` : ''}`}
                                        />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>

                    <Card title="Shops" description="WooCommerce connections and their health.">
                        {stores.length === 0 ? (
                            <EmptyState icon={<Plug className="size-5" />} title="No shops connected" hint="The tenant has not linked WooCommerce yet." />
                        ) : (
                            <ul className="divide-y divide-line">
                                {stores.map((store) => (
                                    <li key={store.id} className="flex items-start justify-between gap-3 py-2.5 first:pt-0 last:pb-0">
                                        <div className="min-w-0">
                                            <p className="flex items-center gap-1.5 truncate text-sm font-medium text-ink">
                                                <Store className="size-3.5 shrink-0 text-ink-subtle" aria-hidden="true" />
                                                {store.name}
                                            </p>
                                            <p className="sp-code truncate">{store.store_url ?? 'no URL'}</p>
                                            <p className="text-[11px] text-ink-subtle">
                                                {store.last_sync_at ? `synced ${dateTime(store.last_sync_at)}` : 'never synced'}
                                                {store.plugin_version ? ` · plugin ${store.plugin_version}` : ''}
                                                {` · ${store.sync_count} syncs`}
                                            </p>
                                            {store.last_error && (
                                                <p className="mt-0.5 truncate text-[11px] text-danger">{store.last_error}</p>
                                            )}
                                        </div>
                                        <Badge tone={store.revoked_at ? 'red' : store.is_active ? 'green' : 'gray'}>
                                            {store.revoked_at ? 'revoked' : store.is_active ? 'active' : 'inactive'}
                                        </Badge>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Card>
                </div>

                <Card title="Master history" description="Every master action on this workspace.">
                    {activity.length === 0 ? (
                        <EmptyState title="No master actions yet" hint="Approvals, holds and per-member changes are recorded here." />
                    ) : (
                        <ul className="divide-y divide-line">
                            {activity.map((a) => (
                                <li key={a.id} className="flex items-start justify-between gap-3 py-2 first:pt-0 last:pb-0">
                                    <div className="min-w-0">
                                        <p className="text-sm text-ink">{actionLabel(a.action)}</p>
                                        <p className="text-xs text-ink-subtle">
                                            {a.master ?? 'system'} · {dateTime(a.created_at)}
                                            {a.ip ? ` · ${a.ip}` : ''}
                                        </p>
                                    </div>
                                    <Badge tone={actionTone(a.action)}>{a.action}</Badge>
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>
            </div>

            <Modal
                open={holdOpen}
                onClose={() => setHoldOpen(false)}
                title={`Put ${org.name} on hold`}
                description="All members are signed out immediately and cannot log in until reactivated."
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setHoldOpen(false)}>
                            Cancel
                        </Button>
                        <Button
                            variant="danger"
                            loading={setStatus.isPending}
                            disabled={!reason.trim()}
                            onClick={() => setStatus.mutate({ status: 'on_hold', reason: reason.trim() })}
                        >
                            Put on hold
                        </Button>
                    </div>
                }
            >
                <Textarea
                    label="Reason (shown to the tenant)"
                    placeholder="e.g. Payment for November is outstanding."
                    value={reason}
                    onChange={(e) => setReason(e.target.value)}
                    rows={3}
                />
            </Modal>

            <Modal
                open={cancelOpen}
                onClose={() => setCancelOpen(false)}
                title={`Cancel ${org.name}`}
                description="The workspace is disabled and all sessions are revoked. You can reactivate it later."
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setCancelOpen(false)}>
                            Keep workspace
                        </Button>
                        <Button
                            variant="danger"
                            loading={setStatus.isPending}
                            disabled={!reason.trim()}
                            onClick={() => setStatus.mutate({ status: 'cancelled', reason: reason.trim() })}
                        >
                            Cancel subscription
                        </Button>
                    </div>
                }
            >
                <Textarea
                    label="Reason (shown to the tenant)"
                    placeholder="e.g. Subscription ended at the customer's request."
                    value={reason}
                    onChange={(e) => setReason(e.target.value)}
                    rows={3}
                />
            </Modal>
        </>
    );
}

function BackLink() {
    return (
        <Link to="/organizations" className="inline-flex items-center gap-1.5 text-xs font-semibold text-ink-subtle hover:text-ink">
            <ArrowLeft className="size-3.5" aria-hidden="true" />
            All workspaces
        </Link>
    );
}
