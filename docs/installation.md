# Installation

Cette page explique comment installer LCMS Core, se connecter la première fois, activer des extensions, puis mettre le site en production et le mettre à jour.

## 1. Prérequis

- **PHP 8.3** ou plus récent, avec les extensions `mbstring`, `xml`, `curl`, `zip`, `intl`, `gd`, `fileinfo`, `sqlite3` et `pdo_sqlite` (ou le pilote PDO de votre base).
- **Composer 2**.
- **Une base de données** : SQLite (par défaut, rien à installer), MySQL, MariaDB ou PostgreSQL.
- **Node.js 20.19+ ou 22.12+** si vous voulez recompiler les assets (`npm run build`), y compris le CSS Tailwind du noyau et du thème par défaut (`npm run build:css`). Ce n'est pas nécessaire pour faire tourner le site : ce CSS compilé est livré avec le code.

Vérifiez votre version de PHP :

```bash
php -v
php -m        # liste les extensions installées
```

## 2. Installer

### Méthode A : depuis GitHub (recommandée pour développer)

```bash
git clone https://github.com/elouafidev/lcms-core.git
cd lcms-core
composer run setup
```

`composer run setup` fait tout, dans cet ordre :

1. installe les dépendances PHP ;
2. copie `.env.example` en `.env` et génère la clé de l'application ;
3. crée la base SQLite `database/database.sqlite` ;
4. exécute les migrations ;
5. crée les rôles et le compte super administrateur ;
6. installe les dépendances npm et compile les assets (`npm run build`).

> Si l'étape npm échoue (Node.js trop ancien), le site fonctionne quand même : les assets compilés ne servent qu'à certaines pages. Mettez Node.js à jour puis relancez `npm install && npm run build`.

### Méthode B : avec Composer (Packagist)

```bash
composer create-project elouafidev/lcms-core mon-site
cd mon-site
```

Composer crée `.env`, génère la clé, crée la base SQLite, lance les migrations et le seeder.

### Utiliser MySQL, MariaDB ou PostgreSQL

Créez une base vide, puis modifiez `.env` :

```dotenv
DB_CONNECTION=mysql        # ou mariadb, pgsql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=lcms
DB_USERNAME=lcms
DB_PASSWORD=votre-mot-de-passe
```

Puis :

```bash
php artisan migrate
php artisan db:seed
```

## 3. Lancer le site

```bash
php artisan serve
```

- Site public : <http://localhost:8000>
- Administration : <http://localhost:8000/admin>

## 4. Première connexion

| Champ | Valeur |
|---|---|
| E-mail | `admin@lcms.local` |
| Mot de passe | `Password123!` |
| Rôle | Super Administrateur (tous les droits) |

> **Changez ce mot de passe tout de suite** dans *Paramètres → Paramètres généraux*. Activez aussi la double authentification (2FA) sur ce compte.

L'inscription publique est fermée par défaut. Pour l'ouvrir, mettez `CMS_REGISTRATION_ENABLED=true` dans `.env`. Un compte inscrit n'a aucun rôle, donc aucun accès à l'administration tant qu'un administrateur ne lui en donne pas un.

## 5. Activer des extensions

Après l'installation, **aucune extension n'est active** : le site ne contient que le noyau. Activez celles dont vous avez besoin.

Depuis l'administration : menu **Gestion des Plugins**, puis bouton **Activer** sur la ligne de l'extension (elle est installée automatiquement si besoin).

Ou en ligne de commande :

```bash
php artisan cms:plugin:list                       # voir toutes les extensions et leur état
php artisan cms:plugin:enable lcmscore.pages      # installe (si besoin) puis active
php artisan cms:plugin:enable lcmscore.menus
php artisan cms:plugin:enable lcmscore.blog
```

La liste complète est dans [Extensions officielles](extensions.md).

Les permissions d'une extension (par exemple `blog.posts.manage`) sont créées à son activation. Le Super Administrateur a toujours tous les droits ; pour les autres rôles, cochez les nouvelles permissions dans *Paramètres → Rôles*.

## 6. Charger le site de démonstration (facultatif)

Le site de démonstration « Lumina Lifestyle » contient un magazine, une boutique, des pages, des menus, un formulaire et des blocs. Activez d'abord les extensions qu'il remplit, puis lancez la commande :

```bash
php artisan cms:plugin:enable lcmscore.i18n
php artisan cms:plugin:enable lcmscore.menus
php artisan cms:plugin:enable lcmscore.forms
php artisan cms:plugin:enable lcmscore.blocks
php artisan cms:plugin:enable lcmscore.pages
php artisan cms:plugin:enable lcmscore.blog
php artisan cms:plugin:enable lcmscore.commerce-lite
php artisan cms:plugin:enable lcmscore.newsletter
php artisan cms:plugin:enable lcmscore.analytics

php artisan lcms:seed-demo
```

La commande remplit les extensions actives (les autres sont ignorées) et active le thème `lumina-lifestyle`.

## 7. Mettre en production

### Configuration `.env`

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://www.mon-site.fr

MAIL_MAILER=smtp           # ou configurez le SMTP dans Paramètres → Paramètres du site
```

Ne mettez jamais `APP_DEBUG=true` en production : les pages d'erreur afficheraient des informations sensibles.

Réglages de sécurité à décider avant l'ouverture (détails dans [Sécurité](securite.md)) :

```dotenv
CMS_2FA_REQUIRED=admin     # impose la 2FA aux super administrateurs et administrateurs
CMS_HSTS_ENABLED=true      # par défaut ; l'en-tête n'est envoyé qu'en HTTPS
```

Les en-têtes de sécurité (`X-Frame-Options`, `Content-Security-Policy`, `Referrer-Policy`…) sont actifs par défaut.

### Commandes de déploiement

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan storage:link                    # rend /storage accessible (médias)
php artisan cms:theme:publish-assets --all  # copie les CSS/images des thèmes dans public/
php artisan cms:plugin:publish-assets --all # idem pour les extensions
php artisan optimize                        # met en cache config, routes, vues et extensions
```

`php artisan optimize` inclut `cms:plugin:cache` : la liste des extensions est lue depuis un fichier au lieu de rescanner `Plugins/` à chaque requête. Le cache est réécrit automatiquement quand vous installez, activez ou supprimez une extension depuis l'administration.

### Serveur web

- La racine web doit pointer sur le dossier **`public/`**, jamais sur la racine du projet.
- Les dossiers `storage/` et `bootstrap/cache/` doivent être accessibles en écriture par le serveur web.
- Sur un hébergement mutualisé avec un dossier `public_html`, suivez [ce guide](TROUBLESHOOTING_PUBLIC_HTML.md).

### Derrière un proxy ou un CDN

La limitation de débit (formulaires, recherche, API, commande) compte les requêtes par adresse IP. Derrière un proxy (Cloudflare, load balancer, Nginx en frontal), déclarez-le dans `bootstrap/app.php`, sinon tous les visiteurs partageront la même IP :

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->trustProxies(at: ['10.0.0.0/8']); // adresses de vos proxys
})
```

Si le proxy termine HTTPS, cette déclaration permet aussi au site de savoir que la visite est en HTTPS. Sans elle, l'en-tête HSTS n'est pas envoyé.

## 8. Mettre à jour

### Avec Git et Composer

```bash
git pull origin main
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan db:seed --class=RoleSeeder --force   # ajoute les nouvelles permissions du noyau
php artisan cms:theme:publish-assets --all
php artisan optimize
```

Ne sautez pas `cms:theme:publish-assets` : depuis qu'il n'utilise plus le CDN de Tailwind, le thème par défaut charge son CSS compilé `css/tailwind.css`. Tant que ses assets ne sont pas republiés, ses pages s'affichent sans mise en forme.

### Avec un paquet ZIP signé (sans SSH)

Dans *Paramètres → Mise à jour*, un super administrateur peut envoyer un paquet de mise à jour. Le paquet doit être **signé** par une clé dont la clé publique figure dans `CMS_UPDATE_PUBLIC_KEYS`, et sa version doit être **plus récente** que la version installée. Le site passe en maintenance, la base et les fichiers sont sauvegardés, puis restaurés automatiquement en cas d'échec. Voir [Sécurité → Mises à jour signées](securite.md#mises-à-jour-du-noyau-signées).

## 9. Problèmes fréquents

| Problème | Solution |
|---|---|
| Le site affiche une erreur après l'activation d'une extension | `php artisan cms:recovery:safe-mode --on` désactive toutes les extensions le temps de corriger. `--off` pour revenir. |
| Une extension copiée à la main n'apparaît pas | Ouvrez la page *Gestion des Plugins* de l'administration ou lancez `php artisan cms:plugin:cache`. |
| CSS ou images d'un thème introuvables (404), pages du thème sans mise en forme après une mise à jour | `php artisan cms:theme:publish-assets --all` |
| Images de la médiathèque introuvables (404) | `php artisan storage:link` (ou *Paramètres du site → Stockage*) |
| Compte bloqué par la 2FA (téléphone perdu) | `php artisan cms:recovery:disable-2fa admin@lcms.local`. Si `CMS_2FA_REQUIRED` impose la 2FA, le compte en active une nouvelle à sa prochaine connexion. |
| Redirigé vers *Activer la double authentification* en ouvrant l'administration | `CMS_2FA_REQUIRED` impose la 2FA à ce compte : scannez le QR code avec une application d'authentification et saisissez le code. |
| Une page qui intègre le site dans un cadre (`<iframe>`) reste vide | Le site refuse d'être affiché dans un cadre par un autre domaine. Voir `CMS_FRAME_OPTIONS` et `CMS_CSP_POLICY` dans [Sécurité](securite.md#en-têtes-http). |
| Modifications de configuration ignorées | `php artisan optimize:clear` |
| Erreur `429 Too Many Requests` | Limite de débit atteinte ; attendez une minute ou augmentez `CMS_RATE_LIMIT_*` dans `.env`. |
