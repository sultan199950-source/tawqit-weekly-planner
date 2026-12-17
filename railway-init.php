<?php
$host = getenv('DB_HOST') ?: '127.0.0.1';
$name = preg_replace('/[^A-Za-z0-9_]/', '_', getenv('DB_NAME') ?: 'app');
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') ?: '';
for ($i = 0; $i < 30; $i++) {
  try {
    $pdo = new PDO("mysql:host=$host;port=3306;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `$name`");
    $sql = file_get_contents(__DIR__ . '/schema.sql');
    $sql = preg_replace('/CREATE DATABASE[^;]+;/i', '', $sql);
    $sql = preg_replace('/^\s*USE\s+[^;]+;/im', '', $sql);
    $pdo->exec($sql);
    fwrite(STDOUT, "Database $name initialized\n");
    exit(0);
  } catch (Throwable $e) {
    fwrite(STDERR, 'DB init retry: ' . $e->getMessage() . "\n");
    sleep(2);
  }
}
fwrite(STDERR, "DB init failed\n");
