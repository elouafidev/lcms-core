# Extensions officielles

LCMS Core est livré avec 15 extensions dans le dossier `Plugins/`. Aucune n'est obligatoire et aucune ne dépend d'une autre : activez seulement celles dont vous avez besoin (voir [Installation](installation.md#5-activer-des-extensions)).

## Vue d'ensemble

| Extension | À quoi elle sert | Administration |
|---|---|---|
| `lcmscore.pages` | Pages du site (À propos, Contact…) | `/admin/pages` |
| `lcmscore.menus` | Menus de navigation à plusieurs niveaux | `/admin/menus` |
| `lcmscore.blocks` | Blocs de contenu réutilisables (Hero, FAQ, témoignages, appel à l'action…) | `/admin/blocks` |
| `lcmscore.media-library` | Médiathèque : envoi et gestion des images et fichiers | `/admin/media` |
| `lcmscore.blog` | Blog ou magazine : articles, catégories, étiquettes, flux RSS | `/admin/blog/posts` |
| `lcmscore.commerce-lite` | Petite boutique : produits, panier, commande, suivi des commandes | `/admin/commerce/orders` |
| `lcmscore.forms` | Formulaires personnalisés (contact, devis…) et réponses reçues | `/admin/forms` |
| `lcmscore.newsletter` | Inscription à la newsletter avec double confirmation (RGPD), export CSV | `/admin/newsletter` |
| `lcmscore.search` | Recherche sur tout le site, avec recherche instantanée | `/admin/search` |
| `lcmscore.seo` | Balises meta, Open Graph, URL canoniques | `/admin/seo` |
| `lcmscore.i18n` | Site multilingue : langues, traductions, balises `hreflang` | `/admin/i18n/languages` |
| `lcmscore.redirects` | Redirections 301 / 302 et journal des pages introuvables (404) | `/admin/redirects` |
| `lcmscore.analytics` | Statistiques de visite sans cookies | `/admin/analytics` |
| `lcmscore.api-headless` | API REST JSON pour un site ou une application externe | `/admin/api-tokens` |
| `lcmscore.demo-hello` | Extension d'exemple minimale, à copier pour démarrer | — |

## Détail par extension

### Pages — `lcmscore.pages`

- Pages avec éditeur riche, brouillon / publié, modèles de page et image à la une.
- Adresse publique : `/page/{slug}`.
- Permission : `pages.manage`.
- Contenu proposé à la recherche et à l'API.

### Menus — `lcmscore.menus`

- Menus et sous-menus. Chaque menu a un *slug* (par exemple `main-nav`).
- Affichage dans un thème : `@menu('main-nav')`.
- Hooks : répond au filtre `cms.menu` ; le filtre `menu.rendered` permet de modifier le HTML produit.
- Permission : `menus.manage`.

### Blocs — `lcmscore.blocks`

- Sections réutilisables (Hero, FAQ, témoignages, grilles, HTML libre), activables et prévisualisables.
- Affichage : `@renderBlock('slug-du-bloc')`.
- Le HTML libre est assaini (scripts, iframes et événements `on*` retirés).
- Permission : `blocks.manage`.

### Médiathèque — `lcmscore.media-library`

- Envoi et gestion des fichiers, texte alternatif, sélecteur de média réutilisable.
- Fournit le contrat `MediaStorageInterface` aux autres extensions.
- Les fichiers SVG sont refusés (ils peuvent contenir du JavaScript).
- Pensez à `php artisan storage:link` pour rendre les fichiers accessibles.
- Permission : `media.manage`.

### Blog — `lcmscore.blog`

- Articles, catégories, étiquettes, auteur, temps de lecture.
- Adresses publiques : `/blog`, `/blog/{slug}`, `/blog/category/{slug}`, `/blog/tag/{slug}`, flux RSS `/blog/feed.xml`.
- Ajoute le lien du flux RSS dans `<head>` (filtre `cms.head`).
- Permissions : `blog.posts.manage`, `blog.categories.manage`, `blog.tags.manage`.

### Boutique — `lcmscore.commerce-lite`

- Produits (prix en centimes, stock), panier en session, commande, page de confirmation, gestion des commandes et de leur statut.
- Adresses publiques : `/shop`, `/shop/{slug}`, `/cart`, `/checkout`.
- Directives : `@cartButton` (bouton du panier), `@price($centimes)` (affiche `12,50 €`).
- La validation de commande verrouille les produits et vérifie le stock : impossible de vendre plus que le stock disponible. Elle est limitée à 10 tentatives par minute et par IP.
- Le paiement est simulé : branchez votre prestataire de paiement avant une vraie mise en vente.
- Permission : `commerce.manage`.

### Formulaires — `lcmscore.forms`

- Création de formulaires avec champs personnalisés, notification par e-mail, protection anti-spam (honeypot).
- Affichage : `@renderForm('contact')`. Envoi vers `POST /forms/{slug}/submit` (10 envois par minute et par IP).
- Consultation, export et suppression des réponses.
- Permissions : `forms.manage`, `forms.submissions.view`, `forms.submissions.delete`.

### Newsletter — `lcmscore.newsletter`

- Inscription avec e-mail de confirmation (double opt-in), désinscription en un clic, export CSV.
- Affichage : `@newsletterForm`.
- Inscription, confirmation et désinscription sont limitées à 10 requêtes par minute et par IP.
- Permission : `newsletter.manage`.

### Recherche — `lcmscore.search`

- Recherche dans les pages, articles et blocs des extensions actives, avec mise en évidence des termes et statistiques des recherches.
- Adresses : `/search` et `/search/live` (recherche instantanée). 60 requêtes par minute et par IP.
- Affichage de la barre : `@searchBar`.
- Toute extension peut ajouter ses contenus à la recherche (voir [Créer une extension](creer-un-plugin.md#8-proposer-du-contenu-à-la-recherche-et-à-lapi)).
- Permission : `search.manage`.

### SEO — `lcmscore.seo`

- Titre, description, Open Graph, Twitter Cards, URL canonique, injectés dans `<head>` via le filtre `cms.head`.
- Permission : `seo.manage`.

### Multilingue — `lcmscore.i18n`

- Langues actives, langue par défaut, traductions de contenu, balises `hreflang`.
- Changement de langue : `/lang/{code}`. Sélecteur : `@langSwitcher`.
- Permissions : `i18n.languages.manage`, `i18n.translations.manage`.

### Redirections — `lcmscore.redirects`

- Redirections 301 (permanentes) et 302 (temporaires).
- Journal des erreurs 404 avec conversion en redirection en un clic.
- Permission : `redirects.manage`.

### Statistiques — `lcmscore.analytics`

- Visiteurs uniques, pages vues, sources de trafic, appareils, sans cookie de suivi.
- Permissions : `analytics.view`, `analytics.reset`.

### API REST — `lcmscore.api-headless`

Pour alimenter un site Next.js, Nuxt, Astro ou une application mobile.

| Requête | Réponse |
|---|---|
| `GET /api/v1/info` | Informations sur le site et l'API |
| `GET /api/v1/pages` et `/api/v1/pages/{slug}` | Pages publiées |
| `GET /api/v1/posts` et `/api/v1/posts/{slug}` | Articles publiés |
| `GET /api/v1/menus/{slug}` | Un menu |
| `GET /api/v1/blocks/{slug}` | Un bloc |
| `GET /api/v1/content/{collection}` et `/{slug}` | Toute collection déclarée par une extension active |
| `GET /api/v1/auth/verify` | Vérifie un jeton (nécessite un jeton) |

- Les routes de lecture de contenu sont publiques. Seul `/api/v1/auth/verify` exige un jeton, créé dans `/admin/api-tokens`.
- Le jeton s'envoie **uniquement** dans l'en-tête : `Authorization: Bearer <jeton>`. Un jeton passé dans l'URL (`?api_token=`) est refusé (erreur 400).
- 60 requêtes par minute, comptées par jeton ou, sans jeton, par IP.
- Permission : `api.tokens.manage`.

```bash
curl https://mon-site.fr/api/v1/posts
curl -H "Authorization: Bearer VOTRE_JETON" https://mon-site.fr/api/v1/auth/verify
```

### Exemple — `lcmscore.demo-hello`

La plus petite extension possible : un manifeste, un *service provider*, une route `/demo/hello`, une vue, une migration et un seeder. Copiez-la pour démarrer votre propre extension (voir [Créer une extension](creer-un-plugin.md)).
