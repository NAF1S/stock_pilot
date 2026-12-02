import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { useState } from 'react';
import { History } from 'lucide-react';
import { apiGet, errMsg } from '../../lib/api';
import { Badge, EmptyState, PageHeader, Pagination, Tabs } from '../../components/ui';
import { DataTable, type Column } from '../../components/ui/DataTable';
import { ErrorState, TableSkeleton } from '../../components/ui/States';
import { dateTime } from '../../lib/format';
import { actionLabel, actionTone } from '../lib/status';

interface ActivityRow {
    id: number;
    action: string;
    master: string | null;
    organization: string | null;
    organization_id: number | null;
    before: Record<string, unknown> | null;
    after: Record<string, unknown> | null;
    ip: string | null;
    created_at: string;
}

interface ActivityPage {
    data: ActivityRow[];
    current_page: number;
    last_page: number;
    total: number;
}

const FILTERS = [
    { id: 'all', label: 'All' },
    { id: 'org.', label: 'Workspaces' },
    { id: 'user.', label: 'Members' },
    { id: 'master.', label: 'Sign-ins' },
];

export default function MasterActivity() {
    const navigate = useNavigate();
    const [filter, setFilter] = useState('all');
    const [page, setPage] = useState(1);

    const params = {
        page,
        per_page: 50,
        ...(filter !== 'all' ? { action: filter } : {}),
    };

    const { data, isLoading, error, refetch } = useQuery({
        queryKey: ['admin', 'activity', params],
        queryFn: () => apiGet<ActivityPage>('/admin/activity', params),
    });

    const columns: Column<ActivityRow>[] = [
        {
            head: 'Action',
            key: true,
            cell: (row) => (
                <span className="flex min-w-0 flex-col">
                    <span className="truncate font-medium text-ink">{actionLabel(row.action)}</span>
                    <span className="sp-code">{dateTime(row.created_at)}</span>
                </span>
            ),
        },
        {
            head: 'Workspace',
            cell: (row) =>
                row.organization ? (
                    <button
                        type="button"
                        onClick={() => row.organization_id && navigate(`/organizations/${row.organization_id}`)}
                        className="truncate text-left text-sm text-brand-600 hover:underline dark:text-brand-300"
                    >
                        {row.organization}
                    </button>
                ) : (
                    <span className="text-ink-subtle">platform</span>
                ),
        },
        { head: 'Master', cell: (row) => row.master ?? '—' },
        { head: 'IP', code: true, hide: 'md', cell: (row) => row.ip ?? '—' },
        {
            head: 'Type',
            align: 'end',
            cell: (row) => <Badge tone={actionTone(row.action)}>{row.action}</Badge>,
        },
    ];

    return (
        <>
            <PageHeader title="Master activity" subtitle="Append-only log of every action taken from this panel." />

            <div className="space-y-4">
                <Tabs
                    items={FILTERS}
                    value={filter}
                    onChange={(id) => {
                        setFilter(id);
                        setPage(1);
                    }}
                />

                {error ? (
                    <ErrorState what="activity" detail={errMsg(error)} onRetry={() => refetch()} />
                ) : isLoading ? (
                    <TableSkeleton rows={8} cols={4} />
                ) : (
                    <DataTable
                        columns={columns}
                        rows={data?.data ?? []}
                        rowKey={(r) => r.id}
                        empty={<EmptyState icon={<History className="size-5" />} title="Nothing logged yet" hint="Actions will appear here as you use the panel." />}
                    />
                )}

                <Pagination meta={data} onPage={setPage} />
            </div>
        </>
    );
}
