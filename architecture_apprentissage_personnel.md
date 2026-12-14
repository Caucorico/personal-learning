# Système personnel d’apprentissage adaptatif piloté par IA

> **Compte rendu de conception — 4 décembre 2026**  
> **Statut du compte rendu initial :** conception. Une première application PHP sous Docker est disponible dans ce dépôt. Voir le [guide de démarrage](README.md).
> **Origine :** échanges autour du programme électronique `plan_electronique_advent_of_code_365_jours(2).json`.

Ce document capitalise les idées, exemples, alternatives techniques et décisions discutées dans la conversation. Il est organisé comme un document de référence pour la suite du projet, et non comme une transcription mot à mot. Les exemples de progression et de planning sont fictifs. Les choix proposés par l’assistant restent à confirmer par l’utilisateur.

La [section 18](#18-projets-agents-et-interface-web) précise la cible retenue au fil des échanges. Les sections précédentes retracent la conception initiale en Python.

## Sommaire

1. [Origine et vision du projet](#1-origine-et-vision-du-projet)
2. [Analyse du format initial](#2-analyse-du-format-initial)
3. [Modèle pédagogique indépendant du temps](#3-modèle-pédagogique-indépendant-du-temps)
4. [Format JSON des programmes](#4-format-json-des-programmes)
5. [Historique et progression](#5-historique-et-progression)
6. [Instructions des agents et révisions](#6-instructions-des-agents-et-révisions)
7. [IA Master et planning quotidien](#7-ia-master-et-planning-quotidien)
8. [Évolution des choix de stockage](#8-évolution-des-choix-de-stockage)
9. [Architecture cible et arborescence](#9-architecture-cible-et-arborescence)
10. [Contrat de données extensible](#10-contrat-de-données-extensible)
11. [MCP et communication avec les LLM](#11-mcp-et-communication-avec-les-llm)
12. [Responsabilités de Python et des LLM](#12-responsabilités-de-python-et-des-llm)
13. [Intégrité, sécurité et versionnement](#13-intégrité-sécurité-et-versionnement)
14. [Stack technique et étapes de développement](#14-stack-technique-et-étapes-de-développement)
15. [Décisions, limites et questions ouvertes](#15-décisions-limites-et-questions-ouvertes)
16. [Références](#16-références)
17. [Trace des demandes initiales](#17-trace-des-demandes-initiales)
18. [Projets, agents et interface web](#18-projets-agents-et-interface-web)

## 1. Origine et vision du projet

Le point de départ est un programme annuel d’apprentissage de l’électronique, organisé initialement en 365 journées. L’objectif est de généraliser cette approche à l’ensemble des sujets personnels de développement et d’apprentissage : électronique, informatique, Linux, mathématiques, anglais, musique, ou tout autre domaine.

L’utilisateur souhaite qu’une **IA Master** puisse construire le programme de chaque journée en consultant les leçons déjà effectuées, les retours des séances précédentes, les connaissances acquises, les difficultés et les priorités du moment.

Le système doit rester flexible : inutile de prévoir immédiatement des champs pour toutes les possibilités. Les LLM peuvent interpréter des données textuelles et des propriétés nouvelles sans que leur signification soit systématiquement codée dans le logiciel.

### Principes directeurs

- Dissocier complètement la progression pédagogique de la progression temporelle.
- Décrire des leçons plutôt que des jours imposés.
- Adapter le travail du jour à la progression réelle et au temps disponible.
- Conserver les retours successifs et les preuves des acquis.
- Permettre l’ajout de nouveaux programmes sans modification systématique de l’application.
- Garder un modèle de données extensible, sans migration obligatoire à chaque nouvelle idée de l’IA Master.
- Rendre le stockage et la logique métier indépendants du fournisseur de LLM.

**Vision :** un système d’apprentissage personnel adaptatif, et non un simple calendrier annuel. Les programmes définissent la destination, les leçons les compétences à acquérir, le journal le parcours réellement effectué, et l’IA Master choisit les prochaines étapes.

## 2. Analyse du format initial

### 2.1. Programme électronique

Le fichier source, version `1.0`, est intitulé « 365 jours pour construire un accélérateur électronique dédié à Advent of Code ». Il couvre la période du 3 décembre 2026 au 2 décembre 2027 inclus.

Son objectif final est de résoudre physiquement la partie 1 du jour 1 d’Advent of Code 2026 avec un circuit électronique dédié, sans CPU pour les opérations de résolution, en privilégiant un histogramme analogique à condensateurs et une logique numérique câblée pour le classement et le produit.

Structure initiale :

```text
Programme
 └── Semaines
      └── Jours
           ├── Date
           ├── Thème et phase
           ├── Prérequis
           ├── Objectifs
           ├── Activité
           ├── Critères de réussite
           ├── Durée indicative
           ├── Livrable
           └── Prompt agent
```

Le fichier prévoit déjà une adaptation aux acquis réels, des séances de rattrapage, un journal et des critères de validation.

### 2.2. Résultats de l’analyse effectuée pendant la conversation

| Caractéristique | Valeur |
|---|---:|
| Semaines | 53 |
| Entrées journalières | 365 |
| Apprentissage pratique | 312 |
| Révision et rattrapage | 52 |
| Validation finale | 1 |
| Taille du fichier | 1 694 650 octets (environ 1,69 Mo) |
| Caractères dans les champs `prompt_agent` | 1 212 840 |

Le fichier contient donc une quantité importante de texte répétitif dans les prompts. Une partie de ce texte correspond à des instructions communes, une autre à des informations propres à chaque leçon ; il ne faut pas supprimer ces dernières sans les conserver sous une forme adaptée.

### 2.3. Limites du découpage par journées

Une leçon peut prendre plusieurs jours ; une journée peut contenir plusieurs leçons ; une séance peut être bloquée faute de matériel ; une notion déjà acquise peut devoir être revue ; certains jours peuvent être consacrés à d’autres sujets ; des prérequis déjà maîtrisés peuvent permettre d’avancer plus vite.

Le jour doit donc être une propriété de l’activité réellement réalisée ou planifiée, pas de la leçon elle-même.

## 3. Modèle pédagogique indépendant du temps

| Concept | Responsabilité | Lié au temps ? |
|---|---|---|
| Programme | Ensemble des connaissances et compétences à acquérir | Facultatif |
| Module | Regroupement thématique de leçons | Non |
| Leçon | Unité d’apprentissage | Non |
| Jalon | Objectif intermédiaire ou validation de compétences | Facultatif |
| Séance | Travail réellement effectué sur une ou plusieurs leçons | Oui |
| Programme du jour | Plan proposé par l’IA Master | Oui |
| Journal | Historique des apprentissages et difficultés | Oui |

Une leçon peut faire l’objet de plusieurs séances. Une séance peut inversement couvrir plusieurs leçons. Les exemples ci-dessous utilisent une référence de leçon par entrée de journal pour rester simples ; le regroupement de plusieurs entrées dans une même séance reste possible à définir plus tard.

### Identifiants stables et prérequis

Utiliser des identifiants tels que `L001` et `L002` plutôt qu’un numéro représentant nécessairement la position ou le jour. On peut ainsi insérer une nouvelle leçon `L366` entre deux leçons existantes sans renuméroter l’historique.

L’ordre dans le tableau constitue l’ordre pédagogique recommandé. Les prérequis indiquent les dépendances effectives. Le parcours devient progressivement un graphe de connaissances plutôt qu’une liste chronologique.

Les identifiants doivent être stables et non ambigus. Deux conventions ont été évoquées : des identifiants locaux associés à un `programme_id` (`electronique`, `L001`), ou des identifiants globalement distincts (`elec-001`, `math-001`). Le choix définitif reste ouvert.

## 4. Format JSON des programmes

### 4.1. Exemple de structure cible

Exemple simplifié, inspiré des deux premières leçons du fichier électronique. Il ne constitue pas une migration complète du fichier.

```json
{
  "id": "electronique",
  "version": "2.0",
  "titre": "Apprentissage de l'électronique",
  "objectif_final": "Construire un accélérateur électronique dédié à Advent of Code",
  "date_debut": "2026-12-03",
  "date_cible": "2027-12-02",
  "instructions_tuteur": "Adapter les explications à mes acquis réels...",
  "modules": [
    {
      "id": "M001",
      "titre": "Prise en main et sécurité",
      "objectif": "Être capable de monter et mesurer un circuit LED sécurisé.",
      "lecons": [
        {
          "id": "L001",
          "titre": "Sécurité 5 V",
          "prerequis": [],
          "objectifs": [
            "Distinguer tension, courant et puissance",
            "Identifier les risques électriques"
          ],
          "activite": "Dessiner une alimentation USB basse tension protégée.",
          "criteres_reussite": [
            "Expliquer pourquoi couper l'alimentation avant de recâbler"
          ],
          "duree_indicative_minutes": {"min": 30, "max": 75}
        },
        {
          "id": "L002",
          "titre": "Breadboard",
          "prerequis": ["L001"],
          "objectifs": ["Comprendre le fonctionnement d'une breadboard"],
          "activite": "Cartographier les rangées et rails au multimètre.",
          "criteres_reussite": ["Dessiner les connexions réelles"],
          "duree_indicative_minutes": {"min": 30, "max": 75}
        }
      ]
    }
  ]
}
```

Les dates de début et d’échéance peuvent rester facultativement présentes à l’échelle du programme. Elles n’imposent plus une date à chaque leçon. Les durées sont des estimations, pas des obligations.

### 4.2. Correspondance avec l’ancien modèle

| Champ actuel | Proposition |
|---|---|
| `nombre_jours` | Supprimer |
| `date_debut` | Conserver, facultatif |
| `date_fin` | Renommer en `date_cible`, facultatif |
| `semaines` | Remplacer par `modules` |
| `jours` | Remplacer par `lecons` |
| `jour` | Remplacer par un identifiant stable |
| `date` dans une leçon | Supprimer |
| `semaine` dans une leçon | Supprimer |
| `phase` | Conserver si utile |
| `theme` | Conserver si utile |
| `prerequis` | Utiliser les identifiants lorsque possible ; garder les prérequis non réductibles à une référence |
| `objectifs` | Conserver |
| `activite` | Conserver |
| `criteres_reussite` | Conserver |
| `duree_indicative_minutes` | Conserver |
| `livrable` | Conserver si spécifique à la leçon |
| `prompt_agent` | Mutualiser les instructions communes et préserver les particularités |
| `journal_modele` | Déplacer vers la gestion de progression |
| `hypotheses_et_decisions` | Conserver |
| `architecture_cible` | Conserver comme contexte propre au projet |

La langue, la provenance et les autres métadonnées utiles du programme source peuvent également être préservées. Les 52 bilans ne doivent pas être supprimés mécaniquement : leur contenu peut être utile pour créer des validations de modules.

## 5. Historique et progression

La définition d’une leçon et l’état des connaissances sont deux choses distinctes. Les résultats des apprentissages doivent être stockés séparément du programme, sans écraser les anciennes tentatives.

### 5.1. Première proposition : `progression.json`

```json
{
  "programme_id": "electronique",
  "seances": [
    {
      "date": "2026-12-03",
      "lecon_id": "L001",
      "duree_minutes": 45,
      "statut": "a_revoir",
      "retour": "Bonne compréhension de la tension, mais confusion entre courant et puissance."
    },
    {
      "date": "2026-12-04",
      "lecon_id": "L001",
      "duree_minutes": 20,
      "statut": "acquis",
      "retour": "Les différences entre tension, courant et puissance sont maintenant comprises."
    },
    {
      "date": "2026-12-04",
      "lecon_id": "L002",
      "duree_minutes": 35,
      "statut": "bloque",
      "retour": "Compréhension théorique acquise, mais multimètre indisponible."
    }
  ]
}
```

Le champ `retour` peut rester libre. Le LLM est chargé d’interpréter son contenu et les changements dans la compréhension au fil du temps. Les statuts proposés reprennent la logique du programme électronique : `acquis`, `a_revoir`, `bloque`.

### 5.2. Proposition privilégiée ensuite : `journal.jsonl`

JSON Lines (JSONL) permet de stocker un objet JSON indépendant par ligne et d’ajouter une entrée sans réécrire tout l’historique.

```jsonl
{"date":"2026-12-03","lecon_id":"L001","statut":"a_revoir","retour":"Confusion entre tension et courant."}
{"date":"2026-12-04","lecon_id":"L001","statut":"acquis","retour":"Exercice réussi sans assistance."}
{"date":"2026-12-04","lecon_id":"L002","statut":"bloque","retour":"Matériel indisponible."}
```

Dans un dossier dédié à un programme, le contexte du programme peut être déduit de son emplacement. Si les journaux sont regroupés ultérieurement, il faudra conserver une référence non ambiguë au programme.

L’état actuel peut être déduit de l’historique. Une éventuelle synthèse ou un index de progression pourra être introduit plus tard, sans remplacer le journal comme trace des tentatives. La manière de combiner les retours et de distinguer acquisition, oubli, blocage matériel et révision reste à préciser.

### 5.3. Données supplémentaires déjà présentes dans le fichier initial

Le modèle de journal électronique prévoyait aussi : matériel, prédictions, mesures, incertitudes, erreurs et corrections, preuves, décisions et prochain prérequis. Ces informations peuvent être conservées comme propriétés facultatives spécifiques aux séances concernées. Elles ne doivent pas devenir des champs obligatoires de tous les programmes.

## 6. Instructions des agents et révisions

### 6.1. Mutualisation des prompts

Trois niveaux d’instructions sont proposés :

| Niveau | Contenu |
|---|---|
| Général | Préférences personnelles, façon d’apprendre, règles communes aux tuteurs |
| Programme | Contraintes et méthodes propres à un domaine |
| Leçon | Objectifs, prérequis, activité, critères de réussite, consignes spécifiques |

L’IA Master ou le client du tuteur peut assembler ces niveaux avec les retours pertinents, au lieu de stocker 365 prompts presque identiques.

Les règles pédagogiques du programme électronique doivent rester disponibles : partir des acquis et du matériel réel, poser une question à la fois, guider progressivement, faire prédire puis mesurer, expliquer les unités et incertitudes, ne pas inventer de données et ne pas valider une manipulation non réalisée. Pour les commandes shell, expliquer le rôle et les options, procéder commande par commande et interpréter les résultats, en évitant les répétitions inutiles.

Il faut également conserver les contraintes propres au projet : basse tension continue isolée, généralement 5 V, pas de secteur, limitation de courant, mise hors tension avant recâblage, vérification des brochages et limites électriques, et interdiction de calculer la solution réelle d’Advent of Code par logiciel avant la capture matérielle. L’usage d’un oracle sur le vrai fichier après capture est soumis à l’accord de l’utilisateur. Le logiciel peut servir au transport brut, au diagnostic et aux tests synthétiques dans les limites du programme initial.

### 6.2. Révisions et validations

Le fichier initial comprend 52 séances de révision et rattrapage, principalement placées en fin de semaine. L’idée est de supprimer leur caractère calendaire systématique, pas forcément leur contenu.

- **Révision** : décidée dynamiquement à partir des difficultés, des preuves de maîtrise et du temps depuis les derniers apprentissages.
- **Validation** : étape pédagogique ou jalon qui vérifie un ensemble de compétences.

Une forme de répétition espacée pourra émerger de ces décisions, sans devoir développer dès maintenant un algorithme ou un score de maîtrise.

## 7. IA Master et planning quotidien

L’IA Master joue le rôle d’orchestrateur pédagogique, plutôt que de professeur unique. Les tuteurs spécialisés réalisent les séances et produisent des retours.

```text
        Profil personnel
               │
               ▼
Programmes ──► IA Master ◄── Historique
               ▲
               │
      Temps disponible,
      priorités, contraintes
               │
               ▼
       Programme du jour
               │
       ┌───────┼────────┐
       ▼       ▼        ▼
   Tuteur    Tuteur   Tuteur
   Électro   Maths    Anglais
       │       │        │
       └───────┼────────┘
               ▼
       Retours de séances
               │
               ▼
      Mise à jour du journal
```

### 7.1. Exemple de planning généré

```json
{
  "date": "2026-12-04",
  "temps_disponible_minutes": 120,
  "activites": [
    {
      "programme_id": "electronique",
      "lecon_id": "L001",
      "type": "revision",
      "duree_minutes": 20,
      "raison": "Confusion entre courant et puissance."
    },
    {
      "programme_id": "electronique",
      "lecon_id": "L002",
      "type": "apprentissage",
      "duree_minutes": 40,
      "raison": "Prochaine leçon si L001 est validée."
    },
    {
      "programme_id": "mathematiques",
      "lecon_id": "L014",
      "type": "approfondissement",
      "duree_minutes": 40,
      "raison": "Notion utile au programme électronique."
    },
    {
      "programme_id": "anglais",
      "lecon_id": "L008",
      "type": "revision",
      "duree_minutes": 20,
      "raison": "Consolider les connaissances précédentes."
    }
  ]
}
```

Ce planning est une proposition conditionnelle et adaptable, non une obligation. Si L001 n’est pas validée ou si le matériel manque, le plan peut être modifié. Le fait de planifier une leçon ne signifie pas qu’elle a été réalisée ou acquise.

## 8. Évolution des choix de stockage

### 8.1. Première proposition : fichiers distincts

```text
developpement_personnel/
├── profil.json
├── programmes/
│   ├── electronique.json
│   ├── mathematiques.json
│   ├── informatique.json
│   └── anglais.json
├── progression/
│   ├── electronique.json
│   ├── mathematiques.json
│   ├── informatique.json
│   └── anglais.json
└── planning/
    ├── 2026-12-04.json
    └── 2026-12-05.json
```

| Fichier | Question traitée |
|---|---|
| `profil.json` | Qui suis-je et comment est-ce que j’apprends ? |
| `programmes/*.json` | Qu’est-ce que je souhaite apprendre ? |
| `progression/*.json` | Qu’est-ce que j’ai réellement appris ? |
| `planning/*.json` | Qu’est-ce que je devrais faire aujourd’hui ? |

### 8.2. Alternatives discutées : SQLite, MongoDB, PostgreSQL

L’utilisateur a ensuite envisagé MongoDB et Python. L’assistant a initialement privilégié SQLite pour un usage personnel de faible volume, tout en reconnaissant la pertinence de MongoDB pour des documents évolutifs.

| Caractéristique | Fichiers JSON | SQLite | MongoDB | PostgreSQL |
|---|---|---|---|---|
| Simplicité initiale | Très élevée | Très élevée | Moyenne | Moyenne |
| Flexibilité | Très élevée | Bonne, avec JSON | Très élevée | Très élevée, avec JSONB |
| Relations | À gérer dans le code | Natives | Références possibles | Natives |
| Transactions | Non natives | Oui | Oui | Oui |
| Serveur dédié nécessaire | Non | Non | Oui en déploiement habituel | Oui en déploiement habituel |
| Évolutivité | Limitée par l’implémentation | Bonne | Très bonne | Très bonne |

Les notes subjectives données dans la discussion initiale étaient JSON 8/10, SQLite 10/10, MongoDB 9/10 et PostgreSQL 8/10. Elles reflétaient le premier choix de l’assistant et ne constituent pas une mesure objective. La préférence finale a évolué en faveur des fichiers.

L’estimation initiale était de quelques milliers de leçons et quelques dizaines de milliers de retours à terme, ce qui ne justifie pas à lui seul un serveur de base de données. SQLite est fourni avec Python via `sqlite3`, stocke ses données dans un fichier et offre des fonctions JSON. MongoDB permet des documents imbriqués et des références. PostgreSQL offre également un modèle hybride grâce à JSONB.

### 8.3. Modèle hybride envisagé avec SQLite

L’idée était de ne transformer en colonnes que les propriétés indispensables, et de conserver le contenu pédagogique en JSON.

| Table | Colonnes proposées |
|---|---|
| `programmes` | `id`, `titre`, `contenu` (JSON) |
| `lecons` | `id`, `programme_id`, `titre`, `contenu` (JSON) |
| `seances` | `id`, `lecon_id`, `date`, `statut`, `retour` (JSON) |
| `plannings` | `id`, `date`, `contenu` (JSON) |

Exemples évoqués : `electronique`, `mathematiques`, `anglais` pour les programmes ; `elec-001`, `elec-002`, `math-001` pour les leçons. Les retours successifs peuvent conserver les statuts `a_revoir`, `acquis` et `bloque`.

Cette approche évite un `ALTER TABLE` à chaque nouvelle propriété du contenu JSON. Elle permet de conserver des relations et transactions pour le noyau stable tout en gardant un contenu extensible. SQLAlchemy et Pydantic avaient été proposés pour l’abstraction et la validation.

### 8.4. Réorientation vers un stockage par fichiers

L’utilisateur a exprimé sa crainte qu’une base de données ne rende les évolutions du modèle laborieuses : chaque nouvelle idée de l’IA Master ne devrait pas nécessiter une migration ou une modification de code.

Même si SQLite avec des colonnes JSON ou MongoDB peuvent répondre à cette objection, la discussion a conduit à une solution plus simple : **des fichiers JSON comme source de vérité, JSONL pour le journal, Markdown pour les instructions, Python pour la manipulation et MCP pour l’interface avec les LLM**.

Une base de données n’est donc pas nécessaire pour le démarrage. Si elle devient utile, elle pourra servir d’index de recherche ou remplacer la couche de stockage derrière une interface stable. Les limites des fichiers apparaîtront surtout avec des écritures simultanées nombreuses, des recherches complexes à grande échelle ou plusieurs utilisateurs.

## 9. Architecture cible et arborescence

### 9.1. Architecture logique

```text
              Utilisateur
                   │
               IA Master
                   │
                  MCP
                   │
            Application Python
                   │
          Gestionnaire de fichiers
                   │
         JSON / JSONL / Markdown
```

Plusieurs tuteurs peuvent partager les mêmes données et outils, sans dépendre de l’historique de leurs conversations respectives.

```text
             IA Master
                 │
      ┌──────────┼──────────┐
      ▼          ▼          ▼
    Tuteur     Tuteur     Tuteur
   Électron.    Maths      Linux
      │          │          │
      └──────────┼──────────┘
                 │
            Serveur MCP
                 │
           Services Python
                 │
          Stockage par fichiers
```

Ces schémas sont logiques : le serveur MCP expose les fonctions, mais c’est le client ou un éventuel orchestrateur qui doit effectivement lancer les agents et transmettre leurs contextes. MCP seul ne crée pas ni ne planifie les tuteurs.

### 9.2. Arborescence privilégiée

Chaque programme dispose de son propre répertoire, ce qui facilite l’ajout de nouveaux domaines.

```text
personal-learning/
├── data/
│   ├── profil.json
│   ├── programmes/
│   │   ├── electronique/
│   │   │   ├── programme.json
│   │   │   ├── journal.jsonl
│   │   │   └── instructions.md
│   │   ├── mathematiques/
│   │   │   ├── programme.json
│   │   │   ├── journal.jsonl
│   │   │   └── instructions.md
│   │   └── anglais/
│   │       ├── programme.json
│   │       ├── journal.jsonl
│   │       └── instructions.md
│   └── planning/
│       ├── 2026-12-03.json
│       └── 2026-12-04.json
├── prompts/
│   ├── master.md
│   └── tuteur.md
├── src/
│   ├── storage.py
│   ├── services.py
│   └── mcp_server.py
└── tests/
```

Cette arborescence consolide la proposition finale : `progression.json` avait d’abord été proposé dans chaque dossier avant d’envisager son remplacement par `journal.jsonl`.

### 9.3. Organisation du code Python

Une architecture modulaire en couches est préférable à des microservices pour ce projet personnel. Dans la proposition antérieure utilisant SQLite, les fichiers suivants avaient été envisagés : `pyproject.toml`, `README.md`, `data/learning.db`, `imports/electronique.json`, `prompts/master.md`, `prompts/tutor.md`, `prompts/electronique.md`, `src/personal_learning/models.py`, `database.py`, `repositories.py`, `services.py`, `importer.py`, `mcp_server.py`, et les tests associés (`test_database.py`, `test_importer.py`, `test_services.py`).

Dans la variante fichiers, les responsabilités restent similaires mais `storage.py` remplace la couche de connexion à une base. La séparation en modules supplémentaires pourra se faire progressivement.

| Composant | Rôle |
|---|---|
| `storage.py` | Lecture et écriture des fichiers, intégrité des opérations |
| `services.py` | Opérations métier sur les programmes, leçons, journaux et plannings |
| `mcp_server.py` | Exposition des outils aux clients MCP |
| `models.py` (facultatif) | Contrats minimaux et modèles métier |
| `importer.py` (facultatif) | Import et conversion des programmes existants |
| `prompts/` | Instructions communes et rôles des agents |
| `tests/` | Vérification du comportement du code |

La couche d’accès aux données doit masquer les détails du stockage aux autres composants. Elle permettra une éventuelle migration ultérieure sans réécrire l’ensemble du système.

## 10. Contrat de données extensible

L’objectif n’est pas de supprimer tout schéma, mais de distinguer les propriétés structurelles indispensables des propriétés libres.

### 10.1. Leçon minimale

```json
{
  "id": "L001",
  "titre": "Loi d'Ohm",
  "prerequis": [],
  "objectifs": ["Comprendre la relation entre tension, courant et résistance"]
}
```

### 10.2. Leçon enrichie sans modification du code

```json
{
  "id": "L001",
  "titre": "Loi d'Ohm",
  "prerequis": [],
  "objectifs": ["Comprendre la relation entre tension, courant et résistance"],
  "difficulte_estimee": "facile",
  "approche_pedagogique": "Expérimentation avant théorie",
  "applications_concretes": ["Dimensionnement d'une résistance pour une LED"],
  "liens_interdisciplinaires": [
    {"programme": "mathematiques", "notion": "Proportionnalité"}
  ]
}
```

Cet exemple est indépendant des exemples Sécurité 5 V et Breadboard : l’identifiant `L001` n’est pas destiné à désigner deux leçons dans le même programme réel.

| Champ | Obligatoire dans l’exemple ? | Interprétation |
|---|---|---|
| `id` | Oui | Python et LLM |
| `titre` | Oui | Python et LLM |
| `prerequis` | Non | Python et LLM, si structuré selon le contrat |
| `objectifs` | Non | LLM |
| `difficulte_estimee` | Non | LLM |
| Tout champ supplémentaire | Non | LLM, jusqu’à éventuelle prise en charge par le code |

Cette approche combine validation minimale et interprétation flexible à la lecture (*schema-on-read* pour les propriétés libres). Les champs inconnus doivent être préservés lors de toute lecture, modification ou réécriture.

### 10.3. Modification partielle

Exemple de demande d’enrichissement d’une leçon :

```json
{
  "programme_id": "electronique",
  "lecon_id": "L001",
  "modifications": {
    "approche_pedagogique": "Privilégier les exercices pratiques",
    "difficulte_estimee": "intermediaire"
  }
}
```

Deux standards ont été évoqués :

- **JSON Patch (RFC 6902)** : opérations explicites d’ajout, de remplacement, de suppression, etc.
- **JSON Merge Patch (RFC 7396)** : fusion à partir d’un objet de modification, privilégiée pour sa simplicité.

Avec Merge Patch, `null` sert généralement à supprimer une propriété et les tableaux sont remplacés dans leur ensemble plutôt que fusionnés élément par élément. Il faut prendre en compte ces comportements et protéger les identifiants et autres propriétés structurelles.

L’IA peut proposer des champs nouveaux, mais le fait de les stocker ne donne pas automatiquement au code la capacité de leur appliquer des règles métier. Le LLM peut les interpréter ; une fonctionnalité déterministe nouvelle pourra nécessiter une évolution du logiciel.

## 11. MCP et communication avec les LLM

### 11.1. Terminologie

| Terme | Signification |
|---|---|
| MCP — Model Context Protocol | Protocole standardisé pour exposer des outils, ressources et autres capacités à des clients compatibles |
| Tool calling | Capacité d’un modèle ou d’un agent à demander l’usage d’un outil |
| Function calling | Mécanisme par lequel le modèle demande l’exécution d’une fonction avec des arguments |
| RAG | Récupération de connaissances externes pour enrichir le contexte du modèle |
| Agent | Système utilisant un LLM, éventuellement des outils, pour atteindre un objectif |
| Orchestrateur | Composant qui coordonne les opérations ou les agents |
| Multi-agent system | Système composé de plusieurs agents spécialisés |

Le terme recherché par l’utilisateur pour les connecteurs entre le code et un LLM était probablement **MCP**. MCP et function calling sont complémentaires, mais différents : MCP standardise l’exposition et l’accès aux capacités, tandis que le function calling décrit une façon pour le modèle de demander une opération.

Le projet peut être décrit comme un **système d’apprentissage adaptatif multi-agents avec mémoire persistante**. Plusieurs agents constituent une cible possible, pas un prérequis pour la première version.

### 11.2. Outils MCP envisagés

La première proposition comportait neuf outils, puis a été enrichie pour permettre la création et la modification des programmes. La liste consolidée est la suivante ; les signatures sont indicatives.

| Outil | Fonction |
|---|---|
| `get_profile()` | Lire le profil et les préférences |
| `update_profile(...)` | Enrichir le profil |
| `list_programs()` | Lister les programmes |
| `get_program(program_id)` | Lire un programme |
| `create_program(...)` | Créer un programme |
| `get_lesson(...)` | Lire une leçon |
| `add_lesson(...)` | Ajouter une leçon |
| `update_lesson(...)` | Modifier ou enrichir une leçon |
| `get_progress(program_id)` | Consulter la progression |
| `get_session_history(...)` | Consulter les tentatives précédentes |
| `record_session(...)` | Ajouter un retour de séance |
| `save_daily_plan(...)` | Enregistrer un planning |
| `get_daily_plan(date)` | Consulter un planning |

Les arguments des outils qui concernent une leçon devront respecter la convention d’identification choisie : identifiant global ou paire programme/leçon.

### 11.3. Exemple d’interaction

Demande : « J’ai 1 h 30 disponible aujourd’hui. Prépare-moi mon programme. »

L’IA Master pourrait consulter les données avec les appels suivants (illustration de l’ordre logique, pas des commandes à exécuter) :

```text
get_profile()
list_programs()
get_progress("electronique")
get_progress("mathematiques")
get_progress("anglais")
get_session_history("elec-002")
```

Après analyse, elle enregistre sa proposition avec `save_daily_plan(...)`. Le tuteur spécialisé peut ensuite consulter la leçon et ses retours antérieurs et ajouter le résultat avec `record_session(...)`.

Tous les agents partagent ainsi une mémoire commune, extérieure aux conversations individuelles.

### 11.4. Exemple Python simplifié

Le SDK Python de MCP permet d’exposer des fonctions via `FastMCP` et le décorateur `@mcp.tool()`.

```python
from mcp.server.fastmcp import FastMCP

mcp = FastMCP("Personal Learning")


@mcp.tool()
def get_lesson(lesson_id: str) -> dict:
    """Récupère le contenu pédagogique d'une leçon."""
    return database.get_lesson(lesson_id)


@mcp.tool()
def get_progress(program_id: str) -> dict:
    """Récupère la progression dans un programme."""
    return database.get_progress(program_id)


@mcp.tool()
def record_session(lesson_id: str, status: str, feedback: str) -> dict:
    """Enregistre le résultat d'une séance."""
    return database.record_session(lesson_id, status, feedback)


if __name__ == "__main__":
    mcp.run()
```

Ce code est celui de la proposition initiale avec base de données. Il illustre uniquement l’interface MCP ; `database` n’est pas implémenté et devra être remplacé par les services de stockage retenus. Les annotations et docstrings décrivent les paramètres et le rôle des outils. Le code n’a pas été exécuté ni validé comme application fonctionnelle.

### 11.5. Choix du client MCP et indépendance du LLM

Le client MCP reste à choisir. La discussion a signalé une restriction possible concernant l’accès complet aux serveurs MCP personnalisés et aux outils d’écriture dans ChatGPT Plus, la documentation citée alors les associant aux offres Business et Enterprise/Edu. Ce point dépend de l’offre, des fonctionnalités et de leur évolution ; il devra être revérifié avant le choix du client. Ce document n’effectue pas une nouvelle vérification des disponibilités.

Une autre possibilité est d’utiliser un client MCP compatible ou de développer une interface Python qui utilise une API de LLM. Cette dernière implique généralement une facturation API distincte de l’abonnement ChatGPT.

MCP réduit le couplage entre les outils métier et le client IA, mais ne garantit pas à lui seul que tous les clients ont les mêmes capacités ou permissions.

## 12. Responsabilités de Python et des LLM

**Le code doit garantir ce qui est déterministe ; le LLM doit décider ce qui nécessite du raisonnement.**

| Responsabilité | Python | LLM |
|---|:---:|:---:|
| Stocker les résultats | ✓ | |
| Vérifier qu’une leçon existe | ✓ | |
| Contrôler l’intégrité des références | ✓ | |
| Rechercher les prérequis non validés, selon les règles définies | ✓ | |
| Calculer le temps écoulé depuis une séance | ✓ | |
| Interpréter les difficultés | | ✓ |
| Choisir les révisions pertinentes | | ✓ |
| Arbitrer entre les programmes | | ✓ |
| Adapter les explications | | ✓ |
| Générer des exercices personnalisés | | ✓ |
| Évaluer qualitativement la compréhension | | ✓ |
| Proposer le planning du jour | | ✓ |

Python vérifie la validité des données et fournit des opérations fiables, sans avoir à connaître la signification de chaque nouvelle propriété pédagogique. Le LLM utilise ces opérations et interprète les retours libres. Les décisions sur les acquis doivent reposer sur les preuves disponibles et ne doivent pas être inventées.

Il est préférable d’exposer des outils métier ciblés plutôt que de donner aux agents un accès arbitraire au système de fichiers, aux requêtes SQL ou à MongoDB.

## 13. Intégrité, sécurité et versionnement

### 13.1. Garde-fous dès le départ

| Garde-fou | Objectif |
|---|---|
| Écritures atomiques | Éviter les fichiers JSON partiellement écrits en cas d’interruption |
| Verrouillage des fichiers | Éviter les pertes de modifications concurrentes ; protéger aussi les ajouts au journal |
| Identifiants stables | Préserver les références entre leçons, journaux et plannings |
| Validation minimale | Garantir les champs indispensables et un JSON valide |
| Historique non destructif | Conserver les anciennes tentatives et corrections |
| Permissions par agent | Autoriser un tuteur à enregistrer une séance sans nécessairement pouvoir réécrire un programme |
| Conservation des champs inconnus | Ne pas perdre des données lors des mises à jour |

Les protections doivent être appliquées dans le code et pas uniquement décrites dans les prompts. Les modalités précises de verrouillage, de récupération après interruption, de contrôle d’accès et de validation des modifications restent à implémenter.

### 13.2. Git

Les fichiers texte peuvent être versionnés dans un dépôt Git privé. Cela permet de consulter les différences, comprendre les évolutions des programmes et revenir à un état précédent.

Exemple d’historique envisagé :

```text
* Enrichissement des prérequis en électronique
* Ajout du programme de mathématiques
* Retour sur la séance de loi d'Ohm
* Adaptation du programme aux difficultés rencontrées
* Ajout des préférences pédagogiques
* Création initiale du programme
```

Python pourrait créer automatiquement des commits après certaines modifications validées. Git ne remplace pas une sauvegarde indépendante. Le dépôt doit rester privé compte tenu du caractère personnel des données ; les secrets et identifiants d’accès ne doivent pas y être stockés.

### 13.3. Formats complémentaires

| Format / outil | Utilisation |
|---|---|
| JSON | Programmes, profil et plannings structurés |
| JSONL | Historique chronologique des séances |
| Markdown | Instructions, notes et documents pédagogiques |
| Git | Historique des modifications et restauration |
| Python | Manipulation, validation et sécurisation |
| MCP | Interface standardisée avec les clients IA |

## 14. Stack technique et étapes de développement

### 14.1. Stack privilégiée à l’issue des échanges

| Technologie | Place dans le projet |
|---|---|
| Python | Langage principal |
| JSON | Stockage des données structurées |
| JSONL | Stockage du journal |
| Markdown | Instructions et documentation |
| Git | Versionnement |
| MCP SDK | Interface des outils avec les LLM |
| pytest | Tests automatisés recommandés |
| Pydantic | Facultatif, validation des propriétés essentielles |
| JSON Schema | Facultatif, contrat de données minimal |
| SQLite | Option ultérieure, non nécessaire au démarrage |
| MongoDB | Alternative de stockage documentaire, non nécessaire au démarrage |
| PostgreSQL | Alternative relationnelle et JSONB, non nécessaire au démarrage |
| SQLAlchemy | Utile uniquement si une couche SQL est retenue |
| FastAPI | Éventuelle interface REST future |
| Docker | Éventuel déploiement futur |
| LangChain, LangGraph, CrewAI | Non nécessaires pour la première version |
| Base vectorielle, Redis, Kubernetes | Non nécessaires pour la première version |

### 14.2. Feuille de route

La feuille de route initiale en dix étapes est reprise ci-dessous en tenant compte de la réorientation vers les fichiers. Les numéros de version sont indicatifs.

| Version | Objectif |
|---|---|
| V0.1 | Définir le format JSON générique des programmes |
| V0.2 | Mettre en place le stockage et importer le programme électronique |
| V0.3 | Implémenter la lecture des leçons et la gestion du journal |
| V0.4 | Exposer les fonctions essentielles via MCP |
| V0.5 | Créer les instructions de l’IA Master |
| V0.6 | Créer les tuteurs spécialisés |
| V0.7 | Générer les plannings quotidiens |
| V0.8 | Ajouter d’autres programmes personnels |
| V0.9 | Améliorer la consolidation des acquis et les révisions |
| V1.0 | Ajouter éventuellement une interface graphique |

Dans la première feuille de route, V0.2 devait créer une base de données ; cette proposition est remplacée par la mise en place du stockage par fichiers. Les tests et les garde-fous doivent être introduits progressivement avec les fonctionnalités concernées.

Ce projet peut lui-même devenir un programme d’apprentissage personnel : architecture logicielle, Python, stockage, tests, protocoles réseau et intelligence artificielle.

## 15. Décisions, limites et questions ouvertes

### 15.1. Synthèse de l’évolution des décisions

| Sujet | Proposition initiale | Orientation à l’issue des échanges |
|---|---|---|
| Organisation du programme | 365 journées | Leçons, modules et jalons indépendants du temps |
| Identifiants | Numéros de jours | Identifiants stables de leçons |
| Historique | Journal transmis au tuteur | Journal persistant séparé du programme |
| Révisions | Bilan hebdomadaire fixe | Révisions adaptatives et validations de compétences |
| Prompts | Un prompt complet par jour | Instructions communes, spécifiques au programme et à la leçon |
| Stockage | JSON, puis SQLite hybride envisagé | Fichiers JSON comme source de vérité privilégiée |
| Journal | `progression.json` | `journal.jsonl` envisagé comme format privilégié |
| Communication | À définir | MCP et outils métier Python |
| Architecture | Application potentiellement adossée à une base | Noyau modulaire Python, stockage simple, intelligence interchangeable |

### 15.2. Ce que l’on évite volontairement pour le moment

Pas de scores de maîtrise élaborés, de coefficients de priorité, de niveaux de confiance, d’algorithmes de révision complexes, de dépendances interprogrammes entièrement formalisées ni de statistiques détaillées. Pas de base de données, de microservices ni d’infrastructure lourde sans besoin démontré.

En revanche, la stabilité des identifiants, la séparation entre contenu et progression, le versionnement du format, l’intégrité des données et la conservation des retours textuels constituent des fondations importantes.

### 15.3. Points restant à définir

- Format minimal définitif des programmes, modules, leçons et journaux, et conventions d’identification.
- Mode de validation des acquis, de calcul ou de synthèse de la progression et de gestion d’une séance couvrant plusieurs leçons.
- Migration du programme électronique complet, y compris les validations et les consignes spécifiques non répétitives.
- Règles d’autorisation des modifications par l’IA Master et les tuteurs, notamment les suppressions et changements structurels.
- Choix et configuration du client MCP, transport, authentification éventuelle, et orchestration effective des tuteurs.
- Organisation des sauvegardes, gestion de la concurrence et limites de taille des données envoyées au LLM.
- Éventuel index de recherche dérivé si le volume ou la complexité des requêtes le justifie.

Ces points sont explicités pour distinguer les intentions de conception des fonctionnalités effectivement développées. Aucun de ces éléments n’a été implémenté pendant les échanges, et le fichier électronique original n’a pas été modifié.

### 15.4. Philosophie finale

**Un noyau logiciel stable, des données évolutives et une intelligence interchangeable.**

```text
┌─────────────────────────────────────┐
│          INTELLIGENCE               │
│   IA Master / Tuteurs spécialisés   │
│   Raisonnement et adaptation        │
├─────────────────────────────────────┤
│          INTERFACE MCP              │
├─────────────────────────────────────┤
│          NOYAU PYTHON               │
│   Lecture, écriture, validation     │
│   Recherche, intégrité, historique  │
├─────────────────────────────────────┤
│          MÉMOIRE PERSISTANTE        │
│   JSON / JSONL / Markdown / Git     │
└─────────────────────────────────────┘
```

La valeur principale du système résidera dans les programmes, les acquis, les preuves et les années de retours accumulés. Les modèles et leurs interfaces pourront évoluer sans que ces données soient perdues. La base de données, si elle devient nécessaire, pourra être introduite comme optimisation plutôt que comme contrainte de départ.

## 16. Références

- Fichier source fourni : `plan_electronique_advent_of_code_365_jours(2).json`, notamment les sections `hypotheses_et_decisions`, `architecture_cible`, `utilisation` et `semaines[].jours[]`.
- [SQLite — fonctions JSON](https://www.sqlite.org/json1.html)
- [MongoDB — modélisation des données](https://www.mongodb.com/docs/manual/data-modeling/)
- [MCP — SDK Python](https://github.com/modelcontextprotocol/python-sdk)
- [MCP — documentation Python](https://py.sdk.modelcontextprotocol.io/)
- [OpenAI — connexion de serveurs MCP personnalisés dans ChatGPT](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt)
- [RFC 6902 — JSON Patch](https://www.rfc-editor.org/rfc/rfc6902)
- [RFC 7396 — JSON Merge Patch](https://www.rfc-editor.org/rfc/rfc7396)

Les références sont celles citées ou évoquées dans la conversation, avec les liens des RFC correspondants. Elles ne font pas l’objet d’une nouvelle recherche dans ce compte rendu.

## 17. Trace des demandes initiales

Les demandes initiales portaient sur trois choix de conception.

### 17.1. Généralisation du programme électronique

Décrire les parcours en leçons indépendantes du calendrier. Le Master peut ainsi proposer un programme du jour à partir des séances réalisées et de leurs bilans, quel que soit le sujet.

### 17.2. Architecture technique

Choisir le langage, le stockage et le protocole qui donnent aux modèles accès aux données et aux opérations de l’application.

### 17.3. Évolution des données

Conserver des documents extensibles. Des fichiers JSON permettent d’introduire de nouvelles propriétés au fil des projets.

---

## 18. Projets, agents et interface web

L’application couvre les parcours d’apprentissage et les projets personnels. La cible est une application PHP sous Docker, en architecture hexagonale. Symfony est le framework proposé. Des adaptateurs relient les projets, l’agenda et les missions aux API de modèles, à MCP, au stockage et à la messagerie.

### Identité et modèle de chaque agent

Chaque agent, y compris le Master, possède un identifiant stable, un nom affiché et un rôle. Le même tuteur peut accompagner l’utilisateur sur plusieurs séances. Son nom apparaît dans les salons, les missions et le suivi de consommation. Le Master peut nommer un nouvel assistant lors de sa création. L’utilisateur peut le renommer dans l’interface web et retrouver ses missions précédentes grâce à l’identifiant stable.

Dans les réglages web, l’utilisateur choisit un fournisseur et un modèle par défaut pour les nouveaux agents. À sa création, chaque agent reçoit une copie de ce réglage, y compris si le Master le crée en arrière-plan. La fiche de chaque agent permet de choisir un autre fournisseur, puis un modèle proposé par celui-ci. Le choix s’applique à partir du prochain appel. Une modification du réglage par défaut s’applique aux créations futures. Le nom, le rôle et l’historique de l’agent sont conservés par l’application à travers ces changements.

### Initiative et délégation

Le cron réveille le Master toutes les cinq minutes, même quand le navigateur est fermé. Un message de l’utilisateur ou une réponse d’un assistant peut aussi le réveiller. Le Master peut confier une mission à une IA secondaire de sa propre initiative. Il rédige son prompt et choisit le contexte à lui transmettre. Chaque mission a son propre fil. L’assistant peut demander une précision au Master pendant son travail, puis lui remettre un bilan et les références vers les résultats détaillés.

Le prompt permanent du Master inclut cette consigne courte.

> À chaque réveil, tu peux choisir de ne rien faire. Si rien ne mérite ton attention, termine le réveil.

Dans ce cas, le backend clôt le réveil dès la première réponse. Aucun appel d’outil, délégation ou message à l’utilisateur n’est requis. Les tokens consommés pour prendre cette décision figurent dans les compteurs. Le contexte de réveil inclut un bref état du budget disponible.

### Salons et échanges internes

L’utilisateur peut parler au Master ou à un assistant depuis l’interface web. Le Master choisit quoi lui dire, quand et dans quel salon. Il peut aussi s’adresser à lui via une messagerie comme Telegram ou Signal.

| Outil MCP proposé | Effet |
|---|---|
| `create_agent(name, role)` | Crée un assistant nommé avec les réglages par défaut et renvoie son identifiant. |
| `delegate_task(agent_id, prompt, context_refs)` | Confie une nouvelle mission à l’agent désigné et renvoie l’identifiant de la mission au Master. |
| `message_agent(mission_id, recipient, text)` | Transmet une question ou une réponse dans le fil interne de la mission. |
| `submit_result(mission_id, summary, references)` | Remet le bilan au Master pour qu’il actualise les projets concernés. |
| `list_rooms()` | Renvoie les identifiants et les noms des salons disponibles. |
| `post_to_room(room_id, text)` | Publie le texte choisi par l’agent dans le salon web désigné. |
| `get_usage()` | Lit les tokens d’entrée et de sortie et le coût attribué à l’agent appelant sur la période en cours. Pour le Master, détaille aussi les dépenses des assistants, le plafond commun, les réservations en cours, le solde disponible, la devise et la fin de période. |

Une mission peut se dérouler entièrement en arrière-plan. Dans un salon, l’utilisateur voit ses propres messages et les publications qui lui sont destinées. Sa réponse y reprend la conversation correspondante.

### Tableau de bord

Le backend enregistre l’activité au moment où elle se produit, y compris si aucun message n’est publié dans un salon.

| Vue | Informations à afficher |
|---|---|
| Consommation | Tokens d’entrée et de sortie rapportés par l’API pour chaque appel, avec totaux par période, agent, fournisseur et modèle. Chaque appel garde le fournisseur et le modèle effectivement utilisés. Une valeur indisponible est signalée comme telle. |
| Coût estimé | Montant estimé par agent et par période à partir des catégories d’usage disponibles et des tarifs applicables à la date de l’appel, cache compris lorsque le fournisseur le facture séparément. Si des données manquent, l’interface signale que l’estimation est partielle ou indisponible. |
| Événements | Chronologie horodatée des réveils, missions, retours, appels d’outils, publications et erreurs. Chaque entrée identifie l’agent et la mission ou l’exécution concernée. Le journal peut ainsi signaler un échange interne tout en gardant son texte dans le fil de mission. |
| Contexte du Master | Modèle actif, taille de sa fenêtre, estimation des tokens de la requête préparée, réserve pour la réponse et place encore disponible. La vue indique à quelle requête et à quel instant correspond l’estimation. |

La consommation se cumule sur la période choisie. La place disponible se recalcule pour chaque requête à partir du contexte que le Master emporte réellement, outils compris. Le travail d’un assistant compte dans sa propre consommation. Sa synthèse occupe de la place chez le Master lorsqu’elle est incluse dans sa requête. [Fenêtre de contexte OpenAI](https://developers.openai.com/api/docs/guides/conversation-state#managing-the-context-window) · [Estimation des tokens chez Anthropic](https://platform.claude.com/docs/en/build-with-claude/token-counting)

### Plafond de dépense

L’utilisateur fixe dans l’interface web un montant et une période, par exemple un plafond mensuel. Le périmètre proposé couvre les appels du Master et de ses assistants via l’application, y compris les réveils sans action, les reprises après un outil et les nouvelles tentatives. Le Master peut consulter ce réglage. Sa modification revient à l’utilisateur.

Avant chaque appel payant, le backend réserve sur le solde commun un montant couvrant le coût maximal de la requête préparée, compte tenu des tarifs applicables et de la limite de sortie transmise au fournisseur. La réservation est atomique et persistante pendant l’appel pour que deux agents ne puissent pas dépenser simultanément le même solde. Une requête dont le coût maximal dépasse le disponible, ou ne peut pas être borné, est bloquée avant l’envoi. Au retour, le backend comptabilise l’usage rapporté et libère la réservation. Si le coût reste inconnu ou si l’exécution est interrompue, la réservation est libérée et le journal signale le coût inconnu.

Au plafond, le cron peut continuer à tourner localement. Le backend suspend les appels payants et affiche le motif dans le tableau de bord. Ils peuvent reprendre dès qu’un budget est à nouveau disponible, notamment au renouvellement de la période ou si l’utilisateur relève le plafond.

*Fin du compte rendu de conception.*
