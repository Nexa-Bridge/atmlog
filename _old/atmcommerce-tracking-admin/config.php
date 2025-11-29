<?php
// config.php - connexion à la base Dolibarr sur OVH

// ⚠️ Idéalement, ces infos devraient être dans des variables d'environnement.
// Pour l'instant, on les laisse ici pour compatibilité avec l'existant.
define('DB_HOST', 'atmcomxerp.mysql.db');
define('DB_NAME', 'atmcomxerp');
define('DB_USER', 'atmcomxerp');
define('DB_PASS', 'Atmcom2023');
define('NOTIF_FROM_EMAIL', 'contact@atmcommerce.com');
define('NOTIF_FROM_NAME',  'ATM Commerce');
define('TRACKING_PUBLIC_BASE_URL', 'https://tracking.atmcommerce.com');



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
function h(?string $s): string {
    return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Redirection HTTP simple avec petite protection anti header injection
 */
function redirect(string $url): void {
    // Empêche l'injection d'en-têtes
    $url = str_replace(["\r", "\n"], '', $url);

    header('Location: ' . $url);
    exit;
}

/**
 * Retourne le dernier livreur ayant agi sur l'expédition
 * (via tx_expedition_historique.user_id)
 */
function getLastLivreurForExp(PDO $pdo, int $expId): ?array
{
    $sql = "
        SELECT u.rowid, u.firstname, u.lastname
        FROM tx_expedition_historique h
        JOIN llx_user u ON u.rowid = h.user_id
        WHERE h.fk_expedition = :exp
          AND h.user_id IS NOT NULL
        ORDER BY h.date_heure DESC
        LIMIT 1
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':exp' => $expId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}
