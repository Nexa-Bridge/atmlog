<?php
// =====================================================
// mes_colis.php : liste des colis du livreur
// =====================================================

// DEBUG si besoin
// ini_set('display_errors', 1);
// ini_set('display_startup_errors', 1);
// error_reporting(E_ALL);

session_start();

if (empty($_SESSION['livreur_user']) && empty($_SESSION['tracking_user'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config.php';

if (!function_exists('h')) {
    function h($s) { return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

$pdo = getPDO();

$livreurId   = (int)($_SESSION['livreur_user']['id'] ?? ($_SESSION['tracking_user']['id'] ?? 0));
$livreurName = $_SESSION['livreur_user']['login'] ?? ($_SESSION['tracking_user']['login'] ?? 'Livreur');

// -----------------------------------------------------
// 1) STATISTIQUES (mêmes que sur index)
// -----------------------------------------------------
$todayTotal       = 0;
$todayDelivered   = 0;
$inProgressTotal  = 0;
$inProgressMe     = 0;

try {
    if ($livreurId > 0) {
        $sqlToday = "
            SELECT COUNT(DISTINCT fk_expedition)
            FROM tx_expedition_historique
            WHERE user_id = :uid
              AND DATE(date_heure) = CURDATE()
        ";
        $stmtToday = $pdo->prepare($sqlToday);
        $stmtToday->execute([':uid' => $livreurId]);
        $todayTotal = (int)$stmtToday->fetchColumn();

        $sqlDeliv = "
            SELECT COUNT(DISTINCT h.fk_expedition)
            FROM tx_expedition_historique h
            JOIN tx_statut_type st ON st.id = h.statut_id
            WHERE h.user_id = :uid
              AND st.code = 'LIVRE'
              AND DATE(h.date_heure) = CURDATE()
        ";
        $stmtDeliv = $pdo->prepare($sqlDeliv);
        $stmtDeliv->execute([':uid' => $livreurId]);
        $todayDelivered = (int)$stmtDeliv->fetchColumn();

        $sqlInProgMe = "
            SELECT COUNT(DISTINCT t.fk_expedition)
            FROM tx_expedition_tracking t
            JOIN tx_statut_type st ON st.id = t.statut_actuel_id
            WHERE st.code = 'EN_LIV'
              AND EXISTS (
                  SELECT 1
                  FROM tx_expedition_historique h
                  WHERE h.fk_expedition = t.fk_expedition
                    AND h.user_id = :uid
              )
        ";
        $stmtInProgMe = $pdo->prepare($sqlInProgMe);
        $stmtInProgMe->execute([':uid' => $livreurId]);
        $inProgressMe = (int)$stmtInProgMe->fetchColumn();
    }

    $sqlInProgTotal = "
        SELECT COUNT(*)
        FROM tx_expedition_tracking t
        JOIN tx_statut_type st ON st.id = t.statut_actuel_id
        WHERE st.code = 'EN_LIV'
    ";
    $inProgressTotal = (int)$pdo->query($sqlInProgTotal)->fetchColumn();

} catch (Exception $e) {
    // silencieux
}

// -----------------------------------------------------
// 2) LISTES : EN COURS & LIVRÉS
// -----------------------------------------------------
$enCoursList = [];
$livresList  = [];

if ($livreurId > 0) {
    // En cours de livraison
    $sqlEnCours = "
        SELECT
            e.rowid,
            e.ref,
            t.tracking_number,
            t.date_statut_actuel,
            s.nom   AS dest_nom,
            s.town  AS dest_ville,
            s.zip   AS dest_cp
        FROM tx_expedition_tracking t
        JOIN tx_statut_type st ON st.id = t.statut_actuel_id
        JOIN llx_expedition e  ON e.rowid = t.fk_expedition
        LEFT JOIN llx_societe s ON s.rowid = e.fk_soc
        WHERE st.code = 'EN_LIV'
          AND EXISTS (
              SELECT 1 FROM tx_expedition_historique h
              WHERE h.fk_expedition = t.fk_expedition
                AND h.user_id = :uid
          )
        ORDER BY t.date_statut_actuel DESC
    ";
    $stmtEnCours = $pdo->prepare($sqlEnCours);
    $stmtEnCours->execute([':uid' => $livreurId]);
    $enCoursList = $stmtEnCours->fetchAll();

    // Colis livrés
    $sqlLivres = "
        SELECT
            e.rowid,
            e.ref,
            t.tracking_number,
            t.date_statut_actuel,
            s.nom   AS dest_nom,
            s.town  AS dest_ville,
            s.zip   AS dest_cp
        FROM tx_expedition_tracking t
        JOIN tx_statut_type st ON st.id = t.statut_actuel_id
        JOIN llx_expedition e  ON e.rowid = t.fk_expedition
        LEFT JOIN llx_societe s ON s.rowid = e.fk_soc
        WHERE st.code = 'LIVRE'
          AND EXISTS (
              SELECT 1 FROM tx_expedition_historique h
              WHERE h.fk_expedition = t.fk_expedition
                AND h.user_id = :uid
          )
        ORDER BY t.date_statut_actuel DESC
    ";
    $stmtLivres = $pdo->prepare($sqlLivres);
    $stmtLivres->execute([':uid' => $livreurId]);
    $livresList = $stmtLivres->fetchAll();
}

?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Mes colis</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <!-- Bootstrap + icônes -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">

    <style>
        body { background:#f4f5f7; font-family: system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif; }
        .livreur-header { background:#222; color:#fff; padding:10px 15px; display:flex; justify-content:space-between; align-items:center; }
        .livreur-header .title { font-size:16px; font-weight:600; display:flex; align-items:center; gap:6px; }
        .livreur-header .user { font-size:13px; text-align:right; }
        .main-container { max-width:600px; margin:10px auto 20px; padding:0 10px 20px; }
        .card { border-radius:12px; }
        .stat-card { border-radius:12px; padding:10px 12px; background:#fff; box-shadow:0 1px 4px rgba(0,0,0,.06); }
        .stat-label { font-size:11px; text-transform:uppercase; letter-spacing:.08em; color:#777; }
        .stat-value { font-size:20px; font-weight:700; }
        .stat-sub { font-size:12px; color:#999; }
        .section-title { font-size:11px; text-transform:uppercase; letter-spacing:.06em; color:#777; }
        .list-colis-item { padding:8px 0; border-bottom:1px solid #eee; font-size:13px; }
        .list-colis-item:last-child { border-bottom:none; }
        .code-badge { font-family:monospace; font-size:12px; }
    </style>
</head>
<body>

<div class="livreur-header">
    <div class="title">
        <i class="bi bi-list-check"></i> Mes colis
    </div>
    <div class="d-flex align-items-center gap-2">
        <a href="index.php" class="btn btn-outline-light btn-sm">
            <i class="bi bi-house-door"></i>
        </a>
        <div class="user">
            <div><?= h($livreurName) ?></div>
            <div style="font-size:11px;opacity:.8;">Vue globale</div>
        </div>
    </div>
</div>

<div class="main-container">

    <!-- Bandeau stats -->
    <div class="row g-2 mt-3">
        <div class="col-4">
            <div class="stat-card text-center">
                <div class="stat-label">Colis du jour</div>
                <div class="stat-value"><?= $todayTotal ?></div>
                <div class="stat-sub">actions</div>
            </div>
        </div>
        <div class="col-4">
            <div class="stat-card text-center">
                <div class="stat-label">Livrés aujourd'hui</div>
                <div class="stat-value"><?= $todayDelivered ?></div>
                <div class="stat-sub">par toi</div>
            </div>
        </div>
        <div class="col-4">
            <div class="stat-card text-center">
                <div class="stat-label">En cours</div>
                <div class="stat-value"><?= $inProgressMe ?></div>
                <div class="stat-sub">sur <?= $inProgressTotal ?></div>
            </div>
        </div>
    </div>

    <!-- En cours de livraison -->
    <div class="card shadow-sm mt-3" id="en-cours">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <div class="section-title">Colis en cours de livraison</div>
                <span class="badge bg-warning text-dark">
                    <?= count($enCoursList) ?> en cours
                </span>
            </div>

            <?php if (empty($enCoursList)): ?>
                <p class="small text-muted mb-0">Aucun colis en cours pour l’instant.</p>
            <?php else: ?>
                <?php foreach ($enCoursList as $row): ?>
                    <div class="list-colis-item d-flex justify-content-between align-items-center">
                        <div>
                            <div class="code-badge"><?= h($row['tracking_number'] ?: $row['ref']) ?></div>
                            <div><?= h($row['dest_nom'] ?? '-') ?></div>
                            <div class="text-muted small">
                                <?= h($row['dest_cp'] ?? '') ?> <?= h($row['dest_ville'] ?? '') ?>
                            </div>
                        </div>
                        <div class="text-end">
                            <div class="small text-muted">
                                <?= h(substr($row['date_statut_actuel'], 0, 16)) ?>
                            </div>
                            <a href="livreur.php?code=<?= urlencode($row['tracking_number'] ?: $row['ref']) ?>"
                               class="btn btn-sm btn-outline-primary mt-1">
                                Ouvrir
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- Colis livrés -->
    <div class="card shadow-sm mt-3 mb-4" id="livres">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <div class="section-title">Colis livrés</div>
                <span class="badge bg-success">
                    <?= count($livresList) ?> livrés
                </span>
            </div>

            <?php if (empty($livresList)): ?>
                <p class="small text-muted mb-0">Aucun colis livré pour l’instant.</p>
            <?php else: ?>
                <?php foreach ($livresList as $row): ?>
                    <div class="list-colis-item d-flex justify-content-between align-items-center">
                        <div>
                            <div class="code-badge"><?= h($row['tracking_number'] ?: $row['ref']) ?></div>
                            <div><?= h($row['dest_nom'] ?? '-') ?></div>
                            <div class="text-muted small">
                                <?= h($row['dest_cp'] ?? '') ?> <?= h($row['dest_ville'] ?? '') ?>
                            </div>
                        </div>
                        <div class="text-end">
                            <div class="small text-muted">
                                <?= h(substr($row['date_statut_actuel'], 0, 16)) ?>
                            </div>
                            <a href="livreur.php?code=<?= urlencode($row['tracking_number'] ?: $row['ref']) ?>"
                               class="btn btn-sm btn-outline-success mt-1">
                                Voir
                            </a>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
