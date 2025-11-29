<?php
// tracking_client / index : page publique de suivi colis

require_once __DIR__ . '/config.php';
$pdo = getPDO();

// URL publique du dossier tracking-admin (pour les photos)
if (!defined('TRACKING_ADMIN_BASE_URL')) {
    define('TRACKING_ADMIN_BASE_URL', 'https://www.atmcommerce.com/tracking-admin/');
}

// Fonction d'échappement au cas où h() n'est pas définie dans config.php
if (!function_exists('h')) {
    function h($s) {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}

$code = trim($_GET['code'] ?? '');
$exp = null;
$history = [];
$photos = [];
$etatLabel = null;
$etatClass = null;
$statutDisplay = null;
$currentStepIndex = null;

if ($code !== '') {
    // 1) Récupération de l'expédition via REF ou TRACKING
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
        WHERE e.ref = :code
           OR t.tracking_number = :code
        ORDER BY e.date_creation DESC
        LIMIT 1
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':code' => $code]);
    $exp = $stmt->fetch();

    if ($exp) {
        $expId = (int)$exp['fk_expedition'];

        // Déterminer état global
        if ($exp['est_nouveau']) {
            $etatLabel = 'En attente de traitement';
            $etatClass = 'badge bg-warning text-dark';
        } elseif ($exp['statut_code'] === 'LIVRE') {
            $etatLabel = 'Colis livré';
            $etatClass = 'badge bg-success';
        } else {
            $etatLabel = 'En cours de traitement';
            $etatClass = 'badge bg-info text-dark';
        }

        // Texte affiché pour le statut actuel
        if ($exp['statut_code'] === 'NOUVEAU') {
            $statutDisplay = 'En attente de traitement';
        } elseif (!empty($exp['statut_code'])) {
            $statutDisplay = $exp['statut_libelle'] . ' (' . $exp['statut_code'] . ')';
        } else {
            $statutDisplay = 'Statut en cours de synchronisation';
        }

        // 2) Historique
        $sqlHist = "
            SELECT h.date_heure, st.code, st.libelle, h.commentaire
            FROM tx_expedition_historique AS h
            JOIN tx_statut_type AS st ON st.id = h.statut_id
            WHERE h.fk_expedition = :exp
            ORDER BY h.date_heure ASC
        ";
        $stmtH = $pdo->prepare($sqlHist);
        $stmtH->execute([':exp' => $expId]);
        $history = $stmtH->fetchAll();

        // 3) Photos
        $sqlPhoto = "
            SELECT url_fichier, date_prise, commentaire
            FROM tx_expedition_photo
            WHERE fk_expedition = :exp
            ORDER BY date_prise ASC
        ";
        $stmtP = $pdo->prepare($sqlPhoto);
        $stmtP->execute([':exp' => $expId]);
        $photos = $stmtP->fetchAll();

        // 4) Calcul de la position du camion dans les étapes
        //    et MASQUAGE de l'étape "Point relais" si mode_livraison ≠ POINT_RELAIS
        $steps = [
            ['code' => 'NOUVEAU',      'label' => 'En attente'],
            ['code' => 'PREP',         'label' => 'Préparation'],
            ['code' => 'EN_LIV',       'label' => 'En livraison'],
            ['code' => 'POINT_RELAIS', 'label' => 'Point relais'],
            ['code' => 'LIVRE',        'label' => 'Livré'],
        ];

        // 🔒 Si le mode de livraison n'est pas POINT_RELAIS,
        // on enlève l'étape "Point relais" du schéma (le client ne doit pas la voir)
        $modeLivraison = $exp['mode_livraison'] ?? 'DOMICILE';
        if ($modeLivraison !== 'POINT_RELAIS') {
            $filtered = [];
            foreach ($steps as $st) {
                if ($st['code'] !== 'POINT_RELAIS') {
                    $filtered[] = $st;
                }
            }
            $steps = $filtered;
        }

        // Trouver l'index de l'étape courante
        $currentStepIndex = null;
        foreach ($steps as $idx => $step) {
            if ($exp['statut_code'] === $step['code']) {
                $currentStepIndex = $idx;
                break;
            }
        }

        // Si aucun statut connu (ex : null), on le place au début
        if ($currentStepIndex === null) {
            $currentStepIndex = 0;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Suivi de livraison</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <!-- BOOTSTRAP 5 -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ICONES -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">

    <style>
        html, body {
            height: 100%;
        }

        body {
            background: #f5f6f8;
            display: flex;
            flex-direction: column;
        }

        /* Le bloc principal prend toute la hauteur disponible */
        .tracking-container {
            max-width: 900px;
            flex: 1 0 auto;
        }

        /* Le footer reste collé en bas */
        footer {
            flex-shrink: 0;
        }

        /* Barre de progression avec camion */
        .tracking-steps {
            position: relative;
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin: 30px 0 10px;
        }

        .tracking-line {
            position: absolute;
            top: 20px;
            left: 10%;
            right: 10%;
            height: 4px;
            background: #dee2e6;
            z-index: 1;
        }

        .tracking-line-active {
            position: absolute;
            top: 20px;
            left: 10%;
            height: 4px;
            background: #0d6efd;
            z-index: 2;
            transition: width 0.4s ease;
        }

        .tracking-step {
            position: relative;
            z-index: 3;
            text-align: center;
            width: 20%;
        }

        .tracking-step .circle {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            border: 2px solid #adb5bd;
            background: #fff;
            margin: 0 auto 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            color: #6c757d;
        }

        .tracking-step.done .circle {
            background: #0d6efd;
            border-color: #0d6efd;
            color: #fff;
        }

        .tracking-step.current .circle {
            background: #fff;
            border-color: #0d6efd;
            color: #0d6efd;
            box-shadow: 0 0 0 4px rgba(13,110,253,0.2);
        }

        .tracking-step .label {
            font-size: 0.85rem;
            color: #6c757d;
        }

        .truck-icon {
            position: absolute;
            top: 5px;
            transform: translateX(-50%);
            font-size: 24px;
            z-index: 4;
            transition: left 0.4s ease;
        }

        .history-item {
            border-left: 3px solid #0d6efd;
            padding-left: 10px;
            margin-bottom: 12px;
        }

        .history-item .date {
            font-size: 0.8rem;
            color: #6c757d;
        }

        .history-item .status {
            font-weight: 600;
            font-size: 0.9rem;
        }

        .history-item .comment {
            font-size: 0.85rem;
        }

        /* MODE MOBILE - AFFICHAGE VERTICAL */
        @media (max-width: 768px) {
            .tracking-steps {
                flex-direction: column;
                align-items: flex-start;
                position: relative;
                padding-left: 35px;
            }

            .tracking-line,
            .tracking-line-active {
                display: none;
            }

            .truck-icon {
                position: absolute;
                left: 0px !important;
                transform: none;
                font-size: 22px;
            }

            .tracking-step {
                display: flex;
                align-items: center;
                width: auto;
                margin-bottom: 25px;
            }

            .tracking-step .circle {
                width: 34px;
                height: 34px;
                margin: 0;
                margin-right: 10px;
            }

            .tracking-step .label {
                font-size: 0.95rem;
            }

            /* Ligne verticale */
            .tracking-steps::before {
                content: "";
                position: absolute;
                left: 16px;
                top: 10px;
                bottom: 10px;
                width: 3px;
                background: #0d6efd33;
                z-index: 0;
            }
        }
    </style>
</head>
<body>

<div class="container tracking-container py-5">

    <!-- LOGO EN HAUT -->
    <div class="text-center mb-4">
        <img src="logo.png"
             alt="Logo ATM Commerce"
             class="img-fluid shadow-sm rounded"
             style="max-height: 90px; padding:8px; background:white; border-radius:10px;">
    </div>

    <!-- Titre -->
    <div class="text-center mb-4">
        <h1 class="h3 fw-bold mb-2">
            <i class="bi bi-truck"></i> Suivi de votre livraison
        </h1>
        <p class="text-muted mb-0">
            Saisissez votre numéro de suivi
        </p>
    </div>

    <!-- Formulaire de recherche -->
    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <form method="get" class="row g-3 align-items-center">
                <div class="col-12 col-md-9">
                    <label for="code" class="form-label small mb-1">Code de suivi</label>
                    <input
                        type="text"
                        id="code"
                        name="code"
                        class="form-control"
                        placeholder=""
                        value="<?= h($code) ?>"
                        required
                    >
                </div>
                <div class="col-12 col-md-3 d-grid mt-3 mt-md-4">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-search"></i> Suivre mon colis
                    </button>
                </div>
            </form>
        </div>
    </div>

    <?php if ($code !== '' && !$exp): ?>
        <!-- Aucun résultat -->
        <div class="alert alert-warning">
            Aucun colis trouvé pour le code <strong><?= h($code) ?></strong>.<br>
            Vérifiez le numéro ou contactez le service client.
        </div>
    <?php endif; ?>

    <?php if ($exp): ?>
        <!-- Bloc infos principales -->
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-3">
                    <div>
                        <h2 class="h5 mb-1">
                            Colis : <span class="text-primary"><?= h($exp['exp_ref']) ?></span>
                        </h2>
                        <p class="mb-0 small text-muted">
                            Tracking : <strong><?= h($exp['tracking_number']) ?></strong><br>
                            Créé le : <?= h($exp['date_creation']) ?>
                        </p>
                    </div>
                    <div class="mt-3 mt-md-0 text-md-end">
                        <?php if ($etatLabel): ?>
                            <div class="mb-1">
                                <span class="<?= $etatClass ?>"><?= h($etatLabel) ?></span>
                            </div>
                        <?php endif; ?>
                        <div class="small text-muted">
                            Dernière mise à jour :
                            <?= $exp['date_statut_actuel'] ? h($exp['date_statut_actuel']) : 'En cours de synchronisation' ?>
                        </div>
                    </div>
                </div>

                <!-- Schéma de progression -->
                <div class="tracking-steps">
                    <div class="tracking-line"></div>
                    <?php
                    // largeur de la ligne active : 80% (barre de 10% à 90%)
                    $percentActive = 0;
                    $nbSteps = count($steps);
                    $nbIntervals = max(1, $nbSteps - 1);
                    if ($currentStepIndex !== null) {
                        $percentActive = ($currentStepIndex / $nbIntervals) * 80;
                    }
                    ?>
                    <div class="tracking-line-active" style="width: <?= $percentActive ?>%;"></div>

                    <!-- Icône camion -->
                    <?php
                    // positions : réparties de 10% à 90% en fonction du nombre d'étapes
                    $nbSteps = count($steps);
                    $nbIntervals = max(1, $nbSteps - 1);
                    $truckLeft = 10 + ($currentStepIndex * (80 / $nbIntervals));
                    ?>
                    <div class="truck-icon truck-pos-<?= $currentStepIndex ?>">
                        <i class="bi bi-truck-front-fill text-primary"></i>
                    </div>

                    <style>
                        <?php
                        $nbStepsCss = count($steps);
                        $nbIntervalsCss = max(1, $nbStepsCss - 1);
                        for ($i = 0; $i < $nbStepsCss; $i++):
                            $leftDesktop = 10 + ($i * (80 / $nbIntervalsCss));
                            $topMobile = $i * 55;
                        ?>
                        .truck-pos-<?= $i ?> {
                            left: <?= $leftDesktop ?>%;
                        }

                        @media (max-width: 768px) {
                            .truck-pos-<?= $i ?> {
                                top: <?= $topMobile ?>px;
                                left: -25px;
                            }
                        }
                        <?php endfor; ?>
                    </style>

                    <?php foreach ($steps as $idx => $step): ?>
                        <?php
                        $stepClass = 'tracking-step';
                        if ($idx < $currentStepIndex) {
                            $stepClass .= ' done';
                        } elseif ($idx === $currentStepIndex) {
                            $stepClass .= ' current';
                        }
                        ?>
                        <div class="<?= $stepClass ?>">
                            <div class="circle">
                                <?php if ($idx < $currentStepIndex): ?>
                                    <i class="bi bi-check-lg"></i>
                                <?php elseif ($idx === $currentStepIndex): ?>
                                    <i class="bi bi-truck"></i>
                                <?php else: ?>
                                    <span><?= $idx + 1 ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="label"><?= h($step['label']) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="text-center mt-3 small text-muted">
                    Statut actuel : <strong><?= h($statutDisplay) ?></strong>
                </div>
            </div>
        </div>

        <!-- Historique -->
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <h3 class="h6 mb-3"><i class="bi bi-clock-history"></i> Historique du colis</h3>

                <?php if (empty($history)): ?>
                    <p class="text-muted small mb-0">Aucun historique détaillé enregistré pour le moment.</p>
                <?php else: ?>
                    <?php foreach ($history as $histo): ?>
                        <?php
                        if ($histo['code'] === 'NOUVEAU') {
                            $libelleHistDisplay = 'En attente de traitement';
                        } else {
                            $libelleHistDisplay = $histo['libelle'] . ' (' . $histo['code'] . ')';
                        }
                        ?>
                        <div class="history-item">
                            <div class="date"><?= h($histo['date_heure']) ?></div>
                            <div class="status"><?= h($libelleHistDisplay) ?></div>
                            <?php if (!empty($histo['commentaire'])): ?>
                                <div class="comment text-muted">
                                    <?= nl2br(h($histo['commentaire'])) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Photos -->
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <h3 class="h6 mb-3"><i class="bi bi-images"></i> Photos du colis</h3>

                <?php if (empty($photos)): ?>
                    <p class="text-muted small mb-0">
                        Aucune photo n'est disponible pour ce colis.
                    </p>
                <?php else: ?>
                    <div class="row g-3">
                        <?php foreach ($photos as $photo): ?>
                            <?php
                            $relativePath = ltrim($photo['url_fichier'], '/');
                            $photoUrl = TRACKING_ADMIN_BASE_URL . $relativePath;
                            ?>
                            <div class="col-6 col-md-4 col-lg-3">
                                <div class="card h-100">
                                    <img
                                        src="<?= h($photoUrl) ?>"
                                        class="card-img-top img-fluid"
                                        alt="Photo du colis"
                                        style="object-fit: cover; height: 160px;"
                                        onerror="this.style.display='none';"
                                    >
                                    <div class="card-body p-2">
                                        <p class="small mb-1">
                                            <strong><?= h($photo['date_prise']) ?></strong>
                                        </p>
                                        <?php if (!empty($photo['commentaire'])): ?>
                                            <p class="small mb-0 text-muted">
                                                <?= nl2br(h($photo['commentaire'])) ?>
                                            </p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

<footer class="mt-4">
    <div class="container py-4 border-top">
        <div class="row align-items-center gy-3">

            <!-- LOGO -->
            <div class="col-12 col-md-4 text-center text-md-start">
                <img src="logo.png"
                     alt="ATM Commerce"
                     class="img-fluid"
                     style="max-height:60px;">
            </div>

            <!-- TEXTE + EMAIL + MENTIONS -->
            <div class="col-12 col-md-8 text-center text-md-end small text-muted">
                <div class="mb-1">
                    <a href="https://atmcommerce.com/"
                       target="_blank"
                       class="text-decoration-none"
                       style="color:#0d6efd;">
                        www.atmcommerce.com
                    </a>
                </div>
                <div>
                    <a href="mailto:contact@atmcommerce.com"
                       class="text-decoration-none me-3"
                       style="color:#0d6efd;">
                        contact@atmcommerce.com
                    </a>
                    <a href="https://atmcommerce.com/mentions-legales/"
                       target="_blank"
                       class="text-decoration-none"
                       style="color:#0d6efd;">
                        Mentions légales
                    </a>
                </div>
            </div>

        </div>
    </div>
</footer>

</body>
</html>
