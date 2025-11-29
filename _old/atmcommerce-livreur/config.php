<?php
// config.php - connexion à la base Dolibarr (même config que tracking-admin)

// ⚠️ Idéalement, ces infos devraient être dans des variables d'environnement.
// Pour l'instant, on les laisse ici pour compatibilité avec l'existant.
define('DB_HOST', 'atmcomxerp.mysql.db');
define('DB_NAME', 'atmcomxerp');
define('DB_USER', 'atmcomxerp');
define('DB_PASS', 'Atmcom2023');

define('NOTIF_FROM_EMAIL', 'contact@atmcommerce.com');
define('NOTIF_FROM_NAME',  'ATM Commerce');

define('TRACKING_ADMIN_BASE_URL', 'https://www.atmcommerce.com/tracking-admin');
define('TRACKING_UPLOADS_DIR', '/home/atmcomx/www/tracking-admin/uploads');
define('TRACKING_UPLOADS_URL', TRACKING_ADMIN_BASE_URL . '/uploads');

if (!defined('TRACKING_PUBLIC_BASE_URL')) {
    define('TRACKING_PUBLIC_BASE_URL', 'https://tracking.atmcommerce.com');

}

// URL du back-office tracking-admin (admin + uploads déjà existants)
if (!defined('TRACKING_ADMIN_BASE_URL')) {
    define('TRACKING_ADMIN_BASE_URL', 'https://www.atmcommerce.com/tracking-admin');
}

// Dossier UPLOADS partagé avec tracking-admin
// (chemin PHYSIQUE sur le serveur)
if (!defined('TRACKING_UPLOADS_DIR')) {
    define('TRACKING_UPLOADS_DIR', '/home/atmcomx/www/tracking-admin/uploads');
}

// URL publique qui pointe sur le même dossier
if (!defined('TRACKING_UPLOADS_URL')) {
    define('TRACKING_UPLOADS_URL', TRACKING_ADMIN_BASE_URL . '/uploads');
}

/**
 * Retourne une instance PDO unique (singleton)
 */
function getPDO(): PDO {
    static $pdo = null;

    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false, // vraies requêtes préparées
        ];

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            // On log l'erreur côté serveur (logs PHP / OVH)
            error_log('Erreur connexion PDO: ' . $e->getMessage());

            // Réponse générique côté navigateur (sans détails sensibles)
            http_response_code(500);
            exit('Erreur de connexion à la base de données.');
        }
    }

    return $pdo;
}

/**
 * Échappe une chaîne pour l'affichage HTML
 */
if (!function_exists('h')) {
    function h(?string $s): string {
        return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
    }
}

/**
 * Redirection HTTP simple avec petite protection anti header injection
 */
if (!function_exists('redirect')) {
    function redirect(string $url): void {
        // Empêche l'injection d'en-têtes
        $url = str_replace(["\r", "\n"], '', $url);

        header('Location: ' . $url);
        exit;
    }
}
