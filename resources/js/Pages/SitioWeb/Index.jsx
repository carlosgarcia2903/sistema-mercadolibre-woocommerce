import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import Modal from '@/Components/Modal';
import { FlashBar, ImageField, LinkPicker, inputCls, labelCls, uid } from '@/Components/Site/Fields';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Reorder } from 'framer-motion';
import { useState } from 'react';

const TABS = [['menus', 'Menús'], ['home', 'Home'], ['ajustes', 'Ajustes'], ['paginas', 'Páginas'], ['envios', 'Envíos']];
const card = 'bg-white dark:bg-slate-900 rounded-2xl shadow-sm border border-gray-100 dark:border-slate-800 p-5';
const btnPrimary = 'px-5 py-2 rounded-xl bg-violet-600 text-white text-sm font-medium shadow-sm shadow-violet-600/30 hover:bg-violet-700 disabled:opacity-50';
const btnGhost = 'px-3 py-1.5 rounded-lg border border-gray-300 dark:border-slate-600 text-sm hover:bg-gray-50 dark:hover:bg-slate-800';

const withKeys = (list, extra = (x) => x) => (list || []).map((x) => extra({ ...x, _k: uid() }));
const blankLink = { label: '', type: 'link', value: '', visible: true };

function Handle() {
    return <span className="cursor-grab active:cursor-grabbing text-gray-300 select-none px-1" title="Arrastrar para ordenar">⠿</span>;
}

/** Fila de menú: nombre + destino + visible. Sirve para ítems del header, submenús y enlaces del footer. */
function LinkRow({ item, onChange, onRemove, options, errors, path, children }) {
    const set = (patch) => onChange({ ...item, ...patch });
    return (
        <div className="rounded-xl border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-900 p-3 space-y-2">
            <div className="flex flex-wrap items-center gap-2">
                <Handle />
                <input className={`${inputCls} !w-44`} value={item.label} onChange={(e) => set({ label: e.target.value })} placeholder="Nombre visible" />
                <LinkPicker value={item} onChange={(l) => set(l)} options={options} error={errors?.[`${path}.value`] || errors?.[`${path}.type`]} />
                <label className="flex items-center gap-1 text-xs ml-auto"><input type="checkbox" className="rounded" checked={item.visible} onChange={(e) => set({ visible: e.target.checked })} /> Visible</label>
                <button type="button" onClick={onRemove} className="text-red-500 hover:text-red-600 text-sm" title="Quitar">✕</button>
            </div>
            {errors?.[`${path}.label`] && <p className="text-xs text-red-500">{errors[`${path}.label`]}</p>}
            {children}
        </div>
    );
}

function MenusTab({ menu, options, errors }) {
    const [header, setHeader] = useState(() => withKeys(menu.header, (i) => ({ ...i, children: withKeys(i.children) })));
    const [footer, setFooter] = useState(() => withKeys(menu.footer, (c) => ({ ...c, links: withKeys(c.links) })));
    const [saving, setSaving] = useState(false);

    const patchHeader = (k, next) => setHeader((h) => h.map((i) => (i._k === k ? next : i)));
    const patchCol = (k, next) => setFooter((f) => f.map((c) => (c._k === k ? next : c)));

    function save() {
        setSaving(true);
        router.put(route('site.menu'), { header, footer }, { preserveScroll: true, onFinish: () => setSaving(false) });
    }

    return (
        <div className="space-y-6">
            <section className={card}>
                <div className="flex items-center justify-between mb-3">
                    <div><h2 className="font-semibold">Menú del encabezado</h2><p className="text-xs text-gray-500">Arrastra para ordenar. Cada ítem puede tener un nivel de submenú.</p></div>
                    <button type="button" className={btnGhost} onClick={() => setHeader((h) => [...h, { ...blankLink, type: 'catalog', _k: uid(), children: [] }])}>＋ Ítem</button>
                </div>
                {errors?.header && <p className="text-xs text-red-500 mb-2">{errors.header}</p>}
                <Reorder.Group axis="y" values={header} onReorder={setHeader} className="space-y-2">
                    {header.map((item, i) => (
                        <Reorder.Item key={item._k} value={item}>
                            <LinkRow item={item} options={options} errors={errors} path={`header.${i}`} onChange={(n) => patchHeader(item._k, n)} onRemove={() => setHeader((h) => h.filter((x) => x._k !== item._k))}>
                                <div className="pl-6 space-y-2">
                                    <Reorder.Group axis="y" values={item.children} onReorder={(c) => patchHeader(item._k, { ...item, children: c })} className="space-y-2">
                                        {item.children.map((child, j) => (
                                            <Reorder.Item key={child._k} value={child}>
                                                <LinkRow item={child} options={options} errors={errors} path={`header.${i}.children.${j}`}
                                                    onChange={(n) => patchHeader(item._k, { ...item, children: item.children.map((c) => (c._k === child._k ? n : c)) })}
                                                    onRemove={() => patchHeader(item._k, { ...item, children: item.children.filter((c) => c._k !== child._k) })} />
                                            </Reorder.Item>
                                        ))}
                                    </Reorder.Group>
                                    <button type="button" className="text-xs text-violet-600 hover:text-violet-700" onClick={() => patchHeader(item._k, { ...item, children: [...item.children, { ...blankLink, _k: uid() }] })}>＋ Submenú</button>
                                </div>
                            </LinkRow>
                        </Reorder.Item>
                    ))}
                </Reorder.Group>
                {header.length === 0 && <p className="text-sm text-gray-400 py-4 text-center">Sin ítems. Mientras ningún menú se guarde, el sitio usa el suyo por defecto.</p>}
            </section>

            <section className={card}>
                <div className="flex items-center justify-between mb-3">
                    <div><h2 className="font-semibold">Menú del pie de página</h2><p className="text-xs text-gray-500">Columnas con título y enlaces. Máximo 6 columnas.</p></div>
                    <button type="button" className={btnGhost} onClick={() => setFooter((f) => [...f, { label: '', visible: true, links: [], _k: uid() }])}>＋ Columna</button>
                </div>
                {errors?.footer && <p className="text-xs text-red-500 mb-2">{errors.footer}</p>}
                <Reorder.Group axis="y" values={footer} onReorder={setFooter} className="space-y-3">
                    {footer.map((col, i) => (
                        <Reorder.Item key={col._k} value={col}>
                            <div className="rounded-xl border border-gray-200 dark:border-slate-700 p-3 space-y-2">
                                <div className="flex items-center gap-2">
                                    <Handle />
                                    <input className={`${inputCls} !w-56`} value={col.label} onChange={(e) => patchCol(col._k, { ...col, label: e.target.value })} placeholder="Título de la columna" />
                                    <label className="flex items-center gap-1 text-xs ml-auto"><input type="checkbox" className="rounded" checked={col.visible} onChange={(e) => patchCol(col._k, { ...col, visible: e.target.checked })} /> Visible</label>
                                    <button type="button" onClick={() => setFooter((f) => f.filter((c) => c._k !== col._k))} className="text-red-500 text-sm">✕</button>
                                </div>
                                {errors?.[`footer.${i}.label`] && <p className="text-xs text-red-500">{errors[`footer.${i}.label`]}</p>}
                                <div className="pl-6 space-y-2">
                                    <Reorder.Group axis="y" values={col.links} onReorder={(l) => patchCol(col._k, { ...col, links: l })} className="space-y-2">
                                        {col.links.map((link, j) => (
                                            <Reorder.Item key={link._k} value={link}>
                                                <LinkRow item={link} options={options} errors={errors} path={`footer.${i}.links.${j}`}
                                                    onChange={(n) => patchCol(col._k, { ...col, links: col.links.map((l) => (l._k === link._k ? n : l)) })}
                                                    onRemove={() => patchCol(col._k, { ...col, links: col.links.filter((l) => l._k !== link._k) })} />
                                            </Reorder.Item>
                                        ))}
                                    </Reorder.Group>
                                    <button type="button" className="text-xs text-violet-600 hover:text-violet-700" onClick={() => patchCol(col._k, { ...col, links: [...col.links, { ...blankLink, _k: uid() }] })}>＋ Enlace</button>
                                </div>
                            </div>
                        </Reorder.Item>
                    ))}
                </Reorder.Group>
            </section>

            <div className="flex justify-end"><button type="button" className={btnPrimary} disabled={saving} onClick={save}>{saving ? 'Guardando…' : 'Guardar menús'}</button></div>
        </div>
    );
}

/** Un bloque del home: puede dejarse sin personalizar (el sitio usa su valor por defecto). */
function Block({ title, hint, value, onToggle, children }) {
    return (
        <section className={card}>
            <div className="flex items-center justify-between gap-3 mb-3">
                <div><h2 className="font-semibold">{title}</h2>{hint && <p className="text-xs text-gray-500">{hint}</p>}</div>
                <label className="flex items-center gap-2 text-xs whitespace-nowrap"><input type="checkbox" className="rounded" checked={value !== null} onChange={(e) => onToggle(e.target.checked)} /> Personalizar</label>
            </div>
            {value === null ? <p className="text-sm text-gray-400">Sin personalizar: el sitio usa su contenido por defecto.</p> : children}
        </section>
    );
}

function CtaEditor({ value, onChange, options, label, path, errors, hint }) {
    const cta = value || { label: '', type: 'catalog', value: '' };
    return (
        <div className="space-y-1">
            <label className={labelCls}>{label}</label>
            <div className="flex flex-wrap gap-2 items-start">
                <input className={`${inputCls} !w-52`} value={cta.label} onChange={(e) => onChange({ ...cta, label: e.target.value })} placeholder="Texto del botón" />
                <LinkPicker value={cta} onChange={(l) => onChange({ ...cta, ...l })} options={options} error={errors?.[`${path}.value`] || errors?.[`${path}.type`]} />
            </div>
            {errors?.[`${path}.label`] && <p className="text-xs text-red-500">{errors[`${path}.label`]}</p>}
            {hint && <p className="text-[11px] text-gray-400">{hint}</p>}
        </div>
    );
}

function HomeTab({ home, options, errors }) {
    const [hero, setHero] = useState(home.hero);
    const [cats, setCats] = useState(home.categories ? { ...home.categories, items: withKeys(home.categories.items) } : null);
    const [sections, setSections] = useState(home.sections ? withKeys(home.sections) : null);
    const [benefits, setBenefits] = useState(home.benefits ? withKeys(home.benefits) : null);
    const [saving, setSaving] = useState(false);
    const err = (k) => errors?.[k] && <p className="text-xs text-red-500 mt-1">{errors[k]}</p>;

    const emptyHero = { eyebrow: '', title: '', title_accent: '', text: '', image: '', primary_cta: { label: '', type: 'catalog', value: '' }, secondary_cta: { label: '', type: 'link', value: '' } };
    const setH = (k) => (e) => setHero((h) => ({ ...h, [k]: e.target.value }));
    const newSection = (first) => ({ _k: uid(), eyebrow: first ? 'Recién llegados' : '', title: first ? 'Novedades' : '', limit: 8, source: { type: 'latest', value: '' },
        cta: first ? { label: 'Ver catálogo', type: 'catalog', value: '' } : { label: '', type: 'catalog', value: '' } });
    const patch = (list, setList, k, next) => setList(list.map((x) => (x._k === k ? next : x)));

    function save() {
        setSaving(true);
        router.put(route('site.home'), { hero, categories: cats, sections, benefits }, { preserveScroll: true, onFinish: () => setSaving(false) });
    }

    return (
        <div className="space-y-6">
            <Block title="Portada (hero)" hint="Texto grande, imagen y dos botones." value={hero} onToggle={(on) => setHero(on ? emptyHero : null)}>
                {hero && (
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div><label className={labelCls}>Antetítulo</label><input className={inputCls} value={hero.eyebrow} onChange={setH('eyebrow')} />{err('hero.eyebrow')}</div>
                        <div />
                        <div><label className={labelCls}>Título</label><input className={inputCls} value={hero.title} onChange={setH('title')} />{err('hero.title')}</div>
                        <div><label className={labelCls}>Parte destacada del título (acento)</label><input className={inputCls} value={hero.title_accent} onChange={setH('title_accent')} />{err('hero.title_accent')}</div>
                        <div className="sm:col-span-2"><label className={labelCls}>Texto</label><textarea rows={3} className={inputCls} value={hero.text} onChange={setH('text')} />{err('hero.text')}</div>
                        <div className="sm:col-span-2"><ImageField label="Imagen" value={hero.image} onChange={(p) => setHero((h) => ({ ...h, image: p }))} hint="Mínimo 300 px por lado; mejor 1600 px de ancho." />{err('hero.image')}</div>
                        <div className="sm:col-span-2"><CtaEditor label="Botón principal" value={hero.primary_cta} onChange={(c) => setHero((h) => ({ ...h, primary_cta: c }))} options={options} path="hero.primary_cta" errors={errors} /></div>
                        <div className="sm:col-span-2"><CtaEditor label="Botón secundario" value={hero.secondary_cta} onChange={(c) => setHero((h) => ({ ...h, secondary_cta: c }))} options={options} path="hero.secondary_cta" errors={errors} /></div>
                    </div>
                )}
            </Block>

            <Block title="Tarjetas de categorías" hint="Elige la categoría, una imagen y una frase. Si no subes imagen se usa el banner de la categoría." value={cats} onToggle={(on) => setCats(on ? { eyebrow: '', title: '', items: [] } : null)}>
                {cats && (
                    <div className="space-y-3">
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div><label className={labelCls}>Antetítulo</label><input className={inputCls} value={cats.eyebrow} onChange={(e) => setCats({ ...cats, eyebrow: e.target.value })} /></div>
                            <div><label className={labelCls}>Título</label><input className={inputCls} value={cats.title} onChange={(e) => setCats({ ...cats, title: e.target.value })} /></div>
                        </div>
                        <Reorder.Group axis="y" values={cats.items} onReorder={(items) => setCats({ ...cats, items })} className="space-y-2">
                            {cats.items.map((it, i) => (
                                <Reorder.Item key={it._k} value={it}>
                                    <div className="rounded-xl border border-gray-200 dark:border-slate-700 p-3 flex flex-wrap gap-3 items-start">
                                        <Handle />
                                        <div>
                                            <select className={`${inputCls} !w-44`} value={it.category} onChange={(e) => patch(cats.items, (items) => setCats({ ...cats, items }), it._k, { ...it, category: e.target.value })}>
                                                <option value="">— Categoría —</option>
                                                {options.categories.map((c) => <option key={c.slug} value={c.slug}>{c.name}</option>)}
                                            </select>{err(`categories.items.${i}.category`)}
                                        </div>
                                        <input className={`${inputCls} !w-40`} placeholder="Nombre (opcional)" value={it.label} onChange={(e) => patch(cats.items, (items) => setCats({ ...cats, items }), it._k, { ...it, label: e.target.value })} />
                                        <input className={`${inputCls} !w-64`} placeholder="Frase" value={it.tagline} onChange={(e) => patch(cats.items, (items) => setCats({ ...cats, items }), it._k, { ...it, tagline: e.target.value })} />
                                        <ImageField value={it.image} onChange={(p) => patch(cats.items, (items) => setCats({ ...cats, items }), it._k, { ...it, image: p })} />
                                        <button type="button" className="text-red-500 ml-auto" onClick={() => setCats({ ...cats, items: cats.items.filter((x) => x._k !== it._k) })}>✕</button>
                                    </div>
                                </Reorder.Item>
                            ))}
                        </Reorder.Group>
                        <button type="button" className={btnGhost} onClick={() => setCats({ ...cats, items: [...cats.items, { _k: uid(), category: '', label: '', tagline: '', image: '' }] })}>＋ Tarjeta</button>
                        {cats.items.length === 0 && <p className="text-xs text-gray-400">Sin tarjetas: el bloque se oculta en el sitio.</p>}
                    </div>
                )}
            </Block>

            <Block title="Secciones de productos" hint="Cada sección muestra productos de un origen y puede tener un botón debajo." value={sections} onToggle={(on) => setSections(on ? [newSection(true)] : null)}>
                {sections && (
                    <div className="space-y-3">
                        <Reorder.Group axis="y" values={sections} onReorder={setSections} className="space-y-3">
                            {sections.map((s, i) => {
                                const set = (next) => patch(sections, setSections, s._k, { ...s, ...next });
                                const list = { category: options.categories.map((c) => ({ value: c.slug, label: c.name })), gender: options.genders, age_group: options.ages }[s.source.type];
                                return (
                                    <Reorder.Item key={s._k} value={s}>
                                        <div className="rounded-xl border border-gray-200 dark:border-slate-700 p-4 space-y-3">
                                            <div className="flex items-center gap-2"><Handle /><span className="text-sm font-medium">Sección {i + 1}</span><button type="button" className="text-red-500 ml-auto" onClick={() => setSections(sections.filter((x) => x._k !== s._k))}>✕ Quitar</button></div>
                                            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                                <div><label className={labelCls}>Antetítulo</label><input className={inputCls} value={s.eyebrow} onChange={(e) => set({ eyebrow: e.target.value })} />{err(`sections.${i}.eyebrow`)}</div>
                                                <div><label className={labelCls}>Título</label><input className={inputCls} value={s.title} onChange={(e) => set({ title: e.target.value })} />{err(`sections.${i}.title`)}</div>
                                                <div><label className={labelCls}>Cantidad (1 a 24)</label><input type="number" min="1" max="24" className={inputCls} value={s.limit} onChange={(e) => set({ limit: e.target.value })} />{err(`sections.${i}.limit`)}</div>
                                                <div><label className={labelCls}>Origen</label>
                                                    <select className={inputCls} value={s.source.type} onChange={(e) => set({ source: { type: e.target.value, value: '' } })}>
                                                        {options.sources.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                                                    </select>{err(`sections.${i}.source.type`)}
                                                </div>
                                                {list && (
                                                    <div><label className={labelCls}>Cuál</label>
                                                        <select className={inputCls} value={s.source.value} onChange={(e) => set({ source: { ...s.source, value: e.target.value } })}>
                                                            <option value="">— Elegir —</option>
                                                            {list.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                                                        </select>{err(`sections.${i}.source.value`)}
                                                    </div>
                                                )}
                                            </div>
                                            <CtaEditor label="Botón debajo de la sección (opcional)" value={s.cta} onChange={(cta) => set({ cta })} options={options} path={`sections.${i}.cta`} errors={errors} hint="Si dejas el texto vacío no se muestra botón." />
                                        </div>
                                    </Reorder.Item>
                                );
                            })}
                        </Reorder.Group>
                        <button type="button" className={btnGhost} onClick={() => setSections([...sections, newSection(sections.length === 0)])}>＋ Sección</button>
                        {sections.length === 0 && <p className="text-xs text-gray-400">Sin secciones: el bloque se oculta en el sitio.</p>}
                    </div>
                )}
            </Block>

            <Block title="Beneficios" hint="Iconos con título y texto corto (envíos, pago, etc.)." value={benefits} onToggle={(on) => setBenefits(on ? [] : null)}>
                {benefits && (
                    <div className="space-y-2">
                        <Reorder.Group axis="y" values={benefits} onReorder={setBenefits} className="space-y-2">
                            {benefits.map((b, i) => (
                                <Reorder.Item key={b._k} value={b}>
                                    <div className="rounded-xl border border-gray-200 dark:border-slate-700 p-3 flex flex-wrap gap-2 items-start">
                                        <Handle />
                                        <input className={`${inputCls} !w-16 text-center`} value={b.icon} onChange={(e) => patch(benefits, setBenefits, b._k, { ...b, icon: e.target.value })} placeholder="🚚" />
                                        <div><input className={`${inputCls} !w-52`} value={b.title} onChange={(e) => patch(benefits, setBenefits, b._k, { ...b, title: e.target.value })} placeholder="Título" />{err(`benefits.${i}.title`)}</div>
                                        <input className={`${inputCls} !w-72`} value={b.text} onChange={(e) => patch(benefits, setBenefits, b._k, { ...b, text: e.target.value })} placeholder="Texto" />
                                        <button type="button" className="text-red-500 ml-auto" onClick={() => setBenefits(benefits.filter((x) => x._k !== b._k))}>✕</button>
                                    </div>
                                </Reorder.Item>
                            ))}
                        </Reorder.Group>
                        <button type="button" className={btnGhost} onClick={() => setBenefits([...benefits, { _k: uid(), icon: '', title: '', text: '' }])}>＋ Beneficio</button>
                    </div>
                )}
            </Block>

            <div className="flex justify-end"><button type="button" className={btnPrimary} disabled={saving} onClick={save}>{saving ? 'Guardando…' : 'Guardar home'}</button></div>
        </div>
    );
}

function SettingsTab({ settings, errors }) {
    const [f, setF] = useState({ announcement: '', footer_about: '', whatsapp: '', whatsapp_label: '', footer_note: '', ...(settings || {}) });
    const [saving, setSaving] = useState(false);
    const set = (k) => (e) => setF((x) => ({ ...x, [k]: e.target.value }));
    const err = (k) => errors?.[k] && <p className="text-xs text-red-500 mt-1">{errors[k]}</p>;

    return (
        <div className={`${card} space-y-4`}>
            <div><label className={labelCls}>Anuncio superior (barra de arriba)</label><input className={inputCls} value={f.announcement} onChange={set('announcement')} />{err('announcement')}</div>
            <div><label className={labelCls}>Texto del pie de página</label><textarea rows={2} className={inputCls} value={f.footer_about} onChange={set('footer_about')} />{err('footer_about')}</div>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div><label className={labelCls}>WhatsApp (con código de país, solo números)</label><input className={inputCls} value={f.whatsapp} onChange={set('whatsapp')} placeholder="56912345678" />{err('whatsapp')}</div>
                <div><label className={labelCls}>Cómo se muestra el número</label><input className={inputCls} value={f.whatsapp_label} onChange={set('whatsapp_label')} placeholder="+56 9 1234 5678" />{err('whatsapp_label')}</div>
            </div>
            <div><label className={labelCls}>Nota final del pie de página</label><input className={inputCls} value={f.footer_note} onChange={set('footer_note')} />{err('footer_note')}</div>
            <div className="flex justify-end"><button type="button" className={btnPrimary} disabled={saving} onClick={() => { setSaving(true); router.put(route('site.settings'), f, { preserveScroll: true, onFinish: () => setSaving(false) }); }}>{saving ? 'Guardando…' : 'Guardar ajustes'}</button></div>
        </div>
    );
}

const EMPTY_PAGE = { title: '', slug: '', body_html: '', seo_title: '', seo_description: '', is_active: true };

function PagesTab({ pages, paths, errors }) {
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(EMPTY_PAGE);
    const [saving, setSaving] = useState(false);
    const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value }));
    const err = (k) => errors?.[k] && <p className="text-xs text-red-500 mt-1">{errors[k]}</p>;

    function open(p) {
        setEditing(p);
        setForm(p === 'new' ? EMPTY_PAGE : { title: p.title, slug: p.slug, body_html: p.body_html || '', seo_title: p.seo_title || '', seo_description: p.seo_description || '', is_active: p.is_active });
    }
    function save(e) {
        e.preventDefault();
        setSaving(true);
        const opts = { preserveScroll: true, onFinish: () => setSaving(false), onSuccess: () => setEditing(null) };
        editing === 'new' ? router.post(route('site.pages.store'), form, opts) : router.patch(route('site.pages.update', editing.id), form, opts);
    }
    function remove() {
        if (!confirm(`¿Eliminar la página «${editing.title}»? Los menús que la usen dejarán de mostrar ese enlace.`)) return;
        router.delete(route('site.pages.destroy', editing.id), { preserveScroll: true, onSuccess: () => setEditing(null) });
    }

    return (
        <div className="space-y-3">
            <div className="flex justify-between items-center">
                <p className="text-sm text-gray-500">Cambios y devoluciones, términos, envíos… Se enlazan desde los menús y los botones.</p>
                <button type="button" className={btnPrimary} onClick={() => open('new')}>＋ Nueva página</button>
            </div>
            <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-sm border border-gray-100 dark:border-slate-800 overflow-hidden">
                <table className="min-w-full text-sm">
                    <tbody>
                        {pages.length === 0 && <tr><td className="py-10 text-center text-gray-400">Aún no hay páginas.</td></tr>}
                        {pages.map((p) => (
                            <tr key={p.id} onClick={() => open(p)} className="border-b border-gray-50 dark:border-slate-800/60 hover:bg-gray-50 dark:hover:bg-slate-800/30 cursor-pointer">
                                <td className="py-2.5 px-5 font-medium">{p.title}</td>
                                <td className="py-2.5 px-4 font-mono text-xs text-gray-500">{paths.page.replace('{slug}', p.slug)}</td>
                                <td className="py-2.5 px-4"><span className={`text-xs px-2 py-0.5 rounded ${p.is_active ? 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300' : 'bg-gray-100 text-gray-600 dark:bg-slate-800 dark:text-gray-300'}`}>{p.is_active ? 'Activa' : 'Oculta'}</span></td>
                                <td className="py-2.5 px-4 text-right text-violet-600 font-medium">Editar</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <Modal show={!!editing} onClose={() => setEditing(null)} maxWidth="2xl">
                {editing && (
                    <form onSubmit={save} className="p-6 space-y-4 bg-white dark:bg-slate-900 text-gray-800 dark:text-gray-100">
                        <h3 className="font-semibold">{editing === 'new' ? 'Nueva página' : `Editar «${editing.title}»`}</h3>
                        <div><label className={labelCls}>Título</label><input className={inputCls} value={form.title} onChange={set('title')} required autoFocus />{err('title')}</div>
                        <div>
                            <label className={labelCls}>URL (slug)</label>
                            <input className={inputCls} value={form.slug} onChange={set('slug')} placeholder="se genera del título" />{err('slug')}
                            {editing !== 'new' && <p className="text-[11px] text-amber-600 mt-1">Una página publicada no puede cambiar de URL: ocúltala primero.</p>}
                        </div>
                        <div>
                            <label className={labelCls}>Contenido (HTML)</label>
                            <textarea rows={10} className={`${inputCls} font-mono text-xs`} value={form.body_html} onChange={set('body_html')} />{err('body_html')}
                            <p className="text-[11px] text-gray-400 mt-1">Se permiten solo: h2, h3, h4, p, ul, ol, li, strong, b, em, i, br. Todo lo demás se elimina al guardar.</p>
                        </div>
                        <div className="rounded-xl bg-gray-50 dark:bg-slate-800/60 p-4 space-y-3">
                            <p className="text-sm font-medium">SEO</p>
                            <div><label className={labelCls}>Título SEO</label><input className={inputCls} value={form.seo_title} onChange={set('seo_title')} /></div>
                            <div><label className={labelCls}>Meta description</label><textarea rows={2} className={inputCls} value={form.seo_description} onChange={set('seo_description')} />{err('seo_description')}</div>
                        </div>
                        <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="rounded" checked={form.is_active} onChange={set('is_active')} /> Activa (visible en el sitio)</label>
                        <div className="flex items-center justify-between pt-2">
                            {editing !== 'new' ? <button type="button" onClick={remove} className="text-sm text-red-500 hover:text-red-600">Eliminar página</button> : <span />}
                            <div className="flex gap-2"><button type="button" onClick={() => setEditing(null)} className={btnGhost}>Cancelar</button><button type="submit" disabled={saving} className={btnPrimary}>{saving ? 'Guardando…' : 'Guardar'}</button></div>
                        </div>
                    </form>
                )}
            </Modal>
        </div>
    );
}

const EMPTY_SHIP = { name: '', description: '', price: 0, seller_cost: '', free_from: '', regions: '', communes: '', is_pickup: false, is_active: true, sort_order: '', use_rates: false, rate_tier: 'S', bulk_over_units: 30, bulk_rate_tier: 'M', region_rates: {} };
const money = (v) => new Intl.NumberFormat('es-CL', { style: 'currency', currency: 'CLP', maximumFractionDigits: 0 }).format(v);

function ShippingTab({ methods, errors, blueRates }) {
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(EMPTY_SHIP);
    const [saving, setSaving] = useState(false);
    const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value }));
    const err = (k) => errors?.[k] && <p className="text-xs text-red-500 mt-1">{errors[k]}</p>;
    const list = (v) => v.split(',').map((x) => x.trim()).filter(Boolean);
    const num = (v) => (v === '' || v === null ? null : v);

    function open(m) {
        setEditing(m);
        setForm(m === 'new' ? EMPTY_SHIP : {
            name: m.name, description: m.description || '', price: m.price, seller_cost: m.seller_cost ?? '', free_from: m.free_from ?? '',
            regions: (m.regions || []).join(', '), communes: (m.communes || []).join(', '), is_pickup: m.is_pickup, is_active: m.is_active, sort_order: m.sort_order,
            use_rates: !!(m.region_rates && Object.keys(m.region_rates).length), rate_tier: m.rate_tier || 'S', bulk_over_units: m.bulk_over_units ?? '', bulk_rate_tier: m.bulk_rate_tier || 'M', region_rates: m.region_rates || {},
        });
    }
    function save(e) {
        e.preventDefault();
        setSaving(true);
        const payload = { ...form, seller_cost: num(form.seller_cost), free_from: num(form.free_from), sort_order: num(form.sort_order), regions: list(form.regions), communes: list(form.communes), region_rates: form.use_rates && !form.is_pickup ? form.region_rates : null, rate_tier: form.use_rates ? form.rate_tier : null, bulk_over_units: form.use_rates ? num(form.bulk_over_units) : null, bulk_rate_tier: form.use_rates && num(form.bulk_over_units) ? form.bulk_rate_tier : null };
        const opts = { preserveScroll: true, onFinish: () => setSaving(false), onSuccess: () => setEditing(null) };
        editing === 'new' ? router.post(route('site.shipping.store'), payload, opts) : router.patch(route('site.shipping.update', editing.id), payload, opts);
    }
    const setRate = (region, tier, v) => setForm((f) => ({ ...f, region_rates: { ...f.region_rates, [region]: { ...(f.region_rates[region] || {}), [tier]: v } } }));
    const loadBlue = (point = false) => setForm((f) => ({ ...f, use_rates: true, region_rates: JSON.parse(JSON.stringify(point ? blueRates.point_table : blueRates.table)), name: f.name || (point ? 'Blue Express (retiro en punto)' : 'Blue Express'), description: f.description || (point ? 'Retira en un Punto Blue Express o Copec' : 'Envío a todo Chile con Blue Express') }));
    function remove() {
        if (!confirm(`¿Eliminar «${editing.name}»? Las órdenes ya hechas no cambian.`)) return;
        router.delete(route('site.shipping.destroy', editing.id), { preserveScroll: true, onSuccess: () => setEditing(null) });
    }

    return (
        <div className="space-y-3">
            <div className="flex justify-between items-center gap-3">
                <p className="text-sm text-gray-500">Métodos que el cliente puede elegir al comprar. Sin métodos activos no se puede comprar.</p>
                <button type="button" className={btnPrimary} onClick={() => open('new')}>＋ Nuevo método</button>
            </div>
            <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-sm border border-gray-100 dark:border-slate-800 overflow-hidden">
                <table className="min-w-full text-sm">
                    <tbody>
                        {methods.length === 0 && <tr><td className="py-10 text-center text-gray-400">Aún no hay métodos de envío.</td></tr>}
                        {methods.map((m) => (
                            <tr key={m.id} onClick={() => open(m)} className="border-b border-gray-50 dark:border-slate-800/60 hover:bg-gray-50 dark:hover:bg-slate-800/30 cursor-pointer">
                                <td className="py-2.5 px-5 font-medium">{m.name}{m.is_pickup && <span className="ml-2 text-xs text-gray-400">retiro</span>}</td>
                                <td className="py-2.5 px-4">{m.region_rates && Object.keys(m.region_rates).length ? <>Tarifa por región <span className="text-xs text-gray-400">· tramo {m.rate_tier} ({blueRates.tiers[m.rate_tier]}){m.bulk_over_units ? `, ${m.bulk_rate_tier} sobre ${m.bulk_over_units} un.` : ''}</span></> : money(m.price)}{m.free_from != null && <span className="text-xs text-gray-400"> · gratis desde {money(m.free_from)}</span>}</td>
                                <td className="py-2.5 px-4"><span className={`text-xs px-2 py-0.5 rounded ${m.is_active ? 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300' : 'bg-gray-100 text-gray-600 dark:bg-slate-800 dark:text-gray-300'}`}>{m.is_active ? 'Activo' : 'Inactivo'}</span></td>
                                <td className="py-2.5 px-4 text-right text-violet-600 font-medium">Editar</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            <Modal show={!!editing} onClose={() => setEditing(null)} maxWidth="2xl">
                {editing && (
                    <form onSubmit={save} className="p-6 space-y-4 bg-white dark:bg-slate-900 text-gray-800 dark:text-gray-100">
                        <h3 className="font-semibold">{editing === 'new' ? 'Nuevo método de envío' : `Editar «${editing.name}»`}</h3>
                        <div><label className={labelCls}>Nombre</label><input className={inputCls} value={form.name} onChange={set('name')} required />{err('name')}</div>
                        <div><label className={labelCls}>Descripción (plazo, courier…)</label><input className={inputCls} value={form.description} onChange={set('description')} />{err('description')}</div>
                        {!form.is_pickup && (
                            <div className="rounded-xl border border-gray-200 dark:border-slate-700 p-3 space-y-3">
                                <label className="flex items-center gap-2 text-sm font-medium"><input type="checkbox" className="rounded" checked={form.use_rates} onChange={set('use_rates')} /> Cobrar según una tabla de tarifas por región y peso (ej. Blue Express)</label>
                                {form.use_rates && (
                                    <>
                                        <div className="flex flex-wrap items-end gap-3">
                                            <div>
                                                <label className={labelCls}>Tramo de peso que se cobra a todos los pedidos</label>
                                                <select className={inputCls} value={form.rate_tier} onChange={set('rate_tier')}>
                                                    {Object.entries(blueRates.tiers).map(([k, label]) => <option key={k} value={k}>{k} · {label}</option>)}
                                                </select>
                                            </div>
                                            <div>
                                                <label className={labelCls}>Con más de (unidades)</label>
                                                <input type="number" min="1" className={`${inputCls} w-32`} value={form.bulk_over_units} onChange={set('bulk_over_units')} placeholder="sin regla" />
                                            </div>
                                            <div>
                                                <label className={labelCls}>se cobra el tramo</label>
                                                <select className={inputCls} value={form.bulk_rate_tier} onChange={set('bulk_rate_tier')}>
                                                    {Object.entries(blueRates.tiers).map(([k, label]) => <option key={k} value={k}>{k} · {label}</option>)}
                                                </select>
                                            </div>
                                            <button type="button" onClick={() => loadBlue(false)} className={btnGhost}>Cargar tarifas Blue Express (a domicilio)</button>
                                            <button type="button" onClick={() => loadBlue(true)} className={btnGhost}>Cargar tarifas Blue Express (punto Blue / Copec)</button>
                                        </div>
                                        <p className="text-xs text-gray-500">El cliente paga la tarifa de su región en el tramo elegido, y ese mismo valor es el costo para la tienda. Solo se ofrece en las regiones con tarifa. Revisa con Blue si los valores incluyen IVA.</p>
                                        <div className="overflow-x-auto max-h-72 overflow-y-auto border border-gray-100 dark:border-slate-800 rounded-lg">
                                            <table className="min-w-full text-xs">
                                                <thead className="sticky top-0 bg-gray-50 dark:bg-slate-800"><tr><th className="text-left px-2 py-1.5">Región</th>{Object.keys(blueRates.tiers).map((t) => <th key={t} className={`px-2 py-1.5 ${t === form.rate_tier ? 'text-violet-600' : ''}`}>{t}</th>)}</tr></thead>
                                                <tbody>
                                                    {Object.keys(form.region_rates).length === 0 && <tr><td colSpan={6} className="px-2 py-4 text-center text-gray-400">Sin tarifas: usa el botón de arriba para cargarlas.</td></tr>}
                                                    {Object.entries(form.region_rates).map(([region, tiers]) => (
                                                        <tr key={region} className="border-t border-gray-50 dark:border-slate-800">
                                                            <td className="px-2 py-1 whitespace-nowrap">{region}</td>
                                                            {Object.keys(blueRates.tiers).map((t) => (
                                                                <td key={t} className="px-1 py-0.5"><input type="number" min="0" className={`${inputCls} !py-1 !px-1.5 w-20 text-right ${t === form.rate_tier ? '!border-violet-400' : ''}`} value={tiers?.[t] ?? ''} onChange={(e) => setRate(region, t, e.target.value)} /></td>
                                                            ))}
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                        {err('region_rates')}
                                    </>
                                )}
                            </div>
                        )}
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div><label className={labelCls}>Precio para el cliente</label><input type="number" min="0" className={inputCls} value={form.price} onChange={set('price')} required />{err('price')}</div>
                            <div><label className={labelCls}>Costo para la tienda</label><input type="number" min="0" className={inputCls} value={form.seller_cost} onChange={set('seller_cost')} placeholder="igual al precio" />{err('seller_cost')}</div>
                            <div><label className={labelCls}>Gratis desde (subtotal)</label><input type="number" min="0" className={inputCls} value={form.free_from} onChange={set('free_from')} placeholder="nunca" />{err('free_from')}</div>
                        </div>
                        <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="rounded" checked={form.is_pickup} onChange={set('is_pickup')} /> Es retiro en tienda (no pide dirección)</label>
                        {!form.is_pickup && !form.use_rates && (
                            <>
                                <div><label className={labelCls}>Solo estas regiones (separadas por coma; vacío = todas)</label><input className={inputCls} value={form.regions} onChange={set('regions')} />{err('regions')}</div>
                                <div><label className={labelCls}>…o estas comunas (separadas por coma)</label><textarea rows={2} className={inputCls} value={form.communes} onChange={set('communes')} />{err('communes')}</div>
                            </>
                        )}
                        <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="rounded" checked={form.is_active} onChange={set('is_active')} /> Activo</label>
                        <div className="flex items-center justify-between pt-2">
                            {editing !== 'new' ? <button type="button" onClick={remove} className="text-sm text-red-500">Eliminar</button> : <span />}
                            <div className="flex gap-2"><button type="button" onClick={() => setEditing(null)} className={btnGhost}>Cancelar</button><button type="submit" disabled={saving} className={btnPrimary}>{saving ? 'Guardando…' : 'Guardar'}</button></div>
                        </div>
                    </form>
                )}
            </Modal>
        </div>
    );
}

export default function Index({ auth, menu, home, settings, pages, shipping, blueRates, options, preview, paths }) {
    const { flash, errors } = usePage().props;
    const [tab, setTab] = useState(() => { try { return localStorage.getItem('site-tab') || 'menus'; } catch { return 'menus'; } });
    const go = (t) => { setTab(t); try { localStorage.setItem('site-tab', t); } catch { /* sin almacenamiento */ } };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Sitio web" />
            <div className="py-6">
                <div className="max-w-5xl mx-auto sm:px-6 lg:px-8 space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h1 className="text-2xl font-bold text-gray-900 dark:text-white">Sitio web</h1>
                            <p className="mt-0.5 text-sm text-gray-500 dark:text-gray-400">Todo lo que ve el público fuera de los productos. Al guardar, el sitio se actualiza solo.</p>
                        </div>
                        <Link href={route('categories.index')} className="px-4 py-2 rounded-xl border border-gray-200 dark:border-slate-700 text-sm text-gray-600 dark:text-gray-300">Categorías y páginas de catálogo →</Link>
                    </div>

                    <FlashBar flash={flash} />
                    {errors && Object.keys(errors).length > 0 && <div className="rounded-xl bg-red-50 dark:bg-red-900/30 border border-red-200 dark:border-red-800 text-red-700 dark:text-red-300 px-4 py-3 text-sm">Revisa los campos marcados en rojo: no se guardó nada.</div>}

                    <div className="flex gap-1 border-b border-gray-200 dark:border-slate-800">
                        {TABS.map(([k, label]) => (
                            <button key={k} onClick={() => go(k)} className={`px-4 py-2 text-sm font-medium -mb-px border-b-2 ${tab === k ? 'border-violet-600 text-violet-600' : 'border-transparent text-gray-500 hover:text-gray-700 dark:hover:text-gray-300'}`}>{label}</button>
                        ))}
                    </div>

                    {tab === 'menus' && <MenusTab menu={menu} options={options} errors={errors} />}
                    {tab === 'home' && <HomeTab home={home} options={options} errors={errors} />}
                    {tab === 'ajustes' && <SettingsTab settings={settings} errors={errors} />}
                    {tab === 'paginas' && <PagesTab pages={pages} paths={paths} errors={errors} />}
                    {tab === 'envios' && <ShippingTab methods={shipping} errors={errors} blueRates={blueRates} />}

                    <details className={card}>
                        <summary className="cursor-pointer text-sm font-medium">Vista previa: lo que recibe el sitio ahora</summary>
                        <p className="text-xs text-gray-500 mt-2">Es la respuesta real de /api/v1/menu y /api/v1/home con lo ya guardado (no incluye cambios sin guardar).</p>
                        <pre className="mt-3 text-xs bg-gray-50 dark:bg-slate-800 rounded-lg p-3 overflow-auto max-h-96">{JSON.stringify(preview, null, 2)}</pre>
                    </details>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
