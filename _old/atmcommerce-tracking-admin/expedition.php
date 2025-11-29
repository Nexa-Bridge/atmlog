<?php
// expedition.php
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

// Récupérer les infos de l'expédition (Dolibarr + tracking + destinataire)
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

        st.code AS statut_code,
        st.libelle AS statut_libelle,

        -- Infos destinataire depuis Dolibarr
        s.nom     AS dest_nom,
        s.address AS dest_adresse,
        s.town    AS dest_ville,
        s.zip     AS dest_cp

    FROM llx_expedition AS e
    LEFT JOIN tx_expedition_tracking AS t ON t.fk_expedition = e.rowid
    LEFT JOIN tx_statut_type AS st ON st.id = t.statut_actuel_id
    LEFT JOIN llx_societe AS s ON s.rowid = e.fk_soc
    WHERE e.rowid = :id
";
$stmt = $pdo->prepare($sql);
$stmt->execute([':id' => $expId]);
$exp = $stmt->fetch();

if (!$exp || !$exp['tracking_id']) {
    die("Cette expédition n'est pas encore synchronisée. Retour à la <a href='index.php'>liste</a>.");
}

// Récupérer la liste de statuts possibles
$statuts = $pdo->query("
    SELECT id, code, libelle 
    FROM tx_statut_type 
    WHERE actif = 1 
    ORDER BY ordre_affichage ASC
")->fetchAll();

// Gestion du POST (mise à jour statut / mode / commentaire)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_status') {
    $mode = $_POST['mode_livraison'] ?? '';
    $statutId = isset($_POST['statut_id']) ? (int) $_POST['statut_id'] : 0;
    $commentaire = trim($_POST['commentaire'] ?? '');

    $validModes = ['DOMICILE', 'POINT_RELAIS'];
    if (!in_array($mode, $validModes, true)) {
        $mode = $exp['mode_livraison'] ?: 'DOMICILE';
    }

    // Vérifier que le statut existe
    $stmtStat = $pdo->prepare("SELECT id, code, libelle FROM tx_statut_type WHERE id = :id");
    $stmtStat->execute([':id' => $statutId]);
    $stat = $stmtStat->fetch();

    if ($stat) {
        // Texte à ajouter dans commentaire_internes
        $commentAppend = '';
        if ($commentaire !== '') {
            $commentAppend = "\n[" . date('Y-m-d H:i:s') . "] " . $commentaire;
        }

        // Mettre à jour la table tracking
        $sqlUpdate = "
            UPDATE tx_expedition_tracking
            SET
                mode_livraison = :mode,
                statut_actuel_id = :statut,
                date_statut_actuel = NOW(),
                commentaire_internes = CONCAT(IFNULL(commentaire_internes, ''), :comment_append),
                est_nouveau = 0
            WHERE fk_expedition = :exp
        ";

        $stmtUpdate = $pdo->prepare($sqlUpdate);
        $stmtUpdate->execute([
            ':mode'           => $mode,
            ':statut'         => $stat['id'],
            ':comment_append' => $commentAppend,
            ':exp'            => $expId,
        ]);

        // Insérer dans l'historique
        $sqlHist = "
            INSERT INTO tx_expedition_historique
                (fk_expedition, statut_id, date_heure, commentaire, user_id)
            VALUES
                (:exp, :statut, NOW(), :commentaire, NULL)
        ";
        $stmtHist = $pdo->prepare($sqlHist);
        $stmtHist->execute([
            ':exp'         => $expId,
            ':statut'      => $stat['id'],
            ':commentaire' => $commentaire !== '' ? $commentaire : ('Changement de statut vers : ' . $stat['libelle']),
        ]);

        redirect('expedition.php?exp=' . $expId . '&updated=1');
    }
}

// Gestion upload photo
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload_photo') {
    if (!empty($_FILES['photo']['name']) && $_FILES['photo']['error'] === UPLOAD_ERR_OK) {
        $uploadDir = __DIR__ . '/uploads';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0775, true);
        }

        $tmpName = $_FILES['photo']['tmp_name'];
        $origName = basename($_FILES['photo']['name']);
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        $allowed = ['jpg', 'jpeg', 'png', 'webp'];
        if (!in_array($ext, $allowed, true)) {
            die('Format de fichier non autorisé.');
        }

        $newName = 'exp_' . $expId . '_' . time() . '.' . $ext;
        $destPath = $uploadDir . '/' . $newName;
        if (move_uploaded_file($tmpName, $destPath)) {
            // Enregistrer en base (URL relative)
            $url = 'uploads/' . $newName;
            $comment = trim($_POST['photo_comment'] ?? '');

            $sqlPhoto = "
                INSERT INTO tx_expedition_photo
                    (fk_expedition, url_fichier, date_prise, commentaire, pris_par_user_id)
                VALUES
                    (:exp, :url, NOW(), :commentaire, NULL)
            ";
            $stmtPhoto = $pdo->prepare($sqlPhoto);
            $stmtPhoto->execute([
                ':exp'         => $expId,
                ':url'         => $url,
                ':commentaire' => $comment,
            ]);

            redirect('expedition.php?exp=' . $expId . '&photo=1');
        } else {
            die("Erreur lors de l'enregistrement du fichier.");
        }
    } else {
        die('Aucune photo envoyée.');
    }
}

// Recharger les infos après éventuelle mise à jour
$stmt = $pdo->prepare($sql);
$stmt->execute([':id' => $expId]);
$exp = $stmt->fetch();

// 🔹 Récupérer le dernier livreur ayant agi sur cette expédition
$livreur       = getLastLivreurForExp($pdo, (int)$expId);
$livreurName   = $livreur ? trim(($livreur['firstname'] ?? '') . ' ' . ($livreur['lastname'] ?? '')) : null;

// Détermination de l'état global (Non traitée / En cours / Terminée)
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

// Libellé statut pour affichage
$statutDisplay = '';
if ($exp['statut_code'] === 'NOUVEAU') {
    $statutDisplay = 'En attente de traitement';
} elseif ($exp['statut_code']) {
    $statutDisplay = $exp['statut_libelle'] . ' (' . $exp['statut_code'] . ')';
}

// Récupérer l'historique
$sqlHistList = "
    SELECT h.date_heure, st.code, st.libelle, h.commentaire
    FROM tx_expedition_historique AS h
    JOIN tx_statut_type AS st ON st.id = h.statut_id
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
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Expédition <?= h($exp['ref']) ?> - Admin</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<header>
    <h1>Expédition <?= h($exp['ref']) ?> / Tracking <?= h($exp['tracking_number']) ?></h1>
    <span class="user-info">
        Connecté : <?= h($_SESSION['tracking_user']['login'] ?? '') ?>
    </span>
    <a href="logout.php" class="btn btn-sm btn-secondary">Déconnexion</a>
    <a href="index.php?sync=1" class="btn btn-sm">🔄 Synchroniser avec Dolibarr</a>
    <div>
        <a href="index.php" class="btn btn-sm btn-secondary">⬅ Retour à la liste</a>
        <a href="gestion.php?exp=<?= (int)$expId ?>" class="btn btn-sm">⚙ Gérer (nouvelle page)</a>
        <a href="historique.php?exp=<?= (int)$expId ?>" class="btn btn-sm">🕒 Historique détaillé</a>
    </div>
</header>

<div class="container">
    <?php if (isset($_GET['updated'])): ?>
        <p>✅ Statut mis à jour.</p>
    <?php endif; ?>
    <?php if (isset($_GET['photo'])): ?>
        <p>📷 Photo enregistrée.</p>
    <?php endif; ?>

    <section>
        <h2>Informations générales</h2>
        <p><strong>Référence Dolibarr :</strong> <?= h($exp['ref']) ?></p>
        <p><strong>Tracking :</strong> <?= h($exp['tracking_number']) ?></p>
        <p><strong>Date création :</strong> <?= h($exp['date_creation']) ?></p>
        <p><strong>Mode de livraison :</strong> <?= h($exp['mode_livraison']) ?></p>
        <p><strong>Statut actuel :</strong>
            <?php if ($statutDisplay): ?>
                <?= h($statutDisplay) ?>
            <?php else: ?>
                -
            <?php endif; ?>
        </p>
        <p><strong>État :</strong> <?= h($etatLabel) ?></p>

        <p><strong>Livreur en charge :</strong>
            <?php if ($livreurName): ?>
                <span class="badge-livreur"><?= h($livreurName) ?></span>
            <?php else: ?>
                <span class="badge-livreur badge-livreur-none">Non assigné</span>
            <?php endif; ?>
        </p>
    </section>

    <section>
        <h2>Informations destinataire</h2>
        <p><strong>Nom / Raison sociale :</strong> <?= h($exp['dest_nom'] ?? '-') ?></p>
        <p><strong>Adresse :</strong> <?= h($exp['dest_adresse'] ?? '-') ?></p>
        <p><strong>Ville :</strong> <?= h($exp['dest_ville'] ?? '-') ?></p>
        <p><strong>Code postal :</strong> <?= h($exp['dest_cp'] ?? '-') ?></p>
    </section>

    <section>
        <h2>Mettre à jour le statut</h2>
        <form method="post">
            <input type="hidden" name="action" value="update_status">

            <label for="mode_livraison">Mode de livraison</label>
            <select name="mode_livraison" id="mode_livraison">
                <option value="DOMICILE" <?= $exp['mode_livraison'] === 'DOMICILE' ? 'selected' : '' ?>>
                    Livraison à domicile
                </option>
                <option value="POINT_RELAIS" <?= $exp['mode_livraison'] === 'POINT_RELAIS' ? 'selected' : '' ?>>
                    Livraison point de retrait
                </option>
            </select>

            <label for="statut_id">Statut</label>
            <select name="statut_id" id="statut_id">
                <?php foreach ($statuts as $s): ?>
                    <?php
                    if ($s['code'] === 'NOUVEAU') {
                        $libelleOption = 'En attente de traitement';
                    } else {
                        $libelleOption = $s['libelle'] . ' (' . $s['code'] . ')';
                    }
                    ?>
                    <option value="<?= (int)$s['id'] ?>" <?= $s['id'] == $exp['statut_actuel_id'] ? 'selected' : '' ?>>
                        <?= h($libelleOption) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <label for="commentaire">Commentaire (sera enregistré dans l'historique)</label>
            <textarea
                name="commentaire"
                id="commentaire"
                placeholder="Ex : Colis remis au livreur, départ dépôt..."></textarea>

            <br><br>
            <button type="submit" class="btn">💾 Enregistrer le statut</button>
        </form>
    </section>

    <section>
        <h2>Historique du colis</h2>
        <?php if (empty($history)): ?>
            <p>Aucun historique pour le moment.</p>
        <?php else: ?>
            <div class="timeline">
                <?php foreach ($history as $histo): ?>
                    <?php
                    if ($histo['code'] === 'NOUVEAU') {
                        $libelleHistDisplay = 'En attente de traitement';
                    } else {
                        $libelleHistDisplay = $histo['libelle'] . ' (' . $histo['code'] . ')';
                    }
                    ?>
                    <div class="timeline-item">
                        <time><?= h($histo['date_heure']) ?></time><br>
                        <span class="label"><?= h($libelleHistDisplay) ?></span><br>
                        <span><?= nl2br(h($histo['commentaire'])) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <section>
        <h2>Photos de livraison</h2>
        <?php if (empty($photos)): ?>
            <p>Aucune photo enregistrée.</p>
        <?php else: ?>
            <div class="photos">
                <?php foreach ($photos as $p): ?>
                    <div>
                        <img src="<?= h($p['url_fichier']) ?>" alt="">
                        <div style="font-size:12px;">
                            <strong><?= h($p['date_prise']) ?></strong><br>
                            <?= nl2br(h($p['commentaire'])) ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <h3>Ajouter une photo</h3>
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="action" value="upload_photo">
            <label for="photo">Fichier</label>
            <input type="file" name="photo" id="photo" required>

            <label for="photo_comment">Commentaire</label>
            <textarea
                name="photo_comment"
                id="photo_comment"
                placeholder="Ex : Signature du client, colis livré..."></textarea>

            <br><br>
            <button type="submit" class="btn">📷 Envoyer la photo</button>
        </form>
    </section>

</div>
</body>
</html>
