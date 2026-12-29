import Modal from '@/Components/Modal';
import { router } from '@inertiajs/react';
import axios from 'axios';
import { useEffect, useState } from 'react';

/** Arrastrar para definir el orden en que la tienda muestra los productos. */
export default function SortProductsModal({ onClose }) {
    const [items, setItems] = useState(null);
    const [dragId, setDragId] = useState(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(false);

    useEffect(() => {
        axios.get(route('catalog.positions')).then(({ data }) => setItems(data.data)).catch(() => setError(true));
    }, []);

    function move(id, to) {
        setItems((list) => {
            const from = list.findIndex((p) => p.id === id);
            if (from === -1 || from === to) return list;
            const next = [...list];
            next.splice(to, 0, ...next.splice(from, 1));
            return next;
        });
    }

    function save() {
        setSaving(true);
        router.post(route('catalog.positions.save'), { ids: items.map((p) => p.id) }, {
            preserveScroll: true, preserveState: true, onSuccess: onClose, onFinish: () => setSaving(false),
        });
    }

    return (
        <Modal show onClose={onClose} maxWidth="4xl">
            <div className="p-5 space-y-3 text-gray-800 dark:text-gray-100">
                <h3 className="font-semibold">Ordenar productos de la tienda</h3>
                <p className="text-xs text-gray-500 dark:text-gray-400">
                    Arrastra cada foto a su lugar (el 1 sale primero) o usa «⤒» para enviarla al inicio. Los borradores no se ven en la tienda.
                </p>
                {error && <p className="text-sm text-red-500">No se pudieron cargar los productos.</p>}
                {!items && !error && <p className="text-sm text-gray-500">Cargando…</p>}
                <div className="grid grid-cols-3 sm:grid-cols-5 gap-3 max-h-[60vh] overflow-y-auto">
                    {items?.map((p, i) => (
                        <div
                            key={p.id}
                            draggable
                            onDragStart={(e) => { setDragId(p.id); e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', String(p.id)); }}
                            onDragEnter={() => dragId && move(dragId, i)}
                            onDragOver={(e) => e.preventDefault()}
                            onDrop={(e) => e.preventDefault()}
                            onDragEnd={() => setDragId(null)}
                            className={`relative cursor-grab rounded-lg border p-1 ${dragId === p.id ? 'opacity-40 border-violet-600' : 'border-gray-200 dark:border-slate-700'}`}
                        >
                            {p.cover
                                ? <img src={p.cover} alt="" draggable={false} loading="lazy" className="w-full aspect-square object-cover rounded" />
                                : <div className="w-full aspect-square rounded bg-gray-100 dark:bg-slate-800" />}
                            <span className="absolute left-2 top-2 text-[10px] px-1.5 rounded bg-black/60 text-white">{i + 1}</span>
                            <button type="button" onClick={() => move(p.id, 0)} title="Enviar al inicio" className="absolute right-2 top-2 w-6 h-6 rounded-full bg-black/60 text-white text-xs">⤒</button>
                            <p className="mt-1 text-[11px] leading-tight line-clamp-2">{p.name}{p.status !== 'active' ? ' (borrador)' : ''}</p>
                        </div>
                    ))}
                </div>
                <div className="flex justify-end gap-2">
                    <button type="button" onClick={onClose} className="px-4 py-2 text-sm">Cancelar</button>
                    <button type="button" onClick={save} disabled={!items || saving} className="px-5 py-2 rounded-lg bg-violet-600 text-white text-sm font-medium disabled:opacity-50">
                        {saving ? 'Guardando…' : 'Guardar orden'}
                    </button>
                </div>
            </div>
        </Modal>
    );
}
