<?php
declare(strict_types=1);

/**
 * Simple DB helper for Orion Tourism.
 * Update ORION_DB_* env vars if your credentials differ.
 */
function orion_pdo(): ?PDO
{
    $host = getenv('ORION_DB_HOST') ?: 'localhost';
    $dbName = getenv('ORION_DB_NAME') ?: 'orion_tourism';
    $user = getenv('ORION_DB_USER') ?: 'root';
    $pass = getenv('ORION_DB_PASS') ?: '';

    $dsn = "mysql:host={$host};dbname={$dbName};charset=utf8mb4";

    try {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        orion_apply_schema_patches($pdo);
        return $pdo;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Lightweight ALTERs for existing installs (safe to run each request; no-op when applied).
 */
function orion_apply_schema_patches(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $has = $pdo->query("SHOW COLUMNS FROM attractions LIKE 'contact_number'")->fetch();
        if ($has === false) {
            $pdo->exec(
                "ALTER TABLE attractions ADD COLUMN contact_number VARCHAR(80) NOT NULL DEFAULT ''"
            );
        }
    } catch (Throwable $e) {
        // Table missing or permission issue; ignore.
    }
}

