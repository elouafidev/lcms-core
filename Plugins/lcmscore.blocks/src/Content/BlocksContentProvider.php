<?php

declare(strict_types=1);

namespace Plugins\Blocks\Content;

use Core\Contracts\Content\ContentCollection;
use Core\Contracts\Content\SearchableItem;
use Core\Contracts\ContentSanitizerInterface;
use Core\Contracts\HeadlessContentProviderInterface;
use Core\Contracts\SearchableProviderInterface;
use Illuminate\Database\Eloquent\Builder;
use Plugins\Blocks\Models\Block;

/**
 * Exposes active content blocks to search and the headless API (P9-T8 / ADR-0012).
 * Blocks are fetched by slug only (no listing).
 */
class BlocksContentProvider implements HeadlessContentProviderInterface, SearchableProviderInterface
{
    public function __construct(
        private readonly ContentSanitizerInterface $sanitizer
    ) {}

    public function searchableType(): string
    {
        return 'block';
    }

    public function searchableLabel(): string
    {
        return 'Bloc';
    }

    public function search(string $term, int $limit): array
    {
        $like = '%'.$term.'%';

        $items = [];
        $blocks = Block::query()
            ->where('is_active', true)
            ->where(function (Builder $q) use ($like): void {
                $q->where('name', 'like', $like)
                    ->orWhere('slug', 'like', $like)
                    ->orWhere('content', 'like', $like);
            })
            ->take($limit)
            ->get();

        foreach ($blocks as $block) {
            /** @var Block $block */
            $items[] = new SearchableItem(
                title: $block->name,
                url: '/admin/blocks/'.$block->id.'/edit',
                text: json_encode($block->content, JSON_UNESCAPED_UNICODE) ?: '',
                date: $block->created_at
            );
        }

        return $items;
    }

    public function collection(): string
    {
        return 'blocks';
    }

    public function collectionLabel(): string
    {
        return 'Blocs';
    }

    public function list(array $filters, int $page): ?ContentCollection
    {
        return null;
    }

    public function find(string $slug): ?array
    {
        /** @var Block|null $block */
        $block = Block::query()->where('slug', $slug)->where('is_active', true)->first();
        if ($block === null) {
            return null;
        }

        // Never expose custom HTML unsanitized (ADR-0008).
        $content = $block->getAttribute('content');
        if (is_array($content) && isset($content['html']) && is_string($content['html'])) {
            $content['html'] = $this->sanitizer->sanitizeCustomHtml($content['html']);
            $block->setAttribute('content', $content);
        }

        return $block->toArray();
    }
}
