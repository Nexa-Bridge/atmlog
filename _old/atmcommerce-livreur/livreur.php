<?php
// =====================================================
// livreur.php : interface mobile pour le livreur
// =====================================================

// DEBUG (à commenter en prod)
// ini_set('display_errors', 1);
// ini_set('display_startup_errors', 1);
// error_reporting(E_ALL);

session_start();

// Sécurité : soit compte livreur, soit compte admin déjà connecté
if (empty($_SESSION['livreur_user']) && empty($_SESSION['tracking_user'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config.php';

/**
 * Transforme la valeur url_fichier de la BDD en URL visible côté livreur
 *
 * Cas possibles dans la BDD :
 *  - "https://www.atmcommerce.com/tracking-admin/uploads/exp_xxx.png"
 *  - "uploads/exp_xxx.png"
 *  - "/uploads/exp_xxx.png"
 *  - "tracking-admin/uploads/exp_xxx.png"
 *  - "/tracking-admin/uploads/exp_xxx.png"
 *
 * Objectif : toujours retourner
 *  "https://www.atmcommerce.com/tracking-admin/uploads/exp_xxx.png"
 */
function resolvePhotoUrlFromDb(?string $path): string {
    $path = trim($path ?? '');
    if ($path === '') return '';

    // 1) Déjà une URL complète => on ne touche pas
    if (preg_match('#^https?://#i', $path)) {
        return $path;
    }

    // 2) Base tracking-admin
    $baseAdmin = defined('TRACKING_ADMIN_BASE_URL')
        ? rtrim(TRACKING_ADMIN_BASE_URL, '/')
        : 'https://www.atmcommerce.com/tracking-admin';

    // 3) Nettoyage du chemin brut
    $clean = ltrim($path, '/'); // enlève les "/" au début

    // Ex : "tracking-admin/uploads/exp_xxx.png" -> "uploads/exp_xxx.png"
    if (strpos($clean, 'tracking-admin/uploads/') === 0) {
        $clean = substr($clean, strlen('tracking-admin/uploads/'));
    } elseif (strpos($clean, 'tracking-admin/') === 0) {
        // Ex : "tracking-admin/exp_xxx.png" -> "exp_xxx.png"
        $clean = substr($clean, strlen('tracking-admin/'));
    }

    // Ex : "uploads/exp_xxx.png" -> "exp_xxx.png"
    if (strpos($clean, 'uploads/') === 0) {
        $clean = substr($clean, strlen('uploads/'));
    }

    // 4) On reconstruit toujours vers .../tracking-admin/uploads/exp_xxx.png
    return $baseAdmin . '/uploads/' . $clean;
}

// Fallback pour h()
if (!function_exists('h')) {
    function h($s) {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}

// Fallback pour redirect()
if (!function_exists('redirect')) {
    function redirect(string $url) {
        header('Location: ' . $url);
        exit;
    }
}

/**
 * Charger les fonctions de notifications du back-office tracking-admin
 * Sans copier le fichier, on pointe vers /www/tracking-admin/notifications.php
 *
 * Structure vue en FTP :
 *   /
 *     livreur
 *     tracking
 *     www
 *       tracking-admin
 *
 * On est dans /livreur => ../www/tracking-admin/notifications.php
 */
$notifPath = __DIR__ . '/../www/tracking-admin/notifications.php';
if (file_exists($notifPath)) {
    require_once $notifPath;
} else {
    // Fallback éventuel si un jour tu copies notifications.php à côté de livreur.php
    if (file_exists(__DIR__ . '/notifications.php')) {
        require_once __DIR__ . '/notifications.php';
    }
}

$pdo = getPDO();

// ID du livreur (user Dolibarr) pour les stats + historique
$livreurId = (int)($_SESSION['livreur_user']['id'] ?? ($_SESSION['tracking_user']['id'] ?? 0));

// -----------------------------------------------------
// 1) RÉCUPÉRATION DU CODE SUIVI
// -----------------------------------------------------
$code = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = trim($_POST['code'] ?? '');
} else {
    $code = trim($_GET['code'] ?? '');
}

// -----------------------------------------------------
// 2) CHARGER LES STATUTS UTILES AU LIVREUR
// -----------------------------------------------------
$statutByCode = [];
$stmtStatus = $pdo->query("
    SELECT id, code, libelle
    FROM tx_statut_type
    WHERE code IN ('EN_LIV','LIVRAISON_ECHOUEE','LIVRE')
");
if ($stmtStatus) {
    foreach ($stmtStatus->fetchAll() as $row) {
        $statutByCode[$row['code']] = $row;
    }
}

// -----------------------------------------------------
// 3) FONCTION POUR CHARGER L'EXPÉDITION PAR TRACKING
// -----------------------------------------------------
function getExpeditionByCode(PDO $pdo, string $code): ?array {
    if ($code === '') {
        return null;
    }

    $sql = "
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

            st.code   AS statut_code,
            st.libelle AS statut_libelle,

            s.nom     AS dest_nom,
            s.address AS dest_adresse,
            s.town    AS dest_ville,
            s.zip     AS dest_cp,
            s.phone   AS dest_tel,
            s.email   AS dest_email

        FROM tx_expedition_tracking AS t
        JOIN llx_expedition AS e ON e.rowid = t.fk_expedition
        LEFT JOIN tx_statut_type AS st ON st.id = t.statut_actuel_id
        LEFT JOIN llx_societe AS s ON s.rowid = e.fk_soc
        WHERE t.tracking_number = :code
        LIMIT 1
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':code' => $code]);
    $exp = $stmt->fetch();
    if (!$exp) {
        return null;
    }
    if (empty($exp['tracking_id'])) {
        return null;
    }
    return $exp;
}

// -----------------------------------------------------
// 4) GESTION DES ACTIONS DU LIVREUR (POST)
// -----------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['action'])) {
    $action = $_POST['action'];

    // On recharge l'expédition à partir du code
    $exp = getExpeditionByCode($pdo, $code);
    if (!$exp) {
        redirect('livreur.php?code=' . urlencode($code) . '&err=nocolis');
    }
    $expId = (int)$exp['rowid'];

    // Répertoires / URL partagés avec tracking-admin
    $uploadDir = defined('TRACKING_UPLOADS_DIR')
        ? rtrim(TRACKING_UPLOADS_DIR, '/')
        : __DIR__ . '/uploads';

    $uploadUrlBase = defined('TRACKING_UPLOADS_URL')
        ? rtrim(TRACKING_UPLOADS_URL, '/')
        : 'uploads';

    // 4.a) Statuts simples : EN_LIV ou LIVRAISON_ECHOUEE
    if ($action === 'set_status_simple') {
        $statusCode = $_POST['status_code'] ?? '';
        $comment    = trim($_POST['comment'] ?? '');

        if (!isset($statutByCode[$statusCode])) {
            redirect('livreur.php?code=' . urlencode($code) . '&err=badstatus');
        }

        $stat = $statutByCode[$statusCode];

        // Mise à jour tx_expedition_tracking
        $sqlUpdate = "
            UPDATE tx_expedition_tracking
            SET
                statut_actuel_id   = :statut,
                date_statut_actuel = NOW(),
                est_nouveau        = 0,
                commentaire_internes = CONCAT(
                    IFNULL(commentaire_internes, ''),
                    :comment_append
                )
            WHERE fk_expedition = :exp_id
        ";
        $append = "\n[" . date('Y-m-d H:i:s') . " LIVREUR] "
                . ($comment !== '' ? $comment : ('Statut changé : ' . $stat['libelle']));

        $stmtUpdate = $pdo->prepare($sqlUpdate);
        $stmtUpdate->execute([
            ':statut'         => $stat['id'],
            ':exp_id'         => $expId,
            ':comment_append' => $append,
        ]);

        // Historique (on enregistre le user_id du livreur)
        $sqlHist = "
            INSERT INTO tx_expedition_historique
                (fk_expedition, statut_id, date_heure, commentaire, user_id)
            VALUES
                (:exp_id, :statut, NOW(), :commentaire, :user_id)
        ";
        $stmtHist = $pdo->prepare($sqlHist);
        $stmtHist->execute([
            ':exp_id'      => $expId,
            ':statut'      => $stat['id'],
            ':commentaire' => $comment !== '' ? $comment : ('Changement de statut (livreur) : ' . $stat['libelle']),
            ':user_id'     => $livreurId,
        ]);

        // Notification si fonction disponible (vient de notifications.php du tracking-admin)
        if (function_exists('notifyStatusChange')) {
            notifyStatusChange($exp, $stat, $comment);
        }

        redirect('livreur.php?code=' . urlencode($code) . '&ok=1');
    }

    // 4.b) Livraison finale (LIVRE) avec signature obligatoire + photo optionnelle
    if ($action === 'deliver') {
        if (!isset($statutByCode['LIVRE'])) {
            die("Statut 'LIVRE' non configuré dans tx_statut_type.");
        }
        $stat = $statutByCode['LIVRE'];

        $signatureData = $_POST['signature_data'] ?? '';
        $signatureName = trim($_POST['signature_name'] ?? '');

        if (empty($signatureData) || strpos($signatureData, 'data:image') !== 0) {
            redirect('livreur.php?code=' . urlencode($code) . '&err=nosign');
        }

        // Décodage signature
        $signatureData = preg_replace('#^data:image/\w+;base64,#i', '', $signatureData);
        $binarySign    = base64_decode($signatureData);
        if ($binarySign === false) {
            redirect('livreur.php?code=' . urlencode($code) . '&err=nosign');
        }

        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0775, true);
        }

        // Signature
        $fileSignName = 'exp_' . $expId . '_sign_liv_' . time() . '.png';
        $destSignPath = $uploadDir . '/' . $fileSignName;

        if (file_put_contents($destSignPath, $binarySign) === false) {
            redirect('livreur.php?code=' . urlencode($code) . '&err=nosign');
        }

        $urlSign     = $uploadUrlBase . '/' . $fileSignName;
        $commentSign = '[SIGNATURE_CLIENT_LIVREUR]';
        if ($signatureName !== '') {
            $commentSign .= ' ' . $signatureName;
        }

        // Enregistrer la signature en tant que photo liée
        $sqlInsertSign = "
            INSERT INTO tx_expedition_photo (fk_expedition, url_fichier, date_prise, commentaire)
            VALUES (:exp_id, :url, NOW(), :comment)
        ";
        $stmtSign = $pdo->prepare($sqlInsertSign);
        $stmtSign->execute([
            ':exp_id'  => $expId,
            ':url'     => $urlSign,
            ':comment' => $commentSign,
        ]);

        // Photo de livraison optionnelle
        $photoComment     = trim($_POST['photo_comment'] ?? '');
        $photoUrlForNotif = '';

        if (!empty($_FILES['photo']['name']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
            $tmpName  = $_FILES['photo']['tmp_name'];
            $origName = basename($_FILES['photo']['name']);
            $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

            $allowed = ['jpg', 'jpeg', 'png', 'webp'];
            if (in_array($ext, $allowed, true)) {
                $filePhotoName = 'exp_' . $expId . '_liv_' . time() . '.' . $ext;
                $destPhotoPath = $uploadDir . '/' . $filePhotoName;

                if (move_uploaded_file($tmpName, $destPhotoPath)) {
                    $urlPhoto = $uploadUrlBase . '/' . $filePhotoName;

                    $sqlInsertPhoto = "
                        INSERT INTO tx_expedition_photo (fk_expedition, url_fichier, date_prise, commentaire)
                        VALUES (:exp_id, :url, NOW(), :comment)
                    ";
                    $stmtPhoto = $pdo->prepare($sqlInsertPhoto);
                    $stmtPhoto->execute([
                        ':exp_id'  => $expId,
                        ':url'     => $urlPhoto,
                        ':comment' => $photoComment !== '' ? $photoComment : 'Photo de livraison (livreur)',
                    ]);

                    // URL absolue pour la notif e-mail (toujours via tracking-admin)
                    $relativePath = ltrim($urlPhoto, '/');
                    $baseAdminUrl = defined('TRACKING_ADMIN_BASE_URL')
                        ? rtrim(TRACKING_ADMIN_BASE_URL, '/')
                        : 'https://www.atmcommerce.com/tracking-admin';
                    $photoUrlForNotif = $baseAdminUrl . '/' . $relativePath;
                }
            }
        }

        // Mise à jour du statut en LIVRE
        $sqlUpdate = "
            UPDATE tx_expedition_tracking
            SET
                statut_actuel_id   = :statut,
                date_statut_actuel = NOW(),
                est_nouveau        = 0,
                commentaire_internes = CONCAT(
                    IFNULL(commentaire_internes, ''),
                    :comment_append
                )
            WHERE fk_expedition = :exp_id
        ";
        $append = "\n[" . date('Y-m-d H:i:s') . " LIVREUR] Colis livré (signature + photo éventuelle).";

        $stmtUpdate = $pdo->prepare($sqlUpdate);
        $stmtUpdate->execute([
            ':statut'         => $stat['id'],
            ':exp_id'         => $expId,
            ':comment_append' => $append,
        ]);

        // Historique (avec user_id du livreur)
        $sqlHist = "
            INSERT INTO tx_expedition_historique
                (fk_expedition, statut_id, date_heure, commentaire, user_id)
            VALUES
                (:exp_id, :statut, NOW(), :commentaire, :user_id)
        ";
        $stmtHist = $pdo->prepare($sqlHist);
        $stmtHist->execute([
            ':exp_id'      => $expId,
            ':statut'      => $stat['id'],
            ':commentaire' => 'Colis livré par le livreur (signature client + photo éventuelle).',
            ':user_id'     => $livreurId,
        ]);

        // Notifications (fonctions depuis tracking-admin/notifications.php)
        if (function_exists('notifyDeliveredWithPhoto') && $photoUrlForNotif !== '') {
            notifyDeliveredWithPhoto($exp, $photoUrlForNotif, $photoComment);
        } elseif (function_exists('notifyStatusChange')) {
            notifyStatusChange($exp, $stat, 'Colis livré (interface livreur).');
        }

        redirect('livreur.php?code=' . urlencode($code) . '&delivered=1');
    }
}

// -----------------------------------------------------
// 5) CHARGEMENT DES INFOS POUR AFFICHAGE (GET)
// -----------------------------------------------------
$exp = null;
if ($code !== '') {
    $exp = getExpeditionByCode($pdo, $code);
}

// Dernière signature client (faite via l'interface livreur)
$lastSignature     = null;
$lastSignatureUrl  = '';
$lastSignatureName = '';

if ($exp) {
    $sqlLastSign = "
        SELECT url_fichier, date_prise, commentaire
        FROM tx_expedition_photo
        WHERE fk_expedition = :exp_id
          AND commentaire LIKE '[SIGNATURE_CLIENT_LIVREUR]%'
        ORDER BY date_prise DESC
        LIMIT 1
    ";
    $stmtLast = $pdo->prepare($sqlLastSign);
    $stmtLast->execute([':exp_id' => (int)$exp['rowid']]);
    $lastSignature = $stmtLast->fetch();

    if ($lastSignature) {
        $lastSignatureUrl = resolvePhotoUrlFromDb($lastSignature['url_fichier'] ?? '');

        // Récupérer le nom du signataire depuis le commentaire
        $commentRaw = $lastSignature['commentaire'] ?? '';
        $parts = explode(']', $commentRaw, 2);
        if (count($parts) === 2) {
            $lastSignatureName = trim($parts[1]); // tout ce qu'il y a après ]
        }
    }
}

// Dernière photo de livraison (non signature)
$lastDeliveryPhoto        = null;
$lastDeliveryPhotoUrl     = '';
$lastDeliveryPhotoComment = '';

if ($exp) {
    $sqlLastPhoto = "
        SELECT url_fichier, date_prise, commentaire
        FROM tx_expedition_photo
        WHERE fk_expedition = :exp_id
          AND commentaire NOT LIKE '[SIGNATURE_CLIENT_LIVREUR]%'
          AND commentaire NOT LIKE '[SIGNATURE_CLIENT]%'
        ORDER BY date_prise DESC
        LIMIT 1
    ";
    $stmtP = $pdo->prepare($sqlLastPhoto);
    $stmtP->execute([':exp_id' => (int)$exp['rowid']]);
    $lastDeliveryPhoto = $stmtP->fetch();

    if ($lastDeliveryPhoto) {
        $lastDeliveryPhotoUrl     = resolvePhotoUrlFromDb($lastDeliveryPhoto['url_fichier'] ?? '');
        $lastDeliveryPhotoComment = $lastDeliveryPhoto['commentaire'] ?? '';
    }
}

// Nom du livreur (affiché dans le header)
if (!empty($_SESSION['livreur_user']['login'])) {
    $livreurName = $_SESSION['livreur_user']['login'];
} else {
    $livreurName = $_SESSION['tracking_user']['login'] ?? 'Livreur';
}

// Lien Google Maps
$mapsUrl = '';
if ($exp) {
    $addr = $exp['dest_adresse'] ?? '';
    $cp   = $exp['dest_cp'] ?? '';
    $town = $exp['dest_ville'] ?? '';
    $fullAddress = trim($addr . ' ' . $cp . ' ' . $town);
    if ($fullAddress !== '') {
        $mapsUrl = 'https://www.google.com/maps/search/?api=1&query=' . urlencode($fullAddress);
    }
}

$codeSuivi = $exp ? ($exp['tracking_number'] ?: $exp['ref']) : '';

// -----------------------------------------------------
// 6) LOGIQUE POUR GRISER LES BOUTONS SELON LE STATUT
// -----------------------------------------------------
$currentCode = $exp['statut_code'] ?? '';

$disabledEnLiv      = ($currentCode && in_array($currentCode, ['EN_LIV', 'LIVRE'], true)) ? 'disabled' : '';
$disabledFailed     = ($currentCode && in_array($currentCode, ['LIVRE'], true)) ? 'disabled' : '';
$disabledDeliver    = ($currentCode && $currentCode === 'LIVRE') ? 'disabled' : '';
$isAlreadyDelivered = ($currentCode === 'LIVRE');

// -----------------------------------------------------
// 7) STATISTIQUES : COLIS EN COURS DE LIVRAISON
// -----------------------------------------------------
$enLivTotal = 0;
$enLivMe    = 0;

try {
    // Tous les colis EN_LIV
    $sqlCountAll = "
        SELECT COUNT(*)
        FROM tx_expedition_tracking t
        JOIN tx_statut_type st ON st.id = t.statut_actuel_id
        WHERE st.code = 'EN_LIV'
    ";
    $enLivTotal = (int)$pdo->query($sqlCountAll)->fetchColumn();

    // Colis EN_LIV associés à ce livreur
    if ($livreurId > 0) {
        $sqlCountMe = "
            SELECT COUNT(DISTINCT t.fk_expedition)
            FROM tx_expedition_tracking t
            JOIN tx_statut_type st ON st.id = t.statut_actuel_id
            WHERE st.code = 'EN_LIV'
              AND EXISTS (
                  SELECT 1
                  FROM tx_expedition_historique h
                  WHERE h.fk_expedition = t.fk_expedition
                    AND h.statut_id = st.id
                    AND h.user_id = :uid
              )
        ";
        $stmtCountMe = $pdo->prepare($sqlCountMe);
        $stmtCountMe->execute([':uid' => $livreurId]);
        $enLivMe = (int)$stmtCountMe->fetchColumn();
    }
} catch (Exception $e) {
    // silencieux pour ne pas casser la page si souci
}

?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Livreur - Suivi colis</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <!-- Bootstrap + icônes -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">

    <style>
        body { background:#f4f5f7; font-family: system-ui, -apple-system, BlinkMacSystemFont,"Segoe UI",sans-serif; }
        .livreur-header { background:#222; color:#fff; padding:10px 15px; display:flex; justify-content:space-between; align-items:center; }
        .livreur-header .title { font-size:16px; font-weight:600; display:flex; align-items:center; gap:6px; }
        .livreur-header .user { font-size:13px; }
        .main-container { max-width:600px; margin:10px auto 20px; padding:0 10px 20px; }
        .card { border-radius:12px; }
        .big-action-btn { width:100%; padding:12px; font-size:15px; border-radius:10px; }
        .dest-block { font-size:14px; }
        .dest-block strong { font-size:15px; }
        .signature-pad-wrapper { border:1px solid #ced4da; border-radius:8px; background:#fff; overflow:hidden; }
        #signature-pad { width:100%; height:180px; touch-action:none; }
        .info-badge { font-size:12px; }
        .small-label { font-size:11px; text-transform:uppercase; letter-spacing:.05em; color:#777; }
        .btn[disabled] { opacity:0.6; pointer-events:none; }
        .stat-chip { font-size:12px; padding:4px 8px; border-radius:999px; background:#fff; border:1px solid rgba(255,255,255,.3);}
    </style>
</head>
<body>

<div class="livreur-header">
    <div class="title">
        <i class="bi bi-truck"></i> Interface livreur
    </div>
    <div class="d-flex align-items-center gap-2">
        <a href="index.php" class="btn btn-outline-light btn-sm">
            <i class="bi bi-house-door"></i>
        </a>
        <div class="user text-end">
            <div><?= h($livreurName) ?></div>
            <!--<div class="stat-chip">
                En cours : <strong><?= $enLivMe ?></strong> / <?= $enLivTotal ?> 
            </div>-->
        </div>
    </div>
</div>

<div class="main-container">

    <?php if (isset($_GET['ok']) && $_GET['ok'] == 1): ?>
        <div class="alert alert-success py-2">Statut mis à jour.</div>
    <?php endif; ?>

    <?php if (isset($_GET['delivered']) && $_GET['delivered'] == 1): ?>
        <div class="alert alert-success py-2">Livraison confirmée avec signature.</div>
    <?php endif; ?>

    <?php if (isset($_GET['err']) && $_GET['err'] === 'nosign'): ?>
        <div class="alert alert-danger py-2">Signature manquante ou invalide. Merci de refaire signer le client.</div>
    <?php endif; ?>

    <?php if (isset($_GET['err']) && $_GET['err'] === 'nocolis'): ?>
        <div class="alert alert-danger py-2">Aucun colis trouvé avec ce code.</div>
    <?php endif; ?>

    <?php if (isset($_GET['err']) && $_GET['err'] === 'badstatus'): ?>
        <div class="alert alert-danger py-2">Statut non autorisé pour le livreur.</div>
    <?php endif; ?>

    <?php if (!$exp): ?>

        <!-- Aucun colis : écran de recherche -->
        <div class="card shadow-sm mt-3">
            <div class="card-body">
                <h1 class="h5 mb-3 text-center">Rechercher un colis</h1>
                <p class="small text-muted text-center mb-3">
                    Scanne le code-barres (qui met ?code=...) ou tape le code de suivi.
                </p>
                <form method="get">
                    <div class="mb-3">
                        <label for="code" class="form-label small-label">Code suivi</label>
                        <input type="text" name="code" id="code"
                               class="form-control form-control-lg"
                               placeholder="Ex : SH2511-0024" autofocus>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-search"></i> Ouvrir le colis
                    </button>
                </form>
            </div>
        </div>

    <?php else: ?>

        <!-- Infos colis -->
        <div class="card shadow-sm mt-3">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start mb-2">
                    <div>
                        <div class="small-label mb-1">Code de suivi</div>
                        <div class="fw-bold"><?= h($codeSuivi) ?></div>
                        <div class="small text-muted">Réf interne : <?= h($exp['ref']) ?></div>
                    </div>
                    <div class="text-end">
                        <?php if (!empty($exp['statut_libelle'])): ?>
                            <span class="badge bg-primary info-badge"><?= h($exp['statut_libelle']) ?></span>
                        <?php endif; ?>
                        <div class="small text-muted mt-1">Créée le <?= h($exp['date_creation']) ?></div>
                    </div>
                </div>
                <hr class="my-2">
                <div class="dest-block mb-2">
                    <div class="small-label mb-1">Destinataire</div>
                    <strong><?= h($exp['dest_nom'] ?? '-') ?></strong><br>
                    <?= h($exp['dest_adresse'] ?? '-') ?><br>
                    <?= h($exp['dest_cp'] ?? '-') ?> <?= h($exp['dest_ville'] ?? '-') ?><br>
                    <?php if (!empty($exp['dest_tel'])): ?>
                        <a href="tel:<?= h($exp['dest_tel']) ?>" class="text-decoration-none">
                            <i class="bi bi-telephone"></i> <?= h($exp['dest_tel']) ?>
                        </a><br>
                    <?php endif; ?>
                    <?php if ($mapsUrl): ?>
                        <a href="<?= h($mapsUrl) ?>" target="_blank" class="small">
                            <i class="bi bi-geo-alt"></i> Ouvrir dans Maps
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Actions rapides -->
        <div class="card shadow-sm mt-3">
            <div class="card-body">
                <div class="small-label mb-2">Actions rapides</div>

                <?php if (isset($statutByCode['EN_LIV'])): ?>
                    <form method="post" class="mb-2">
                        <input type="hidden" name="code" value="<?= h($code) ?>">
                        <input type="hidden" name="action" value="set_status_simple">
                        <input type="hidden" name="status_code" value="EN_LIV">
                        <button type="submit" class="btn btn-warning text-dark big-action-btn"
                                <?= $disabledEnLiv ?>>
                            <i class="bi bi-play-circle"></i> Démarrer la livraison
                        </button>
                    </form>
                <?php endif; ?>

                <?php if (isset($statutByCode['LIVRAISON_ECHOUEE'])): ?>
                    <form method="post">
                        <input type="hidden" name="code" value="<?= h($code) ?>">
                        <input type="hidden" name="action" value="set_status_simple">
                        <input type="hidden" name="status_code" value="LIVRAISON_ECHOUEE">
                        <button type="submit" class="btn btn-outline-danger big-action-btn mb-2"
                                <?= $disabledFailed ?>>
                            <i class="bi bi-exclamation-circle"></i> Livraison échouée / client absent
                        </button>
                        <textarea name="comment"
                                  class="form-control form-control-sm"
                                  rows="2"
                                  placeholder="Ex : Client absent, avis de passage laissé... (optionnel)"></textarea>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <!-- Confirmation de livraison -->
        <div class="card shadow-sm mt-3 mb-4">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <div class="small-label">Confirmation de livraison</div>
                    <?php if ($isAlreadyDelivered): ?>
                        <span class="badge bg-success info-badge">Déjà marqué comme livré</span>
                    <?php endif; ?>
                </div>

                <?php if ($isAlreadyDelivered): ?>

                    <!-- MODE CONSULTATION : juste les infos finales -->
                    <?php if ($lastSignature && $lastSignatureUrl): ?>
                        <div class="mb-2">
                            <div class="small text-muted mb-1">
                                Dernière signature client :
                                <strong><?= h($lastSignature['date_prise']) ?></strong>
                            </div>
                            <?php if ($lastSignatureName !== ''): ?>
                                <div class="small mb-1">
                                    Nom du signataire (client) :
                                    <strong><?= h($lastSignatureName) ?></strong>
                                </div>
                            <?php endif; ?>
                            <img src="<?= h($lastSignatureUrl) ?>" alt="Signature client"
                                 class="img-fluid rounded border"
                                 style="max-height:140px;background:#fff;">
                        </div>
                    <?php endif; ?>

                    <?php if ($lastDeliveryPhoto && $lastDeliveryPhotoUrl): ?>
                        <hr class="my-3">
                        <div class="mb-2">
                            <div class="small text-muted mb-1">
                                Photo du colis (livraison)
                                <?php if (!empty($lastDeliveryPhoto['date_prise'])): ?>
                                    – <strong><?= h($lastDeliveryPhoto['date_prise']) ?></strong>
                                <?php endif; ?>
                            </div>
                            <img src="<?= h($lastDeliveryPhotoUrl) ?>" alt="Photo colis"
                                 class="img-fluid rounded border"
                                 style="max-height:180px;background:#fff;">
                            <?php if ($lastDeliveryPhotoComment !== ''): ?>
                                <p class="small mt-1 mb-0">
                                    Commentaire : <?= nl2br(h($lastDeliveryPhotoComment)) ?>
                                </p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                <?php else: ?>

                    <!-- MODE ACTION : signature + photo -->
                    <?php if ($lastSignature && $lastSignatureUrl): ?>
                        <div class="mb-2">
                            <div class="small text-muted">
                                Dernière signature client :
                                <strong><?= h($lastSignature['date_prise']) ?></strong>
                            </div>
                            <img src="<?= h($lastSignatureUrl) ?>" alt="Dernière signature"
                                 class="img-fluid rounded border"
                                 style="max-height:120px;background:#fff;">
                        </div>
                        <hr class="my-2">
                    <?php endif; ?>

                    <p class="small text-muted">
                        1. Fais signer le client sur l'écran. 2. (Optionnel) prends une photo. 3. Valide la livraison.
                    </p>

                    <form method="post" enctype="multipart/form-data" onsubmit="return submitSignature();">
                        <input type="hidden" name="code" value="<?= h($code) ?>">
                        <input type="hidden" name="action" value="deliver">
                        <input type="hidden" name="signature_data" id="signature_data">

                        <div class="mb-2">
                            <label for="signature_name" class="form-label small-label">Nom du signataire (client)</label>
                            <input type="text" name="signature_name" id="signature_name"
                                   class="form-control form-control-sm"
                                   placeholder="Nom et prénom du client">
                        </div>

                        <div class="signature-pad-wrapper mb-2">
                            <canvas id="signature-pad"></canvas>
                        </div>

                        <div class="d-flex justify-content-between mb-3">
                            <button type="button" class="btn btn-outline-secondary btn-sm"
                                    onclick="clearSignature();">
                                <i class="bi bi-eraser"></i> Effacer
                            </button>
                            <span class="small text-muted align-self-center">Signature obligatoire</span>
                        </div>

                        <div class="mb-2">
                            <label for="photo" class="form-label small-label">Photo du colis (optionnel)</label>
                            <input type="file" name="photo" id="photo"
                                   class="form-control form-control-sm"
                                   accept="image/*" capture="environment">
                        </div>

                        <div class="mb-3">
                            <textarea name="photo_comment"
                                      class="form-control form-control-sm"
                                      rows="2"
                                      placeholder="Ex : remis en main propre, laissé devant la porte..."></textarea>
                        </div>

                        <button type="submit" class="btn btn-success big-action-btn">
                            <i class="bi bi-check2-circle"></i> Confirmer la livraison
                        </button>
                    </form>

                <?php endif; ?>
            </div>
        </div>

    <?php endif; ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
// ==== Signature pad (canvas) ====
let canvas, ctx;
let drawing = false;
let lastX = 0, lastY = 0;

window.addEventListener('load', function() {
    canvas = document.getElementById('signature-pad');
    if (!canvas) return; // pas de canvas si colis déjà livré

    ctx = canvas.getContext('2d');
    const rect = canvas.getBoundingClientRect();
    canvas.width = rect.width;
    canvas.height = 180;
    ctx.lineWidth = 2;
    ctx.lineCap = 'round';
    ctx.strokeStyle = '#000';

    // Souris
    canvas.addEventListener('mousedown', startDraw);
    canvas.addEventListener('mousemove', draw);
    canvas.addEventListener('mouseup', endDraw);
    canvas.addEventListener('mouseleave', endDraw);

    // Touch
    canvas.addEventListener('touchstart', startDrawTouch, {passive:false});
    canvas.addEventListener('touchmove', drawTouch, {passive:false});
    canvas.addEventListener('touchend', endDrawTouch);
    canvas.addEventListener('touchcancel', endDrawTouch);
});

function getCanvasPos(event) {
    const rect = canvas.getBoundingClientRect();
    return { x: event.clientX - rect.left, y: event.clientY - rect.top };
}

function startDraw(e) {
    drawing = true;
    const pos = getCanvasPos(e);
    lastX = pos.x;
    lastY = pos.y;
}

function draw(e) {
    if (!drawing) return;
    e.preventDefault();
    const pos = getCanvasPos(e);
    ctx.beginPath();
    ctx.moveTo(lastX, lastY);
    ctx.lineTo(pos.x, pos.y);
    ctx.stroke();
    lastX = pos.x;
    lastY = pos.y;
}

function endDraw() { drawing = false; }

function startDrawTouch(e) {
    e.preventDefault();
    if (e.touches.length > 0) {
        const touch = e.touches[0];
        const rect = canvas.getBoundingClientRect();
        lastX = touch.clientX - rect.left;
        lastY = touch.clientY - rect.top;
        drawing = true;
    }
}

function drawTouch(e) {
    if (!drawing) return;
    e.preventDefault();
    if (e.touches.length > 0) {
        const touch = e.touches[0];
        const rect = canvas.getBoundingClientRect();
        const x = touch.clientX - rect.left;
        const y = touch.clientY - rect.top;
        ctx.beginPath();
        ctx.moveTo(lastX, lastY);
        ctx.lineTo(x, y);
        ctx.stroke();
        lastX = x;
        lastY = y;
    }
}

function endDrawTouch(e) {
    e.preventDefault();
    drawing = false;
}

function clearSignature() {
    if (!canvas || !ctx) return;
    ctx.clearRect(0, 0, canvas.width, canvas.height);
}

function submitSignature() {
    // Si pas de canvas (colis déjà livré), on bloque l'envoi
    if (!document.getElementById('signature-pad')) {
        return false;
    }
    const dataUrl = canvas.toDataURL('image/png');
    if (!dataUrl || dataUrl.indexOf('data:image/png') !== 0) {
        alert('Merci de faire signer le client avant de valider la livraison.');
        return false;
    }
    document.getElementById('signature_data').value = dataUrl;
    return true;
}
</script>
</body>
</html>
