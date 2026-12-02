<?php
declare(strict_types=1);

namespace DailyPass\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000300 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the durable SMS outbox.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE sms_outbox (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                event_key text NOT NULL UNIQUE,
                subscriber_id text NOT NULL REFERENCES subscribers(subscriber_id),
                message text NOT NULL,
                attempts integer NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 5),
                due_at timestamptz NOT NULL DEFAULT now(),
                sent_at timestamptz,
                failed_at timestamptz,
                last_code text
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE INDEX sms_ready ON sms_outbox(due_at, id) WHERE sent_at IS NULL AND failed_at IS NULL AND attempts < 5
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE sms_outbox');
    }
}
