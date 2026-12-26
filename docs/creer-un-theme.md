# Créer un thème

Un thème décide de l'apparence du site public : mise en page, couleurs, polices, et rendu des pages des extensions. Il ne contient pas de logique : les contenus viennent des extensions.

Deux thèmes servent d'exemple :

- `themes/default-modern` : un thème minimal, idéal pour comprendre ;
- `themes/lumina-lifestyle` : un thème complet (magazine + boutique) qui remplace les vues du blog, de la boutique et des pages.

## 1. La structure du dossier

```text
themes/mon-theme/
├── theme.json                     ← le manifeste (obligatoire)
└── resources/
    ├── views/
    │   ├── layouts/app.blade.php  ← la mise en page générale
    │   ├── partials/              ← en-tête, pied de page… (facultatif)
    │   ├── welcome.blade.php      ← la page d'accueil « / » (facultatif)
    │   └── plugins/               ← vues d'extensions remplacées
    │       ├── pages/page.blade.php
    │       └── blog/public/index.blade.php
    └── assets/                    ← CSS, JS, images
        └── css/theme.css
```

## 2. Le manifeste `theme.json`

```json
{
    "id": "mon-theme",
    "name": "Mon Thème",
    "version": "1.0.0",
    "description": "Un thème clair pour mon site.",
    "author": { "name": "Moi", "email": "moi@exemple.fr", "url": "https://exemple.fr" },
    "parent": null,
    "assets": { "css": "css/theme.css" },
    "settings": {
        "primary_color": "#2563eb",
        "show_reading_time": true
    }
}
```

| Clé | Obligatoire | Rôle |
|---|---|---|
| `id` | oui | Identifiant : lettres, chiffres, `.`, `_`, `-` (64 caractères max). Nommez le dossier pareil. |
| `name` | oui | Nom affiché dans l'administration. |
| `version` | oui | Version du thème. |
| `description`, `author` | non | Informations affichées. `author` peut être un texte ou un objet `name` / `email` / `url`. |
| `parent` | non | Identifiant d'un thème parent (voir §7). |
| `assets` | non | Liste indicative de vos fichiers (nom → chemin dans `assets/`). |
| `settings` | non | Réglages par défaut du thème, enregistrés à l'activation. |

## 3. La mise en page générale

`resources/views/layouts/app.blade.php` est la base de toutes vos pages. Elle s'appelle `theme::layouts.app`.

```blade
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', config('app.name'))</title>

    {{-- Obligatoire : SEO, RSS, hreflang et le CSS personnalisé de l'administration passent par ici --}}
    {!! \Core\Hooks\Facades\Hook::filter('cms.head', '') !!}

    <link rel="stylesheet" href="{{ \Core\Theme\Assets\ThemeAssetManager::url('mon-theme', 'css/theme.css') }}">
</head>
<body>
    <header>
        <a href="{{ url('/') }}">{{ config('app.name') }}</a>
        @menu('main-nav')         {{-- si l'extension Menus est active --}}
        @searchBar                {{-- si l'extension Recherche est active --}}
    </header>

    <main>
        @yield('content')
    </main>

    <footer>
        {{-- Obligatoire : le JavaScript personnalisé de l'administration passe par ici --}}
        {!! \Core\Hooks\Facades\Hook::filter('cms.footer', '') !!}
    </footer>

    @stack('scripts')
</body>
</html>
```

Appelez toujours les filtres `cms.head` et `cms.footer` : sans eux, les balises SEO, les liens RSS, les balises `hreflang` et le code ajouté dans *Personnaliser apparence* ne s'afficheront pas.

> Les directives des extensions (`@menu`, `@searchBar`, `@renderBlock`…) n'existent que si l'extension est active. Si votre thème doit fonctionner sans elle, entourez l'appel d'une vérification, par exemple `@if (app(\Core\Plugin\PluginRegistry::class)->isActive('lcmscore.menus'))`.

## 4. Remplacer la vue d'une extension

Quand une extension affiche `view('blog::public.index')`, Laravel cherche d'abord dans votre thème :

```text
themes/mon-theme/resources/views/plugins/blog/public/index.blade.php   ← utilisée si elle existe
Plugins/lcmscore.blog/resources/views/public/index.blade.php           ← sinon, celle de l'extension
```

Règle : `views/plugins/<namespace>/<même chemin que dans l'extension>`. Le *namespace* est le préfixe avant `::` :

| Extension | Namespace | Vues principales à remplacer |
|---|---|---|
| `lcmscore.pages` | `pages` | `page.blade.php`, `templates/*.blade.php` |
| `lcmscore.blog` | `blog` | `public/index`, `public/show` |
| `lcmscore.commerce-lite` | `commerce` | `public/index`, `public/show`, `public/cart`, `public/checkout`, `public/success` |
| `lcmscore.forms` | `forms` | `components/render` |
| `lcmscore.search` | `search` | `public/index` (résultats), `components/bar` |
| `lcmscore.newsletter` | `newsletter` | `components/form`, `public/confirmed`, `public/unsubscribed`, `emails/confirmation` |
| `lcmscore.i18n` | `i18n` | `components/switcher` |
| `lcmscore.blocks` | `blocks` | `types/hero`, `types/faq`, `types/cta`, `types/features`, `types/pricing`, `types/testimonials`, `types/custom_html` |

Pour connaître le chemin exact, ouvrez le dossier `resources/views/` de l'extension et recopiez le même chemin.

Exemple : remplacer la page d'une extension Pages (`views/plugins/pages/page.blade.php`) :

```blade
@extends('theme::layouts.app')

@section('title', $page->title)

@section('content')
    <article>
        <h1>{{ $page->title }}</h1>
        @safeHtml($page->content)
    </article>
@endsection
```

Les variables disponibles (`$page`, `$posts`, `$product`…) sont celles que le contrôleur de l'extension passe à sa vue d'origine : ouvrez la vue d'origine pour les voir.

Vous pouvez aussi remplacer :

- la **page d'accueil** (`/`) avec `views/welcome.blade.php` ;
- les vues d'un paquet Laravel avec `views/vendor/<namespace>/…`.

## 5. Afficher le contenu en sécurité

Le contenu vient des utilisateurs de l'administration : traitez-le comme non fiable.

| À afficher | Écrivez |
|---|---|
| Du texte | `{{ $texte }}` |
| Du contenu riche (article, page) | `@safeHtml($html)` |
| Un bloc HTML libre | `@safeCustomHtml($html)` |
| Une URL saisie | `href="@safeUrl($url)"` |

N'utilisez jamais `{!! $contenu !!}` sur du contenu saisi. Les seules exceptions sont les filtres `cms.head` et `cms.footer`, qui renvoient du HTML produit par le CMS.

## 6. Les assets (CSS, JS, images)

- Placez-les dans `resources/assets/` (ou `assets/`).
- Ils sont copiés dans `public/vendor/themes/<id>/` quand le thème est activé, ou avec `php artisan cms:theme:publish-assets mon-theme --force`.
- Pendant le développement, `--symlink` crée un lien au lieu d'une copie : vos modifications sont visibles immédiatement.
- Dans les vues : `{{ \Core\Theme\Assets\ThemeAssetManager::url('mon-theme', 'css/theme.css') }}`.

Les fichiers d'un thème sont du CSS et du JavaScript simples : aucune compilation n'est nécessaire. Si vous utilisez un outil de build (Sass, Tailwind…), compilez vers `resources/assets/` et publiez le résultat.

Ne chargez pas de script ni de CSS depuis un CDN, en particulier le CDN de Tailwind (`cdn.tailwindcss.com`) : ce script tiers s'exécuterait sur chaque page de votre site, formulaire de connexion compris. Le thème `default-modern` montre la marche à suivre :

- sa source `resources/css/tailwind.css` et sa configuration `resources/css/tailwind.config.js` ;
- `npm run build:css` (script `build-css.js` à la racine) compile vers `resources/assets/css/tailwind.css` ;
- le fichier compilé est commité, et le layout le charge avec `ThemeAssetManager::url('default-modern', 'css/tailwind.css')`.

Tailwind ne génère que les classes qu'il trouve dans les fichiers listés dans `content`. Recompilez après chaque modification de vue. Si votre thème remplace `layouts.app`, ajoutez aussi les vues d'authentification du noyau (`Core/resources/views/auth`) : elles s'affichent dans votre layout.

## 7. Thème enfant

Pour modifier un thème existant sans le toucher, créez un thème enfant :

```json
{
    "id": "lumina-perso",
    "name": "Lumina personnalisé",
    "version": "1.0.0",
    "parent": "lumina-lifestyle"
}
```

Le thème enfant ne contient que les vues qu'il modifie. Pour toutes les autres, c'est le parent qui est utilisé. Les assets ne sont pas hérités : référencez ceux du parent avec `ThemeAssetManager::url('lumina-lifestyle', …)`.

## 8. Les réglages du thème

Les `settings` de `theme.json` sont copiés en base quand le thème est activé. Dans une vue :

```blade
@php($settings = app(\Core\Theme\ThemeManager::class)->getSettings('mon-theme'))
<body style="--primary: {{ $settings['primary_color'] ?? '#2563eb' }}">
```

Pour des réglages modifiables par l'administrateur sans code, utilisez *Apparence → Personnaliser apparence* (CSS, JavaScript et balises `<head>` personnalisés).

## 9. Activer et tester

```bash
php artisan cms:theme:list                    # votre thème doit apparaître
php artisan cms:theme:activate mon-theme      # active et publie les assets
php artisan view:clear                        # si une ancienne vue reste en cache
```

Ou depuis *Apparence → Gestion des Thèmes*. Vérifiez au moins : la page d'accueil, une page, le blog, la boutique, le formulaire de contact, la recherche et l'affichage sur mobile.

## 10. Distribuer votre thème

Créez une archive ZIP du dossier du thème (avec `theme.json`) et importez-la depuis *Gestion des Thèmes → Importer un thème (.zip)* (Super Administrateur). Comme pour les extensions, les archives contenant des fichiers exécutables (`.exe`, `.sh`, `.phar`, `.phtml`…) ou des chemins qui sortent du dossier sont refusées. L'archive ne doit pas dépasser 5 000 fichiers ni 100 Mio une fois décompressée (`CMS_THEMES_ZIP_MAX_ENTRIES`, `CMS_THEMES_ZIP_MAX_BYTES`).
