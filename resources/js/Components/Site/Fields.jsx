import { useRef, useState } from 'react';
import { inputCls, labelCls } from '@/Components/Catalog/ProductEditor';

export { inputCls, labelCls };

export const uid = () => Math.random().toString(36).slice(2, 10);

/** Destino de un enlace: el mismo selector sirve para menús, botones del home y tarjetas. */
export function LinkPicker({ value, onChange, options, error }) {
    const link = value || { type: 'link', value: '' };
    const set = (patch) => onChange({ ...link, ...patch });
    const list = {
        category: options.categories.map((c) => ({ value: c.slug, label: c.name + (c.is_active ? '' : ' (oculta)') })),
        page: options.pages.map((p) => ({ value: p.slug, label: p.title + (p.is_active ? '' : ' (oculta)') })),
        gender: options.genders,
        age: options.ages,
    }[link.type];

    return (
        <div className="flex flex-wrap gap-2 items-start">
            <select className={`${inputCls} !w-auto`} value={link.type} onChange={(e) => onChange({ type: e.target.value, value: '' })}>
                {options.types.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
            </select>
            {list && (
                <select className={`${inputCls} !w-auto min-w-[10rem]`} value={link.value} onChange={(e) => set({ value: e.target.value })}>
                    <option value="">— Elegir —</option>
                    {list.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                </select>
            )}
            {link.type === 'link' && (
                <input className={`${inputCls} !w-auto min-w-[14rem] flex-1`} value={link.value} onChange={(e) => set({ value: e.target.value })} placeholder="/ruta o https://…" />
            )}
            {error && <p className="w-full text-xs text-red-500">{error}</p>}
        </div>
    );
}

/** Sube una imagen a `/sitio-web/imagenes` y guarda su ruta (`site/…jpg`) en el formulario. */
export function ImageField({ value, onChange, label, hint }) {
    const ref = useRef(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    async function upload(file) {
        if (!file) return;
        setBusy(true);
        setError(null);
        const body = new FormData();
        body.append('image', file);
        try {
            const { data } = await window.axios.post(route('site.image'), body);
            onChange(data.path);
        } catch (e) {
            setError(e.response?.data?.errors?.images?.[0] || e.response?.data?.errors?.image?.[0] || e.response?.data?.message || 'No se pudo subir la imagen.');
        } finally {
            setBusy(false);
            if (ref.current) ref.current.value = '';
        }
    }

    return (
        <div>
            {label && <label className={labelCls}>{label}</label>}
            <div className="flex items-center gap-3">
                {value ? <img src={`/storage/${value}`} alt="" className="w-20 h-14 rounded-lg object-cover border border-gray-200 dark:border-slate-700" /> : <div className="w-20 h-14 rounded-lg bg-gray-100 dark:bg-slate-800 grid place-items-center text-xs text-gray-400">Sin imagen</div>}
                <div className="space-x-2 text-sm">
                    <input ref={ref} type="file" accept="image/jpeg,image/png,image/webp" className="hidden" onChange={(e) => upload(e.target.files[0])} />
                    <button type="button" disabled={busy} onClick={() => ref.current?.click()} className="px-3 py-1.5 rounded-lg border border-gray-300 dark:border-slate-600 hover:bg-gray-50 dark:hover:bg-slate-800 disabled:opacity-50">
                        {busy ? 'Subiendo…' : value ? 'Cambiar' : 'Subir imagen'}
                    </button>
                    {value && <button type="button" onClick={() => onChange('')} className="text-red-500 hover:text-red-600">Quitar</button>}
                </div>
            </div>
            {hint && <p className="text-[11px] text-gray-400 mt-1">{hint}</p>}
            {error && <p className="text-xs text-red-500 mt-1">{error}</p>}
        </div>
    );
}

export function FlashBar({ flash }) {
    return (
        <>
            {flash?.success && <div className="rounded-xl bg-green-50 dark:bg-green-900/30 border border-green-200 dark:border-green-800 text-green-800 dark:text-green-300 px-4 py-3 text-sm">{flash.success}</div>}
            {flash?.warning && <div className="rounded-xl bg-amber-50 dark:bg-amber-900/30 border border-amber-200 dark:border-amber-800 text-amber-800 dark:text-amber-300 px-4 py-3 text-sm">⚠ {flash.warning}</div>}
        </>
    );
}
