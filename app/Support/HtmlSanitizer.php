<?php

namespace App\Support;

use DOMDocument;
use DOMNode;

/**
 * Limpia el HTML que escribe la IA antes de entregarlo al sitio: reconstruye el contenido
 * desde cero con una lista corta de etiquetas y SIN atributos (nada de onclick, href,
 * src ni style). Misma lista que el saneador del navegador en el publicador.
 */
class HtmlSanitizer
{
    const ALLOWED = ['h2', 'h3', 'h4', 'p', 'ul', 'ol', 'li', 'strong', 'b', 'em', 'i', 'br'];
    const DROP_WITH_CONTENT = ['script', 'style', 'iframe', 'object', 'embed', 'noscript', 'template', 'svg', 'math', 'form', 'textarea', 'select', 'head', 'title'];

    public static function clean(?string $html): string
    {
        $html = trim((string) $html);
        if ($html === '') {
            return '';
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // El prefijo XML fuerza UTF-8; el contenedor evita que libxml invente <html><body>.
        $doc->loadHTML('<?xml encoding="utf-8" ?><div id="root">' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('root');

        return $root ? trim(self::walk($root)) : '';
    }

    protected static function walk(DOMNode $node): string
    {
        $out = '';

        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $out .= htmlspecialchars($child->textContent, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
                continue;
            }
            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue; // comentarios, instrucciones de proceso…
            }

            $tag = strtolower($child->nodeName);
            if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                continue;
            }

            $inner = self::walk($child);

            if (!in_array($tag, self::ALLOWED, true)) {
                $out .= $inner;
            } elseif ($tag === 'br') {
                $out .= '<br>';
            } else {
                $out .= "<{$tag}>{$inner}</{$tag}>";
            }
        }

        return $out;
    }

    /** Texto plano → HTML con párrafos (para productos sin contenido HTML propio). */
    public static function fromPlainText(?string $text): string
    {
        $paragraphs = preg_split('/\R{2,}/', trim((string) $text)) ?: [];

        return collect($paragraphs)
            ->map(fn ($p) => trim($p))
            ->filter()
            ->map(fn ($p) => '<p>' . nl2br(htmlspecialchars($p, ENT_NOQUOTES, 'UTF-8'), false) . '</p>')
            ->implode('');
    }
}
