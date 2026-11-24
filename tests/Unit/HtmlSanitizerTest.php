<?php

namespace Tests\Unit;

use App\Support\HtmlSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HtmlSanitizerTest extends TestCase
{
    public function test_keeps_the_allowed_tags_without_attributes(): void
    {
        $html = '<h2 class="x" onclick="a()">Título</h2><p style="color:red">Texto <strong id="1">fuerte</strong><br/>y <em>énfasis</em></p><ul><li>Uno</li></ul>';

        $this->assertSame('<h2>Título</h2><p>Texto <strong>fuerte</strong><br>y <em>énfasis</em></p><ul><li>Uno</li></ul>', HtmlSanitizer::clean($html));
    }

    #[DataProvider('attacks')]
    public function test_removes_active_content(string $input, string $mustNotContain): void
    {
        $this->assertStringNotContainsStringIgnoringCase($mustNotContain, HtmlSanitizer::clean($input));
    }

    public static function attacks(): array
    {
        return [
            'script' => ['<p>hola</p><script>alert(1)</script>', 'alert'],
            'script en mayúsculas' => ['<SCRIPT>alert(1)</SCRIPT>', 'alert'],
            'evento' => ['<p onmouseover="x()">hola</p>', 'onmouseover'],
            'enlace javascript' => ['<a href="javascript:alert(1)">clic</a>', 'javascript'],
            'imagen' => ['<img src=x onerror=alert(1)>', 'onerror'],
            'iframe' => ['<iframe src="https://malo.cl"></iframe>', 'malo.cl'],
            'svg' => ['<svg><script>alert(1)</script></svg>', 'alert'],
            'style' => ['<style>body{display:none}</style><p>x</p>', 'display'],
            'formulario' => ['<form action="https://malo.cl"><input name=a></form>', 'malo.cl'],
            'comentario' => ['<!-- <script>alert(1)</script> --><p>x</p>', 'alert'],
            'mxss anidado' => ['<p><<script>script>alert(1)<</script>/script></p>', '<script'],
        ];
    }

    public function test_text_is_escaped_so_it_cannot_become_markup(): void
    {
        $this->assertSame('<p>1 &lt; 2 &amp; 3 &gt; 2</p>', HtmlSanitizer::clean('<p>1 &lt; 2 &amp; 3 &gt; 2</p>'));
        $this->assertStringNotContainsString('<b onclick', HtmlSanitizer::clean('&lt;b onclick=x&gt;'));
    }

    public function test_handles_empty_and_unicode_input(): void
    {
        $this->assertSame('', HtmlSanitizer::clean(null));
        $this->assertSame('', HtmlSanitizer::clean('   '));
        $this->assertSame('<p>Cómodo para el niño 👶</p>', HtmlSanitizer::clean('<p>Cómodo para el niño 👶</p>'));
    }

    public function test_plain_text_becomes_escaped_paragraphs(): void
    {
        $this->assertSame("<p>Primero<br>\nsegunda línea</p><p>Otro &lt;b&gt;</p>", HtmlSanitizer::fromPlainText("Primero\nsegunda línea\n\nOtro <b>"));
        $this->assertSame('', HtmlSanitizer::fromPlainText(null));
    }
}
