# Atelier personnel

Application personnelle sous Docker, avec une interface React dans `frontend/` et un backend Symfony 8.2.1 sous PHP 8.4 dans `backend/`. Le Master coordonne des projets, des séances et des assistants nommés. Le navigateur, le cron, Telegram et les clients MCP accèdent aux mêmes données.

## Premier lancement

Depuis ce dossier, Docker Compose démarre PostgreSQL et SearXNG, applique les migrations Doctrine et lance l’interface, le worker et le cron.

```sh
docker compose up -d --build
```

Crée un compte web depuis le terminal. La commande te demande de saisir puis de confirmer un mot de passe d’au moins 15 caractères, avec une saisie masquée.

```sh
docker compose exec backend php bin/console atelier:user:create guillaume
```

Ouvre l’[atelier local](http://127.0.0.1:8080) et connecte-toi. Chaque compte accède au même atelier. Tu peux te déconnecter depuis l’en-tête de l’interface.

Le simulateur local et le plafond initial de **0 USD** permettent de découvrir l’application sans clé API. Envoie un message dans **Aujourd’hui**. Il apparaît dans le salon Général, le worker consulte l’agenda avec un outil et la réponse arrive dans ce même salon. Le simulateur sait effectuer cette démonstration et terminer un réveil silencieusement. Pour discuter librement et confier des missions autonomes au Master, configure un modèle distant.

L’interface synchronise les données toutes les trois secondes quand l’onglet est visible. Le code React se trouve dans `frontend/src/`, avec les pages dans `pages/` et les composants d’interface dans `components/`. Docker compile le JavaScript et les styles avec esbuild et npm. Pour appliquer une modification du frontend, reconstruis le service web avec `docker compose up -d --build --no-deps backend`.

- **Projets** donne accès aux 365 leçons du parcours électronique, à leurs activités et consignes d’origine. Tu peux créer un projet libre ou consigner plusieurs séances sur la même leçon. Les dates pédagogiques du fichier source ne créent aucun rendez-vous dans ton agenda.
- **Tâches** regroupe les actions ponctuelles à faire et celles que tu as terminées. Une tâche peut avoir une échéance et être rattachée à un projet. Depuis la fiche d’un projet, tu peux créer une tâche déjà rattachée. Le Master dispose des outils `list_tasks`, `save_task` et `delete_task`.
- **Révision** propose deux onglets. **Révision algorithmique** affiche les cartes nouvelles et celles dont le rappel estimé par FSRS‑7 passe sous 80 %. **Révision IA** montre la sélection du Master et des assistants pour la journée, avec la raison de chaque choix. Les deux onglets partagent les mêmes notes et échéances. Une carte déjà sélectionnée par l’IA est marquée révisée dès que tu l’évalues dans l’un des deux onglets.
  Avant une **Révision algorithmique**, tu peux cocher plusieurs projets et plusieurs tags. Une carte doit correspondre à un projet choisi et à au moins un tag choisi. Laisse un filtre vide pour tout inclure sur ce critère. **Révision IA** suit la sélection du jour faite par l’IA.
  **Réviser** lance une session avec une carte à la fois. Les questions et les réponses affichent le Markdown et les diagrammes Mermaid. **Commenter** ouvre un fil sous la carte avec l’assistant auquel elle est attribuée. Le Master prend le relais si cet assistant a été supprimé ou si l’attribution est inconnue. **Modifier** se trouve dans **Cartes et résultats**. Si la carte est supprimée, son fil reste accessible dans **Discussions des cartes supprimées**.
  Dans **Cartes et résultats**, **Créer une chaîne** permet de choisir des cartes existantes et de les ordonner. En session, le fil vertical monte à chaque étape. Chaque carte garde ses quatre notes possibles et la chaîne reçoit la plus basse comme unique note FSRS‑7. Les notes sont enregistrées à la fin de la chaîne. Un filtre qui correspond à une carte inclut toute sa chaîne.
- **Agenda** affiche les créneaux dans une grille du lundi au dimanche. Clique sur un horaire à venir pour créer un créneau, ou sur un créneau existant pour le modifier ou le supprimer. Pour une récurrence, choisis **Cette occurrence** ou **Cette occurrence et les suivantes**. Les nouveaux créneaux durent 30 minutes par défaut. Les créneaux passés sont consultables en lecture seule.
- **Assistants** permet de nommer chaque IA, de préciser son rôle et de changer son fournisseur et son modèle. Dans **Réglages**, choisis le modèle à attribuer aux nouveaux assistants et les préférences persistantes.
- **Salons** regroupe tes conversations avec les tuteurs et le Master. Chaque assistant reçoit les messages les plus récents de l’ensemble de ses salons actifs, dans la limite de la fenêtre de son modèle. Il peut remonter plus loin dans chaque salon avec `get_room_history`. Chaque salon affiche le pourcentage de contexte restant après réservation de la sortie, estimé avant le premier appel puis actualisé à partir du dernier appel. Les documents de mission rattachés à un projet restent consultables depuis sa fiche.
- **Activité** affiche l’état des missions déléguées par le Master et permet de parcourir le journal par pages, de filtrer par type et par assistant et de rechercher un texte. Ouvre un événement pour lire son message complet, notamment en cas d’erreur. Le même écran présente les tokens, la dépense estimée, les appels en cours et le contexte du Master.
- **Statistiques** compare les réveils automatiques, les messages utilisateur et les missions sur la période choisie, en tokens ou en dollars US. Le camembert montre la part de chaque déclencheur dans la consommation connue. La comparaison par assistant peut être filtrée par déclencheur direct. Les valeurs inconnues sont signalées dans les totaux.

Le bouton **Supprimer** masque le projet, le salon ou l’assistant sélectionné et conserve ses données. La suppression d’un projet ou d’un assistant masque également les salons qui lui sont rattachés. Le Master et son salon Général sont protégés.

**Par décision**, chaque tour est compté une seule fois. Les réponses directes dans un salon ou sur Telegram ont leurs propres lignes. Un tour qui demande plusieurs outils figure dans **Plusieurs décisions au même tour**. **Réveils sans action** totalise tous les tours des réveils qui se terminent sans publication, modification ou délégation demandée, consultations comprises.

**Décisions dans le temps** compte les tours par catégorie entre les dates choisies, dans le fuseau de l’atelier. L’unité peut être automatique ou aller de la minute au mois. Les cases à cocher sélectionnent les courbes et l’axe vertical s’ajuste à leur maximum. Le survol du graphique ou les flèches du clavier donnent le détail d’un intervalle.

Dans **Activité**, sélectionne le type **Appel IA** et ouvre une ligne pour voir les tokens d’entrée et de sortie et le coût de l’appel. L’Atelier estime le montant à partir des compteurs retournés par le fournisseur et des tarifs configurés. **Décisions (JSON)** affiche les actions identifiées et leurs arguments disponibles. Déplie **Prompt et réponse** pour lire le prompt, la requête complète et la réponse intégrale du fournisseur. Le détail reste consultable si le fournisseur renvoie une erreur. Les appels anciens affichent les décisions que les traces permettent de reconstituer.

Un identifiant **Appel IA** correspond à un tour du modèle. Par exemple, quand le Master consulte l’agenda, le premier tour demande l’outil et le suivant reçoit les créneaux et rédige la réponse. **Voir toute l’exécution** retrouve le déclencheur et l’ensemble des tours associés au même message, réveil ou travail délégué. Ouvre un appel d’outil pour consulter son rôle, ses arguments et son résultat ou son erreur. L’événement de fin totalise les tokens et le coût de l’exécution. Il indique quand des compteurs ou des montants manquent.

## Configurer les connexions et les modèles

1. Ouvre **Réglages → Connexions et modèles → Ajouter une connexion**. Choisis OpenAI, Anthropic ou Mistral, donne un nom à la connexion et saisis sa clé API. Tu peux créer plusieurs connexions pour le même fournisseur et remplacer la clé de chacune depuis **Modifier la connexion**.
2. Clique sur **Importer les modèles** et sélectionne un modèle. Complète sa fenêtre de contexte, sa limite de sortie et ses tarifs en USD par million de tokens. Coche la compatibilité avec les appels d’outils et active le modèle pour le rendre disponible dans l’atelier.
3. Configure le modèle du Master dans **Assistants → Master → Configurer**, puis le budget partagé dans **Réglages**. Si tu as configuré un même modèle sur deux connexions, tu peux choisir celle à utiliser.

Le Master peut consulter les modèles actifs avec `list_models` et lancer une mission ponctuelle avec `delegate_task(model_id, prompt, model_reason)`. Il justifie le choix du modèle dans `model_reason`. Le modèle sélectionné reçoit la mission et rend son résultat au Master. **Activité** affiche l’état de la mission et la justification.

Lors d’une mise à jour, le service `migrate` reprend les clés et les modèles de l’ancien `.env` dans des connexions nommées **Connexion historique**. Il conserve les identifiants des modèles déjà utilisés et les réglages enregistrés en base. Après avoir vérifié ces connexions, tu peux retirer les anciennes variables `MODEL_CATALOG`, `OPENAI_API_KEY`, `ANTHROPIC_API_KEY` et `MISTRAL_API_KEY` du fichier `.env`.

Les limites, la prise en charge des appels d’outils et les tarifs dépendent du modèle et du fournisseur. [OpenAI](https://developers.openai.com/api/docs/models) · [Anthropic](https://platform.claude.com/docs/en/about-claude/models/overview) · [Mistral](https://docs.mistral.ai/models)

## Budget et réveils

Le service cron programme un réveil par tranche de cinq minutes. Le worker traite également les messages web, les réponses Telegram et les retours des assistants. Un réveil peut se terminer au premier appel sans publication. Le Master a accès au solde et peut consulter `get_usage`.

Dans un salon web, le Master et les tuteurs reçoivent dans `tool_cache` leurs dernières consultations de statut retrouvées dans le journal, comme l’agenda, les tâches ou la sélection de révision. Le Master reçoit aussi ce cache à ses réveils. Chaque entrée indique les arguments, la date et l’heure du dernier appel réussi, son résultat s’il tient dans le contexte et si la consultation donnerait un résultat différent aujourd’hui. L’assistant peut réutiliser un résultat inchangé d’un échange précédent et demander une nouvelle lecture quand elle est utile.

Le worker Symfony Messenger consomme la file `atelier` stockée dans `state.json`. Un traitement en échec est consigné dans **Activité** et le worker passe au suivant. Une exécution interrompue reste consultable dans le journal. Docker relance le conteneur si le processus s’arrête.

Avant chaque appel distant, le backend réserve un montant en microdollars entiers sur le budget commun. Avec ce premier calcul conservateur, la réservation d’entrée utilise **la fenêtre complète déclarée**. La sortie utilise `max_output`. Un appel court peut donc être bloqué si ce montant dépasse le solde. L’Atelier calcule le coût estimé à partir des compteurs d’entrée et de sortie retournés par l’API. Les éventuelles remises de cache ne sont pas déduites.

La réservation est libérée automatiquement à la fin de l’appel ou lors de la reprise du worker après une interruption. Si le coût est inconnu, le journal le signale et le solde disponible reflète les coûts connus et les appels encore en cours. Les totaux sont attribués au modèle utilisé lors de l’appel. La jauge de contexte concerne la requête préparée et sa marge pour la réponse.

## Connexions facultatives

**Accès via un reverse proxy.** Configure le proxy pour transmettre les requêtes vers le backend en conservant le nom d’hôte. Passe au service `backend` les variables `ATELIER_WEB_HOST`, avec le nom DNS public de l’atelier, et `ATELIER_TRUSTED_PROXY`, avec l’adresse IP du proxy vue par le backend. Symfony utilise cette adresse pour reconnaître le HTTPS et l’IP du client transmis par le proxy.

**Client MCP externe.** Tu peux laisser `MCP_TOKEN=` vide pour utiliser l’interface web avec ton compte et le Master lancé par le cron. Quand le modèle demande à consulter l’agenda, par exemple, l’application PHP exécute l’outil et lui renvoie le résultat. Pour appeler un modèle distant, elle utilise la clé API de son fournisseur.

Si tu relies un autre programme à l’atelier via `http://127.0.0.1:8080/mcp`, ce programme est un *client MCP*. Pour lui donner les droits du Master, tu peux choisir un jeton secret, le mettre dans `MCP_TOKEN` et renseigner la même valeur dans le client. À chaque requête, le client envoie le mot `Bearer` suivi d’un espace et du jeton dans l’en-tête HTTP `Authorization`. Avec la valeur fictive du fichier ci-dessus, cela donne l’en-tête suivant.

```http
Authorization: Bearer jeton-prive-EXEMPLE-a-remplacer
```

Le Master peut choisir une durée entière en minutes avec `duration_minutes` dans `set_slot`, puis la modifier avec `edit_slot`. `delete_slot` supprime un créneau à venir. Les deux outils prennent les champs `id` et `original` de `get_schedule` et le périmètre `occurrence` ou `following`. `get_schedule` renvoie également la durée et l’heure de fin des créneaux renseignés, ainsi que l’identifiant du projet associé.

Avec les droits du Master, `delete_project`, `delete_room` et `delete_agent` prennent un `id` et renvoient sa date de suppression dans `deleted_at`. Les outils `list_deleted_projects`, `list_deleted_rooms` et `list_deleted_agents` renvoient les identifiants, les titres ou noms, et les dates de suppression au format ISO 8601. La clé MCP d’un assistant secondaire cesse de fonctionner dès sa suppression.

Tu peux aussi générer une clé dans **Assistants → Clé MCP** pour donner au client les droits de l’agent choisi. Régénérer cette clé remplace la précédente pour cet agent. Le serveur propose `initialize`, `ping`, `tools/list` et `tools/call` en JSON-RPC sur HTTP sans état. Il négocie notamment la révision `2025-11-25`. [Transport MCP](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports)

**Recherche Web.** Le Master, les assistants et les missions déléguées peuvent utiliser `search_web` avec un modèle compatible avec les appels d’outils. Les clients MCP authentifiés retrouvent cet outil dans `tools/list` sur `/mcp`. Passe une `query` et, facultativement, un code `language` comme `fr` ou `en`. La réponse contient jusqu’à cinq titres, liens et extraits. Le champ `partial` indique qu’au moins un moteur de recherche n’a pas répondu normalement. SearXNG transmet les mots-clés aux moteurs de recherche et reste accessible sur le réseau Docker de l’Atelier. [API SearXNG](https://docs.searxng.org/dev/search_api.html)

Compose utilise `http://searxng:8080` par défaut. Tu peux définir `SEARXNG_URL` avec l’adresse d’une autre instance dont le format `json` est activé, ou avec une valeur vide pour désactiver l’outil.

Le Master et les assistants peuvent créer, modifier et supprimer des cartes avec `create_flashcard`, `update_flashcard` et `delete_flashcard`. Chaque carte a une question, une réponse, des tags et un projet facultatif. Passe `project: null` à `update_flashcard` pour détacher une carte de son projet. Pour la transmettre à un autre assistant, renseigne `agent` avec son identifiant dans `get_context`. Les prochains commentaires lui seront adressés.

`save_flashcard_chain` prend `card_ids` dans l’ordre souhaité et un `id` facultatif pour modifier une chaîne. `delete_flashcard_chain` dissout la chaîne et rend ses cartes indépendantes avec leurs résultats individuels. `add_flashcard_to_today` cible la chaîne entière quand il reçoit l’identifiant d’une carte chaînée.

`get_flashcard_stats` donne les résultats et les échéances. Avec un identifiant de carte, il donne aussi les notes récentes, les intervalles possibles et les oublis observés depuis l’activation de FSRS‑7. Le paramètre `date` permet d’estimer le rappel en fin de journée à une date donnée. `list_at_risk_flashcards` liste les cartes dont le rappel estimé est ou passera sous 80 % avant minuit. Les probabilités de rappel sont des nombres compris entre 0 et 1.

`add_flashcard_to_today` ajoute une carte à **Révision IA** avec une raison. `list_ai_reviews_today` liste les cartes retenues pour la journée dans le fuseau de l’atelier, y compris celles déjà évaluées. Les cartes déjà révisées avant l’adoption de FSRS‑7 gardent leur échéance initiale. FSRS‑7 initialise leur état à la prochaine note.

Un tuteur écrit au Master avec `message_master(room_id, text)` en indiquant l’un de ses salons. Le Master répond avec `message_tutor(room_id, text)`. Les deux retrouvent le fil privé avec `get_tutor_thread(room_id)`, y compris via un client MCP. Les agents chargés d’une mission utilisent `message_agent(mission_id, text)` pour échanger avec le Master pendant leur mission. Le journal d’activité indique le salon lié aux échanges entre tuteurs et Master.

**Telegram**

1. Renseigne `TELEGRAM_BOT_TOKEN` dans ton `.env` et lance `docker compose up -d`.
2. Ouvre la discussion privée avec ton bot dans Telegram, appuie sur **Démarrer** et envoie `/id`. Le worker te répond avec l’identifiant numérique de cette conversation. Cette commande fonctionne dès que le jeton du bot est configuré, sans appel au modèle.
3. Copie ce nombre dans `TELEGRAM_CHAT_ID` et relance `docker compose up -d` pour appliquer la configuration. Le Master peut alors recevoir tes messages et utiliser `send_message` pour t’écrire dans Telegram.

Les messages reçus sur Telegram et les réponses du Master forment une conversation distincte des salons web. Dans l’atelier, la page **Telegram** permet de relire cet échange et de suivre les envois en lecture seule. `send_message` met le texte en attente pour Telegram. **Activité** indique ensuite si Telegram a accepté l’envoi ou si le worker a rencontré une erreur. Pour publier dans un salon web, le Master dispose de `post_to_room`. Les deux outils acceptent aussi l’identifiant d’un créneau et l’heure de son occurrence pour reconnaître une proposition déjà faite. [Telegram Bot API](https://core.telegram.org/bots/api#sendmessage)

Quand il répond sur Telegram, le Master reçoit les messages les plus récents qui tiennent dans la fenêtre de son modèle. Il peut remonter dans cette conversation avec `get_telegram_history`.

Le nom `@…` de ton bot est public. Une fois `TELEGRAM_CHAT_ID` configuré, le worker traite uniquement les messages de cette conversation privée et ignore les groupes ainsi que les autres comptes, même pour `/id`. Pendant la configuration, `/id` renvoie à chaque demandeur son propre numéro de conversation. Cette commande locale ne sollicite jamais le Master. [Fonctionnement des bots Telegram](https://core.telegram.org/bots#how-are-bots-different-from-users)

## Stockage et vérifications

PostgreSQL stocke les comptes web, le catalogue des modèles et les clés API chiffrées dans le volume `atelier-personnel_atelier-users`. Le serveur web et le worker accèdent à la base sur un réseau Docker interne. Tu peux définir `ATELIER_DB_PASSWORD` dans `.env` avant la première initialisation du volume. Ce paramètre concerne PostgreSQL. Le mot de passe du compte web est choisi dans la commande de création du compte.

Les migrations versionnées se trouvent dans `backend/migrations/`. Doctrine Migrations utilise DBAL pour gérer le schéma PostgreSQL. Au démarrage, le service `migrate` applique les versions en attente avant que le service web se lance. Pour afficher l’état des migrations, utilise `docker compose run --rm migrate php vendor/bin/doctrine-migrations status`.

Les services partagent le volume Docker `atelier-personnel_atelier-data`. Les écritures dans `state.json` sont protégées par un verrou et un remplacement atomique. Le fichier réunit les entités métier, l’historique des événements, la file de travail et les réservations. Les requêtes et réponses des modèles sont conservées dans `model-traces/` sur ce même volume et chargées à l’ouverture du détail. Le programme électronique source est lu à la demande. Par défaut, l’interface est accessible en boucle locale.

Le noyau, les contrôleurs HTTP et les commandes Symfony sont dans `backend/src/Infrastructure/Symfony/`. Le conteneur assemble les services et relie les ports à leurs adaptateurs dans `backend/config/services.php`. Les couches `Application` et `Port` restent indépendantes de Symfony. Docker Compose utilise le mode `dev` par défaut. Définis `APP_ENV=prod` dans le fichier `.env` pour activer le mode production.

Le secret d’application sert aussi à chiffrer les clés des fournisseurs. Conserve le secret généré dans le volume de données ou la valeur de `APP_SECRET` avec la sauvegarde, selon ta configuration.

```sh
docker compose run --rm backend php bin/console atelier:verify
docker compose ps
docker compose logs -f worker cron
```

Les tests Pest se trouvent dans `backend/tests/Unit/` et `backend/tests/Feature/`. La commande de vérification utilise des données temporaires, des modèles simulés et un serveur HTTP éphémère. Les tests HTTP utilisent des schémas PostgreSQL temporaires. La suite couvre notamment la connexion web, une mission déléguée, le budget partagé, les échanges MCP et le trajet d’un message du navigateur au worker.

Pour exécuter directement la suite Pest dans Docker, utiliser `docker compose run --rm backend composer test:ci`.

Pour arrêter l’application en conservant les données, utiliser `docker compose down`.
