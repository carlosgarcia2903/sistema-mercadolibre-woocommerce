export const fmtCLP = (n) =>
    new Intl.NumberFormat('es-CL', { style: 'currency', currency: 'CLP', maximumFractionDigits: 0 }).format(n || 0);

export const fmtUSD = (n) => `US$ ${Number(n || 0).toFixed(2)}`;

export const GENDERS = { niña: 'Niña', niño: 'Niño', unisex: 'Unisex' };
export const AGE_GROUPS = { recien_nacido: 'Recién nacido', bebe: 'Bebé', ninos: 'Niños' };

export const TOOL_DONE = {
    find_similar_products: 'Revisó productos parecidos',
    suggest_category: 'Buscó la categoría',
    get_required_attributes: 'Consultó los atributos',
    check_title: 'Revisó el título',
    save_draft: 'Guardó el borrador',
};

export const TOOL_DOING = {
    find_similar_products: 'Revisando productos parecidos…',
    suggest_category: 'Buscando la categoría…',
    get_required_attributes: 'Consultando los atributos…',
    check_title: 'Revisando el título…',
    save_draft: 'Guardando el borrador…',
};

export const errorMessage = (err, fallback = 'Algo salió mal. Intenta de nuevo.') => {
    const data = err?.response?.data;
    if (data?.errors && typeof data.errors === 'object') {
        const first = Object.values(data.errors).flat()[0];
        if (first) return first;
    }
    return data?.message || fallback;
};

// Copia profunda simple del borrador (solo JSON).
export const clone = (v) => JSON.parse(JSON.stringify(v));

const ALLOWED = new Set(['H2', 'H3', 'H4', 'P', 'UL', 'OL', 'LI', 'STRONG', 'B', 'EM', 'I', 'BR']);
const DROP_WITH_CONTENT = new Set(['SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'EMBED', 'NOSCRIPT', 'TEMPLATE']);

/**
 * El HTML del borrador lo escribe un modelo de IA: se reconstruye desde cero con una
 * lista corta de etiquetas y SIN atributos (nada de onclick, href, src ni style).
 */
export function sanitizeHtml(html) {
    const doc = new DOMParser().parseFromString(`<body>${html || ''}</body>`, 'text/html');

    const walk = (node) => {
        let out = '';
        node.childNodes.forEach((child) => {
            if (child.nodeType === Node.TEXT_NODE) {
                out += child.textContent.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            } else if (child.nodeType === Node.ELEMENT_NODE) {
                if (DROP_WITH_CONTENT.has(child.tagName)) return;
                const inner = walk(child);
                const tag = child.tagName.toLowerCase();
                if (!ALLOWED.has(child.tagName)) {
                    out += inner;
                } else if (child.tagName === 'BR') {
                    out += '<br>';
                } else {
                    out += `<${tag}>${inner}</${tag}>`;
                }
            }
        });
        return out;
    };

    return walk(doc.body);
}

/** «Body Bebé Algodón» → «body-bebe-algodon» (para la URL del sitio). */
export const slugify = (text) =>
    String(text || '')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
