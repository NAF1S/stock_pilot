import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { PackageCheck, ShoppingBag, Truck } from 'lucide-react';
import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import ResourceImage from '../components/ui/ResourceImage';
import { apiGet, apiPost, errMsg } from '../lib/api';
import { money, number } from '../lib/format';
import {
    Badge, Button, Card, EmptyState, Flash, Input, Modal, PageHeader, Pagination, Select, Tabs,
} from '../components/ui';
import { ErrorState, TableSkeleton } from '../components/ui/States';

type Tab = 'needs_action' | 'all' | 'receipts';

interface PurchaseOrder {
    public_id: string;
    reference: string;
    state: string;
    payment_state: string;
    receipt_state: string;
    currency: string;
    total: number;
    seller_name: string;
    promised_delivery_date: string | null;
    created_at: string;
    can_cancel: boolean;
    can_accept_counter: boolean;
    can_receive: boolean;
    line_count: number;
}

interface OrderDetail {
    order: PurchaseOrder;
    lines: Array<{
        id: number;
        title: string;
        image_url: string | null;
        unit: string;
        requested_qty: number;
        countered_qty: number | null;
        accepted_qty: number | null;
        shipped_qty: number;
        received_qty: number;
        rejected_qty: number;
        remaining_to_receive: number;
        unit_price: number;
        line_total: number;
    }>;
    shipments: Array<{ public_id: string; carrier: string | null; tracking_number: string | null; shipped_on: string | null }>;
    receipts: Array<{ public_id: string; received_at: string | null; reference: string | null }>;
    events: Array<{ action: string; actor_kind: string; occurred_at: string; state_to: string | null }>;
}

export default function Purchases() {
    const [params, setParams] = useSearchParams();
    const tab = (params.get('tab') as Tab) ?? 'needs_action';

    const setTab = (next: Tab) => {
        const copy = new URLSearchParams(params);
        copy.set('tab', next);
        setParams(copy, { replace: true });
    };

    return (
        <div>
            <PageHeader
                title="Purchases"
                subtitle="Requests, orders and receipts from other businesses on StockPilot."
            />

            <Tabs
                items={[
                    { id: 'needs_action', label: 'Needs action' },
                    { id: 'all', label: 'All orders' },
                    { id: 'receipts', label: 'Receipts' },
                ]}
                value={tab}
                onChange={setTab}
                className="mb-4"
            />

            {tab === 'needs_action' && <OrdersList needsAction />}
            {tab === 'all' && <OrdersList />}
            {tab === 'receipts' && <OrdersList receiptsOnly />}
        </div>
    );
}

function OrdersList({ needsAction = false, receiptsOnly = false }: { needsAction?: boolean; receiptsOnly?: boolean }) {
    const qc = useQueryClient();
    const [page, setPage] = useState(1);
    const [error, setError] = useState<string | null>(null);
    const [flash, setFlash] = useState<string | null>(null);
    const [open, setOpen] = useState<string | null>(null);

    const { data, isLoading, error: queryError, refetch } = useQuery({
        queryKey: ['purchases', needsAction, page],
        queryFn: () => apiGet<{ data: PurchaseOrder[]; current_page: number; last_page: number; total: number }>('/purchases', { page }),
    });

    const acceptCounter = useMutation({
        mutationFn: (publicId: string) => apiPost(`/purchases/${publicId}/accept-counter`, {}),
        onSuccess: () => {
            setFlash('Counteroffer accepted. The supplier has reserved your quantity.');
            qc.invalidateQueries({ queryKey: ['purchases'] });
        },
        onError: (e) => setError(errMsg(e)),
    });

    const cancel = useMutation({
        mutationFn: (publicId: string) => apiPost(`/purchases/${publicId}/cancel`, {}),
        onSuccess: () => {
            setFlash('Request cancelled.');
            qc.invalidateQueries({ queryKey: ['purchases'] });
        },
        onError: (e) => setError(errMsg(e)),
    });

    if (queryError) return <ErrorState what="purchases" detail={errMsg(queryError)} onRetry={() => refetch()} />;

    let rows = data?.data ?? [];

    if (needsAction) {
        rows = rows.filter((o) => o.can_accept_counter || o.can_receive || o.state === 'requested' || o.state === 'countered');
    }

    if (receiptsOnly) {
        rows = rows.filter((o) => o.receipt_state !== 'none' || o.state === 'shipped' || o.state === 'partially_shipped');
    }

    return (
        <div className="space-y-3">
            {error && <Flash message={error} tone="red" />}
            {flash && <Flash message={flash} tone="green" />}

            {isLoading ? (
                <TableSkeleton rows={6} cols={4} />
            ) : rows.length === 0 ? (
                <EmptyState
                    title={needsAction ? 'Nothing needs your attention' : 'No purchase orders yet'}
                    hint="Find a supplier in Sourcing, or open the Catalog to request supply."
                    icon={<ShoppingBag className="size-5" aria-hidden="true" />}
                />
            ) : (
                <ul className="divide-y divide-line border border-line bg-surface">
                    {rows.map((order) => (
                        <li key={order.public_id} className="flex flex-wrap items-center gap-3 p-3">
                            <div className="min-w-0 flex-1">
                                <p className="text-sm font-medium text-ink">
                                    {order.reference}{' '}
                                    <span className="text-xs font-normal text-ink-subtle">from {order.seller_name}</span>
                                </p>
                                <p className="text-[11px] text-ink-subtle">
                                    {money(order.total, order.currency)} · {order.line_count} line{order.line_count === 1 ? '' : 's'}
                                    {order.promised_delivery_date && ` · promised ${order.promised_delivery_date}`}
                                </p>
                            </div>

                            <span className="flex flex-col items-end gap-1">
                                <Badge tone={stateTone(order.state)}>{order.state.replace(/_/g, ' ')}</Badge>
                                <span className="text-[10px] text-ink-subtle">
                                    {order.payment_state} · receipt {order.receipt_state}
                                </span>
                            </span>

                            <span className="flex items-center gap-1">
                                <Button size="sm" variant="secondary" onClick={() => setOpen(order.public_id)}>
                                    Open
                                </Button>
                                {order.can_accept_counter && (
                                    <Button size="sm" loading={acceptCounter.isPending} onClick={() => acceptCounter.mutate(order.public_id)}>
                                        Accept terms
                                    </Button>
                                )}
                                {order.can_cancel && (
                                    <Button size="sm" variant="ghost" loading={cancel.isPending} onClick={() => cancel.mutate(order.public_id)}>
                                        Cancel
                                    </Button>
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}

            <Pagination meta={data} onPage={setPage} />

            {open && (
                <OrderDetailModal
                    publicId={open}
                    onClose={() => setOpen(null)}
                    onChanged={() => {
                        qc.invalidateQueries({ queryKey: ['purchases'] });
                    }}
                />
            )}
        </div>
    );
}

function stateTone(state: string) {
    if (state === 'cancelled' || state === 'declined' || state === 'expired') return 'red' as const;
    if (state === 'completed' || state === 'received') return 'green' as const;
    if (state === 'requested' || state === 'countered') return 'amber' as const;
    return 'blue' as const;
}

/* --------------------------------------------------------------- detail */

function OrderDetailModal({ publicId, onClose, onChanged }: { publicId: string; onClose: () => void; onChanged: () => void }) {
    const [error, setError] = useState<string | null>(null);
    const [flash, setFlash] = useState<string | null>(null);
    const [receiving, setReceiving] = useState(false);

    const { data, isLoading, refetch } = useQuery({
        queryKey: ['purchase', publicId],
        queryFn: () => apiGet<OrderDetail>(`/purchases/${publicId}`),
    });

    const payment = useMutation({
        mutationFn: (state: string) => apiPost(`/purchases/${publicId}/payment`, { state }),
        onSuccess: () => {
            setFlash('Payment status recorded.');
            refetch();
            onChanged();
        },
        onError: (e) => setError(errMsg(e)),
    });

    const order = data?.order;

    return (
        <Modal open onClose={onClose} title={order ? `Order ${order.reference}` : 'Purchase order'} wide>
            {isLoading || !data || !order ? (
                <p className="text-sm text-ink-subtle">Loading order…</p>
            ) : (
                <div className="space-y-4">
                    {error && <Flash message={error} tone="red" />}
                    {flash && <Flash message={flash} tone="green" />}

                    <div className="grid gap-2 sm:grid-cols-3">
                        <Field label="Fulfillment" value={order.state.replace(/_/g, ' ')} />
                        <Field label="Payment (external)" value={order.payment_state} />
                        <Field label="Receipt" value={order.receipt_state} />
                    </div>

                    <ul className="divide-y divide-line border border-line">
                        {data.lines.map((line) => (
                            <li key={line.id} className="flex items-center gap-3 p-2.5">
                                <ResourceImage src={line.image_url} alt={line.title} size={44} />
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm text-ink">{line.title}</p>
                                    <p className="text-[11px] text-ink-subtle">
                                        {line.accepted_qty !== null
                                            ? `${number(line.accepted_qty)} accepted`
                                            : `${number(line.requested_qty)} requested`}
                                        {' · '}{number(line.shipped_qty)} shipped
                                        {' · '}{number(line.received_qty)} received
                                        {line.remaining_to_receive > 0 && ` · ${number(line.remaining_to_receive)} outstanding`}
                                    </p>
                                </div>
                                <span className="sp-code text-xs text-ink">{money(line.line_total, order.currency)}</span>
                            </li>
                        ))}
                    </ul>

                    {data.shipments.length > 0 && (
                        <div>
                            <h3 className="mb-1 text-xs font-semibold text-ink-muted">Shipments</h3>
                            <ul className="space-y-1 text-xs text-ink-muted">
                                {data.shipments.map((shipment) => (
                                    <li key={shipment.public_id} className="flex items-center gap-2">
                                        <Truck className="size-3.5" aria-hidden="true" />
                                        {shipment.shipped_on ?? 'pending date'}
                                        {shipment.carrier && ` · ${shipment.carrier}`}
                                        {shipment.tracking_number && ` · ${shipment.tracking_number}`}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <div className="flex flex-wrap items-end gap-2 border-t border-line pt-3">
                        <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                            Record external payment
                            <Select
                                aria-label="Payment status"
                                value={order.payment_state}
                                onChange={(e) => payment.mutate(e.target.value)}
                                className="w-40"
                            >
                                <option value="unrecorded">Unrecorded</option>
                                <option value="pending">Pending</option>
                                <option value="partial">Partially paid</option>
                                <option value="paid">Paid</option>
                                <option value="refunded">Refunded</option>
                            </Select>
                        </label>

                        {order.can_receive && (
                            <Button onClick={() => setReceiving(true)}>
                                <PackageCheck className="size-4" aria-hidden="true" /> Receive goods
                            </Button>
                        )}
                    </div>

                    <p className="text-[11px] text-ink-subtle">
                        Payment is settled outside StockPilot. Recording it here keeps both sides aligned; it does not move money.
                    </p>

                    {data.events.length > 0 && (
                        <details className="border border-line bg-surface-sunken p-3">
                            <summary className="cursor-pointer text-xs font-semibold text-ink-muted">History</summary>
                            <ul className="mt-2 space-y-1 text-[11px] text-ink-subtle">
                                {data.events.map((event, index) => (
                                    <li key={`${event.action}-${index}`}>
                                        {new Date(event.occurred_at).toLocaleString()} — {event.action.replace(/_/g, ' ')}
                                        {event.actor_kind === 'automation' && ' (automation)'}
                                    </li>
                                ))}
                            </ul>
                        </details>
                    )}

                    {order.state === 'completed' && !data.events.some((e) => e.action === 'reviewed') && (
                        <ReviewForm publicId={publicId} onDone={() => { refetch(); onChanged(); }} />
                    )}

                    {receiving && (
                        <ReceiveModal
                            detail={data}
                            onClose={() => setReceiving(false)}
                            onReceived={() => {
                                setReceiving(false);
                                setFlash('Goods received. The quantity was added to your stock.');
                                refetch();
                                onChanged();
                            }}
                        />
                    )}
                </div>
            )}
        </Modal>
    );
}

function Field({ label, value }: { label: string; value: string }) {
    return (
        <div className="border border-line bg-surface-sunken px-3 py-2">
            <p className="text-[11px] text-ink-subtle">{label}</p>
            <p className="text-sm font-medium text-ink capitalize">{value}</p>
        </div>
    );
}

/* --------------------------------------------------------------- review */

/**
 * Review a supplier after the order is completed.
 *
 * Shown only on a completed order that has not been reviewed yet: the API
 * enforces the same rules, so this is affordance, not security.
 */
function ReviewForm({ publicId, onDone }: { publicId: string; onDone: () => void }) {
    const [rating, setRating] = useState('5');
    const [comment, setComment] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [sent, setSent] = useState(false);

    const submit = useMutation({
        mutationFn: () => apiPost(`/purchases/${publicId}/review`, {
            rating: Number(rating),
            comment: comment || undefined,
        }),
        onSuccess: () => {
            setSent(true);
            onDone();
        },
        onError: (e) => setError(errMsg(e)),
    });

    if (sent) return <Flash message="Thanks — your review is published." tone="green" />;

    return (
        <div className="border border-line p-3">
            <h3 className="text-xs font-semibold text-ink-muted">Rate this supplier</h3>

            {error && <Flash message={error} tone="red" />}

            <div className="mt-2 flex flex-wrap items-end gap-2">
                <label className="flex flex-col gap-1 text-xs text-ink-subtle">
                    Rating
                    <Select aria-label="Rating" value={rating} onChange={(e) => setRating(e.target.value)} className="w-28">
                        <option value="5">5 — excellent</option>
                        <option value="4">4 — good</option>
                        <option value="3">3 — okay</option>
                        <option value="2">2 — poor</option>
                        <option value="1">1 — bad</option>
                    </Select>
                </label>

                <label className="flex min-w-0 flex-1 flex-col gap-1 text-xs text-ink-subtle">
                    Comment (optional)
                    <Input value={comment} onChange={(e) => setComment(e.target.value)} placeholder="Delivery, packing, accuracy" />
                </label>

                <Button loading={submit.isPending} onClick={() => submit.mutate()}>
                    Publish review
                </Button>
            </div>
        </div>
    );
}

/* -------------------------------------------------------------- receive */

function ReceiveModal({
    detail,
    onClose,
    onReceived,
}: {
    detail: OrderDetail;
    onClose: () => void;
    onReceived: () => void;
}) {
    const [error, setError] = useState<string | null>(null);
    const [lines, setLines] = useState<Record<number, { quantity: string; rejected: string; targetType: string; targetId: string }>>({});

    const { data: targets } = useQuery({
        queryKey: ['purchase-targets', detail.order.public_id],
        queryFn: () => apiGet<{
            products: Array<{ id: number; name: string; sku: string | null }>;
            items: Array<{ id: number; name: string; sku: string | null; unit: string }>;
            lines: Array<{ id: number; title: string; unit: string; remaining: number }>;
        }>(`/purchases/${detail.order.public_id}/targets`),
    });

    const receive = useMutation({
        mutationFn: () => apiPost(`/purchases/${detail.order.public_id}/receipts`, {
            lines: Object.entries(lines)
                .filter(([, row]) => Number(row.quantity) > 0 || Number(row.rejected) > 0)
                .map(([lineId, row]) => ({
                    line_id: Number(lineId),
                    target_type: row.targetType,
                    target_id: Number(row.targetId),
                    quantity: Number(row.quantity || 0),
                    rejected_quantity: Number(row.rejected || 0),
                })),
        }),
        onSuccess: onReceived,
        onError: (e) => setError(errMsg(e)),
    });

    const receivable = (targets?.lines ?? []).filter((line) => line.remaining > 0);

    return (
        <Modal open onClose={onClose} title="Receive goods" wide>
            <div className="space-y-3">
                {error && <Flash message={error} tone="red" />}

                <p className="text-xs text-ink-subtle">
                    Choose the inventory record each line should be added to. Nothing is received by name matching.
                </p>

                {receivable.length === 0 ? (
                    <EmptyState title="Nothing outstanding" hint="Every shipped quantity has already been received." />
                ) : (
                    <ul className="space-y-2">
                        {receivable.map((line) => {
                            const row = lines[line.id] ?? { quantity: '', rejected: '', targetType: 'product', targetId: '' };

                            return (
                                <li key={line.id} className="border border-line p-2.5">
                                    <p className="text-sm font-medium text-ink">
                                        {line.title} <span className="text-xs font-normal text-ink-subtle">({number(line.remaining)} {line.unit} outstanding)</span>
                                    </p>

                                    <div className="mt-2 grid gap-2 sm:grid-cols-4">
                                        <Select
                                            aria-label={`Target type for ${line.title}`}
                                            value={row.targetType}
                                            onChange={(e) => setLines({ ...lines, [line.id]: { ...row, targetType: e.target.value, targetId: '' } })}
                                        >
                                            <option value="product">Product</option>
                                            <option value="item">Item</option>
                                        </Select>

                                        <Select
                                            aria-label={`Receiving target for ${line.title}`}
                                            value={row.targetId}
                                            onChange={(e) => setLines({ ...lines, [line.id]: { ...row, targetId: e.target.value } })}
                                        >
                                            <option value="">Select {row.targetType}…</option>
                                            {row.targetType === 'product'
                                                ? (targets?.products ?? []).map((p) => <option key={p.id} value={p.id}>{p.name}</option>)
                                                : (targets?.items ?? []).map((i) => <option key={i.id} value={i.id}>{i.name}</option>)}
                                        </Select>

                                        <Input
                                            aria-label={`Received quantity for ${line.title}`}
                                            placeholder="Received"
                                            inputMode="decimal"
                                            value={row.quantity}
                                            onChange={(e) => setLines({ ...lines, [line.id]: { ...row, quantity: e.target.value } })}
                                        />

                                        <Input
                                            aria-label={`Rejected quantity for ${line.title}`}
                                            placeholder="Rejected"
                                            inputMode="decimal"
                                            value={row.rejected}
                                            onChange={(e) => setLines({ ...lines, [line.id]: { ...row, rejected: e.target.value } })}
                                        />
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}

                <div className="flex justify-end gap-2">
                    <Button variant="secondary" onClick={onClose}>Cancel</Button>
                    <Button loading={receive.isPending} onClick={() => receive.mutate()}>
                        Receive and add to stock
                    </Button>
                </div>
            </div>
        </Modal>
    );
}
