<?php
/**
 * Gruppenabstimmungen
 * Lizenz: AGPL-3.0, siehe LICENSE.
 */
declare(strict_types=1);

function migrate_1_23_1(PDO $pdo, string $prefix, string $configPath): array
{
    $schema = <<<'SQL'
CREATE TABLE IF NOT EXISTS `{PREFIX}register_polls` (
    poll_id INT NOT NULL AUTO_INCREMENT,
    token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    title VARCHAR(120) NOT NULL,
    options_json JSON NOT NULL,
    groups_json JSON NOT NULL,
    expires_at DATETIME NOT NULL COMMENT 'UTC',
    PRIMARY KEY (poll_id),
    UNIQUE KEY (token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{PREFIX}register_poll_votes` (
    poll_id INT NOT NULL,
    member_id INT NOT NULL,
    group_id INT NOT NULL,
    choices_json JSON NOT NULL,
    PRIMARY KEY (poll_id, member_id),
    FOREIGN KEY (poll_id) REFERENCES `{PREFIX}register_polls` (poll_id) ON DELETE CASCADE,
    FOREIGN KEY (member_id) REFERENCES `{PREFIX}members` (member_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SQL;
    foreach (explode(';', $schema) as $statement) {
        if (trim($statement) !== '') {
            $pdo->exec(str_replace('{PREFIX}', $prefix, $statement));
        }
    }
    return ['log' => ['Tabellen für Gruppenabstimmungen angelegt.'], 'warnings' => []];
}
