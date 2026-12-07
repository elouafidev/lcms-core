# Comment fonctionne LCMS Core

Cette page explique, sans entrer dans le code, comment les pièces de LCMS Core s'assemblent.

## Les trois briques

```text
┌───────────────────────────────────────────────────────────┐
│  Thèmes (themes/)      → l'apparence du site public        │
├───────────────────────────────────────────────────────────┤
│  Extensions (Plugins/) → les fonctionnalités               │
│  pages, blog, boutique, menus, formulaires, recherche, API │
├───────────────────────────────────────────────────────────┤
│  Noyau (Core/)         → démarrage, comptes, sécurité,     │
│                          gestion des extensions et thèmes  │
└───────────────────────────────────────────────────────────┘
```

- Le **noyau** ne contient aucune fonctionnalité de contenu : pas de pages, pas de blog, pas de boutique. Il fournit l'administration, les comptes, les rôles, la sécurité, les paramètres, les mises à jour et le moteur d'extensions.
- Chaque **extension** est un dossier autonome dans `Plugins/` : ses routes, contrôleurs, vues, tables, permissions et menus d'administration.
- Le **thème actif** fournit la mise en page du site public et peut remplacer les vues des extensions.

Les extensions ne s'appellent jamais directement entre elles. Elles passent par des **contrats** (interfaces PHP) définis dans `Core/Contracts/`, et par des **hooks**. C'est ce qui permet d'activer ou de retirer une extension sans casser les autres.

## Le cycle de vie d'une extension

```text
 AVAILABLE ──installer──▶ INSTALLED ──activer──▶ ACTIVE
  (sur disque)            (tables créées)        (code chargé)
      ▲                        ▲                    │
      │                        └──── désactiver ────┘
      │                              (DISABLED)
      └──── désinstaller ──── (purge des tables en option)

  En cas de plantage au démarrage : ERROR (quarantaine)
```

| État | Signification |
|---|---|
| `AVAILABLE` | Le dossier est présent dans `Plugins/` et son manifeste est valide. Rien n'est installé. |
| `INSTALLED` | Les migrations de l'extension ont été exécutées : ses tables existent. |
| `ACTIVE` | Le code de l'extension est chargé à chaque requête : routes, menus, vues, hooks. |
| `DISABLED` | Le code n'est plus chargé. **Les données sont conservées.** |
| `ERROR` | L'extension a planté au démarrage. Elle est mise en quarantaine, le reste du site continue de fonctionner. |

Ce qui se passe à chaque action :

- **Installer** : vérifie les versions (PHP, Laravel, LCMS), les paquets Composer requis et les dépendances, puis exécute les migrations. Si une migration échoue, toutes celles déjà passées sont annulées : l'installation est « tout ou rien ».
- **Activer** : vérifie de nouveau les dépendances et les conflits, vérifie que le code de l'extension se charge, enregistre ses permissions, puis la démarre.
- **Désactiver** : refusé si une autre extension active en dépend. Le code n'est plus chargé, ses contenus disparaissent aussitôt de la recherche et de l'API.
- **Désinstaller** : supprime l'enregistrement et les permissions. La suppression des tables (purge) est **une option explicite**, jamais automatique.
- **Supprimer** : efface le dossier de l'extension du disque (seulement si elle est désinstallée).

## Le démarrage d'une requête

1. Le noyau lit la liste des extensions : depuis le cache (`cms:plugin:cache`) s'il existe, sinon en lisant chaque `plugin.json` de `Plugins/`.
2. Il classe les extensions actives dans l'ordre de leurs dépendances (une extension démarre toujours après celles dont elle dépend ; une dépendance circulaire est refusée).
3. Pour chaque extension active, il rend ses classes chargeables puis démarre ses *service providers* (déclarés dans `plugin.json`).
4. Si une extension lève une erreur à cette étape, elle passe en `ERROR` et l'erreur est enregistrée ; les autres continuent de démarrer.
5. Le thème actif ajoute ses dossiers de vues devant ceux des extensions.

Les extensions inactives ne chargent **aucun** code : leurs classes ne sont même pas accessibles.

## Les dépendances entre extensions

Le fichier `plugin.json` peut déclarer :

- `dependencies` : extensions **obligatoires**, avec une contrainte de version (`"lcmscore.media-library": "^2.0"`). L'activation est refusée si elles ne sont pas actives dans une version compatible.
- `conflicts` : extensions **incompatibles**. L'activation est refusée si l'une d'elles est active.
- `suggests` : extensions **facultatives** avec lesquelles l'extension s'intègre si elles sont là. Jamais imposées.
- `compatibility` : versions de `php`, `laravel` et `cms` (LCMS Core) acceptées.
- `requirements.composer` : paquets Composer ou extensions PHP nécessaires (`"spatie/schema-org": "^4.0"`, `"ext-gd": "*"`).

Les contraintes utilisent la syntaxe Composer : `^2.0`, `~1.4`, `>=1.0 <3.0`, `^1.0 || ^2.0`.

## Les hooks : modifier sans toucher au code

Un **hook** est un point d'accroche nommé où une extension peut intervenir.

- Une **action** signale qu'un événement a lieu ; les extensions abonnées réagissent.
- Un **filtre** fait passer une valeur à travers les extensions abonnées, qui peuvent la modifier.

Exemple : le thème appelle le filtre `cms.head` pour construire le contenu de la balise `<head>`. L'extension SEO s'y abonne pour ajouter les balises meta, l'extension Blog pour ajouter le lien RSS, l'extension i18n pour ajouter les balises `hreflang`. Aucune ne connaît les autres.

Chaque abonnement a une **priorité** (20 par défaut) : plus le nombre est petit, plus il passe tôt. Les hooks disponibles sont listés dans la [Référence](reference.md#hooks).

## Les contrats : se parler sans se connaître

Quand une extension doit utiliser le service d'une autre, elle demande un **contrat** au conteneur de Laravel au lieu d'importer ses classes. Par exemple :

- la recherche (`lcmscore.search`) affiche des pages, des articles et des blocs sans connaître les extensions Pages, Blog ou Blocs : chacune lui fournit ses résultats via `SearchableProviderInterface` ;
- l'API REST (`lcmscore.api-headless`) sert les collections que les extensions lui déclarent via `HeadlessContentProviderInterface`.

Si une extension est désactivée, ses fournisseurs disparaissent automatiquement. La liste des contrats est dans la [Référence](reference.md#contrats-publics).

## Les thèmes : changer l'apparence

Un thème est un dossier dans `themes/` avec un fichier `theme.json` et des vues Blade. Un seul thème est actif à la fois.

Pour afficher une page, Laravel cherche la vue **d'abord dans le thème actif**, puis dans l'extension. Un thème peut donc remplacer n'importe quelle vue d'extension en plaçant un fichier au même chemin dans `views/plugins/<nom-de-l'extension>/`. Le code de l'extension n'est jamais modifié. Un thème peut aussi hériter d'un thème parent. Voir [Créer un thème](creer-un-theme.md).

## La propriété des données

- Chaque extension crée **ses propres tables** avec ses propres migrations (`database/migrations/` de l'extension).
- Le noyau garde la trace des migrations de chaque extension pour pouvoir les annuler proprement.
- Désactiver ne supprime rien. Désinstaller ne supprime les tables que si vous le demandez.

## La résilience

- **Quarantaine** : une extension qui plante au démarrage est isolée (état `ERROR`), son erreur est visible dans *Gestion des Plugins*, le site continue de fonctionner.
- **Mode de secours** : `php artisan cms:recovery:safe-mode --on` empêche **toutes** les extensions de démarrer, pour retrouver l'accès à l'administration après un incident. `--off` rétablit le fonctionnement normal.
- **Journal d'audit** : les actions sur les extensions, les thèmes et les commandes de récupération sont enregistrées dans la table `cms_audit_logs`.
