<?php
// search.php : recherche directe par code (réf Dolibarr OU tracking)
session_start();
if (empty($_SESSION['tracking_user'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config.php';

$pdo = getPDO();

$code = trim($_GET['code'] ?? '');
if ($code === '') {
    redirect('index.php');
}

$notFound      = false;
$dbError       = false;
$dbErrorMsg    = '';
$dest_nom      = null;
$dest_adresse  = null;
$dest_ville    = null;
$dest_cp       = null;
$dest_tel      = null;
$dest_email    = null;

// ============================
// 1) RECHERCHE COLIS
// ============================
try {
    $sql = "
        SELECT
            t.id,
            t.fk_expedition,
            t.tracking_number,
            t.mode_livraison,
            t.est_nouveau,
            t.date_statut_actuel,
            st.code AS statut_code,
            st.libelle AS statut_libelle,
            e.ref AS exp_ref,
            e.date_creation
        FROM tx_expedition_tracking AS t
        JOIN llx_expedition AS e ON e.rowid = t.fk_expedition
        LEFT JOIN tx_statut_type AS st ON st.id = t.statut_actuel_id
        WHERE e.ref = :ref_code
           OR t.tracking_number = :trk_code
        ORDER BY e.date_creation DESC
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':ref_code' => $code,
        ':trk_code' => $code,
    ]);
    $exp = $stmt->fetch();
} catch (PDOException $e) {
    $dbError    = true;
    $dbErrorMsg = 'Erreur base de données (recherche colis).';
    error_log('search.php SQL1 error: ' . $e->getMessage());
    $exp = false;
}

if (!$dbError && !$exp) {
    $notFound = true;
}

// ============================
// 2) RECHERCHE INFOS DESTINATAIRE (séparée, protégée)
// ============================
if (!$dbError && $exp && !empty($exp['fk_expedition'])) {
    try {
        $sqlDest = "
            SELECT
                s.nom     AS dest_nom,
                s.address AS dest_adresse,
                s.town    AS dest_ville,
                s.zip     AS dest_cp,
                s.phone   AS dest_tel,
                s.email   AS dest_email
            FROM llx_expedition AS e
            JOIN llx_societe   AS s ON s.rowid = e.fk_soc
            WHERE e.rowid = :id
            LIMIT 1
        ";

        $stmtDest = $pdo->prepare($sqlDest);
        $stmtDest->execute([':id' => $exp['fk_expedition']]);
        $dest = $stmtDest->fetch();

        if ($dest) {
            $dest_nom     = $dest['dest_nom']     ?? null;
            $dest_adresse = $dest['dest_adresse'] ?? null;
            $dest_ville   = $dest['dest_ville']   ?? null;
            $dest_cp      = $dest['dest_cp']      ?? null;
            $dest_tel     = $dest['dest_tel']     ?? null;
            $dest_email   = $dest['dest_email']   ?? null;
        }
    } catch (PDOException $e) {
        // On log l'erreur, mais on NE plante PAS la page
        error_log('search.php SQL2 (destinataire) error: ' . $e->getMessage());
    }
}

// ============================
// 3) CALCUL STATUT / ÉTAT
// ============================
if (!$dbError && !$notFound && $exp) {
    // État global
    if ($exp['est_nouveau']) {
        $etatLabel = 'Non traitée';
        $etatClass = 'etat-badge etat-nontraite';
    } elseif ($exp['statut_code'] === 'LIVRE') {
        $etatLabel = 'Terminée';
        $etatClass = 'etat-badge etat-terminee';
    } else {
        $etatLabel = 'En cours';
        $etatClass = 'etat-badge etat-encours';
    }

    // Libellé affiché pour le statut
    if ($exp['statut_code'] === 'NOUVEAU') {
        $statutDisplay = 'En attente de traitement';
    } elseif ($exp['statut_code']) {
        $statutDisplay = $exp['statut_libelle'] . ' (' . $exp['statut_code'] . ')';
    } else {
        $statutDisplay = '';
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Résultat recherche colis</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <!-- BOOTSTRAP 5 -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ICONES -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">

    <!-- STYLE EXISTANT -->
    <link rel="stylesheet" href="style.css">
</head>
<body class="bg-light">

<header class="navbar navbar-expand-lg navbar-dark bg-dark px-3">
    <a class="navbar-brand fw-bold" href="index.php">Admin Suivi Colis</a>

    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav">
        <span class="navbar-toggler-icon"></span>
    </button>

    <div class="collapse navbar-collapse" id="mainNav">
        <div class="ms-auto d-flex align-items-center gap-3">
            <span class="text-light small">
                Connecté :
                <strong><?= h($_SESSION['tracking_user']['login'] ?? '') ?></strong>
            </span>
            <a href="logout.php" class="btn btn-sm btn-danger">
                <i class="bi bi-box-arrow-right"></i> Déconnexion
            </a>
        </div>
    </div>
</header>

<div class="container py-4">

    <div class="mb-3">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left"></i> Retour au tableau de bord
        </a>
    </div>

    <h1 class="h4 mb-4">Résultat de la recherche pour : <code><?= h($code) ?></code></h1>

    <?php if ($dbError): ?>
        <div class="alert alert-danger">
            <?= h($dbErrorMsg) ?><br>
            (Voir logs serveur pour le détail.)
        </div>

    <?php elseif ($notFound): ?>
        <div class="alert alert-warning">
            Aucun colis trouvé pour ce code (ni en référence, ni en tracking).
        </div>

    <?php else: ?>
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <h2 class="h5 mb-3">Informations du colis</h2>

                <div class="row mb-2">
                    <div class="col-md-6">
                        <p><strong>Réf. Dolibarr :</strong> <?= h($exp['exp_ref']) ?></p>
                        <p><strong>Tracking :</strong> <?= h($exp['tracking_number']) ?></p>
                        <p><strong>Mode de livraison :</strong> <?= h($exp['mode_livraison']) ?></p>
                    </div>
                    <div class="col-md-6">
                        <p><strong>Date de création :</strong> <?= h($exp['date_creation']) ?></p>
                        <p>
                            <strong>Statut actuel :</strong>
                            <?php if (!empty($statutDisplay)): ?>
                                <span class="badge bg-primary">
                                    <?= h($statutDisplay) ?>
                                </span>
                            <?php else: ?>
                                -
                            <?php endif; ?>
                        </p>

                        <p><strong>État :</strong>
                            <span class="<?= $etatClass ?>"><?= h($etatLabel) ?></span>
                        </p>
                    </div>
                </div>

                <hr>

                <h3 class="h6 mb-3">Informations destinataire</h3>
                <div class="row mb-2">
                    <div class="col-md-6">
                        <p><strong>Nom / Raison sociale :</strong> <?= h($dest_nom ?? '-') ?></p>
                        <p><strong>Adresse :</strong> <?= h($dest_adresse ?? '-') ?></p>
                        <p><strong>Ville :</strong> <?= h($dest_ville ?? '-') ?></p>
                        <p><strong>Code postal :</strong> <?= h($dest_cp ?? '-') ?></p>
                    </div>
                    <div class="col-md-6">
                        <p><strong>Téléphone :</strong> <?= h($dest_tel ?? '-') ?></p>
                        <p><strong>Email :</strong> <?= h($dest_email ?? '-') ?></p>
                    </div>
                </div>

                <hr>

                <div class="d-flex flex-wrap gap-2">
                    <!-- Bouton GÉRER -->
                    <a href="gestion.php?exp=<?= intval($exp['fk_expedition']) ?>" class="btn btn-primary">
                        <i class="bi bi-sliders"></i> Gérer le colis
                    </a>

                    <!-- Bouton HISTORIQUE -->
                    <a href="historique.php?exp=<?= intval($exp['fk_expedition']) ?>" class="btn btn-outline-secondary">
                        <i class="bi bi-clock-history"></i> Historique
                    </a>
                </div>
            </div>
        </div>
    <?php endif; ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
