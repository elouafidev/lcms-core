<?php

declare(strict_types=1);

namespace Plugins\Menus\Content;

use Core\Contracts\Content\ContentCollection;
use Core\Contracts\HeadlessContentProviderInterface;
use Plugins\Menus\Models\Menu;

/**
 * Exposes navigation menus to the headless API (P9-T8 / ADR-0012).
 * Menus are fetched by slug only (no listing).
 */
class MenusContentProvider implements HeadlessContentProviderInterface
{
    public function collection(): string
    {
        return 'menus';
    }

    public function collectionLabel(): string
    {
        return 'Menus';
    }

    public function list(array $filters, int $page): ?ContentCollection
    {
        return null;
    }

    public function find(string $slug): ?array
    {
        /** @var Menu|null $menu */
        $menu = Menu::query()->with('items')->where('slug', $slug)->first();

        return $menu?->toArray();
    }
}
