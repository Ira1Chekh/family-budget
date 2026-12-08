<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261208192228 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create accounts_projection table for Account aggregate projection';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE accounts_projection (account_id UUID NOT NULL, owner TEXT NOT NULL, balance NUMERIC(20, 4) NOT NULL DEFAULT 0, created_date TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, last_sequence_number BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (account_id))');
        // индекс по sequence для быстрой проверки "не отстали ли мы" / сортировки
        $this->addSql(
            'CREATE INDEX idx_accounts_projection_seq ON accounts_projection (last_sequence_number)'
        );

        // индекс по owner, если планируешь искать по владельцу
        $this->addSql(
            'CREATE INDEX idx_accounts_projection_owner ON accounts_projection (owner)'
        );
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE accounts_projection');
    }
}
