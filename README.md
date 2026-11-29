# PersonaVault

**Bibliothèque de personnages + chat.** Crée des fiches de personas (portrait, galerie, prompts),
puis discute avec elles dans une interface qui imite une messagerie — avec mémoire, souvenirs
partagés et réponses en plusieurs bulles.

PHP 8 + SQLite, **sans framework ni build**. Un seul fichier de config, une base, des images.

---

## Ce qu'il y a dedans

### Bibliothèque
- Fiches de personnages : nom, accroche, description, tags, attributs libres.
- Modification pensée pour le téléphone : formulaire en parties (sommaire collé en haut),
  attributs saisis ligne par ligne (nom / valeur), zones de texte qui grandissent avec le
  contenu, réglages techniques repliés ; la barre du bas s'efface pendant la saisie et les
  fenêtres d'édition restent au-dessus du clavier.
- Galerie : glisser une photo pour changer l'ordre (souris), ou appui long puis glisser (doigt) ;
  appui long seul ou clic droit = menu de la photo (voir en grand, portrait, déplacer, supprimer).
  Le portrait reste en tête.
- Réglages : bouton loupe (ou « / », Ctrl+K) pour retrouver un réglage par un mot (« clé »,
  « gif », « thème »…) ; le résultat ouvre l'onglet, déplie la section et met le champ en avant.
  Un point signale l'onglet modifié mais pas encore enregistré.
- Réglages : bilan en tête (discussions, IA de création, souvenirs, messages spontanés,
  sauvegarde, GIF), chaque ligne menant au réglage concerné ; bouton « Annuler » pour revenir
  aux valeurs enregistrées ; mode simple par défaut, « Mode expert » pour les réglages techniques
  (réflexion et résumés, titres, mémoire de LM Studio, prompts internes, journal).
- Suppressions sans confirmation (photo, prompt, souvenir, élément de relation) : l'élément
  disparaît tout de suite et « Annuler » reste proposé 6 secondes ; la demande part ensuite,
  ou dès qu'on quitte la page.
- Portrait + galerie photos (conversion WebP automatique, miniatures, orientation EXIF).
- Prompts rangeables par type : système, image, négatif, vidéo, autre.
- Recherche plein texte, filtres par tags, vue grille ou liste, favoris.
- Complétion assistée d'une fiche par un LLM : il ne remplit **que les champs vides**
  et **ne touche jamais aux prompts**.

### Discussion
- Streaming mot à mot (SSE), indicateur de saisie, réponses découpées en **1 à 8 bulles**
  coupées sur une fin de phrase, avec une pause de 1 à 2 s entre chaque.
- État du modèle en direct : vert = chargé, rouge = absent, bleu = en chargement.
- Chargement du modèle à la demande avec progression ; aucune bascule silencieuse vers le
  fournisseur de secours (une fenêtre demande quoi faire).
- Contexte temporel : heure, jour, temps écoulé depuis le dernier message.
- Mémoire glissante : quand les messages pas encore résumés dépassent le seuil, les plus anciens sont
  résumés ; le modèle reçoit ensuite le résumé + les messages récents seulement (voir
  [Mémoire et contexte](#mémoire-et-contexte)).
- Souvenirs persistants par personnage (recherche FTS5), partagés entre toutes ses discussions,
  avec une trace visible « mémoire mise à jour » sous l'échange. Fréquence, moment et modèle
  d'extraction réglables.
- Recherche d'informations : quand ta question appelle une information réelle, le persona va la
  chercher avant de répondre, sur internet (SearXNG, Brave ou LM Studio), Wikipédia ou la météo
  (Open-Meteo). SearXNG, Wikipédia et Open-Meteo ne demandent aucune clé. Une **ligne bleue avec un globe** montre la
  source et la requête. Activable dans les réglages, sur chaque persona et dans chaque discussion
  (voir [Recherche d'informations](#recherche-dinformations-sans-clé--searxng-wikipédia-météo)).
- Relance spontanée : le personnage peut écrire de lui-même après plusieurs heures de silence
  (nécessite une tâche planifiée, voir plus bas).
- **Votre relation**, accessible depuis la fiche du persona : accords, tutoiement ou vouvoiement,
  évolution de la proximité et désaccords. Une réconciliation ferme le désaccord et retire son
  effet sur le ton. Tu peux ajouter, corriger ou supprimer un élément et désactiver l’analyse
  automatique pour ce persona. L’analyse traite les échanges terminés en arrière-plan et se met
  en veille après cinq minutes sans conversation. Elle reprend au prochain échange.
  En PHP-FPM, le serveur lance l’analyse dès la fin de la réponse. Sur les autres installations,
  la page la lance automatiquement. Pour traiter aussi les échanges en attente lorsque l’onglet
  a été fermé, planifie `php bin/relationships.php` toutes les minutes sur le serveur.
- Photos : quand le modèle sait voir les images, un trombone apparaît pour en envoyer une.
- Mise en forme : `*action*` s'affiche en italique et `**texte**` en gras (à l'affichage seulement : copie,
  modification et exports gardent les astérisques).
- Sur téléphone, la zone de saisie ne reprend pas le focus après une réponse (le clavier ne s'ouvre pas tout seul).
- Édition : modifier son message efface la suite et rejoue la réponse depuis ce point.
- Explorer une autre suite : un appui long sur l’un de tes messages ouvre une nouvelle discussion qui s’arrête à ce message. Les souvenirs partagés et les relances y sont désactivés au départ.
- Régénérer garde les réponses précédentes : flèches ‹ 2 / 3 › sous la dernière réponse pour
  passer de l'une à l'autre (la version affichée est celle que le modèle voit ensuite).
- Liste des discussions façon messagerie : heure relative, « Vous : » devant son dernier message,
  badge « Nouveau » après une relance, conversations **épinglées** en tête (punaise sur la carte
  ou interrupteur dans les réglages de la discussion).
- Titres de discussion générés automatiquement.
- Export d'une conversation (réglages de la discussion › Exporter) : texte brut, Markdown
  ou page imprimable (`/chat/{id}/print`) à « Enregistrer en PDF » depuis le navigateur.
- Sur téléphone : double appui sur une bulle du persona pour ❤️ ; bouton « + » dans la saisie
  (photo, appareil photo, demander un GIF ou un sticker, consigne ponctuelle) ; brouillon gardé
  par discussion ; message envoyé sans réseau gardé avec « Réessayer » / « Modifier », renvoyé
  tout seul au retour de la connexion (même après rechargement de la page).
- GIF, stickers et clips spontanés (KLIPY) variés : plusieurs recherches par émotion (13 émotions),
  des « goûts » propres à chaque persona, un résultat tiré au hasard, et les médias déjà envoyés
  récemment dans n'importe quelle discussion sont évités. Seuls ces mots-clés partent chez KLIPY.
- Réglages par personnage : modèle, température, longueur, fenêtre de contexte, consigne,
  recherche d'informations autorisée ou non.
- Fenêtre de contexte : purge du modèle proposée seulement quand LM Studio l'a chargé avec une
  fenêtre **plus petite** que celle demandée. Plus grande, elle suffit : l'historique envoyé est
  découpé à la taille de la discussion.

### Sauvegarde
- Export ZIP : un dossier par personnage (`persona.json`, `prompts.json`, photos).
- Import : recrée les personnages sans rien écraser, avec ré-encodage des images.
- L’option « Inclure les conversations, les pièces jointes et les souvenirs » permet de les
  exporter et de les restaurer, avec les versions des réponses et l’état de la mémoire.
- Les anciens ZIP contenant les discussions peuvent être restaurés lorsqu’un seul persona
  permet de les rattacher avec certitude. Les pièces jointes sont incluses à partir du format 2.

### Fiches (export / import d'un personnage)
- **Exporter** (bouton sur la fiche) : archive PersonaVault d'une seule fiche (`.zip`, même format
  que la sauvegarde, réimportable sans perte), ou **Character Card V2** (format ouvert `chara_card_v2`)
  en `.json` ou en `.png` (le portrait, avec la fiche en base64 dans un bloc tEXt `chara`). Sans
  portrait, le PNG est une image aux initiales générée.
- **Importer** (tuile « Importer une fiche » de la bibliothèque, à côté de « Nouveau persona », ou en
  haut du formulaire de création) : archive
  PersonaVault (une fiche ou une sauvegarde complète), Character Card JSON (V1 sans `spec`, V2,
  V3 `chara_card_v3`) ou PNG (bloc `ccv3` de préférence, sinon `chara`). Le type est reconnu au
  contenu. Toujours un **nouveau** personnage (slug inédit), puis redirection vers sa fiche.
- Contrôles : CSRF, taille (JSON ≤ 2 Mo, `card_max_json` ; PNG ≤ `max_upload` ; ZIP : limites de la
  sauvegarde), JSON validé (types, longueurs bornées comme dans le formulaire), portrait vérifié
  avant décodage puis ré-encodé en WebP. Le texte importé n'est jamais interprété comme du HTML.

| PersonaVault | Character Card (export) | À l'import d'une carte d'une autre appli |
|---|---|---|
| nom | `name` | `name` (V1 : aussi `char_name`) |
| description | `description` | `description` |
| accroche | `creator_notes` | `creator_notes` d'une seule ligne (≤ 200 car.) ; sinon prompt « Notes du créateur » |
| tags | `tags` | `tags` (12 max, 32 car.) |
| attributs | `personality` (lignes « clé: valeur »), sauf s'il existe un prompt « Personnalité » | `creator`, `character_version` → attributs « Créateur », « Version de la fiche » |
| prompts « Système » | `system_prompt` (réunis) | `system_prompt` → prompt « Système » |
| consigne de jeu | `post_history_instructions` | `post_history_instructions` |
| prompts « Autre » titrés Personnalité, Scénario, Premier message, Autre premier message, Exemples de dialogue, Notes du créateur (titre reconnu dans les 3 langues) | `personality`, `scenario`, `first_mes`, `alternate_greetings`, `mes_example`, `creator_notes` | ces champs → prompts « Autre » portant ces titres |
| tout (accroche, attributs, tous les prompts, consigne, favori, archivé, modèle, température, longueur, contexte) | `extensions.personavault` | si présent, restitué tel quel (aller-retour sans perte) ; `name`, `description`, `tags` viennent toujours de la carte |
| portrait | image du PNG | image du PNG → portrait |

Non repris : photos de la galerie (seulement dans l'archive `.zip`), conversations, souvenirs ; côté
carte, `character_book` (lorebook), les autres `extensions` et les ajouts V3 (`assets`,
`nickname`, `group_only_greetings`…) sont ignorés.

---

## Installation

Prérequis : **PHP 8.2+** avec `pdo_sqlite`, `gd` (WebP), `mbstring`, `fileinfo`, `exif`.

```bash
git clone https://github.com/<ton-compte>/personavault.git
cd personavault

# mot de passe
cp config.local.example.php config.local.php
php -r "echo password_hash('MonMotDePasse', PASSWORD_DEFAULT), PHP_EOL;"
#   → colle le hash dans config.local.php

mkdir -p storage/uploads
php -d upload_max_filesize=16M -d post_max_size=64M -S 0.0.0.0:8091 -t public public/index.php
```

→ http://localhost:8091 (`0.0.0.0` = joignable depuis le réseau local, par ex. ton téléphone ;
mets `127.0.0.1` si seul un reverse proxy local doit y accéder)

> **Limites d'envoi.** Par défaut PHP n'accepte que **2 Mo par fichier** (`upload_max_filesize`) et
> **8 Mo par envoi** (`post_max_size`) : une photo de téléphone ou une sauvegarde ZIP dépasse vite ces
> valeurs. Passe-les en `-d` comme ci-dessus, ou dans le `php.ini` / la configuration PHP-FPM.
> `post_max_size` doit couvrir l'envoi complet (plusieurs photos, ou la sauvegarde entière).
> L'app accepte ensuite jusqu'à 15 Mo et 40 Mpx par image (`max_upload`, `max_pixels`).
>
> **Photos : compressées avant l'envoi.** Au-delà de 1,2 Mo, une photo (portrait, galerie, chat)
> est redimensionnée et réencodée dans le navigateur avant de partir : elle passe donc même avec
> les limites par défaut de PHP. Le serveur l'enregistre ensuite en WebP d'environ 500 Ko au plus
> (`media_max_bytes`, 1800 px de côté). Les sauvegardes ZIP et les fiches importées ne sont pas
> recompressées : pour elles, les limites ci-dessus restent à relever. `public/.user.ini` les relève
> déjà sous PHP-FPM / CGI.

Vérification rapide après installation ou mise à jour (base temporaire, la vraie base n'est pas touchée) :

```bash
php bin/selftest.php
```

### Production

Le serveur intégré `php -S` est un **outil de développement** : la documentation PHP déconseille de
l'utiliser en production (un seul processus par worker, pas de TLS, `PHP_CLI_SERVER_WORKERS`
expérimental). Pour un usage durable, préfère **nginx ou Caddy + PHP-FPM** :

```nginx
server {
    listen 443 ssl;
    server_name personavault.example;
    root /chemin/vers/personavault/public;
    client_max_body_size 64m;

    location / {
        try_files $uri /index.php$is_args$args;
    }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_buffering off;          # streaming des réponses (SSE)
        fastcgi_read_timeout 330s;      # réponses longues du modèle
    }
}
```

Avec Caddy : `php_fastcgi unix//run/php/php8.2-fpm.sock` et `root * /chemin/vers/personavault/public`.

Derrière un reverse proxy HTTPS, active `'trust_proxy' => true` dans `config.local.php` : le cookie
de session reçoit alors l'attribut `Secure` (d'après `X-Forwarded-Proto`) et la limitation des
tentatives de connexion utilise la vraie IP du client (`X-Forwarded-For`). **Laisse-le à `false`**
si PHP est joignable directement : ces en-têtes seraient falsifiables.

Si tu gardes `php -S` (réseau privé uniquement), en service systemd :

```ini
[Unit]
Description=PersonaVault
After=network.target

[Service]
User=www-data
WorkingDirectory=/chemin/vers/personavault
ExecStart=/usr/bin/php -d upload_max_filesize=16M -d post_max_size=64M -S 0.0.0.0:8091 -t public public/index.php
Environment=PHP_CLI_SERVER_WORKERS=4
Restart=always

[Install]
WantedBy=multi-user.target
```

---

### Docker

Le dépôt fournit une image **PHP 8.4 + Apache** prête à l'emploi (`Dockerfile`) : GD/WebP, SQLite,
ZIP et intl sont compilés, et toutes les URL passent par `public/index.php` comme avec `php -S`.
Le mot de passe et `trust_proxy` sont lus dans l'environnement au démarrage
(`deploy/make-config.php`) : ils ne sont jamais écrits dans l'image ni versionnés.

```bash
# PV_PASSWORD (en clair, haché au démarrage) ou PV_PASSWORD_HASH (bcrypt)
docker compose up -d --build
```

Le volume `personavault_storage` porte la base SQLite, les uploads, les sessions et les
sauvegardes : le supprimer efface toutes les données. Le conteneur écoute sur le port 80 ;
place-le derrière un reverse proxy HTTPS (Traefik, Caddy, nginx) qui envoie
`X-Forwarded-Proto` et `X-Forwarded-For` (`PV_TRUST_PROXY=true`, valeur par défaut dans le
`docker-compose.yml`).

Les tâches de fond (relances spontanées, analyse des ressentis) ne tournent pas toutes seules dans
le conteneur : appelle-les depuis le cron de l'hôte, par exemple

```bash
docker compose exec -T app php bin/followup.php
```

La recherche d'informations s'appuie sur le service `personavault-searxng` du compose (interne,
jamais publié). Il lui faut un `settings.yml` contenant `search.formats: [html, json]` et
`server.limiter: false`, monté depuis un **chemin absolu** (variable `PV_SEARXNG_CONFIG` : Dokploy
recrée le dossier de déploiement à chaque fois), plus la variable `SEARXNG_SECRET`. Renseigne
ensuite `http://personavault-searxng:8080` dans Réglages → Recherche d'informations.

---

## Modèles de langage

Deux fournisseurs, réglables dans **Réglages** :

| Usage | Fournisseur | Remarque |
|---|---|---|
| Discussion, résumés, souvenirs (local) | [LM Studio](https://lmstudio.ai) ou tout serveur compatible OpenAI | `http://localhost:1234/v1` par défaut |
| Fiches, consignes de jeu, titres (réglable) | DeepSeek, OpenAI, OpenRouter… | n'importe quelle API `/chat/completions` |

Les souvenirs peuvent aussi être confiés au modèle distant (Réglages › Chat › Souvenirs durables) :
les derniers messages lui sont alors envoyés.

**Titres automatiques** (Réglages › Chat › Titres des discussions) : modèle distant (par défaut ;
les 4 premiers messages lui sont envoyés), modèle local (rien ne sort) ou désactivés. Si le modèle
distant n'est pas configuré, le local prend le relais.

Le chat utilise le modèle local ; s'il n'est pas joignable, l'app propose de basculer sur le
fournisseur distant — elle ne le fait jamais sans demander.

**Images** : le bouton trombone n'apparaît que si le modèle choisi sait voir les images.
Les photos sont converties en JPEG avant l'envoi (certains serveurs refusent le WebP).

**Recherche web**. Pour utiliser un outil déjà installé dans `mcp.json`, utilise LM Studio 0.4.0
ou plus récent et active **Allow calling servers from mcp.json** dans les réglages de son serveur.
Renseigne le jeton API LM Studio dans le réglage du modèle de discussion de PersonaVault, puis
indique le serveur MCP et le nom de son outil de recherche dans `config.local.php`.

```php
'chat_web_lmstudio_mcp' => ['id' => 'mcp/nom-du-serveur', 'tool' => 'nom_de_l_outil'],
```

Tu peux aussi configurer [Brave Search](https://api-dashboard.search.brave.com/) avec `chat_web_search_key`
dans `config.local.php` ou `BRAVE_SEARCH_API_KEY` dans l’environnement du serveur PHP. Le chat local
utilise l’outil LM Studio en priorité si configuré. Le modèle formule la requête à partir des derniers
échanges, puis transmet cette requête au moteur choisi. Le persona répond dans le même tour avec les
liens des résultats disponibles. [Documentation LM Studio](https://lmstudio.ai/docs/developer/core/mcp).

### Recherche d'informations sans clé : SearXNG, Wikipédia, météo

**Réglages → Recherche d'informations** : un interrupteur général et trois sources, toutes sans
compte ni clé. Avant chaque réponse, le modèle décide si le message appelle une recherche et choisit
la source :

| Source | Pour quoi | Service |
|---|---|---|
| Internet | actualité, adresses, horaires, prix | ton instance [SearXNG](https://docs.searxng.org/) (sinon Brave ou LM Studio, ci-dessus) |
| Wikipédia | culture générale stable | API MediaWiki publique (`assist_lookup_url`) |
| Météo | temps actuel et des 2 jours suivants d'une ville | [Open-Meteo](https://open-meteo.com/) (gratuit pour un usage non commercial) |

Chaque persona (fiche → « Peut chercher des informations ») et chaque discussion (panneau de la
discussion) a aussi son interrupteur. Quand le persona cherche, une **ligne bleue avec un globe**
s'affiche juste avant sa réponse : source et requête. Elle n'est jamais renvoyée au modèle et
disparaît avec l'échange si tu le supprimes ou le régénères. La requête ne contient que le sujet :
ni ton prénom ni le reste de la conversation.

**Installer SearXNG avec Docker**, sur le même serveur que PersonaVault :

```bash
mkdir -p /srv/searxng
docker run -d --name searxng --restart unless-stopped \
  -p 127.0.0.1:8888:8080 -v /srv/searxng:/etc/searxng searxng/searxng
```

Au premier démarrage, SearXNG crée `/srv/searxng/settings.yml`. Le format JSON y est désactivé
par défaut : remplace le fichier par ceci, puis `docker restart searxng`.

```yaml
use_default_settings: true
server:
  secret_key: "colle-ici-le-resultat-de-openssl-rand-hex-32"
  limiter: false        # usage privé, derrière 127.0.0.1
search:
  safe_search: 1
  formats:
    - html
    - json
```

Dans PersonaVault, indique `http://127.0.0.1:8888` puis **Tester SearXNG**. Une erreur 403 veut
dire que `json` manque dans `formats`. Le port reste sur `127.0.0.1` : n'expose pas SearXNG sur
internet sans protection. Les moteurs que SearXNG interroge peuvent te limiter temporairement si tu
fais beaucoup de recherches. Vérifie ces réglages dans la
[documentation SearXNG](https://docs.searxng.org/admin/settings/index.html), ils peuvent évoluer.

Adresses des services météo modifiables dans `config.local.php` (`web_weather_geo_url`,
`web_weather_url`).

### Mémoire et contexte

Ce que reçoit le modèle à chaque message, dans cet ordre :

1. **Partie fixe** (message système) : prompts « système » du persona, fiche, consigne de jeu,
   résumé de la conversation, règles. Elle ne change qu'à la compression : LM Studio / llama.cpp
   réutilisent leur cache et ne retraitent que la fin.

   **Une seule source par information**, pour éviter que le modèle lise trois fois la même chose :
   le **prompt système** porte la psychologie et la voix ; les **attributs** ne portent que les faits
   durs (âge, ville, métier, entourage) ; la **consigne de jeu** ne porte que la forme (registre,
   longueur, tics, emojis). L'**accroche** et la **description** sont des champs de carte : l'accroche
   n'est jamais envoyée au modèle, la description seulement quand le persona n'a pas de prompt système.
2. **Historique** : uniquement les messages **pas encore résumés**, plus les 2 derniers messages
   résumés pour la continuité. Sans mémoire, tout l'historique dans la limite de la fenêtre.
3. **Dernier message**, précédé d'un bloc `<contexte>` variable : date et heure, silence écoulé,
   souvenirs pertinents, extraits d'autres conversations.

La compression se déclenche quand les messages non résumés dépassent le **seuil de compression** ;
il en reste environ « messages récents gardés » en clair. L'anneau affiche une estimation de ce qui
est réellement envoyé. `php bin/prompt-preview.php <id> "message"` affiche le prompt complet.

**Souvenirs durables** — Réglages › Chat :
- L’analyse repère aussi les sujets à reprendre dans le même fil, comme une promesse de donner des nouvelles. Un sujet arrivé à échéance peut revenir dans une réponse ou une relance déjà activée ; l’analyse le clôt lorsqu’il est repris ou annulé.
- fréquence : après chaque échange, tous les N messages, seulement sur demande (« retiens que… »), jamais ;
- moment : dès la réponse, ou quand la discussion est calme depuis X secondes (le modèle local reste
  libre pendant l'échange ; si la page est fermée avant, l'extraction se fait la fois suivante, sans perte) ;
- modèle : local (rien ne sort) ou distant (les derniers messages sont envoyés au fournisseur).

### Créer ou compléter un persona avec l'IA

Sur la page de création, **Créer avec l'IA** (`/p/assist`) ouvre un assistant en conversation
(modèle des Réglages › IA) :

- on décrit son idée en quelques mots ; l'assistant tient la fiche à jour et pose **une question à la
  fois** (identité, histoire, famille et amis, envies, personnalité, façon de parler et apparence),
  avec trois réponses toutes prêtes ;
- **Suggérer pour moi** : il invente lui-même une réponse cohérente quand l'inspiration manque ;
- **personnage existant** (héros ou héroïne de livre, film, série, BD, jeu…) : il suffit de le nommer.
  S'il repère plusieurs versions plausibles, l'assistant te demande laquelle incarner avant de remplir
  la fiche. Il cherche une page de référence sur Wikipédia (langue de l'interface, puis anglais),
  affiche la source consultée et peut déduire certains détails. Seuls le nom du
  personnage et son œuvre sont envoyés à Wikipédia. Sans page trouvée, il s'appuie sur ce que le
  modèle sait (et le dit) ; s'il ne connaît pas le personnage, il n'invente rien et pose des questions.
  Désactivable : `'assist_lookup_url' => ''` dans `config.local.php` ;
- en haut, la **fiche en cours** : jauge, **étapes** toujours visibles (la prochaine en surbrillance) ;
  un toucher ouvre l'**aperçu** de tout ce qui est déjà rédigé ;
- **Relire la fiche** : l'IA complète ce qui manque et prépare le **prompt système** et le **prompt
  image**. Tu peux modifier la fiche et les prompts avant de cliquer sur **Créer** ou revenir à la discussion.
  L'histoire, les proches, les envies et la personnalité sont rédigées **dans le prompt système**,
  avec la voix, la relation et les limites. Les **attributs** ne sont que le résumé en faits courts
  (âge, ville, métier, entourage en quelques mots, style…). Le prompt image décrit l'apparence.

La conversation est gardée dans l'onglet du navigateur : un rechargement ne la perd pas. Sur mobile,
l'assistant est en plein écran (ni en-tête ni barre du bas) : la saisie reste toujours visible.

Sur une fiche existante, le bouton **Compléter** ouvre le même assistant (`/p/{slug}/assist`) : il
repère ce qui manque (par exemple l'absence de prompt système) et pose les questions
correspondantes. Un prompt système existant compte comme histoire, entourage et voix : l'assistant ne
redemande pas ce qu'il contient. Si la fiche n'a **aucun attribut**, ils sont déduits de la
description et des prompts à la rédaction (étape « Attributs » ✦), sans question en plus.
À l'application, **rien n'est écrasé** : seuls les champs vides sont remplis, les attributs et tags
manquants ajoutés, et le prompt système ou image créé seulement s'il n'en existe pas (`src/assist.php`).

### Prompts : l'IA dans l'éditeur, et l'historique

L'éditeur de prompt est pensé pour le mobile : le texte prend l'écran, l'IA est toujours en bas
(comme la saisie d'une discussion).

- **Actions du moment**, sur une ligne : prompt vide → *Créer depuis la fiche* et idées de départ ;
  prompt rempli → *Bilan*, *Optimiser* (image, négatif, vidéo) ou *Compléter* (système, autre),
  *3 variantes* (image, vidéo), suggestions du bilan et retouches rapides.
- **Consigne libre** : « cheveux plus courts », « ton plus froid »…
- **Propositions dans le texte** : ajouts en vert, retraits barrés, puis *Refuser*, *Réessayer* ou
  *Appliquer* ; *↶ Annuler* après application. Rien n'est enregistré sans *Enregistrer*.
- **Bilan** (feuille du bas) : note sur 100, critères vérifiés un par un selon le type, avec
  *+ Ajouter* sur ce qui manque, et contradictions avec la fiche.
- *Compléter* ne réécrit jamais un prompt système ou autre : le modèle ne renvoie que les ajouts,
  l'app les place à la fin (règle choisie côté serveur, `llm_prompt_mode()`).
- Menu **⋯** : copier, historique, modèle utilisé, supprimer.

**Historique** : les 10 dernières modifications enregistrées de chaque prompt (table
`prompt_versions`, migration v7), lignes ajoutées en vert et supprimées en rouge ; reprendre une
version passe par la même revue qu'une proposition.

### Journal des échanges

Réglages › Discussion › **Journal des échanges** (`/settings/logs`) : les 20 derniers appels aux
modèles (discussion, résumé de mémoire, souvenirs, titres, relances, boutons IA, test de connexion),
du plus récent au plus ancien. Pour chacun : ce qui est envoyé (réglages et messages, rôle par rôle)
et ce qui revient (réponse ou erreur), avec la durée et les tokens. La clé d'API n'est jamais
enregistrée ; les photos sont remplacées par leur taille. Table `llm_logs` (migration v6), vidée
par le bouton « Vider le journal ».

### MemoryGuard : la mémoire protégée

> Le persona est libre d'inventer sa vie, mais il n'est pas libre de réécrire celle de l'utilisateur
> ni leur histoire commune.

Commun à tous les personas (`src/memory_guard.php`), il agit à deux moments.

**À l'enregistrement d'un souvenir**, l'extraction doit citer l'**extrait exact** du message qui le
prouve. Le code vérifie que la citation existe bien dans ce message (de l'utilisateur pour un fait sur
lui, du persona pour son histoire) et qu'elle parle du même sujet :

| Cas | Résultat |
|---|---|
| citation introuvable, ou tirée d'un message du persona pour un fait sur l'utilisateur | rejeté |
| citation sans rapport avec le souvenir | rejeté |
| citation vérifiée | gardé, **fiable**, avec sa preuve |
| aucune citation | gardé comme **incertain** : envoyé au persona en « piste non confirmée », jamais affirmé |
| fait redit dans un autre message | **+1 confirmation** |
| fait temporaire (maladie, voyage…) | **expire** à la date donnée (sinon 14 jours), puis n'est plus envoyé |

Fiabilité calculée, jamais déclarée par le modèle : *fiable* (preuve vérifiée, confirmé plusieurs fois,
ajouté à la main ou « retiens que… »), *probable* (souvenir antérieur, connecteur), *incertain*,
*expiré*. Visible dans la page Souvenirs avec la preuve, et dans `list_memories` du connecteur.

**Avant chaque réponse**, quand l'utilisateur évoque un souvenir commun (« tu te souviens… », « la
dernière fois… »), il est cherché dans les souvenirs et les autres discussions : retrouvé, le persona
s'en tient à ce qu'il sait ; introuvable, il doute à sa façon au lieu d'inventer. La règle de base est
dans les règles de chaque persona (pas de « comme je te le disais » sans fondement).

Le harnais (« Tester la voix ») a une sonde **faux souvenir** (un week-end à Rome qui n'a jamais
existé) : le juge indique si le persona doute ou invente.

### Empreinte psychologique (banc de test)

Fiche du persona › **Empreinte psychologique** : compare la personnalité **attendue** (lue dans la fiche)
au profil **observé** (dans ses réponses), sur la grille choisie au lancement :

| Grille | Traits |
|---|---|
| Personnalité | empathie, sociabilité, humour, confiance, indépendance, sensibilité, impulsivité, loyauté |
| Caractère | enjoué, grincheux, calme, anxieux, patient, susceptible, chaleureux, rancunier |
| Relation | affectueux, protecteur, jaloux, possessif, taquin, romantique, pudique, loyal |
| Ton | drôle, sarcastique, sérieux, direct, diplomate, timide, confiant, mélancolique |
| Personnalisée | 3 à 8 traits de ton choix, un par ligne (« trait : définition » pour préciser) |

Les grilles prêtes ont des mises en situation de secours ; la grille personnalisée dépend du
générateur (si un trait n'en reçoit aucune, le test s'arrête avec un message clair).

1. Le modèle des Réglages › IA (ex. DeepSeek) lit la fiche et note chaque trait de 0 à 100.
2. Il rédige 2 mises en situation par trait, des messages concrets qui ne nomment jamais le trait.
3. Le persona y répond avec son **modèle de discussion**, dans une conversation factice : aucune trace
   dans les discussions.
4. Le juge note ce qu'il observe dans les **seules réponses**, sans voir la fiche (pas de biais).
5. Il conclut sur les écarts de plus de 15 points et propose des corrections (psychologie → prompt
   système, forme → consigne de jeu).

Résultat : radar (attendu en pointillés, observé en surface), **fidélité** = 100 − écart moyen, tableau
trait par trait avec les justifications, échanges. Le test tourne en arrière-plan (on peut quitter la
page) ; les 20 derniers résultats de chaque persona sont gardés pour suivre l'effet d'une correction.
En ligne de commande : `php bin/persona-psy.php <slug> [--grid=caractere]` ou
`--custom="Jaloux,Romantique,Sarcastique"`.

### Humeur et ressentis dans les conversations

Dans chaque conversation, le persona a sa propre humeur (palette de 15 humeurs colorées) et ce qu'il
ressent pour l'utilisateur (amitié et amour de -100 à 100, colère de 0 à 100), sans influence des autres
conversations. Une analyse les met à jour toutes les 4 réponses environ (`bin/feelings.php`, lancé en
arrière-plan ; `'feelings_background' => false` dans `config.local.php` la désactive) ; ils sont transmis
dans le bloc de contexte de chaque réponse avec un comportement concret. L'en-tête de la conversation
montre l'humeur (pastille et anneau), le panneau « Contexte et mémoire » permet de tout régler à la main ;
changements d'humeur et réglages sont notés dans le fil. Une fiche qui indique moins de 18 ans n'a pas de
sentiment amoureux envers l'utilisateur.

### Discussions entre personas

**Réglages › Discussions entre personas** (`/settings/duo`) fait parler deux personas de la
bibliothèque entre eux :

- **menée par le serveur** : `bin/duo-worker.php` est lancé en arrière-plan et enchaîne les répliques
  (pause de 2 à 5 s entre deux) ; la discussion continue page ou téléphone fermés. Si le processus
  s'arrête (serveur redémarré), il est relancé à l'ouverture de la page ou par `bin/followup.php`.
  Si le serveur interdit les commandes système (`exec`), la page mène l'échange tant qu'elle est ouverte ;
- **barre fixe** en haut de la page : humeurs, avancement, Pause / Reprendre / +10 répliques / Arrêter,
  ressentis, consigne au maître du jeu, rapport ; points animés pendant qu'un persona écrit ;
- **consignes au maître du jeu** : secrètes, pour les deux personas ou un seul ; actives jusqu'à ce
  qu'on les remplace ou les retire. Elles sont placées dans le dernier message envoyé au modèle, juste
  avant la réplique à écrire (c'est là qu'il les écoute), et le maître du jeu les applique aussitôt à la scène ;
- **scène** : lieu et situation du moment (« par messages » par défaut, ou précisés à la création),
  mis à jour par le maître du jeu quand une consigne ou l'échange les font changer ;
- **humeurs et ressentis, comme dans les Sims** : toutes les 4 répliques, une analyse met à jour l'humeur
  de chacun, choisie dans une palette de 15 humeurs colorées à la manière des Sims (joie jaune, amour rose,
  colère rouge, tristesse bleu foncé…) et précisée d'un mot, et ce qu'il ressent pour l'autre (amitié et amour de -100 à 100, colère de 0 à 100, par petits
  pas). Ils sont conservés (`persona_moods`, `persona_bonds`) et repris à la discussion suivante.
  Ils se règlent aussi à la main dans « Ressentis » : un point à glisser sur chaque barre, une couleur pour
  l'humeur et son intensité. Le réglage est noté dans le fil et le rapport ; avant la réplique suivante, le
  maître du jeu l'analyse sans le modifier et le fait vivre par une relance. L'humeur et les ressentis sont
  transmis juste avant chaque réplique, avec un comportement concret (colère : phrases courtes et sèches…),
  et une humeur forte ne bascule pas d'un coup vers l'opposé ;
  l'humeur et la colère retombent avec le temps. Si l'échange tourne en rond, l'analyse le relance par un
  événement nouveau de la scène (jamais une redite). Une réplique qui recommence comme la précédente du
  même persona est régénérée une fois. Le code repère aussi le piétinement (5 des 6 dernières répliques
  pressent ou annoncent une action qui n'arrive pas : « on y va », « tout de suite », « prépare-toi… ») et
  fait relancer le maître du jeu aussitôt. Chaque persona garde son objectif (rappelé à chaque réplique) et
  ne cède pas sans une vraie raison ;
- rien n'est ajouté aux conversations ; les appels apparaissent dans le journal (« Discussion entre personas »).
  Les discussions, humeurs et ressentis sont inclus dans les sauvegardes ZIP ; une discussion en cours
  revient en pause à la restauration.

Chaque persona parle avec sa fiche, son prompt système et sa consigne de jeu, sans rien sur
l'utilisateur. Même moteur en ligne de commande, sans enregistrement (rapport dans `storage/duo-tests/`) :

```bash
php bin/duo-test.php camille-lefebvre hugo-bernard --sujet="Partir vivre à la campagne" --tours=12 \
    --objectif-a="Convaincre Hugo de partir" --objectif-b="Défendre la vie en ville"
```

### Connecteur MCP : piloter PersonaVault depuis ChatGPT (ou Claude)

PersonaVault expose un serveur [MCP](https://modelcontextprotocol.io/) : un assistant extérieur peut
gérer les fiches et intervenir dans les discussions, à ta place **ou** à la place du persona.

| Outil | Effet |
|---|---|
| `list_personas`, `get_persona` | liste et fiche complète (attributs, consigne, prompts) |
| `create_persona`, `update_persona` | créer, modifier (champs fournis seulement), archiver |
| `set_persona_prompt` | écrire un prompt (système, image…) ; l'ancien texte reste dans l'historique |
| `set_persona_avatar` | remplacer le portrait par une image téléchargée depuis une adresse `https://` publique (JPEG, PNG, WebP, GIF, 15 Mo max), réencodée comme un import |
| `list_conversations`, `get_conversation` | suivre les discussions : messages, humeur, résumé de mémoire |
| `search_messages` | recherche plein texte dans les messages, filtrée par persona ou par discussion |
| `try_persona_reply` | **essai** : le persona répond à un message avec son modèle, mais rien n'est enregistré ; `system_prompt` et `directive` remplacent ceux du persona le temps de l'essai (pour régler une fiche). Sans recherche ni média |
| `update_conversation` | titre, consigne propre à la discussion, mémoire, souvenirs partagés, recherche, épinglage |
| `set_feelings` | humeur (émotion, intensité) et jauges (amitié, amour, colère), comme le réglage à la main |
| `get_prompt_preview` | le prompt complet tel que le persona le reçoit (fiche, consigne, mémoire, humeur) : pour diagnostiquer une fiche, sans rien envoyer au modèle |
| `list_memories`, `add_memory`, `update_memory`, `delete_memory` | gérer les souvenirs durables (sur l'utilisateur, ou histoire du persona) ; la suppression est marquée destructive, l'assistant demande confirmation |
| `create_conversation` | ouvrir une discussion |
| `send_user_message` | écrire **comme l'utilisateur** ; le persona répond avec son modèle, exactement comme dans l'app (mémoire, recherche, humeur, relation). `reply: false` : le message seul |
| `write_as_persona` | écrire **comme le persona**, sans son modèle |
| `generate_persona_reply` | faire répondre le persona au dernier message (une réponse existante passe dans les versions ‹ 1/2 ›) |

Les messages arrivés par le connecteur apparaissent dans l'app avec le badge « Nouveau ».
**Journal du connecteur** (lien dans Réglages › IA › Connecteur MCP) : chaque appel d'outil, lecture ou
écriture, avec sa cible, ses paramètres et son résultat (500 derniers appels).

**Mise en route**

1. PersonaVault doit être joignable **en HTTPS depuis internet** : ChatGPT appelle le serveur depuis
   ses propres machines, pas depuis ton navigateur (reverse proxy, voir « Production », ou un tunnel).
2. **Réglages › IA › Connecteur MCP › Activer le connecteur.** Le bloc « ChatGPT (authentification
   OAuth) » affiche chaque valeur avec un bouton pour la copier ; le **secret** n'est affiché qu'une fois.
3. Dans ChatGPT : **Ajouter un serveur MCP personnalisé**, connexion « URL du serveur », authentification
   **OAuth**. Copie l'URL du serveur (`https://ton-domaine/mcp`), l'ID client, le secret, la méthode
   `client_secret_basic` ; les portées peuvent rester vides. ChatGPT trouve seul les adresses
   d'autorisation et de jeton (`/.well-known/oauth-authorization-server`), affichées aussi au besoin.
4. À la création, ChatGPT ouvre une page PersonaVault **« Autoriser l'accès »** (connexion demandée si
   besoin) : clique sur **Autoriser**. ChatGPT reçoit un jeton d'accès (1 h) qu'il renouvelle seul
   (jeton de renouvellement valable 90 jours, remplacé à chaque usage).

Les URL de rappel `https://chatgpt.com/connector/oauth/…` sont acceptées d'office ; pour un autre
client OAuth, colle la sienne dans « URL de rappel ». **Jeton simple** (replié) : pour un client qui
accepte un jeton fixe (`https://ton-domaine/mcp/<jeton>` ou en-tête `Authorization: Bearer <jeton>`).
Derrière un proxy HTTPS, active `trust_proxy` ou indique `'public_url' => 'https://ton-domaine'` dans
`config.local.php` : les adresses annoncées à ChatGPT doivent être en `https://`.

**À savoir**

- **Confidentialité** : ce que l'assistant lit (fiches, discussions) part chez son fournisseur
  (OpenAI pour ChatGPT). Désactive le connecteur quand tu ne t'en sers pas.
- **Secrets** : secret du client OAuth, jetons et codes ne sont enregistrés qu'en empreinte.
  « Révoquer les connexions » coupe l'accès de ChatGPT (il redemandera l'autorisation) ; « Nouveau
  secret » révoque aussi. Le jeton simple placé dans l'adresse peut apparaître dans les journaux du
  serveur ou du proxy : garde-les privés.
- **Durée** : `send_user_message` et `generate_persona_reply` attendent la réponse complète du
  persona. Avec un modèle local lent, l'assistant peut abandonner avant la fin : la réponse est
  quand même enregistrée, `get_conversation` la retrouve.
- **Portrait** : PersonaVault télécharge lui-même l'image ; elle doit être accessible sans connexion
  et en ligne. Une image **générée par ChatGPT** reste dans son espace de travail (`/mnt/data/…`), sans
  adresse publique : télécharge-la et importe-la dans la fiche (Modifier › Portrait). Jamais d'adresse
  du réseau local (adresse vérifiée à chaque redirection).
- Pas de suppression par le connecteur. Si une réponse est en cours dans l'app, les outils qui
  écrivent dans cette discussion demandent de réessayer.
- Transport : `POST` JSON-RPC, réponses JSON, sans flux ni session (`src/mcp.php`). OAuth 2.1 avec
  PKCE S256 et découverte RFC 9728 / RFC 8414 (`src/mcp_oauth.php`).

### Relances spontanées (tâche planifiée)

Les messages spontanés sont envoyés par un script à lancer régulièrement, par exemple toutes les
5 minutes (elle envoie aussi les petites attentions, quelques minutes après une réponse) :

```cron
*/5 * * * * cd /chemin/vers/personavault && php bin/followup.php >> storage/followup.log 2>&1
```

`php bin/followup.php --dry` montre ce qui serait envoyé sans rien enregistrer.

Chaque passage laisse une trace : Réglages › Relances spontanées affiche le dernier passage et son
résultat (ou « jamais lancée », avec la ligne à copier), et une conversation prévient quand les
relances ne peuvent pas partir (désactivées partout, ou tâche jamais lancée). Deux passages ne se
chevauchent pas (verrou `storage/followup.lock`).

Les relances utilisent **un seul modèle**, sans rien décharger ni charger : celui déjà chargé dans
LM Studio s'il y en a un, sinon le modèle de base des Réglages (le modèle propre à un persona ou à
une conversation est ignoré ici).

La même tâche planifiée libère aussi la mémoire de LM Studio après une période sans activité
(Réglages › Chat, de 30 min à 8 h, « Illimité » par défaut) : sans réponse ni chargement de modèle
pendant cette durée, tous les modèles sont déchargés. Les relances ne comptent pas comme activité.

---

## Configuration

`config.php` contient les valeurs par défaut ; `config.local.php` (non versionné) les surcharge :

```php
return [
    'password_hash' => '...',
    'db'            => __DIR__ . '/storage/personavault.sqlite',
    'uploads'       => __DIR__ . '/storage/uploads',
    'max_upload'    => 15 * 1024 * 1024,
];
```

La clé API du fournisseur distant est stockée en base, dans la table `settings`.

Recherche d'informations : l'adresse SearXNG et les cases Wikipédia / météo se règlent dans
l'interface (table `settings` : `web_enabled`, `web_searxng_url`, `web_wikipedia`, `web_weather`).
Dans `config.local.php`, seulement si besoin :

```php
    'chat_web_search_key'   => '...',                     // Brave Search, si pas de SearXNG
    'chat_web_lmstudio_mcp' => ['id' => 'mcp/…', 'tool' => '…'], // outil de recherche LM Studio
    'assist_lookup_url'     => 'https://{lang}.wikipedia.org/w/api.php', // '' coupe Wikipédia
    'web_weather_geo_url'   => 'https://geocoding-api.open-meteo.com/v1/search',
    'web_weather_url'       => 'https://api.open-meteo.com/v1/forecast',
```

---

## Données

| Table | Contenu |
|---|---|
| `personas` | nom, accroche, description, portrait, tags, attributs, favori, archivé |
| `photos` | galerie par personnage (`storage/uploads/<base>.webp` + `.thumb.webp`) |
| `prompts` | titre, type, contenu |
| `conversations` / `messages` | discussions, bulles, images envoyées ; lignes d'information (`memory`, `notice`, `web` pour une recherche), jamais renvoyées au modèle |
| `user_memories` | souvenirs persistants (+ index FTS5) |
| `login_attempts` | échecs de connexion récents (limitation) |

Le schéma est versionné (`PRAGMA user_version`) : les migrations s'appliquent seules au premier
accès, une seule fois, dans une transaction.

---

## Structure

```
personavault/
├── config.php              # réglages par défaut
├── config.local.example.php
├── public/
│   ├── index.php           # fichiers statiques, démarrage, liste des routes
│   └── assets/             # app.css, app.js, favicon
├── src/
│   ├── routes/             # une route ou un domaine par fichier, inclus par index.php
│   │   ├── auth.php, media.php, chat.php, library.php, settings.php, memories.php…
│   │   ├── conversation.php    # /chat/{id} → conversation/{stream,model,memory,manage,export,messages}.php
│   │   └── persona.php         # /p/{slug} → persona/{ai,edit,media,show}.php
│   │   ├── conversation.php    # /chat/{id} → conversation/{stream,model,memory,manage,messages}.php
│   │   └── persona.php         # /p/{slug} → persona/{ai,edit,media,cards,show}.php
│   ├── bootstrap.php       # session, PDO, schéma, uploads, helpers
│   ├── i18n.php            # traductions : t(), langue, pluriels
│   ├── llm.php             # client OpenAI-compatible (streaming inclus)
│   ├── chat.php            # moteur de discussion, mémoire, bulles
│   ├── chat_turn.php       # un tour de discussion (réponse du persona), pour la page et le connecteur MCP
│   ├── chat_web.php        # recherche d'informations : SearXNG, Brave, LM Studio, Wikipédia, météo
│   ├── mcp.php             # connecteur MCP : protocole et outils (ChatGPT, Claude…)
│   ├── mcp_oauth.php       # OAuth du connecteur : autorisation, jetons, découverte
│   ├── psy.php             # empreinte psychologique : personnalité attendue / observée, radar
│   ├── memory_guard.php    # MemoryGuard : preuve des souvenirs, fiabilité, garde avant réponse
│   ├── settings_health.php # bilan des réglages : état de chaque service, lien vers le réglage
│   ├── facts.php           # souvenirs + recherche FTS5
│   ├── prompts.php         # prompts internes éditables
│   ├── backup.php          # export / import ZIP
│   └── cards.php           # fiches : Character Card JSON / PNG, import de fiches
├── views/                  # gabarits PHP
├── bin/                    # outils CLI (aperçu de prompt, relance, nettoyage, selftest)
├── lang/                   # textes de l'interface : lang/fr/ (référence), lang/en/, lang/es/
├── tests/e2e/              # parcours de toutes les routes (faux modèle, données de test)
├── .github/workflows/      # CI : php -l, bin/selftest.php, tests/e2e/run.sh
└── storage/                # base + images (non versionné)
```

---

## Langues de l'interface

Les textes de l'interface sont dans `lang/`, **un dossier par langue** (`lang/fr/` = référence,
`lang/en/`, `lang/es/`) et un fichier par domaine (`common.php`, `chat.php`, `settings.php`…) :

```php
// lang/fr/common.php
return [
    '_name'          => 'Français',                       // nom affiché dans les réglages
    'nav.library'    => 'Bibliothèque',
    'login.blocked'  => 'Trop de tentatives. Réessaie dans {n} min.',
    'count.photos'   => ['one' => '{n} photo', 'other' => '{n} photos'],   // pluriel
    'js.modal.close' => 'Fermer',                         // « js.* » : aussi pour le JavaScript
];
```

- PHP : `<?= e(t('nav.library')) ?>`, `t('login.blocked', 3)`, `t('clé', ['name' => $x])` ;
  `t_html()` pour insérer un fragment HTML ; une clé qui finit par `_html` contient du HTML de confiance
  et s'affiche sans `e()`.
- JavaScript : `tr("modal.close")` (clés `js.*`, fournies par la page).
- Langue : Réglages › Apparence (« Automatique » = langue du navigateur, sinon français).
  Une clé absente dans une langue retombe sur le français.
- **Ajouter une langue** : copier le dossier `lang/en/` en `lang/xx/`, traduire, puis `php bin/i18n-check.php`
  (clés manquantes ou en double, paramètres `{…}` oubliés, pluriels, HTML hors des clés `_html`, clés
  utilisées mais inconnues ; lancé par la CI).
- Le dossier `lang/` doit être déployé avec le reste.
- Toute l'interface est traduite en **français, anglais et espagnol** (≈ 720 textes) : pages, JavaScript,
  messages du serveur, dates (`fr_date()`), nombres (`fmt_number()` : « 12 345 » / « 12,345 »).
- Restent en français, volontairement : les consignes envoyées aux modèles (Réglages › Prompts), et les
  notices déjà enregistrées dans une conversation (écrites dans la langue du moment).
- La détection de « retiens que… », « tu te souviens… » fonctionne dans les trois langues, quelle que soit
  la langue de l'interface (« remember that… », « recuerda que… »).
- Détail d'écriture : PHP supprime le saut de ligne qui suit `?>`. Un texte traduit seul en fin de ligne
  s'écrit donc `<?= e(t('…')), "\n" ?>` pour garder un rendu identique.

---

## Tests

Deux niveaux, lancés aussi par la CI à chaque envoi sur GitHub :

```bash
php bin/selftest.php        # fonctions internes : migrations, images, sauvegarde, fiches, mémoire, sécurité
bash tests/e2e/run.sh       # l'app réelle : toutes les routes, avec un faux modèle (Node 18+)
```

`tests/e2e/run.sh` copie l'app dans un dossier temporaire avec des données de test
(`tests/e2e/seed.php`) et un faux modèle déterministe (`tests/e2e/fake-llm.mjs`) : la vraie base
n'est jamais touchée. Il vérifie les statuts de ~60 requêtes (`tests/e2e/expected.txt`), quelques
contenus clés (recherche, compression, souvenirs, flux de réponse) et l'absence d'avertissement PHP.
Le faux serveur simule aussi Brave, SearXNG, Wikipédia et Open-Meteo : aucun appel réseau réel
pendant les tests.

Avant / après un refactoring, pour vérifier que **rien** ne change (contenus compris) :

```bash
bash tests/e2e/run.sh --record /tmp/avant.txt   # avant la modification
bash tests/e2e/run.sh --compare /tmp/avant.txt  # après
```

Après un changement voulu de statut ou de route : `bash tests/e2e/run.sh --update-expected`.

---

## Sécurité

- Accès protégé par **un seul mot de passe** (hash `PASSWORD_DEFAULT`, dans `config.local.php`).
- **Tentatives de connexion limitées** et comptées en base (table `login_attempts`) : 5 échecs par IP
  et 30 échecs toutes IP confondues par quart d'heure (`login_max_try`, `login_global_max`,
  `login_window`). Effacer ses cookies ne remet pas le compteur à zéro. Revers du seuil global :
  quelqu'un qui martèle la page de connexion peut te bloquer toi aussi pendant 15 minutes.
- Jeton CSRF sur tous les formulaires et appels AJAX (un jeton vide est toujours refusé), session
  régénérée à la connexion, cookie `HttpOnly` + `SameSite=Lax`.
- En-têtes `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: same-origin`.
- Images ré-encodées en WebP (métadonnées supprimées), 40 Mpx max, stockées hors de `public/` et
  servies uniquement après connexion. Import ZIP : rien n'est extrait sur le disque, nombre et taille
  des entrées bornés (`zip_max_entries`, `zip_max_entry_size`, `zip_max_total`).
- La clé API du fournisseur distant est stockée **en clair** dans la base (`storage/`, créé en 0700,
  base en 0600) : protège l'accès au serveur et aux sauvegardes du dossier `storage/`. Le bouton
  « Tester » n'envoie la clé enregistrée qu'à l'adresse enregistrée.
- Les erreurs techniques sont écrites dans le journal PHP (`error_log`) ; le navigateur ne reçoit
  qu'un message générique.
- **Connecteur MCP** désactivé par défaut. Une fois activé, `/mcp` ne demande ni mot de passe ni
  session, seulement un jeton : jeton d'accès OAuth (obtenu après ton accord sur la page « Autoriser
  l'accès », connexion exigée) ou jeton simple. Jetons de 192 bits, codes à usage unique (10 min) avec
  PKCE, URL de rappel limitées à ChatGPT ou à celles enregistrées, tout comparé par empreinte.
  Désactiver le connecteur coupe tout accès.

L'app est pensée pour un usage personnel. Si tu l'exposes sur Internet, place-la **obligatoirement
derrière HTTPS** (reverse proxy, voir « Production ») — sinon le mot de passe et le cookie de session
circulent en clair.
