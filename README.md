# Atelier personnel

Application personnelle sous Docker, avec une interface React dans `frontend/` et un backend Symfony 8.2.1 sous PHP 8.4 dans `backend/`. Le Master coordonne des projets, des séances et des assistants nommés. Le navigateur, le cron, Telegram et les clients MCP accèdent aux mêmes données.

## Premier lancement

Depuis ce dossier, Docker Compose démarre PostgreSQL, applique les migrations Doctrine et lance l’interface, le worker et le cron.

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
- **Agenda** affiche les créneaux dans une grille du lundi au dimanche. Clique sur un horaire à venir pour créer un créneau, ou sur un créneau existant pour le modifier ou le supprimer. Pour une récurrence, choisis **Cette occurrence** ou **Cette occurrence et les suivantes**. Les nouveaux créneaux durent 30 minutes par défaut. Les créneaux passés sont consultables en lecture seule.
- **Assistants** permet de nommer chaque IA, de préciser son rôle et de changer son fournisseur et son modèle. Dans **Réglages**, choisis le modèle à attribuer aux nouveaux assistants et les préférences persistantes.
- **Salons** regroupe tes conversations avec les assistants. Une mission a son propre salon. Les agents disposent aussi d’un fil interne et peuvent conserver un document détaillé avec ses sources. Le Master reçoit le bilan et une référence. Les documents rattachés à un projet sont consultables depuis sa fiche.
- **Activité** permet de parcourir tout le journal par pages, de filtrer par type et par assistant et de rechercher un texte. Ouvre un événement pour lire son message complet, notamment en cas d’erreur. Le même écran présente les tokens, la dépense estimée, les réservations et le contexte du Master.
- **Statistiques** compare les réveils automatiques, les messages utilisateur et les missions sur la période choisie, en tokens ou en dollars US. Le camembert montre la part de chaque déclencheur dans la consommation connue. La comparaison par assistant peut être filtrée par déclencheur direct. Les valeurs inconnues sont signalées dans les totaux.

Le bouton **Supprimer** masque le projet, le salon ou l’assistant sélectionné et conserve ses données. La suppression d’un projet ou d’un assistant masque également les salons qui lui sont rattachés. Le Master et son salon Général sont protégés.

**Par décision**, chaque tour est compté une seule fois. Les réponses directes dans un salon ou sur Telegram ont leurs propres lignes. Un tour qui demande plusieurs outils figure dans **Plusieurs décisions au même tour**. **Réveils sans action** totalise tous les tours des réveils qui se terminent sans publication, modification ou délégation demandée, consultations comprises.

**Décisions dans le temps** compte les tours par catégorie entre les dates choisies, dans le fuseau de l’atelier. L’unité peut être automatique ou aller de la minute au mois. Les cases à cocher sélectionnent les courbes et l’axe vertical s’ajuste à leur maximum. Le survol du graphique ou les flèches du clavier donnent le détail d’un intervalle.

Dans **Activité**, sélectionne le type **Appel IA** et ouvre une ligne pour voir les tokens d’entrée et de sortie et le coût de l’appel. Le montant est estimé à partir des tarifs configurés ou confirmé après un rapprochement manuel. **Décisions (JSON)** affiche les actions identifiées et leurs arguments disponibles. Déplie **Prompt et réponse** pour lire le prompt, la requête complète et la réponse intégrale du fournisseur. Le détail reste consultable si le fournisseur renvoie une erreur. Les appels anciens affichent les décisions que les traces permettent de reconstituer.

Un identifiant **Appel IA** correspond à un tour du modèle. Par exemple, quand le Master consulte l’agenda, le premier tour demande l’outil et le suivant reçoit les créneaux et rédige la réponse. **Voir toute l’exécution** retrouve le déclencheur et l’ensemble des tours associés au même message, réveil ou travail délégué. Ouvre un appel d’outil pour consulter son rôle, ses arguments et son résultat ou son erreur. L’événement de fin totalise les tokens et le coût de l’exécution. Il indique quand des compteurs ou des montants manquent.

## Activer un fournisseur

Copier `.env.example` dans `.env`. Renseigner la clé correspondante et déclarer les modèles autorisés dans `MODEL_CATALOG`, sous forme d’un tableau JSON sur une seule ligne. Chaque entrée utilise les propriétés suivantes.

| Propriété | Valeur |
|---|---|
| `provider` | `openai`, `anthropic` ou `mistral` |
| `model` | Identifiant du modèle accessible avec ta clé |
| `context` | Taille réelle maximale de la fenêtre du modèle, en tokens |
| `max_output` | Limite de sortie à envoyer à l’API à chaque appel |
| `input_usd_per_million` | Tarif d’entrée en USD par million de tokens, sous forme de chaîne décimale |
| `output_usd_per_million` | Tarif de sortie en USD par million de tokens, dans le même format |

### Exemple de fichier `.env` rempli

Cet exemple configure l’atelier sur le port 8080, déclare un modèle par fournisseur et renseigne les accès MCP et Telegram. Les clés, les jetons et l’identifiant du chat sont fictifs. Remplace uniquement ceux des services que tu utilises et laisse les autres valeurs d’accès vides.

```dotenv
APP_PORT=8080
APP_TIMEZONE=Europe/Paris

OPENAI_API_KEY=sk-proj-EXEMPLE
ANTHROPIC_API_KEY=sk-ant-EXEMPLE
MISTRAL_API_KEY=cle-mistral-EXEMPLE
MODEL_CATALOG='[{"provider":"openai","model":"gpt-5.4-mini","context":400000,"max_output":2048,"input_usd_per_million":"0.75","output_usd_per_million":"4.50"},{"provider":"anthropic","model":"claude-haiku-4-5-20251001","context":200000,"max_output":2048,"input_usd_per_million":"1.00","output_usd_per_million":"5.00"},{"provider":"mistral","model":"mistral-small-2603","context":262144,"max_output":2048,"input_usd_per_million":"0.15","output_usd_per_million":"0.60"}]'

# Facultatif. Permet à un client MCP externe d’utiliser les outils du Master.
MCP_TOKEN=jeton-prive-EXEMPLE-a-remplacer

# Bot Telegram et conversation privée
TELEGRAM_BOT_TOKEN=123456789:EXEMPLE-a-remplacer
TELEGRAM_CHAT_ID=987654321
```

Dans `MODEL_CATALOG`, garde seulement les modèles que tu veux proposer aux assistants. L’exemple limite chaque réponse à 2 048 tokens. Avant d’activer les appels payants, vérifie les tarifs applicables à ton compte. [GPT-5.4 mini](https://developers.openai.com/api/docs/models/gpt-5.4-mini) · [Claude Haiku 4.5](https://platform.claude.com/docs/en/models/haiku-4-5/overview) · [Mistral Small 4](https://docs.mistral.ai/models/mistral-small-4-0-26-03)

Recréer les services avec `docker compose up -d` après toute modification de `.env`. Dans **Assistants → Master → Configurer**, sélectionner le modèle. Dans **Réglages**, fixer le montant et la période du budget partagé. OpenAI et Mistral utilisent l’API Responses et Anthropic utilise Messages. Les clés des fournisseurs sont lues côté serveur. Les outils de l’atelier s’exécutent localement. [OpenAI Responses](https://developers.openai.com/api/docs/guides/function-calling) · [Mistral Responses](https://docs.mistral.ai/inference/conversations/responses) · [Claude Messages](https://platform.claude.com/docs/en/api/messages/create)

## Budget et réveils

Le service cron programme un réveil par tranche de cinq minutes. Le worker traite également les messages web, les réponses Telegram et les retours des assistants. Un réveil peut se terminer au premier appel sans publication. Le Master a accès au solde et peut consulter `get_usage`.

Avant chaque appel distant, le backend réserve un montant en microdollars entiers sur le budget commun. Avec ce premier calcul conservateur, la réservation d’entrée utilise **la fenêtre complète déclarée**. La sortie utilise `max_output`. Un appel court peut donc être bloqué si ce montant dépasse le solde. Pour que le plafond local couvre les frais de ton compte, la fenêtre et les tarifs déclarés doivent couvrir le modèle et ses catégories facturables. Le rapprochement automatique utilise les compteurs d’entrée et de sortie retournés par l’API. Les éventuelles remises de cache ne sont pas déduites. Le tableau de bord présente un coût estimé.

Si le fournisseur laisse l’issue d’un appel incertaine, la réservation reste active. Après vérification dans le compte fournisseur, tu peux la rapprocher dans **Activité** en saisissant le montant confirmé. Les totaux sont attribués au modèle utilisé lors de l’appel. La jauge de contexte concerne la requête préparée et sa marge pour la réponse.

## Connexions facultatives

**Client MCP externe.** Tu peux laisser `MCP_TOKEN=` vide pour utiliser l’interface web avec ton compte et le Master lancé par le cron. Quand le modèle demande à consulter l’agenda, par exemple, l’application PHP exécute l’outil et lui renvoie le résultat. Pour appeler un modèle distant, elle utilise la clé API de son fournisseur.

Si tu relies un autre programme à l’atelier via `http://127.0.0.1:8080/mcp`, ce programme est un *client MCP*. Pour lui donner les droits du Master, tu peux choisir un jeton secret, le mettre dans `MCP_TOKEN` et renseigner la même valeur dans le client. À chaque requête, le client envoie le mot `Bearer` suivi d’un espace et du jeton dans l’en-tête HTTP `Authorization`. Avec la valeur fictive du fichier ci-dessus, cela donne l’en-tête suivant.

```http
Authorization: Bearer jeton-prive-EXEMPLE-a-remplacer
```

Le Master peut choisir une durée entière en minutes avec `duration_minutes` dans `set_slot`, puis la modifier avec `edit_slot`. `delete_slot` supprime un créneau à venir. Les deux outils prennent les champs `id` et `original` de `get_schedule` et le périmètre `occurrence` ou `following`. `get_schedule` renvoie également la durée et l’heure de fin des créneaux renseignés, ainsi que l’identifiant du projet associé.

Avec les droits du Master, `delete_project`, `delete_room` et `delete_agent` prennent un `id` et renvoient sa date de suppression dans `deleted_at`. Les outils `list_deleted_projects`, `list_deleted_rooms` et `list_deleted_agents` renvoient les identifiants, les titres ou noms, et les dates de suppression au format ISO 8601. La clé MCP d’un assistant secondaire cesse de fonctionner dès sa suppression.

Tu peux aussi générer une clé dans **Assistants → Clé MCP** pour donner au client les droits de l’agent choisi. Régénérer cette clé remplace la précédente pour cet agent. Le serveur propose `initialize`, `ping`, `tools/list` et `tools/call` en JSON-RPC sur HTTP sans état. Il négocie notamment la révision `2025-11-25`. [Transport MCP](https://modelcontextprotocol.io/specification/2025-11-25/basic/transports)

**Telegram**

1. Renseigne `TELEGRAM_BOT_TOKEN` dans ton `.env` et lance `docker compose up -d`.
2. Ouvre la discussion privée avec ton bot dans Telegram, appuie sur **Démarrer** et envoie `/id`. Le worker te répond avec l’identifiant numérique de cette conversation. Cette commande fonctionne dès que le jeton du bot est configuré, sans appel au modèle.
3. Copie ce nombre dans `TELEGRAM_CHAT_ID` et relance `docker compose up -d` pour appliquer la configuration. Le Master peut alors recevoir tes messages et utiliser `send_message` pour t’écrire dans Telegram.

Les messages reçus sur Telegram et les réponses du Master forment une conversation distincte des salons web. Dans l’atelier, la page **Telegram** permet de relire cet échange et de suivre les envois en lecture seule. `send_message` met le texte en attente pour Telegram. **Activité** indique ensuite si Telegram a accepté l’envoi ou si le worker a rencontré une erreur. Pour publier dans un salon web, le Master dispose de `post_to_room`. Les deux outils acceptent aussi l’identifiant d’un créneau et l’heure de son occurrence pour reconnaître une proposition déjà faite. [Telegram Bot API](https://core.telegram.org/bots/api#sendmessage)

Le nom `@…` de ton bot est public. Une fois `TELEGRAM_CHAT_ID` configuré, le worker traite uniquement les messages de cette conversation privée et ignore les groupes ainsi que les autres comptes, même pour `/id`. Pendant la configuration, `/id` renvoie à chaque demandeur son propre numéro de conversation. Cette commande locale ne sollicite jamais le Master. [Fonctionnement des bots Telegram](https://core.telegram.org/bots#how-are-bots-different-from-users)

## Stockage et vérifications

PostgreSQL stocke les comptes web et les hachages Argon2id dans le volume `atelier-personnel_atelier-users`. La base est accessible au backend sur un réseau Docker interne. Tu peux définir `ATELIER_DB_PASSWORD` dans `.env` avant la première initialisation du volume. Ce paramètre concerne PostgreSQL. Le mot de passe du compte web est choisi dans la commande de création du compte.

Les migrations versionnées se trouvent dans `backend/migrations/`. Doctrine Migrations utilise DBAL pour gérer le schéma PostgreSQL. Au démarrage, le service `migrate` applique les versions en attente avant que le service web se lance. Pour afficher l’état des migrations, utilise `docker compose run --rm migrate php vendor/bin/doctrine-migrations status`.

Les services partagent le volume Docker `atelier-personnel_atelier-data`. Les écritures dans `state.json` sont protégées par un verrou et un remplacement atomique. Le fichier réunit les entités métier, l’historique des événements, la file de travail et les réservations. Les requêtes et réponses des modèles sont conservées dans `model-traces/` sur ce même volume et chargées à l’ouverture du détail. Le programme électronique source est lu à la demande. L’interface est destinée à un usage personnel en boucle locale.

Le noyau, les contrôleurs HTTP et les commandes Symfony sont dans `backend/src/Infrastructure/Symfony/`. Le conteneur assemble les services et relie les ports à leurs adaptateurs dans `backend/config/services.php`. Les couches `Application` et `Port` restent indépendantes de Symfony. Docker Compose utilise le mode `dev` par défaut. Définis `APP_ENV=prod` dans le fichier `.env` pour activer le mode production.

Symfony dispose d’un secret généré localement dans le volume de données lorsqu’il en a besoin. Pour utiliser un secret géré séparément, définis `APP_SECRET` dans `.env`.

```sh
docker compose run --rm backend php bin/console atelier:verify
docker compose ps
docker compose logs -f worker cron
```

Les tests Pest se trouvent dans `backend/tests/Unit/` et `backend/tests/Feature/`. La commande de vérification utilise des données temporaires, des modèles simulés et un serveur HTTP éphémère. Les tests HTTP utilisent des schémas PostgreSQL temporaires. La suite couvre notamment la connexion web, une mission déléguée, le budget partagé, les échanges MCP et le trajet d’un message du navigateur au worker.

Pour exécuter directement la suite Pest dans Docker, utiliser `docker compose run --rm backend composer test:ci`.

Pour arrêter l’application en conservant les données, utiliser `docker compose down`.
