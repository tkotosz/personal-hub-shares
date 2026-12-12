<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Share links, and the Messenger tables (outbox and failed messages)';
    }

    public function up(Schema $schema): void
    {
        // One public link to one file of the files service. `created_by` is the caller that
        // made it: `owner`, or a service's name.
        $this->addSql(<<<'SQL'
            CREATE TABLE shares (
                id uuid PRIMARY KEY,
                token text NOT NULL UNIQUE,
                file_id text NOT NULL,
                file_name text NOT NULL,
                created_by text NOT NULL,
                created_at timestamptz NOT NULL,
                expires_at timestamptz NULL,
                revoked_at timestamptz NULL,
                views integer NOT NULL DEFAULT 0,
                last_viewed_at timestamptz NULL
            )
            SQL);
        $this->addSql('CREATE INDEX shares_file ON shares (file_id)');
        // Messenger's Doctrine transport: the `outbox` and `failed` queues.
        $this->addSql(<<<'SQL'
            CREATE TABLE messenger_messages (
                id bigserial PRIMARY KEY,
                body text NOT NULL,
                headers text NOT NULL,
                queue_name varchar(190) NOT NULL,
                created_at timestamp(0) NOT NULL,
                available_at timestamp(0) NOT NULL,
                delivered_at timestamp(0) NULL
            )
            SQL);
        $this->addSql('CREATE INDEX messenger_messages_queue ON messenger_messages (queue_name, available_at, delivered_at, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE messenger_messages');
        $this->addSql('DROP TABLE shares');
    }
}
