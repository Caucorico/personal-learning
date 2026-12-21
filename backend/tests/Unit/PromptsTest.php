<?php
declare(strict_types=1);

use Atelier\Application\{Prompts, Workspace};

it('reprend les anciens blocs et modèles dans les historiques en texte intégral des assistants existants', function () {
    $state = Workspace::initial();
    $tutor = Workspace::agent($state, 'Tuteur', 'Rôle du tuteur');
    $mission = Workspace::missionAgent($state, 'openai/test', 'Mission');
    $state['agents']['master']['role'] = 'Rôle du Master';
    $state['prompts'] = ['active_id'=>3,'versions'=>[
        2=>['id'=>2,'at'=>date(DATE_ATOM),'texts'=>[
            'master'=>'Master personnalisé avec {{#master}} littéral.',
            'tutor'=>'Tuteur personnalisé.',
            'mission'=>'Mission personnalisée.',
            'flashcard'=>'Carte personnalisée.',
            'learning'=>'Apprentissage.',
            'private_thread'=>'Répondre avec {{outil_reponse}}.',
            'room_history'=>'Historique des salons.',
            'telegram_history'=>'Historique Telegram.',
            'direct_reply'=>'Réponse directe.',
            'working_data'=>'Documents.',
            'tool_cache'=>'Cache.',
        ]],
        3=>['id'=>3,'at'=>date(DATE_ATOM),'template'=>"{{role}}\n{{#master}}Bonjour.{{/master}}{{#tuteur}}Salut.{{/tuteur}}"],
    ]];
    Prompts::restore($state);
    $state['agents']['master']['role'] = 'Nouveau rôle';
    $new = Workspace::agent($state, 'Nouveau', 'Rôle initial');
    Prompts::restore($state);

    expect(Prompts::active($state,'master','chat')['text'])->toBe("Rôle du Master\nBonjour.")
        ->and(Prompts::active($state,$tutor,'chat')['text'])->toBe("Rôle du tuteur\nSalut.")
        ->and(Prompts::active($state,$new,'chat'))->toMatchArray(['id'=>1])
        ->and(Prompts::version($state,'master','chat',2)['text'])
        ->toBe("Rôle du Master\nMaster personnalisé avec {{#master}} littéral. Apprentissage. Historique des salons. Réponse directe. Documents. Cache.")
        ->and(Prompts::version($state,'master','telegram',2)['text'])
        ->toBe("Rôle du Master\nMaster personnalisé avec {{#master}} littéral. Apprentissage. Historique Telegram. Réponse directe. Documents.")
        ->and(Prompts::version($state,$tutor,'private_thread',2)['text'])
        ->toBe("Rôle du tuteur\nTuteur personnalisé. Apprentissage. Répondre avec message_master. Historique des salons. Documents.")
        ->and(Prompts::version($state,$tutor,'flashcard',2)['text'])
        ->toBe("Rôle du tuteur\nCarte personnalisée.")
        ->and(Prompts::version($state,$mission,'mission',2)['text'])
        ->toBe("Exécute le travail ponctuel confié par le Master et transmets-lui le résultat.\nMission personnalisée. Réponse directe. Documents.");
});
