import axios from 'axios';
import { useEffect, useMemo, useState } from 'react';
import { MercadoLibreEditor, ProductEditor, SiteEditor } from './Editors';
import MercadoLibrePreview from './MercadoLibrePreview';
import SitePreview from './SitePreview';
import PhotosSection from './PhotosSection';
import { Issues } from './ui';
import { clone, errorMessage, fmtCLP } from './utils';

const TABS = [
    { key: 'product', label: 'Producto' },
    { key: 'site', label: 'Sitio web' },
    { key: 'mercadolibre', label: 'Mercado Libre' },
    { key: 'falabella', label: 'Falabella', disabled: true },
];

const statusStyle = {
    draft: 'bg-gray-100 text-gray-700 dark:bg-slate-800 dark:text-gray-300',
    approved: 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300',
};

export default function DraftPanel({ conversationId, draft, images, photos = [], busy, onDraftSaved, onDirtyChange }) {
    // Un producto recién creado con el formulario se abre listo para llenar; los de Claude, en vista previa.
    const blank = draft?.source === 'manual' && draft?.version === 1;
    const [tab, setTab] = useState(blank ? 'product' : 'site');
    const [mode, setMode] = useState(blank ? 'edit' : 'preview'); // preview | edit
    const [payload, setPayload] = useState(draft ? clone(draft.payload) : null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);

    // Cada vez que llega un borrador distinto desde el servidor, se descarta lo local.
    const serverKey = draft ? `${draft.id}:${draft.version}:${draft.status}:${JSON.stringify(draft.payload).length}` : null;
    useEffect(() => {
        setPayload(draft ? clone(draft.payload) : null);
        setError(null);
    }, [serverKey, conversationId]);

    const dirty = useMemo(
        () => !!draft && !!payload && JSON.stringify(payload) !== JSON.stringify(draft.payload),
        [payload, draft],
    );
    useEffect(() => onDirtyChange?.(dirty), [dirty]);

    if (!draft || !payload) {
        return (
            <div className="h-full flex flex-col items-center justify-center text-center px-8 text-gray-400">
                <div className="text-4xl mb-3">🖼️</div>
                <p className="text-sm font-medium text-gray-500 dark:text-gray-300">Aquí verás cómo quedaría la publicación</p>
                <p className="text-xs mt-1 max-w-xs">Adjunta fotos y cuéntale a Claude qué producto es. Cuando tenga lo necesario, aparecerán las vistas previas del sitio web y de Mercado Libre.</p>
            </div>
        );
    }

    const issues = (key) => draft.validation?.[key];
    const count = (key) => (issues(key)?.errors?.length || 0);
    const warn = (key) => (issues(key)?.warnings?.length || 0);
    const locked = busy;

    async function save() {
        setSaving(true);
        setError(null);
        try {
            const { data } = await axios.patch(route('publisher.drafts.update', draft.id), { payload });
            onDraftSaved(data);
        } catch (e) {
            setError(errorMessage(e));
        } finally {
            setSaving(false);
        }
    }

    // Elegir categoría guarda el borrador (con lo escrito) para traer los atributos que esa categoría exige.
    async function pickCategory(category) {
        const next = clone(payload);
        next.channels.mercadolibre = { ...next.channels.mercadolibre, category_id: category.id };
        setSaving(true);
        setError(null);
        try {
            const { data } = await axios.patch(route('publisher.drafts.update', draft.id), { payload: next });
            onDraftSaved(data);
        } catch (e) {
            setError(errorMessage(e));
        } finally {
            setSaving(false);
        }
    }

    async function approve() {
        const channels = ['Sitio web', 'Mercado Libre'];
        const n = payload.product?.variants?.length || 0;
        if (!confirm(`¿Aprobar la versión ${draft.version}?\n\n${n} variante(s) para: ${channels.join(' y ')}.\nDespués de aprobar, cualquier edición quitará la aprobación.`)) return;
        setSaving(true);
        setError(null);
        try {
            const { data } = await axios.post(route('publisher.drafts.approve', draft.id));
            onDraftSaved(data);
        } catch (e) {
            setError(errorMessage(e));
        } finally {
            setSaving(false);
        }
    }

    const info = (channel) => {
        const state = draft.publish?.[channel] || null;
        const listings = (draft.listings || []).filter((l) => l.platform === channel);
        return { state, listings, running: state?.state === 'running', live: listings.filter((l) => l.external_id).length };
    };
    const ml = info('mercadolibre');
    const site = info('site');
    const anyPublishing = ml.running || site.running;

    async function publish(channel) {
        const variants = payload.product?.variants || [];
        let question;
        if (channel === 'mercadolibre') {
            const title = payload.channels?.mercadolibre?.family_name;
            const pending = variants.length - ml.live;
            const lines = variants.map((v) => `• ${[v.size, v.color].filter(Boolean).join(' / ') || 'Única'} — ${fmtCLP(v.channel_prices?.mercadolibre || v.price)}${v.stock != null ? ` · stock ${v.stock}` : ''}`).join('\n');
            question = `¿Publicar en Mercado Libre?\n\n«${title}»\n${lines}\n\nSe crearán publicaciones REALES, visibles para compradores (${pending > 0 ? pending : variants.length} ítem(s)). Antes se valida todo con Mercado Libre: si algo falla, no se publica nada.`;
        } else {
            question = site.live > 0
                ? `¿Actualizar la ficha de «${payload.product?.name}» en el sitio web con la versión aprobada?`
                : `¿Publicar «${payload.product?.name}» en el sitio web?\n\nQuedará activo en el catálogo y la API del sitio lo entregará (siempre que tenga stock).`;
        }
        if (!confirm(question)) return;
        setSaving(true);
        setError(null);
        try {
            const { data } = await axios.post(route('publisher.drafts.publish', draft.id), { channel });
            onDraftSaved(data);
        } catch (e) {
            setError(errorMessage(e));
        } finally {
            setSaving(false);
        }
    }

    // Plataformas elegidas para publicar este borrador (no es contenido: no quita la aprobación).
    const enabled = draft.enabled_channels || {};
    const isOn = (k) => k === 'product' || enabled[k] !== false;
    const targets = ['site', 'mercadolibre'].filter(isOn);

    async function toggleChannel(key) {
        const next = !isOn(key);
        if (!next && targets.length <= 1) {
            setError('Deja al menos una plataforma activa.');
            return;
        }
        setError(null);
        try {
            const { data } = await axios.patch(route('publisher.drafts.channels', draft.id), { channels: { [key]: next } });
            onDraftSaved(data);
        } catch (e) {
            setError(errorMessage(e));
        }
    }

    async function publishSelected() {
        const names = targets.map((k) => (k === 'site' ? 'el sitio web' : 'Mercado Libre')).join(' y ');
        if (!confirm(`¿Publicar «${payload.product?.name}» en ${names}?\n\nSe crearán publicaciones REALES. Antes se valida todo: si una plataforma rechaza el borrador, en esa no se publica nada.`)) return;
        setSaving(true);
        setError(null);
        try {
            let last = null;
            for (const channel of targets) {
                last = (await axios.post(route('publisher.drafts.publish', draft.id), { channel })).data;
            }
            onDraftSaved(last);
        } catch (e) {
            setError(errorMessage(e));
        } finally {
            setSaving(false);
        }
    }

    const editable = tab !== 'falabella';
    const showEditor = mode === 'edit' && editable;

    return (
        <div className="h-full flex flex-col">
            <div className="px-4 pt-3 border-b border-gray-100 dark:border-slate-800">
                <div className="flex items-center justify-between gap-2 mb-2">
                    <div className="flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                        <span className="font-semibold text-gray-800 dark:text-gray-100">Borrador v{draft.version}</span>
                        <span>· {draft.source === 'manual' ? 'editado a mano' : 'por Claude'}</span>
                        <span className={`px-1.5 py-0.5 rounded ${statusStyle[draft.status] || statusStyle.draft}`}>{draft.status === 'approved' ? 'Aprobado' : 'Borrador'}</span>
                    </div>
                    <div className="flex rounded-lg border border-gray-200 dark:border-slate-700 overflow-hidden text-xs">
                        {[['preview', 'Vista previa'], ['edit', 'Editar']].map(([k, label]) => (
                            <button key={k} onClick={() => setMode(k)} disabled={k === 'edit' && locked}
                                className={`px-3 py-1 ${mode === k ? 'bg-brand-500 text-white' : 'bg-white dark:bg-slate-900 text-gray-600 dark:text-gray-300'} disabled:opacity-40`}>
                                {label}
                            </button>
                        ))}
                    </div>
                </div>
                <div className="flex gap-1 overflow-x-auto">
                    {TABS.map((t) => (
                        <button key={t.key} onClick={() => !t.disabled && setTab(t.key)} disabled={t.disabled}
                            title={t.disabled ? 'Se suma en una fase posterior' : undefined}
                            className={`px-3 py-2 text-sm whitespace-nowrap -mb-px border-b-2 ${
                                tab === t.key ? 'border-brand-500 text-brand-600 font-medium' : 'border-transparent text-gray-500 hover:text-gray-700 dark:hover:text-gray-300'
                            } disabled:opacity-40 disabled:cursor-not-allowed`}>
                            {t.label}
                            {!isOn(t.key) && <span className="ml-1.5 text-[10px] text-gray-400">(no se publica)</span>}
                            {isOn(t.key) && count(t.key) > 0 && <span className="ml-1.5 text-[10px] px-1.5 rounded-full bg-red-500 text-white">{count(t.key)}</span>}
                            {isOn(t.key) && count(t.key) === 0 && warn(t.key) > 0 && <span className="ml-1.5 text-[10px] px-1.5 rounded-full bg-amber-500 text-white">{warn(t.key)}</span>}
                        </button>
                    ))}
                </div>
                <div className="flex flex-wrap items-center gap-x-4 gap-y-1 py-2 text-xs border-t border-gray-100 dark:border-slate-800">
                    <span className="text-gray-500">Publicar en:</span>
                    {[['site', 'Sitio web'], ['mercadolibre', 'Mercado Libre']].map(([k, label]) => (
                        <label key={k} className="flex items-center gap-1.5 cursor-pointer">
                            <input type="checkbox" checked={isOn(k)} onChange={() => toggleChannel(k)} disabled={locked || ml.running || site.running}
                                className="rounded border-gray-300 text-brand-500 focus:ring-brand-500" />
                            <span className={isOn(k) ? '' : 'text-gray-400 line-through'}>{label}</span>
                        </label>
                    ))}
                    <label className="flex items-center gap-1.5 text-gray-400" title="Se suma cuando Falabella habilite la categoría de ropa en tu cuenta">
                        <input type="checkbox" disabled className="rounded" /> Falabella (próximamente)
                    </label>
                </div>
            </div>

            <div className="flex-1 overflow-y-auto p-4">
                {[['mercadolibre', 'Mercado Libre', ml], ['site', 'el sitio web', site]].map(([key, label, c]) => (c.state || c.listings.length > 0) && (
                    <div key={key} className="mb-4 rounded-lg border border-gray-200 dark:border-slate-700 text-xs">
                        <div className="px-3 py-2 flex items-center justify-between bg-gray-50 dark:bg-slate-800/60 rounded-t-lg">
                            <span className="font-medium">Publicación en {label}</span>
                            {c.running && <span className="flex items-center gap-1.5 text-amber-600"><span className="inline-block w-3 h-3 rounded-full border-2 border-amber-500 border-t-transparent animate-spin" /> Publicando…</span>}
                            {c.state?.state === 'done' && <span className="text-green-600">✓ Listo</span>}
                            {c.state?.state === 'failed' && <span className="text-red-600">Con problemas</span>}
                        </div>
                        {c.state?.message && !c.running && (
                            <p className={`px-3 py-2 whitespace-pre-wrap ${c.state.state === 'failed' ? 'text-red-700 dark:text-red-300' : 'text-gray-600 dark:text-gray-300'}`}>{c.state.message}</p>
                        )}
                        {c.listings.length > 0 && (
                            <ul className="divide-y divide-gray-100 dark:divide-slate-800">
                                {c.listings.map((l) => (
                                    <li key={l.id} className="px-3 py-1.5 flex items-center justify-between gap-2">
                                        <span className="truncate">{key === 'site' ? 'Ficha del producto' : l.variant}</span>
                                        <span className="flex items-center gap-2 shrink-0">
                                            {l.error && key !== 'site' && <span className="text-red-500 max-w-[200px] truncate" title={l.error}>{l.error}</span>}
                                            <span className={`px-1.5 py-0.5 rounded ${l.external_id ? 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300' : l.status === 'error' ? 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300' : 'bg-gray-100 text-gray-600 dark:bg-slate-800 dark:text-gray-300'}`}>
                                                {l.external_id ? (l.status === 'live' ? 'Publicado' : l.status) : l.status === 'error' ? 'Error' : 'Pendiente'}
                                            </span>
                                            {l.url && <a href={l.url} target="_blank" rel="noopener noreferrer" className="text-brand-600 hover:underline">Ver</a>}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                ))}

                {(payload.open_questions || []).length > 0 && (
                    <div className="mb-4 rounded-lg border border-amber-200 dark:border-amber-900 bg-amber-50 dark:bg-amber-950/40 px-3 py-2 text-xs text-amber-900 dark:text-amber-200">
                        <p className="font-medium mb-1">Claude necesita confirmar</p>
                        <ul className="list-disc pl-4 space-y-0.5">{payload.open_questions.map((q, i) => <li key={i}>{q}</li>)}</ul>
                        <p className="mt-1 text-amber-700 dark:text-amber-400">Respóndele en el chat para que lo complete.</p>
                    </div>
                )}

                {tab === 'falabella' ? (
                    <p className="text-sm text-gray-500">Falabella se integrará más adelante.</p>
                ) : isOn(tab) ? (
                    <Issues section={issues(tab)} />
                ) : (
                    <p className="mb-4 rounded-lg bg-gray-50 dark:bg-slate-800/60 px-3 py-2 text-xs text-gray-500">
                        Esta plataforma está desactivada para este borrador: no se publicará ahí y sus avisos no bloquean la aprobación. Actívala arriba cuando quieras publicarla.
                    </p>
                )}

                {tab === 'product' && (draft.listings || []).length > 0 && (
                    <p className="mb-4 rounded-lg bg-blue-50 dark:bg-blue-950/40 border border-blue-100 dark:border-blue-900 px-3 py-2 text-xs text-blue-900 dark:text-blue-200">
                        Este producto ya está publicado. Los precios y el stock de lo ya publicado se cambian en <a href={route('stock.index')} className="underline">Stock → Precios</a>: aquí solo rigen para variantes nuevas.
                    </p>
                )}

                {tab === 'product' && (
                    <PhotosSection conversationId={conversationId} photos={photos} busy={locked} onChange={onDraftSaved} />
                )}

                {showEditor ? (
                    <>
                        {tab === 'product' && <ProductEditor payload={payload} onChange={setPayload} />}
                        {tab === 'site' && <SiteEditor payload={payload} onChange={setPayload} />}
                        {tab === 'mercadolibre' && <MercadoLibreEditor payload={payload} onChange={setPayload} context={draft.mercadolibre} onPickCategory={pickCategory} disabled={locked || saving} />}
                    </>
                ) : (
                    <>
                        {tab === 'product' && <ProductEditor payload={payload} onChange={setPayload} />}
                        {tab === 'site' && <SitePreview payload={payload} images={images} />}
                        {tab === 'mercadolibre' && <MercadoLibrePreview payload={payload} images={images} context={draft.mercadolibre} />}
                    </>
                )}
            </div>

            <div className="border-t border-gray-100 dark:border-slate-800 px-4 py-3 space-y-2">
                {error && <p className="text-xs text-red-600">{error}</p>}
                {draft.status === 'approved' && !dirty ? (
                    <div className="flex items-center justify-between gap-3">
                        <p className="text-xs text-green-700 dark:text-green-400">
                            ✓ Aprobado{draft.approved_by ? ` por ${draft.approved_by}` : ''}{draft.approved_at ? ` el ${new Date(draft.approved_at).toLocaleString('es-CL')}` : ''}
                        </p>
                        <div className="flex flex-wrap justify-end gap-2">
                            {targets.length > 1 && (
                                <button onClick={publishSelected} disabled={!draft.can_publish || anyPublishing || saving || locked}
                                    className="px-3 py-1.5 rounded-lg text-xs font-medium bg-gray-900 text-white hover:bg-black dark:bg-white dark:text-gray-900 disabled:opacity-40 disabled:cursor-not-allowed">
                                    Publicar en las {targets.length} activas
                                </button>
                            )}
                            {isOn('site') && (
                                <button onClick={() => publish('site')} disabled={!draft.can_publish || anyPublishing || saving || locked}
                                    className="px-3 py-1.5 rounded-lg text-xs font-medium bg-brand-500 text-white hover:bg-brand-600 disabled:opacity-40 disabled:cursor-not-allowed">
                                    {site.running ? 'Publicando…' : site.live > 0 ? 'Actualizar en el sitio' : targets.length > 1 ? 'Solo en el sitio' : 'Publicar en el sitio'}
                                </button>
                            )}
                            {isOn('mercadolibre') && (
                                <button onClick={() => publish('mercadolibre')} disabled={!draft.can_publish || anyPublishing || saving || locked}
                                    className="px-3 py-1.5 rounded-lg text-xs font-medium bg-[#3483fa] text-white hover:bg-[#2968c8] disabled:opacity-40 disabled:cursor-not-allowed">
                                    {ml.running ? 'Publicando…' : ml.live > 0 ? 'Completar / reintentar en Mercado Libre' : targets.length > 1 ? 'Solo en Mercado Libre' : 'Publicar en Mercado Libre'}
                                </button>
                            )}
                        </div>
                    </div>
                ) : dirty ? (
                    <div className="flex items-center justify-between gap-3">
                        <p className="text-xs text-amber-700 dark:text-amber-400">Tienes cambios sin guardar{draft.status === 'approved' ? ' (guardarlos quita la aprobación)' : ''}.</p>
                        <div className="flex gap-2">
                            <button onClick={() => setPayload(clone(draft.payload))} className="px-3 py-1.5 rounded-lg text-xs border border-gray-300 dark:border-slate-600">Descartar</button>
                            <button onClick={save} disabled={saving} className="px-3 py-1.5 rounded-lg text-xs bg-brand-500 text-white hover:bg-brand-600 disabled:opacity-50">{saving ? 'Guardando…' : 'Guardar cambios'}</button>
                        </div>
                    </div>
                ) : (
                    <div className="flex items-center justify-between gap-3">
                        <p className="text-xs text-gray-500 dark:text-gray-400">
                            {draft.approvable ? 'Revisa las vistas previas y aprueba cuando esté listo.' : 'Corrige lo marcado en rojo para poder aprobar.'}
                        </p>
                        <button onClick={approve} disabled={!draft.approvable || saving || locked}
                            className="px-4 py-1.5 rounded-lg text-sm font-medium bg-green-600 text-white hover:bg-green-700 disabled:opacity-40 disabled:cursor-not-allowed">
                            Aprobar borrador
                        </button>
                    </div>
                )}
            </div>
        </div>
    );
}
