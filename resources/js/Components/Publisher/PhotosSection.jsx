import axios from 'axios';
import { useRef, useState } from 'react';
import { errorMessage } from './utils';

/** Fotos del producto: se suben desde el formulario (mínimo 500 px, la primera es la principal). */
export default function PhotosSection({ conversationId, photos, busy, onChange, max = 12 }) {
    const [uploading, setUploading] = useState(false);
    const [error, setError] = useState(null);
    const fileRef = useRef(null);

    async function upload(files) {
        if (!files.length) return;
        setUploading(true);
        setError(null);
        try {
            const form = new FormData();
            Array.from(files).forEach((f) => form.append('images[]', f));
            const { data } = await axios.post(route('publisher.images.store', conversationId), form);
            onChange(data);
        } catch (e) {
            setError(errorMessage(e));
        } finally {
            setUploading(false);
            if (fileRef.current) fileRef.current.value = '';
        }
    }

    async function remove(path) {
        setError(null);
        try {
            const { data } = await axios.delete(route('publisher.images.destroy', conversationId), { data: { path } });
            onChange(data);
        } catch (e) {
            setError(errorMessage(e));
        }
    }

    return (
        <div className="mb-5 rounded-xl border border-gray-200 dark:border-slate-700 p-3">
            <div className="flex flex-wrap items-center justify-between gap-2 mb-2">
                <p className="text-xs font-medium text-gray-500 dark:text-gray-400">Fotos ({photos.length}/{max})</p>
                <label className={`text-xs px-3 py-1.5 rounded-lg border border-gray-300 dark:border-slate-600 cursor-pointer hover:bg-gray-50 dark:hover:bg-slate-800 ${busy || uploading || photos.length >= max ? 'opacity-40 pointer-events-none' : ''}`}>
                    {uploading ? 'Subiendo…' : '＋ Agregar fotos'}
                    <input ref={fileRef} type="file" multiple accept="image/jpeg,image/png,image/webp" className="hidden" onChange={(e) => upload(e.target.files)} />
                </label>
            </div>
            {photos.length === 0 ? (
                <p className="text-xs text-gray-400">Sin fotos. Se necesita al menos una (mínimo 500×500 px) para publicar. La primera es la principal.</p>
            ) : (
                <div className="flex flex-wrap gap-2">
                    {photos.map((p, i) => (
                        <div key={p.path} className="relative">
                            <img src={p.url} alt="" className="w-20 h-20 rounded-lg object-cover" />
                            {i === 0 && <span className="absolute left-1 bottom-1 text-[9px] px-1 rounded bg-brand-500 text-white">Principal</span>}
                            {p.removable && (
                                <button onClick={() => remove(p.path)} disabled={busy} className="absolute -right-1 -top-1 w-5 h-5 rounded-full bg-gray-800 text-white text-[10px] hover:bg-red-600" title="Quitar">✕</button>
                            )}
                        </div>
                    ))}
                </div>
            )}
            {photos.some((p) => !p.removable) && <p className="text-[10px] text-gray-400 mt-2">Las fotos que adjuntaste en el chat no se quitan desde aquí.</p>}
            {error && <p className="text-xs text-red-600 mt-2">{error}</p>}
        </div>
    );
}
