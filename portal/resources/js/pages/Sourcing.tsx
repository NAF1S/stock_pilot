import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle, ArrowRight, Package, Search, Store, Wand2 } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import ResourceImage from '../components/ui/ResourceImage';
import WhatsAppContactButton from '../components/marketplace/WhatsAppContactButton';
import { apiGet, apiPost, errMsg } from '../lib/api';
import { useAuth } from '../lib/auth';
import { money, number, date } from '../lib/format';
import {
    Badge, Button, Card, EmptyState, Flash, Input, Modal, PageHeader, Pagination, Select, Tabs,
} from '../components/ui';
import { DataTable, type Column } from '../components/ui/DataTable';
import { ErrorState, TableSkeleton } from '../components/ui/States';

/* ------------------------------------------------------------------ types */

interface PlanRow {
    entity_type: 'item' | 'product';
    entity_id: number;
    entity_name: string | null;
    entity_sku: string | null;
    unit: string | null;
    image_url: string | null;
    current_stock: number;
    daily_burn_rate: number;
    days_until_stockout: number | null;
    risk_level: string;
    estimated_stockout_date: string | null;
    calculated_at: string | null;
    required_qty: number | null;
    order_by_date: string | null;
    confidence: string | null;
    computed_at: string | null;
}

interface OfferRow {
    public_id: string;
    title: string;
    description: string | null;
    image_url: string | null;
    image_state: string;
    seller_organization_id: number;
    seller_name: string | null;
    seller_initials: string | null;
    unit: string;
    currency: string;
    unit_price: number;
    min_order_qty: number;
    order_multiple: number;
    max_order_qty: number | null;
    lead_time_days: number;
    shipping_charge: number;
    shipping_note: string | null;
    availability: { visibility: string; label: string; in_stock: boolean; exact: number | null };
    whatsapp_link?: string | null;
}

interface OptionRow {
    offer_public_id: string;
    offer_id: number;
    title: string;
    seller_organization_id: number;
    seller_name: string;
    image_url: string | null;
    quantity: number;
    unit_price: number;
    shipping: number;
    landed_total: number;
    expected_arrival_on: string;
    arrives_in_time: boolean;
    score: number | null;
    rank: number | null;
    score_components: Record<string, number | string | null> | null;
    currency: string | null;
    unit: string | null;
    lead_time_days: number | null;
}

interface SupplierRow {
    id: number;
    name: string;
    name_initials: string;
    logo_url: string | null;
    tagline: string | null;
    offer_count: number;
    rating_average: number | null;
    rating_count: number;
    on_time_rate: number | null;
    fill_rate: number | null;
    completed_order_count: number;
    whatsapp_public: boolean;
}

type Tab = 'replenishment' | 'catalog' | 'suppliers' | 'rules';

/* ------------------------------------------------------------------ page */

export default function Sourcing() {
    const { user } = useAuth();
    const currency = user?.organization?.currency ?? 'BDT';
    const [params, setParams] = useSearchParams();
    const tab = (params.get('tab') as Tab) ?? 'replenishment';

    // Deep link from Forecasts: /app/sourcing?tab=replenishment&entity_type=item&entity_id=12
    // auto-opens the plan inspector for that inventory row once the list loads.
    const wantedType = params.get('entity_type');
    const wantedId = params.get('entity_id');
    const wantedOffer = params.get('offer');

    const setTab = (next: Tab) => {
        const copy = new URLSearchParams(params);
        copy.set('tab', next);
        setParams(copy, { replace: true });
    };

    return (
        <div>
            <PageHeader
                title="Sourcing"
                subtitle="See what is about to run out, and buy it from another StockPilot business."
            />

            <Tabs
                items={[
                    { id: 'replenishment', label: 'Replenishment' },
                    { id: 'catalog', label: 'Catalog' },
                    { id: 'suppliers', label: 'Suppliers' },
                    { id: 'rules', label: 'Rules' },
                ]}
                value={tab}
                onChange={setTab}
                className="mb-4"
            />

            {tab === 'replenishment' && (
                <ReplenishmentTab currency={currency} focusType={wantedType} focusId={wantedId} />
            )}
            {tab === 'catalog' && <CatalogTab currency={currency} focusOffer={wantedOffer} />}
            {tab === 'suppliers' && <SuppliersTab />}
            {tab === 'rules' && <RulesTab currency={currency} />}
        </div>
    );
}

/* -------------------------------------------------------- replenishment */

function ReplenishmentTab({
    currency,
    focusType,
    focusId,
}: {
    currency: string;
    focusType?: string | null;
    focusId?: string | null;
}) {
    const qc = useQueryClient();
    const [search, setSearch] = useState('');
    const [risk, setRisk] = useState('');
    const [type, setType] = useState('');
    const [page, setPage] = useState(1);
    const [selected, setSelected] = useState<PlanRow | null>(null);

    const { data, isLoading, error, refetch } = useQuery({
        queryKey: ['sourcing-plans', risk, type],
        queryFn: () => apiGet<{ data: PlanRow[] }>('/sourcing/plans', {
            risk_level: risk || undefined,
            entity_type: type || undefined,
        }),
    });

    const rows = useMemo(() => {
        const list = data?.data ?? [];
        if (!search.trim()) return list;
        const term = search.toLowerCase();
        return list.filter((r) =>
            (r.entity_name ?? '').toLowerCase().includes(term) || (r.entity_sku ?? '').toLowerCase().includes(term));
    }, [data, search]);

    // Honour a deep link from Forecasts once the queue has loaded.
    useEffect(() => {
        if (!focusType || !focusId || selected) return;
        const match = (data?.data ?? []).find(
            (r) => r.entity_type === focusType && String(r.entity_id) === String(focusId),
        );
        if (match) setSelected(match);
    }, [data, focusType, focusId, selected]);

    const compute = useMutation({
        mutationFn: (row: PlanRow) => apiPost('/sourcing/plans/compute', {
            entity_type: row.entity_type,
            entity_id: row.entity_id,
        }),
        onSuccess: () => {
            qc.invalidateQueries({ queryKey: ['sourcing-plans'] });
        },
    });

    const columns: Column<PlanRow>[] = [
        {
            head: 'Inventory',
            key: true,
            cell: (row) => (
                <span className="flex min-w-0 items-center gap-2">
                    <ResourceImage src={row.image_url} alt={row.entity_name ?? 'Inventory'} size={36} title={row.entity_name ?? undefined} />
                    <span className="flex min-w-0 flex-col">
                        <span className="truncate font-medium text-ink">{row.entity_name ?? '—'}</span>
                        <span className="sp-code text-[11px] text-ink-subtle">
                            {row.entity_type} {row.entity_sku ? `· ${row.entity_sku}` : ''}
                        </span>
                    </span>
                </span>
            ),
        },
        {
            head: 'Risk',
            cell: (row) => (
                <Badge tone={row.risk_level === 'critical' ? 'red' : row.risk_level === 'warning' ? 'amber' : 'green'}>
                    {row.risk_level}
                </Badge>
            ),
        },
        { head: 'Available', cell: (row) => <span className="sp-code">{number(row.current_stock)}</span>, align: 'end' },
        {
            head: 'Stockout',
            cell: (row) => (
                <span className="flex flex-col text-xs">
                    <span className="sp-code text-ink">{row.estimated_stockout_date ? date(row.estimated_stockout_date) : '—'}</span>
                    <span className={row.days_until_stockout !== null && row.days_until_stockout <= 0 ? 'text-danger' : 'text-ink-subtle'}>
                        {runwayLabel(row.days_until_stockout)}
                    </span>
                </span>
            ),
        },
        {
            head: 'Suggested buy',
            cell: (row) => (
                <span className="flex flex-col text-xs">
                    <span className="sp-code text-ink">
                        {row.required_qty !== null ? `${quantity(row.required_qty)} ${row.unit ?? ''}`.trim() : '—'}
                    </span>
                    <span className="text-ink-subtle">
                        {row.required_qty === null
                            ? 'not computed'
                            : row.order_by_date
                                ? `order by ${date(row.order_by_date)}`
                                : 'order now'}
                    </span>
                </span>
            ),
        },
        {
            head: 'Confidence',
            cell: (row) => (row.confidence ? <Badge tone={row.confidence === 'high' ? 'green' : row.confidence === 'medium' ? 'amber' : 'gray'}>{row.confidence}</Badge> : <span className="text-xs text-ink-subtle">—</span>),
        },
        {
            head: '',
            cell: (row) => (
                <Button
                    size="sm"
                    variant="secondary"
                    onClick={(e) => {
                        e.stopPropagation();
                        setSelected(row);
                        if (row.required_qty === null) compute.mutate(row);
                    }}
                >
                    Compare supply <ArrowRight className="size-3.5" aria-hidden="true" />
                </Button>
            ),
            align: 'end',
        },
    ];

    if (error) return <ErrorState what="the supply catalog" detail={errMsg(error)} onRetry={() => refetch()} />;

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-2">
                <span className="relative min-w-0 flex-1 sm:max-w-xs">
                    <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-ink-subtle" aria-hidden="true" />
                    <Input
                        aria-label="Search inventory"
                        placeholder="Search inventory"
                        className="pl-8"
                        value={search}
                        onChange={(e) => { setSearch(e.target.value); setPage(1); }}
                    />
                </span>
                <Select aria-label="Risk level" value={risk} onChange={(e) => setRisk(e.target.value)} className="w-auto">
                    <option value="">All risk</option>
                    <option value="critical">Critical</option>
                    <option value="warning">Warning</option>
                    <option value="healthy">Healthy</option>
                </Select>
                <Select aria-label="Inventory type" value={type} onChange={(e) => setType(e.target.value)} className="w-auto">
                    <option value="">All types</option>
                    <option value="product">Products</option>
                    <option value="item">Items</option>
                </Select>
            </div>

            {isLoading ? (
                <TableSkeleton rows={8} cols={6} />
            ) : rows.length === 0 ? (
                <EmptyState
                    title="Nothing needs buying right now"
                    hint="Replenishment appears when a forecast risk exists for your inventory. Run a forecast first if this stays empty."
                    icon={<Package className="size-5" aria-hidden="true" />}
                />
            ) : (
                <Card bodyClassName="p-0">
                    <DataTable
                        rows={rows}
                        columns={columns}
                        rowKey={(row) => `${row.entity_type}-${row.entity_id}`}
                        onRowClick={(row) => setSelected(row)}
                        empty="No risks"
                    />
                </Card>
            )}

            <Pagination meta={{ current_page: page, last_page: 1, total: rows.length }} onPage={setPage} />

            {selected && (
                <PlanDetail
                    row={selected}
                    currency={currency}
                    onClose={() => setSelected(null)}
                />
            )}
        </div>
    );
}

/* --------------------------------------------------------- plan detail */

function PlanDetail({ row, currency, onClose }: { row: PlanRow; currency: string; onClose: () => void }) {
    const qc = useQueryClient();
    const [budget, setBudget] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [flash, setFlash] = useState<string | null>(null);
    const [showRule, setShowRule] = useState(false);

    const compute = useMutation({
        mutationFn: () => apiPost<{ plan: Record<string, unknown>; options: OptionRow[]; rejected: Array<Record<string, unknown>> }>(
            '/sourcing/plans/compute',
            {
                entity_type: row.entity_type,
                entity_id: row.entity_id,
                budget_cap: budget ? Number(budget) : undefined,
            },
        ),
        onSuccess: () => {
            setError(null);
            qc.invalidateQueries({ queryKey: ['sourcing-plans'] });
        },
        onError: (e) => setError(errMsg(e)),
    });

    const options = compute.data?.options ?? [];
    const rejected = compute.data?.rejected ?? [];
    const plan = compute.data?.plan as Record<string, unknown> | undefined;

    const request = useMutation({
        mutationFn: (option: OptionRow) => apiPost('/purchases/send', {
            offer_public_id: option.offer_public_id,
            qty: option.quantity,
        }),
        onSuccess: () => {
            setFlash('Supply request sent. Track it under Purchases.');
            qc.invalidateQueries({ queryKey: ['purchases'] });
        },
        onError: (e) => setError(errMsg(e)),
    });

    return (
        <Modal open onClose={onClose} title={row.entity_name ?? 'Sourcing plan'} wide>
            <div className="space-y-4">
                {error && <Flash message={error} tone="red" />}
                {flash && <Flash message={flash} tone="green" />}

                <div className="grid gap-2 sm:grid-cols-4">
                    <Metric label="Available" value={number(row.current_stock)} />
                    <Metric label="Daily demand" value={plan && plan.daily_demand !== null ? quantity(Number(plan.daily_demand)) : '—'} />
                    <Metric label="Need" value={row.required_qty !== null ? `${quantity(row.required_qty)} ${row.unit ?? ''}`.trim() : '—'} />
                    <Metric label="Order by" value={row.order_by_date ? date(row.order_by_date) : '—'} />
                </div>

                <div className="flex flex-wrap items-end gap-2">
                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Budget cap ({currency})
                        <Input value={budget} onChange={(e) => setBudget(e.target.value)} inputMode="decimal" placeholder="optional" className="w-32" />
                    </label>
                    <Button variant="secondary" loading={compute.isPending} onClick={() => compute.mutate()}>
                        <Wand2 className="size-4" aria-hidden="true" /> Compare supply
                    </Button>
                    <Button variant="ghost" onClick={() => setShowRule(true)}>
                        Automate this
                    </Button>
                </div>

                {showRule && (
                    <RuleForm
                        entityType={row.entity_type}
                        entityId={row.entity_id}
                        entityName={row.entity_name ?? `#${row.entity_id}`}
                        currency={currency}
                        onClose={() => setShowRule(false)}
                        onCreated={() => {
                            setShowRule(false);
                            setFlash('Rule created. Preview it from the Rules tab before enabling automatic sending.');
                            qc.invalidateQueries({ queryKey: ['replenishment-rules'] });
                        }}
                    />
                )}

                {compute.isPending ? (
                    <p className="text-sm text-ink-subtle">Comparing suppliers…</p>
                ) : options.length === 0 ? (
                    <EmptyState
                        title={compute.data ? 'No supplier can fill this' : 'Compare to see options'}
                        hint={
                            !compute.data
                                ? 'Runs the forecast-aware quantity, then ranks eligible suppliers.'
                                : rejected.length > 0
                                    ? 'Every matching offer was excluded. The reasons are listed below.'
                                    : 'No other business has published an offer that matches this inventory yet. Publish your own from Selling, or check the Catalog tab.'
                        }
                        icon={<Store className="size-5" aria-hidden="true" />}
                    />
                ) : (
                    <ul className="divide-y divide-line border border-line">
                        {options.map((option) => (
                            <li key={option.offer_public_id} className="flex flex-wrap items-center gap-3 p-3">
                                <ResourceImage src={option.image_url} alt={option.title} size={44} />

                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-medium text-ink">{option.title}</p>
                                    <p className="truncate text-xs text-ink-subtle">{option.seller_name}</p>
                                    <p className="mt-0.5 text-[11px] text-ink-subtle">
                                        {number(option.quantity)} {option.unit ?? ''} · arrives {option.expected_arrival_on}
                                        {!option.arrives_in_time && <span className="ml-1 font-medium text-danger">late</span>}
                                    </p>
                                </div>

                                <div className="text-right">
                                    <p className="sp-code text-sm font-semibold text-ink">{money(option.landed_total, option.currency ?? currency)}</p>
                                    <p className="text-[11px] text-ink-subtle">
                                        landed · score {option.score ?? '—'}
                                    </p>
                                </div>

                                <Button size="sm" loading={request.isPending} onClick={() => request.mutate(option)}>
                                    Request
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}

                {rejected.length > 0 && (
                    <details className="border border-line bg-surface-sunken p-3">
                        <summary className="cursor-pointer text-xs font-semibold text-ink-muted">
                            {rejected.length} offer{rejected.length === 1 ? '' : 's'} excluded
                        </summary>
                        <ul className="mt-2 space-y-1 text-xs text-ink-subtle">
                            {rejected.map((r) => (
                                <li key={String(r.offer_public_id)}>
                                    <span className="font-medium text-ink">{String(r.title)}</span> —{' '}
                                    {(r.rejection_reasons as string[]).join(', ').replace(/_/g, ' ')}
                                </li>
                            ))}
                        </ul>
                    </details>
                )}
            </div>
        </Modal>
    );
}

function Metric({ label, value }: { label: string; value: string }) {
    return (
        <div className="border border-line bg-surface-sunken px-3 py-2">
            <p className="text-[11px] text-ink-subtle">{label}</p>
            <p className="sp-code text-sm font-semibold text-ink">{value}</p>
        </div>
    );
}

/* -------------------------------------------------------------- catalog */

function CatalogTab({ currency, focusOffer }: { currency: string; focusOffer?: string | null }) {
    const [search, setSearch] = useState('');
    const [maxPrice, setMaxPrice] = useState('');
    const [lead, setLead] = useState('');
    const [page, setPage] = useState(1);
    const [openOffer, setOpenOffer] = useState<string | null>(focusOffer ?? null);

    const { data, isLoading, error, refetch } = useQuery({
        queryKey: ['marketplace-offers', search, maxPrice, lead, page],
        queryFn: () => apiGet<{ data: OfferRow[]; current_page: number; last_page: number; total: number }>('/marketplace/offers', {
            search: search || undefined,
            max_price: maxPrice || undefined,
            max_lead_time: lead || undefined,
            page,
        }),
    });

    const rows = data?.data ?? [];

    if (error) return <ErrorState what="the supply catalog" detail={errMsg(error)} onRetry={() => refetch()} />;

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-2">
                <span className="relative min-w-0 flex-1 sm:max-w-xs">
                    <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-ink-subtle" aria-hidden="true" />
                    <Input aria-label="Search supply catalog" placeholder="Search supply catalog" className="pl-8" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
                </span>
                <Input aria-label="Maximum unit price" placeholder={`Max price (${currency})`} className="w-40" inputMode="decimal" value={maxPrice} onChange={(e) => { setMaxPrice(e.target.value); setPage(1); }} />
                <Select aria-label="Maximum lead time" value={lead} onChange={(e) => { setLead(e.target.value); setPage(1); }} className="w-auto">
                    <option value="">Any lead time</option>
                    <option value="3">Within 3 days</option>
                    <option value="7">Within a week</option>
                    <option value="14">Within 2 weeks</option>
                    <option value="30">Within a month</option>
                </Select>
            </div>

            {isLoading ? (
                <TableSkeleton rows={8} cols={5} />
            ) : rows.length === 0 ? (
                <EmptyState
                    title="No supply offers yet"
                    hint="Once other StockPilot businesses publish listings, they appear here. You can publish your own from Selling."
                    icon={<Store className="size-5" aria-hidden="true" />}
                />
            ) : (
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    {rows.map((offer) => (
                        <article key={offer.public_id} className="flex gap-3 border border-line bg-surface p-3">
                            <ResourceImage src={offer.image_url} alt={offer.title} size={72} title={offer.title} />

                            <div className="flex min-w-0 flex-1 flex-col">
                                <p className="truncate text-sm font-semibold text-ink">{offer.title}</p>
                                <p className="truncate text-xs text-ink-subtle">{offer.seller_name}</p>

                                <p className="sp-code mt-1 text-sm font-semibold text-ink">
                                    {money(offer.unit_price, offer.currency)} <span className="text-[11px] font-normal text-ink-subtle">/ {offer.unit}</span>
                                </p>

                                <p className="text-[11px] text-ink-subtle">
                                    MOQ {number(offer.min_order_qty)} · {offer.lead_time_days}d lead · {offer.availability.label}
                                </p>

                                <div className="mt-auto flex items-center gap-2 pt-2">
                                    <Button size="sm" variant="secondary" onClick={() => setOpenOffer(offer.public_id)}>
                                        Details
                                    </Button>
                                    <WhatsAppContactButton
                                        link={offer.whatsapp_link}
                                        offerPublicId={offer.public_id}
                                        label="Ask"
                                    />
                                </div>
                            </div>
                        </article>
                    ))}
                </div>
            )}

            <Pagination meta={data} onPage={setPage} />

            {openOffer && <OfferDetail publicId={openOffer} onClose={() => setOpenOffer(null)} />}
        </div>
    );
}

function OfferDetail({ publicId, onClose }: { publicId: string; onClose: () => void }) {
    const qc = useQueryClient();
    const [qty, setQty] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [flash, setFlash] = useState<string | null>(null);

    const { data, isLoading } = useQuery({
        queryKey: ['marketplace-offer', publicId],
        queryFn: () => apiGet<{ offer: OfferRow; supplier: { whatsapp_link?: string | null; whatsapp_number?: string | null } }>(
            `/marketplace/offers/${publicId}`,
        ),
    });

    const send = useMutation({
        mutationFn: () => apiPost('/purchases/send', { offer_public_id: publicId, qty: Number(qty) }),
        onSuccess: () => {
            setFlash('Request sent. Track it under Purchases.');
            qc.invalidateQueries({ queryKey: ['purchases'] });
        },
        onError: (e) => setError(errMsg(e)),
    });

    const offer = data?.offer;

    return (
        <Modal open onClose={onClose} title={offer?.title ?? 'Supply offer'} wide>
            {isLoading || !offer ? (
                <p className="text-sm text-ink-subtle">Loading offer…</p>
            ) : (
                <div className="space-y-4">
                    {error && <Flash message={error} tone="red" />}
                    {flash && <Flash message={flash} tone="green" />}

                    <div className="flex gap-4">
                        <ResourceImage src={offer.image_url} alt={offer.title} size={140} title={offer.title} />

                        <div className="min-w-0 flex-1 space-y-1">
                            <p className="text-sm text-ink-subtle">{offer.seller_name}</p>
                            <p className="sp-code text-lg font-bold text-ink">
                                {money(offer.unit_price, offer.currency)} <span className="text-xs font-normal text-ink-subtle">/ {offer.unit}</span>
                            </p>
                            <p className="text-xs text-ink-muted">{offer.availability.label}</p>
                            <p className="text-xs text-ink-muted">
                                Minimum {number(offer.min_order_qty)} · multiples of {number(offer.order_multiple)} · lead {offer.lead_time_days} days
                            </p>
                            {offer.shipping_charge > 0 && (
                                <p className="text-xs text-ink-muted">
                                    Shipping {money(offer.shipping_charge, offer.currency)} {offer.shipping_note ? `— ${offer.shipping_note}` : ''}
                                </p>
                            )}

                            <div className="flex flex-wrap items-center gap-2 pt-2">
                                <WhatsAppContactButton
                                    link={data?.supplier?.whatsapp_link}
                                    offerPublicId={offer.public_id}
                                    label="Chat on WhatsApp"
                                    publicNumber={data?.supplier?.whatsapp_number}
                                    size="md"
                                />
                            </div>
                        </div>
                    </div>

                    {offer.description && <p className="text-sm text-ink-muted whitespace-pre-line">{offer.description}</p>}

                    <div className="flex flex-wrap items-end gap-2 border-t border-line pt-3">
                        <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                            Quantity ({offer.unit})
                            <Input value={qty} onChange={(e) => setQty(e.target.value)} inputMode="decimal" className="w-32" />
                        </label>
                        <Button loading={send.isPending} disabled={!qty || Number(qty) <= 0} onClick={() => send.mutate()}>
                            Request supply
                        </Button>
                        <p className="text-[11px] text-ink-subtle">
                            Sending a request reserves nothing. Stock is held only when the supplier accepts.
                        </p>
                    </div>
                </div>
            )}
        </Modal>
    );
}

/* ------------------------------------------------------------ suppliers */

function SuppliersTab() {
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [open, setOpen] = useState<number | null>(null);

    const { data, isLoading, error, refetch } = useQuery({
        queryKey: ['marketplace-suppliers', search, page],
        queryFn: () => apiGet<{ data: SupplierRow[]; current_page: number; last_page: number; total: number }>('/marketplace/suppliers', {
            search: search || undefined,
            page,
        }),
    });

    if (error) return <ErrorState what="the supply catalog" detail={errMsg(error)} onRetry={() => refetch()} />;

    const rows = data?.data ?? [];

    return (
        <div className="space-y-3">
            <span className="relative block min-w-0 sm:max-w-xs">
                <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-ink-subtle" aria-hidden="true" />
                <Input aria-label="Search suppliers" placeholder="Search suppliers" className="pl-8" value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} />
            </span>

            {isLoading ? (
                <TableSkeleton rows={6} cols={4} />
            ) : rows.length === 0 ? (
                <EmptyState title="No suppliers yet" hint="Suppliers appear once they publish their first listing." icon={<Store className="size-5" aria-hidden="true" />} />
            ) : (
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    {rows.map((supplier) => (
                        <article key={supplier.id} className="flex gap-3 border border-line bg-surface p-3">
                            <ResourceImage src={supplier.logo_url} alt={supplier.name} size={48} rounded="full" title={supplier.name} />

                            <div className="min-w-0 flex-1">
                                <p className="truncate text-sm font-semibold text-ink">{supplier.name}</p>
                                {supplier.tagline && <p className="truncate text-xs text-ink-subtle">{supplier.tagline}</p>}

                                <p className="mt-1 text-[11px] text-ink-subtle">
                                    {supplier.offer_count} live offer{supplier.offer_count === 1 ? '' : 's'}
                                    {supplier.rating_count > 0
                                        ? ` · ${supplier.rating_average?.toFixed(1)}★ (${supplier.rating_count})`
                                        : ' · new supplier'}
                                    {supplier.completed_order_count > 0 && ` · ${supplier.completed_order_count} completed`}
                                </p>

                                <Button size="sm" variant="secondary" className="mt-2" onClick={() => setOpen(supplier.id)}>
                                    View supplier
                                </Button>
                            </div>
                        </article>
                    ))}
                </div>
            )}

            <Pagination meta={data} onPage={setPage} />

            {open !== null && <SupplierDetail organizationId={open} onClose={() => setOpen(null)} />}
        </div>
    );
}

function SupplierDetail({ organizationId, onClose }: { organizationId: number; onClose: () => void }) {
    const { data, isLoading } = useQuery({
        queryKey: ['marketplace-supplier', organizationId],
        queryFn: () => apiGet<{
            supplier: Record<string, unknown>;
            offers: OfferRow[];
        }>(`/marketplace/suppliers/${organizationId}`),
    });

    const supplier = data?.supplier as Record<string, unknown> | undefined;

    return (
        <Modal open onClose={onClose} title={String(supplier?.name ?? 'Supplier')} wide>
            {isLoading || !supplier ? (
                <p className="text-sm text-ink-subtle">Loading supplier…</p>
            ) : (
                <div className="space-y-4">
                    <div className="flex items-start gap-3">
                        <ResourceImage src={supplier.logo_url as string | null} alt={String(supplier.name)} size={56} rounded="full" title={String(supplier.name)} />
                        <div className="min-w-0 flex-1">
                            <p className="text-sm text-ink-muted">{String(supplier.tagline ?? '')}</p>
                            <p className="mt-1 text-xs text-ink-subtle">
                                {Number(supplier.rating_count ?? 0) > 0
                                    ? `${Number(supplier.rating_average).toFixed(1)}★ from ${Number(supplier.rating_count)} reviews`
                                    : 'New supplier — no completed reviews yet'}
                                {supplier.on_time_rate != null && ` · on-time ${(Number(supplier.on_time_rate) * 100).toFixed(0)}%`}
                                {supplier.fill_rate != null && ` · fill ${(Number(supplier.fill_rate) * 100).toFixed(0)}%`}
                            </p>
                            {supplier.fulfillment_policy != null && String(supplier.fulfillment_policy) !== '' && (
                                <p className="mt-2 text-xs text-ink-muted whitespace-pre-line">{String(supplier.fulfillment_policy)}</p>
                            )}
                        </div>
                    </div>

                    <div>
                        <h3 className="mb-2 text-sm font-semibold text-ink">Live offers</h3>
                        <ul className="divide-y divide-line border border-line">
                            {(data?.offers ?? []).map((offer) => (
                                <li key={offer.public_id} className="flex items-center gap-3 p-2.5">
                                    <ResourceImage src={offer.image_url} alt={offer.title} size={40} />
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm text-ink">{offer.title}</p>
                                        <p className="text-[11px] text-ink-subtle">
                                            {money(offer.unit_price, offer.currency)} / {offer.unit} · {offer.lead_time_days}d lead
                                        </p>
                                    </div>
                                    <WhatsAppContactButton link={offer.whatsapp_link} offerPublicId={offer.public_id} label="Ask" />
                                </li>
                            ))}
                        </ul>
                    </div>
                </div>
            )}
        </Modal>
    );
}

/* ---------------------------------------------------------------- rules */

interface Rule {
    id: number;
    entity_type: string;
    entity_id: number;
    mode: string;
    supplier_ids: number[];
    allow_fallback_supplier: boolean;
    cover_days: number;
    review_period_days: number;
    service_level: number;
    max_unit_price: number | null;
    max_order_qty: number | null;
    max_order_budget: number | null;
    max_rolling_spend: number | null;
    min_hours_between_requests: number;
    paused: boolean;
    last_run_at: string | null;
}

function RulesTab({ currency }: { currency: string }) {
    const qc = useQueryClient();
    const [error, setError] = useState<string | null>(null);
    const [preview, setPreview] = useState<{ rule: Rule; data: Record<string, unknown> } | null>(null);

    const { data, isLoading, refetch } = useQuery({
        queryKey: ['replenishment-rules'],
        queryFn: () => apiGet<{ rules: Rule[]; automation_enabled: boolean }>('/sourcing/rules'),
    });

    const pauseAll = useMutation({
        mutationFn: () => apiPost('/sourcing/rules/pause-all', {}),
        onSuccess: () => qc.invalidateQueries({ queryKey: ['replenishment-rules'] }),
        onError: (e) => setError(errMsg(e)),
    });

    const pause = useMutation({
        mutationFn: (id: number) => apiPost(`/sourcing/rules/${id}/pause`, {}),
        onSuccess: () => qc.invalidateQueries({ queryKey: ['replenishment-rules'] }),
        onError: (e) => setError(errMsg(e)),
    });

    const dryRun = useMutation({
        mutationFn: (rule: Rule) => apiPost<Record<string, unknown>>(`/sourcing/rules/${rule.id}/preview`, {}),
        onSuccess: (result, rule) => setPreview({ rule, data: result }),
        onError: (e) => setError(errMsg(e)),
    });

    if (isLoading) return <TableSkeleton rows={5} cols={4} />;

    const rules = data?.rules ?? [];

    return (
        <div className="space-y-3">
            {error && <Flash message={error} tone="red" />}

            <div className="flex flex-wrap items-center justify-between gap-2 border border-line bg-surface-sunken px-3 py-2">
                <p className="text-xs text-ink-muted">
                    Automation is <span className="font-semibold text-ink">{data?.automation_enabled ? 'enabled' : 'disabled'}</span> for this
                    installation. A rule only sends a request when every limit passes — it never pays or accepts changed terms.
                </p>
                <Button variant="secondary" size="sm" loading={pauseAll.isPending} onClick={() => pauseAll.mutate()}>
                    Pause all automation
                </Button>
            </div>

            {rules.length === 0 ? (
                <EmptyState
                    title="No replenishment rules"
                    hint="Create a rule from a replenishment row to let StockPilot prepare or send supply requests automatically."
                    icon={<Wand2 className="size-5" aria-hidden="true" />}
                />
            ) : (
                <ul className="divide-y divide-line border border-line bg-surface">
                    {rules.map((rule) => (
                        <li key={rule.id} className="flex flex-wrap items-center gap-3 p-3">
                            <div className="min-w-0 flex-1">
                                <p className="text-sm font-medium text-ink">
                                    {rule.entity_type} #{rule.entity_id}
                                </p>
                                <p className="text-[11px] text-ink-subtle">
                                    {rule.mode} · cover {rule.cover_days}d · review {rule.review_period_days}d · max {rule.min_hours_between_requests}h between requests
                                    {rule.max_order_budget ? ` · budget ${money(rule.max_order_budget, currency)}` : ''}
                                </p>
                            </div>

                            <Badge tone={rule.paused ? 'gray' : rule.mode === 'auto' ? 'green' : 'amber'}>
                                {rule.paused ? 'paused' : rule.mode}
                            </Badge>

                            <Button size="sm" variant="secondary" loading={dryRun.isPending} onClick={() => dryRun.mutate(rule)}>
                                Preview
                            </Button>
                            <Button size="sm" variant="ghost" loading={pause.isPending} onClick={() => pause.mutate(rule.id)}>
                                {rule.paused ? 'Resume' : 'Pause'}
                            </Button>
                        </li>
                    ))}
                </ul>
            )}

            {preview && (
                <Modal open onClose={() => setPreview(null)} title="Next automated run" wide>
                    <div className="space-y-3">
                        <p className="text-sm text-ink-muted">
                            {Boolean(preview.data.would_send)
                                ? 'All limits pass. This request would be sent on the next run.'
                                : 'Nothing would be sent. The blocking reasons are listed below.'}
                        </p>

                        <div>
                            <h3 className="mb-1 text-xs font-semibold text-ink-muted">Blocking reasons</h3>
                            {(preview.data.blocking_reasons as string[] | undefined)?.length ? (
                                <ul className="list-inside list-disc text-xs text-danger">
                                    {(preview.data.blocking_reasons as string[]).map((reason) => (
                                        <li key={reason}>{reason.replace(/_/g, ' ')}</li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="text-xs text-positive">None.</p>
                            )}
                        </div>

                        {preview.data.best_option != null && (
                            <div className="border border-line bg-surface-sunken p-3">
                                <h3 className="mb-1 text-xs font-semibold text-ink-muted">Best option</h3>
                                <p className="text-sm text-ink">
                                    {String((preview.data.best_option as Record<string, unknown>).seller_name)} —{' '}
                                    {money(Number((preview.data.best_option as Record<string, unknown>).landed_total), currency)}
                                </p>
                            </div>
                        )}
                    </div>
                </Modal>
            )}
        </div>
    );
}

/* ------------------------------------------------------------- rule form */

/**
 * Create a replenishment rule for one inventory item.
 *
 * The default mode is `suggest`, not `auto`: creating a rule should never
 * silently start spending money. Turning automation on is a separate, deliberate
 * act, and only an admin may do it.
 */
function RuleForm({
    entityType,
    entityId,
    entityName,
    currency,
    onClose,
    onCreated,
}: {
    entityType: string;
    entityId: number;
    entityName: string;
    currency: string;
    onClose: () => void;
    onCreated: () => void;
}) {
    const { user } = useAuth();
    const isAdmin = user?.role === 'admin';
    const [error, setError] = useState<string | null>(null);
    const [form, setForm] = useState({
        mode: 'suggest',
        cover_days: '30',
        review_period_days: '7',
        service_level: '0.95',
        max_unit_price: '',
        max_order_qty: '',
        max_order_budget: '',
        max_rolling_spend: '',
        min_hours_between_requests: '24',
    });

    const create = useMutation({
        mutationFn: () => apiPost('/sourcing/rules', {
            entity_type: entityType,
            entity_id: entityId,
            mode: form.mode,
            cover_days: Number(form.cover_days),
            review_period_days: Number(form.review_period_days),
            service_level: Number(form.service_level),
            max_unit_price: form.max_unit_price ? Number(form.max_unit_price) : null,
            max_order_qty: form.max_order_qty ? Number(form.max_order_qty) : null,
            max_order_budget: form.max_order_budget ? Number(form.max_order_budget) : null,
            max_rolling_spend: form.max_rolling_spend ? Number(form.max_rolling_spend) : null,
            min_hours_between_requests: Number(form.min_hours_between_requests),
        }),
        onSuccess: onCreated,
        onError: (e) => setError(errMsg(e)),
    });

    const needsBudgetWarning = form.mode === 'auto' && !form.max_order_budget;

    return (
        <Modal open onClose={onClose} title={`Replenishment rule — ${entityName}`} wide>
            <div className="space-y-4">
                {error && <Flash message={error} tone="red" />}

                <div className="grid gap-3 sm:grid-cols-2">
                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Mode
                        <Select value={form.mode} onChange={(e) => setForm({ ...form, mode: e.target.value })}>
                            <option value="suggest">Suggest only (never sends)</option>
                            <option value="auto" disabled={!isAdmin}>
                                Auto-send within limits{isAdmin ? '' : ' — admin only'}
                            </option>
                        </Select>
                    </label>

                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Minimum hours between requests
                        <Input inputMode="numeric" value={form.min_hours_between_requests} onChange={(e) => setForm({ ...form, min_hours_between_requests: e.target.value })} />
                    </label>

                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Target cover (days)
                        <Input inputMode="numeric" value={form.cover_days} onChange={(e) => setForm({ ...form, cover_days: e.target.value })} />
                    </label>

                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Review period (days)
                        <Input inputMode="numeric" value={form.review_period_days} onChange={(e) => setForm({ ...form, review_period_days: e.target.value })} />
                    </label>

                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Service level
                        <Select value={form.service_level} onChange={(e) => setForm({ ...form, service_level: e.target.value })}>
                            <option value="0.90">90% — leaner stock</option>
                            <option value="0.95">95% — balanced</option>
                            <option value="0.98">98% — safer</option>
                            <option value="0.99">99% — most safety stock</option>
                        </Select>
                    </label>

                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Maximum unit price ({currency})
                        <Input inputMode="decimal" value={form.max_unit_price} onChange={(e) => setForm({ ...form, max_unit_price: e.target.value })} placeholder="no cap" />
                    </label>

                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Maximum order quantity
                        <Input inputMode="decimal" value={form.max_order_qty} onChange={(e) => setForm({ ...form, max_order_qty: e.target.value })} placeholder="no cap" />
                    </label>

                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Maximum per-order budget ({currency})
                        <Input inputMode="decimal" value={form.max_order_budget} onChange={(e) => setForm({ ...form, max_order_budget: e.target.value })} placeholder="no cap" />
                    </label>

                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Rolling spend cap ({currency})
                        <Input inputMode="decimal" value={form.max_rolling_spend} onChange={(e) => setForm({ ...form, max_rolling_spend: e.target.value })} placeholder="no cap" />
                    </label>
                </div>

                {needsBudgetWarning && (
                    <p className="flex items-start gap-1.5 border-l-2 border-l-figures bg-surface-sunken px-2 py-1.5 text-[11px] text-ink-muted">
                        <AlertTriangle className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                        Auto-send has no order budget. Set one so a bad forecast cannot place an expensive order.
                    </p>
                )}

                <p className="text-[11px] text-ink-subtle">
                    A rule never pays, never accepts a counteroffer, and never marks goods received. Preview it before enabling auto-send.
                </p>

                <div className="flex justify-end gap-2">
                    <Button variant="secondary" onClick={onClose}>Cancel</Button>
                    <Button loading={create.isPending} onClick={() => create.mutate()}>Create rule</Button>
                </div>
            </div>
        </Modal>
    );
}

/* ------------------------------------------------------------- helpers */

/**
 * Runway wording.
 *
 * A negative runway means the stockout date has already passed, so "-144 days"
 * is nonsense to read. Say "overdue" instead, and keep the magnitude.
 */
function runwayLabel(days: number | null): string {
    if (days === null) return 'no burn recorded';
    if (days < 0) return `overdue by ${Math.abs(Math.floor(days))} days`;
    if (days === 0) return 'today';
    if (days < 1) return 'under a day';
    return `in ${Math.floor(days)} days`;
}

/** Units are countable: never render 0.5238 pcs. */
function quantity(value: number): string {
    return Number.isInteger(value) ? String(value) : value.toFixed(2).replace(/\.?0+$/, '');
}
