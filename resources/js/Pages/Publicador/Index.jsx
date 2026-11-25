import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import ChatPanel from '@/Components/Publisher/ChatPanel';
import DraftPanel from '@/Components/Publisher/DraftPanel';
import { errorMessage, fmtUSD } from '@/Components/Publisher/utils';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import { useCallback, useEffect, useRef, useState } from 'react';

const EMPTY = { id: null, title: 'Producto nuevo', state: 'idle', error: null, cost: 0, activity: [], messages: [], images: [], draft_key: null };

const stateDot = { running: 'bg-amber-400 animate-pulse', error: 'bg-red-500', idle: 'bg-gray-300 dark:bg-slate-600' };

export default function Index({ conversations, activeId: initialActive, options }) {
    const [list, setList] = useState(conversations);
    const [activeId, setActiveId] = useState(initialActive);
    const [data, setData] = useState(initialActive ? null : EMPTY);
    const [draft, setDraft] = useState(null);
    const [loadError, setLoadError] = useState(null);
    const [sending, setSending] = useState(false);
    const [dirty, setDirty] = useState(false);
    const [mobileTab, setMobileTab] = useState('chat');
    const [freshKey, setFreshKey] = useState(0);

    const dataRef = useRef(data);
    dataRef.current = data;

    const touchList = useCallback((id, patch) => {
        setList((prev) => prev.map((c) => (c.id === id ? { ...c, ...patch } : c)));
    }, []);

    const load = useCallback(async (id) => {
        setLoadError(null);
        try {
            const { data: res } = await axios.get(route('publisher.show', id));
            setData(res);
            setDraft(res.draft);
        } catch (e) {
            setLoadError(errorMessage(e, 'No se pudo abrir la conversación.'));
            setData(EMPTY);
        }
    }, []);

    useEffect(() => {
        if (initialActive) load(initialActive);
    }, []);

    function select(id) {
        // Abrir la conversación que ya está abierta no hace nada; «Producto nuevo» siempre empieza de cero
        // (aunque ya se esté en la pantalla vacía, para limpiar lo escrito y las fotos adjuntas).
        if (id !== null && id === activeId) return;
        if (dirty && !confirm('Tienes cambios sin guardar en el borrador. ¿Descartarlos?')) return;
        setActiveId(id);
        setDraft(null);
        setDirty(false);
        setMobileTab('chat');
        if (id) {
            setData(null);
            window.history.replaceState(null, '', `?c=${id}`);
            load(id);
        } else {
            setData(EMPTY);
            setLoadError(null);
            setFreshKey((k) => k + 1);
            window.history.replaceState(null, '', window.location.pathname);
        }
    }

    // Mientras Claude trabaja se consulta cada 2 s solo lo nuevo (mensajes y borrador si cambió).
    const running = data?.state === 'running';
    const publishing = Object.values(draft?.publish || {}).some((p) => p?.state === 'running');
    useEffect(() => {
        if (!(running || publishing) || !data?.id) return;
        const id = data.id;
        const timer = setInterval(async () => {
            const cur = dataRef.current;
            if (!cur || cur.id !== id) return;
            const last = cur.messages.length ? cur.messages[cur.messages.length - 1].id : 0;
            try {
                const { data: res } = await axios.get(route('publisher.show', id), { params: { after: last, draft: cur.draft_key || '' } });
                setData((prev) => {
                    if (!prev || prev.id !== id) return prev;
                    const known = new Set(prev.messages.map((m) => m.id));
                    return { ...prev, state: res.state, error: res.error, cost: res.cost, activity: res.activity, images: res.images, draft_key: res.draft_key, title: res.title, messages: [...prev.messages, ...res.messages.filter((m) => !known.has(m.id))] };
                });
                if (res.draft) setDraft(res.draft);
                touchList(id, { state: res.state, cost: res.cost, title: res.title, has_draft: !!res.draft_key });
            } catch {
                // Un fallo de red puntual no corta el seguimiento: se reintenta en el próximo ciclo.
            }
        }, 2000);
        return () => clearInterval(timer);
    }, [running, publishing, data?.id]);

    async function send(text, files, setError) {
        setSending(true);
        try {
            let id = data.id;
            if (!id) {
                const { data: created } = await axios.post(route('publisher.store'));
                id = created.id;
                setList((prev) => [created, ...prev]);
                setActiveId(id);
                window.history.replaceState(null, '', `?c=${id}`);
            }

            const form = new FormData();
            form.append('text', text);
            files.forEach((f) => form.append('images[]', f));
            const { data: res } = await axios.post(route('publisher.send', id), form);

            setData(res);
            if (res.draft) setDraft(res.draft);
            touchList(id, { state: res.state, cost: res.cost, title: res.title });
            return true;
        } catch (e) {
            setError(errorMessage(e));
            return false;
        } finally {
            setSending(false);
        }
    }

    function onDraftSaved(res) {
        setData((prev) => ({ ...prev, ...res, messages: prev.messages }));
        setDraft(res.draft);
        touchList(res.id, { has_draft: true });
    }

    // Producto con formulario (sin chat): se crea con un borrador en blanco y se abre listo para llenar.
    async function createManual() {
        if (dirty && !confirm('Tienes cambios sin guardar en el borrador. ¿Descartarlos?')) return;
        try {
            const { data: created } = await axios.post(route('publisher.manual'));
            setList((prev) => [created, ...prev]);
            setDirty(false);
            setActiveId(null);
            select(created.id);
        } catch (e) {
            alert(errorMessage(e));
        }
    }

    async function remove() {
        if (!data?.id || !confirm('¿Eliminar esta conversación y sus fotos? No se puede deshacer.')) return;
        try {
            await axios.delete(route('publisher.destroy', data.id));
            setList((prev) => prev.filter((c) => c.id !== data.id));
            select(null);
        } catch (e) {
            alert(errorMessage(e));
        }
    }

    const panelHeight = 'h-[calc(100vh-9.5rem)] min-h-[560px]';
    const card = 'rounded-xl bg-white dark:bg-slate-900 border border-gray-200 dark:border-slate-800 overflow-hidden';

    return (
        <AuthenticatedLayout header={<h2 className="text-xl font-semibold">Publicador IA</h2>}>
            <Head title="Publicador IA" />

            <div className="lg:hidden flex gap-2 mb-3">
                <select value={activeId || ''} onChange={(e) => select(e.target.value ? Number(e.target.value) : null)} className="flex-1 rounded-lg border-gray-300 dark:border-slate-700 dark:bg-slate-800 text-sm">
                    <option value="">＋ Producto nuevo (chat)</option>
                    {list.map((c) => <option key={c.id} value={c.id}>{c.title}</option>)}
                </select>
                <button onClick={createManual} className="px-3 rounded-lg border border-brand-500 text-brand-600 text-sm">＋ Manual</button>
                <div className="flex rounded-lg border border-gray-200 dark:border-slate-700 overflow-hidden text-sm">
                    {[['chat', 'Chat'], ['draft', 'Vista previa']].map(([k, label]) => (
                        <button key={k} onClick={() => setMobileTab(k)} className={`px-3 ${mobileTab === k ? 'bg-brand-500 text-white' : 'bg-white dark:bg-slate-900'}`}>{label}</button>
                    ))}
                </div>
            </div>

            <div className="lg:grid lg:grid-cols-[210px_minmax(0,1fr)_minmax(0,1.25fr)] gap-4">
                <aside className={`hidden lg:flex flex-col ${card} ${panelHeight}`}>
                    <div className="m-3 space-y-2">
                        <button onClick={() => select(null)} className="w-full px-3 py-2 rounded-lg bg-brand-500 text-white text-sm font-medium hover:bg-brand-600">＋ Producto nuevo (chat)</button>
                        <button onClick={createManual} className="w-full px-3 py-2 rounded-lg border border-brand-500 text-brand-600 text-sm font-medium hover:bg-brand-50 dark:hover:bg-slate-800">＋ Producto manual (formulario)</button>
                    </div>
                    <div className="flex-1 overflow-y-auto px-2 pb-3 space-y-0.5">
                        {list.length === 0 && <p className="text-xs text-gray-400 px-2 py-4">Aún no hay conversaciones.</p>}
                        {list.map((c) => (
                            <button key={c.id} onClick={() => select(c.id)}
                                className={`w-full text-left rounded-lg px-3 py-2 text-sm ${c.id === activeId ? 'bg-[#f3f1fa] dark:bg-slate-800 text-gray-900 dark:text-white' : 'text-gray-600 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-slate-800/60'}`}>
                                <div className="flex items-center gap-2">
                                    <span className={`shrink-0 w-2 h-2 rounded-full ${stateDot[c.state] || stateDot.idle}`} />
                                    <span className="truncate">{c.title}</span>
                                </div>
                                <div className="text-[10px] text-gray-400 mt-0.5 pl-4">{c.has_draft ? 'Con borrador · ' : ''}{fmtUSD(c.cost)}</div>
                            </button>
                        ))}
                    </div>
                </aside>

                <section className={`${card} ${panelHeight} ${mobileTab === 'chat' ? 'flex' : 'hidden'} lg:flex flex-col`}>
                    {data ? (
                        <>
                            <div className="flex items-center justify-between px-4 py-2.5 border-b border-gray-100 dark:border-slate-800">
                                <div className="min-w-0">
                                    <p className="text-sm font-semibold truncate">{data.title}</p>
                                    <p className="text-[11px] text-gray-400">Claude · {options.model}</p>
                                </div>
                                {data.id && (
                                    <button onClick={remove} className="text-xs text-gray-400 hover:text-red-500" title="Eliminar conversación">Eliminar</button>
                                )}
                            </div>
                            {loadError && <p className="px-4 py-2 text-xs text-red-600">{loadError}</p>}
                            <div className="flex-1 min-h-0">
                                <ChatPanel
                                    key={`${data.id || 'new'}-${freshKey}`}
                                    data={data}
                                    onSend={send}
                                    sending={sending}
                                    maxImages={options.maxImages}
                                    hasDraft={!!draft}
                                    blockedReason={dirty ? 'Guarda o descarta tus cambios del borrador antes de escribirle a Claude.' : null}
                                />
                            </div>
                        </>
                    ) : (
                        <div className="h-full flex items-center justify-center text-sm text-gray-400">Cargando…</div>
                    )}
                </section>

                <section className={`${card} ${panelHeight} ${mobileTab === 'draft' ? 'block' : 'hidden'} lg:block`}>
                    <DraftPanel
                        key={data?.id ?? 'sin-conversacion'}
                        conversationId={data?.id}
                        draft={draft}
                        images={data?.images || []}
                        photos={data?.photos || []}
                        busy={running}
                        onDraftSaved={onDraftSaved}
                        onDirtyChange={setDirty}
                    />
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
