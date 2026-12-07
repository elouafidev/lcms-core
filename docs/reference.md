# Référence

Toutes les commandes, variables, hooks, directives et contrats de LCMS Core, sur une seule page.

## Commandes Artisan

### Extensions

| Commande | Effet |
|---|---|
| `php artisan cms:plugin:list` | Liste les extensions et leur état. |
| `php artisan cms:plugin:enable <id>` | Installe (si besoin) puis active une extension. |
| `php artisan cms:plugin:disable <id>` | Désactive une extension (données conservées). |
| `php artisan cms:plugin:seed <id>` | Lance les seeders d'une extension. Options : `--all` (toutes les extensions actives), `--class=` (un seeder précis), `--force` (en production). |
| `php artisan cms:plugin:publish-assets <id>` | Copie `resources/assets` de l'extension dans `public/vendor/plugins/<id>`. Options : `--all`, `--force`. |
| `php artisan cms:plugin:cache` | Met en cache la liste des extensions (inclus dans `php artisan optimize`). |
| `php artisan cms:plugin:clear` | Supprime ce cache (inclus dans `php artisan optimize:clear`). |

### Thèmes

| Commande | Effet |
|---|---|
| `php artisan cms:theme:list` | Liste les thèmes et indique le thème actif. |
| `php artisan cms:theme:activate <id>` | Active un thème et publie ses assets. Option : `--clean-previous` (retire les assets de l'ancien thème). |
| `php artisan cms:theme:publish-assets <id>` | Copie les assets d'un thème dans `public/vendor/themes/<id>`. Options : `--all`, `--force`, `--symlink`. |

### Sécurité et récupération

| Commande | Effet |
|---|---|
| `php artisan cms:recovery:safe-mode` | Affiche l'état du mode de secours. `--on` : aucune extension ne démarre. `--off` : retour à la normale. |
| `php artisan cms:recovery:disable-2fa <email>` | Désactive la 2FA d'un compte bloqué. |
| `php artisan cms:security:enable-2fa [email]` | Active la 2FA d'un compte en ligne de commande. |

### Mises à jour du noyau

| Commande | Effet |
|---|---|
| `php artisan cms:update:keygen --output=<fichier>` | Crée une paire de clés Ed25519. La clé privée va dans le fichier (à garder hors du serveur web), la clé publique est affichée. |
| `php artisan cms:update:package <dossier> --release=2.1.0 --min-core=2.0.0 --key=<clé privée> --output=<zip>` | Construit et signe un paquet de mise à jour. |

### Démonstration

| Commande | Effet |
|---|---|
| `php artisan lcms:seed-demo` | Remplit les extensions actives avec le contenu de démonstration et active le thème `lumina-lifestyle`. |

## Variables d'environnement (`.env`)

| Variable | Défaut | Rôle |
|---|---|---|
| `CMS_REGISTRATION_ENABLED` | `false` | Ouvre l'inscription publique (sans aucun rôle attribué). |
| `CMS_PLUGINS_PATH` | `Plugins/` | Dossier des extensions. |
| `CMS_PLUGINS_CACHE` | `storage/framework/cache/cms_plugins.php` | Fichier du cache des extensions. |
| `CMS_PLUGINS_ZIP_MAX_ENTRIES` | `5000` | Nombre maximal de fichiers dans un ZIP d'extension. |
| `CMS_PLUGINS_ZIP_MAX_BYTES` | `104857600` (100 Mio) | Taille décompressée maximale d'un ZIP d'extension. |
| `CMS_THEMES_PATH` | `themes/` | Dossier des thèmes. |
| `CMS_RATE_LIMIT_API` | `60` | Requêtes par minute sur l'API (par jeton, sinon par IP). |
| `CMS_RATE_LIMIT_SUBMIT` | `10` | Envois de formulaires et newsletter par minute et par IP. |
| `CMS_RATE_LIMIT_SEARCH` | `60` | Recherches par minute et par IP. |
| `CMS_RATE_LIMIT_CHECKOUT` | `10` | Validations de commande par minute et par IP. |
| `CMS_UPDATE_PUBLIC_KEYS` | vide | Clés publiques de confiance pour les mises à jour (base64, séparées par des virgules). Vide = toute mise à jour refusée. |
| `CMS_UPDATE_DATABASE_BACKUP` | `required` | `required` refuse une mise à jour si la base ne peut pas être sauvegardée ; `best_effort` continue. |
| `CMS_UPDATE_MAX_ENTRIES` | `10000` | Fichiers maximum dans un paquet de mise à jour. |
| `CMS_UPDATE_MAX_UNCOMPRESSED_BYTES` | `268435456` (256 Mio) | Taille décompressée maximale d'un paquet. |
| `CMS_UPDATE_MAX_COMPRESSION_RATIO` | `100` | Taux de compression maximal (protection contre les « bombes ZIP »). |
| `CMS_UPDATE_MYSQLDUMP_PATH`, `CMS_UPDATE_MYSQL_PATH` | `mysqldump`, `mysql` | Outils de sauvegarde MySQL / MariaDB. |
| `CMS_UPDATE_PG_DUMP_PATH`, `CMS_UPDATE_PG_RESTORE_PATH` | `pg_dump`, `pg_restore` | Outils de sauvegarde PostgreSQL. |
| `CMS_VERSION` | `2.1.0` | Version du noyau (ne la modifiez pas à la main). |

Les variables Laravel habituelles (`APP_*`, `DB_*`, `MAIL_*`, `CACHE_*`, `SESSION_*`…) s'appliquent normalement. Le serveur SMTP peut aussi être réglé dans l'administration.

## Hooks

### Filtres fournis

| Filtre | Valeur filtrée | Arguments | Qui l'appelle | Qui s'y abonne |
|---|---|---|---|---|
| `cms.head` | HTML ajouté dans `<head>` | — | Le layout du thème | Noyau (CSS et balises personnalisés, priorité 100), SEO, Blog (lien RSS), i18n (`hreflang`) |
| `cms.footer` | HTML ajouté avant `</body>` | — | Le layout du thème | Noyau (JavaScript personnalisé, priorité 100) |
| `cms.menu` | HTML d'un menu | `$slug`, `$options` | Les thèmes | Menus |
| `menu.rendered` | HTML d'un menu rendu | `$slug`, `$options` | Menus | — (libre pour vos extensions) |

### API

```php
use Core\Hooks\HookManager;          // à injecter, ou la façade Core\Hooks\Facades\Hook

$hooks->addFilter('nom', $callback, 20);       // s'abonner à un filtre
$valeur = $hooks->applyFilter('nom', $valeur, ...$args);   // alias : filter()
$hooks->addAction('nom', $callback, 20);       // s'abonner à une action
$hooks->doAction('nom', ...$args);             // alias : action()
$hooks->hasFilter('nom');  $hooks->removeFilter('nom', $callback);
$hooks->hasAction('nom');  $hooks->removeAction('nom', $callback);
$hooks->addSubscriber(new MonAbonne());        // HookSubscriberInterface
```

Priorité par défaut : **20**. Les abonnements sont exécutés du plus petit nombre au plus grand.

## Directives Blade

### Fournies par le noyau

| Directive | Effet |
|---|---|
| `@safeHtml($html)` | Affiche du contenu riche assaini (pas de script, iframe, formulaire, attribut `on*`, URL `javascript:`). |
| `@safeCustomHtml($html)` | Idem, en autorisant les attributs `style` et `class`. |
| `@safeUrl($url)` | Affiche une URL neutralisée et échappée (`http(s)`, `mailto`, `tel`, relative ; sinon `#`). |

### Fournies par les extensions (si elles sont actives)

| Directive | Extension | Effet |
|---|---|---|
| `@menu('slug')` | menus | Affiche un menu. |
| `@renderBlock('slug')` | blocks | Affiche un bloc. |
| `@renderForm('slug')` | forms | Affiche un formulaire actif. |
| `@searchBar` | search | Barre de recherche. |
| `@newsletterForm` | newsletter | Formulaire d'inscription. |
| `@langSwitcher` | i18n | Sélecteur de langue. |
| `@cartButton` | commerce-lite | Bouton du panier. |
| `@price($centimes)` | commerce-lite | Affiche un prix : `@price(1250)` → `12,50 €`. |

## Middlewares et limiteurs

| Nom | Rôle |
|---|---|
| `admin.access` | Compte actif avec au moins une permission. Obligatoire sur toute route `/admin`. |
| `permission:<clé>` | Exige une permission précise (le Super Administrateur les a toutes). |
| `super_admin` | Réservé au rôle Super Administrateur. |
| `throttle:cms-api` | 60 requêtes / minute, par jeton API ou par IP. |
| `throttle:cms-submit` | 10 envois / minute / IP. |
| `throttle:cms-search` | 60 recherches / minute / IP. |
| `throttle:cms-checkout` | 10 validations de commande / minute / IP. |

Au-delà de la limite, la réponse est `429 Too Many Requests`.

## Contrats publics

Ils se trouvent dans `Core/Contracts/`. Une extension ne dépend que d'eux, jamais des classes d'une autre extension.

| Contrat | À quoi il sert |
|---|---|
| `ContentSanitizerInterface` | Assainir du HTML (`sanitizeRichText`, `sanitizeCustomHtml`) et des URL (`sanitizeUrl`). |
| `SearchableProviderInterface` | Proposer ses contenus à la recherche du site. Résultats : `Content\SearchableItem` (`title`, `url`, `text`, `date`). |
| `HeadlessContentProviderInterface` | Exposer une collection dans l'API REST (`/api/v1/content/{collection}`). Pages : `Content\ContentCollection` (`items`, `currentPage`, `lastPage`, `total`). |
| `ContentProviderRegistryInterface` | Enregistrer ses fournisseurs : `registerSearchable()`, `registerHeadless()`. |
| `HookSubscriberInterface` | Déclarer plusieurs abonnements aux hooks dans une classe (`getSubscribedHooks()`). |
| `MediaStorageInterface` | Stocker et retrouver des médias (implémenté par la médiathèque). |
| `NavigationItemContract` | Un élément du menu d'administration (voir `Core\Admin\NavigationRegistry::registerItem()`). |
| `PluginInterface`, `PluginManifestInterface` | Lire l'état et le manifeste d'une extension. |
| `ThemeInterface`, `ThemeManifestInterface` | Lire un thème et son manifeste. |
| `PluginLifecycleListenerInterface` | Déclaré pour écouter installation, activation, désactivation, désinstallation et erreurs. **Pas encore déclenché par le noyau** : ne vous appuyez pas dessus pour l'instant. |

## Anciens noms de classes (2.1)

La version 2.1 range le noyau par module. Les classes ci-dessous ont changé de namespace, mais leur ancien nom reste utilisable jusqu'à la 3.0. L'ancien et le nouveau nom désignent la même classe et, dans le conteneur, la même instance. Utilisez le nouveau nom dans le code neuf.

| Ancien nom | Nouveau nom |
|---|---|
| `Core\PluginManager\PluginManager` | `Core\Plugin\PluginManager` |
| `Core\PluginRegistry\PluginRegistry` | `Core\Plugin\PluginRegistry` |
| `Core\Assets\PluginAssetManager` | `Core\Plugin\Assets\PluginAssetManager` |
| `Core\Recovery\SafeModeManager` | `Core\Plugin\Recovery\SafeModeManager` |
| `Core\Themes\ThemeManager` | `Core\Theme\ThemeManager` |
| `Core\Themes\ThemeAssetManager` | `Core\Theme\Assets\ThemeAssetManager` |
| `Core\RBAC\Middleware\EnsureAdminAccess`, `EnsureUserHasPermission`, `EnsureUserIsSuperAdmin`, `ProtectAdminArea` | `Core\Http\Middleware\…` (même nom de classe) |
| `Core\Settings\Middleware\CheckMaintenanceMode` | `Core\Http\Middleware\CheckMaintenanceMode` |
| `Core\Models\User` | `Core\Auth\Models\User` |

Les autres classes déplacées sont internes au noyau et n'ont pas d'ancien nom. Une analyse statique externe, comme PHPStan, ne voit pas ces alias : utilisez les nouveaux noms dans vos extensions.

## États d'une extension

`AVAILABLE` (sur disque) → `INSTALLED` (tables créées) → `ACTIVE` (code chargé) ⇄ `DISABLED` (arrêtée, données conservées). `ERROR` : plantage au démarrage, extension en quarantaine. Voir [Fonctionnement](fonctionnement.md#le-cycle-de-vie-dune-extension).

## Permissions du noyau

| Permission | Autorise |
|---|---|
| `plugins.view` / `plugins.manage` | Voir / gérer les extensions (l'import ZIP exige en plus Super Administrateur). |
| `themes.view` / `themes.manage` | Voir / gérer les thèmes (l'import ZIP exige en plus Super Administrateur). |
| `appearance.customize` | CSS, JavaScript et balises `<head>` personnalisés. |
| `settings.general.view` / `.manage` | Son propre compte (profil, mot de passe, 2FA, sessions). |
| `settings.site.view` / `.manage` | Paramètres du site, SMTP, maintenance, caches. |
| `settings.roles.view` / `.manage` | Rôles et permissions. |
| `settings.users.view` / `.manage` | Comptes utilisateurs. |
| `settings.update.view` / `.manage` | Mises à jour du noyau (l'envoi d'un paquet exige en plus Super Administrateur). |
| `audit.logs.view` | Journal d'audit (réservé : pas encore d'écran dans l'administration). |

Les permissions des extensions sont listées dans [Extensions officielles](extensions.md).

## Tables du noyau

| Table | Contenu |
|---|---|
| `cms_plugins` | Extensions installées et leur état. |
| `cms_plugin_migrations` | Migrations exécutées par chaque extension. |
| `cms_plugin_errors` | Erreurs des extensions en quarantaine. |
| `cms_themes` | Thèmes et thème actif, avec leurs réglages. |
| `cms_settings` | Paramètres du site (les valeurs sensibles sont chiffrées). |
| `cms_audit_logs` | Journal d'audit. |
| `cms_updates_history` | Historique des mises à jour du noyau. |
| `users`, `roles`, `permissions`, `role_user`, `permission_role` | Comptes, rôles et permissions (RBAC). |
