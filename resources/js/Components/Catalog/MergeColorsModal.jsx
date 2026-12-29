import Modal from '@/Components/Modal';
import { inputCls, labelCls } from '@/Components/Catalog/ProductEditor';
import { router } from '@inertiajs/react';
import { useState } from 'react';

const COLORS = ['Blanco', 'Rosado', 'Celeste', 'Amarillo Oro', 'Amarillo', 'Verde Agua', 'Verde Cata', 'Verde Pistacho', 'Verde', 'Sandía', 'Rojo', 'Azul Rey', 'Azul Marino', 'Azul', 'Naranjo', 'Negro', 'Gris', 'Morado', 'Fucsia', 'Beige', 'Calipso Claro', 'Calipso', 'Lila', 'Damasco', 'Burdeo'];

const guess = (name) => COLORS.find((c) => name.toLowerCase().includes(c.toLowerCase())) || '';

/** Une varios productos en uno solo con variantes de color. El primero de la lista se conserva. */
export default function MergeColorsModal({ products, errors, onClose, onDone }) {
    const [items, setItems] = useState(() => products.map((p) => ({ product_id: p.id, name: p.name, color: guess(p.name) })));
    const [name, setName] = useState(() => {
        const first = items[0];
        return first?.color ? first.name.replace(new RegExp(` ${first.color}`, 'i'), '') : first?.name || '';
    });
    const [saving, setSaving] = useState(false);

    function submit(e) {
        e.preventDefault();
        if (!confirm(`¿Unir ${items.length} productos en «${name}»? Los demás quedarán archivados.`)) return;
        setSaving(true);
        router.post(route('catalog.merge-colors'), { name, items: items.map(({ product_id, color }) => ({ product_id, color })) }, {
            preserveScroll: true, preserveState: true, onSuccess: onDone, onFinish: () => setSaving(false),
        });
    }

    return (
        <Modal show onClose={onClose} maxWidth="2xl">
            <form onSubmit={submit} className="p-6 space-y-4 text-gray-800 dark:text-gray-100 max-h-[80vh] overflow-y-auto">
                <h3 className="font-semibold">Unir como colores de un solo producto</h3>
                <div>
                    <label className={labelCls}>Nombre del producto (sin el color)</label>
                    <input className={inputCls} value={name} onChange={(e) => setName(e.target.value)} required />
                </div>
                <div className="space-y-2">
                    {items.map((it, i) => (
                        <div key={it.product_id} className="flex items-center gap-2">
                            <span className="flex-1 text-sm truncate">{it.name}</span>
                            <input className={`${inputCls} !w-40`} placeholder="Color" required value={it.color}
                                onChange={(e) => setItems(items.map((x, j) => (j === i ? { ...x, color: e.target.value } : x)))} />
                        </div>
                    ))}
                </div>
                {errors?.merge && <p className="text-sm text-red-500">{errors.merge}</p>}
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className="px-4 py-2 text-sm">Cancelar</button>
                    <button type="submit" disabled={saving || items.length < 2} className="px-5 py-2 rounded-lg bg-violet-600 text-white text-sm font-medium disabled:opacity-50">
                        {saving ? 'Uniendo…' : 'Unir'}
                    </button>
                </div>
            </form>
        </Modal>
    );
}
