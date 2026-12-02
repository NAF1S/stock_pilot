import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { useState } from 'react';
import { Building2, Search } from 'lucide-react';
import { apiGet, apiPatch, errMsg } from '../../lib/api';
import { Badge, Button, EmptyState, Flash, Input, Modal, PageHeader, Pagination, Tabs, Textarea } from '../../components/ui';
import { DataTable, type Column } from '../../components/ui/DataTable';
import { ErrorState, TableSkeleton } from '../../components/ui/States';
import { date } from '../../lib/format';
import { orgStatusLabel, orgStatusTone, type OrgStatus } from '../lib/status';

interface OrgRow {
    id: number;
    name: string;
    status: OrgStatus;
    status_reason: string | null;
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
}

interface OrgPage {
    data: OrgRow[];
    current_page: number;
    last_page: number;
    total: number;
}

const FILTERS: { id: string; label: string }[] = [
    { id: 'all', label: 'All' },
    { id: 'pending', label: 'Pending' },
    { id: 'active', label: 'Active' },
    { id: 'on_hold', label: 'On hold' },
    { id: 'cancelled', label: 'Cancelled' },
];

export default function Organizations() {
    const qc = useQueryClient();
    const navigate = useNavigate();

    const [filter, setFilter] = useState('all');
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [flash, setFlash] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    const [holdTarget, setHoldTarget] = useState<OrgRow | null>(null);
    const [cancelTarget, setCancelTarget] = useState<OrgRow | null>(null);
    const [reason, setReason] = useState('');

    const params = {
        page,
        per_page: 25,
        ...(filter !== 'all' ? { status: filter } : {}),
        ...(search.trim() ? { q: search.trim() } : {}),
    };

    const { data, isLoading, error: queryError, refetch } = useQuery({
        queryKey: ['admin', 'organizations', params],
        queryFn: () => apiGet<OrgPage>('/admin/organizations', params),
    });

    const setStatus = useMutation({
        mutationFn: ({ id, status, reason }: { id: number; status: string; reason?: string }) =>
            apiPatch(`/admin/organizations/${id}/status`, { status, reason }),
        onSuccess: (_res, vars) => {
            qc.invalidateQueries({ queryKey: ['admin'] });
            setHoldTarget(null);
            setCancelTarget(null);
            setReason('');
            setFlash(`Workspace ${orgStatusLabel(vars.status).toLowerCase()}.`);
        },
        onError: (e) => setError(errMsg(e)),
    });

    const columns: Column<OrgRow>[] = [
        {
            head: 'Workspace',
            key: true,
            cell: (org) => (
                <span className="flex min-w-0 flex-col">
                    <span className="truncate font-medium text-ink">{org.name}</span>
                    <span className="sp-code">#{org.id} · joined {date(org.created_at)}</span>
                </span>
            ),
        },
        {
            head: 'Status',
            cell: (org) => (
                <span className="flex flex-col items-start gap-1">
                    <Badge tone={orgStatusTone(org.status)} dot>
                        {orgStatusLabel(org.status)}
                    </Badge>
                    {org.status_reason && (
                        <span className="max-w-40 truncate text-[11px] text-ink-subtle">{org.status_reason}</span>
                    )}
                </span>
            ),
        },
        { head: 'Users', align: 'end', code: true, cell: (o) => o.usage.users },
        { head: 'Shops', align: 'end', code: true, cell: (o) => o.usage.stores },
        { head: 'Items', align: 'end', code: true, cell: (o) => o.usage.items },
        { head: 'Products', align: 'end', code: true, cell: (o) => o.usage.products },
        { head: 'Orders', align: 'end', code: true, cell: (o) => o.usage.orders },
        { head: '30d', align: 'end', code: true, hide: 'md', cell: (o) => o.usage.orders_30d },
        {
            head: '',
            actions: true,
            cell: (org) => (
                <span className="flex flex-wrap items-center gap-1">
                    {org.status === 'pending' && (
                        <Button size="sm" onClick={() => setStatus.mutate({ id: org.id, status: 'active' })}>
                            Approve
                        </Button>
                    )}
                    {org.status === 'active' && (
                        <Button size="sm" variant="secondary" onClick={() => setHoldTarget(org)}>
                            Hold
                        </Button>
                    )}
                    {(org.status === 'on_hold' || org.status === 'cancelled') && (
                        <Button size="sm" onClick={() => setStatus.mutate({ id: org.id, status: 'active' })}>
                            Reactivate
                        </Button>
                    )}
                    {org.status !== 'cancelled' && (
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => {
                                setCancelTarget(org);
                                setReason('');
                            }}
                        >
                            Cancel
                        </Button>
                    )}
                </span>
            ),
        },
    ];

    const rows = data?.data ?? [];

    return (
        <>
            <PageHeader
                title="Workspaces"
                subtitle="Approve, hold or cancel any tenant. Usage counts are live."
            />

            <div className="space-y-4">
                <Flash message={flash} tone="green" />
                <Flash message={error} tone="red" />

                <div className="flex flex-wrap items-center gap-2">
                    <Tabs
                        items={FILTERS.map((f) => ({ id: f.id, label: f.label }))}
                        value={filter}
                        onChange={(id) => {
                            setFilter(id);
                            setPage(1);
                        }}
                    />
                    <div className="relative ml-auto w-full sm:w-64">
                        <Search
                            className="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-ink-subtle"
                            aria-hidden="true"
                        />
                        <Input
                            placeholder="Search workspace name…"
                            value={search}
                            onChange={(e) => {
                                setSearch(e.target.value);
                                setPage(1);
                            }}
                            aria-label="Search workspaces"
                            className="pl-8"
                        />
                    </div>
                </div>

                {queryError ? (
                    <ErrorState what="workspaces" detail={errMsg(queryError)} onRetry={() => refetch()} />
                ) : isLoading ? (
                    <TableSkeleton rows={6} cols={6} />
                ) : (
                    <DataTable
                        columns={columns}
                        rows={rows}
                        rowKey={(o) => o.id}
                        onRowClick={(o) => navigate(`/organizations/${o.id}`)}
                        empty={
                            <EmptyState
                                icon={<Building2 className="size-5" />}
                                title="No workspaces match"
                                hint="Try a different status filter or clear the search."
                            />
                        }
                    />
                )}

                <Pagination meta={data} onPage={setPage} />
            </div>

            <Modal
                open={holdTarget !== null}
                onClose={() => setHoldTarget(null)}
                title={`Put ${holdTarget?.name ?? ''} on hold`}
                description="All members are signed out immediately and cannot log in until reactivated."
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setHoldTarget(null)}>
                            Cancel
                        </Button>
                        <Button
                            variant="danger"
                            loading={setStatus.isPending}
                            disabled={!reason.trim()}
                            onClick={() =>
                                holdTarget &&
                                setStatus.mutate({ id: holdTarget.id, status: 'on_hold', reason: reason.trim() })
                            }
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
                open={cancelTarget !== null}
                onClose={() => setCancelTarget(null)}
                title={`Cancel ${cancelTarget?.name ?? ''}`}
                description="The workspace is disabled and all sessions are revoked. You can reactivate it later."
                footer={
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setCancelTarget(null)}>
                            Keep workspace
                        </Button>
                        <Button
                            variant="danger"
                            loading={setStatus.isPending}
                            disabled={!reason.trim()}
                            onClick={() =>
                                cancelTarget &&
                                setStatus.mutate({ id: cancelTarget.id, status: 'cancelled', reason: reason.trim() })
                            }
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
