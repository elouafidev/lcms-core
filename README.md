# LCMS Core — Laravel Plugin-First CMS

<p align="center">
  <img src="public/imgs/banner.png" width="100%" alt="LCMS Core Banner">
</p>

<p align="center">
  <strong>Système de gestion de contenu modulaire, extensible et résilient, fondé sur un noyau minimaliste Laravel et une architecture découplée pilotée par des contrats publics.</strong>
</p>

<p align="center">
  <a href="https://packagist.org/packages/elouafidev/lcms-core"><img src="https://img.shields.io/packagist/v/elouafidev/lcms-core.svg?style=flat&color=2563eb&logo=packagist&logoColor=white" alt="Packagist Version"></a>
  <a href="https://github.com/elouafidev/lcms-core/releases"><img src="https://img.shields.io/badge/version-2.1.0-blue.svg?style=flat" alt="Version 2.1.0"></a>
  <a href="https://github.com/elouafidev/lcms-core/actions/workflows/ci.yml"><img src="https://github.com/elouafidev/lcms-core/actions/workflows/ci.yml/badge.svg?branch=main" alt="CI"></a>
  <a href="https://php.net"><img src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white" alt="PHP Version"></a>
  <a href="https://laravel.com"><img src="https://img.shields.io/badge/Laravel-13.x-FF2D20?logo=laravel&logoColor=white" alt="Laravel Version"></a>
  <a href="https://github.com/elouafidev/lcms-core/actions/workflows/ci.yml"><img src="https://img.shields.io/badge/Tests-633%20passed-success?logo=phpunit&logoColor=white" alt="Tests"></a>
  <a href="https://github.com/elouafidev/lcms-core"><img src="https://img.shields.io/badge/PHPStan-Level%208-brightgreen?logo=php" alt="PHPStan Level 8"></a>
  <a href="https://github.com/elouafidev/lcms-core"><img src="https://img.shields.io/badge/Code%20Style-Laravel%20Pint-informational" alt="Code Style"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/License-MIT-blue.svg" alt="License"></a>
</p>

---

## 📖 À Propos de LCMS Core v2.1.0

Contrairement aux CMS monolithiques traditionnels qui intègrent nativement des modèles de données rigides en dur dans le noyau (pages, blog, boutique, formulaires ou médias imposés), **LCMS Core** met en œuvre une séparation architecturale radicale :

1. **Noyau Minimal (*Lean Core* à la racine `/Core`) :** Le noyau unifié ne contient **aucune logique métier**. Il assure exclusivement les services d'infrastructure : démarrage, authentification racine, découverte d'extensions, validation stricte de manifestes, résolution topologique des dépendances, bus d'interception (Hooks), résilience (Safe Mode / Quarantaine) et layout d'administration unifié AdminLTE 4.
2. **Contrats Publics Stricts (`Core/Contracts/`) :** Les extensions ne communiquent jamais directement entre leurs implémentations privées. Tout échange s'opère via des contrats immuables et le conteneur IoC de Laravel.
3. **Écosystème de Plugins Autonomes (`/Plugins`) :** Chaque fonctionnalité métier (pages statiques, arborescences de navigation, médiathèque, méta-tags SEO, blog, formulaires, boutique e-commerce, multilinguisme, recherche, etc.) est portée par une extension indépendante possédant ses propres routes, contrôleurs, vues Blade, permissions et migrations isolées.
4. **Moteur de Thèmes Découplé (`/themes`) :** Système de présentation autonome capable de surcharger dynamiquement (*View Overriding*) les templates des plugins sans toucher à leur code source, complété par des thèmes d'excellence (`default-modern`, `lumina-lifestyle`).

---

## 🚀 Fonctionnalités Clés

- 🧩 **Architecture 100% Modulaire & Découplée :** Activez, désactivez ou supprimez des fonctionnalités métier sans jamais toucher au noyau.
- 📐 **Résolution Topologique des Dépendances (Algorithme de Kahn) :** Ordonnancement déterministe au démarrage, détection préventive des cycles (`CircularDependencyException`) et gardes de dépendances inverses pour interdire les désactivations en cascade non confirmées.
- 🛡️ **Sécurité Renforcée & Double Authentification (2FA TOTP) :** Protection des comptes avec TOTP native (Google/Microsoft Authenticator), QR-code SVG vectoriel autonome sans API tierce, codes de récupération chiffrés et commandes d'urgence CLI.
- 👥 **Gestion des Rôles & Permissions (RBAC) :** Matrice d'autorisations fine, protection des rôles système (`super_admin`), assignations multiples et administration centralisée des utilisateurs avec révocation de sessions distantes.
- ⚙️ **Paramètres & Configuration Runtime :** Moteur `SettingManager` avec stockage typé/chiffré en base (`cms_settings`), surcharges dynamiques, testeur SMTP interactif en temps réel et mode maintenance HTTP 503 avec contournement administrateur.
- 📦 **Moteur de Mise à Jour Core par Archive ZIP :** Déploiement simplifié des mises à jour du noyau sans accès SSH avec validation anti-Zip-Slip, sauvegarde préalable automatique (`BackupService`), tolérance aux pannes et rollback instantané.
- 🎨 **Moteur de Thèmes & Personnalisation d'Apparence :**
  - **`default-modern` :** Thème épuré et minimaliste de référence.
  - **`lumina-lifestyle` :** Thème vitrine haut de gamme combinant un Journal / Magazine Slow-Living et une Boutique artisanale éco-responsable (palette lin & terracotta, 100% responsive, surcharges complètes de vues).
  - Publication directe des assets (`php artisan cms:theme:publish-assets --all`).
- 🧯 **Résilience & Tolérance aux Pannes :**
  - **Mise en Quarantaine Automatique :** Si une extension déclenche une exception fatale au boot, elle est isolée en base (`cms_plugin_errors`) sans bloquer le reste de l'application.
  - **Mode de Secours (*Emergency Safe Mode*) :** Bypass immédiat de toutes les extensions tierces via commande CLI (`php artisan cms:recovery:safe-mode --on`) ou désactivation d'urgence du 2FA (`php artisan cms:recovery:disable-2fa`) pour restaurer l'accès administrateur en cas d'incident critique.
- 📦 **Installation Sécurisée d'Extensions ZIP :** Import direct depuis le tableau de bord avec protection stricte contre le **Zip Slip**, rejet des extensions exécutables interdites (`.exe`, `.sh`, `.phar`, etc.), extraction sandboxée et validation de schéma JSON.
- 📦 **Inspection & Détection des Dépendances Composer (`requirements.composer`) :** Prise en charge déclarative des packages PHP externes dans `plugin.json`, inspection visuelle directe dans l'administration (`/admin/plugins/{id}`) avec détection en temps réel (`Composer\InstalledVersions`), badges d'état (`Installed` / `Not Installed`) et commandes d'installation recommandées (`composer require`).
- 🪝 **Bus de Hooks Extensible :** Système d'actions et de filtres priorisés (`Hook::action()`, `Hook::filter()`) pour personnaliser le comportement du CMS sans modifier le code source.
- 🖥️ **Panneau d'Administration Unifié & Ergonomique :** Interface moderne basée sur AdminLTE 4 et Bootstrap 5.3 avec arborescences treeview pour les paramètres et l'apparence, barre latérale sombre (`#050914`), header épuré et badge `SuperAdmin`.
- 🌐 **Internationalisation & Multilingue (i18n) :** Prise en charge native multilingue via le plugin `lcmscore.i18n` avec sélecteur `@langSwitcher`, détection automatique et hreflang SEO.
- 💾 **Propriété Stricte des Données :** Migrations isolées par extension avec journalisation dédiée (`cms_plugin_migrations`). La désactivation conserve les tables ; la désinstallation propose une purge optionnelle et explicite.
- 🧪 **Jeu de Démonstration Clé en Main :** Commande console `php artisan lcms:seed-demo` peuplant en quelques secondes un magazine complet et une boutique artisanale opérationnelle.

---

## 🏛️ Architecture du Système

```mermaid
flowchart TD
    subgraph Client["Navigateur / Client HTTP"]
        UI["Interface Front & Panneau d'Administration"]
    end

    subgraph Core["LCMS Core (Core/)"]
        Kernel["Démarrage & Cycle de Vie"]
        Registry["PluginRegistry & ThemeManager"]
        Resolver["DependencyResolver (Kahn)"]
        Hooks["Bus de Hooks (Actions & Filtres)"]
        SafeMode["Safe Mode & Quarantaine"]
        AdminLayout["Layout Unifié & NavigationRegistry"]
    end

    subgraph Contracts["Contrats Publics (Core/Contracts/)"]
        PluginContract["PluginInterface"]
        ManifestContract["PluginManifestInterface"]
        ThemeContract["ThemeInterface"]
        StorageContract["MediaStorageInterface"]
    end

    subgraph Plugins["Extensions Autonomes (Plugins/)"]
        Pages["lcmscore.pages"]
        Menus["lcmscore.menus"]
        Media["lcmscore.media-library"]
        SEO["lcmscore.seo"]
        Blocks["lcmscore.blocks"]
        Forms["lcmscore.forms"]
        Blog["lcmscore.blog"]
        Commerce["lcmscore.commerce-lite"]
        I18n["lcmscore.i18n"]
        Search["lcmscore.search"]
        Newsletter["lcmscore.newsletter"]
        Analytics["lcmscore.analytics"]
    end

    subgraph Themes["Moteur de Présentation (themes/)"]
        DefaultTheme["default-modern"]
        LuminaTheme["lumina-lifestyle (Store & Magazine)"]
    end

    UI --> Kernel
    Kernel --> Registry
    Registry --> Resolver
    Resolver --> Hooks
    Registry --> SafeMode
    Registry --> AdminLayout

    Core -.-> Contracts
    Plugins --> Contracts
    Themes --> Contracts
    Themes -.->|View Overriding| Plugins
```

---

## 📦 Écosystème des Extensions Officielles

| Identifiant | Rôle & Fonctionnalités | Directives & Intégrations |
|---|---|---|
| [`lcmscore.pages`](Plugins/lcmscore.pages) | Pages statiques avec slugs personnalisés, publication/brouillon et routes dynamiques `/page/{slug}`. | `PluginInterface` |
| [`lcmscore.menus`](Plugins/lcmscore.menus) | Gestion hiérarchique de menus, sous-menus déroulants et rendu fluide. | `@menu('slug')`, filtre `cms.menu` |
| [`lcmscore.media-library`](Plugins/lcmscore.media-library) | Médiathèque centralisée, upload sécurisé et métadonnées d'images. | `MediaStorageInterface` |
| [`lcmscore.seo`](Plugins/lcmscore.seo) | Balises méta, OpenGraph, Twitter Cards et liens canoniques. | Filtre `cms.head` |
| [`lcmscore.blocks`](Plugins/lcmscore.blocks) | Blocs de contenu modulaires éditables (Hero, Valeurs, Témoignages, HTML libre). | `@renderBlock('slug')` |
| [`lcmscore.forms`](Plugins/lcmscore.forms) | Formulaires interactifs personnalisables avec champs dynamiques, protection honeypot et notification email. | `@renderForm('slug')` |
| [`lcmscore.blog`](Plugins/lcmscore.blog) | Moteur de blog/magazine complet avec catégories, étiquettes, temps de lecture estimé et flux RSS 2.0 (`/blog/feed.xml`). | Routes `/blog`, `/blog/feed.xml` |
| [`lcmscore.commerce-lite`](Plugins/lcmscore.commerce-lite) | Boutique artisanale légère, calculs monétaires stricts en centimes, panier d'achat en session et suivi des commandes. | `@cartButton`, `@price(cents)` |
| [`lcmscore.i18n`](Plugins/lcmscore.i18n) | Multilinguisme avancé, dictionnaire de langues, détection automatique et sélecteur interactif. | `@langSwitcher`, hreflang |
| [`lcmscore.search`](Plugins/lcmscore.search) | Moteur de recherche unifié indexant pages, articles et produits avec surbrillance des termes. | `@searchBar`, route `/search` |
| [`lcmscore.newsletter`](Plugins/lcmscore.newsletter) | Inscription newsletter avec double opt-in RGPD, protection anti-spam et export CSV. | `@newsletterForm` |
| [`lcmscore.redirects`](Plugins/lcmscore.redirects) | Gestionnaire de redirections HTTP 301/302 et journalisation en direct des erreurs 404. | `RedirectMiddleware` |
| [`lcmscore.analytics`](Plugins/lcmscore.analytics) | Statistiques de fréquentation RGPD sans cookies traceurs avec tableau de bord graphique. | Dashboard `/admin/analytics` |
| [`lcmscore.api-headless`](Plugins/lcmscore.api-headless) | API REST v1 découplée pour consommation externe (Next.js, Nuxt, Astro, Mobile) avec jetons d'accès Bearer. | Routes `/api/v1/*` |

---

## 🎨 Thèmes Inclus

| Thème | Description & Caractéristiques |
|---|---|
| [`default-modern`](themes/default-modern) | Thème minimaliste clair, responsive et accessible, parfait pour les sites institutionnels simples. |
| [`lumina-lifestyle`](themes/lumina-lifestyle) | Thème hybride d'exception combinant un Journal Slow-Living et une Boutique artisanale avec design system moderne (Playfair Display & Plus Jakarta Sans, terracotta & lin), surcharges de vues et intégration complète des plugins. |

---

## 🛠️ Installation et Démarrage Rapide

### Prérequis Système
- **PHP** : `^8.3` avec extensions `mbstring`, `xml`, `sqlite3`, `pdo_sqlite`, `curl`, `zip`, `intl`, `gd`, `fileinfo`.
- **Laravel** : `13.x` (installé par Composer).
- **Composer** : `2.x`.
- **Node.js** : `^20.19` ou `>=22.12` (exigé par Vite 8 pour le build des assets).
- **Base de données** : SQLite (par défaut pour le développement) ou PostgreSQL / MySQL / MariaDB.

### Option 1 : Créer un projet via Composer (Packagist)

```bash
composer create-project elouafidev/lcms-core mon-projet-lcms
cd mon-projet-lcms
php artisan serve
```

---

### Option 2 : Cloner depuis GitHub

```bash
git clone https://github.com/elouafidev/lcms-core.git
cd lcms-core

# Routine complète d'installation automatique
composer run setup

# Peupler la démo complète Lumina Lifestyle (Blog + Boutique + Formulaire + Pages + Menus)
php artisan lcms:seed-demo

# Lancer le serveur local
php artisan serve
```

---

### 🔐 Identifiants par Défaut (Super Administrateur)

Le seeder du projet ([`database/seeders/UserSeeder.php`](database/seeders/UserSeeder.php)) préconfigure un compte super administrateur racine :

| Paramètre | Valeur par défaut |
|---|---|
| **URL de connexion** | [`http://localhost:8000/login`](http://localhost:8000/login) ou [`http://localhost:8000/admin`](http://localhost:8000/admin) |
| **Email** | `admin@lcms.local` |
| **Mot de passe** | `Password123!` |
| **Rôle / Droits** | `SuperAdmin` (accès complet aux modules d'administration, thèmes et extensions) |

> ⚠️ Changez ce mot de passe dès la première connexion en dehors d'un environnement de développement.

### 🛡️ Contrôle d'Accès à l'Administration

- **Inscription publique désactivée par défaut.** Pour l'ouvrir, définissez `CMS_REGISTRATION_ENABLED=true` dans `.env`. Un compte auto-inscrit ne reçoit aucun rôle et n'a donc **aucun** accès à l'administration.
- **Toute route `/admin*`** (noyau et extensions) exige trois contrôles :
  - une session authentifiée (`auth`) ;
  - un compte actif disposant d'au moins une permission (`admin.access`) ;
  - la permission précise de l'action (`permission:<slug>`).
- **Opérations réservées au rôle `super_admin` :** l'import d'extensions ZIP, l'import de thèmes ZIP et la mise à jour du Core.
- **Journal d'audit :** les actions sur les extensions et les thèmes, ainsi que les commandes de récupération CLI, sont consignées dans `cms_audit_logs`.
- **Mise à niveau depuis une version antérieure :** attribuez les permissions des extensions (`blog.posts.manage`, `pages.manage`…) aux rôles concernés depuis *Paramètres → Rôles*.

Les auteurs d'extensions doivent protéger leurs routes d'administration ainsi :

```php
Route::prefix('admin/mon-plugin')
    ->middleware(['web', 'auth', 'admin.access', 'permission:mon-plugin.manage'])
    ->group(function (): void { /* ... */ });
```

### 🧼 Assainissement du Contenu (anti-XSS)

- Le contenu riche des pages et des articles, ainsi que les blocs HTML libres, est assaini **à l'enregistrement et à l'affichage** par le contrat `Core\Contracts\ContentSanitizerInterface` (implémenté avec `symfony/html-sanitizer`, en liste blanche).
- Sont retirés : `<script>`, `<iframe>`, `<form>`, `<svg>` en ligne, les attributs `on*`, les URL `javascript:`/`data:` et l'élément `<style>`.
- Les URL saisies (boutons de blocs, menus) n'acceptent que `http(s)`, `mailto`, `tel` et les chemins relatifs.
- La médiathèque **refuse les fichiers SVG**.

Dans vos thèmes et extensions, n'affichez jamais de contenu saisi avec `{!! !!}` ; utilisez les directives fournies par le Core :

```blade
@safeHtml($page->content)          {{-- contenu éditorial --}}
@safeCustomHtml($data['html'])     {{-- HTML libre (autorise style="") --}}
<a href="@safeUrl($item['url'])">  {{-- URL neutralisée et échappée --}}
```

---

### 📦 Mises à Jour du Core Signées

L'outil *Paramètres → Mise à jour* n'accepte que des paquets **signés en Ed25519** par une clé de confiance, et de version **strictement supérieure** à la version installée.

Pendant l'application, le site passe en maintenance. La base de données (SQLite, MySQL/MariaDB via `mysqldump`, PostgreSQL via `pg_dump`) et les fichiers touchés sont sauvegardés au préalable. En cas d'échec, la base et les fichiers sont restaurés, et les fichiers ajoutés sont supprimés.

```bash
# Sur la machine de publication (la clé privée ne doit jamais être déployée)
php artisan cms:update:keygen --output=/chemin/securise/lcms-update.key
php artisan cms:update:package ./release --release=2.1.0 --min-core=2.0.0 \n    --key=/chemin/securise/lcms-update.key --output=dist/lcms-core-2.1.0.zip
```

Sur chaque site, renseignez la **clé publique** affichée : `CMS_UPDATE_PUBLIC_KEYS=...`. Sans clé, les mises à jour sont refusées.

`CMS_UPDATE_DATABASE_BACKUP` vaut `required` par défaut et refuse la mise à jour si la base ne peut pas être sauvegardée. La valeur `best_effort` ne fait qu'annuler les migrations de la mise à jour.

### 🔄 Procédure de Mise à Niveau vers v2.1.0

La version 2.1.0 réorganise le dossier `Core/` par module (`Plugin/`, `Theme/`, `Auth/`, `RBAC/`…) et modifie `bootstrap/` et `config/auth.php`. Elle s'installe **par Git et Composer**, pas par un paquet ZIP de mise à jour : un paquet ZIP ne supprime pas les anciens fichiers et ne touche ni à `bootstrap/`, ni à `config/`, ni à l'autoload.

```bash
git pull origin main
composer install --no-dev --optimize-autoloader   # régénère l'autoload avec les nouveaux chemins
php artisan optimize:clear                        # purge les caches qui contiennent d'anciens noms de classes
php artisan optimize                              # reconstruit les caches (config, routes, vues, extensions)
```

Aucune migration n'est nécessaire. Les anciens noms des classes utilisées par les extensions (`Core\PluginRegistry\PluginRegistry`, `Core\Themes\ThemeAssetManager`, `Core\Models\User`…) restent utilisables jusqu'à la 3.0. La correspondance complète est dans [docs/reference.md](docs/reference.md#anciens-noms-de-classes-21).

### 🔄 Procédure de Mise à Niveau vers v2.0.0

Si vous mettez à jour une installation existante vers la version 2.0.0 :

```bash
# 1. Récupérer les dernières sources
git pull origin main

# 2. Mettre à jour les dépendances Composer
composer install --no-dev --optimize-autoloader

# 3. Exécuter les migrations du noyau et des plugins
php artisan migrate --force

# 4. Synchroniser les rôles et permissions RBAC
php artisan db:seed --class=RoleSeeder --force

# 5. Publier les assets des thèmes
php artisan cms:theme:publish-assets --all

# 6. Rafraîchir les caches applicatifs
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan cms:plugin:cache   # ou simplement : php artisan optimize
```

---

## 💻 Référence des Commandes Artisan

### Démonstration Rapide
```bash
# Peupler instantanément le contenu de démonstration (Blog, Boutique, Formulaire, Blocs, Menus)
php artisan lcms:seed-demo
```

### Gestion des Plugins (`cms:plugin:*`)
```bash
# Lister toutes les extensions et leur état
php artisan cms:plugin:list

# Activer et monter une extension
php artisan cms:plugin:enable lcmscore.commerce-lite

# Désactiver une extension (sans suppression de données)
php artisan cms:plugin:disable lcmscore.commerce-lite

# Publier les assets publics d'une extension vers public/vendor/plugins/
php artisan cms:plugin:publish-assets lcmscore.blog

# Exécuter les seeders de toutes les extensions actives
php artisan cms:plugin:seed --all

# Mettre en cache la découverte des extensions (production ; inclus dans `php artisan optimize`)
php artisan cms:plugin:cache

# Supprimer ce cache (inclus dans `php artisan optimize:clear`)
php artisan cms:plugin:clear
```

> **Cache de découverte :** sans cache, chaque requête rescanne `Plugins/` et revalide tous les `plugin.json`. Avec `cms:plugin:cache`, le démarrage lit un fichier PHP (`CMS_PLUGINS_CACHE`, par défaut `storage/framework/cache/cms_plugins.php`). Ce cache est réécrit automatiquement lors d'un import ZIP, d'une installation, d'une activation, d'une suppression et à l'ouverture de la liste des extensions dans l'admin. Si vous copiez une extension à la main sur le serveur, ouvrez cette liste ou relancez `cms:plugin:cache`.

### Gestion des Thèmes (`cms:theme:*`)
```bash
# Lister les thèmes disponibles et identifier le thème actif
php artisan cms:theme:list

# Activer le thème Lumina Lifestyle
php artisan cms:theme:activate lumina-lifestyle

# Publier les assets d'un thème spécifique vers public/vendor/themes/
php artisan cms:theme:publish-assets lumina-lifestyle --force

# Publier les assets de tous les thèmes installés
php artisan cms:theme:publish-assets --all
```

### Sécurité & Authentification à Deux Facteurs (`cms:security:*` / `cms:recovery:*`)
```bash
# Activer le 2FA TOTP pour un utilisateur administrateur via CLI
php artisan cms:security:enable-2fa admin@lcms.local

# Désactiver d'urgence le 2FA d'un compte bloqué
php artisan cms:recovery:disable-2fa admin@lcms.local
```

### Mode de Récupération d'Urgence (`cms:recovery:*`)
```bash
# Activer le Safe Mode (désactive temporairement toutes les extensions tierces)
php artisan cms:recovery:safe-mode --on

# Désactiver le Safe Mode et restaurer le démarrage normal
php artisan cms:recovery:safe-mode --off
```

---

## 🧩 Anatomie d'un Plugin LCMS

Chaque plugin est logé dans son propre sous-dossier au sein de `Plugins/{id}/` et contient obligatoirement un manifeste immuable `plugin.json` :

```json
{
  "id": "lcmscore.mon-plugin",
  "name": "Mon Extension Métier",
  "version": "1.0.0",
  "description": "Exemple d'extension autonome pour LCMS Core",
  "author": {
    "name": "LCMS Core Development Team",
    "email": "contact@lcmscore.test",
    "homepage": "https://lcmscore.test"
  },
  "compatibility": {
    "php": "^8.3",
    "cms": "^2.0"
  },
  "autoload": {
    "psr-4": {
      "Plugins\\MonPlugin\\": "src/"
    }
  },
  "providers": [
    "Plugins\\MonPlugin\\Providers\\MonPluginServiceProvider"
  ],
  "dependencies": {
    "lcmscore.media-library": "^2.0"
  },
  "conflicts": [],
  "requirements": {
    "composer": {
      "spatie/schema-org": "^4.0"
    }
  },
  "permissions": [
    {
      "key": "mon_plugin.manage",
      "label": "Gérer les fonctionnalités de Mon Plugin"
    }
  ],
  "routes": {
    "web": "routes/web.php",
    "api": "routes/api.php"
  }
}
```

**Règles de version (vérifiées à l'installation et à l'activation, syntaxe Composer : `^`, `~`, `>=`, `||`…) :**

- **`compatibility`** : `cms` (version du Core), `php` et `laravel` sont comparés aux versions réelles. Une extension incompatible n'est ni installée, ni activée, et ses migrations ne sont jamais exécutées. Les autres clés sont ignorées.
- **`dependencies`** : chaque extension requise doit être active **et** dans une version qui satisfait la contrainte.
- **`conflicts`** : liste d'identifiants. L'activation est refusée si une extension en conflit est active, que le conflit soit déclaré par l'une ou par l'autre.
- **`requirements.composer`** : le paquet (`vendor/paquet`) ou l'extension PHP (`ext-nom`) doit être installé dans une version compatible.
- **`suggests`** (facultatif) : extensions avec lesquelles celle-ci s'intègre si elles sont actives, par exemple `{"lcmscore.pages": "^1.0"}`. La clé est validée comme `dependencies`, n'est jamais imposée et apparaît dans la fiche de l'extension.
- **Manifeste refusé** dès la découverte si une contrainte est invalide, si un identifiant est mal formé ou si l'extension se référence elle-même.

**Isolation (règle d'or) :**

- Seules les extensions **actives** ont leurs classes chargeables. La découverte ne fait que lire les manifestes ; l'autoload PSR-4 est enregistré au démarrage et à l'activation (et le temps d'une installation ou d'un `cms:plugin:seed`), puis retiré à la désactivation.
- Une extension n'importe jamais les classes d'une autre. Pour exposer son contenu, elle implémente les contrats du Core `SearchableProviderInterface` (recherche) et `HeadlessContentProviderInterface` (API REST), puis s'enregistre dans son ServiceProvider :

```php
$this->app->make(\Core\Contracts\ContentProviderRegistryInterface::class)
    ->registerSearchable('lcmscore.mon-plugin', MonContenuProvider::class);
```

- Le registre ne renvoie que les fournisseurs des extensions actives : le contenu d'une extension désactivée disparaît aussitôt de la recherche et de l'API, même si ses tables sont conservées. Toute collection enregistrée est servie par `GET /api/v1/content/{collection}` et `GET /api/v1/content/{collection}/{slug}`.

---

## 🔒 Sécurité et Robustesse

Le projet applique les principes de défense en profondeur documentés dans nos modèles de menaces :

- **Prévention du Zip Slip & Attaques de Décompression :** `PluginZipInstaller` contrôle chaque segment de chemin (`..`, séparateurs de lecteur, barres obliques absolues) et refuse catégoriquement l'extraction hors du bac à sable temporaire. Le nombre d'entrées et la taille décompressée sont plafonnés (`CMS_PLUGINS_ZIP_MAX_ENTRIES`, `CMS_PLUGINS_ZIP_MAX_BYTES`, 5 000 entrées et 100 Mio par défaut), et le bac à sable est créé en `0700`. Les archives de thèmes ont les mêmes plafonds (`CMS_THEMES_ZIP_MAX_ENTRIES`, `CMS_THEMES_ZIP_MAX_BYTES`).
- **En-têtes HTTP de sécurité :** les pages du site et de l'administration reçoivent `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy` et une `Content-Security-Policy` minimale (`base-uri`, `object-src`, `frame-ancestors`), plus `Strict-Transport-Security` en HTTPS. Tout se règle par `CMS_*`, avec un mode CSP « rapport seul » pour tester une politique plus stricte. Les pages publiques et de connexion ne chargent plus aucun script tiers : le CSS Tailwind est compilé et servi par le site.
- **2FA imposable :** `CMS_2FA_REQUIRED` (`super_admin`, `admin` ou `all`) envoie un compte concerné sans 2FA sur une page d'activation avant l'administration. Le compte ne peut pas la désactiver, et `cms:recovery:disable-2fa` reste la voie de secours.
- **Cycle de vie tout-ou-rien :** une installation dont une migration échoue est entièrement annulée (migrations déjà appliquées revenues en arrière, enregistrement supprimé). Une extension dont un provider est introuvable n'est pas activée ; au démarrage, elle est mise en quarantaine au lieu d'être ignorée silencieusement. Réimporter un ZIP par-dessus une extension installée applique ses nouvelles migrations et, si elle est active, son nouveau manifeste et ses permissions.
- **Limitation de débit :** le Core fournit des limiteurs nommés que les extensions appliquent avec `throttle:<nom>` : `cms-api` (API REST, par jeton ou par IP), `cms-submit` (formulaires, newsletter), `cms-search` (recherche) et `cms-checkout` (validation de commande). Les plafonds sont réglables par minute (`CMS_RATE_LIMIT_*`, 60/10/60/10 par défaut). Au-delà, la réponse est `429`.
- **Jetons d'API :** uniquement dans l'en-tête `Authorization: Bearer <jeton>`. Une requête qui passe `?api_token=` est refusée (`400`), car l'URL fuit dans les journaux, l'historique et le Referer.
- **Pas de survente :** la commande verrouille les produits du panier (`SELECT … FOR UPDATE`), revérifie leur disponibilité et leur stock, recalcule le total à partir des prix en base et décrémente le stock de façon conditionnelle. En cas de stock insuffisant, rien n'est écrit et le client revient à son panier avec un message.
- **Filtrage des Fichiers Exécutables :** Interdiction stricte de toute extension potentiellement dangereuse (`.exe`, `.sh`, `.bat`, `.cmd`, `.phar`, `.phtml`, etc.) dans les archives téléversées.
- **Protection Anti-Traversal sur les Manifestes :** Les chemins de routes et d'autoloading déclarés dans `plugin.json` sont inspectés par `ManifestValidator` pour bloquer les tentatives de saut de répertoire.
- **Isolation d'Exécution :** L'enregistrement des `ServiceProvider` des plugins est encapsulé dans une frontière de capture de fautes ; tout crash est capturé et le composant incriminé est consigné en quarantaine.
- **Authentification & Contrôles CSRF :** Toutes les actions d'activation, de désactivation, de téléversement et de désinstallation d'extensions sont protégées par une authentification administrateur et un jeton CSRF.

---

## 🧪 Assurance Qualité & Tests

Le projet est couvert par une suite de **633 tests automatisés** (Unit, Feature, Architecture), sans test ignoré :

```bash
# Exécuter l'intégralité de la suite de tests
composer test

# Analyse statique PHPStan (niveau 8) sur Core, Plugins, bootstrap et config
composer run analyse

# Vérifier la conformité du style de code
composer run lint

# Formater automatiquement le code selon les standards Laravel
composer run format

# Rechercher les vulnérabilités connues dans les dépendances
composer audit
```

### Intégration continue

Le workflow GitHub Actions [`.github/workflows/ci.yml`](.github/workflows/ci.yml) s'exécute à chaque push sur `main` et sur chaque pull request :

- **Qualité :** `composer validate --strict`, Pint, PHPStan niveau 8 et `composer audit` ;
- **Tests :** suite complète sous PHP 8.3 (SQLite en mémoire, aucun `.env` requis) ;
- **Assets :** installation npm et `vite build` sous Node 22.

La couverture de code (`php artisan test --coverage`, avec Xdebug ou PCOV) porte sur le code PHP de `Core/` et `Plugins/`, hors vues, routes et migrations (bloc `<source>` de `phpunit.xml`).

---

## 📚 Documentation Technique

La documentation complète est dans le dossier [`docs/`](docs/README.md), lisible directement sur GitHub. Le même contenu est publié en HTML (`docs/index.html`, pour GitHub Pages).

| Guide | Contenu |
|---|---|
| [Installation](docs/installation.md) | Prérequis, installation, première connexion, activation des extensions, mise en production, mise à jour, problèmes fréquents. |
| [Fonctionnement](docs/fonctionnement.md) | Noyau, extensions et thèmes ; cycle de vie d'une extension ; dépendances ; hooks ; contrats ; résilience. |
| [Administration](docs/administration.md) | Utiliser le panneau d'administration : extensions, thèmes, apparence, paramètres, rôles, comptes. |
| [Extensions officielles](docs/extensions.md) | Les 15 extensions fournies : rôle, adresses, directives Blade, permissions, API REST. |
| [Créer une extension](docs/creer-un-plugin.md) | Tutoriel complet : manifeste, provider, routes, vues, migrations, permissions, recherche, API, hooks, distribution ZIP. |
| [Créer un thème](docs/creer-un-theme.md) | Structure, `theme.json`, mise en page, remplacement des vues d'extensions, assets, thème enfant. |
| [Référence](docs/reference.md) | Commandes Artisan, variables `.env`, hooks, directives, middlewares, contrats, permissions. |
| [Sécurité](docs/securite.md) | Protections intégrées, liste de contrôle de mise en ligne, mises à jour signées. |
| [Contribuer](docs/contribuer.md) | Développer le noyau : organisation, règles, tests, CI, documentation, publication. |
| [Hébergement mutualisé](docs/TROUBLESHOOTING_PUBLIC_HTML.md) | Installer avec un dossier `public_html` (cPanel, Plesk). |

---

## 📄 Licence

Ce projet est distribué sous licence open-source **MIT**. Consultez le fichier [LICENSE](LICENSE) pour plus d'informations.
