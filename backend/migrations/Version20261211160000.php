<?php
declare(strict_types=1);

namespace Atelier\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Créer ou adopter les tables des comptes web et de limitation des connexions.';
    }

    public function up(Schema $schema): void
    {
        // Existing installations may already have these tables from the PostgreSQL init script.
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS web_users (
                id integer GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                username varchar(64) NOT NULL UNIQUE,
                password_hash text NOT NULL
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS web_login_limit (
                singleton boolean PRIMARY KEY CHECK (singleton),
                attempts integer NOT NULL DEFAULT 0,
                expires_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $this->addSql('INSERT INTO web_login_limit (singleton) VALUES (true) ON CONFLICT (singleton) DO NOTHING');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Cette migration adopte aussi les tables existantes. Les supprimer effacerait les comptes web.');
    }
}
