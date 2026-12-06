<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use Core\Contracts\ContentSanitizerInterface;
use Core\Security\Content\HtmlContentSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * P9-T4 / ADR-0008 — the content sanitizer is the single gate for
 * user-authored HTML rendered on public pages.
 */
class HtmlContentSanitizerTest extends TestCase
{
    private ContentSanitizerInterface $sanitizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sanitizer = new HtmlContentSanitizer;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function xssPayloads(): array
    {
        return [
            'script tag' => ['<p>ok</p><script>alert(1)</script>', '<script'],
            'img onerror' => ['<img src="x.png" onerror="alert(1)">', 'onerror'],
            'inline onclick' => ['<a href="/x" onclick="alert(1)">x</a>', 'onclick'],
            'javascript href' => ['<a href="javascript:alert(1)">x</a>', 'javascript:'],
            'obfuscated javascript href' => ['<a href="  JaVaScRiPt:alert(1)">x</a>', 'alert(1)'],
            'data uri image' => ['<img src="data:image/svg+xml;base64,PHN2Zz4=">', 'data:'],
            'iframe' => ['<iframe src="https://evil.test"></iframe>', '<iframe'],
            'inline svg' => ['<svg onload="alert(1)"><circle/></svg>', '<svg'],
            'form' => ['<form action="https://evil.test"><input name="p"></form>', '<form'],
            'object' => ['<object data="https://evil.test/x.swf"></object>', '<object'],
            'style element' => ['<style>body{display:none}</style><p>x</p>', '<style'],
        ];
    }

    #[DataProvider('xssPayloads')]
    public function test_rich_text_strips_xss_vectors(string $payload, string $forbidden): void
    {
        $this->assertStringNotContainsStringIgnoringCase($forbidden, $this->sanitizer->sanitizeRichText($payload));
    }

    #[DataProvider('xssPayloads')]
    public function test_custom_html_strips_xss_vectors(string $payload, string $forbidden): void
    {
        $this->assertStringNotContainsStringIgnoringCase($forbidden, $this->sanitizer->sanitizeCustomHtml($payload));
    }

    public function test_rich_text_keeps_legitimate_editorial_markup(): void
    {
        $html = '<h2 class="lead">Titre</h2><p>Un <strong>texte</strong> <em>riche</em> avec '
            .'<a href="https://example.com/doc">un lien</a>.</p><ul><li>un</li></ul>'
            .'<img src="/storage/media/photo.jpg" alt="Photo"><blockquote>Citation</blockquote>';

        $clean = $this->sanitizer->sanitizeRichText($html);

        foreach (['<h2 class="lead">', '<strong>texte</strong>', '<em>riche</em>', 'href="https://example.com/doc"', '<li>un</li>', 'src="/storage/media/photo.jpg"', 'alt="Photo"', '<blockquote>'] as $expected) {
            $this->assertStringContainsString($expected, $clean);
        }
    }

    public function test_links_are_forced_to_noopener(): void
    {
        $clean = $this->sanitizer->sanitizeRichText('<a href="https://example.com" target="_blank">x</a>');

        $this->assertStringContainsString('rel="noopener noreferrer"', $clean);
    }

    public function test_style_attribute_is_only_allowed_in_custom_html(): void
    {
        $html = '<div style="color: red">x</div>';

        $this->assertStringNotContainsString('style=', $this->sanitizer->sanitizeRichText($html));
        $this->assertStringContainsString('style="color: red"', $this->sanitizer->sanitizeCustomHtml($html));
    }

    public function test_long_content_is_not_truncated(): void
    {
        $html = str_repeat('<p>'.str_repeat('lorem ipsum ', 50).'</p>', 200); // ~120 KB

        $clean = $this->sanitizer->sanitizeRichText($html);

        $this->assertSame(substr_count($html, '<p>'), substr_count($clean, '<p>'));
    }

    public function test_null_and_empty_input_return_empty_string(): void
    {
        $this->assertSame('', $this->sanitizer->sanitizeRichText(null));
        $this->assertSame('', $this->sanitizer->sanitizeCustomHtml(''));
    }

    /**
     * @return array<string, array{?string, string}>
     */
    public static function urls(): array
    {
        return [
            'https' => ['https://example.com/a?b=1', 'https://example.com/a?b=1'],
            'http' => ['http://example.com', 'http://example.com'],
            'relative path' => ['/contact', '/contact'],
            'relative file' => ['page.html', 'page.html'],
            'anchor' => ['#top', '#top'],
            'mailto' => ['mailto:hello@example.com', 'mailto:hello@example.com'],
            'tel' => ['tel:+33102030405', 'tel:+33102030405'],
            'javascript' => ['javascript:alert(1)', '#'],
            'javascript uppercase' => ['JAVASCRIPT:alert(1)', '#'],
            'javascript with whitespace' => [" java\tscript:alert(1)", '#'],
            'javascript with control char' => ["java\x00script:alert(1)", '#'],
            'vbscript' => ['vbscript:msgbox(1)', '#'],
            'data' => ['data:text/html,<script>alert(1)</script>', '#'],
            'attribute breakout' => ['https://example.com/" onmouseover="alert(1)', '#'],
            'null' => [null, '#'],
            'empty' => ['   ', '#'],
        ];
    }

    #[DataProvider('urls')]
    public function test_sanitize_url(?string $url, string $expected): void
    {
        $this->assertSame($expected, $this->sanitizer->sanitizeUrl($url));
    }

    public function test_sanitize_url_uses_custom_fallback(): void
    {
        $this->assertSame('', $this->sanitizer->sanitizeUrl('javascript:alert(1)', ''));
    }
}
