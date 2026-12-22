<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Belege aus Mails (Mail-Dienst) und Schlüssel für den Mail-Dienst';
    }

    public function up(Schema $schema): void
    {
        $opts = 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB';
        $this->addSql("CREATE TABLE agent_token (
            id INT AUTO_INCREMENT NOT NULL,
            name VARCHAR(60) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            created_at DATETIME NOT NULL,
            last_used_at DATETIME DEFAULT NULL,
            revoked_at DATETIME DEFAULT NULL,
            UNIQUE INDEX uniq_agent_token_hash (token_hash),
            PRIMARY KEY (id)
        ) $opts");
        $this->addSql("CREATE TABLE receipt (
            id INT AUTO_INCREMENT NOT NULL,
            mail_hash CHAR(64) NOT NULL,
            umsatz_id INT DEFAULT NULL,
            status VARCHAR(10) NOT NULL,
            confidence SMALLINT NOT NULL,
            kind VARCHAR(12) NOT NULL,
            merchant VARCHAR(120) NOT NULL,
            order_no VARCHAR(60) DEFAULT NULL,
            invoice_no VARCHAR(60) DEFAULT NULL,
            contract_no VARCHAR(60) DEFAULT NULL,
            doc_date DATE DEFAULT NULL,
            total DECIMAL(12, 2) DEFAULT NULL,
            currency CHAR(3) NOT NULL,
            payment_method VARCHAR(30) DEFAULT NULL,
            period_from DATE DEFAULT NULL,
            period_to DATE DEFAULT NULL,
            term VARCHAR(60) DEFAULT NULL,
            cancel_notice VARCHAR(60) DEFAULT NULL,
            url VARCHAR(255) DEFAULT NULL,
            subject VARCHAR(200) NOT NULL,
            sender VARCHAR(120) NOT NULL,
            mail_date DATETIME DEFAULT NULL,
            items LONGTEXT NOT NULL,
            search_text TEXT NOT NULL,
            source VARCHAR(40) NOT NULL,
            pdf_file VARCHAR(80) DEFAULT NULL,
            pdf_name VARCHAR(120) DEFAULT NULL,
            pdf_size INT DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_receipt_mail (mail_hash),
            INDEX idx_receipt_umsatz (umsatz_id),
            INDEX idx_receipt_status (status),
            PRIMARY KEY (id)
        ) $opts");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE receipt');
        $this->addSql('DROP TABLE agent_token');
    }
}
