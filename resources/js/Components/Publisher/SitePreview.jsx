import { useMemo } from 'react';
import { fmtCLP, sanitizeHtml } from './utils';
import { Gallery, Counter } from './ui';

const SITE_HOST = 'gycconfecciones.cl';

export default function SitePreview({ payload, images }) {
    const site = payload.channels?.site || {};
    const product = payload.product || {};
    const variants = product.variants || [];

    const prices = variants.map((v) => v.price).filter(Boolean);
    const minPrice = prices.length ? Math.min(...prices) : 0;
    const sizes = [...new Set(variants.map((v) => v.size).filter(Boolean))];
    const colors = [...new Set(variants.map((v) => v.color).filter(Boolean))];
    const html = useMemo(() => sanitizeHtml(site.description_html), [site.description_html]);

    return (
        <div className="space-y-6">
            {/* Cómo se vería en Google */}
            <div>
                <p className="text-xs font-medium text-gray-500 dark:text-gray-400 mb-2">Así aparecería en Google</p>
                <div className="rounded-xl border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-900 p-4">
                    <p className="text-xs text-gray-600 dark:text-gray-400 truncate">{SITE_HOST} › producto › {site.slug || '…'}</p>
                    <p className="text-lg leading-snug text-[#1a0dab] dark:text-[#8ab4f8] mt-0.5 break-words">{site.seo_title || 'Falta el título SEO'}</p>
                    <p className="text-sm text-gray-600 dark:text-gray-300 mt-1 break-words">{site.meta_description || 'Falta la meta description'}</p>
                    <div className="flex gap-4 mt-2">
                        <span className="text-[11px] text-gray-400">Título <Counter value={site.seo_title} ideal={60} /></span>
                        <span className="text-[11px] text-gray-400">Descripción <Counter value={site.meta_description} ideal={160} /></span>
                    </div>
                    {site.focus_keyword && <p className="text-[11px] text-gray-400 mt-1">Palabra clave: <strong>{site.focus_keyword}</strong></p>}
                </div>
            </div>

            {/* Ficha de producto del sitio */}
            <div className="rounded-xl border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-900 p-4">
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-5">
                    <Gallery images={images} name={product.name} />
                    <div className="space-y-3">
                        <h1 className="text-xl font-semibold text-gray-900 dark:text-white break-words">{product.name || 'Producto sin nombre'}</h1>
                        {product.brand && <p className="text-xs text-gray-500">{product.brand}</p>}
                        <p className="text-2xl font-bold text-gray-900 dark:text-white">
                            {variants.length > 1 && prices.length > 1 && Math.min(...prices) !== Math.max(...prices) ? 'Desde ' : ''}{fmtCLP(minPrice)}
                        </p>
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
                        <button disabled className="w-full py-2.5 rounded-lg bg-brand-500 text-white text-sm font-medium opacity-90 cursor-default">Agregar al carro</button>
                        {(site.bullets || []).length > 0 && (
                            <ul className="list-disc pl-5 text-sm text-gray-700 dark:text-gray-300 space-y-0.5">
                                {site.bullets.map((b, i) => <li key={i}>{b}</li>)}
                            </ul>
                        )}
                    </div>
                </div>

                <div
                    className="mt-6 text-sm text-gray-700 dark:text-gray-300 leading-relaxed [&_h2]:text-base [&_h2]:font-semibold [&_h2]:mt-4 [&_h2]:mb-1 [&_h3]:font-semibold [&_p]:mb-2 [&_ul]:list-disc [&_ul]:pl-5 [&_ol]:list-decimal [&_ol]:pl-5"
                    dangerouslySetInnerHTML={{ __html: html }}
                />

                {(site.faq || []).length > 0 && (
                    <div className="mt-6">
                        <h2 className="text-base font-semibold mb-2">Preguntas frecuentes</h2>
                        <div className="divide-y divide-gray-200 dark:divide-slate-700 border-y border-gray-200 dark:border-slate-700">
                            {site.faq.map((f, i) => (
                                <details key={i} className="py-2 text-sm">
                                    <summary className="cursor-pointer font-medium">{f.question}</summary>
                                    <p className="mt-1 text-gray-600 dark:text-gray-400">{f.answer}</p>
                                </details>
                            ))}
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}
