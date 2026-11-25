import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import { inputCls, labelCls } from '@/Components/Catalog/ProductEditor';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

const EMPTY = { name: '', slug: '', parent_id: '', description: '', seo_title: '', seo_description: '', is_active: true, sort_order: '' };

export default function Index({ auth, categories, publicPath }) {
    const { flash, errors } = usePage().props;
    const [editing, setEditing] = useState(null); // null | 'new' | category
    const [form, setForm] = useState(EMPTY);
    const [saving, setSaving] = useState(false);

    const tops = categories.filter((c) => !c.parent_id);
    const childrenOf = (id) => categories.filter((c) => c.parent_id === id);
    const ordered = tops.flatMap((t) => [t, ...childrenOf(t.id)]);
    const orphans = categories.filter((c) => c.parent_id && !tops.some((t) => t.id === c.parent_id));

    function open(cat) {
        setEditing(cat);
        setForm(cat === 'new' ? EMPTY : {
            name: cat.name, slug: cat.slug, parent_id: cat.parent_id || '', description: cat.description || '',
            seo_title: cat.seo_title || '', seo_description: cat.seo_description || '', is_active: cat.is_active, sort_order: cat.sort_order ?? '',
        });
    }

    function save(e) {
        e.preventDefault();
        setSaving(true);
        const payload = { ...form, parent_id: form.parent_id || null, sort_order: form.sort_order === '' ? null : form.sort_order };
        const opts = { preserveScroll: true, onFinish: () => setSaving(false), onSuccess: () => setEditing(null) };
        editing === 'new' ? router.post(route('categories.store'), payload, opts) : router.patch(route('categories.update', editing.id), payload, opts);
    }

    function remove() {
        if (!confirm(`¿Eliminar «${editing.name}»? Sus ${editing.products_count} producto(s) NO se borran, solo pierden esta categoría.`)) return;
        router.delete(route('categories.destroy', editing.id), { preserveScroll: true, onSuccess: () => setEditing(null) });
    }

    function toggle(c) {
        router.patch(route('categories.update', c.id), { ...c, parent_id: c.parent_id || null, is_active: !c.is_active }, { preserveScroll: true });
    }

    const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value }));
    const err = (k) => errors?.[k] && <p className="text-xs text-red-500 mt-1">{errors[k]}</p>;
    const row = (c) => (
        <tr key={c.id} onClick={() => open(c)} className="border-b border-gray-50 dark:border-slate-800/60 hover:bg-gray-50 dark:hover:bg-slate-800/30 cursor-pointer transition-colors">
            <td className={`py-2.5 px-5 text-gray-800 dark:text-gray-100 ${c.parent_id ? 'pl-10' : 'font-medium'}`}>{c.parent_id && <span className="text-gray-300 mr-1">└</span>}{c.name}</td>
            <td className="py-2.5 px-4 font-mono text-xs text-gray-500">{publicPath.replace('{slug}', c.slug)}</td>
            <td className="py-2.5 px-4 text-right text-gray-600 dark:text-gray-300">{c.products_count}</td>
            <td className="py-2.5 px-4" onClick={(e) => e.stopPropagation()}>
                <button onClick={() => toggle(c)} className={`text-xs px-2 py-0.5 rounded ${c.is_active ? 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300' : 'bg-gray-100 text-gray-600 dark:bg-slate-800 dark:text-gray-300'}`} title="Clic para cambiar">
                    {c.is_active ? 'Activa' : 'Oculta'}
                </button>
            </td>
            <td className="py-2.5 px-4 text-right text-violet-600 text-sm font-medium">Editar</td>
        </tr>
    );

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Categorías" />
            <div className="py-6">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h1 className="text-2xl font-bold text-gray-900 dark:text-white">Categorías</h1>
                            <p className="mt-0.5 text-sm text-gray-500 dark:text-gray-400">Sirven de filtro y de página propia en el sitio nuevo. Una categoría oculta no se entrega a la API.</p>
                        </div>
                        <div className="flex gap-2">
                            <Link href={route('products.index')} className="px-4 py-2 rounded-xl border border-gray-200 dark:border-slate-700 text-sm text-gray-600 dark:text-gray-300">← Productos</Link>
                            <button onClick={() => open('new')} className="px-4 py-2 rounded-xl bg-violet-600 text-white text-sm font-medium shadow-sm shadow-violet-600/30 hover:bg-violet-700">＋ Nueva categoría</button>
                        </div>
                    </div>

                    {flash?.success && <div className="rounded-xl bg-green-50 dark:bg-green-900/30 border border-green-200 dark:border-green-800 text-green-800 dark:text-green-300 px-4 py-3 text-sm">{flash.success}</div>}

                    <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-sm border border-gray-100 dark:border-slate-800 overflow-hidden">
                        <table className="min-w-full text-sm">
                            <thead>
                                <tr className="text-left text-xs font-semibold uppercase tracking-wide text-gray-400 dark:text-gray-500 bg-gray-50/80 dark:bg-slate-800/40 border-b border-gray-100 dark:border-slate-800">
                                    <th className="py-3 px-5">Nombre</th><th className="py-3 px-4">Página en el sitio</th><th className="py-3 px-4 text-right">Productos</th><th className="py-3 px-4">Estado</th><th className="py-3 px-4" />
                                </tr>
                            </thead>
                            <tbody>
                                {categories.length === 0 && <tr><td colSpan={5} className="py-12 text-center text-gray-400">Aún no hay categorías.</td></tr>}
                                {[...ordered, ...orphans].map(row)}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <Modal show={!!editing} onClose={() => setEditing(null)} maxWidth="2xl">
                {editing && (
                    <form onSubmit={save} className="p-6 space-y-4 bg-white dark:bg-slate-900 text-gray-800 dark:text-gray-100">
                        <h3 className="font-semibold">{editing === 'new' ? 'Nueva categoría' : `Editar «${editing.name}»`}</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div className="sm:col-span-2">
                                <label className={labelCls}>Nombre</label>
                                <input className={inputCls} value={form.name} onChange={set('name')} required autoFocus />{err('name')}
                            </div>
                            <div>
                                <label className={labelCls}>URL (slug)</label>
                                <input className={inputCls} value={form.slug} onChange={set('slug')} placeholder="se genera del nombre" />{err('slug')}
                                {editing !== 'new' && <p className="text-[11px] text-amber-600 mt-1">Cambiar la URL de una categoría que ya está en el sitio puede romper enlaces y posicionamiento.</p>}
                            </div>
                            <div>
                                <label className={labelCls}>Categoría padre</label>
                                <select className={inputCls} value={form.parent_id} onChange={set('parent_id')}>
                                    <option value="">— Es principal —</option>
                                    {tops.filter((t) => editing === 'new' || t.id !== editing.id).map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
                                </select>{err('parent_id')}
                            </div>
                            <div className="sm:col-span-2">
                                <label className={labelCls}>Descripción (se muestra en la página de la categoría)</label>
                                <textarea className={inputCls} rows={3} value={form.description} onChange={set('description')} />
                            </div>
                            <div className="sm:col-span-2 rounded-xl bg-gray-50 dark:bg-slate-800/60 p-4 space-y-3">
                                <p className="text-sm font-medium">SEO de la página</p>
                                <div><label className={labelCls}>Título SEO ({form.seo_title.length}/60)</label><input className={inputCls} value={form.seo_title} onChange={set('seo_title')} /></div>
                                <div><label className={labelCls}>Meta description ({form.seo_description.length}/160)</label><textarea className={inputCls} rows={2} value={form.seo_description} onChange={set('seo_description')} />{err('seo_description')}</div>
                            </div>
                            <div>
                                <label className={labelCls}>Orden en el menú</label>
                                <input type="number" min="0" className={inputCls} value={form.sort_order} onChange={set('sort_order')} />
                            </div>
                            <label className="flex items-center gap-2 text-sm pt-5"><input type="checkbox" checked={form.is_active} onChange={set('is_active')} className="rounded" /> Activa (visible en el sitio)</label>
                        </div>
                        <div className="flex items-center justify-between pt-2">
                            {editing !== 'new' ? <button type="button" onClick={remove} className="text-sm text-red-500 hover:text-red-600">Eliminar categoría</button> : <span />}
                            <div className="flex gap-2">
                                <button type="button" onClick={() => setEditing(null)} className="px-4 py-2 rounded-lg border border-gray-300 dark:border-slate-600 text-sm">Cancelar</button>
                                <button type="submit" disabled={saving} className="px-5 py-2 rounded-lg bg-violet-600 text-white text-sm font-medium hover:bg-violet-700 disabled:opacity-50">{saving ? 'Guardando…' : 'Guardar'}</button>
                            </div>
                        </div>
                    </form>
                )}
            </Modal>
        </AuthenticatedLayout>
    );
}
