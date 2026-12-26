# Sécurité

Cette page résume les protections intégrées à LCMS Core et les bonnes pratiques pour les administrateurs et les développeurs.

## Pour les administrateurs

### Avant la mise en ligne

- [ ] Changer le mot de passe de `admin@lcms.local` (ou supprimer ce compte après en avoir créé un autre).
- [ ] Activer la double authentification (2FA) sur tous les comptes administrateurs, puis l'imposer avec `CMS_2FA_REQUIRED` (voir [Double authentification](#double-authentification-2fa)).
- [ ] `APP_ENV=production` et `APP_DEBUG=false` dans `.env`.
- [ ] La racine du serveur web pointe sur `public/`.
- [ ] Servir le site en HTTPS : l'en-tête HSTS n'est envoyé que sur une requête HTTPS (voir [En-têtes HTTP](#en-têtes-http)).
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

**Imposer la 2FA.** Par défaut, elle reste facultative. `CMS_2FA_REQUIRED` l'impose à une partie des comptes :

| Valeur | Comptes concernés |
|---|---|
| `none` (défaut) | aucun |
| `super_admin` | les comptes qui ont le rôle Super Administrateur |
| `admin` | les comptes qui ont le rôle Super Administrateur ou Administrateur |
| `all` | tous les comptes qui peuvent entrer dans l'administration, y compris les rôles *Éditeur* et *Utilisateur* fournis par défaut |

Une valeur inconnue applique le niveau le plus strict (`all`) plutôt qu'aucun.

- Un compte concerné qui n'a pas encore la 2FA se connecte normalement. Mais avant d'entrer dans `/admin`, il est envoyé sur la page **Activer la double authentification** (`/login/2fa/setup`). Il y scanne un QR code, saisit un premier code, puis reçoit ses codes de récupération, affichés une seule fois. Une requête JSON reçoit une erreur `403`.
- Cette page reste accessible en mode maintenance et n'exige aucune permission.
- Un compte concerné ne peut pas désactiver sa propre 2FA.
- Les jetons d'API ne sont pas concernés.

### En cas d'incident

| Situation | Action |
|---|---|
| Une extension fait planter le site | Elle est normalement mise en quarantaine toute seule. Sinon : `php artisan cms:recovery:safe-mode --on`. |
| Accès administrateur perdu à cause de la 2FA | `php artisan cms:recovery:disable-2fa <email>`. Si la 2FA est imposée, le compte en active une nouvelle à sa prochaine connexion. Sans aucune application d'authentification sous la main : `CMS_2FA_REQUIRED=none` (puis `php artisan config:clear` si la configuration est en cache). |
| Compte compromis | *Gestion des comptes* : bloquer le compte et révoquer ses sessions. |

## Protections intégrées

### Contenu (XSS)

Le HTML saisi dans les pages, articles et blocs est **assaini à l'enregistrement et à l'affichage** (liste blanche, `symfony/html-sanitizer`) :

- retirés : `<script>`, `<iframe>`, `<form>`, `<style>`, `<svg>` en ligne, attributs `on*` (`onclick`…), URL `javascript:` et `data:` ;
- les liens saisis (boutons, menus) n'acceptent que `http(s)`, `mailto`, `tel` et les chemins relatifs ;
- la médiathèque refuse les fichiers SVG.

Exception volontaire : les champs CSS, JavaScript et `<head>` de *Personnaliser apparence* sont publiés tels quels. Seuls les rôles ayant `appearance.customize` peuvent les modifier.

### En-têtes HTTP

Les pages du site et de l'administration reçoivent ces en-têtes, y compris les redirections, la page de maintenance et les erreurs (403, 500…) de leurs routes. Seule exception : la page 404 d'une adresse qui ne correspond à aucune route, produite avant ce traitement. Les routes de l'API (JSON) ne les reçoivent pas non plus.

| En-tête | Valeur par défaut | Réglage dans `.env` |
|---|---|---|
| `X-Content-Type-Options` | `nosniff` | toujours envoyé |
| `X-Frame-Options` | `SAMEORIGIN` | `CMS_FRAME_OPTIONS` : `DENY`, `SAMEORIGIN` ou vide pour le retirer |
| `Referrer-Policy` | `strict-origin-when-cross-origin` | `CMS_REFERRER_POLICY` |
| `Strict-Transport-Security` | `max-age=31536000` (un an), **seulement en HTTPS** | `CMS_HSTS_ENABLED`, `CMS_HSTS_MAX_AGE`, `CMS_HSTS_INCLUDE_SUBDOMAINS`, `CMS_HSTS_PRELOAD` |
| `Content-Security-Policy` | `base-uri 'self'; object-src 'none'; frame-ancestors 'self'` | `CMS_CSP_ENABLED`, `CMS_CSP_REPORT_ONLY`, `CMS_CSP_POLICY` |

- **Aucun autre site ne peut afficher vos pages dans un cadre** : `frame-ancestors` et `X-Frame-Options` bloquent le *clickjacking* de l'administration.
- **La politique CSP par défaut ne restreint pas les scripts ni les styles.** Les champs de *Personnaliser apparence*, les extensions (SEO, statistiques…) et plusieurs vues publient du code en ligne : une politique stricte les casserait. Elle interdit seulement ce qu'aucun site n'utilise : une balise `<base>` injectée, `<object>` et `<embed>`, et l'affichage dans un cadre par un autre site.
- **Pour durcir la politique**, testez-la d'abord en mode rapport : rien n'est bloqué et les violations s'affichent dans la console du navigateur. L'exemple ci-dessous limite les origines des fichiers mais garde le code en ligne. Sans `'unsafe-inline'` dans `script-src`, les scripts en ligne de l'administration, les attributs `on*` et le JavaScript de *Personnaliser apparence* seraient bloqués. Ajoutez les domaines de vos extensions (statistiques, paiement…), puis retirez `CMS_CSP_REPORT_ONLY` quand la console ne signale plus rien.

  ```dotenv
  CMS_CSP_REPORT_ONLY=true
  CMS_CSP_POLICY="default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; font-src 'self' data: https://cdn.jsdelivr.net https://fonts.gstatic.com; img-src 'self' data: https:; base-uri 'self'; object-src 'none'; frame-ancestors 'self'"
  ```

- **HSTS** force les navigateurs à revenir en HTTPS pendant `max-age`. N'activez `CMS_HSTS_INCLUDE_SUBDOMAINS` que si tous vos sous-domaines sont en HTTPS. Derrière un proxy qui termine TLS, déclarez-le (voir [Installation](installation.md#derrière-un-proxy-ou-un-cdn)), sinon le site ne se sait pas en HTTPS et n'envoie pas HSTS.
- Une extension qui pose elle-même un de ces en-têtes garde sa valeur. `CMS_SECURITY_HEADERS=false` les retire tous.
- Le site public, le thème par défaut et les pages de connexion ne chargent plus aucun script tiers : leur CSS Tailwind est compilé et servi par le site.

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
- Nombre de fichiers et taille décompressée plafonnés avant toute extraction, 5 000 entrées et 100 Mio par défaut : `CMS_PLUGINS_ZIP_MAX_ENTRIES` et `CMS_PLUGINS_ZIP_MAX_BYTES` pour les extensions, `CMS_THEMES_ZIP_MAX_ENTRIES` et `CMS_THEMES_ZIP_MAX_BYTES` pour les thèmes.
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
- Ne chargez ni script ni CSS depuis un CDN, en particulier le CDN de Tailwind (`cdn.tailwindcss.com`) : livrez des fichiers compilés dans vos assets. Préférez des fichiers JS à du code en ligne et aux attributs `on*` : un site peut durcir sa politique CSP.
- Une page qui doit être affichée dans un cadre par un autre site pose ses propres en-têtes `X-Frame-Options` et `Content-Security-Policy` : le noyau ne les écrase pas.

## Signaler une faille

Ne publiez pas de faille dans une *issue* publique. Contactez le mainteneur du dépôt via la page GitHub du projet (onglet *Security* → *Report a vulnerability* si disponible).
