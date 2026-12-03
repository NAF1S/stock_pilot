import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { MessageCircle, Package, Plus, Search, Store } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import ResourceImage from '../components/ui/ResourceImage';
import { apiGet, apiPost, apiPut, errMsg } from '../lib/api';
import { useAuth } from '../lib/auth';
import { money, number } from '../lib/format';
import {
    Badge, Button, Card, EmptyState, Flash, Input, Modal, PageHeader, Pagination, Select, Tabs, Textarea,
} from '../components/ui';
import { DataTable, type Column } from '../components/ui/DataTable';
import { ErrorState, TableSkeleton } from '../components/ui/States';

type Tab = 'listings' | 'orders' | 'profile';

interface Offer {
    public_id: string;
    source_type: string;
    source_id: number;
    source_name: string | null;
    title: string;
    description: string | null;
    image_url: string | null;
    image_state: string;
    unit: string;
    currency: string;
    unit_price: number;
    min_order_qty: number;
    order_multiple: number;
    max_order_qty: number | null;
    lead_time_days: number;
    shipping_charge: number;
    availability_visibility: string;
    availability_cap: number | null;
    available: number;
    state: string;
    published_at: string | null;
}

interface Listable {
    type: 'product' | 'item';
    id: number;
    name: string;
    sku: string | null;
    unit: string;
    image_url: string | null;
    available: number;
    cost: number | null;
    offer_public_id: string | null;
}

interface SaleOrder {
    public_id: string;
    reference: string;
    state: string;
    payment_state: string;
    receipt_state: string;
    currency: string;
    total: number;
    buyer_name?: string;
    promised_delivery_date: string | null;
    created_at: string;
    can_accept: boolean;
    can_counter: boolean;
    can_decline: boolean;
    can_ship: boolean;
    can_cancel: boolean;
}

export default function Selling() {
    const { user } = useAuth();
    const [params, setParams] = useSearchParams();
    const tab = (params.get('tab') as Tab) ?? 'listings';

    const setTab = (next: Tab) => {
        const copy = new URLSearchParams(params);
        copy.set('tab', next);
        setParams(copy, { replace: true });
    };

    return (
        <div>
            <PageHeader
                title="Selling"
                subtitle="Publish your inventory as supply offers and fulfil incoming requests."
                actions={<Badge tone="gray">{user?.organization?.name}</Badge>}
            />

            <Tabs
                items={[
                    { id: 'listings', label: 'Listings' },
                    { id: 'orders', label: 'Orders' },
                    { id: 'profile', label: 'Profile' },
                ]}
                value={tab}
                onChange={setTab}
                className="mb-4"
            />

            {tab === 'listings' && <ListingsTab />}
            {tab === 'orders' && <SaleOrdersTab />}
            {tab === 'profile' && <ProfileTab />}
        </div>
    );
}

/* ------------------------------------------------------------- listings */

function ListingsTab() {
    const qc = useQueryClient();
    const [creating, setCreating] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [flash, setFlash] = useState<string | null>(null);

    const { data, isLoading, error: queryError, refetch } = useQuery({
        queryKey: ['selling-offers'],
        queryFn: () => apiGet<{ data: Offer[] }>('/selling/offers'),
    });

    const action = useMutation({
        mutationFn: ({ publicId, action }: { publicId: string; action: 'publish' | 'pause' | 'archive' }) =>
            apiPost(`/selling/offers/${publicId}/${action}`, {}),
        onSuccess: () => {
            setFlash('Listing updated.');
            qc.invalidateQueries({ queryKey: ['selling-offers'] });
        },
        onError: (e) => setError(errMsg(e)),
    });

    const refreshImage = useMutation({
        mutationFn: (publicId: string) => apiPost(`/selling/offers/${publicId}/refresh-image`, {}),
        onSuccess: () => qc.invalidateQueries({ queryKey: ['selling-offers'] }),
        onError: (e) => setError(errMsg(e)),
    });

    const columns: Column<Offer>[] = [
        {
            head: 'Listing',
            key: true,
            cell: (offer) => (
                <span className="flex min-w-0 items-center gap-2">
                    <ResourceImage src={offer.image_url} alt={offer.title} size={40} title={offer.title} />
                    <span className="flex min-w-0 flex-col">
                        <span className="truncate font-medium text-ink">{offer.title}</span>
                        <span className="sp-code text-[11px] text-ink-subtle">
                            {offer.source_type} · {offer.source_name ?? `#${offer.source_id}`}
                        </span>
                    </span>
                </span>
            ),
        },
        {
            head: 'Price',
            cell: (offer) => (
                <span className="sp-code">
                    {money(offer.unit_price, offer.currency)}
                    <span className="text-[11px] text-ink-subtle"> / {offer.unit}</span>
                </span>
            ),
            align: 'end',
        },
        { head: 'MOQ', cell: (offer) => <span className="sp-code">{number(offer.min_order_qty)}</span>, align: 'end' },
        { head: 'Lead', cell: (offer) => <span className="sp-code">{offer.lead_time_days}d</span>, align: 'end' },
        {
            head: 'Your stock',
            cell: (offer) => <span className="sp-code">{number(offer.available)}</span>,
            align: 'end',
        },
        {
            head: 'Status',
            cell: (offer) => (
                <Badge tone={offer.state === 'published' ? 'green' : offer.state === 'paused' ? 'amber' : 'gray'}>
                    {offer.state}
                </Badge>
            ),
        },
        {
            head: '',
            cell: (offer) => (
                <span className="flex items-center justify-end gap-1">
                    {offer.state !== 'published' ? (
                        <Button size="sm" onClick={() => action.mutate({ publicId: offer.public_id, action: 'publish' })}>
                            Publish
                        </Button>
                    ) : (
                        <Button size="sm" variant="secondary" onClick={() => action.mutate({ publicId: offer.public_id, action: 'pause' })}>
                            Pause
                        </Button>
                    )}
                    <Button size="sm" variant="ghost" onClick={() => refreshImage.mutate(offer.public_id)}>
                        Refresh image
                    </Button>
                </span>
            ),
            align: 'end',
        },
    ];

    if (queryError) return <ErrorState what="your listings" detail={errMsg(queryError)} onRetry={() => refetch()} />;

    const rows = data?.data ?? [];

    return (
        <div className="space-y-3">
            {error && <Flash message={error} tone="red" />}
            {flash && <Flash message={flash} tone="green" />}

            <div className="flex justify-end">
                <Button onClick={() => setCreating(true)}>
                    <Plus className="size-4" aria-hidden="true" /> List inventory
                </Button>
            </div>

            {isLoading ? (
                <TableSkeleton rows={6} cols={6} />
            ) : rows.length === 0 ? (
                <EmptyState
                    title="You are not selling anything yet"
                    hint="Publish a product or raw item as a supply offer. Buyers on StockPilot can then request it from you."
                    icon={<Store className="size-5" aria-hidden="true" />}
                    action={<Button onClick={() => setCreating(true)}>List inventory</Button>}
                />
            ) : (
                <Card bodyClassName="p-0">
                    <DataTable rows={rows} columns={columns} rowKey={(offer) => offer.public_id} empty="No listings" />
                </Card>
            )}

            {creating && (
                <OfferWizard
                    onClose={() => setCreating(false)}
                    onCreated={() => {
                        setCreating(false);
                        setFlash('Listing created as a draft. Publish it when the terms look right.');
                        qc.invalidateQueries({ queryKey: ['selling-offers'] });
                    }}
                />
            )}
        </div>
    );
}

/* ---------------------------------------------------------------- wizard */

function OfferWizard({ onClose, onCreated }: { onClose: () => void; onCreated: () => void }) {
    const [step, setStep] = useState(1);
    const [error, setError] = useState<string | null>(null);
    const [search, setSearch] = useState('');
    const [picked, setPicked] = useState<Listable | null>(null);

    const [form, setForm] = useState({
        title: '',
        description: '',
        unit_price: '',
        min_order_qty: '1',
        order_multiple: '1',
        max_order_qty: '',
        lead_time_days: '3',
        shipping_charge: '0',
        shipping_note: '',
        availability_visibility: 'in_stock',
        availability_cap: '',
    });

    const { data, isLoading } = useQuery({
        queryKey: ['selling-listable'],
        queryFn: () => apiGet<{ products: Listable[]; items: Listable[]; currency: string }>('/selling/listable'),
    });

    const listable = useMemo(() => {
        const all = [...(data?.products ?? []), ...(data?.items ?? [])].filter((row) => !row.offer_public_id);
        if (!search.trim()) return all;
        const term = search.toLowerCase();
        return all.filter((row) => row.name.toLowerCase().includes(term) || (row.sku ?? '').toLowerCase().includes(term));
    }, [data, search]);

    const create = useMutation({
        mutationFn: () => apiPost('/selling/offers', {
            source_type: picked?.type,
            source_id: picked?.id,
            title: form.title || picked?.name,
            description: form.description || undefined,
            unit: picked?.unit ?? 'pcs',
            currency: data?.currency ?? 'USD',
            unit_price: Number(form.unit_price),
            min_order_qty: Number(form.min_order_qty),
            order_multiple: Number(form.order_multiple),
            max_order_qty: form.max_order_qty ? Number(form.max_order_qty) : undefined,
            lead_time_days: Number(form.lead_time_days),
            shipping_charge: Number(form.shipping_charge || 0),
            shipping_note: form.shipping_note || undefined,
            availability_visibility: form.availability_visibility,
            availability_cap: form.availability_cap ? Number(form.availability_cap) : undefined,
        }),
        onSuccess: onCreated,
        onError: (e) => setError(errMsg(e)),
    });

    const preview = {
        title: form.title || picked?.name || 'Your listing',
        price: Number(form.unit_price || 0),
        unit: picked?.unit ?? 'pcs',
        currency: data?.currency ?? 'USD',
    };

    return (
        <Modal
            open
            onClose={onClose}
            title={step === 1 ? 'Choose inventory' : 'Set wholesale terms'}
            wide
        >
            <div className="space-y-4">
                {error && <Flash message={error} tone="red" />}

                {step === 1 && (
                    <>
                        <span className="relative block">
                            <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-ink-subtle" aria-hidden="true" />
                            <Input aria-label="Search your inventory" placeholder="Search your inventory" className="pl-8" value={search} onChange={(e) => setSearch(e.target.value)} />
                        </span>

                        {isLoading ? (
                            <TableSkeleton rows={5} cols={3} />
                        ) : listable.length === 0 ? (
                            <EmptyState
                                title="Nothing available to list"
                                hint="Every active product or item already has a listing. Add inventory, or edit an existing listing."
                                icon={<Package className="size-5" aria-hidden="true" />}
                            />
                        ) : (
                            <ul className="max-h-80 divide-y divide-line overflow-y-auto border border-line">
                                {listable.map((row) => (
                                    <li key={`${row.type}-${row.id}`}>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setPicked(row);
                                                setForm((f) => ({ ...f, title: row.name }));
                                                setStep(2);
                                            }}
                                            className="flex w-full items-center gap-3 p-2.5 text-left transition hover:bg-surface-sunken focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ink-subtle"
                                        >
                                            <ResourceImage src={row.image_url} alt={row.name} size={40} />
                                            <span className="min-w-0 flex-1">
                                                <span className="block truncate text-sm font-medium text-ink">{row.name}</span>
                                                <span className="sp-code block text-[11px] text-ink-subtle">
                                                    {row.type} · {number(row.available)} {row.unit}
                                                </span>
                                            </span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </>
                )}

                {step === 2 && picked && (
                    <>
                        <div className="flex items-center gap-3 border border-line bg-surface-sunken p-3">
                            <ResourceImage src={picked.image_url} alt={picked.name} size={56} />
                            <div className="min-w-0">
                                <p className="truncate text-sm font-semibold text-ink">{picked.name}</p>
                                <p className="sp-code text-[11px] text-ink-subtle">
                                    {picked.type} · your stock {number(picked.available)} {picked.unit}
                                </p>
                            </div>
                        </div>

                        <div className="grid gap-3 sm:grid-cols-2">
                            <label className="flex flex-col gap-1 text-xs text-ink-subtle sm:col-span-2">
                                Listing title
                                <Input value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })} />
                            </label>

                            <label className="flex flex-col gap-1 text-xs text-ink-subtle sm:col-span-2">
                                Description (optional)
                                <Textarea rows={2} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} />
                            </label>

                            <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                                Wholesale unit price
                                <Input inputMode="decimal" value={form.unit_price} onChange={(e) => setForm({ ...form, unit_price: e.target.value })} />
                            </label>

                            <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                                Lead time (days)
                                <Input inputMode="numeric" value={form.lead_time_days} onChange={(e) => setForm({ ...form, lead_time_days: e.target.value })} />
                            </label>

                            <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                                Minimum order
                                <Input inputMode="decimal" value={form.min_order_qty} onChange={(e) => setForm({ ...form, min_order_qty: e.target.value })} />
                            </label>

                            <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                                Order multiple
                                <Input inputMode="decimal" value={form.order_multiple} onChange={(e) => setForm({ ...form, order_multiple: e.target.value })} />
                            </label>

                            <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                                Maximum order (optional)
                                <Input inputMode="decimal" value={form.max_order_qty} onChange={(e) => setForm({ ...form, max_order_qty: e.target.value })} />
                            </label>

                            <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                                Shipping charge
                                <Input inputMode="decimal" value={form.shipping_charge} onChange={(e) => setForm({ ...form, shipping_charge: e.target.value })} />
                            </label>

                            <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                                Buyers can see
                                <Select value={form.availability_visibility} onChange={(e) => setForm({ ...form, availability_visibility: e.target.value })}>
                                    <option value="hidden">Nothing (availability on request)</option>
                                    <option value="in_stock">In stock / out of stock</option>
                                    <option value="range">A rough range</option>
                                    <option value="exact">The exact number</option>
                                </Select>
                            </label>

                            {form.availability_visibility === 'exact' && (
                                <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                                    Cap shown to buyers
                                    <Input inputMode="decimal" value={form.availability_cap} onChange={(e) => setForm({ ...form, availability_cap: e.target.value })} placeholder="optional" />
                                </label>
                            )}
                        </div>

                        <div className="border border-line bg-surface-sunken p-3">
                            <p className="text-[11px] font-semibold text-ink-muted">How buyers will see it</p>
                            <div className="mt-2 flex items-center gap-3">
                                <ResourceImage src={picked.image_url} alt={preview.title} size={56} title={preview.title} />
                                <div>
                                    <p className="text-sm font-medium text-ink">{preview.title}</p>
                                    <p className="sp-code text-xs text-ink-muted">
                                        {money(preview.price, preview.currency)} / {preview.unit}
                                    </p>
                                </div>
                            </div>
                        </div>

                        <div className="flex justify-between gap-2">
                            <Button variant="secondary" onClick={() => setStep(1)}>Back</Button>
                            <Button loading={create.isPending} disabled={!form.unit_price || Number(form.unit_price) <= 0} onClick={() => create.mutate()}>
                                Create listing
                            </Button>
                        </div>
                    </>
                )}
            </div>
        </Modal>
    );
}

/* ---------------------------------------------------------- sale orders */

function SaleOrdersTab() {
    const qc = useQueryClient();
    const [needsAction, setNeedsAction] = useState(false);
    const [page, setPage] = useState(1);
    const [error, setError] = useState<string | null>(null);
    const [flash, setFlash] = useState<string | null>(null);
    const [shipping, setShipping] = useState<SaleOrder | null>(null);

    const { data, isLoading, error: queryError, refetch } = useQuery({
        queryKey: ['selling-orders', needsAction, page],
        queryFn: () => apiGet<{ data: SaleOrder[]; current_page: number; last_page: number; total: number }>('/selling/orders', {
            needs_action: needsAction || undefined,
            page,
        }),
    });

    const act = useMutation({
        mutationFn: ({ publicId, action, body }: { publicId: string; action: string; body?: unknown }) =>
            apiPost(`/selling/orders/${publicId}/${action}`, body ?? {}),
        onSuccess: (_result, variables) => {
            setFlash(
                variables.action === 'accept'
                    ? 'Accepted. The quantity is now reserved from your stock.'
                    : 'Order updated.',
            );
            qc.invalidateQueries({ queryKey: ['selling-orders'] });
        },
        onError: (e) => setError(errMsg(e)),
    });

    if (queryError) return <ErrorState what="incoming orders" detail={errMsg(queryError)} onRetry={() => refetch()} />;

    const rows = data?.data ?? [];

    return (
        <div className="space-y-3">
            {error && <Flash message={error} tone="red" />}
            {flash && <Flash message={flash} tone="green" />}

            <label className="flex items-center gap-2 text-xs text-ink-muted">
                <input type="checkbox" checked={needsAction} onChange={(e) => { setNeedsAction(e.target.checked); setPage(1); }} />
                Only orders that need action
            </label>

            {isLoading ? (
                <TableSkeleton rows={6} cols={4} />
            ) : rows.length === 0 ? (
                <EmptyState title="No incoming orders" hint="Requests from other businesses appear here." icon={<Package className="size-5" aria-hidden="true" />} />
            ) : (
                <ul className="divide-y divide-line border border-line bg-surface">
                    {rows.map((order) => (
                        <li key={order.public_id} className="flex flex-wrap items-center gap-3 p-3">
                            <div className="min-w-0 flex-1">
                                <p className="text-sm font-medium text-ink">
                                    {order.reference} <span className="text-xs font-normal text-ink-subtle">from {order.buyer_name ?? 'buyer'}</span>
                                </p>
                                <p className="text-[11px] text-ink-subtle">
                                    {money(order.total, order.currency)} · {order.state.replace(/_/g, ' ')} · payment {order.payment_state}
                                </p>
                            </div>

                            <Badge tone={order.state === 'cancelled' || order.state === 'declined' ? 'red' : order.state === 'completed' ? 'green' : 'amber'}>
                                {order.state.replace(/_/g, ' ')}
                            </Badge>

                            {order.can_accept && (
                                <Button size="sm" loading={act.isPending} onClick={() => act.mutate({ publicId: order.public_id, action: 'accept' })}>
                                    Accept
                                </Button>
                            )}
                            {order.can_decline && (
                                <Button size="sm" variant="ghost" loading={act.isPending} onClick={() => act.mutate({ publicId: order.public_id, action: 'decline', body: { reason: 'Not available' } })}>
                                    Decline
                                </Button>
                            )}
                            {order.can_ship && (
                                <Button size="sm" variant="secondary" onClick={() => setShipping(order)}>
                                    Ship
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            <Pagination meta={data} onPage={setPage} />

            {shipping && (
                <ShipModal
                    order={shipping}
                    onClose={() => setShipping(null)}
                    onShipped={() => {
                        setShipping(null);
                        setFlash('Shipment recorded. That quantity is now deducted from your stock.');
                        qc.invalidateQueries({ queryKey: ['selling-orders'] });
                    }}
                />
            )}
        </div>
    );
}

function ShipModal({ order, onClose, onShipped }: { order: SaleOrder; onClose: () => void; onShipped: () => void }) {
    const [qty, setQty] = useState<Record<number, string>>({});
    const [carrier, setCarrier] = useState('');
    const [tracking, setTracking] = useState('');
    const [error, setError] = useState<string | null>(null);

    const { data, isLoading } = useQuery({
        queryKey: ['selling-order-availability', order.public_id],
        queryFn: () => apiGet<{ lines: Array<{ line_id: number; title: string; accepted_qty: number; remaining_to_ship: number; available_now: number }> }>(
            `/selling/orders/${order.public_id}/availability`,
        ),
    });

    const ship = useMutation({
        mutationFn: () => apiPost(`/selling/orders/${order.public_id}/ship`, {
            carrier: carrier || undefined,
            tracking_number: tracking || undefined,
            lines: Object.fromEntries(
                Object.entries(qty)
                    .filter(([, value]) => Number(value) > 0)
                    .map(([key, value]) => [key, Number(value)]),
            ),
        }),
        onSuccess: onShipped,
        onError: (e) => setError(errMsg(e)),
    });

    return (
        <Modal open onClose={onClose} title={`Ship ${order.reference}`} wide>
            <div className="space-y-3">
                {error && <Flash message={error} tone="red" />}

                {isLoading ? (
                    <p className="text-sm text-ink-subtle">Loading order lines…</p>
                ) : (
                    <ul className="divide-y divide-line border border-line">
                        {(data?.lines ?? []).map((line) => (
                            <li key={line.line_id} className="flex flex-wrap items-center gap-3 p-2.5">
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm text-ink">{line.title}</p>
                                    <p className="text-[11px] text-ink-subtle">
                                        {number(line.remaining_to_ship)} left to ship · {number(line.available_now)} in stock
                                    </p>
                                </div>
                                <Input
                                    aria-label={`Quantity to ship for ${line.title}`}
                                    inputMode="decimal"
                                    className="w-24"
                                    value={qty[line.line_id] ?? ''}
                                    onChange={(e) => setQty({ ...qty, [line.line_id]: e.target.value })}
                                />
                            </li>
                        ))}
                    </ul>
                )}

                <div className="grid gap-2 sm:grid-cols-2">
                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Carrier (optional)
                        <Input value={carrier} onChange={(e) => setCarrier(e.target.value)} />
                    </label>
                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Tracking number (optional)
                        <Input value={tracking} onChange={(e) => setTracking(e.target.value)} />
                    </label>
                </div>

                <p className="text-[11px] text-ink-subtle">
                    Shipping deducts stock. The buyer still records receipt separately, which is when the goods enter their inventory.
                </p>

                <div className="flex justify-end gap-2">
                    <Button variant="secondary" onClick={onClose}>Cancel</Button>
                    <Button loading={ship.isPending} onClick={() => ship.mutate()}>
                        Confirm shipment
                    </Button>
                </div>
            </div>
        </Modal>
    );
}

/* --------------------------------------------------------------- profile */

function ProfileTab() {
    const qc = useQueryClient();
    const [error, setError] = useState<string | null>(null);
    const [flash, setFlash] = useState<string | null>(null);

    const { data, isLoading } = useQuery({
        queryKey: ['selling-profile'],
        queryFn: () => apiGet<{
            profile: Record<string, unknown>;
            organization: { name: string; whatsapp_number: string | null; whatsapp_visibility: string };
        }>('/selling/profile'),
    });

    const [form, setForm] = useState<{ tagline: string; about: string; policy: string; whatsapp: string; visibility: string }>({
        tagline: '', about: '', policy: '', whatsapp: '', visibility: 'on_request',
    });

    const [loaded, setLoaded] = useState(false);

    if (data && !loaded) {
        setLoaded(true);
        setForm({
            tagline: String(data.profile.tagline ?? ''),
            about: String(data.profile.about ?? ''),
            policy: String(data.profile.fulfillment_policy ?? ''),
            whatsapp: data.organization.whatsapp_number ?? '',
            visibility: data.organization.whatsapp_visibility ?? 'on_request',
        });
    }

    const save = useMutation({
        mutationFn: () => apiPut('/selling/profile', {
            tagline: form.tagline || undefined,
            about: form.about || undefined,
            fulfillment_policy: form.policy || undefined,
            whatsapp_number: form.whatsapp || null,
            whatsapp_visibility: form.visibility,
        }),
        onSuccess: () => {
            setFlash('Supplier profile saved.');
            setError(null);
            qc.invalidateQueries({ queryKey: ['selling-profile'] });
        },
        onError: (e) => {
            setError(errMsg(e));
            setFlash(null);
        },
    });

    if (isLoading) return <TableSkeleton rows={5} cols={2} />;

    return (
        <div className="max-w-2xl space-y-3">
            {error && <Flash message={error} tone="red" />}
            {flash && <Flash message={flash} tone="green" />}

            <Card title="Supplier profile" description="This is what other businesses see on your listings.">
                <div className="space-y-3">
                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Short tagline
                        <Input value={form.tagline} onChange={(e) => setForm({ ...form, tagline: e.target.value })} maxLength={160} />
                    </label>

                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        About your business
                        <Textarea rows={3} value={form.about} onChange={(e) => setForm({ ...form, about: e.target.value })} />
                    </label>

                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Fulfilment policy
                        <Textarea rows={2} value={form.policy} onChange={(e) => setForm({ ...form, policy: e.target.value })} placeholder="Dispatch days, packing, returns" />
                    </label>
                </div>
            </Card>

            <Card
                title="WhatsApp contact"
                description="Buyers can open a chat about a specific listing. The message includes the product and its link, not your private data."
            >
                <div className="space-y-3">
                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Business WhatsApp number
                        <Input
                            value={form.whatsapp}
                            onChange={(e) => setForm({ ...form, whatsapp: e.target.value })}
                            placeholder="+8801712345678"
                            inputMode="tel"
                        />
                    </label>

                    <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                        Who can see it
                        <Select value={form.visibility} onChange={(e) => setForm({ ...form, visibility: e.target.value })}>
                            <option value="on_request">Only after I accept a contact request</option>
                            <option value="public">Everyone on StockPilot (shown on my listings)</option>
                            <option value="hidden">Nobody</option>
                        </Select>
                    </label>

                    <p className="flex items-start gap-1.5 text-[11px] text-ink-subtle">
                        <MessageCircle className="mt-0.5 size-3.5 shrink-0" aria-hidden="true" />
                        StockPilot opens WhatsApp with your number and a prepared message. It never sends messages for you.
                    </p>
                </div>
            </Card>

            <div className="flex justify-end">
                <Button loading={save.isPending} onClick={() => save.mutate()}>Save profile</Button>
            </div>
        </div>
    );
}
