import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import { Head, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

import { ProductEditor, fmt, inputCls, statusStyle } from '@/Components/Catalog/ProductEditor';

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
                    <ProductEditor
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

