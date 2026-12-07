# Documentation de LCMS Core

LCMS Core est un CMS (système de gestion de contenu) construit avec Laravel. Son principe est simple : **le noyau ne fait presque rien, les extensions font tout le reste**.

- Le **noyau** (`Core/`) démarre l'application, gère les comptes administrateurs, la sécurité et les extensions.
- Les **extensions** (`Plugins/`) apportent les fonctionnalités : pages, blog, boutique, formulaires, menus, recherche, API…
- Les **thèmes** (`themes/`) décident de l'apparence du site public.

Vous activez seulement ce dont vous avez besoin. Une extension désactivée ne charge aucun code et ses données restent intactes.

## Par où commencer ?

| Vous voulez… | Lisez |
|---|---|
| Installer LCMS Core sur votre ordinateur ou un serveur | [Installation](installation.md) |
| Comprendre comment le CMS fonctionne | [Fonctionnement](fonctionnement.md) |
| Utiliser le panneau d'administration | [Administration](administration.md) |
| Connaître les extensions fournies et leurs fonctions | [Extensions officielles](extensions.md) |
| Créer votre propre extension | [Créer une extension](creer-un-plugin.md) |
| Créer ou personnaliser un thème | [Créer un thème](creer-un-theme.md) |
| Retrouver une commande, un hook ou une variable `.env` | [Référence](reference.md) |
| Connaître les protections de sécurité | [Sécurité](securite.md) |
| Contribuer au code du noyau | [Contribuer](contribuer.md) |
| Installer sur un hébergement mutualisé (`public_html`) | [Hébergement mutualisé](TROUBLESHOOTING_PUBLIC_HTML.md) |

## Démarrage en 5 minutes

```bash
git clone https://github.com/elouafidev/lcms-core.git
cd lcms-core
composer run setup                 # dépendances, .env, base SQLite, migrations, compte admin
php artisan cms:plugin:enable lcmscore.pages
php artisan cms:plugin:enable lcmscore.blog
php artisan serve
```

Ouvrez ensuite <http://localhost:8000/admin> et connectez-vous avec `admin@lcms.local` / `Password123!`. Changez ce mot de passe immédiatement.

## Ce que contient la version 2.1

- **Extensions isolées** : chaque extension a son manifeste `plugin.json`, ses routes, ses vues, ses tables et ses permissions. Seules les extensions actives sont chargées.
- **Installation fiable** : versions et dépendances vérifiées avant toute installation ; une installation qui échoue est entièrement annulée ; une extension défaillante est mise en quarantaine sans faire tomber le site.
- **Thèmes** : un thème peut remplacer n'importe quelle vue d'une extension sans toucher à son code.
- **Administration** : interface AdminLTE 4, rôles et permissions (RBAC), double authentification (2FA), journal d'audit.
- **Sécurité** : contenu HTML assaini contre le XSS, limitation de débit sur les formulaires, la recherche, l'API et la commande, jetons d'API uniquement dans l'en-tête `Authorization`.
- **Mises à jour du noyau signées** : paquets ZIP signés (Ed25519), sauvegarde et retour arrière automatiques.
- **Récupération d'urgence** : mode de secours qui désactive toutes les extensions en une commande.
- **Noyau organisé par module** (nouveau en 2.1) : un dossier par responsabilité, comme `Plugin/`, `Theme/` ou `RBAC/`. Les anciens noms de classes restent utilisables jusqu'à la 3.0 (voir [Référence](reference.md#anciens-noms-de-classes-21)).
- **Qualité** : 633 tests automatisés, PHPStan niveau 8, intégration continue GitHub Actions.

## Versions requises

| Composant | Version |
|---|---|
| PHP | 8.3 ou plus récent |
| Laravel | 13 (installé par Composer) |
| Base de données | SQLite, MySQL, MariaDB ou PostgreSQL |
| Node.js (seulement pour compiler les assets) | 20.19+ ou 22.12+ |

## À propos de cette documentation

Les pages sont écrites en Markdown dans le dossier [`docs/`](./) et lisibles directement sur GitHub. Les pages HTML du site de documentation sont générées à partir de ces fichiers avec `composer run docs` (voir [Contribuer](contribuer.md#documentation)).
