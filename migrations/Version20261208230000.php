<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create idempotency_keys table for Idempotency-Key on POST account';
    }

    public function up(Schema $schema): void
    {
        // PRIMARY KEY on key: concurrent retries cannot both reserve the same key.
        // account_id is NULL while the first request is still running.
        $this->addSql(
            'CREATE TABLE idempotency_keys (
                key VARCHAR(255) NOT NULL,
                request_hash CHAR(64) NOT NULL,
                account_id UUID DEFAULT NULL,
                created_at TIMESTAMP(0) WITH TIME ZONE DEFAULT CURRENT_TIMESTAMP NOT NULL,
                PRIMARY KEY (key)
            )'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE idempotency_keys');
    }
}
