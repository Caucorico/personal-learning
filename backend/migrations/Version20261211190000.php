<?php
declare(strict_types=1);

namespace Atelier\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Stocker les connexions aux fournisseurs et le catalogue des modèles.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE model_connections (
                id varchar(32) PRIMARY KEY,
                provider varchar(16) NOT NULL CHECK (provider IN ('openai', 'anthropic', 'mistral')),
                name varchar(80) NOT NULL,
                encrypted_key text NOT NULL
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE catalog_models (
                id varchar(260) PRIMARY KEY,
                connection_id varchar(32) NOT NULL REFERENCES model_connections(id),
                name varchar(200) NOT NULL,
                context integer NOT NULL CHECK (context BETWEEN 2 AND 16000000),
                output integer NOT NULL CHECK (output > 0 AND output < context),
                input_rate bigint NOT NULL CHECK (input_rate > 0),
                output_rate bigint NOT NULL CHECK (output_rate > 0),
                supports_tools boolean NOT NULL,
                enabled boolean NOT NULL,
                UNIQUE (connection_id, name)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Les connexions et le catalogue des modèles contiennent la configuration de l’atelier.');
    }
}
