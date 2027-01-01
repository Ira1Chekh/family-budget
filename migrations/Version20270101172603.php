<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270101172603 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE accounts_projection ADD owners JSONB DEFAULT NULL');
        $this->addSql('UPDATE accounts_projection SET owners = jsonb_build_array(owner)');
        $this->addSql('ALTER TABLE accounts_projection ALTER owners SET NOT NULL');
        $this->addSql('DROP INDEX idx_accounts_projection_owner');
        $this->addSql('ALTER TABLE accounts_projection DROP owner');
        $this->addSql('CREATE INDEX idx_accounts_projection_owners ON accounts_projection USING GIN (owners)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE accounts_projection ADD owner TEXT DEFAULT NULL');
        $this->addSql('UPDATE accounts_projection SET owner = owners->>0');
        $this->addSql('ALTER TABLE accounts_projection ALTER owner SET NOT NULL');
        $this->addSql('DROP INDEX idx_accounts_projection_owners');
        $this->addSql('ALTER TABLE accounts_projection DROP owners');
        $this->addSql('CREATE INDEX idx_accounts_projection_owner ON accounts_projection (owner)');
    }
}
