import { useEffect, useRef, useState } from 'react';
import { fmtUSD, TOOL_DOING, TOOL_DONE } from './utils';

const EXAMPLES = [
    'Body de algodón manga larga, tallas 0 a 12 meses, $9.990',
    'Conjunto de 2 piezas para recién nacido, $14.990 (talla única)',
];

export default function ChatPanel({ data, onSend, sending, blockedReason, maxImages, hasDraft = false }) {
    const [text, setText] = useState('');
    const [files, setFiles] = useState([]); // [{file, url}]
    const [dragging, setDragging] = useState(false);
    const [error, setError] = useState(null);
    const endRef = useRef(null);
    const fileRef = useRef(null);

    const running = data.state === 'running';
    const [slow, setSlow] = useState(false);
    useEffect(() => {
        setSlow(false);
        if (!running) return;
        const t = setTimeout(() => setSlow(true), 75000);
        return () => clearTimeout(t);
    }, [running, data.id]);

    useEffect(() => {
        endRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' });
    }, [data.messages.length, running, data.activity?.length]);

    useEffect(() => () => files.forEach((f) => URL.revokeObjectURL(f.url)), []);

    function addFiles(list) {
        const images = Array.from(list).filter((f) => f.type.startsWith('image/'));
        if (!images.length) return;
        setFiles((prev) => [...prev, ...images.map((file) => ({ file, url: URL.createObjectURL(file) }))].slice(0, maxImages));
    }

    function removeFile(i) {
        setFiles((prev) => {
            URL.revokeObjectURL(prev[i].url);
            return prev.filter((_, idx) => idx !== i);
        });
    }

    async function submit() {
        if ((!text.trim() && !files.length) || sending || running || blockedReason) return;
        setError(null);
        const ok = await onSend(text, files.map((f) => f.file), setError);
        if (ok) {
            files.forEach((f) => URL.revokeObjectURL(f.url));
            setText('');
            setFiles([]);
        }
    }

    const disabled = sending || running || !!blockedReason;

    return (
        <div
            className="h-full flex flex-col relative"
            onDragOver={(e) => { e.preventDefault(); setDragging(true); }}
            onDragLeave={(e) => { if (e.currentTarget === e.target) setDragging(false); }}
            onDrop={(e) => { e.preventDefault(); setDragging(false); addFiles(e.dataTransfer.files); }}
        >
            {dragging && (
                <div className="absolute inset-0 z-10 bg-brand-500/10 border-2 border-dashed border-brand-500 rounded-xl flex items-center justify-center text-brand-600 text-sm font-medium pointer-events-none">
                    Suelta las fotos aquí
                </div>
            )}

            <div className="flex-1 overflow-y-auto p-4 space-y-4">
                {data.messages.length === 0 && !running && (
                    <div className="text-center text-gray-500 dark:text-gray-400 pt-8 px-4">
                        <div className="text-4xl mb-3">✨</div>
                        <p className="text-sm font-medium text-gray-700 dark:text-gray-200">{hasDraft ? 'Estás armando este producto con el formulario' : 'Cuéntame qué producto quieres publicar'}</p>
                        <p className="text-xs mt-1">
                            {hasDraft
                                ? 'Llénalo a la derecha. Si prefieres, escríbeme aquí y lo completo o mejoro por ti: veo lo que ya escribiste y las fotos que subiste.'
                                : 'Adjunta fotos (arrástralas o pégalas) y escribe lo que sepas: precio, tallas, material. Yo preparo el sitio web y Mercado Libre.'}
                        </p>
                        <div className={`mt-4 space-y-2 ${hasDraft ? 'hidden' : ''}`}>
                            {EXAMPLES.map((ex) => (
                                <button key={ex} onClick={() => setText(ex)} className="block w-full text-left text-xs rounded-lg border border-gray-200 dark:border-slate-700 px-3 py-2 hover:bg-gray-50 dark:hover:bg-slate-800">
                                    {ex}
                                </button>
                            ))}
                        </div>
                    </div>
                )}

                {data.messages.map((m) => (
                    <div key={m.id} className={`flex ${m.role === 'user' ? 'justify-end' : 'justify-start'}`}>
                        <div className={`max-w-[88%] rounded-2xl px-4 py-2.5 text-sm ${
                            m.role === 'user' ? 'bg-brand-500 text-white rounded-br-sm' : 'bg-gray-100 dark:bg-slate-800 text-gray-800 dark:text-gray-100 rounded-bl-sm'
                        }`}>
                            {m.images?.length > 0 && (
                                <div className="grid grid-cols-3 gap-1.5 mb-2">
                                    {m.images.map((src) => <img key={src} src={src} alt="" className="w-full aspect-square object-cover rounded-lg" />)}
                                </div>
                            )}
                            <p className="whitespace-pre-wrap break-words">{m.text}</p>
                            {m.tools?.length > 0 && (
                                <div className="flex flex-wrap gap-1 mt-2">
                                    {m.tools.map((t) => (
                                        <span key={t} className="text-[10px] px-1.5 py-0.5 rounded bg-white/70 dark:bg-slate-700 text-gray-500 dark:text-gray-300">✓ {TOOL_DONE[t] || t}</span>
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                ))}

                {running && (
                    <div className="flex justify-start">
                        <div className="rounded-2xl rounded-bl-sm bg-gray-100 dark:bg-slate-800 px-4 py-2.5 text-sm text-gray-500 dark:text-gray-300">
                            <div className="flex items-center gap-2">
                                <span className="inline-block w-3 h-3 rounded-full border-2 border-brand-500 border-t-transparent animate-spin" />
                                <span>Claude está trabajando…</span>
                            </div>
                            {slow && (
                                <p className="mt-2 text-[11px] text-amber-600 max-w-xs">
                                    Lleva más de un minuto. Una respuesta normal tarda de 30 a 90 segundos. Si no avanza, puede que el proceso que ejecuta la cola no esté corriendo (en local: <code>php artisan queue:work</code>).
                                </p>
                            )}
                            {data.activity?.length > 0 && (
                                <ul className="mt-1 text-[11px] text-gray-400 space-y-0.5">
                                    {data.activity.map((t) => <li key={t}>{TOOL_DOING[t] || t}</li>)}
                                </ul>
                            )}
                        </div>
                    </div>
                )}

                {data.state === 'error' && data.error && (
                    <div className="rounded-lg border border-red-200 dark:border-red-900 bg-red-50 dark:bg-red-950/40 px-3 py-2 text-xs text-red-700 dark:text-red-300">
                        {data.error}
                        <p className="mt-1 text-red-500/80">Puedes escribir otro mensaje para que Claude lo reintente.</p>
                    </div>
                )}
                <div ref={endRef} />
            </div>

            <div className="border-t border-gray-100 dark:border-slate-800 p-3 space-y-2">
                {files.length > 0 && (
                    <div className="flex gap-2 overflow-x-auto">
                        {files.map((f, i) => (
                            <div key={f.url} className="relative shrink-0">
                                <img src={f.url} alt="" className="w-14 h-14 rounded-lg object-cover" />
                                <button onClick={() => removeFile(i)} className="absolute -right-1 -top-1 w-5 h-5 rounded-full bg-gray-800 text-white text-[10px]" title="Quitar">✕</button>
                            </div>
                        ))}
                    </div>
                )}
                {blockedReason && <p className="text-xs text-amber-600">{blockedReason}</p>}
                {error && <p className="text-xs text-red-600">{error}</p>}
                <div className="flex items-end gap-2">
                    <input ref={fileRef} type="file" accept="image/jpeg,image/png,image/webp" multiple className="hidden" onChange={(e) => { addFiles(e.target.files); e.target.value = ''; }} />
                    <button onClick={() => fileRef.current?.click()} disabled={disabled || files.length >= maxImages}
                        className="shrink-0 w-10 h-10 rounded-lg border border-gray-300 dark:border-slate-600 text-gray-500 hover:bg-gray-50 dark:hover:bg-slate-800 disabled:opacity-40" title={`Adjuntar fotos (máx. ${maxImages})`}>
                        📎
                    </button>
                    <textarea
                        value={text}
                        rows={1}
                        disabled={disabled}
                        onChange={(e) => setText(e.target.value)}
                        onKeyDown={(e) => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); submit(); } }}
                        onPaste={(e) => { if (e.clipboardData.files.length) { addFiles(e.clipboardData.files); } }}
                        placeholder={running ? 'Claude está respondiendo…' : 'Describe el producto o pide cambios…'}
                        className="flex-1 resize-none max-h-32 rounded-lg border-gray-300 dark:border-slate-700 dark:bg-slate-800 dark:text-gray-100 text-sm focus:border-brand-500 focus:ring-brand-500 disabled:opacity-60"
                    />
                    <button onClick={submit} disabled={disabled || (!text.trim() && !files.length)}
                        className="shrink-0 h-10 px-4 rounded-lg bg-brand-500 text-white text-sm font-medium hover:bg-brand-600 disabled:opacity-40">
                        {sending ? '…' : 'Enviar'}
                    </button>
                </div>
                <p className="text-[10px] text-gray-400">Enter envía · Shift+Enter nueva línea · Esta conversación va en {fmtUSD(data.cost)}</p>
            </div>
        </div>
    );
}
