<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261204082311 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE event ADD price_cents INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE registration ADD expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE registration ADD stripe_session_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE registration ADD checkout_url TEXT DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_registration_stripe_session ON registration (stripe_session_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE event DROP price_cents');
        $this->addSql('DROP INDEX idx_registration_stripe_session');
        $this->addSql('ALTER TABLE registration DROP expires_at');
        $this->addSql('ALTER TABLE registration DROP stripe_session_id');
        $this->addSql('ALTER TABLE registration DROP checkout_url');
    }
}
