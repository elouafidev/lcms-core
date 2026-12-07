# Utiliser l'administration

L'administration est accessible à l'adresse `/admin` (par exemple <http://localhost:8000/admin>). Seuls les comptes qui ont au moins une permission peuvent y entrer.

Le menu de gauche contient deux parties :

- **Plateforme** : les pages du noyau (extensions, apparence, paramètres) ;
- **Extensions & Modules** : les pages ajoutées par les extensions actives (Pages, Blog, Boutique…). Une extension désactivée disparaît du menu.

Chaque page n'apparaît que si votre rôle a la permission correspondante.

## Gestion des Plugins (extensions)

![Liste des extensions](screencapture/screencapture-admin-plugins-index.png)

Cette page liste toutes les extensions trouvées dans `Plugins/`, avec leur version, leur état et leurs actions :

| Bouton | Effet |
|---|---|
| **Activer** | Installe l'extension si besoin (création de ses tables), puis l'active. |
| **Désactiver** | Arrête l'extension. Ses données sont conservées. |
| **Désinstaller** | Retire l'extension du CMS. Sur la fiche de l'extension (**Configurer**), la case *Purger les données* supprime aussi ses tables (irréversible). |
| **Supprimer** | Efface le dossier d'une extension désinstallée. |
| **Configurer** | Ouvre la fiche de l'extension : description, dépendances, paquets Composer requis, extensions suggérées. |

**Importer une extension (.zip)** : réservé au Super Administrateur. L'archive doit contenir un `plugin.json` valide. Cochez *Écraser si existant* pour mettre à jour une extension déjà présente : ses nouvelles migrations sont appliquées et, si elle est active, ses nouvelles permissions sont enregistrées.

Si une extension ne peut pas être activée (version de PHP, dépendance absente, paquet Composer manquant…), le message explique pourquoi. Une extension en **Quarantaine** a planté au démarrage : son erreur est affichée sur la page.

## Apparence

### Gestion des Thèmes

![Liste des thèmes](screencapture/screencapture-admin-themes-index.png)

- **Activer ce thème** : le site public utilise immédiatement ce thème, et ses fichiers CSS et images sont copiés dans `public/vendor/themes/`.
- **Désactiver le thème** : le site revient au rendu par défaut des extensions.
- **Publier les assets** : recopie les fichiers CSS et images d'un thème (utile après une modification).
- **Importer un thème (.zip)** : réservé au Super Administrateur.
- **Supprimer** : impossible pour le thème actif.

### Personnaliser apparence

Sans modifier les fichiers du thème, vous pouvez ajouter :

- du **CSS personnalisé** (couleurs, polices, marges) ;
- du **JavaScript** injecté en bas de chaque page publique ;
- des **balises `<head>`** (Google Analytics, balise de vérification, favicon…), ajoutées via le hook `cms.head`.

> Ces champs sont publiés tels quels sur le site : n'y collez que du code de confiance.

## Paramètres

### Paramètres généraux (votre compte)

- modifier votre nom, votre e-mail et votre mot de passe ;
- activer la **double authentification (2FA)** : scannez le QR code avec une application (Google Authenticator, Microsoft Authenticator, Aegis…), puis confirmez avec un code ;
- voir vos **sessions actives** et déconnecter les autres appareils.

### Paramètres du site

- nom du site, URL publique, langue par défaut, fuseau horaire ;
- **mode maintenance** : les visiteurs voient une page 503 avec votre message ; les comptes Super Administrateur et Administrateur connectés continuent de naviguer ;
- **serveur SMTP** pour l'envoi des e-mails, avec un bouton d'envoi de test ;
- **lien de stockage** (`storage:link`) pour rendre les médias accessibles ;
- **vider les caches** (configuration, routes, vues, données) ;
- **diagnostic** : versions de PHP, Laravel et LCMS Core, base de données, espace disque, permissions de `storage/`.

### Mise à jour

Affiche la version installée et l'historique. Un Super Administrateur peut y envoyer un **paquet de mise à jour signé**. Voir [Sécurité](securite.md#mises-à-jour-du-noyau-signées).

> **Passage à la 2.1.** La version 2.1.0 déplace des fichiers du noyau et modifie `bootstrap/` et `config/auth.php`. Un paquet ZIP ne sait ni supprimer des fichiers ni toucher à ces dossiers : installez donc cette version par Git et Composer (`git pull`, puis `composer install`, puis `php artisan optimize:clear`), pas depuis cette page.

### Gestion des rôles

Un rôle est un ensemble de permissions. Quatre rôles sont créés à l'installation :

| Rôle | Usage prévu |
|---|---|
| Super Administrateur (`super_admin`) | Tous les droits, toujours. Seul à pouvoir importer des ZIP et mettre à jour le noyau. Ne peut pas être supprimé. |
| Administrateur (`admin`) | Administration du CMS, des comptes et de la configuration. |
| Éditeur (`editor`) | Gestion des contenus. |
| Utilisateur (`user`) | Profil personnel, sans accès à l'administration. |

Les permissions sont regroupées par catégorie. Quand vous activez une extension, ses permissions apparaissent dans la liste : **cochez-les pour les rôles concernés** (sauf Super Administrateur, qui les a déjà).

### Gestion des comptes

- créer un compte et lui attribuer un ou plusieurs rôles ;
- **bloquer / débloquer** un compte ;
- **révoquer ses sessions** (le déconnecter partout) ;
- **réinitialiser sa 2FA** s'il a perdu son téléphone.

## Les pages des extensions

Chaque extension active ajoute ses écrans dans *Extensions & Modules* : pages, articles, produits, commandes, menus, formulaires, médias, etc. Le détail de chaque extension est dans [Extensions officielles](extensions.md).

## Afficher du contenu sur le site

Les extensions fournissent des **directives Blade** que les thèmes utilisent pour afficher leurs contenus :

```blade
@menu('main-nav')             {{-- un menu --}}
@renderBlock('hero-accueil')  {{-- un bloc de contenu --}}
@renderForm('contact')        {{-- un formulaire --}}
@searchBar                    {{-- la barre de recherche --}}
@newsletterForm               {{-- l'inscription à la newsletter --}}
@langSwitcher                 {{-- le sélecteur de langue --}}
```

Le *slug* entre parenthèses est celui que vous avez choisi en créant le menu, le bloc ou le formulaire dans l'administration.
