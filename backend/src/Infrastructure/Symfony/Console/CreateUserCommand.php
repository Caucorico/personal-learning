<?php
declare(strict_types=1);

namespace Atelier\Infrastructure\Symfony\Console;

use Atelier\Infrastructure\WebUsers;
use DomainException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument, InputInterface};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'atelier:user:create', description: 'Créer un compte pour l’interface web.')]
final class CreateUserCommand extends Command
{
    public function __construct(private WebUsers $users)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('username', InputArgument::REQUIRED, 'Identifiant de connexion');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$input->isInteractive()) {
            $io->error('Lance cette commande dans un terminal interactif pour saisir le mot de passe.');
            return Command::INVALID;
        }

        $prompt = (new Question('Mot de passe (15 caractères minimum)'))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false);
        $confirmation = (new Question('Confirme le mot de passe'))->setHidden(true)->setHiddenFallback(false)->setTrimmable(false);
        $password = rtrim($io->askQuestion($prompt) ?? '', "\r\n");
        $repeatedPassword = rtrim($io->askQuestion($confirmation) ?? '', "\r\n");
        if ($password !== $repeatedPassword) {
            $io->error('Les mots de passe doivent correspondre.');
            return Command::INVALID;
        }

        try {
            $username = $this->users->create($input->getArgument('username'), $password);
        } catch (DomainException $error) {
            $io->error($error->getMessage());
            return Command::INVALID;
        }

        $io->success('Compte créé pour '.$username.'.');

        return Command::SUCCESS;
    }
}
