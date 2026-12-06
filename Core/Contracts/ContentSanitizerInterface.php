<?php

declare(strict_types=1);

namespace Core\Contracts;

/**
 * Public contract for neutralising user-authored HTML before it is stored or rendered (ADR-0008).
 *
 * Plugins and themes must never output author-provided HTML with `{!! !!}` directly: they either
 * resolve this contract from the container or use the Blade directives registered by the Core
 * (`@safeHtml($html)` and `@safeCustomHtml($html)`).
 */
interface ContentSanitizerInterface
{
    /**
     * Profile for editorial rich text (pages, blog posts…): safe formatting elements, links,
     * images and tables. Scripts, event handlers, inline styles, forms and frames are removed.
     */
    public function sanitizeRichText(?string $html): string;

    /**
     * Profile for the "custom HTML" blocks: the rich text profile plus the `style` and `class`
     * attributes for layout purposes. Scripts, event handlers and frames are still removed.
     */
    public function sanitizeCustomHtml(?string $html): string;

    /**
     * Neutralise script-capable URL schemes (javascript:, data:, vbscript:…) in an author-provided
     * link or media URL. Only http(s), mailto, tel, relative and anchor URLs are returned unchanged;
     * anything else yields the fallback. The result is NOT HTML-escaped (use `{{ }}` or `@safeUrl`).
     */
    public function sanitizeUrl(?string $url, string $fallback = '#'): string;
}
