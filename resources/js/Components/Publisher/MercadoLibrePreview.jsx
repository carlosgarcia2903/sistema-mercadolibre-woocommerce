import { fmtCLP } from './utils';
import { Gallery, Counter } from './ui';

export default function MercadoLibrePreview({ payload, images, context }) {
    const ml = payload.channels?.mercadolibre || {};
    const product = payload.product || {};
    const variants = product.variants || [];
    const rules = context?.rules;
    const defs = Object.fromEntries((context?.attributes || []).map((a) => [a.id, a]));

    // Precio propio de Mercado Libre si el dueño lo fijó; si no, el del sitio.
    const mlPrice = (v) => v.channel_prices?.mercadolibre || v.price;
    const prices = variants.map(mlPrice).filter(Boolean);
    const minPrice = prices.length ? Math.min(...prices) : 0;
    const sizes = [...new Set(variants.map((v) => v.size).filter(Boolean))];
    const colors = [...new Set(variants.map((v) => v.color).filter(Boolean))];

    const valueOf = (a) => {
        if (a.value_name) return a.value_name;
        const def = defs[a.id];
        return def?.values?.find((v) => v.id === a.value_id)?.name || a.value_id || '—';
    };

    const rows = [
        ...(ml.attributes || []).map((a) => [defs[a.id]?.name || a.id, valueOf(a)]),
        ...(sizes.length ? [['Talla', sizes.join(', ')]] : []),
        ...(colors.length ? [['Color', colors.join(', ')]] : []),
    ];

    return (
        <div className="space-y-4">
            <div className="rounded-lg bg-[#fff159] text-[#333] px-4 py-2 text-xs flex items-center justify-between">
                <span className="font-semibold">Mercado Libre · Vista previa aproximada</span>
                <span>{rules ? rules.path || rules.name : ml.category_id || 'Sin categoría'}</span>
            </div>

            <div className="rounded-xl border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-900 p-4">
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
                    <div>
                        <Gallery images={images} name={ml.family_name} />
                        {rules && <p className="text-[11px] text-gray-400 mt-1">{Math.min(images.length, rules.max_pictures)} de hasta {rules.max_pictures} fotos</p>}
                    </div>
                    <div className="space-y-3">
                        <p className="text-xs text-gray-500">Nuevo</p>
                        <h1 className="text-lg font-semibold text-gray-900 dark:text-white break-words">{ml.family_name || 'Falta el título'}</h1>
                        <div className="flex items-center gap-3">
                            <span className="text-[11px] text-gray-400">Título <Counter value={ml.family_name} max={rules?.max_title_length ?? 60} /></span>
                            {rules?.min_price && <span className="text-[11px] text-gray-400">Precio mínimo {fmtCLP(rules.min_price)}</span>}
                        </div>
                        <p className="text-3xl font-light text-gray-900 dark:text-white">{fmtCLP(minPrice)}</p>
                        {variants.some((v) => mlPrice(v) !== v.price) && (
                            <p className="text-[11px] text-gray-400">Precio propio de Mercado Libre (el sitio cobra {fmtCLP(Math.min(...variants.map((v) => v.price).filter(Boolean)))}).</p>
                        )}
                        {sizes.length > 0 && (
                            <div>
                                <p className="text-xs text-gray-500 mb-1">Talla</p>
                                <div className="flex flex-wrap gap-1.5">
                                    {sizes.map((s) => <span key={s} className="px-2.5 py-1 rounded-md border border-gray-300 dark:border-slate-600 text-xs">{s}</span>)}
                                </div>
                            </div>
                        )}
                        {colors.length > 0 && (
                            <div>
                                <p className="text-xs text-gray-500 mb-1">Color</p>
                                <div className="flex flex-wrap gap-1.5">
                                    {colors.map((c) => <span key={c} className="px-2.5 py-1 rounded-md border border-gray-300 dark:border-slate-600 text-xs">{c}</span>)}
                                </div>
                            </div>
                        )}
                        <button disabled className="w-full py-2.5 rounded-lg bg-[#3483fa] text-white text-sm font-medium opacity-90 cursor-default">Comprar ahora</button>
                    </div>
                </div>

                <div className="mt-5 rounded-lg bg-blue-50 dark:bg-blue-950/40 border border-blue-100 dark:border-blue-900 px-3 py-2 text-xs text-blue-800 dark:text-blue-300">
                    En Mercado Libre Chile cada talla y color se publica como un ítem propio: se crearán <strong>{variants.length}</strong> publicaciones con este mismo título y descripción.
                </div>

                {rows.length > 0 && (
                    <div className="mt-5">
                        <h2 className="text-base font-semibold mb-2">Características principales</h2>
                        <table className="w-full text-sm">
                            <tbody>
                                {rows.map(([k, v], i) => (
                                    <tr key={i} className={i % 2 ? '' : 'bg-gray-50 dark:bg-slate-800/60'}>
                                        <th className="text-left font-medium px-3 py-1.5 w-2/5">{k}</th>
                                        <td className="px-3 py-1.5">{v}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                <div className="mt-5">
                    <h2 className="text-base font-semibold mb-2">Descripción</h2>
                    <p className="text-sm text-gray-700 dark:text-gray-300 whitespace-pre-wrap">{ml.description || 'Falta la descripción'}</p>
                </div>
            </div>
        </div>
    );
}
