<?php
// (DEBUG TEMPORAIRE - à décommenter si page blanche pour voir les erreurs)
// ini_set('display_errors', 1);
// ini_set('display_startup_errors', 1);
// error_reporting(E_ALL);

// gestion.php : page de gestion (mise à jour du colis)
session_start();
if (empty($_SESSION['tracking_user'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config.php';

// Fallback pour la fonction h()
if (!function_exists('h')) {
    function h($s) {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}

if (file_exists(__DIR__ . '/notifications.php')) {
    require_once __DIR__ . '/notifications.php';
}

$pdo = getPDO();

// Fallback redirect()
if (!function_exists('redirect')) {
    function redirect(string $url) {
        header('Location: ' . $url);
        exit;
    }
}

$expId = isset($_GET['exp']) ? (int) $_GET['exp'] : 0;
if ($expId <= 0) {
    die('Expédition invalide.');
}

// ------------------------------
// Récupération expédition
// ------------------------------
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
        t.expediteur_id,

        st.code AS statut_code,
        st.libelle AS statut_libelle,

        s.nom     AS dest_nom,
        s.address AS dest_adresse,
        s.town    AS dest_ville,
        s.zip     AS dest_cp,
        s.phone   AS dest_tel,
        s.email   AS dest_email

    FROM llx_expedition AS e
    LEFT JOIN tx_expedition_tracking AS t ON t.fk_expedition = e.rowid
    LEFT JOIN tx_statut_type AS st ON st.id = t.statut_actuel_id
    LEFT JOIN llx_societe AS s ON s.rowid = e.fk_soc
    WHERE e.rowid = :id
";

$stmtExp = $pdo->prepare($sqlExp);
$stmtExp->execute([':id' => $expId]);
$exp = $stmtExp->fetch();

// ------------------------------
// Liste des expéditeurs
// ------------------------------
$expediteurs = $pdo->query("
    SELECT id, nom, adresse, ville, cp, pays, site_web
    FROM tx_expediteur
    WHERE actif = 1
    ORDER BY nom ASC
")->fetchAll();

$currentExpediteurId = $exp['expediteur_id'] ?? null;

if (!$currentExpediteurId) {
    $default = $pdo->query("SELECT id FROM tx_expediteur WHERE nom='ATMCOM' LIMIT 1")->fetchColumn();
    $currentExpediteurId = $default ?: null;
}

if (!$exp || !$exp['tracking_id']) {
    die("Cette expédition n'est pas encore synchronisée. Retour à la <a href='index.php'>liste</a>.");
}

// ------------------------------
// Statuts
// ------------------------------
$statuts = $pdo->query("
    SELECT id, code, libelle
    FROM tx_statut_type
    WHERE actif = 1
    ORDER BY ordre_affichage ASC
")->fetchAll();

// ====================================================================
// 1) Mise à jour du statut / mode / expéditeur
// ====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action'])
    && $_POST['action'] === 'update_status'
) {
    $mode            = $_POST['mode_livraison'] ?? '';
    $statutId        = isset($_POST['statut_id']) ? (int) $_POST['statut_id'] : 0;
    $expediteurId    = isset($_POST['expediteur_id']) ? (int) $_POST['expediteur_id'] : null;
    $commentaire     = trim($_POST['commentaire'] ?? '');

    $validModes = ['DOMICILE', 'POINT_RELAIS'];
    if (!in_array($mode, $validModes, true)) {
        $mode = $exp['mode_livraison'] ?: 'DOMICILE';
    }

    $stmtStat = $pdo->prepare("SELECT id, code, libelle FROM tx_statut_type WHERE id = :id");
    $stmtStat->execute([':id' => $statutId]);
    $stat = $stmtStat->fetch();

    if ($stat) {
        if ($mode !== 'POINT_RELAIS' && $stat['code'] === 'POINT_RELAIS') {
            redirect('gestion.php?exp=' . $expId . '&err=mode_statut');
        }

        $commentAppend = '';
        if ($commentaire !== '') {
            $commentAppend = "\n[" . date('Y-m-d H:i:s') . "] " . $commentaire;
        }

        $sqlUpdate = "
            UPDATE tx_expedition_tracking
            SET
                expediteur_id       = :expediteur,
                mode_livraison      = :mode,
                statut_actuel_id    = :statut,
                date_statut_actuel  = NOW(),
                commentaire_internes = CONCAT(IFNULL(commentaire_internes, ''), :comment_append),
                est_nouveau         = 0
            WHERE fk_expedition = :exp
        ";

        $stmtUpdate = $pdo->prepare($sqlUpdate);
        $stmtUpdate->execute([
            ':expediteur'     => $expediteurId,
            ':mode'           => $mode,
            ':statut'         => $statutId,
            ':comment_append' => $commentAppend,
            ':exp'            => $expId
        ]);

        $sqlHist = "
            INSERT INTO tx_expedition_historique
                (fk_expedition, statut_id, date_heure, commentaire, user_id)
            VALUES
                (:exp, :statut, NOW(), :commentaire, NULL)
        ";
        $stmtHist = $pdo->prepare($sqlHist);
        $stmtHist->execute([
            ':exp'         => $expId,
            ':statut'      => $statutId,
            ':commentaire' => $commentaire !== '' ? $commentaire : ('Changement de statut vers : ' . $stat['libelle']),
        ]);

        if (function_exists('notifyStatusChange')) {
            notifyStatusChange($exp, $stat, $commentaire);
        }

        redirect('gestion.php?exp=' . $expId . '&updated=1');
    }
}

// ====================================================================
// 2) Réenvoi notification
// ====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action'])
    && $_POST['action'] === 'resend_notification'
) {
    if (!empty($exp['statut_actuel_id']) && function_exists('notifyStatusChange')) {
        $stmtStat = $pdo->prepare("SELECT id, code, libelle FROM tx_statut_type WHERE id = :id");
        $stmtStat->execute([':id' => (int)$exp['statut_actuel_id']]);
        $stat = $stmtStat->fetch();

        if ($stat) {
            $commentaireNotif = "Notification renvoyée par l'opérateur (sans changement de statut).";
            notifyStatusChange($exp, $stat, $commentaireNotif);
        }
    }

    redirect('gestion.php?exp=' . $expId . '&notif=1');
}

// ====================================================================
// 3) Upload Photo
// ====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && isset($_POST['action'])
    && $_POST['action'] === 'upload_photo'
) {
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

        move_uploaded_file($tmpName, $destPath);

        $urlFile      = 'uploads/' . $fileName;
        $photoComment = trim($_POST['photo_comment'] ?? '');

        $sqlInsertPhoto = "
            INSERT INTO tx_expedition_photo
                (fk_expedition, url_fichier, date_prise, commentaire)
            VALUES
                (:exp, :url, NOW(), :comment)
        ";
        $stmtPhoto = $pdo->prepare($sqlInsertPhoto);
        $stmtPhoto->execute([
            ':exp'     => $expId,
            ':url'     => $urlFile,
            ':comment' => $photoComment,
        ]);

        redirect('gestion.php?exp=' . $expId . '&photo=1');
    }
    die('Aucune photo envoyée.');
}

// ====================================================================
// 4) Signature client
// ====================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && $_POST['action'] === 'save_signature'
) {
    $signatureData = $_POST['signature_data'] ?? '';
    $signatureName = trim($_POST['signature_name'] ?? '');

    if (empty($signatureData) || strpos($signatureData, 'data:image') !== 0) {
        redirect('gestion.php?exp=' . $expId . '&signerr=1');
    }

    $signatureData = preg_replace('#^data:image/\w+;base64,#i', '', $signatureData);
    $binaryData    = base64_decode($signatureData);

    $uploadDir = __DIR__ . '/uploads';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0775, true);
    }

    $fileName = 'exp_' . $expId . '_sign_' . time() . '.png';
    $destPath = $uploadDir . '/' . $fileName;

    file_put_contents($destPath, $binaryData);

    $urlFile = 'uploads/' . $fileName;

    $comment = '[SIGNATURE_CLIENT]';
    if ($signatureName !== '') {
        $comment .= ' ' . $signatureName;
    }

    $sqlInsertSign = "
        INSERT INTO tx_expedition_photo
            (fk_expedition, url_fichier, date_prise, commentaire)
        VALUES
            (:exp, :url, NOW(), :comment)
    ";
    $stmtSign = $pdo->prepare($sqlInsertSign);
    $stmtSign->execute([
        ':exp'     => $expId,
        ':url'     => $urlFile,
        ':comment' => $comment,
    ]);

    redirect('gestion.php?exp=' . $expId . '&sign=1');
}

// ====================================================================
// Rechargement final des données
// ====================================================================
$stmtExp = $pdo->prepare($sqlExp);
$stmtExp->execute([':id' => $expId]);
$exp = $stmtExp->fetch();

// -----------------------------------
// Photos
// -----------------------------------
$sqlPhotoList = "
    SELECT url_fichier, date_prise, commentaire
    FROM tx_expedition_photo
    WHERE fk_expedition = :exp
    ORDER BY date_prise ASC
";
$stmtP = $pdo->prepare($sqlPhotoList);
$stmtP->execute([':exp' => $expId]);
$photos = $stmtP->fetchAll();

// Signature
$sqlLastSign = "
    SELECT url_fichier, date_prise, commentaire
    FROM tx_expedition_photo
    WHERE fk_expedition = :exp
      AND commentaire LIKE '[SIGNATURE_CLIENT]%'
    ORDER BY date_prise DESC
    LIMIT 1
";
$stmtS = $pdo->prepare($sqlLastSign);
$stmtS->execute([':exp' => $expId]);
$lastSignature = $stmtS->fetch();

// -----------------------------------
// Statuts visuels
// -----------------------------------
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

$statutDisplay = '';
if ($exp['statut_code'] === 'NOUVEAU') {
    $statutDisplay = 'En attente de traitement';
} elseif ($exp['statut_code']) {
    $statutDisplay = $exp['statut_libelle'] . ' (' . $exp['statut_code'] . ')';
}

$currentMode = $exp['mode_livraison'] ?: 'DOMICILE';

$photosClassiques = array_filter($photos, function ($p) {
    return strpos($p['commentaire'], '[SIGNATURE_CLIENT]') !== 0;
});

// -----------------------------------
// Codes / suivi
// -----------------------------------
$codeSuivi = $exp['tracking_number'] ?: $exp['ref'];

$publicBase = defined('TRACKING_PUBLIC_BASE_URL')
    ? rtrim(TRACKING_PUBLIC_BASE_URL, '/')
    : 'https://tracking.atmcommerce.com';

$trackingUrl = $publicBase . '/?code=' . urlencode($codeSuivi);
$qrUrl       = 'https://api.qrserver.com/v1/create-qr-code/?size=160x160&data=' . urlencode($trackingUrl);

$labelLogoPath = 'logo.png';
?>

<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Gestion expédition <?= h($exp['ref']) ?> - Admin</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link rel="stylesheet" href="style.css">
    <script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.6/dist/JsBarcode.all.min.js"></script>

    <style>
        #signature-pad {
            border: 1px solid #ced4da;
            border-radius: 6px;
            background: #fff;
            width: 100%;
            height: 200px;
            touch-action: none;
        }
    </style>
</head>

<body class="bg-light">

<header class="navbar navbar-expand-lg navbar-dark bg-dark px-3">
    <a class="navbar-brand fw-bold" href="index.php">Admin Suivi Colis</a>
    <div class="ms-auto text-white small">
        Connecté : <strong><?= h($_SESSION['tracking_user']['login']) ?></strong>
    </div>
</header>

<div class="container py-4">

    <div class="mb-3">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left"></i> Retour
        </a>
    </div>

    <?php if (isset($_GET['updated'])): ?>
        <div class="alert alert-success">Statut mis à jour.</div>
    <?php endif; ?>
    <?php if (isset($_GET['photo'])): ?>
        <div class="alert alert-success">Photo enregistrée.</div>
    <?php endif; ?>
    <?php if (isset($_GET['sign'])): ?>
        <div class="alert alert-success">Signature enregistrée.</div>
    <?php endif; ?>
    <?php if (isset($_GET['signerr'])): ?>
        <div class="alert alert-danger">Erreur de signature.</div>
    <?php endif; ?>
    <?php if (isset($_GET['notif'])): ?>
        <div class="alert alert-info">Notification renvoyée.</div>
    <?php endif; ?>

    <!-- ==============================================================
         INFOS EXPÉDITION
    ============================================================== -->
    <div class="card shadow-sm mb-4">
        <div class="card-body">

            <h1 class="h5 mb-3">
                Expédition <?= h($exp['ref']) ?> / Tracking <?= h($exp['tracking_number']) ?>
            </h1>

            <div class="row">
                <div class="col-md-6">

                    <p><strong>Référence :</strong> <?= h($exp['ref']) ?></p>
                    <p><strong>Tracking :</strong> <?= h($exp['tracking_number']) ?></p>
                    <p><strong>Date création :</strong> <?= h($exp['date_creation']) ?></p>

                    <hr>

                    <h5 class="h6">Destinataire</h5>
                    <p><strong>Nom :</strong> <?= h($exp['dest_nom']) ?></p>
                    <p><strong>Adresse :</strong> <?= h($exp['dest_adresse']) ?></p>
                    <p><strong>Ville :</strong> <?= h($exp['dest_ville']) ?></p>
                    <p><strong>CP :</strong> <?= h($exp['dest_cp']) ?></p>
                    <p><strong>Tél :</strong> <?= h($exp['dest_tel']) ?></p>
                    <p><strong>Email :</strong> <?= h($exp['dest_email']) ?></p>

                </div>

                <div class="col-md-6">

                    <p><strong>Statut :</strong>
                        <?= $statutDisplay ? '<span class="badge bg-primary">'.h($statutDisplay).'</span>' : '-' ?>
                    </p>

                    <p><strong>État :</strong>
                        <span class="<?= $etatClass ?>"><?= h($etatLabel) ?></span>
                    </p>

                    <!-- Bloc codes -->
                    <div class="secure-block mt-3">
                        <div class="small">
                            <strong>Code suivi :</strong><br>
                            <?= h($codeSuivi) ?>
                        </div>

                        <div class="small mt-2">
                            <strong>Lien :</strong><br>
                            <a href="<?= h($trackingUrl) ?>" target="_blank"><?= h($trackingUrl) ?></a>
                        </div>

                        <div class="d-flex gap-3 mt-3">
                            <img src="<?= h($qrUrl) ?>" alt="QR" class="img-thumbnail" style="max-width:120px">
                            <svg id="barcode" style="width:220px;"></svg>
                        </div>

                    </div>

                </div>
            </div>

        </div>
    </div>

    <!-- ==============================================================
         ETIQUETTE A4
    ============================================================== -->
    <div class="card shadow-sm mb-4 print-label-card">
        <div class="card-body">

            <div class="d-flex justify-content-between mb-3 label-header-text">
                <h2 class="h5 mb-0">Étiquette d'expédition</h2>
                <button class="btn btn-sm btn-outline-primary" onclick="printLabel();">
                    <i class="bi bi-printer"></i> Imprimer
                </button>
            </div>

            <div class="label-preview-wrapper d-flex justify-content-start">
                <div class="shipping-label">

                    <div class="d-flex justify-content-between mb-2">
                        <div>
                            <?php if (is_file($labelLogoPath)): ?>
                                <img src="<?= h($labelLogoPath) ?>" style="max-height:40px">
                            <?php else: ?>
                                <strong>ATMCOM</strong>
                            <?php endif; ?>
                        </div>

                        <?php
                        $sender = null;
                        foreach ($expediteurs as $ex) {
                            if ($ex['id'] == $currentExpediteurId) $sender = $ex;
                        }
                        ?>

                        <div class="small text-end">
                            <strong>Expéditeur :</strong><br>
                            <?= h($sender['nom'] ?? 'ATMCOM') ?><br>
                            <?= h($sender['adresse'] ?? '') ?><br>
                            <?= h($sender['cp'] ?? '') . ' ' . h($sender['ville'] ?? '') ?><br>
                            <?= h($sender['pays'] ?? '') ?><br>
                            <?= h($sender['site_web'] ?? '') ?>
                        </div>
                    </div>

                    <hr class="my-2">

                    <div class="mb-2">
                        <div class="fw-bold text-uppercase">DESTINATAIRE</div>
                        <div><?= h($exp['dest_nom']) ?></div>
                        <div><?= h($exp['dest_adresse']) ?></div>
                        <div><?= h($exp['dest_cp']) ?> <?= h($exp['dest_ville']) ?></div>
                        <?php if (!empty($exp['dest_tel'])): ?>
                            <div>Tél : <?= h($exp['dest_tel']) ?></div>
                        <?php endif; ?>
                    </div>

                    <hr class="my-2">

                    <div class="text-center mb-2">
                        <div class="text-muted small">Code suivi</div>
                        <div class="fw-bold"><?= h($codeSuivi) ?></div>
                        <svg id="label-barcode" style="width:260px;"></svg>
                    </div>

                    <hr class="my-2">

                    <div class="small d-flex justify-content-between">
                        <div>
                            Réf : <strong><?= h($exp['ref']) ?></strong><br>
                            Mode : <?= h($currentMode) ?>
                        </div>
                        <div class="text-end text-muted small">
                            Vérifier identité + signature.
                        </div>
                    </div>

                </div>
            </div>

        </div>
    </div>

    <!-- ==============================================================
         FORMULAIRE MISE A JOUR
    ============================================================== -->
    <div class="card shadow-sm mb-4">
        <div class="card-body">

            <h2 class="h5 mb-3">Mettre à jour</h2>

            <form method="post" class="d-inline">
                <input type="hidden" name="action" value="update_status">

                <div class="mb-3">
                    <label for="expediteur_id" class="form-label">Expéditeur</label>
                    <select name="expediteur_id" id="expediteur_id" class="form-select">
                        <?php foreach ($expediteurs as $ex): ?>
                            <option value="<?= $ex['id'] ?>" <?= ($ex['id'] == $currentExpediteurId) ? 'selected' : '' ?>>
                                <?= h($ex['nom']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label">Mode livraison</label>
                    <select name="mode_livraison" class="form-select">
                        <option value="DOMICILE" <?= $currentMode === 'DOMICILE' ? 'selected' : '' ?>>Domicile</option>
                        <option value="POINT_RELAIS" <?= $currentMode === 'POINT_RELAIS' ? 'selected' : '' ?>>Point relais</option>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label">Statut</label>
                    <select name="statut_id" class="form-select">

                        <?php foreach ($statuts as $s): ?>
                            <?php
                            if ($currentMode !== 'POINT_RELAIS' && $s['code'] === 'POINT_RELAIS') continue;
                            $libelleOption = ($s['code'] === 'NOUVEAU')
                                ? 'En attente de traitement'
                                : $s['libelle'] . ' (' . $s['code'] . ')';
                            ?>
                            <option value="<?= $s['id'] ?>" <?= ($s['id'] == $exp['statut_actuel_id']) ? 'selected' : '' ?>>
                                <?= h($libelleOption) ?>
                            </option>
                        <?php endforeach; ?>

                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label">Commentaire</label>
                    <textarea name="commentaire" class="form-control" rows="3"></textarea>
                </div>

                <button class="btn btn-primary"><i class="bi bi-save"></i> Enregistrer</button>
            </form>

            <form method="post" class="d-inline ms-2">
                <input type="hidden" name="action" value="resend_notification">
                <button class="btn btn-outline-info"><i class="bi bi-send"></i> Renvoyer notif</button>
            </form>

        </div>
    </div>

    <!-- ==============================================================
         SIGNATURE
    ============================================================== -->
    <div class="card shadow-sm mb-4">
        <div class="card-body">

            <h2 class="h5 mb-3">Signature client</h2>

            <?php if ($lastSignature): ?>
                <div class="mb-3">
                    <p class="small text-muted">
                        Dernière signature : <strong><?= h($lastSignature['date_prise']) ?></strong>
                    </p>
                    <img src="<?= h($lastSignature['url_fichier']) ?>" class="img-fluid border rounded" style="max-height:150px">
                </div>
                <hr>
            <?php endif; ?>

            <form method="post" onsubmit="return submitSignature();">
                <input type="hidden" name="action" value="save_signature">
                <input type="hidden" name="signature_data" id="signature_data">

                <label class="small">Nom signataire (optionnel)</label>
                <input type="text" name="signature_name" class="form-control form-control-sm mb-2">

                <canvas id="signature-pad"></canvas>

                <div class="mt-3 d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="clearSignature();">
                        Effacer
                    </button>
                    <button type="submit" class="btn btn-success btn-sm">
                        Enregistrer
                    </button>
                </div>
            </form>

        </div>
    </div>

    <!-- ==============================================================
         PHOTOS
    ============================================================== -->
    <div class="card shadow-sm mb-4">
        <div class="card-body">

            <h2 class="h5 mb-3">Photos de livraison</h2>

            <?php if (empty($photosClassiques)): ?>
                <p class="text-muted">Aucune photo.</p>
            <?php else: ?>

                <div class="row g-3 mb-3">
                    <?php foreach ($photosClassiques as $p): ?>
                        <div class="col-6 col-md-4 col-lg-3">
                            <div class="card h-100">
                                <img src="<?= h($p['url_fichier']) ?>" class="card-img-top">
                                <div class="card-body p-2">
                                    <p class="small mb-1"><strong><?= h($p['date_prise']) ?></strong></p>
                                    <?php if (!empty($p['commentaire'])): ?>
                                        <p class="small"><?= nl2br(h($p['commentaire'])) ?></p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

            <?php endif; ?>

            <hr>

            <form method="post" enctype="multipart/form-data">
                <input type="hidden" name="action" value="upload_photo">

                <div class="mb-3">
                    <label class="form-label">Photo</label>
                    <input type="file" name="photo" class="form-control" required>
                </div>

                <div class="mb-3">
                    <label class="form-label">Commentaire</label>
                    <textarea name="photo_comment" class="form-control" rows="2"></textarea>
                </div>

                <button class="btn btn-primary"><i class="bi bi-upload"></i> Envoyer</button>
            </form>

        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function () {
    try {
        JsBarcode("#barcode", "<?= h($codeSuivi) ?>", {
            format: "CODE128",
            width: 2,
            height: 40,
            displayValue: true
        });
        JsBarcode("#label-barcode", "<?= h($codeSuivi) ?>", {
            format: "CODE128",
            width: 2,
            height: 50,
            displayValue: true
        });
    } catch (e) {}
});

function printLabel() { window.print(); }

// Signature JS
let canvas, ctx;
let drawing = false, lastX = 0, lastY = 0;

window.onload = function() {
    canvas = document.getElementById('signature-pad');
    ctx = canvas.getContext('2d');

    const rect = canvas.getBoundingClientRect();
    canvas.width = rect.width;
    canvas.height = 200;

    ctx.lineWidth = 2;
    ctx.lineCap = 'round';
};

function getPos(e) {
    const r = canvas.getBoundingClientRect();
    return { x: e.clientX - r.left, y: e.clientY - r.top };
}

canvas.onmousedown = e => { drawing = true; let p = getPos(e); lastX = p.x; lastY = p.y; };
canvas.onmousemove = e => { if(!drawing) return; let p = getPos(e); ctx.beginPath(); ctx.moveTo(lastX,lastY); ctx.lineTo(p.x,p.y); ctx.stroke(); lastX=p.x; lastY=p.y; };
canvas.onmouseup = () => drawing = false;
canvas.onmouseleave = () => drawing = false;

function clearSignature() { ctx.clearRect(0,0,canvas.width,canvas.height); }

function submitSignature() {
    const dataUrl = canvas.toDataURL('image/png');
    document.getElementById('signature_data').value = dataUrl;
    return true;
}
</script>

</body>
</html>
