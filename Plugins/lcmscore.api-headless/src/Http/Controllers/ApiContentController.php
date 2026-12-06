<?php

declare(strict_types=1);

namespace Plugins\ApiHeadless\Http\Controllers;

use Core\Contracts\ContentProviderRegistryInterface;
use Core\Contracts\HeadlessContentProviderInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Headless REST API over the content providers registered by active plugins
 * (P9-T8 / ADR-0012). This plugin never imports another plugin's models:
 * owners serialize and sanitize their own content, and a deactivated plugin's
 * collection disappears immediately.
 */
class ApiContentController extends Controller
{
    /**
     * Legacy feature flags of /info, mapped to the collections that back them.
     */
    private const FEATURES = [
        'pages' => 'pages',
        'blog' => 'posts',
        'menus' => 'menus',
        'blocks' => 'blocks',
    ];

    /**
     * Messages kept for backward compatibility of the v1 endpoints.
     */
    private const UNAVAILABLE = [
        'pages' => 'Module Pages non disponible.',
        'posts' => 'Module Blog non disponible.',
        'menus' => 'Module Menus non disponible.',
        'blocks' => 'Module Blocs non disponible.',
    ];

    private const NOT_FOUND = [
        'pages' => 'Page introuvable ou non publiée.',
        'posts' => 'Article introuvable ou non publié.',
        'menus' => 'Menu introuvable.',
        'blocks' => 'Bloc introuvable ou inactif.',
    ];

    /**
     * Query filters forwarded to providers (scalar strings only).
     */
    private const FILTERS = ['search', 'category'];

    public function __construct(
        private readonly ContentProviderRegistryInterface $contentProviders
    ) {}

    /**
     * Return public CMS metadata and API capabilities.
     */
    public function info(): JsonResponse
    {
        $collections = $this->contentProviders->headless();

        $features = [];
        foreach (self::FEATURES as $feature => $collection) {
            $features[$feature] = isset($collections[$collection]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'name' => config('app.name', 'LCMS Core'),
                'version' => '1.0.0',
                'api_version' => 'v1',
                'features' => $features,
                'collections' => array_map(
                    fn (HeadlessContentProviderInterface $provider): string => $provider->collectionLabel(),
                    $collections
                ),
            ],
        ]);
    }

    /**
     * Paginated listing of any registered collection.
     */
    public function index(Request $request, string $collection): JsonResponse
    {
        $provider = $this->contentProviders->headlessFor($collection);
        if ($provider === null) {
            return $this->unavailable($collection, withData: true);
        }

        $filters = [];
        foreach (self::FILTERS as $key) {
            $value = $request->query($key);
            if (is_string($value) && trim($value) !== '') {
                $filters[$key] = trim($value);
            }
        }

        $page = $request->query('page');
        $listing = $provider->list($filters, is_numeric($page) ? max(1, (int) $page) : 1);

        if ($listing === null) {
            return response()->json(['success' => false, 'message' => 'Cette collection ne peut pas être listée.', 'data' => []], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $listing->items,
            'meta' => [
                'current_page' => $listing->currentPage,
                'last_page' => $listing->lastPage,
                'total' => $listing->total,
            ],
        ]);
    }

    /**
     * A single published item of any registered collection.
     */
    public function show(string $collection, string $slug): JsonResponse
    {
        $provider = $this->contentProviders->headlessFor($collection);
        if ($provider === null) {
            return $this->unavailable($collection, withData: false);
        }

        $item = $provider->find($slug);
        if ($item === null) {
            return response()->json([
                'success' => false,
                'message' => self::NOT_FOUND[$collection] ?? 'Contenu introuvable ou non publié.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $item,
        ]);
    }

    public function pages(Request $request): JsonResponse
    {
        return $this->index($request, 'pages');
    }

    public function page(string $slug): JsonResponse
    {
        return $this->show('pages', $slug);
    }

    public function posts(Request $request): JsonResponse
    {
        return $this->index($request, 'posts');
    }

    public function post(string $slug): JsonResponse
    {
        return $this->show('posts', $slug);
    }

    public function menu(string $slug): JsonResponse
    {
        return $this->show('menus', $slug);
    }

    public function block(string $slug): JsonResponse
    {
        return $this->show('blocks', $slug);
    }

    private function unavailable(string $collection, bool $withData): JsonResponse
    {
        $payload = [
            'success' => false,
            'message' => self::UNAVAILABLE[$collection] ?? 'Collection de contenu non disponible.',
        ];
        if ($withData) {
            $payload['data'] = [];
        }

        return response()->json($payload, 404);
    }
}
