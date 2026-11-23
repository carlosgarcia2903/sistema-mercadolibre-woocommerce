import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import { Head, router, usePage } from '@inertiajs/react';
import { Reorder } from 'framer-motion';
import { useEffect, useRef, useState } from 'react';

const fmt = (n) =>
    new Intl.NumberFormat('es-CL', { style: 'currency', currency: 'CLP', maximumFractionDigits: 0 }).format(n || 0);

const inputCls =
    'w-full rounded-lg border-gray-300 dark:border-slate-700 dark:bg-slate-800 dark:text-gray-100 text-sm';
const labelCls = 'block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1';

const statusStyle = {
    draft: 'bg-gray-100 text-gray-700 dark:bg-slate-800 dark:text-gray-300',
    active: 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300',
    archived: 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300',
};

export default function Index({ products, search, options }) {
    const { flash, errors } = usePage().props;
    const [editingId, setEditingId] = useState(null);
    const [q, setQ] = useState(search || '');
    const [newName, setNewName] = useState('');
    const firstRender = useRef(true);

    const editing = products.find((p) => p.id === editingId) || null;

    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        const t = setTimeout(() => {
            router.get(route('catalog.index'), q ? { q } : {}, { preserveState: true, preserveScroll: true, replace: true });
        }, 300);
        return () => clearTimeout(t);
    }, [q]);

    function createProduct(e) {
        e.preventDefault();
        if (!newName.trim()) return;
        router.post(route('catalog.products.store'), { name: newName.trim() }, {
            preserveScroll: true,
            onSuccess: () => setNewName(''),
        });
    }

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold">Catálogo</h2>}>
            <Head title="Catálogo" />

            {flash?.success && (
                <div className="mb-4 rounded-lg bg-green-50 dark:bg-green-900/30 border border-green-200 dark:border-green-800 text-green-800 dark:text-green-300 px-4 py-3 text-sm">
                    {flash.success}
                </div>
            )}

            <div className="flex flex-col sm:flex-row gap-3 sm:items-center sm:justify-between mb-5">
                <input
                    type="search"
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                    placeholder="Buscar por nombre, marca o SKU…"
                    className={`${inputCls} sm:max-w-xs`}
                />
                <form onSubmit={createProduct} className="flex gap-2">
                    <input
                        type="text"
                        value={newName}
                        onChange={(e) => setNewName(e.target.value)}
                        placeholder="Nombre del nuevo producto"
                        className={`${inputCls} sm:w-64`}
                    />
                    <button
                        type="submit"
                        disabled={!newName.trim()}
                        className="px-4 rounded-lg bg-brand-500 text-white text-sm font-medium hover:bg-brand-600 disabled:opacity-40"
                    >
                        Crear
                    </button>
                </form>
            </div>

            {products.length === 0 ? (
                <div className="rounded-xl border border-dashed border-gray-300 dark:border-slate-700 p-10 text-center text-sm text-gray-500 dark:text-gray-400">
                    {search
                        ? 'Sin resultados para esa búsqueda.'
                        : 'Aún no hay productos en el catálogo maestro. Crea el primero arriba.'}
                </div>
            ) : (
                <div className="grid grid-cols-2 md:grid-cols-3 xl:grid-cols-5 gap-4">
                    {products.map((p) => (
                        <button
                            key={p.id}
                            onClick={() => setEditingId(p.id)}
                            className="text-left rounded-xl bg-white dark:bg-slate-900 border border-gray-200 dark:border-slate-800 overflow-hidden hover:shadow-md transition-shadow"
                        >
                            <div className="aspect-square bg-gray-100 dark:bg-slate-800 flex items-center justify-center">
                                {p.cover_url ? (
                                    <img src={p.cover_url} alt={p.images[0]?.alt_text || p.name} className="w-full h-full object-cover" />
                                ) : (
                                    <span className="text-xs text-gray-400">Sin foto</span>
                                )}
                            </div>
                            <div className="p-3 space-y-1">
                                <p className="text-sm font-medium text-gray-900 dark:text-white line-clamp-2">{p.name}</p>
                                <div className="flex items-center justify-between text-xs text-gray-500 dark:text-gray-400">
                                    <span>{p.variants.length} variante(s) · {p.stock} u.</span>
                                    <span className={`px-1.5 py-0.5 rounded ${statusStyle[p.status] || statusStyle.draft}`}>
                                        {options.statuses[p.status] || p.status}
                                    </span>
                                </div>
                            </div>
                        </button>
                    ))}
                </div>
            )}

            <Modal show={!!editing} onClose={() => setEditingId(null)} maxWidth="4xl">
                {editing && (
                    <Editor
                        key={editing.id}
                        product={editing}
                        options={options}
                        errors={errors}
                        onClose={() => setEditingId(null)}
                    />
                )}
            </Modal>
        </AuthenticatedLayout>
    );
}

function Editor({ product, options, errors, onClose }) {
    const [tab, setTab] = useState('datos');

    return (
        <div className="bg-white dark:bg-slate-900 text-gray-800 dark:text-gray-100">
            <div className="flex items-center justify-between px-6 py-4 border-b border-gray-100 dark:border-slate-800">
                <h3 className="font-semibold truncate pr-4">{product.name}</h3>
                <button onClick={onClose} className="text-gray-400 hover:text-gray-600 text-lg" title="Cerrar">✕</button>
            </div>
            <div className="flex gap-1 px-6 pt-3 border-b border-gray-100 dark:border-slate-800">
                {[
                    ['datos', 'Datos y SEO'],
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
                {tab === 'fotos' && <PhotosTab product={product} options={options} errors={errors} />}
                {tab === 'variantes' && <VariantsTab product={product} errors={errors} />}
            </div>
        </div>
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

    useEffect(() => setItems(product.images), [product.images]);

    function upload(files) {
        if (!files.length) return;
        setUploading(true);
        router.post(route('catalog.images.store', product.id), { images: Array.from(files) }, {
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
                <input ref={fileRef} type="file" multiple accept="image/jpeg,image/png,image/webp" onChange={(e) => upload(e.target.files)} className="text-sm" disabled={uploading || product.images.length >= options.maxImages} />
                <span className="text-xs text-gray-500 dark:text-gray-400">
                    {uploading ? 'Subiendo…' : `${product.images.length}/${options.maxImages} fotos · mínimo ${options.minSide}x${options.minSide} px · se guardan como JPG (máx. 2000 px)`}
                </span>
            </div>
            {errors?.images && <p className="text-sm text-red-500">{errors.images}</p>}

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
                                <input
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
