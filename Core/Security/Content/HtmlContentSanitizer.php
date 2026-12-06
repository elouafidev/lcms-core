<?php

declare(strict_types=1);

namespace Core\Security\Content;

use Core\Contracts\ContentSanitizerInterface;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * Allow-list HTML sanitizer backed by symfony/html-sanitizer (ADR-0008).
 */
class HtmlContentSanitizer implements ContentSanitizerInterface
{
    /**
     * Maximum accepted input length in bytes. The library default (20 000) would silently
     * truncate long articles, so it is raised to a limit no realistic editorial content reaches.
     */
    public const MAX_INPUT_LENGTH = 2_000_000;

    private const LINK_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    private const MEDIA_SCHEMES = ['http', 'https'];

    private HtmlSanitizerInterface $richText;

    private HtmlSanitizerInterface $customHtml;

    public function __construct()
    {
        $base = (new HtmlSanitizerConfig)
            ->allowSafeElements()
            ->allowLinkSchemes(self::LINK_SCHEMES)
            ->allowMediaSchemes(self::MEDIA_SCHEMES)
            ->allowRelativeLinks()
            ->allowRelativeMedias()
            ->forceHttpsUrls(false)
            ->withMaxInputLength(self::MAX_INPUT_LENGTH)
            // Links leaving the page must not give the target window access to window.opener.
            ->forceAttribute('a', 'rel', 'noopener noreferrer');

        $this->richText = new HtmlSanitizer(
            $base->allowAttribute('class', '*')
        );

        $this->customHtml = new HtmlSanitizer(
            $base
                ->allowAttribute('class', '*')
                ->allowAttribute('style', '*')
        );
    }

    public function sanitizeRichText(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        return $this->richText->sanitize($html);
    }

    public function sanitizeCustomHtml(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        return $this->customHtml->sanitize($html);
    }

    public function sanitizeUrl(?string $url, string $fallback = '#'): string
    {
        $trimmed = trim((string) $url);
        if ($trimmed === '') {
            return $fallback;
        }

        // Browsers ignore control characters and whitespace inside a scheme ("java\tscript:").
        $normalized = strtolower((string) preg_replace('/[\x00-\x20]+/', '', $trimmed));

        if (preg_match('/^([a-z][a-z0-9+.\-]*):/', $normalized, $matches) === 1
            && ! in_array($matches[1], self::LINK_SCHEMES, true)) {
            return $fallback;
        }

        // Characters that could break out of a CSS url('…') or an attribute are never legitimate here.
        if (preg_match('/[\'"<>\\\\`]|[\x00-\x1F]/', $trimmed) === 1) {
            return $fallback;
        }

        return $trimmed;
    }
}
