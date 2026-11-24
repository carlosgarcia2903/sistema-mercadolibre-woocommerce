import React from 'react';
export const inputCls =
    'w-full rounded-lg border-gray-300 dark:border-slate-700 dark:bg-slate-800 dark:text-gray-100 text-sm focus:border-brand-500 focus:ring-brand-500';
export const labelCls = 'block text-xs font-medium text-gray-500 dark:text-gray-400 mb-1';

export function Field({ label, hint, counter, children }) {
    return (
        <div>
            <div className="flex items-baseline justify-between">
                <label className={labelCls}>{label}</label>
                {counter}
            </div>
            {children}
            {hint && <p className="text-[11px] text-gray-400 mt-1">{hint}</p>}
        </div>
    );
}

export function Counter({ value, max, ideal }) {
    const len = (value || '').length;
    const limit = max ?? ideal;
    const color = len > limit ? 'text-red-500' : len > limit * 0.9 ? 'text-amber-600' : 'text-gray-400';
    return <span className={`text-[11px] ${color}`}>{len}/{limit}</span>;
}

export function Issues({ section }) {
    if (!section) return null;
    const { errors = [], warnings = [] } = section;
    if (!errors.length && !warnings.length) return null;
    return (
        <div className="space-y-2 mb-4">
            {errors.length > 0 && (
                <div className="rounded-lg border border-red-200 dark:border-red-900 bg-red-50 dark:bg-red-950/40 px-3 py-2 text-xs text-red-700 dark:text-red-300">
                    <p className="font-medium mb-1">Por corregir ({errors.length})</p>
                    <ul className="list-disc pl-4 space-y-0.5">{errors.map((e, i) => <li key={i}>{e}</li>)}</ul>
                </div>
            )}
            {warnings.length > 0 && (
                <div className="rounded-lg border border-amber-200 dark:border-amber-900 bg-amber-50 dark:bg-amber-950/40 px-3 py-2 text-xs text-amber-800 dark:text-amber-300">
                    <p className="font-medium mb-1">Avisos ({warnings.length})</p>
                    <ul className="list-disc pl-4 space-y-0.5">{warnings.map((e, i) => <li key={i}>{e}</li>)}</ul>
                </div>
            )}
        </div>
    );
}

export function Gallery({ images, name }) {
    const [i, setI] = React.useState(0);
    const current = images[Math.min(i, images.length - 1)];
    return (
        <div>
            <div className="aspect-square rounded-xl bg-gray-100 dark:bg-slate-800 overflow-hidden flex items-center justify-center">
                {current ? (
                    <img src={current} alt={name} className="w-full h-full object-contain" />
                ) : (
                    <span className="text-xs text-gray-400 px-6 text-center">Sin fotos: adjunta fotos en el chat</span>
                )}
            </div>
            {images.length > 1 && (
                <div className="flex gap-2 mt-2 overflow-x-auto">
                    {images.map((src, idx) => (
                        <button key={src + idx} onClick={() => setI(idx)} className={`shrink-0 w-12 h-12 rounded-md overflow-hidden border-2 ${idx === i ? 'border-brand-500' : 'border-transparent'}`}>
                            <img src={src} alt="" className="w-full h-full object-cover" />
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}
