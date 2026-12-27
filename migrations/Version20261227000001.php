<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Links that open an HTML file as a page';
    }

    public function up(Schema $schema): void
    {
        // Every link there is stays a download.
        $this->addSql('ALTER TABLE shares ADD COLUMN as_page boolean NOT NULL DEFAULT false');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shares DROP COLUMN as_page');
    }
}
