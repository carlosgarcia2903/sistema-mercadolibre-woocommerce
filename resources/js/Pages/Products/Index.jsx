import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import SortProductsModal from '@/Components/Catalog/SortProductsModal';
import MergeColorsModal from '@/Components/Catalog/MergeColorsModal';
import { ProductEditor, fmt, inputCls, statusStyle } from '@/Components/Catalog/ProductEditor';
import { Head, Link, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import { useEffect, useRef, useState } from 'react';
import { motion } from 'framer-motion';

const TABS = [
    { key: 'woocommerce', label: 'Sitio Web', emoji: '🛍️', active: 'bg-violet-600 text-white shadow-sm shadow-violet-600/30' },
    { key: 'mercadolibre', label: 'Mercado Libre', emoji: '🛒', active: 'bg-amber-500 text-white shadow-sm shadow-amber-500/30' },
    { key: 'falabella', label: 'Falabella', emoji: '🟢', active: 'bg-green-600 text-white shadow-sm shadow-green-600/30' },
    { key: 'paris', label: 'Paris', emoji: '🔵', active: 'bg-blue-600 text-white shadow-sm shadow-blue-600/30' },
];

const SOURCE_LABEL = { woocommerce: 'Sitio Web', mercadolibre: 'Mercado Libre', falabella: 'Falabella', paris: 'Paris' };

function formatMoney(value) {
    if (value === null || value === undefined) return '-';
    return new Intl.NumberFormat('es-CL', { style: 'currency', currency: 'CLP', maximumFractionDigits: 0 }).format(Number(value));
}

export default function Index({ auth, products, tab, catalogMode = false, filters = {}, counts = {}, categoryOptions = [], options = {} }) {
    const { flash, errors } = usePage().props;
    const [creating, setCreating] = useState(false);
    const [editingId, setEditingId] = useState(null);
    // La selección sobrevive a la búsqueda y a las páginas, para juntar productos repartidos.
    const [picked, setPicked] = useState([]);
    const [merging, setMerging] = useState(false);
    const [sorting, setSorting] = useState(false);
    function removeProducts(list) {
        const what = list.length === 1 ? `«${list[0].name}»` : `${list.length} productos`;
        if (!confirm(`¿Eliminar ${what} con sus fotos, tallas y stock? No se puede deshacer.`)) return;
        router.post(route('catalog.products.destroy-many'), { ids: list.map((p) => p.id) }, {
            preserveScroll: true, preserveState: true,
            onSuccess: () => setPicked((now) => now.filter((x) => !list.some((p) => p.id === x.id))),
        });
    }
    const toggle = (p) => setPicked((list) => list.some((x) => x.id === p.id) ? list.filter((x) => x.id !== p.id) : [...list, { id: p.id, name: p.name }]);
    const [q, setQ] = useState(filters.q || '');
    const first = useRef(true);
    const editing = catalogMode ? products.data.find((p) => p.id === editingId) || null : null;

    useEffect(() => {
        if (first.current) { first.current = false; return; }
        const t = setTimeout(() => {
            router.get(route('products.index'), { tab: 'woocommerce', ...(q ? { q } : {}), ...(filters.status ? { status: filters.status } : {}) }, { preserveState: true, preserveScroll: true, replace: true });
        }, 300);
        return () => clearTimeout(t);
    }, [q]);

    function filterStatus(status) {
        router.get(route('products.index'), { tab: 'woocommerce', ...(q ? { q } : {}), ...(status ? { status } : {}) }, { preserveState: true, replace: true });
    }

    const totalCount = Object.values(counts).reduce((a, b) => a + Number(b), 0);

    async function createManual() {
        setCreating(true);
        try {
            const { data } = await axios.post(route('publisher.manual'));
            window.location.href = route('publisher.index', { c: data.id });
        } catch (e) {
            alert('No se pudo crear el producto. Intenta de nuevo.');
            setCreating(false);
        }
    }

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Productos" />

            <div className="py-6">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h1 className="text-2xl font-bold text-gray-900 dark:text-white">Productos</h1>
                            <p className="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                                {catalogMode ? 'Catálogo del sitio nuevo: aquí ves y editas todo lo de cada producto' : 'Lo que ya vendiste o publicaste en cada tienda y marketplace'}
                            </p>
                        </div>
                        <div className="flex items-center gap-2">
                        {catalogMode && (
                            <button onClick={() => setSorting(true)} className="px-4 py-2 rounded-xl border border-gray-200 dark:border-slate-700 text-sm text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-slate-800">↕ Ordenar</button>
                        )}
                        <Link href={route('categories.index')} className="px-4 py-2 rounded-xl border border-gray-200 dark:border-slate-700 text-sm text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-slate-800">Categorías</Link>
                        <button
                            onClick={createManual}
                            disabled={creating}
                            className="px-4 py-2 rounded-xl bg-violet-600 text-white text-sm font-medium shadow-sm shadow-violet-600/30 hover:bg-violet-700 disabled:opacity-50 transition-colors"
                        >
                            {creating ? 'Creando…' : '＋ Cargar producto manual'}
                        </button>
                        </div>
                    </div>

                    <div className="relative flex gap-1 rounded-2xl bg-gray-100 dark:bg-slate-800/60 p-1.5 w-full sm:w-fit overflow-x-auto">
                        {TABS.map((t) => {
                            const active = tab === t.key;
                            return (
                                <Link
                                    key={t.key}
                                    href={route('products.index', { tab: t.key })}
                                    className={`relative flex items-center gap-1.5 px-4 py-2 rounded-xl text-sm font-medium whitespace-nowrap transition-colors duration-200 ${
                                        active ? 'text-white' : 'text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200'
                                    }`}
                                >
                                    {active && (
                                        <motion.span
                                            layoutId="products-tab-indicator"
                                            className={`absolute inset-0 rounded-xl ${t.active}`}
                                            transition={{ type: 'spring', stiffness: 400, damping: 32 }}
                                        />
                                    )}
                                    <span className="relative">{t.emoji}</span>
                                    <span className="relative">{t.label}</span>
                                </Link>
                            );
                        })}
                    </div>

                    {flash?.success && (
                        <div className="rounded-xl bg-green-50 dark:bg-green-900/30 border border-green-200 dark:border-green-800 text-green-800 dark:text-green-300 px-4 py-3 text-sm">{flash.success}</div>
                    )}

                    {catalogMode && (
                        <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-sm border border-gray-100 dark:border-slate-800 overflow-hidden">
                            <div className="px-5 py-3 flex flex-wrap items-center gap-3 border-b border-gray-100 dark:border-slate-800">
                                <input className={`${inputCls} sm:max-w-xs`} placeholder="Buscar por nombre, URL o SKU…" value={q} onChange={(e) => setQ(e.target.value)} />
                                <div className="flex flex-wrap gap-1.5">
                                    {[[null, 'Todos', totalCount], ['active', 'Activos', counts.active || 0], ['draft', 'Borradores', counts.draft || 0], ['archived', 'Archivados', counts.archived || 0]].map(([key, label, n]) => (
                                        <button key={label} onClick={() => filterStatus(key)}
                                            className={`px-3 py-1.5 rounded-lg text-xs font-medium transition-colors ${(filters.status || null) === key ? 'bg-gray-900 text-white dark:bg-indigo-500' : 'bg-gray-100 dark:bg-slate-800 text-gray-600 dark:text-gray-300 hover:bg-gray-200 dark:hover:bg-slate-700'}`}>
                                            {label} <span className="opacity-60">{n}</span>
                                        </button>
                                    ))}
                                </div>
                            </div>
                            {picked.length > 0 && (
                                <div className="px-5 py-2 flex flex-wrap items-center gap-3 bg-violet-50 dark:bg-slate-800 text-sm text-gray-700 dark:text-gray-200">
                                    <span>{picked.length} seleccionados</span>
                                    <button onClick={() => setMerging(true)} disabled={picked.length < 2} className="px-3 py-1.5 rounded-lg bg-violet-600 text-white text-xs font-medium disabled:opacity-50">Unir como colores</button>
                                    <button onClick={() => removeProducts(picked)} className="px-3 py-1.5 rounded-lg bg-red-600 text-white text-xs font-medium hover:bg-red-700">Eliminar</button>
                                    <button onClick={() => setPicked([])} className="text-xs underline">Quitar selección</button>
                                </div>
                            )}
                            <div className="overflow-x-auto">
                                <table className="min-w-full text-sm">
                                    <thead>
                                        <tr className="text-left text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500 bg-gray-50/80 dark:bg-slate-800/40 border-b border-gray-100 dark:border-slate-800">
                                            <th className="py-3 pl-5 w-8" />
                                            <th className="py-3 px-5 w-16">Foto</th>
                                            <th className="py-3 px-4">Nombre</th>
                                            <th className="py-3 px-4">Categorías</th>
                                            <th className="py-3 px-4 text-right">Precio</th>
                                            <th className="py-3 px-4 text-right">Variantes</th>
                                            <th className="py-3 px-4 text-right">Stock</th>
                                            <th className="py-3 px-4">Estado</th>
                                            <th className="py-3 px-4" />
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {products.data.length === 0 && (
                                            <tr><td colSpan={9} className="py-12 text-center text-gray-400">No hay productos con ese filtro.</td></tr>
                                        )}
                                        {products.data.map((p) => (
                                            <tr key={p.id} onClick={() => setEditingId(p.id)} className="border-b border-gray-50 dark:border-slate-800/60 hover:bg-gray-50 dark:hover:bg-slate-800/30 cursor-pointer transition-colors">
                                                <td className="py-2 pl-5" onClick={(e) => e.stopPropagation()}>
                                                    <input type="checkbox" checked={picked.some((x) => x.id === p.id)} onChange={() => toggle(p)} aria-label={`Seleccionar ${p.name}`} />
                                                </td>
                                                <td className="py-2 px-5">
                                                    {p.cover_url ? <img src={p.cover_url} alt="" className="w-10 h-10 rounded-lg object-cover bg-gray-100" /> : <div className="w-10 h-10 rounded-lg bg-gray-100 dark:bg-slate-800" />}
                                                </td>
                                                <td className="py-2 px-4 text-gray-800 dark:text-gray-100 font-medium">{p.name}</td>
                                                <td className="py-2 px-4"><div className="flex flex-wrap gap-1">{p.categories.map((c) => <span key={c.slug} className="text-[11px] px-1.5 py-0.5 rounded bg-violet-50 text-violet-700 dark:bg-slate-800 dark:text-violet-300">{c.name}</span>)}</div></td>
                                                <td className="py-2 px-4 text-right text-gray-700 dark:text-gray-200 whitespace-nowrap">
                                                    {p.price_from === null ? <span className="text-amber-600 text-xs">Sin precio</span> : p.price_from === p.price_to ? fmt(p.price_from) : `${fmt(p.price_from)} – ${fmt(p.price_to)}`}
                                                </td>
                                                <td className="py-2 px-4 text-right text-gray-600 dark:text-gray-300">{p.variants.length}</td>
                                                <td className="py-2 px-4 text-right text-gray-600 dark:text-gray-300">{p.stock}</td>
                                                <td className="py-2 px-4"><span className={`text-xs px-2 py-0.5 rounded ${statusStyle[p.status] || statusStyle.draft}`}>{options.statuses?.[p.status] || p.status}</span></td>
                                                <td className="py-2 px-4 text-right text-sm font-medium whitespace-nowrap">
                                                    <span className="text-violet-600">Editar</span>
                                                    <button onClick={(e) => { e.stopPropagation(); router.post(route('catalog.products.duplicate', p.id), {}, { preserveScroll: true, preserveState: true }); }} className="ml-3 text-gray-500 hover:text-gray-800 dark:hover:text-gray-200">Duplicar</button>
                                                    <button onClick={(e) => { e.stopPropagation(); removeProducts([p]); }} className="ml-3 text-red-500 hover:text-red-700">Eliminar</button>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            {products.links.length > 3 && (
                                <div className="px-5 py-4 border-t border-gray-100 dark:border-slate-800 flex flex-wrap gap-1.5">
                                    {products.links.map((link, i) => (
                                        <Link key={i} href={link.url || '#'} preserveScroll preserveState
                                            className={`px-3 py-1.5 text-sm rounded-lg transition-colors ${link.active ? 'bg-gray-900 text-white dark:bg-indigo-500' : 'bg-gray-50 dark:bg-slate-800 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-slate-700'} ${!link.url ? 'opacity-40 pointer-events-none' : ''}`}
                                            dangerouslySetInnerHTML={{ __html: link.label }} />
                                    ))}
                                </div>
                            )}
                        </div>
                    )}

                    {!catalogMode && (
                    <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-sm border border-gray-100 dark:border-slate-800 overflow-hidden">
                        <div className="px-5 py-3 border-b border-gray-100 dark:border-slate-800 text-xs text-gray-500 dark:text-gray-400">
                            «Cargar producto manual» abre el formulario donde llenas el producto una vez (fotos, tallas, precios) y lo publicas en el sitio nuevo, Mercado Libre y Falabella, cada uno con su categoría y su precio.
                        </div>

                        <div className="overflow-x-auto">
                            <table className="min-w-full text-sm">
                                <thead>
                                    <tr className="text-left text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500 bg-gray-50/80 dark:bg-slate-800/40 border-b border-gray-100 dark:border-slate-800">
                                        <th className="py-3 px-5">SKU</th>
                                        <th className="py-3 px-4">Nombre</th>
                                        <th className="py-3 px-4 text-right">Precio</th>
                                        <th className="py-3 px-4 text-right">Stock</th>
                                        <th className="py-3 px-4">Fuente</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {products.data.length === 0 && (
                                        <tr>
                                            <td colSpan={5} className="py-12 text-center text-gray-400">
                                                No hay productos para mostrar en esta plataforma.
                                            </td>
                                        </tr>
                                    )}
                                    {products.data.map((p, idx) => (
                                        <motion.tr
                                            key={p.id}
                                            initial={{ opacity: 0, y: 6 }}
                                            animate={{ opacity: 1, y: 0 }}
                                            transition={{ duration: 0.2, delay: Math.min(idx * 0.02, 0.3) }}
                                            className="border-b border-gray-50 dark:border-slate-800/60 hover:bg-gray-50 dark:hover:bg-slate-800/30 transition-colors duration-100"
                                        >
                                            <td className="py-2.5 px-5 font-mono text-gray-700 dark:text-gray-300">{p.sku || '-'}</td>
                                            <td className="py-2.5 px-4 text-gray-700 dark:text-gray-200">{p.name}</td>
                                            <td className="py-2.5 px-4 text-right text-gray-700 dark:text-gray-200">{Number(p.price) > 0 ? formatMoney(p.price) : '-'}</td>
                                            <td className="py-2.5 px-4 text-right text-gray-600 dark:text-gray-300">{p.stock ?? '-'}</td>
                                            <td className="py-2.5 px-4 text-gray-600 dark:text-gray-300">{SOURCE_LABEL[p.source] || p.source}</td>
                                        </motion.tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>

                        {products.links.length > 3 && (
                            <div className="px-5 py-4 border-t border-gray-100 dark:border-slate-800 flex flex-wrap gap-1.5">
                                {products.links.map((link, i) => (
                                    <Link
                                        key={i}
                                        href={link.url || '#'}
                                        className={`px-3 py-1.5 text-sm rounded-lg transition-colors ${
                                            link.active
                                                ? 'bg-gray-900 text-white dark:bg-indigo-500'
                                                : 'bg-gray-50 dark:bg-slate-800 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-slate-700'
                                        } ${!link.url ? 'opacity-40 pointer-events-none' : ''}`}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ))}
                            </div>
                        )}
                    </div>
                    )}
                </div>
            </div>

            {sorting && <SortProductsModal onClose={() => setSorting(false)} />}

            {merging && (
                <MergeColorsModal products={picked} errors={errors} onClose={() => setMerging(false)} onDone={() => { setMerging(false); setPicked([]); }} />
            )}

            <Modal show={!!editing} onClose={() => setEditingId(null)} maxWidth="4xl">
                {editing && (
                    <ProductEditor key={editing.id} product={editing} options={{ ...options, categoryOptions }} errors={errors} onClose={() => setEditingId(null)} />
                )}
            </Modal>
        </AuthenticatedLayout>
    );
}
