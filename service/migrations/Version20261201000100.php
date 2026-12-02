<?php
declare(strict_types=1);

namespace DailyPass\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create subscribers and subscription notifications.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE subscribers (
                subscriber_id TEXT PRIMARY KEY,
                state TEXT NOT NULL CHECK (state IN ('PENDING','ACTIVE','INACTIVE','SUSPENDED')),
                generation BIGINT NOT NULL CHECK (generation >= 0),
                intent_since TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_unregistered_at TIMESTAMPTZ,
                carrier_action TEXT CHECK (carrier_action IN ('0','1')),
                carrier_attempts INTEGER NOT NULL DEFAULT 0 CHECK (carrier_attempts >= 0),
                last_carrier_code TEXT,
                next_retry_at TIMESTAMPTZ,
                CHECK (carrier_action <> '1' OR state = 'PENDING'),
                CHECK (carrier_action <> '0' OR state = 'INACTIVE'),
                CHECK (next_retry_at IS NULL OR carrier_action IS NOT NULL)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE INDEX subscriber_retry_due ON subscribers (next_retry_at)
                WHERE next_retry_at IS NOT NULL
            SQL);

        $this->addSql(<<<'SQL'
            -- The contract supplies no event ID. The stable fields identify an exact state notification.
            CREATE TABLE subscription_events (
                subscriber_id text NOT NULL,
                status text NOT NULL CHECK (status IN ('REGISTERED','UNREGISTERED')),
                occurred_at timestamptz NOT NULL,
                PRIMARY KEY (subscriber_id,status,occurred_at)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE subscription_events');
        $this->addSql('DROP TABLE subscribers');
    }
}
