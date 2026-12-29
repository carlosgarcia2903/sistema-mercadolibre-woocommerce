import axios from 'axios';
import { useEffect, useState } from 'react';

const field = 'rounded-lg border-gray-300 dark:border-slate-700 dark:bg-slate-800 dark:text-gray-100 text-sm';

/** Grilla del banco con buscador. `renderItem` decide qué se hace con cada foto. */
export default function BankGrid({ renderItem }) {
    const [q, setQ] = useState('');
    const [source, setSource] = useState('');
    const [page, setPage] = useState(1);
    const [state, setState] = useState({ data: [], total: 0, has_more: false, loading: true });

    useEffect(() => {
        let alive = true;
        const t = setTimeout(async () => {
            setState((s) => ({ ...s, loading: true }));
            try {
                const { data } = await axios.get(route('images.list'), { params: { q, source, page } });
                if (alive) setState((s) => ({ ...data, data: page === 1 ? data.data : [...s.data, ...data.data], loading: false }));
            } catch {
                if (alive) setState((s) => ({ ...s, loading: false, error: true }));
            }
        }, 300);
        return () => { alive = false; clearTimeout(t); };
    }, [q, source, page]);

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center gap-2">
                <input className={`${field} sm:w-72`} placeholder="Buscar por producto o color…" value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} />
                <select className={field} value={source} onChange={(e) => { setSource(e.target.value); setPage(1); }}>
                    <option value="">Todas</option>
                    <option value="productos">De productos</option>
                    <option value="sitio">Del sitio web</option>
                </select>
                <span className="text-xs text-gray-500 dark:text-gray-400">{state.loading ? 'Cargando…' : `${state.total} imágenes`}</span>
            </div>
            {state.error && <p className="text-sm text-red-500">No se pudieron cargar las imágenes. Recarga la página.</p>}
            <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-6 gap-3">{state.data.map(renderItem)}</div>
            {state.has_more && (
                <button type="button" onClick={() => setPage(page + 1)} className="text-sm text-violet-600 underline">Ver más</button>
            )}
        </div>
    );
}
