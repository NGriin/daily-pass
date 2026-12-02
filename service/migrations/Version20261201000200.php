<?php
declare(strict_types=1);

namespace DailyPass\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create billing days, attempts, throttle and run requests.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE billing_days (
                subscriber_id text NOT NULL REFERENCES subscribers(subscriber_id),
                billing_day date NOT NULL,
                generation bigint NOT NULL,
                external_trx_id text NOT NULL UNIQUE,
                amount numeric NOT NULL CHECK (amount > 0 AND scale(amount) = 2),
                currency text NOT NULL CHECK (currency = 'XTS'),
                status text NOT NULL DEFAULT 'RETRY'
                    CHECK (status IN ('RETRY','PAID','SUSPENDED','REVIEW','EXHAUSTED')),
                attempt_count integer NOT NULL DEFAULT 0 CHECK (attempt_count BETWEEN 0 AND 3),
                next_attempt_at timestamptz,
                reference_id text,
                PRIMARY KEY (subscriber_id, billing_day)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE INDEX billing_days_due
                ON billing_days (billing_day, next_attempt_at) WHERE status = 'RETRY'
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE billing_attempts (
                external_trx_id text NOT NULL REFERENCES billing_days(external_trx_id),
                attempt_no integer NOT NULL CHECK (attempt_no BETWEEN 1 AND 3),
                started_at timestamptz NOT NULL DEFAULT now(),
                finished_at timestamptz,
                status_code text NOT NULL DEFAULT 'UNKNOWN',
                reference_id text,
                PRIMARY KEY (external_trx_id, attempt_no)
            )
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE billing_throttle (
                singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
                until_at timestamptz NOT NULL
            )
            SQL);

        $this->addSql(<<<'SQL'
            -- A manual start is durable. The worker finishes the scan after a crash or a carrier throttle.
            CREATE TABLE billing_runs (
                billing_day date PRIMARY KEY,
                request_no bigint NOT NULL DEFAULT 1,
                pending boolean NOT NULL DEFAULT true
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE billing_runs');
        $this->addSql('DROP TABLE billing_throttle');
        $this->addSql('DROP TABLE billing_attempts');
        $this->addSql('DROP TABLE billing_days');
    }
}
