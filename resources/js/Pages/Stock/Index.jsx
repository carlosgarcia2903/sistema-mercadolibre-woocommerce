import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import { Head, Link, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import { useEffect, useRef, useState } from 'react';

const inputCls = 'w-full rounded-lg border-gray-300 dark:border-slate-700 dark:bg-slate-800 dark:text-gray-100 text-sm focus:border-brand-500 focus:ring-brand-500';
const PLATFORM = { mercadolibre: 'Mercado Libre', falabella: 'Falabella', paris: 'Paris', woocommerce: 'Sitio (WooCommerce)', presencial: 'Tienda' };
const REASON = { sale: 'Venta', cancel: 'Cancelación', manual: 'Ajuste manual', import: 'Importación' };

const when = (iso) => (iso ? new Date(iso).toLocaleString('es-CL', { dateStyle: 'short', timeStyle: 'short' }) : '—');

export default function Index({ variants, summary, unlinked, variantOptions, filters }) {
    const { flash, errors } = usePage().props;
    const [tab, setTab] = useState(unlinked.length > 0 && !filters.q && !filters.low && summary.variants === 0 ? 'links' : 'variants');
    const [q, setQ] = useState(filters.q || '');
    const [adjusting, setAdjusting] = useState(null);
    const [history, setHistory] = useState(null);
    const first = useRef(true);

    useEffect(() => {
        if (first.current) { first.current = false; return; }
        const t = setTimeout(() => router.get(route('stock.index'), { q: q || undefined, low: filters.low ? 1 : undefined }, { preserveState: true, replace: true }), 300);
        return () => clearTimeout(t);
    }, [q]);

    const stat = (label, value, tone = '') => (
        <div className="rounded-xl bg-white dark:bg-slate-900 border border-gray-200 dark:border-slate-800 px-4 py-3">
            <p className="text-xs text-gray-500">{label}</p>
            <p className={`text-2xl font-semibold ${tone}`}>{value}</p>
        </div>
    );

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold">Stock</h2>}>
            <Head title="Stock" />

            {flash?.success && <div className="mb-4 rounded-lg bg-green-50 dark:bg-green-900/30 border border-green-200 dark:border-green-800 text-green-800 dark:text-green-300 px-4 py-3 text-sm">{flash.success}</div>}

            <div className="grid grid-cols-2 lg:grid-cols-5 gap-3 mb-5">
                {stat('Variantes con stock controlado', summary.variants)}
                {stat(`Stock bajo (≤ ${summary.threshold})`, summary.low, summary.low ? 'text-amber-600' : '')}
                {stat('Agotadas', summary.out, summary.out ? 'text-red-600' : '')}
                {stat('Ventas sin enlazar', summary.unlinked, summary.unlinked ? 'text-amber-600' : '')}
                {stat('Pendientes de enviar a canales', summary.pending_push)}
            </div>

            <div className="flex flex-wrap items-center justify-between gap-3 mb-4">
                <div className="flex rounded-lg border border-gray-200 dark:border-slate-700 overflow-hidden text-sm">
                    {[['variants', 'Variantes'], ['links', `Sin enlazar (${summary.unlinked})`]].map(([k, label]) => (
                        <button key={k} onClick={() => setTab(k)} className={`px-4 py-2 ${tab === k ? 'bg-brand-500 text-white' : 'bg-white dark:bg-slate-900 text-gray-600 dark:text-gray-300'}`}>{label}</button>
                    ))}
                </div>
                <button
                    onClick={() => router.post(route('stock.push'), {}, { preserveScroll: true })}
                    disabled={summary.pending_push === 0}
                    className="px-3 py-2 rounded-lg text-sm border border-gray-300 dark:border-slate-600 hover:bg-gray-50 dark:hover:bg-slate-800 disabled:opacity-40"
                    title="El sistema los envía solo cada 5 minutos; esto lo hace ahora"
                >
                    Enviar stock ahora ({summary.pending_push})
                </button>
            </div>

            {tab === 'variants' ? (
                <>
                    <div className="flex flex-wrap gap-3 mb-3">
                        <input type="search" value={q} onChange={(e) => setQ(e.target.value)} placeholder="Buscar producto, talla, color o SKU…" className={`${inputCls} sm:max-w-xs`} />
                        <label className="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
                            <input type="checkbox" checked={!!filters.low} onChange={(e) => router.get(route('stock.index'), { q: q || undefined, low: e.target.checked ? 1 : undefined }, { preserveState: true })} className="rounded" />
                            Solo stock bajo
                        </label>
                    </div>

                    {variants.data.length === 0 ? (
                        <div className="rounded-xl border border-dashed border-gray-300 dark:border-slate-700 p-10 text-center text-sm text-gray-500">
                            {filters.q || filters.low ? 'Sin resultados.' : 'Aún no hay variantes en el catálogo maestro. Crea productos en Catálogo o publícalos desde el Publicador IA.'}
                        </div>
                    ) : (
                        <div className="rounded-xl bg-white dark:bg-slate-900 border border-gray-200 dark:border-slate-800 overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="text-left text-xs text-gray-500 border-b border-gray-100 dark:border-slate-800">
                                        <th className="px-4 py-2">Producto</th><th className="px-2 py-2">Variante</th><th className="px-2 py-2">SKU</th>
                                        <th className="px-2 py-2 text-right">Stock</th><th className="px-4 py-2">Canales</th><th className="px-4 py-2" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {variants.data.map((v) => (
                                        <tr key={v.id} className="border-b border-gray-50 dark:border-slate-800/60 align-top">
                                            <td className="px-4 py-2 font-medium">{v.product}</td>
                                            <td className="px-2 py-2 text-gray-600 dark:text-gray-300">{[v.size, v.color].filter(Boolean).join(' / ') || 'Única'}</td>
                                            <td className="px-2 py-2 text-gray-500">{v.sku || '—'}</td>
                                            <td className="px-2 py-2 text-right">
                                                <span className={`font-semibold ${v.stock <= 0 ? 'text-red-600' : v.low ? 'text-amber-600' : ''}`}>{v.stock}</span>
                                                {v.available !== v.stock && <span className="block text-[10px] text-gray-400">ofrece {v.available}</span>}
                                            </td>
                                            <td className="px-4 py-2 space-y-1">
                                                {v.listings.length === 0 && <span className="text-xs text-gray-400">Sin publicaciones</span>}
                                                {v.listings.map((l) => <ListingChip key={l.id} l={l} />)}
                                            </td>
                                            <td className="px-4 py-2 whitespace-nowrap text-right space-x-2">
                                                <button onClick={() => setAdjusting(v)} className="text-brand-600 hover:underline text-xs">Ajustar</button>
                                                <button onClick={() => setHistory(v)} className="text-gray-500 hover:underline text-xs">Historial</button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {variants.last_page > 1 && (
                        <div className="flex items-center justify-between mt-3 text-sm text-gray-500">
                            <span>Página {variants.current_page} de {variants.last_page} · {variants.total} variantes</span>
                            <div className="space-x-2">
                                {variants.prev_page_url && <Link href={variants.prev_page_url} className="px-3 py-1 rounded border border-gray-300 dark:border-slate-600">Anterior</Link>}
                                {variants.next_page_url && <Link href={variants.next_page_url} className="px-3 py-1 rounded border border-gray-300 dark:border-slate-600">Siguiente</Link>}
                            </div>
                        </div>
                    )}
                </>
            ) : (
                <UnlinkedTab unlinked={unlinked} options={variantOptions} errors={errors} />
            )}

            <Modal show={!!adjusting} onClose={() => setAdjusting(null)} maxWidth="md">
                {adjusting && <AdjustForm variant={adjusting} errors={errors} onDone={() => setAdjusting(null)} />}
            </Modal>
            <Modal show={!!history} onClose={() => setHistory(null)} maxWidth="2xl">
                {history && <History variant={history} onClose={() => setHistory(null)} />}
            </Modal>
        </AuthenticatedLayout>
    );
}

function ListingChip({ l }) {
    const state = l.error ? 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300'
        : l.synced_stock === null ? 'bg-gray-100 text-gray-600 dark:bg-slate-800 dark:text-gray-300'
        : 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300';

    return (
        <div className="text-xs">
            <span className={`inline-block px-2 py-0.5 rounded ${state}`} title={l.error || undefined}>
                {PLATFORM[l.platform]}: {l.synced_stock === null ? 'sin enviar' : `${l.synced_stock} enviadas`}
            </span>
            {l.reported_stock !== null && <span className="ml-1 text-gray-500">canal dice {l.reported_stock}</span>}
            {l.status !== 'live' && <span className="ml-1 text-gray-400">({l.status})</span>}
            {l.error && <p className="text-red-600 max-w-xs">{l.error}</p>}
        </div>
    );
}

function AdjustForm({ variant, errors, onDone }) {
    const [mode, setMode] = useState('set');
    const [value, setValue] = useState(String(variant.stock));
    const [note, setNote] = useState('');
    const [saving, setSaving] = useState(false);

    function submit(e) {
        e.preventDefault();
        setSaving(true);
        router.post(route('stock.adjust', variant.id), { mode, value, note }, { preserveScroll: true, onSuccess: onDone, onFinish: () => setSaving(false) });
    }

    return (
        <form onSubmit={submit} className="bg-white dark:bg-slate-900 text-gray-800 dark:text-gray-100 p-6 space-y-4">
            <div>
                <h3 className="font-semibold">{variant.product}</h3>
                <p className="text-xs text-gray-500">{[variant.size, variant.color].filter(Boolean).join(' / ') || 'Única'} · stock actual {variant.stock}</p>
            </div>
            <div className="flex rounded-lg border border-gray-200 dark:border-slate-700 overflow-hidden text-sm">
                {[['set', 'Contar (fijar total)'], ['delta', 'Sumar / restar']].map(([k, label]) => (
                    <button type="button" key={k} onClick={() => { setMode(k); setValue(k === 'set' ? String(variant.stock) : ''); }} className={`flex-1 py-2 ${mode === k ? 'bg-brand-500 text-white' : ''}`}>{label}</button>
                ))}
            </div>
            <div>
                <label className="block text-xs text-gray-500 mb-1">{mode === 'set' ? 'Unidades que hay realmente' : 'Unidades (negativo resta, ej. -2)'}</label>
                <input autoFocus type="number" value={value} onChange={(e) => setValue(e.target.value)} className={inputCls} required />
                {(errors?.stock || errors?.value) && <p className="text-xs text-red-500 mt-1">{errors.stock || errors.value}</p>}
            </div>
            <div>
                <label className="block text-xs text-gray-500 mb-1">Motivo (opcional)</label>
                <input value={note} onChange={(e) => setNote(e.target.value)} maxLength={200} placeholder="Conteo de bodega, merma, devolución…" className={inputCls} />
            </div>
            <div className="flex justify-end gap-2">
                <button type="button" onClick={onDone} className="px-3 py-2 text-sm rounded-lg border border-gray-300 dark:border-slate-600">Cancelar</button>
                <button disabled={saving} className="px-4 py-2 text-sm rounded-lg bg-brand-500 text-white hover:bg-brand-600 disabled:opacity-50">{saving ? 'Guardando…' : 'Guardar'}</button>
            </div>
        </form>
    );
}

function History({ variant, onClose }) {
    const [rows, setRows] = useState(null);
    const [check, setCheck] = useState(null);
    const [checking, setChecking] = useState(false);

    useEffect(() => { axios.get(route('stock.movements', variant.id)).then((r) => setRows(r.data.data)); }, [variant.id]);

    async function consult() {
        setChecking(true);
        try { setCheck((await axios.post(route('stock.check', variant.id))).data.data); } finally { setChecking(false); }
    }

    return (
        <div className="bg-white dark:bg-slate-900 text-gray-800 dark:text-gray-100">
            <div className="flex items-center justify-between px-6 py-4 border-b border-gray-100 dark:border-slate-800">
                <div>
                    <h3 className="font-semibold">{variant.product}</h3>
                    <p className="text-xs text-gray-500">{[variant.size, variant.color].filter(Boolean).join(' / ') || 'Única'} · stock {variant.stock}</p>
                </div>
                <button onClick={onClose} className="text-gray-400 hover:text-gray-600">✕</button>
            </div>
            <div className="px-6 py-3 border-b border-gray-100 dark:border-slate-800 text-sm">
                <button onClick={consult} disabled={checking || variant.listings.length === 0} className="text-brand-600 hover:underline disabled:opacity-40 disabled:no-underline">
                    {checking ? 'Consultando…' : 'Consultar el stock real en los canales'}
                </button>
                {check && (
                    <ul className="mt-2 space-y-1 text-xs">
                        {check.map((c) => (
                            <li key={c.listing_id} className={c.ok === false ? 'text-red-600' : c.ok ? 'text-green-600' : 'text-gray-500'}>
                                <strong>{PLATFORM[c.platform]}</strong>: sistema {c.system}{c.reported !== null && <> · canal {c.reported} {c.ok ? '✓ coincide' : '✗ no coincide'}</>} {c.note}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
            <div className="max-h-[50vh] overflow-y-auto">
                {rows === null ? <p className="p-6 text-sm text-gray-400">Cargando…</p> : rows.length === 0 ? <p className="p-6 text-sm text-gray-400">Sin movimientos todavía.</p> : (
                    <table className="w-full text-sm">
                        <tbody>
                            {rows.map((m) => (
                                <tr key={m.id} className="border-b border-gray-50 dark:border-slate-800/60">
                                    <td className="px-6 py-2 text-xs text-gray-500 whitespace-nowrap">{when(m.at)}</td>
                                    <td className="px-2 py-2">{REASON[m.reason] || m.reason}{m.note && <span className="block text-xs text-gray-500">{m.note}</span>}
                                        {m.oversold > 0 && <span className="block text-xs text-amber-600">Sobreventa: se vendieron {m.oversold} más de las que había</span>}
                                        {m.user && <span className="block text-[10px] text-gray-400">{m.user}</span>}
                                    </td>
                                    <td className={`px-2 py-2 text-right font-semibold ${m.delta < 0 ? 'text-red-600' : 'text-green-600'}`}>{m.delta > 0 ? '+' : ''}{m.delta}</td>
                                    <td className="px-6 py-2 text-right text-gray-500">{m.stock_after}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>
        </div>
    );
}

function UnlinkedTab({ unlinked, options, errors }) {
    const [choice, setChoice] = useState({});

    const key = (r) => [r.platform, r.external_id, r.size, r.color].join('|');
    const save = (r, variantId) => router.post(route('stock.links.store'), { platform: r.platform, external_id: r.external_id, size: r.size, color: r.color, variant_id: variantId || null }, { preserveScroll: true });

    return (
        <div className="space-y-3">
            <div className="rounded-lg bg-blue-50 dark:bg-blue-950/40 border border-blue-100 dark:border-blue-900 px-4 py-3 text-xs text-blue-900 dark:text-blue-200">
                Para que una venta descuente stock, el producto vendido en cada canal debe estar enlazado con su variante del catálogo maestro. Las publicaciones hechas desde el Publicador IA se enlazan solas; las demás se enlazan aquí (o por SKU).
                Solo cuentan las ventas posteriores al enlace: el stock que ingreses en el catálogo ya refleja lo vendido antes.
                <div className="mt-2">
                    <button onClick={() => router.post(route('stock.links.auto'), {}, { preserveScroll: true })} className="px-3 py-1.5 rounded-lg bg-white dark:bg-slate-800 border border-blue-200 dark:border-blue-800 text-blue-700 dark:text-blue-300 text-xs">Enlazar automáticamente por SKU</button>
                </div>
            </div>
            {errors?.variant_id && <p className="text-sm text-red-600">{errors.variant_id}</p>}

            {unlinked.length === 0 ? (
                <div className="rounded-xl border border-dashed border-gray-300 dark:border-slate-700 p-10 text-center text-sm text-gray-500">Todo lo vendido en los últimos 90 días está enlazado o ignorado. 🎉</div>
            ) : (
                <div className="rounded-xl bg-white dark:bg-slate-900 border border-gray-200 dark:border-slate-800 divide-y divide-gray-100 dark:divide-slate-800">
                    {unlinked.map((r) => (
                        <div key={key(r)} className="px-4 py-3 flex flex-wrap items-center gap-3">
                            <div className="min-w-[220px] flex-1">
                                <p className="text-sm font-medium">{r.name}</p>
                                <p className="text-xs text-gray-500">{PLATFORM[r.platform]} · {[r.size, r.color].filter(Boolean).join(' / ') || 'sin talla ni color'} · {r.external_id}{r.sku ? ` · SKU ${r.sku}` : ''}</p>
                                <p className="text-[11px] text-gray-400">{r.units} unidad(es) en {r.sales} venta(s) · última {when(r.last_at)}</p>
                            </div>
                            <select value={choice[key(r)] || ''} onChange={(e) => setChoice({ ...choice, [key(r)]: e.target.value })} className={`${inputCls} sm:w-72`}>
                                <option value="">Elegir variante del catálogo…</option>
                                {options.map((o) => <option key={o.id} value={o.id}>{o.label}</option>)}
                            </select>
                            <button disabled={!choice[key(r)]} onClick={() => save(r, choice[key(r)])} className="px-3 py-2 rounded-lg text-sm bg-brand-500 text-white hover:bg-brand-600 disabled:opacity-40">Enlazar</button>
                            <button onClick={() => confirm('¿Ignorar este producto? No descontará stock.') && save(r, null)} className="text-xs text-gray-400 hover:text-gray-600">Ignorar</button>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
