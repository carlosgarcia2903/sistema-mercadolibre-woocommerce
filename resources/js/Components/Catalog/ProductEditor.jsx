import BankGrid from '@/Components/Catalog/BankGrid';
import { router } from '@inertiajs/react';
import { Reorder } from 'framer-motion';
import { useEffect, useRef, useState } from 'react';

export const fmt = (n) =>
    new Intl.NumberFormat('es-CL', { style: 'currency', currency: 'CLP', maximumFractionDigits: 0 }).format(n || 0);

export const inputCls =
    'w-full rounded-lg border-gray-300 dark:border-slate-700 dark:bg-slate-800 dark:text-gray-100 text-sm';
export const labelCls = 'block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1';

export const statusStyle = {
    draft: 'bg-gray-100 text-gray-700 dark:bg-slate-800 dark:text-gray-300',
    active: 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300',
    archived: 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300',
};


export function ProductEditor({ product, options, errors, onClose }) {
    const [tab, setTab] = useState('datos');

    function setStatus(status) {
        router.patch(route('catalog.products.status', product.id), { status }, { preserveScroll: true, preserveState: true });
    }

    return (
        <div className="bg-white dark:bg-slate-900 text-gray-800 dark:text-gray-100">
            <div className="flex items-center justify-between gap-3 px-6 py-4 border-b border-gray-100 dark:border-slate-800">
                <div className="flex items-center gap-3 min-w-0">
                    <h3 className="font-semibold truncate">{product.name}</h3>
                    <span className={`shrink-0 text-xs px-2 py-0.5 rounded ${statusStyle[product.status] || statusStyle.draft}`}>
                        {options.statuses[product.status] || product.status}
                    </span>
                </div>
                <div className="flex items-center gap-3 shrink-0">
                    {product.status === 'active' ? (
                        <button onClick={() => setStatus('draft')} className="text-xs px-3 py-1.5 rounded-lg border border-amber-300 text-amber-700 hover:bg-amber-50 dark:hover:bg-slate-800">Desactivar</button>
                    ) : (
                        <button onClick={() => setStatus('active')} className="text-xs px-3 py-1.5 rounded-lg bg-green-600 text-white hover:bg-green-700">Activar en el sitio</button>
                    )}
                    <button onClick={onClose} className="text-gray-400 hover:text-gray-600 text-lg" title="Cerrar">✕</button>
                </div>
            </div>
            <div className="flex gap-1 px-6 pt-3 border-b border-gray-100 dark:border-slate-800">
                {[
                    ['datos', 'Datos y SEO'],
                    ['sitio', 'Contenido del sitio'],
                    ['fotos', `Fotos (${product.images.length})`],
                    ['variantes', `Variantes (${product.variants.length})`],
                ].map(([key, label]) => (
                    <button
                        key={key}
                        onClick={() => setTab(key)}
                        className={`px-3 py-2 text-sm -mb-px border-b-2 ${
                            tab === key
                                ? 'border-brand-500 text-brand-600 font-medium'
                                : 'border-transparent text-gray-500 hover:text-gray-700 dark:hover:text-gray-300'
                        }`}
                    >
                        {label}
                    </button>
                ))}
            </div>
            <div className="p-6 max-h-[70vh] overflow-y-auto">
                {tab === 'datos' && <DataTab product={product} options={options} errors={errors} onDeleted={onClose} />}
                {tab === 'sitio' && <SiteContentTab product={product} options={options} errors={errors} />}
                {tab === 'fotos' && <PhotosTab product={product} options={options} errors={errors} />}
                {tab === 'variantes' && <VariantsTab product={product} errors={errors} />}
            </div>
        </div>
    );
}

function SiteContentTab({ product, options, errors }) {
    const init = () => ({
        categories: (product.categories || []).map((c) => ({ ...c })),
        description_html: product.description_html || '',
        focus_keyword: product.focus_keyword || '',
        bullets: [...(product.bullets || [])],
        faq: (product.faq || []).map((f) => ({ ...f })),
    });
    const [form, setForm] = useState(init);
    const [newCat, setNewCat] = useState('');
    const [saving, setSaving] = useState(false);
    const set = (k, v) => setForm((f) => ({ ...f, [k]: v }));
    const err = (k) => errors?.[k] && <p className="text-xs text-red-500 mt-1">{errors[k]}</p>;

    function addCategory(name) {
        const n = name.trim();
        if (!n || form.categories.some((c) => c.name.toLowerCase() === n.toLowerCase())) return setNewCat('');
        set('categories', [...form.categories, { name: n }]);
        setNewCat('');
    }

    function save(e) {
        e.preventDefault();
        setSaving(true);
        // El formulario de actualización exige nombre y estado, y regenera el slug si falta: se envían los actuales.
        router.patch(route('catalog.products.update', product.id), { name: product.name, status: product.status, slug: product.slug, ...form }, {
            preserveScroll: true, preserveState: true, onFinish: () => setSaving(false),
        });
    }

    return (
        <form onSubmit={save} className="space-y-5">
            <div>
                <label className={labelCls}>Categorías</label>
                <div className="flex flex-wrap gap-1.5 mb-2">
                    {form.categories.length === 0 && <span className="text-xs text-gray-400">Sin categorías</span>}
                    {form.categories.map((c) => (
                        <span key={c.name} className="inline-flex items-center gap-1 text-xs px-2 py-1 rounded-full bg-violet-50 text-violet-700 dark:bg-slate-800 dark:text-violet-300">
                            {c.name}
                            <button type="button" onClick={() => set('categories', form.categories.filter((x) => x.name !== c.name))} className="hover:text-red-500" title="Quitar">✕</button>
                        </span>
                    ))}
                </div>
                <div className="flex gap-2">
                    <input list="catalog-categories" className={inputCls} value={newCat} onChange={(e) => setNewCat(e.target.value)}
                        onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); addCategory(newCat); } }} placeholder="Elige una existente o escribe una nueva y Enter" />
                    <datalist id="catalog-categories">{(options.categoryOptions || []).map((c) => <option key={c} value={c} />)}</datalist>
                    <button type="button" onClick={() => addCategory(newCat)} className="px-3 rounded-lg border border-gray-300 dark:border-slate-600 text-sm">Agregar</button>
                </div>
                {err('categories.0.name')}
                <p className="text-[11px] text-gray-400 mt-1">Si escribes una que no existe, se crea. Su URL, descripción, SEO y orden se editan en <a href={route('categories.index')} className="underline">Categorías</a>.</p>
            </div>

            <div>
                <label className={labelCls}>Palabra clave principal (SEO)</label>
                <input className={inputCls} value={form.focus_keyword} onChange={(e) => set('focus_keyword', e.target.value)} />
            </div>

            <div>
                <label className={labelCls}>Descripción de la ficha (HTML simple: h2, p, ul, li, strong)</label>
                <textarea className={`${inputCls} font-mono text-xs`} rows={10} value={form.description_html} onChange={(e) => set('description_html', e.target.value)} />
                <p className="text-[11px] text-gray-400 mt-1">Se limpia al guardar: sin scripts ni estilos. Si la dejas vacía, el sitio usa la descripción en texto de «Datos y SEO».</p>
                {err('description_html')}
            </div>

            <div>
                <label className={labelCls}>Puntos destacados</label>
                <div className="space-y-2">
                    {form.bullets.map((b, i) => (
                        <div key={i} className="flex gap-2">
                            <input className={inputCls} value={b} onChange={(e) => set('bullets', form.bullets.map((x, j) => (j === i ? e.target.value : x)))} />
                            <button type="button" onClick={() => set('bullets', form.bullets.filter((_, j) => j !== i))} className="px-2 text-gray-400 hover:text-red-500" title="Quitar">✕</button>
                        </div>
                    ))}
                    <button type="button" onClick={() => set('bullets', [...form.bullets, ''])} className="text-sm text-brand-600">＋ Agregar punto</button>
                </div>
            </div>

            <div>
                <label className={labelCls}>Preguntas frecuentes</label>
                <div className="space-y-3">
                    {form.faq.map((f, i) => (
                        <div key={i} className="rounded-lg border border-gray-200 dark:border-slate-700 p-3 space-y-2">
                            <input className={inputCls} placeholder="Pregunta" value={f.question} onChange={(e) => set('faq', form.faq.map((x, j) => (j === i ? { ...x, question: e.target.value } : x)))} />
                            <textarea className={inputCls} rows={2} placeholder="Respuesta" value={f.answer} onChange={(e) => set('faq', form.faq.map((x, j) => (j === i ? { ...x, answer: e.target.value } : x)))} />
                            <button type="button" onClick={() => set('faq', form.faq.filter((_, j) => j !== i))} className="text-xs text-red-500">Quitar pregunta</button>
                        </div>
                    ))}
                    <button type="button" onClick={() => set('faq', [...form.faq, { question: '', answer: '' }])} className="text-sm text-brand-600">＋ Agregar pregunta</button>
                </div>
            </div>

            <div className="flex justify-end">
                <button type="submit" disabled={saving} className="px-5 py-2 rounded-lg bg-brand-500 text-white text-sm font-medium hover:bg-brand-600 disabled:opacity-50">
                    {saving ? 'Guardando…' : 'Guardar contenido'}
                </button>
            </div>
        </form>
    );
}

function Counter({ value, ideal }) {
    const len = (value || '').length;
    const over = len > ideal;
    return <span className={`text-[11px] ${over ? 'text-amber-600' : 'text-gray-400'}`}>{len}/{ideal}</span>;
}

function DataTab({ product, options, errors, onDeleted }) {
    const pick = (p) => ({
        name: p.name || '',
        brand: p.brand || '',
        material: p.material || '',
        gender: p.gender || '',
        age_group: p.age_group || '',
        status: p.status || 'draft',
        sku: p.sku || '',
        description: p.description || '',
        seo_title: p.seo_title || '',
        seo_description: p.seo_description || '',
        slug: p.slug || '',
    });
    const [form, setForm] = useState(pick(product));
    const [saving, setSaving] = useState(false);
    const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.value }));

    function save(e) {
        e.preventDefault();
        setSaving(true);
        router.patch(route('catalog.products.update', product.id), form, {
            preserveScroll: true,
            preserveState: true,
            onFinish: () => setSaving(false),
        });
    }

    function remove() {
        if (!confirm(`¿Eliminar «${product.name}» con sus fotos y variantes? No se puede deshacer.`)) return;
        router.delete(route('catalog.products.destroy', product.id), { preserveScroll: true, onSuccess: onDeleted });
    }

    const err = (k) => errors?.[k] && <p className="text-xs text-red-500 mt-1">{errors[k]}</p>;

    return (
        <form onSubmit={save} className="space-y-5">
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div className="sm:col-span-2">
                    <label className={labelCls}>Nombre</label>
                    <input className={inputCls} value={form.name} onChange={set('name')} required />
                    {err('name')}
                </div>
                <div>
                    <label className={labelCls}>Marca</label>
                    <input className={inputCls} value={form.brand} onChange={set('brand')} />
                </div>
                <div>
                    <label className={labelCls}>Material</label>
                    <input className={inputCls} value={form.material} onChange={set('material')} placeholder="Ej: 100% algodón" />
                </div>
                <div>
                    <label className={labelCls}>Género</label>
                    <select className={inputCls} value={form.gender} onChange={set('gender')}>
                        <option value="">—</option>
                        {Object.entries(options.genders).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </select>
                    {err('gender')}
                </div>
                <div>
                    <label className={labelCls}>Edad</label>
                    <select className={inputCls} value={form.age_group} onChange={set('age_group')}>
                        <option value="">—</option>
                        {Object.entries(options.ageGroups).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </select>
                </div>
                <div>
                    <label className={labelCls}>Estado</label>
                    <select className={inputCls} value={form.status} onChange={set('status')}>
                        {Object.entries(options.statuses).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </select>
                </div>
                <div>
                    <label className={labelCls}>SKU base</label>
                    <input className={inputCls} value={form.sku} onChange={set('sku')} />
                </div>
                <div className="sm:col-span-2">
                    <label className={labelCls}>Descripción</label>
                    <textarea className={inputCls} rows={5} value={form.description} onChange={set('description')} />
                </div>
            </div>

            <div className="rounded-xl bg-gray-50 dark:bg-slate-800/60 p-4 space-y-3">
                <p className="text-sm font-medium">SEO del sitio web</p>
                <div>
                    <div className="flex justify-between"><label className={labelCls}>Título SEO</label><Counter value={form.seo_title} ideal={60} /></div>
                    <input className={inputCls} value={form.seo_title} onChange={set('seo_title')} />
                </div>
                <div>
                    <div className="flex justify-between"><label className={labelCls}>Meta description</label><Counter value={form.seo_description} ideal={160} /></div>
                    <textarea className={inputCls} rows={2} value={form.seo_description} onChange={set('seo_description')} />
                    {err('seo_description')}
                </div>
                <div>
                    <label className={labelCls}>Slug (URL)</label>
                    <input className={inputCls} value={form.slug} onChange={set('slug')} />
                    {err('slug')}
                </div>
            </div>

            {product.woo && (
                <div className="rounded-xl border border-gray-200 dark:border-slate-700 p-4 text-xs text-gray-600 dark:text-gray-300 space-y-1">
                    <p className="text-sm font-medium text-gray-800 dark:text-gray-100">Origen: WooCommerce</p>
                    <p>ID en WooCommerce: <b>{product.woo.id}</b> · estado allá: <b>{product.woo.status}</b>{product.woo.stock_status ? <> · disponibilidad: <b>{product.woo.stock_status}</b></> : null}</p>
                    {product.woo.permalink && <p>Dirección anterior: <a href={product.woo.permalink} target="_blank" rel="noreferrer" className="underline break-all">{product.woo.permalink}</a></p>}
                    {product.woo.tags?.length > 0 && <p>Etiquetas: {product.woo.tags.join(', ')}</p>}
                    {product.woo.imported_at && <p>Importado el {new Date(product.woo.imported_at).toLocaleString('es-CL')}</p>}
                </div>
            )}

            <div className="flex items-center justify-between">
                <button type="button" onClick={remove} className="text-sm text-red-500 hover:text-red-600">Eliminar producto</button>
                <button
                    type="submit"
                    disabled={saving}
                    className="px-5 py-2 rounded-lg bg-brand-500 text-white text-sm font-medium hover:bg-brand-600 disabled:opacity-50"
                >
                    {saving ? 'Guardando…' : 'Guardar'}
                </button>
            </div>
        </form>
    );
}

function PhotosTab({ product, options, errors }) {
    const [items, setItems] = useState(product.images);
    const [uploading, setUploading] = useState(false);
    const fileRef = useRef(null);
    const [uploadColor, setUploadColor] = useState('');
    const [bank, setBank] = useState(false);
    const [chosen, setChosen] = useState([]);

    function addFromBank() {
        setUploading(true);
        router.post(route('catalog.images.from-bank', product.id), { paths: chosen, color: uploadColor }, {
            preserveScroll: true, preserveState: true,
            onSuccess: () => { setChosen([]); setBank(false); },
            onFinish: () => setUploading(false),
        });
    }
    const colors = (product.colors || []).map((c) => c.name);

    useEffect(() => setItems(product.images), [product.images]);

    function upload(files) {
        if (!files.length) return;
        setUploading(true);
        router.post(route('catalog.images.store', product.id), { images: Array.from(files), color: uploadColor }, {
            forceFormData: true,
            preserveScroll: true,
            preserveState: true,
            onFinish: () => {
                setUploading(false);
                if (fileRef.current) fileRef.current.value = '';
            },
        });
    }

    function persistOrder() {
        const ids = items.map((i) => i.id);
        if (ids.join() === product.images.map((i) => i.id).join()) return;
        router.post(route('catalog.images.reorder', product.id), { image_ids: ids }, { preserveScroll: true, preserveState: true });
    }

    function remove(id) {
        if (!confirm('¿Eliminar esta foto?')) return;
        router.delete(route('catalog.images.destroy', id), { preserveScroll: true, preserveState: true });
    }

    function saveAlt(id, alt, original) {
        if ((alt || '') === (original || '')) return;
        router.patch(route('catalog.images.update', id), { alt_text: alt }, { preserveScroll: true, preserveState: true });
    }

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-3">
                {colors.length > 0 && (
                    <select className={`${inputCls} !w-auto`} value={uploadColor} onChange={(e) => setUploadColor(e.target.value)}>
                        <option value="">Fotos generales (sin color)</option>
                        {colors.map((c) => <option key={c} value={c}>Fotos del color {c}</option>)}
                    </select>
                )}
                <input ref={fileRef} type="file" multiple accept="image/jpeg,image/png,image/webp" onChange={(e) => upload(e.target.files)} className="text-sm" disabled={uploading || product.images.length >= options.maxImages} />
                <span className="text-xs text-gray-500 dark:text-gray-400">
                    {uploading ? 'Subiendo…' : `${product.images.length}/${options.maxImages} fotos · mínimo ${options.minSide}x${options.minSide} px · se guardan como JPG (máx. 2000 px)`}
                </span>
            </div>
            <button type="button" onClick={() => setBank(!bank)} className="px-3 py-1.5 rounded-lg border border-gray-300 dark:border-slate-600 text-sm">
                {bank ? 'Cerrar el banco' : '🖼️ Elegir del banco de imágenes'}
            </button>
            {errors?.images && <p className="text-sm text-red-500">{errors.images}</p>}

            {bank && (
                <div className="rounded-xl bg-gray-50 dark:bg-slate-800/60 p-3 space-y-3">
                    <BankGrid
                        renderItem={(img) => {
                            const on = chosen.includes(img.path);
                            return (
                                <button type="button" key={img.path} title={`${img.name}${img.color ? ` · ${img.color}` : ''}`}
                                    onClick={() => setChosen(on ? chosen.filter((x) => x !== img.path) : [...chosen, img.path])}
                                    className={`rounded-lg overflow-hidden border-2 ${on ? 'border-violet-600' : 'border-transparent'}`}>
                                    <img src={img.url} alt={img.name} loading="lazy" className="w-full aspect-square object-cover" />
                                </button>
                            );
                        }}
                    />
                    <button type="button" onClick={addFromBank} disabled={!chosen.length || uploading} className="px-4 py-2 rounded-lg bg-violet-600 text-white text-sm font-medium disabled:opacity-50">
                        Agregar {chosen.length || ''} al producto{uploadColor ? ` (color ${uploadColor})` : ''}
                    </button>
                </div>
            )}

            {items.length === 0 ? (
                <p className="text-sm text-gray-500 dark:text-gray-400">Aún no hay fotos. La primera será la principal en todos los canales.</p>
            ) : (
                <>
                    <p className="text-xs text-gray-500 dark:text-gray-400">Arrastra para ordenar. La primera es la foto principal.</p>
                    <Reorder.Group axis="x" values={items} onReorder={setItems} className="flex flex-wrap gap-3">
                        {items.map((img, idx) => (
                            <Reorder.Item key={img.id} value={img} onDragEnd={persistOrder} className="w-36 cursor-grab active:cursor-grabbing">
                                <div className="relative rounded-lg overflow-hidden border border-gray-200 dark:border-slate-700">
                                    <img src={img.url} alt={img.alt_text || ''} className="w-36 h-36 object-cover pointer-events-none" />
                                    {idx === 0 && <span className="absolute left-1 top-1 text-[10px] px-1.5 py-0.5 rounded bg-brand-500 text-white">Principal</span>}
                                    <button onClick={() => remove(img.id)} className="absolute right-1 top-1 w-6 h-6 rounded-full bg-black/60 text-white text-xs hover:bg-red-600" title="Eliminar">✕</button>
                                </div>
                                {colors.length > 0 && (
                                    <select
                                        value={img.color || ''}
                                        onChange={(e) => router.patch(route('catalog.images.update', img.id), { color: e.target.value }, { preserveScroll: true, preserveState: true })}
                                        className={`${inputCls} mt-1 !text-xs`}
                                    >
                                        <option value="">Sin color</option>
                                        {colors.map((c) => <option key={c} value={c}>{c}</option>)}
                                    </select>
                                )}
                                <input
                                    key={img.alt_text}
                                    defaultValue={img.alt_text || ''}
                                    onBlur={(e) => saveAlt(img.id, e.target.value, img.alt_text)}
                                    placeholder="Texto alternativo (SEO)"
                                    className={`${inputCls} mt-1 !text-xs`}
                                />
                                <p className="text-[10px] text-gray-400 mt-0.5">{img.width}x{img.height}</p>
                            </Reorder.Item>
                        ))}
                    </Reorder.Group>
                </>
            )}
        </div>
    );
}

const emptyVariant = { size: '', color: '', sku: '', ean: '', sale_price: '', stock: 0 };

function VariantsTab({ product, errors }) {
    const [adding, setAdding] = useState(emptyVariant);

    function add(e) {
        e.preventDefault();
        router.post(route('catalog.variants.store', product.id), adding, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => setAdding(emptyVariant),
        });
    }

    return (
        <div className="space-y-4">
            {errors?.size && <p className="text-sm text-red-500">{errors.size}</p>}
            {errors?.ean && <p className="text-sm text-red-500">{errors.ean}</p>}
            {errors?.sale_price && <p className="text-sm text-red-500">{errors.sale_price}</p>}
            {errors?.stock && <p className="text-sm text-red-500">{errors.stock}</p>}

            <ColorsBlock product={product} />

            <div className="overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="text-left text-xs text-gray-500 dark:text-gray-400">
                            <th className="pb-2 pr-2">Talla</th>
                            <th className="pb-2 pr-2">Color</th>
                            <th className="pb-2 pr-2">SKU</th>
                            <th className="pb-2 pr-2">Código de barras</th>
                            <th className="pb-2 pr-2">Precio</th>
                            <th className="pb-2 pr-2">Stock</th>
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        {product.variants.map((v) => (
                            <VariantRow key={v.id} variant={v} />
                        ))}
                        <tr>
                            <td colSpan={7} className="pt-3 text-xs font-medium text-gray-500 dark:text-gray-400">Agregar variante</td>
                        </tr>
                        <tr>
                            <VariantCells value={adding} onChange={setAdding} />
                            <td className="py-1">
                                <button onClick={add} className="px-3 py-1.5 rounded-lg bg-brand-500 text-white text-xs font-medium hover:bg-brand-600">Agregar</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p className="text-xs text-gray-500 dark:text-gray-400">
                Cada combinación talla + color es una variante. En Mercado Libre cada una se publica como un ítem propio. El costo se sigue ingresando en Inventario.
            </p>
        </div>
    );
}

function ColorsBlock({ product }) {
    const [name, setName] = useState('');
    const opts = { preserveScroll: true, preserveState: true };

    function add(e) {
        e.preventDefault();
        if (name.trim()) router.post(route('catalog.colors.store', product.id), { color: name }, { ...opts, onSuccess: () => setName('') });
    }

    return (
        <div className="rounded-xl bg-gray-50 dark:bg-slate-800/60 p-4 space-y-3">
            <p className="text-sm font-medium">Colores (los puntitos del sitio)</p>
            {(product.colors || []).length > 0 && (
                <div className="flex flex-wrap gap-3">
                    {product.colors.map((c) => (
                        <label key={c.name + c.hex} className="flex items-center gap-1.5 text-xs">
                            <input
                                type="color"
                                defaultValue={c.hex || '#cccccc'}
                                onBlur={(e) => e.target.value.toUpperCase() !== (c.hex || '#CCCCCC').toUpperCase() && router.patch(route('catalog.colors.hex', product.id), { color: c.name, hex: e.target.value }, opts)}
                                className="w-8 h-8 rounded-full border-0 bg-transparent cursor-pointer"
                            />
                            {c.name}
                        </label>
                    ))}
                </div>
            )}
            <form onSubmit={add} className="flex gap-2">
                <input className={`${inputCls} sm:max-w-xs`} value={name} onChange={(e) => setName(e.target.value)} placeholder="Nuevo color, ej: Naranjo" />
                <button type="submit" className="px-3 rounded-lg border border-gray-300 dark:border-slate-600 text-sm">Agregar color</button>
            </form>
            <p className="text-[11px] text-gray-400">Se crea con las mismas tallas y precios, sin stock. Las fotos de cada color se asignan en la pestaña Fotos.</p>
        </div>
    );
}

function VariantCells({ value, onChange }) {
    const set = (k) => (e) => onChange({ ...value, [k]: e.target.value });
    const cell = 'py-1 pr-2';
    return (
        <>
            <td className={cell}><input className={`${inputCls} w-24`} value={value.size} onChange={set('size')} placeholder="3-6 m" /></td>
            <td className={cell}><input className={`${inputCls} w-24`} value={value.color} onChange={set('color')} placeholder="Blanco" /></td>
            <td className={cell}><input className={`${inputCls} w-28`} value={value.sku} onChange={set('sku')} /></td>
            <td className={cell}><input className={`${inputCls} w-32`} value={value.ean} onChange={set('ean')} inputMode="numeric" /></td>
            <td className={cell}><input type="number" min="0" className={`${inputCls} w-24`} value={value.sale_price} onChange={set('sale_price')} /></td>
            <td className={cell}><input type="number" min="0" className={`${inputCls} w-20`} value={value.stock} onChange={set('stock')} /></td>
        </>
    );
}

function VariantRow({ variant }) {
    const initial = {
        size: variant.size || '',
        color: variant.color || '',
        sku: variant.sku || '',
        ean: variant.ean || '',
        sale_price: variant.sale_price,
        stock: variant.stock,
    };
    const [form, setForm] = useState(initial);
    useEffect(() => setForm(initial), [variant.size, variant.color, variant.sku, variant.ean, variant.sale_price, variant.stock]);
    const dirty = JSON.stringify(form) !== JSON.stringify(initial);

    function save() {
        router.patch(route('catalog.variants.update', variant.id), form, { preserveScroll: true, preserveState: true });
    }

    function remove() {
        if (!confirm('¿Eliminar esta variante?')) return;
        router.delete(route('catalog.variants.destroy', variant.id), { preserveScroll: true, preserveState: true });
    }

    return (
        <tr>
            <VariantCells value={form} onChange={setForm} />
            <td className="py-1 whitespace-nowrap">
                {dirty && (
                    <button onClick={save} className="px-3 py-1.5 mr-1 rounded-lg bg-green-600 text-white text-xs font-medium hover:bg-green-700">Guardar</button>
                )}
                <button onClick={remove} className="text-gray-400 hover:text-red-500 px-1" title="Eliminar">✕</button>
                {!dirty && <span className="text-xs text-gray-400 ml-1">{fmt(variant.sale_price)}</span>}
            </td>
        </tr>
    );
}
