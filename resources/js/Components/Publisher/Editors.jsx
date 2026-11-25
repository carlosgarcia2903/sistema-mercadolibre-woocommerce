import axios from 'axios';
import { useEffect, useState } from 'react';
import { AGE_GROUPS, GENDERS, errorMessage, slugify } from './utils';
import { Counter, Field, inputCls } from './ui';

const emptyVariant = { size: '', color: '', price: 0, channel_prices: { mercadolibre: null }, stock: null, sku: null };

export function ProductEditor({ payload, onChange }) {
    const p = payload.product || {};
    const set = (patch) => onChange({ ...payload, product: { ...p, ...patch } });
    const variants = p.variants || [];

    const setVariant = (i, patch) => set({ variants: variants.map((v, idx) => (idx === i ? { ...v, ...patch } : v)) });
    const num = (v) => (v === '' ? null : Number(v));

    return (
        <div className="space-y-4">
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <Field label="Nombre"><input className={inputCls} value={p.name || ''} onChange={(e) => set({ name: e.target.value })} /></Field>
                <Field label="Marca"><input className={inputCls} value={p.brand || ''} onChange={(e) => set({ brand: e.target.value || null })} /></Field>
                <Field label="Material" hint="Solo si es un dato confirmado.">
                    <input className={inputCls} value={p.material || ''} onChange={(e) => set({ material: e.target.value || null })} />
                </Field>
                <div className="grid grid-cols-2 gap-3">
                    <Field label="Género">
                        <select className={inputCls} value={p.gender || ''} onChange={(e) => set({ gender: e.target.value || null })}>
                            <option value="">—</option>
                            {Object.entries(GENDERS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                        </select>
                    </Field>
                    <Field label="Edad">
                        <select className={inputCls} value={p.age_group || ''} onChange={(e) => set({ age_group: e.target.value || null })}>
                            <option value="">—</option>
                            {Object.entries(AGE_GROUPS).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                        </select>
                    </Field>
                </div>
            </div>
            <Field label="Descripción base">
                <textarea className={inputCls} rows={3} value={p.description || ''} onChange={(e) => set({ description: e.target.value })} />
            </Field>

            <div>
                <p className="text-xs font-medium text-gray-500 dark:text-gray-400 mb-1">Variantes (talla + color) y precios</p>
                <p className="text-[11px] text-gray-400 mb-2">Cada plataforma cobra comisiones distintas: fija el precio de cada una. Si dejas el de Mercado Libre vacío, se usa el del sitio.</p>
                <div className="grid grid-cols-[1fr_1fr_95px_115px_70px_auto] gap-2 text-[10px] uppercase tracking-wide text-gray-400 mb-1">
                    <span>Talla</span><span>Color</span><span>Precio sitio</span><span>Precio Mercado Libre</span><span>Stock</span><span />
                </div>
                <div className="space-y-2">
                    {variants.map((v, i) => (
                        <div key={i} className="grid grid-cols-[1fr_1fr_95px_115px_70px_auto] gap-2 items-center">
                            <input className={inputCls} placeholder="Talla" value={v.size || ''} onChange={(e) => setVariant(i, { size: e.target.value || null })} />
                            <input className={inputCls} placeholder="Color" value={v.color || ''} onChange={(e) => setVariant(i, { color: e.target.value || null })} />
                            <input className={inputCls} type="number" min="0" placeholder="Sitio" value={v.price ?? ''} onChange={(e) => setVariant(i, { price: Math.round(Number(e.target.value)) || 0 })} />
                            <input className={inputCls} type="number" min="0" placeholder={v.price ? `= ${v.price}` : 'Igual al sitio'} value={v.channel_prices?.mercadolibre ?? ''}
                                onChange={(e) => setVariant(i, { channel_prices: { ...(v.channel_prices || {}), mercadolibre: e.target.value === '' ? null : Math.round(Number(e.target.value)) } })} />
                            <input className={inputCls} type="number" min="0" placeholder="Stock" value={v.stock ?? ''} onChange={(e) => setVariant(i, { stock: num(e.target.value) })} />
                            <button onClick={() => set({ variants: variants.filter((_, idx) => idx !== i) })} className="text-gray-400 hover:text-red-500 px-1" title="Quitar">✕</button>
                        </div>
                    ))}
                </div>
                <button onClick={() => set({ variants: [...variants, { ...emptyVariant }] })} className="mt-2 text-xs text-brand-600 hover:underline">+ Agregar variante</button>
            </div>
        </div>
    );
}

export function SiteEditor({ payload, onChange }) {
    const s = payload.channels?.site || {};
    const name = payload.product?.name || '';
    const set = (patch) => onChange({ ...payload, channels: { ...payload.channels, site: { ...s, ...patch } } });
    const faq = s.faq || [];

    return (
        <div className="space-y-4">
            <Field label="Palabra clave principal"><input className={inputCls} value={s.focus_keyword || ''} onChange={(e) => set({ focus_keyword: e.target.value })} /></Field>
            <Field label="Título SEO" counter={<Counter value={s.seo_title} ideal={60} />}>
                <input className={inputCls} value={s.seo_title || ''} onChange={(e) => set({ seo_title: e.target.value })} />
                {name && !s.seo_title && <button type="button" onClick={() => set({ seo_title: name.slice(0, 60) })} className="mt-1 text-[11px] text-brand-600 hover:underline">Usar el nombre del producto</button>}
            </Field>
            <Field label="Meta description" counter={<Counter value={s.meta_description} ideal={160} />}>
                <textarea className={inputCls} rows={2} value={s.meta_description || ''} onChange={(e) => set({ meta_description: e.target.value })} />
            </Field>
            <Field label="Slug (URL)" hint="Minúsculas, sin tildes, con guiones. Una vez publicado no cambia.">
                <input className={inputCls} value={s.slug || ''} onChange={(e) => set({ slug: e.target.value })} />
                {name && !s.slug && <button type="button" onClick={() => set({ slug: slugify(name) })} className="mt-1 text-[11px] text-brand-600 hover:underline">Generar desde el nombre</button>}
            </Field>
            <Field label="Descripción (HTML simple: h2, p, ul, li, strong)">
                <textarea className={`${inputCls} font-mono text-xs`} rows={8} value={s.description_html || ''} onChange={(e) => set({ description_html: e.target.value })} />
            </Field>
            <Field label="Puntos destacados (uno por línea)">
                <textarea className={inputCls} rows={4} value={(s.bullets || []).join('\n')} onChange={(e) => set({ bullets: e.target.value.split('\n').filter((l) => l.trim() !== '') })} />
            </Field>
            <div>
                <p className="text-xs font-medium text-gray-500 dark:text-gray-400 mb-2">Preguntas frecuentes</p>
                <div className="space-y-2">
                    {faq.map((f, i) => (
                        <div key={i} className="rounded-lg border border-gray-200 dark:border-slate-700 p-2 space-y-1.5">
                            <input className={inputCls} placeholder="Pregunta" value={f.question} onChange={(e) => set({ faq: faq.map((x, idx) => (idx === i ? { ...x, question: e.target.value } : x)) })} />
                            <textarea className={inputCls} rows={2} placeholder="Respuesta" value={f.answer} onChange={(e) => set({ faq: faq.map((x, idx) => (idx === i ? { ...x, answer: e.target.value } : x)) })} />
                            <button onClick={() => set({ faq: faq.filter((_, idx) => idx !== i) })} className="text-xs text-gray-400 hover:text-red-500">Quitar</button>
                        </div>
                    ))}
                </div>
                <button onClick={() => set({ faq: [...faq, { question: '', answer: '' }] })} className="mt-2 text-xs text-brand-600 hover:underline">+ Agregar pregunta</button>
            </div>
        </div>
    );
}

/** Busca categorías de la plataforma por texto («body bebé algodón») y devuelve la elegida. */
function CategoryPicker({ channel, current, onPick, disabled }) {
    const [q, setQ] = useState('');
    const [rows, setRows] = useState(null);
    const [error, setError] = useState(null);

    useEffect(() => {
        if (q.trim().length < 3) { setRows(null); setError(null); return; }
        const t = setTimeout(async () => {
            try {
                const { data } = await axios.get(route('publisher.categories', channel), { params: { q } });
                setRows(data.data);
                setError(null);
            } catch (e) {
                setRows(null);
                setError(errorMessage(e));
            }
        }, 400);
        return () => clearTimeout(t);
    }, [q]);

    return (
        <div className="space-y-2">
            <input className={`${inputCls} bg-gray-50 dark:bg-slate-800/60`} readOnly value={current || 'Sin categoría: búscala abajo'} />
            <input className={inputCls} value={q} disabled={disabled} onChange={(e) => setQ(e.target.value)} placeholder="Buscar categoría: «body bebé algodón», «pijama niña»…" />
            {error && <p className="text-xs text-red-600">{error}</p>}
            {rows && rows.length === 0 && <p className="text-xs text-gray-400">Sin resultados: prueba con otras palabras.</p>}
            {rows && rows.length > 0 && (
                <ul className="rounded-lg border border-gray-200 dark:border-slate-700 divide-y divide-gray-100 dark:divide-slate-800">
                    {rows.map((c) => (
                        <li key={c.id}>
                            <button type="button" onClick={() => { onPick(c); setQ(''); setRows(null); }} className="w-full text-left px-3 py-2 text-xs hover:bg-gray-50 dark:hover:bg-slate-800">
                                <span className="font-medium">{c.name}</span> <span className="text-gray-400">{c.path} · {c.id}</span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

const LISTING_TYPES = { gold_special: 'Clásica (gold_special)', gold_pro: 'Premium (gold_pro)', free: 'Gratuita (free)' };

export function MercadoLibreEditor({ payload, onChange, context, onPickCategory, disabled }) {
    const m = payload.channels?.mercadolibre || {};
    const set = (patch) => onChange({ ...payload, channels: { ...payload.channels, mercadolibre: { ...m, ...patch } } });
    const attrs = m.attributes || [];
    const defs = context?.attributes || [];
    const max = context?.rules?.max_title_length ?? 60;

    const current = (id) => attrs.find((a) => a.id === id);
    const setAttr = (id, patch) => {
        const entry = { id, value_id: null, value_name: null, ...(current(id) || {}), ...patch };
        const empty = !entry.value_id && !(entry.value_name || '').trim();
        set({ attributes: empty ? attrs.filter((a) => a.id !== id) : current(id) ? attrs.map((a) => (a.id === id ? entry : a)) : [...attrs, entry] });
    };

    const known = new Set(defs.map((d) => d.id));
    const extras = attrs.filter((a) => !known.has(a.id));

    return (
        <div className="space-y-4">
            <Field label="Título (family_name)" counter={<Counter value={m.family_name} max={max} />}>
                <input className={inputCls} value={m.family_name || ''} onChange={(e) => set({ family_name: e.target.value })} />
            </Field>
            <Field label="Categoría de Mercado Libre" hint="Se busca entre las categorías reales de Mercado Libre. Al elegir una se cargan sus atributos obligatorios (y se guarda lo que ya escribiste).">
                <CategoryPicker channel="mercadolibre" disabled={disabled} onPick={onPickCategory}
                    current={m.category_id ? `${context?.rules?.path || ''} (${m.category_id})` : null} />
            </Field>
            <Field label="Tipo de publicación">
                <select className={inputCls} value={m.listing_type_id || 'gold_special'} onChange={(e) => set({ listing_type_id: e.target.value })}>
                    {Object.entries(LISTING_TYPES).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    {!LISTING_TYPES[m.listing_type_id] && m.listing_type_id && <option value={m.listing_type_id}>{m.listing_type_id}</option>}
                </select>
            </Field>

            <div>
                <p className="text-xs font-medium text-gray-500 dark:text-gray-400 mb-2">Atributos</p>
                <div className="space-y-2">
                    {defs.map((d) => {
                        const a = current(d.id);
                        const isList = d.type === 'list' && d.values.length > 0;
                        return (
                            <div key={d.id} className="grid grid-cols-[130px_1fr] gap-2 items-center">
                                <label className="text-xs text-gray-600 dark:text-gray-300">
                                    {d.name}{(d.required || d.conditional) && <span className="text-red-500"> *</span>}
                                    {d.conditional && <span className="block text-[10px] text-gray-400">o su motivo</span>}
                                </label>
                                {isList ? (
                                    <select className={inputCls} value={a?.value_id || ''} onChange={(e) => setAttr(d.id, { value_id: e.target.value || null, value_name: null })}>
                                        <option value="">—</option>
                                        {d.values.map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
                                    </select>
                                ) : (
                                    <input className={inputCls} value={a?.value_name || ''} onChange={(e) => setAttr(d.id, { value_name: e.target.value, value_id: null })} />
                                )}
                            </div>
                        );
                    })}
                    {extras.map((a) => (
                        <div key={a.id} className="grid grid-cols-[130px_1fr_auto] gap-2 items-center">
                            <span className="text-xs text-amber-600">{a.id}</span>
                            <span className="text-xs text-gray-500 truncate">{a.value_name || a.value_id}</span>
                            <button onClick={() => set({ attributes: attrs.filter((x) => x.id !== a.id) })} className="text-gray-400 hover:text-red-500 px-1" title="Quitar">✕</button>
                        </div>
                    ))}
                </div>
                <p className="text-[11px] text-gray-400 mt-1">Talla y color salen de las variantes. Los marcados con * son obligatorios.</p>
            </div>

            <Field label="Descripción (texto plano)">
                <textarea className={inputCls} rows={7} value={m.description || ''} onChange={(e) => set({ description: e.target.value })} />
            </Field>
        </div>
    );
}
