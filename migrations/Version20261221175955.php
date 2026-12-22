<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lab 6, Task 5: transactions get a category. Rows recorded before categories existed go to the system
 * "Uncategorized" category, the same routing the event store applies when it reads legacy TransactionRecorded events.
 */
final class Version20261221175955 extends AbstractMigration
{
    // Copy of CategoryId::UNCATEGORIZED: a migration must not change when application code does
    private const string UNCATEGORIZED = '00000000-0000-4000-8000-000000000000';

    public function getDescription(): string
    {
        return 'Add category_id to transactions_projection, unique category names';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE UNIQUE INDEX UNIQ_218A882E5E237E06 ON categories_projection (name)');

        // The default only fills existing rows; new rows must always name their category
        $this->addSql(sprintf("ALTER TABLE transactions_projection ADD category_id UUID DEFAULT '%s' NOT NULL", self::UNCATEGORIZED));
        $this->addSql('ALTER TABLE transactions_projection ALTER category_id DROP DEFAULT');

        $this->addSql('ALTER TABLE transactions_projection RENAME COLUMN reference TO description');
        $this->addSql('ALTER TABLE transactions_projection RENAME COLUMN created_date TO occurred_at');
        $this->addSql('CREATE INDEX idx_transactions_projection_account_category ON transactions_projection (account_id, category_id, occurred_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_transactions_projection_account_category');
        $this->addSql('ALTER TABLE transactions_projection RENAME COLUMN occurred_at TO created_date');
        $this->addSql('ALTER TABLE transactions_projection RENAME COLUMN description TO reference');
        $this->addSql('ALTER TABLE transactions_projection DROP category_id');
        $this->addSql('DROP INDEX UNIQ_218A882E5E237E06');
    }
}
