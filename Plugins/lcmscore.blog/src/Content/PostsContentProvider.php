<?php

declare(strict_types=1);

namespace Plugins\Blog\Content;

use Core\Contracts\Content\ContentCollection;
use Core\Contracts\Content\SearchableItem;
use Core\Contracts\ContentSanitizerInterface;
use Core\Contracts\HeadlessContentProviderInterface;
use Core\Contracts\SearchableProviderInterface;
use Illuminate\Database\Eloquent\Builder;
use Plugins\Blog\Models\Post;

/**
 * Exposes published blog posts to search and the headless API (P9-T8 / ADR-0012).
 */
class PostsContentProvider implements HeadlessContentProviderInterface, SearchableProviderInterface
{
    public function __construct(
        private readonly ContentSanitizerInterface $sanitizer
    ) {}

    public function searchableType(): string
    {
        return 'post';
    }

    public function searchableLabel(): string
    {
        return 'Article';
    }

    public function search(string $term, int $limit): array
    {
        $like = '%'.$term.'%';

        $items = [];
        $posts = Post::queryPublished()
            ->where(function (Builder $q) use ($like): void {
                $q->where('title', 'like', $like)
                    ->orWhere('slug', 'like', $like)
                    ->orWhere('excerpt', 'like', $like)
                    ->orWhere('content', 'like', $like);
            })
            ->take($limit)
            ->get();

        foreach ($posts as $post) {
            /** @var Post $post */
            $items[] = new SearchableItem(
                title: $post->title,
                url: '/blog/'.$post->slug,
                text: $post->excerpt ?: (string) $post->content,
                date: $post->published_at ?? $post->created_at
            );
        }

        return $items;
    }

    public function collection(): string
    {
        return 'posts';
    }

    public function collectionLabel(): string
    {
        return 'Blog';
    }

    public function list(array $filters, int $page): ?ContentCollection
    {
        $query = Post::queryPublished()->with(['category', 'tags']);

        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('title', 'like', '%'.$search.'%')
                    ->orWhere('excerpt', 'like', '%'.$search.'%')
                    ->orWhere('content', 'like', '%'.$search.'%');
            });
        }

        $category = trim($filters['category'] ?? '');
        if ($category !== '') {
            $query->whereHas('category', function (Builder $q) use ($category): void {
                $q->where('slug', $category);
            });
        }

        $paginator = $query->latest('published_at')->paginate(12, ['*'], 'page', $page);

        return new ContentCollection(
            items: array_values(array_map(fn (Post $item): array => $this->serialize($item), $paginator->items())),
            currentPage: $paginator->currentPage(),
            lastPage: $paginator->lastPage(),
            total: $paginator->total()
        );
    }

    public function find(string $slug): ?array
    {
        /** @var Post|null $post */
        $post = Post::queryPublished()->with(['category', 'tags', 'author:id,name'])->where('slug', $slug)->first();

        return $post === null ? null : $this->serialize($post);
    }

    /**
     * Never expose author-provided HTML unsanitized (ADR-0008).
     *
     * @return array<string, mixed>
     */
    private function serialize(Post $post): array
    {
        $post->setAttribute('content', $this->sanitizer->sanitizeRichText($post->getAttribute('content')));

        return $post->toArray();
    }
}
