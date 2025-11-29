<?php
// historique.php : page d'historique et pièces jointes du colis
session_start();
if (empty($_SESSION['tracking_user'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config.php';

$pdo = getPDO();

$expId = isset($_GET['exp']) ? (int) $_GET['exp'] : 0;
if ($expId <= 0) {
    die('Expédition invalide.');
}

// Requête de base pour récupérer l'expédition + tracking + statut
$sqlExp = "
    SELECT
        e.rowid,
        e.ref,
        e.tracking_number,
        e.date_creation,
        t.id AS tracking_id,
        t.mode_livraison,
        t.est_nouveau,
        t.statut_actuel_id,
        t.date_statut_actuel,
        t.commentaire_internes,
        st.code AS statut_code,
        st.libelle AS statut_libelle
    FROM llx_expedition AS e
    LEFT JOIN tx_expedition_tracking AS t ON t.fk_expedition = e.rowid
    LEFT JOIN tx_statut_type AS st ON st.id = t.statut_actuel_id
    WHERE e.rowid = :id
";

$stmtExp = $pdo->prepare($sqlExp);
$stmtExp->execute([':id' => $expId]);
$exp = $stmtExp->fetch();

if (!$exp || !$exp['tracking_id']) {
    die("Cette expédition n'est pas encore synchronisée. Retour à la <a href='index.php'>liste</a>.");
}

// On recalcule expId depuis la ligne Dolibarr (sécurise les liens retour vers gestion.php)
$expId = (int)$exp['rowid'];

// 🔹 Dernier livreur ayant agi sur ce colis
$livreur     = getLastLivreurForExp($pdo, $expId);
$livreurName = $livreur ? trim(($livreur['firstname'] ?? '') . ' ' . ($livreur['lastname'] ?? '')) : null;

// ============================
// Infos destinataire (téléphone / email) depuis llx_societe
// ============================
$dest_tel   = null;
$dest_email = null;

try {
    $sqlDest = "
        SELECT
            s.phone AS dest_tel,
            s.email AS dest_email
        FROM llx_expedition AS e
        JOIN llx_societe   AS s ON s.rowid = e.fk_soc
        WHERE e.rowid = :id
        LIMIT 1
    ";

    $stmtDest = $pdo->prepare($sqlDest);
    $stmtDest->execute([':id' => $expId]);
    $dest = $stmtDest->fetch();

    if ($dest) {
        $dest_tel   = $dest['dest_tel']   ?? null;
        $dest_email = $dest['dest_email'] ?? null;
    }
} catch (PDOException $e) {
    // On log seulement, la page continue même si on n'a pas les coordonnées
    error_log('historique.php SQL destinataire error: ' . $e->getMessage());
}

// Gestion upload photo
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload_photo') {
    if (!empty($_FILES['photo']['name']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = __DIR__ . '/uploads';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0775, true);
        }

        $tmpName  = $_FILES['photo']['tmp_name'];
        $origName = basename($_FILES['photo']['name']);
        $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        $allowed = ['jpg', 'jpeg', 'png', 'webp'];
        if (!in_array($ext, $allowed, true)) {
            die('Format de fichier non autorisé.');
        }

        $fileName = 'exp_' . $expId . '_' . time() . '.' . $ext;
        $destPath = $uploadDir . '/' . $fileName;

        if (!move_uploaded_file($tmpName, $destPath)) {
            die("Erreur lors de l'enregistrement du fichier.");
        }

        $urlFile      = 'uploads/' . $fileName;
        $photoComment = trim($_POST['photo_comment'] ?? '');

        $sqlInsertPhoto = "
            INSERT INTO tx_expedition_photo (fk_expedition, url_fichier, date_prise, commentaire)
            VALUES (:exp, :url, NOW(), :comment)
        ";
        $stmtPhoto = $pdo->prepare($sqlInsertPhoto);
        $stmtPhoto->execute([
            ':exp'     => $expId,
            ':url'     => $urlFile,
            ':comment' => $photoComment,
        ]);

        redirect('historique.php?exp=' . $expId . '&photo=1');
    } else {
        die('Aucune photo envoyée.');
    }
}

// Récupérer l'historique, avec l'utilisateur (livreur / admin) qui a fait l'action
$sqlHistList = "
    SELECT
        h.date_heure,
        st.code,
        st.libelle,
        h.commentaire,
        u.firstname AS user_firstname,
        u.lastname  AS user_lastname
    FROM tx_expedition_historique AS h
    JOIN tx_statut_type AS st ON st.id = h.statut_id
    LEFT JOIN llx_user AS u ON u.rowid = h.user_id
    WHERE h.fk_expedition = :exp
    ORDER BY h.date_heure ASC
";
$stmtH = $pdo->prepare($sqlHistList);
$stmtH->execute([':exp' => $expId]);
$history = $stmtH->fetchAll();

// Récupérer les photos
$sqlPhotoList = "
    SELECT url_fichier, date_prise, commentaire
    FROM tx_expedition_photo
    WHERE fk_expedition = :exp
    ORDER BY date_prise ASC
";
$stmtP = $pdo->prepare($sqlPhotoList);
$stmtP->execute([':exp' => $expId]);
$photos = $stmtP->fetchAll();

// Détermination de l'état global
$etatLabel = 'Non traitée';
$etatClass = 'etat-badge etat-nontraite';
if (!$exp['est_nouveau']) {
    if ($exp['statut_code'] === 'LIVRE') {
        $etatLabel = 'Terminée';
        $etatClass = 'etat-badge etat-terminee';
    } else {
        $etatLabel = 'En cours';
        $etatClass = 'etat-badge etat-encours';
    }
}

// Adapter l'affichage du libellé pour le statut "NOUVEAU"
$statutDisplay = '';
if ($exp['statut_code'] === 'NOUVEAU') {
    $statutDisplay = 'En attente de traitement';
} elseif ($exp['statut_code']) {
    $statutDisplay = $exp['statut_libelle'] . ' (' . $exp['statut_code'] . ')';
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Historique expédition <?= h($exp['ref']) ?> - Admin</title>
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
            <a href="gestion.php?exp=<?= (int)$expId ?>" class="btn btn-sm btn-outline-light">
                <i class="bi bi-sliders"></i> Gérer le colis
            </a>
            <a href="logout.php" class="btn btn-sm btn-danger">
                <i class="bi bi-box-arrow-right"></i> Déconnexion
            </a>
        </div>
    </div>
</header>

<div class="container py-4">

    <div class="mb-3">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left"></i> Retour à la liste
        </a>
    </div>

    <?php if (isset($_GET['photo']) && $_GET['photo'] == 1): ?>
        <div class="alert alert-success">
            Photo enregistrée avec succès.
        </div>
    <?php endif; ?>

    <!-- Infos principales expédition -->
    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <h1 class="h5 mb-3">
                Historique expédition <?= h($exp['ref']) ?> / Tracking <?= h($exp['tracking_number']) ?>
            </h1>

            <div class="row">
                <div class="col-md-6">
                    <p><strong>Référence Dolibarr :</strong> <?= h($exp['ref']) ?></p>
                    <p><strong>Tracking :</strong> <?= h($exp['tracking_number']) ?></p>
                    <p><strong>Date création :</strong> <?= h($exp['date_creation']) ?></p>
                    <p><strong>Téléphone destinataire :</strong> <?= h($dest_tel ?? '-') ?></p>
                    <p><strong>Email destinataire :</strong> <?= h($dest_email ?? '-') ?></p>
                </div>
                <div class="col-md-6">
                    <p><strong>Statut actuel :</strong>
                        <?php if ($statutDisplay): ?>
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

                    <p><strong>Livreur en charge :</strong>
                        <?php if ($livreurName): ?>
                            <span class="badge-livreur"><?= h($livreurName) ?></span>
                        <?php else: ?>
                            <span class="badge-livreur badge-livreur-none">Non assigné</span>
                        <?php endif; ?>
                    </p>
                </div>
            </div>
        </div>
    </div>

    <!-- Historique des statuts -->
    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <h2 class="h5 mb-3">Historique du colis</h2>

            <?php if (empty($history)): ?>
                <p class="text-muted">Aucun historique pour le moment.</p>
            <?php else: ?>
                <div class="list-group">
                    <?php foreach ($history as $histo): ?>
                        <?php
                        if ($histo['code'] === 'NOUVEAU') {
                            $libelleHistDisplay = 'En attente de traitement';
                        } else {
                            $libelleHistDisplay = $histo['libelle'] . ' (' . $histo['code'] . ')';
                        }
                        $who = trim(($histo['user_firstname'] ?? '') . ' ' . ($histo['user_lastname'] ?? ''));
                        ?>
                        <div class="list-group-item">
                            <div class="d-flex justify-content-between">
                                <div>
                                    <strong><?= h($libelleHistDisplay) ?></strong><br>
                                    <span class="small text-muted">
                                        <?= h($histo['date_heure']) ?>
                                        <?php if ($who): ?>
                                            · par <?= h($who) ?>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            </div>
                            <?php if (!empty($histo['commentaire'])): ?>
                                <div class="mt-2 small">
                                    <?= nl2br(h($histo['commentaire'])) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Photos liées à l'expédition -->
    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <h2 class="h5 mb-3">Photos / Preuves</h2>

            <?php if (empty($photos)): ?>
                <p class="text-muted">Aucune photo enregistrée pour ce colis.</p>
            <?php else: ?>
                <div class="row g-3 mb-3">
                    <?php foreach ($photos as $photo): ?>
                        <div class="col-6 col-md-4 col-lg-3">
                            <div class="card h-100">
                                <img src="<?= h($photo['url_fichier']) ?>" class="card-img-top" alt="Photo colis">
                                <div class="card-body p-2">
                                    <p class="small mb-1">
                                        <strong><?= h($photo['date_prise']) ?></strong>
                                    </p>
                                    <?php if (!empty($photo['commentaire'])): ?>
                                        <p class="small mb-0">
                                            <?= nl2br(h($photo['commentaire'])) ?>
                                        </p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- Formulaire d'upload de photo (désactivé ici pour le moment)
            <form method="post" enctype="multipart/form-data" class="mt-3">
                <input type="hidden" name="action" value="upload_photo">

                <div class="mb-3">
                    <label for="photo" class="form-label">Ajouter une photo</label>
                    <input type="file" name="photo" id="photo" class="form-control" required>
                </div>

                <div class="mb-3">
                    <label for="photo_comment" class="form-label">Commentaire</label>
                    <textarea
                        name="photo_comment"
                        id="photo_comment"
                        class="form-control"
                        rows="2"
                        placeholder="Ex : Signature du client, colis livré..."></textarea>
                </div>

                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-upload"></i> Envoyer la photo
                </button>
            </form>
            -->

            <a href="gestion.php?exp=<?= (int)$expId ?>" class="btn btn-outline-secondary mt-2">
                <i class="bi bi-sliders"></i> Retour à la gestion
            </a>
        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
