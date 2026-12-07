# Créer une extension

Ce guide construit pas à pas une extension « Notes » (`acme.notes`) : une page publique qui liste des notes, et un écran d'administration pour les gérer. Vous verrez tout ce qu'une extension peut faire.

> Le plus rapide pour démarrer : copiez `Plugins/lcmscore.demo-hello`, renommez-la, puis adaptez-la en suivant ce guide.

## Les règles à respecter

1. **Ne modifiez jamais `Core/`** ni une autre extension. Tout passe par votre dossier.
2. **N'importez jamais les classes d'une autre extension.** Utilisez les contrats de `Core/Contracts/` et les hooks.
3. **Vos données vous appartiennent** : créez vos propres tables avec vos propres migrations. Préfixez-les (`plugin_notes_…`) pour éviter les collisions.
4. **Protégez chaque route d'administration** par une permission.
5. **N'affichez jamais de HTML saisi par un utilisateur avec `{!! !!}`** : utilisez `@safeHtml`.
6. Code PHP 8.3, `declare(strict_types=1);`, types partout.

## 1. La structure du dossier

```text
Plugins/acme.notes/
├── plugin.json                         ← le manifeste (obligatoire)
├── src/
│   ├── Providers/NotesServiceProvider.php
│   ├── Http/Controllers/NoteController.php
│   ├── Http/Controllers/AdminNoteController.php
│   └── Models/Note.php
├── routes/web.php
├── resources/
│   ├── views/                          ← vues Blade (namespace « notes:: »)
│   └── assets/                         ← CSS, JS, images publiés dans public/
└── database/
    ├── migrations/                     ← exécutées à l'installation
    └── seeders/                        ← données d'exemple (facultatif)
```

Nommez le dossier comme l'identifiant de l'extension (`acme.notes`). C'est le nom que le CMS lui donne quand il l'installe depuis un ZIP.

## 2. Le manifeste `plugin.json`

```json
{
    "id": "acme.notes",
    "name": "Notes",
    "version": "1.0.0",
    "description": "Publie de courtes notes sur le site.",
    "author": { "name": "Acme", "email": "dev@acme.test" },
    "compatibility": {
        "php": "^8.3",
        "cms": "^2.0"
    },
    "autoload": {
        "psr-4": { "Acme\\Notes\\": "src/" }
    },
    "providers": [
        "Acme\\Notes\\Providers\\NotesServiceProvider"
    ],
    "routes": { "web": "routes/web.php" },
    "permissions": [
        { "key": "notes.manage", "label": "Gérer les notes", "group": "notes" }
    ]
}
```

| Clé | Obligatoire | Rôle |
|---|---|---|
| `id` | oui | Identifiant unique `vendeur.nom`, en minuscules : lettres, chiffres, `-` et `_` (ex. `acme.notes`). |
| `name` | oui | Nom affiché. |
| `version` | oui | Version au format SemVer (`1.0.0`, `2.1.0-beta.1`). |
| `description`, `author` | non | Affichés dans l'administration. |
| `compatibility` | non | Versions acceptées de `php`, `laravel` et `cms` (LCMS Core). Vérifiées avant l'installation et l'activation. |
| `autoload.psr-4` | non* | Namespace → dossier. Ces classes ne sont chargeables que lorsque l'extension est active. |
| `providers` | non* | *Service providers* Laravel démarrés à chaque requête quand l'extension est active. Ils doivent appartenir à un namespace déclaré dans `autoload`. |
| `routes` | non | Chemins des fichiers de routes. Ils sont contrôlés (pas de `..` ni de chemin absolu), mais **c'est votre provider qui charge les routes** (étape 4). |
| `permissions` | non | Permissions créées à l'activation : `key`, `label`, et en option `description` et `group`. |
| `dependencies` | non | Extensions obligatoires et leur version : `{"lcmscore.media-library": "^2.0"}`. |
| `conflicts` | non | Extensions incompatibles : `["acme.old-notes"]`. |
| `suggests` | non | Extensions facultatives avec lesquelles vous vous intégrez : `{"lcmscore.search": "^1.0"}`. |
| `requirements.composer` | non | Paquets Composer ou extensions PHP requis : `{"spatie/schema-org": "^4.0", "ext-gd": "*"}`. |

\* Une extension sans code PHP est possible, mais en pratique vous aurez toujours un provider.

Le manifeste est refusé dès la découverte si un champ obligatoire manque, si l'identifiant ou une version est invalide, si un chemin sort du dossier de l'extension, ou si l'extension se cite elle-même dans ses dépendances.

## 3. Le modèle et la migration

`database/migrations/2026_01_01_000001_create_plugin_notes_table.php` :

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plugin_notes', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('slug')->unique();
            $table->text('body');
            $table->boolean('is_published')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plugin_notes');
    }
};
```

- Les migrations sont exécutées à l'**installation**. Si l'une échoue, les précédentes sont annulées.
- Écrivez toujours une méthode `down()` : elle sert à la désinstallation avec purge et à l'annulation.
- Pour une nouvelle version, ajoutez une **nouvelle** migration ; ne modifiez pas une migration déjà publiée.

`src/Models/Note.php` :

```php
<?php

declare(strict_types=1);

namespace Acme\Notes\Models;

use Illuminate\Database\Eloquent\Model;

class Note extends Model
{
    protected $table = 'plugin_notes';

    protected $fillable = ['title', 'slug', 'body', 'is_published'];

    protected $casts = ['is_published' => 'boolean'];
}
```

## 4. Le service provider

C'est le point d'entrée de votre extension. Il charge vos vues et vos routes, et vous y branchez vos menus, hooks et fournisseurs de contenu.

`src/Providers/NotesServiceProvider.php` :

```php
<?php

declare(strict_types=1);

namespace Acme\Notes\Providers;

use Core\Admin\NavigationRegistry;
use Illuminate\Support\ServiceProvider;

class NotesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Vos liaisons dans le conteneur ($this->app->singleton(...)).
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);

        $this->loadViewsFrom($root.'/resources/views', 'notes');   // view('notes::index')
        $this->loadRoutesFrom($root.'/routes/web.php');

        // Lien dans le menu d'administration (section « Extensions & Modules »).
        $this->app->make(NavigationRegistry::class)->registerItem(
            id: 'notes',
            label: 'Notes',
            url: '/admin/notes',
            icon: 'bi bi-journal-text',   // icône Bootstrap Icons
            priority: 60,                 // plus petit = plus haut dans le menu
            permission: 'notes.manage',   // masqué sans cette permission
            pluginId: 'acme.notes',
        );
    }
}
```

## 5. Les routes

`routes/web.php` :

```php
<?php

declare(strict_types=1);

use Acme\Notes\Http\Controllers\AdminNoteController;
use Acme\Notes\Http\Controllers\NoteController;
use Illuminate\Support\Facades\Route;

// Site public
Route::middleware('web')->get('/notes', [NoteController::class, 'index'])->name('notes.index');

// Administration : les 4 middlewares sont obligatoires
Route::middleware(['web', 'auth', 'admin.access', 'permission:notes.manage'])
    ->prefix('admin/notes')
    ->name('admin.notes.')
    ->group(function (): void {
        Route::get('/', [AdminNoteController::class, 'index'])->name('index');
        Route::post('/', [AdminNoteController::class, 'store'])->name('store');
        Route::delete('/{id}', [AdminNoteController::class, 'destroy'])->name('destroy');
    });
```

| Middleware | Rôle |
|---|---|
| `web` | Session, cookies, protection CSRF. |
| `auth` | Utilisateur connecté. |
| `admin.access` | Compte actif avec au moins une permission. |
| `permission:notes.manage` | La permission précise de l'action. |

Pour les extensions officielles, le test `tests/Architecture/AdminRoutesAuthorizationTest.php` vérifie que chaque route `/admin` porte ces protections. Ajoutez le même contrôle dans les tests de votre extension.

Pour une route publique qui reçoit des envois (formulaire, vote, commentaire…), ajoutez une limite de débit fournie par le noyau :

```php
Route::middleware(['web', 'throttle:cms-submit'])->post('/notes/{id}/like', ...);
```

Limiteurs disponibles : `cms-submit` (envois), `cms-search` (recherche), `cms-api` (API), `cms-checkout` (commande).

## 6. Les contrôleurs et les vues

`src/Http/Controllers/NoteController.php` :

```php
<?php

declare(strict_types=1);

namespace Acme\Notes\Http\Controllers;

use Acme\Notes\Models\Note;
use Illuminate\Contracts\View\View;
use Illuminate\Routing\Controller;

class NoteController extends Controller
{
    public function index(): View
    {
        return view('notes::index', [
            'notes' => Note::query()->where('is_published', true)->latest()->get(),
        ]);
    }
}
```

`resources/views/index.blade.php` (page publique). Votre vue doit fonctionner **même sans thème actif** : écrivez une page HTML complète, avec le hook `cms.head` pour que les autres extensions (SEO, i18n…) puissent compléter `<head>` :

```blade
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>Notes</title>
    {!! \Core\Hooks\Facades\Hook::filter('cms.head', '') !!}
</head>
<body>
    @foreach ($notes as $note)
        <article>
            <h2>{{ $note->title }}</h2>
            @safeHtml($note->body)
        </article>
    @endforeach
    {!! \Core\Hooks\Facades\Hook::filter('cms.footer', '') !!}
</body>
</html>
```

Un thème peut ensuite remplacer cette vue pour l'intégrer à sa mise en page, en créant `views/plugins/notes/index.blade.php` qui commence par `@extends('theme::layouts.app')` (voir [Créer un thème](creer-un-theme.md#4-remplacer-la-vue-dune-extension)).

Pour un écran d'administration, utilisez la mise en page du noyau :

```blade
@extends('core::admin.layouts.app')

@section('title', 'Notes — Administration')

@section('content')
    {{-- Bootstrap 5 et AdminLTE 4 sont disponibles --}}
@endsection
```

Afficher du contenu en toute sécurité :

| À afficher | Écrivez |
|---|---|
| Du texte | `{{ $texte }}` (échappé automatiquement) |
| Du HTML saisi dans un éditeur | `@safeHtml($html)` |
| Du HTML libre avec styles | `@safeCustomHtml($html)` |
| Une URL saisie par l'utilisateur | `href="@safeUrl($url)"` |

Pour assainir à l'enregistrement, injectez `Core\Contracts\ContentSanitizerInterface` dans votre contrôleur et appelez `sanitizeRichText($html)`.

## 7. Les assets (CSS, JS, images)

Placez vos fichiers dans `resources/assets/`. Ils sont copiés dans `public/vendor/plugins/acme.notes/` à l'activation (ou avec `php artisan cms:plugin:publish-assets acme.notes`). Dans une vue :

```blade
<link rel="stylesheet" href="{{ \Core\Plugin\Assets\PluginAssetManager::url('acme.notes', 'css/notes.css') }}">
```

## 8. Proposer du contenu à la recherche et à l'API

Votre extension peut apparaître dans la recherche du site et dans l'API REST, sans que ces extensions vous connaissent. Implémentez les contrats du noyau :

```php
<?php

declare(strict_types=1);

namespace Acme\Notes\Content;

use Acme\Notes\Models\Note;
use Core\Contracts\Content\ContentCollection;
use Core\Contracts\Content\SearchableItem;
use Core\Contracts\ContentSanitizerInterface;
use Core\Contracts\HeadlessContentProviderInterface;
use Core\Contracts\SearchableProviderInterface;

class NotesContentProvider implements SearchableProviderInterface, HeadlessContentProviderInterface
{
    public function __construct(private readonly ContentSanitizerInterface $sanitizer) {}

    // --- Recherche (lcmscore.search) ---

    public function searchableType(): string
    {
        return 'note';            // valeur de filtre stable
    }

    public function searchableLabel(): string
    {
        return 'Note';            // libellé affiché
    }

    public function search(string $term, int $limit): array
    {
        $items = [];
        $notes = Note::query()
            ->where('is_published', true)
            ->where('title', 'like', '%'.$term.'%')
            ->take($limit)
            ->get();

        foreach ($notes as $note) {
            $items[] = new SearchableItem(
                title: $note->title,
                url: '/notes#'.$note->slug,
                text: $note->body,
                date: $note->created_at,
            );
        }

        return $items;
    }

    // --- API REST (lcmscore.api-headless) : /api/v1/content/notes ---

    public function collection(): string
    {
        return 'notes';           // segment d'URL
    }

    public function collectionLabel(): string
    {
        return 'Notes';
    }

    public function list(array $filters, int $page): ?ContentCollection
    {
        $paginator = Note::query()->where('is_published', true)->latest('id')
            ->paginate(15, ['*'], 'page', $page);

        return new ContentCollection(
            items: array_map(fn (Note $n): array => $this->serialize($n), $paginator->items()),
            currentPage: $paginator->currentPage(),
            lastPage: $paginator->lastPage(),
            total: $paginator->total(),
        );
    }

    public function find(string $slug): ?array
    {
        $note = Note::query()->where('slug', $slug)->where('is_published', true)->first();

        return $note === null ? null : $this->serialize($note);
    }

    /** @return array<string, mixed> */
    private function serialize(Note $note): array
    {
        return [
            'title' => $note->title,
            'slug' => $note->slug,
            'body' => $this->sanitizer->sanitizeRichText($note->body), // jamais de HTML brut
            'created_at' => $note->created_at?->toIso8601String(),
        ];
    }
}
```

Puis enregistrez-le dans le `boot()` de votre provider :

```php
use Core\Contracts\ContentProviderRegistryInterface;

$registry = $this->app->make(ContentProviderRegistryInterface::class);
$registry->registerSearchable('acme.notes', NotesContentProvider::class);
$registry->registerHeadless('acme.notes', NotesContentProvider::class);
```

Ne renvoyez que du contenu **publié**, et assainissez le HTML que vous exposez. Quand votre extension est désactivée, ses fournisseurs disparaissent automatiquement. Exemples complets : `Plugins/lcmscore.pages/src/Content/` et `Plugins/lcmscore.blog/src/Content/`.

## 9. Utiliser les hooks

Ajouter quelque chose dans `<head>` de toutes les pages :

```php
use Core\Hooks\HookManager;

$this->app->make(HookManager::class)->addFilter('cms.head', function (string $html): string {
    return $html.'<meta name="notes" content="actif">';
}, 30); // priorité : plus petit = plus tôt (20 par défaut)
```

Pour regrouper plusieurs abonnements dans une classe, implémentez `Core\Contracts\HookSubscriberInterface` puis appelez `->addSubscriber(new MonAbonne())`. Exemple : `Plugins/lcmscore.seo/src/Subscribers/SeoHookSubscriber.php`.

Vous pouvez aussi créer vos propres hooks pour permettre à d'autres extensions de modifier votre comportement :

```php
$titre = $hooks->applyFilter('notes.title', $note->title, $note);
$hooks->doAction('notes.created', $note);
```

Liste des hooks existants : [Référence → Hooks](reference.md#hooks).

## 10. Directive Blade pour les thèmes

Pour qu'un thème affiche vos notes n'importe où :

```php
use Illuminate\Support\Facades\Blade;

Blade::directive('latestNotes', fn (string $limit): string =>
    "<?php echo view('notes::components.latest', ['limit' => {$limit}])->render(); ?>");
```

Un thème écrit alors `@latestNotes(3)`. Pensez à documenter vos directives : un thème ne doit les utiliser que si votre extension est active.

## 11. Données d'exemple (seeders)

Créez `database/seeders/DatabaseSeeder.php` (une classe qui étend `Illuminate\Database\Seeder`). Les seeders ne sont **jamais** lancés automatiquement :

```bash
php artisan cms:plugin:seed acme.notes      # cette extension
php artisan cms:plugin:seed --all           # toutes les extensions actives
```

S'il n'existe pas de `DatabaseSeeder.php`, tous les fichiers du dossier sont exécutés par ordre alphabétique.

## 12. Tester votre extension

```bash
php artisan cms:plugin:cache                # rafraîchit la liste des extensions
php artisan cms:plugin:list                 # votre extension doit apparaître (AVAILABLE)
php artisan cms:plugin:enable acme.notes    # installe et active
php artisan serve                           # ouvrez /notes et /admin/notes
```

En cas de refus, le message indique la cause (manifeste invalide, version, dépendance…). Si l'extension plante au démarrage, elle passe en **Quarantaine** et l'erreur est visible dans *Gestion des Plugins* et dans `storage/logs/laravel.log`.

Écrivez des tests automatisés dans `tests/Feature/` (PHPUnit). Inspirez-vous des tests existants, par exemple `tests/Feature/Plugins/`.

## 13. Distribuer votre extension

Créez une archive ZIP contenant le dossier de l'extension (avec `plugin.json`) :

```bash
cd Plugins
zip -r acme.notes-1.0.0.zip acme.notes
```

Elle s'installe via *Gestion des Plugins → Importer une extension (.zip)* (Super Administrateur). L'archive est refusée si :

- elle ne contient pas de `plugin.json` valide ;
- un chemin tente de sortir du dossier (`../`) ;
- elle contient des fichiers exécutables (`.exe`, `.sh`, `.bat`, `.cmd`, `.phar`, `.phtml`, `.bin`, `.msi`, `.dll`, `.so`, `.com`, `.vbs`) ;
- elle dépasse 5 000 fichiers ou 100 Mio décompressés (réglable).

Pour une mise à jour, augmentez `version`, ajoutez vos nouvelles migrations, puis importez le ZIP en cochant *Écraser si existant*.

## Liste de contrôle avant publication

- [ ] `plugin.json` valide, version augmentée.
- [ ] Toutes les routes `/admin` protégées par `web`, `auth`, `admin.access` et `permission:…`.
- [ ] Routes publiques d'envoi limitées par `throttle:cms-submit`.
- [ ] Aucun `{!! !!}` sur du contenu saisi par un utilisateur.
- [ ] Aucune classe d'une autre extension importée.
- [ ] Tables préfixées, chaque migration a sa méthode `down()`.
- [ ] Testée : activation, désactivation, réactivation, désinstallation avec et sans purge.
