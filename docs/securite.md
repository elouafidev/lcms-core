# Sécurité

Cette page résume les protections intégrées à LCMS Core et les bonnes pratiques pour les administrateurs et les développeurs.

## Pour les administrateurs

### Avant la mise en ligne

- [ ] Changer le mot de passe de `admin@lcms.local` (ou supprimer ce compte après en avoir créé un autre).
- [ ] Activer la double authentification (2FA) sur tous les comptes administrateurs.
- [ ] `APP_ENV=production` et `APP_DEBUG=false` dans `.env`.
- [ ] La racine du serveur web pointe sur `public/`.
- [ ] Déclarer vos proxys si le site est derrière un CDN ou un load balancer (voir [Installation](installation.md#derrière-un-proxy-ou-un-cdn)).
- [ ] Donner à chaque personne le rôle le plus limité possible.
- [ ] N'importer que des extensions et thèmes de confiance : une extension exécute du code PHP sur votre serveur.

### Accès à l'administration

- Inscription publique **fermée** par défaut (`CMS_REGISTRATION_ENABLED=false`). Un compte inscrit n'a aucun rôle.
- Chaque route `/admin` exige une session, un compte actif avec au moins une permission, puis la permission précise de l'action.
- L'import de ZIP (extensions, thèmes) et la mise à jour du noyau sont **réservés au Super Administrateur**.
- Toutes les actions sensibles sont protégées contre le CSRF.
- Les actions sur les extensions et les thèmes, ainsi que les commandes de récupération, sont enregistrées dans le journal d'audit (`cms_audit_logs`).

### Double authentification (2FA)

- Codes TOTP compatibles avec Google Authenticator, Microsoft Authenticator, Aegis, 1Password… Le QR code est généré sur votre serveur, sans service externe.
- Téléphone perdu : un administrateur peut réinitialiser la 2FA d'un compte (*Gestion des comptes*), ou en ligne de commande : `php artisan cms:recovery:disable-2fa <email>`.

### En cas d'incident

| Situation | Action |
|---|---|
| Une extension fait planter le site | Elle est normalement mise en quarantaine toute seule. Sinon : `php artisan cms:recovery:safe-mode --on`. |
| Accès administrateur perdu à cause de la 2FA | `php artisan cms:recovery:disable-2fa <email>` |
| Compte compromis | *Gestion des comptes* : bloquer le compte et révoquer ses sessions. |

## Protections intégrées

### Contenu (XSS)

Le HTML saisi dans les pages, articles et blocs est **assaini à l'enregistrement et à l'affichage** (liste blanche, `symfony/html-sanitizer`) :

- retirés : `<script>`, `<iframe>`, `<form>`, `<style>`, `<svg>` en ligne, attributs `on*` (`onclick`…), URL `javascript:` et `data:` ;
- les liens saisis (boutons, menus) n'acceptent que `http(s)`, `mailto`, `tel` et les chemins relatifs ;
- la médiathèque refuse les fichiers SVG.

Exception volontaire : les champs CSS, JavaScript et `<head>` de *Personnaliser apparence* sont publiés tels quels. Seuls les rôles ayant `appearance.customize` peuvent les modifier.

### Limitation de débit

Les points d'entrée publics sont limités par minute : envois de formulaires et newsletter (10 / IP), recherche (60 / IP), validation de commande (10 / IP), API REST (60 / jeton ou IP). Au-delà : `429`. Les valeurs se règlent avec `CMS_RATE_LIMIT_*`.

### API

- Jeton uniquement dans l'en-tête `Authorization: Bearer <jeton>`.
- Un jeton dans l'URL (`?api_token=`) est refusé avec une erreur `400`, car les URL sont enregistrées dans les journaux des serveurs et l'historique des navigateurs.

### Boutique

La validation de commande verrouille les produits du panier, revérifie leur disponibilité et leur stock, recalcule le total à partir des prix en base et décrémente le stock de manière conditionnelle : deux clients ne peuvent pas acheter la même dernière unité.

### Extensions et thèmes en ZIP

- Chemins qui sortent du dossier (`../`, chemins absolus) refusés (*Zip Slip*).
- Fichiers exécutables refusés : `.exe`, `.sh`, `.bat`, `.cmd`, `.phar`, `.phtml`, `.bin`, `.msi`, `.dll`, `.so`, `.com`, `.vbs`.
- Pour les extensions : nombre de fichiers et taille décompressée plafonnés (`CMS_PLUGINS_ZIP_MAX_ENTRIES`, `CMS_PLUGINS_ZIP_MAX_BYTES`). Les ZIP de thèmes n'ont pas encore ces plafonds.
- Manifeste validé strictement (identifiant, versions, chemins), extraction dans un dossier temporaire privé.

### Isolation des extensions

- Seules les extensions actives ont leur code chargeable.
- Une extension qui plante au démarrage est mise en quarantaine sans arrêter le site.
- Une installation qui échoue est entièrement annulée.

### Mises à jour du noyau signées

Une mise à jour envoyée par l'administration n'est acceptée que si :

1. elle est **signée** (Ed25519) par une clé dont la clé publique est dans `CMS_UPDATE_PUBLIC_KEYS` ;
2. sa version est **strictement supérieure** à la version installée ;
3. elle respecte les limites de taille et de compression.

Pendant l'application, le site passe en maintenance ; la base (SQLite, MySQL/MariaDB via `mysqldump`, PostgreSQL via `pg_dump`) et les fichiers modifiés sont sauvegardés. En cas d'échec, tout est restauré.

Préparer une mise à jour (sur la machine de l'éditeur, jamais sur le serveur) :

```bash
php artisan cms:update:keygen --output=/chemin/sur/lcms-update.key
# → affiche la clé publique à mettre dans CMS_UPDATE_PUBLIC_KEYS sur chaque site

php artisan cms:update:package ./release --release=2.1.0 --min-core=2.0.0 \
    --key=/chemin/sur/lcms-update.key --output=dist/lcms-core-2.1.0.zip
```

Le dossier `./release` reproduit l'arborescence de l'application (`Core/`, `config/cms.php`, `database/migrations/`).

## Pour les développeurs d'extensions et de thèmes

- Protégez chaque route `/admin` : `['web', 'auth', 'admin.access', 'permission:…']`.
- Limitez les routes publiques qui reçoivent des envois : `throttle:cms-submit`.
- N'affichez jamais de contenu saisi avec `{!! !!}` : `@safeHtml`, `@safeCustomHtml`, `@safeUrl`.
- Validez toutes les entrées (`$request->validate()`), utilisez Eloquent ou des requêtes préparées.
- Ne stockez aucun secret dans le code : utilisez `.env` et `config()`.
- N'appelez jamais `eval()` et n'incluez jamais un fichier dont le chemin vient de l'utilisateur.
- Ne masquez pas les erreurs (`catch (\Throwable $e) {}` vide est interdit) : journalisez-les avec leur contexte.

## Signaler une faille

Ne publiez pas de faille dans une *issue* publique. Contactez le mainteneur du dépôt via la page GitHub du projet (onglet *Security* → *Report a vulnerability* si disponible).
