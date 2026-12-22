<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261212212559 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create budgets_projection table for CategoryBudget aggregate projection';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE budgets_projection (period TEXT NOT NULL, budget_id UUID NOT NULL, limit_amount NUMERIC(20, 4) NOT NULL, spent_amount NUMERIC(20, 4) DEFAULT 0 NOT NULL, is_exceeded BOOLEAN DEFAULT false NOT NULL, last_sequence_number BIGINT NOT NULL, PRIMARY KEY (period))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_887EE87836ABA6B8 ON budgets_projection (budget_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE budgets_projection');
    }
}
