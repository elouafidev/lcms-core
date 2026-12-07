# Contribuer au développement

Cette page s'adresse à ceux qui veulent améliorer LCMS Core lui-même : le noyau, les extensions officielles ou la documentation.

## Préparer son poste

```bash
git clone https://github.com/elouafidev/lcms-core.git
cd lcms-core
composer run setup
composer run dev        # serveur, file d'attente et Vite en parallèle
```

Outils : PHP 8.3+, Composer 2, Node.js 20.19+ ou 22.12+, Git.

## Organisation du dépôt

```text
Core/                 Le noyau (namespace Core\)
├── Contracts/        Contrats publics : la seule partie dont les extensions dépendent
├── Plugin/           Moteur d'extensions : découverte, dépendances, import ZIP,
│                     migrations, assets, permissions, cycle de vie, mode de secours
├── Theme/            Moteur de thèmes : découverte, import ZIP, assets, surcharge des vues
├── Hooks/            Actions et filtres
├── Admin/            Menu d'administration
├── Content/          Fournisseurs de contenu et assainissement HTML
├── Auth/             Compte utilisateur et double authentification
├── RBAC/             Rôles, permissions, règle du Super Administrateur
├── Settings/         Paramètres du site
├── Audit/            Journal d'audit
├── System/           Stockage public, caches, test SMTP
├── Updater/          Mises à jour signées du noyau
├── Http/             Contrôleurs, middlewares, limiteurs de débit
├── Console/          Commandes Artisan
├── resources/        Vues et assets de l'administration
├── routes/           Routes du noyau (web, admin, console)
└── Support/          Outils techniques, anciens noms de classes (Compat/)
Plugins/              Les 15 extensions officielles (une par dossier)
themes/               Les thèmes livrés
config/cms.php        Configuration du CMS
database/             Migrations et seeders du noyau
tests/                Unit, Feature, Architecture
docs/                 Cette documentation
```

`Core/` suit une règle simple. `Http/`, `Console/`, `resources/` et `routes/` relient le noyau à Laravel. Chaque autre dossier est un module, qui ne dépend jamais de ces quatre-là. Une nouvelle classe va à la racine de son module ou dans le sous-dossier de la partie qu'elle sert. Il n'y a ni dossier `Services/` ni dossier `DTO/`, et tous les middlewares sont dans `Http/Middleware/`. Le test `tests/Architecture/CoreStructureTest.php` vérifie ces règles.

## Les règles du projet

1. **Le noyau reste minimal.** Aucune fonctionnalité de contenu (pages, blog, boutique, médias…) dans `Core/` : elle va dans une extension.
2. **Les extensions ne dépendent que des contrats** (`Core/Contracts/`) et des hooks, jamais des classes d'une autre extension. Le noyau n'importe jamais une classe de `Plugins\`. Des tests d'architecture le vérifient.
3. **Chaque extension possède ses données** : ses migrations, ses tables. Aucune suppression de données n'est automatique.
4. **Code strict** : `declare(strict_types=1);`, types sur tous les paramètres et retours, PHP 8.3, Laravel 13.
5. **Injection de dépendances** plutôt que façades ou singletons cachés.
6. **Aucune erreur masquée** : pas de `catch (\Throwable $e) {}` vide. Une erreur est journalisée avec son contexte.
7. **Sécurité** : routes d'administration protégées par permission et CSRF, manifestes validés, pas d'`eval()`, pas de secret dans le dépôt.
8. **Les contrats publics sont stables.** Les modifier casse les extensions tierces : ajoutez plutôt un nouveau contrat ou une méthode dans une nouvelle interface.

## Vérifier avant de proposer un changement

```bash
composer test            # 633 tests (Unit, Feature, Architecture)
composer run analyse     # PHPStan niveau 8, 0 erreur attendue
composer run lint        # style Laravel Pint (composer run format pour corriger)
composer audit           # aucune vulnérabilité connue dans les dépendances
php artisan migrate:status
```

Toutes ces commandes doivent passer. **Ne supprimez jamais un test pour faire passer la suite** : corrigez la cause.

### Écrire des tests

- `tests/Unit/` : une classe isolée (validateur de manifeste, résolveur de dépendances, hooks…).
- `tests/Feature/` : un comportement complet via HTTP ou Artisan (installer une extension, envoyer un formulaire…). Les tests des extensions sont dans `tests/Feature/Plugins/`.
- `tests/Architecture/` : les règles de structure (le noyau n'importe pas `Plugins\`, toutes les routes `/admin` sont protégées, etc.).

Les tests utilisent SQLite en mémoire : aucune base ni `.env` à préparer. Un correctif s'accompagne d'un test qui échouait avant lui.

### Intégration continue

Le workflow [`.github/workflows/ci.yml`](../.github/workflows/ci.yml) s'exécute à chaque push sur `main` et sur chaque pull request :

- **Qualité** : `composer validate --strict`, Pint, PHPStan, `composer audit` ;
- **Tests** : la suite complète sous PHP 8.3 (Linux) ;
- **Assets** : `npm install` puis `vite build` sous Node 22.

## Proposer une modification

1. Créez une branche depuis `main` : `feat/…`, `fix/…`, `docs/…`, `refactor/…`, `ci/…`.
2. Faites des commits clairs au format *Conventional Commits* : `fix(plugins): …`, `feat(themes): …`, `docs: …`.
3. Lancez les vérifications ci-dessus.
4. Mettez à jour la documentation (`docs/` et `README.md`) si le comportement visible change.
5. Ouvrez une pull request qui explique le problème, la solution et la façon de la tester.

## Documentation

Les pages sont des fichiers Markdown dans `docs/`, lisibles sur GitHub. Le site HTML (GitHub Pages) est généré à partir d'eux :

```bash
composer run docs       # régénère docs/*.html à partir de docs/*.md
```

- Modifiez **uniquement les fichiers `.md`**, puis régénérez et commitez les `.html` avec eux.
- Liens entre pages : écrivez `installation.md` ; ils deviennent `installation.html` dans le site.
- Le gabarit est `docs/_build/template.html`, le style `docs/assets/docs.css`, le script de génération `docs/_build/build.php`.
- La CI vérifie que les `.html` sont à jour : si vous oubliez `composer run docs`, le job *Qualité* échoue.
- Écrivez simplement : phrases courtes, exemples complets qui fonctionnent, vocabulaire de l'interface (« Gestion des Plugins », « Activer »…).

## Publier une version

1. Mettez à jour la version dans `config/cms.php` (`CMS_VERSION`) et les notes de version.
2. Créez une étiquette Git : `git tag 2.1.0 && git push origin 2.1.0`.
3. Pour les sites mis à jour depuis l'administration, construisez un paquet signé avec `cms:update:package` (voir [Sécurité](securite.md#mises-à-jour-du-noyau-signées)).
