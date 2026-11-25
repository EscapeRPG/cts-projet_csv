<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261123120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Enregistre la ventilation des relevés Astikoto par portique et type de lavage.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE releve_journalier ADD ventilation_lavages JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE releve_journalier DROP ventilation_lavages');
    }
}
