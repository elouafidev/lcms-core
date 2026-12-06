<?php

declare(strict_types=1);

namespace Plugins\Pages\Content;

use Core\Contracts\Content\ContentCollection;
use Core\Contracts\Content\SearchableItem;
use Core\Contracts\ContentSanitizerInterface;
use Core\Contracts\HeadlessContentProviderInterface;
use Core\Contracts\SearchableProviderInterface;
use Illuminate\Database\Eloquent\Builder;
use Plugins\Pages\Models\Page;

/**
 * Exposes published pages to search and the headless API (P9-T8 / ADR-0012).
 */
class PagesContentProvider implements HeadlessContentProviderInterface, SearchableProviderInterface
{
    public function __construct(
        private readonly ContentSanitizerInterface $sanitizer
    ) {}

    public function searchableType(): string
    {
        return 'page';
    }

    public function searchableLabel(): string
    {
        return 'Page';
    }

    public function search(string $term, int $limit): array
    {
        $like = '%'.$term.'%';

        $items = [];
        $pages = Page::query()
            ->where('status', 'published')
            ->where(function (Builder $q) use ($like): void {
                $q->where('title', 'like', $like)
                    ->orWhere('slug', 'like', $like)
                    ->orWhere('content', 'like', $like);
            })
            ->take($limit)
            ->get();

        foreach ($pages as $page) {
            /** @var Page $page */
            $items[] = new SearchableItem(
                title: $page->title,
                url: '/page/'.$page->slug,
                text: (string) $page->content,
                date: $page->published_at ?? $page->created_at
            );
        }

        return $items;
    }

    public function collection(): string
    {
        return 'pages';
    }

    public function collectionLabel(): string
    {
        return 'Pages';
    }

    public function list(array $filters, int $page): ?ContentCollection
    {
        $query = Page::query()->where('status', 'published')->latest('id');

        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('title', 'like', '%'.$search.'%')
                    ->orWhere('slug', 'like', '%'.$search.'%');
            });
        }

        $paginator = $query->paginate(15, ['*'], 'page', $page);

        return new ContentCollection(
            items: array_values(array_map(fn (Page $item): array => $this->serialize($item), $paginator->items())),
            currentPage: $paginator->currentPage(),
            lastPage: $paginator->lastPage(),
            total: $paginator->total()
        );
    }

    public function find(string $slug): ?array
    {
        /** @var Page|null $page */
        $page = Page::query()->where('slug', $slug)->where('status', 'published')->first();

        return $page === null ? null : $this->serialize($page);
    }

    /**
     * Never expose author-provided HTML unsanitized (ADR-0008).
     *
     * @return array<string, mixed>
     */
    private function serialize(Page $page): array
    {
        $page->setAttribute('content', $this->sanitizer->sanitizeRichText($page->getAttribute('content')));

        return $page->toArray();
    }
}
