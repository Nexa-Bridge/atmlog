<?php
// config.php - connexion à la base Dolibarr sur OVH

define('DB_HOST', 'atmcomxerp.mysql.db');
define('DB_NAME', 'atmcomxerp');
define('DB_USER', 'atmcomxerp');
define('DB_PASS', 'Atmcom2023');

function getPDO(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ];
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    }
    return $pdo;
}

function h(?string $s): string {
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

function redirect(string $url) {
    header('Location: ' . $url);
    exit;
}