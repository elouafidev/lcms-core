<?php

declare(strict_types=1);

namespace Plugins\Search\Services;

use Core\Contracts\ContentProviderRegistryInterface;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Plugins\Search\DTO\SearchResult;
use Plugins\Search\Models\SearchLog;

/**
 * Global search over the content providers registered by active plugins
 * (P9-T8 / ADR-0012). This plugin never imports another plugin's models: a
 * deactivated plugin's content disappears from the results immediately.
 */
class SearchEngine
{
    public function __construct(
        private readonly ContentProviderRegistryInterface $contentProviders
    ) {}

    /**
     * Execute global unified search across all publishable CMS entities.
     *
     * @return list<SearchResult>
     */
    public function search(
        string $term,
        ?string $typeFilter = null,
        int $limit = 20,
        bool $recordLog = true,
        ?string $ip = null,
        ?string $userAgent = null
    ): array {
        $cleanTerm = trim($term);
        if ($cleanTerm === '') {
            return [];
        }

        $results = [];

        foreach ($this->contentProviders->searchables() as $type => $provider) {
            if (! $this->shouldSearchType($type, $typeFilter)) {
                continue;
            }

            foreach ($provider->search($cleanTerm, $limit) as $item) {
                $results[] = new SearchResult(
                    title: $item->title,
                    url: $item->url,
                    type: $type,
                    typeLabel: $provider->searchableLabel(),
                    snippet: $this->generateSnippet($item->text, $cleanTerm),
                    date: $item->date?->format('d/m/Y')
                );
            }
        }

        if ($recordLog && Schema::hasTable('plugin_search_logs')) {
            SearchLog::record($cleanTerm, count($results), $ip, $userAgent);
        }

        return array_slice($results, 0, $limit);
    }

    /**
     * Searchable types currently available (active plugins), keyed by type.
     *
     * @return array<string, string>
     */
    public function availableTypes(): array
    {
        return array_map(fn ($provider): string => $provider->searchableLabel(), $this->contentProviders->searchables());
    }

    /**
     * Determine if a specific content type should be searched.
     */
    private function shouldSearchType(string $type, ?string $filter): bool
    {
        if ($filter === null || $filter === '' || $filter === 'all') {
            return true;
        }

        return $type === $filter;
    }

    /**
     * Generate a contextual text snippet with the searched keyword highlighted.
     */
    /**
     * Build a search snippet that is SAFE to output raw (P9-T4, ADR-0008).
     *
     * The source text is stripped of tags and entity-decoded, then every
     * fragment is HTML-escaped; the only markup the result can ever contain
     * is the <mark> element this method adds around matches.
     */
    public function generateSnippet(string $rawContent, string $term, int $radius = 80): string
    {
        $clean = html_entity_decode(strip_tags($rawContent), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);

        $pos = $term === '' ? false : mb_stripos($clean, $term);
        if ($pos === false) {
            return $this->escapeSnippet(Str::limit($clean, 140));
        }

        $start = max(0, $pos - $radius);
        $length = mb_strlen($term) + ($radius * 2);
        $snippet = mb_substr($clean, $start, $length);

        $prefix = $start > 0 ? '...' : '';
        $suffix = ($start + $length) < mb_strlen($clean) ? '...' : '';

        $parts = preg_split('/('.preg_quote($term, '/').')/iu', $snippet, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $this->escapeSnippet($prefix.$snippet.$suffix);
        }

        $html = '';
        foreach ($parts as $index => $part) {
            $escaped = $this->escapeSnippet($part);
            // Odd indexes are the captured matches.
            $html .= $index % 2 === 1
                ? '<mark class="bg-warning-subtle text-dark px-1 rounded">'.$escaped.'</mark>'
                : $escaped;
        }

        return $this->escapeSnippet($prefix).$html.$this->escapeSnippet($suffix);
    }

    private function escapeSnippet(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
