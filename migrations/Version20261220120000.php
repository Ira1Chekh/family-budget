<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lab 6, Task 3: the per-period budgets_projection is replaced by category_budgets_projection,
 * keyed by (category_id, period). Old rows are not copied: the new table is rebuilt from the event
 * stream (bin/console app:category-budgets:rebuild-projection), legacy events land in "Uncategorized".
 */
final class Version20261220120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Replace budgets_projection with category_budgets_projection keyed by (category_id, period)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE budgets_projection');
        $this->addSql('CREATE TABLE category_budgets_projection (period TEXT NOT NULL, category_id UUID NOT NULL, limit_amount NUMERIC(20, 4) NOT NULL, spent_amount NUMERIC(20, 4) DEFAULT 0 NOT NULL, is_exceeded BOOLEAN DEFAULT false NOT NULL, last_sequence_number BIGINT NOT NULL, PRIMARY KEY (category_id, period))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE category_budgets_projection');
        $this->addSql('CREATE TABLE budgets_projection (period TEXT NOT NULL, budget_id UUID NOT NULL, limit_amount NUMERIC(20, 4) NOT NULL, spent_amount NUMERIC(20, 4) DEFAULT 0 NOT NULL, is_exceeded BOOLEAN DEFAULT false NOT NULL, last_sequence_number BIGINT NOT NULL, PRIMARY KEY (period))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_887EE87836ABA6B8 ON budgets_projection (budget_id)');
    }
}
