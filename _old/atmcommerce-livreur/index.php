<?php
// =====================================================
// index.php : Accueil interface livreur (mobile)
// =====================================================

// DEBUG si besoin
// ini_set('display_errors', 1);
// ini_set('display_startup_errors', 1);
// error_reporting(E_ALL);

session_start();

// Sécurité : compte livreur ou admin tracking connecté
if (empty($_SESSION['livreur_user']) && empty($_SESSION['tracking_user'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config.php';

if (!function_exists('h')) {
    function h($s) { return htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8'); }
}

$pdo = getPDO();

// Infos livreur
$livreurId   = (int)($_SESSION['livreur_user']['id'] ?? ($_SESSION['tracking_user']['id'] ?? 0));
$livreurName = $_SESSION['livreur_user']['login'] ?? ($_SESSION['tracking_user']['login'] ?? 'Livreur');

// -----------------------------------------------------
// 1) STATISTIQUES
// -----------------------------------------------------
$todayTotal       = 0; // colis touchés aujourd’hui (au moins une action)
$todayDelivered   = 0; // colis livrés aujourd’hui par ce livreur
$inProgressTotal  = 0; // colis EN_LIV global
$inProgressMe     = 0; // colis EN_LIV liés à ce livreur

try {
    // Colis touchés aujourd'hui par ce livreur (toute action)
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
    }

    // Colis livrés aujourd'hui par ce livreur
    if ($livreurId > 0) {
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
    }

    // Colis EN_LIV (total)
    $sqlInProgTotal = "
        SELECT COUNT(*)
        FROM tx_expedition_tracking t
        JOIN tx_statut_type st ON st.id = t.statut_actuel_id
        WHERE st.code = 'EN_LIV'
    ";
    $inProgressTotal = (int)$pdo->query($sqlInProgTotal)->fetchColumn();

    // Colis EN_LIV associés à ce livreur
    if ($livreurId > 0) {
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

} catch (Exception $e) {
    // On ne casse pas la page si souci de stats
}

// -----------------------------------------------------
// 2) LISTES RAPIDES : EN COURS & DERNIERS LIVRÉS
// -----------------------------------------------------
$enCoursList = [];
$livresList  = [];

if ($livreurId > 0) {
    // Colis EN_LIV pour ce livreur (max 5)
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
        LIMIT 5
    ";
    $stmtEnCours = $pdo->prepare($sqlEnCours);
    $stmtEnCours->execute([':uid' => $livreurId]);
    $enCoursList = $stmtEnCours->fetchAll();

    // Derniers colis livrés par ce livreur (max 5)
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
        LIMIT 5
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
    <title>Accueil livreur</title>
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
        .small-label { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:#777; }
        .list-colis-item { padding:8px 0; border-bottom:1px solid #eee; font-size:13px; }
        .list-colis-item:last-child { border-bottom:none; }
        .code-badge { font-family:monospace; font-size:12px; }
    </style>
</head>
<body>

<div class="livreur-header">
    <div class="title">
        <i class="bi bi-truck"></i> Accueil livreur
    </div>
    <div class="d-flex align-items-center gap-2">
        <a href="mes_colis.php" class="btn btn-outline-light btn-sm">
            <i class="bi bi-list-check"></i>
        </a>
        <div class="user">
            <div><?= h($livreurName) ?></div>
            <div style="font-size:11px;opacity:.8;">Interface mobile</div>
        </div>
    </div>
</div>

<div class="main-container">

    <!-- Bandeau stats : 3 carrés -->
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

    <!-- Recherche / scan -->
    <div class="card shadow-sm mt-3">
        <div class="card-body">
            <h1 class="h6 mb-2 text-center">Scanner / saisir un colis</h1>
            <p class="small text-muted text-center mb-3">
                
            </p>
            <form method="get" action="livreur.php">
                <div class="mb-2">
                    <label for="code" class="form-label small-label">Code suivi</label>
                    <input type="text" name="code" id="code"
                           class="form-control form-control-lg"
                           placeholder="" autofocus>
                </div>
                <button type="submit" class="btn btn-primary w-100">
                    <i class="bi bi-search"></i> Ouvrir le colis
                </button>
            </form>
        </div>
    </div>

    <!-- Mes colis en cours -->
    <div class="card shadow-sm mt-3">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <div class="small-label">Mes colis en cours de livraison</div>
                <a href="mes_colis.php#en-cours" class="small text-decoration-none">
                    Voir tout <i class="bi bi-chevron-right"></i>
                </a>
            </div>

            <?php if (empty($enCoursList)): ?>
                <p class="small text-muted mb-0">Aucun colis en cours pour l’instant.</p>
            <?php else: ?>
                <?php foreach ($enCoursList as $row): ?>
                    <div class="list-colis-item d-flex justify-content-between">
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

    <!-- Derniers colis livrés -->
    <div class="card shadow-sm mt-3 mb-4">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <div class="small-label">Mes derniers colis livrés</div>
                <a href="mes_colis.php#livres" class="small text-decoration-none">
                    Voir tout <i class="bi bi-chevron-right"></i>
                </a>
            </div>

            <?php if (empty($livresList)): ?>
                <p class="small text-muted mb-0">Aucun colis livré pour l’instant.</p>
            <?php else: ?>
                <?php foreach ($livresList as $row): ?>
                    <div class="list-colis-item d-flex justify-content-between">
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
