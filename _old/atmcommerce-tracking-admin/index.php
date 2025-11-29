<?php
// index.php
session_start();
if (empty($_SESSION['tracking_user'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config.php';

$pdo = getPDO();

// --- Synchronisation avec Dolibarr ---
if (isset($_GET['sync']) && $_GET['sync'] === '1') {
    $sql = "
        INSERT INTO tx_expedition_tracking
            (fk_expedition, tracking_number, est_nouveau, mode_livraison, statut_actuel_id, date_statut_actuel, created_at)
        SELECT
            e.rowid,
            e.tracking_number,
            1,
            'DOMICILE',
            st.id,
            NOW(),
            NOW()
        FROM llx_expedition AS e
        JOIN tx_statut_type AS st ON st.code = 'NOUVEAU'
        LEFT JOIN tx_expedition_tracking AS t ON t.fk_expedition = e.rowid
        WHERE t.fk_expedition IS NULL
          AND e.tracking_number IS NOT NULL
          AND e.tracking_number <> ''
    ";
    $inserted = $pdo->exec($sql);
    header('Location: index.php?synced=' . intval($inserted));
    exit;
}

// --- Récupération des statuts pour le filtre ---
$statutsList = $pdo->query("
    SELECT code, libelle 
    FROM tx_statut_type 
    WHERE actif = 1 
    ORDER BY ordre_affichage ASC
")->fetchAll();

// --- Filtres depuis GET (liste) ---
$filters = [
    'ref'      => $_GET['ref']      ?? '',
    'tracking' => $_GET['tracking'] ?? '',
    'nom'      => $_GET['nom']      ?? '',
    'tel'      => $_GET['tel']      ?? '',
    'email'    => $_GET['email']    ?? '',
    'adresse'  => $_GET['adresse']  ?? '',
    'ville'    => $_GET['ville']    ?? '',
    'cp'       => $_GET['cp']       ?? '',
    'mode'     => $_GET['mode']     ?? '',
    'statut'   => $_GET['statut']   ?? '',
    'etat'     => $_GET['etat']     ?? '',
    'date'     => $_GET['date']     ?? '',
];

$where  = [];
$params = [];

// Filtre Réf
if ($filters['ref'] !== '') {
    $where[] = 'e.ref LIKE :ref';
    $params[':ref'] = '%' . $filters['ref'] . '%';
}

// Filtre Tracking
if ($filters['tracking'] !== '') {
    $where[] = 't.tracking_number LIKE :tracking';
    $params[':tracking'] = '%' . $filters['tracking'] . '%';
}

// Filtre Nom
if ($filters['nom'] !== '') {
    $where[] = 's.nom LIKE :nom';
    $params[':nom'] = '%' . $filters['nom'] . '%';
}

// Filtre Téléphone
if ($filters['tel'] !== '') {
    $where[] = 's.phone LIKE :tel';
    $params[':tel'] = '%' . $filters['tel'] . '%';
}

// Filtre Email
if ($filters['email'] !== '') {
    $where[] = 's.email LIKE :email';
    $params[':email'] = '%' . $filters['email'] . '%';
}

// Filtre Adresse
if ($filters['adresse'] !== '') {
    $where[] = 's.address LIKE :adresse';
    $params[':adresse'] = '%' . $filters['adresse'] . '%';
}

// Filtre Ville
if ($filters['ville'] !== '') {
    $where[] = 's.town LIKE :ville';
    $params[':ville'] = '%' . $filters['ville'] . '%';
}

// Filtre Code postal
if ($filters['cp'] !== '') {
    $where[] = 's.zip LIKE :cp';
    $params[':cp'] = '%' . $filters['cp'] . '%';
}

// Filtre Mode
if ($filters['mode'] !== '') {
    $where[] = 't.mode_livraison = :mode';
    $params[':mode'] = $filters['mode'];
}

// Filtre Statut
if ($filters['statut'] !== '') {
    $where[] = 'st.code = :statut';
    $params[':statut'] = $filters['statut'];
}

// Filtre État (Non traitée / En cours / Terminée)
if ($filters['etat'] === 'non_traitee') {
    $where[] = 't.est_nouveau = 1';
} elseif ($filters['etat'] === 'en_cours') {
    $where[] = "t.est_nouveau = 0 AND (st.code IS NULL OR st.code <> 'LIVRE')";
} elseif ($filters['etat'] === 'terminee') {
    $where[] = "st.code = 'LIVRE'";
}

// Filtre date statut
if ($filters['date'] !== '') {
    $where[] = 'DATE(t.date_statut_actuel) = :date';
    $params[':date'] = $filters['date'];
}

$whereSql = '';
if (!empty($where)) {
    $whereSql = 'WHERE ' . implode(' AND ', $where);
}

// --- Requête liste ---
$sqlList = "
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
        e.date_creation,

        s.nom     AS dest_nom,
        s.address AS dest_adresse,
        s.town    AS dest_ville,
        s.zip     AS dest_cp,
        s.phone   AS dest_tel,
        s.email   AS dest_email

    FROM tx_expedition_tracking AS t
    JOIN llx_expedition AS e ON e.rowid = t.fk_expedition
    LEFT JOIN llx_societe AS s ON s.rowid = e.fk_soc
    LEFT JOIN tx_statut_type AS st ON st.id = t.statut_actuel_id
    $whereSql
    ORDER BY e.date_creation DESC
    LIMIT 300
";

$stmt = $pdo->prepare($sqlList);
$stmt->execute($params);
$rows = $stmt->fetchAll();

// --- Compteurs ---
$totalCount = (int)$pdo->query("SELECT COUNT(*) FROM tx_expedition_tracking")->fetchColumn();

$nonTraiteeCount = (int)$pdo->query("
    SELECT COUNT(*)
    FROM tx_expedition_tracking AS t
    WHERE t.est_nouveau = 1
")->fetchColumn();

$enCoursCount = (int)$pdo->query("
    SELECT COUNT(*)
    FROM tx_expedition_tracking AS t
    LEFT JOIN tx_statut_type AS st ON st.id = t.statut_actuel_id
    WHERE t.est_nouveau = 0
      AND (st.code IS NULL OR st.code <> 'LIVRE')
")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Suivi des expéditions - Admin</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <!-- BOOTSTRAP 5 -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- ICONES -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <!-- STYLE -->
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
            <a href="index.php?sync=1" class="btn btn-sm btn-outline-light">
                <i class="bi bi-arrow-repeat"></i> Synchroniser Dolibarr
            </a>
            <a href="logout.php" class="btn btn-sm btn-danger">
                <i class="bi bi-box-arrow-right"></i> Déconnexion
            </a>
        </div>
    </div>
</header>

<div class="container py-4">

    <?php if (isset($_GET['synced'])): ?>
        <div class="alert alert-success small">
            <strong><?= intval($_GET['synced']) ?></strong> nouvelle(s) expédition(s) importée(s) depuis Dolibarr.
        </div>
    <?php endif; ?>

    <!-- Dashboard -->
    <div class="row g-3 mb-4">
        <div class="col-12">
            <h2 class="h4 fw-bold mb-3">Tableau de bord</h2>
        </div>

        <div class="col-md-4">
            <a href="index.php" class="text-decoration-none">
                <div class="card shadow-sm h-100">
                    <div class="card-body text-center">
                        <div class="mb-2"><i class="bi bi-list-ul fs-1"></i></div>
                        <h5 class="card-title mb-1">Toute la liste</h5>
                        <p class="text-muted mb-2 small">Tous les colis suivis</p>
                        <span class="badge bg-primary fs-6 px-3 py-2"><?= $totalCount ?></span>
                    </div>
                </div>
            </a>
        </div>

        <div class="col-md-4">
            <a href="index.php?etat=non_traitee" class="text-decoration-none">
                <div class="card shadow-sm h-100">
                    <div class="card-body text-center">
                        <div class="mb-2"><i class="bi bi-exclamation-circle fs-1 text-warning"></i></div>
                        <h5 class="card-title mb-1">Colis non traités</h5>
                        <p class="text-muted mb-2 small">En attente de première action</p>
                        <span class="badge bg-warning text-dark fs-6 px-3 py-2"><?= $nonTraiteeCount ?></span>
                    </div>
                </div>
            </a>
        </div>

        <div class="col-md-4">
            <a href="index.php?etat=en_cours" class="text-decoration-none">
                <div class="card shadow-sm h-100">
                    <div class="card-body text-center">
                        <div class="mb-2"><i class="bi bi-truck fs-1 text-info"></i></div>
                        <h5 class="card-title mb-1">Colis en cours de traitement</h5>
                        <p class="text-muted mb-2 small">Préparation / livraison en cours</p>
                        <span class="badge bg-info text-dark fs-6 px-3 py-2"><?= $enCoursCount ?></span>
                    </div>
                </div>
            </a>
        </div>
    </div>

    <!-- Recherche globale -->
    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <form method="get" action="search.php" class="mb-0">
                <div class="row g-2 align-items-center">
                    <div class="col-12 col-md-8">
                        <label class="form-label mb-1 small">Recherche directe (référence Dolibarr ou tracking)</label>
                        <div class="input-group">
                            <input type="text"
                                   name="code"
                                   class="form-control"
                                   placeholder="référence Dolibarr ou tracking"
                                   required>
                            <button class="btn btn-primary" type="submit">
                                <i class="bi bi-search"></i> Chercher
                            </button>
                        </div>
                    </div>
                    <div class="col-12 col-md-4 text-md-end mt-2 mt-md-4">
                        <a href="index.php" class="btn btn-outline-secondary btn-sm">
                            <i class="bi bi-x-circle"></i> Réinitialiser la liste
                        </a>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- Liste détaillée -->
    <section class="card shadow-sm">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h2 class="h5 mb-0">Liste des expéditions suivies</h2>

                <div class="dropdown">
                    <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" id="dropdownColonnes" data-bs-toggle="dropdown" aria-expanded="false">
                        Colonnes
                    </button>
                    <div class="dropdown-menu dropdown-menu-end p-2 small" aria-labelledby="dropdownColonnes" style="min-width: 230px;">
                        <strong class="d-block mb-1">Afficher / masquer</strong>

                        <div class="form-check">
                            <input class="form-check-input col-toggle" type="checkbox" id="col_nom" data-col-key="col_nom" checked>
                            <label class="form-check-label" for="col_nom">Nom / Prénom</label>
                        </div>

                        <div class="form-check">
                            <input class="form-check-input col-toggle" type="checkbox" id="col_tel" data-col-key="col_tel" checked>
                            <label class="form-check-label" for="col_tel">Téléphone</label>
                        </div>

                        <div class="form-check">
                            <input class="form-check-input col-toggle" type="checkbox" id="col_email" data-col-key="col_email" checked>
                            <label class="form-check-label" for="col_email">Email</label>
                        </div>

                        <div class="form-check">
                            <input class="form-check-input col-toggle" type="checkbox" id="col_adresse" data-col-key="col_adresse" checked>
                            <label class="form-check-label" for="col_adresse">Adresse</label>
                        </div>

                        <div class="form-check">
                            <input class="form-check-input col-toggle" type="checkbox" id="col_ville" data-col-key="col_ville" checked>
                            <label class="form-check-label" for="col_ville">Ville</label>
                        </div>

                        <div class="form-check">
                            <input class="form-check-input col-toggle" type="checkbox" id="col_cp" data-col-key="col_cp" checked>
                            <label class="form-check-label" for="col_cp">Code postal</label>
                        </div>

                        <div class="form-check">
                            <input class="form-check-input col-toggle" type="checkbox" id="col_mode" data-col-key="col_mode" checked>
                            <label class="form-check-label" for="col_mode">Mode de livraison</label>
                        </div>

                        <div class="form-check">
                            <input class="form-check-input col-toggle" type="checkbox" id="col_statut" data-col-key="col_statut" checked>
                            <label class="form-check-label" for="col_statut">Statut</label>
                        </div>

                        <div class="form-check">
                            <input class="form-check-input col-toggle" type="checkbox" id="col_etat" data-col-key="col_etat" checked>
                            <label class="form-check-label" for="col_etat">État global</label>
                        </div>

                        <div class="form-check">
                            <input class="form-check-input col-toggle" type="checkbox" id="col_date" data-col-key="col_date" checked>
                            <label class="form-check-label" for="col_date">Date statut</label>
                        </div>
                    </div>
                </div>
            </div>

            <form method="get" class="filters-form">
                <div class="table-responsive">
                    <table class="table table-sm table-striped align-middle">
                        <thead>
                        <tr>
                            <th>Réf. Dolibarr</th>
                            <th>Tracking</th>
                            <th data-col="col_nom">Nom / Prénom</th>
                            <th data-col="col_tel">Téléphone</th>
                            <th data-col="col_email">Email</th>
                            <th data-col="col_adresse">Adresse</th>
                            <th data-col="col_ville">Ville</th>
                            <th data-col="col_cp">Code postal</th>
                            <th data-col="col_mode">Mode</th>
                            <th data-col="col_statut">Statut</th>
                            <th data-col="col_etat">État</th>
                            <th data-col="col_date">Date statut</th>
                            <th>Livreur</th>
                            <th>Actions</th>
                        </tr>
                        <tr class="filter-row">
                            <th>
                                <input type="text" name="ref" class="filter-input form-control form-control-sm"
                                       placeholder="Filtrer..."
                                       value="<?= h($filters['ref']) ?>">
                            </th>
                            <th>
                                <input type="text" name="tracking" class="filter-input form-control form-control-sm"
                                       placeholder="Filtrer..."
                                       value="<?= h($filters['tracking']) ?>">
                            </th>
                            <th data-col="col_nom">
                                <input type="text" name="nom" class="filter-input form-control form-control-sm"
                                       placeholder="Nom..."
                                       value="<?= h($filters['nom']) ?>">
                            </th>
                            <th data-col="col_tel">
                                <input type="text" name="tel" class="filter-input form-control form-control-sm"
                                       placeholder="Téléphone..."
                                       value="<?= h($filters['tel']) ?>">
                            </th>
                            <th data-col="col_email">
                                <input type="text" name="email" class="filter-input form-control form-control-sm"
                                       placeholder="Email..."
                                       value="<?= h($filters['email']) ?>">
                            </th>
                            <th data-col="col_adresse">
                                <input type="text" name="adresse" class="filter-input form-control form-control-sm"
                                       placeholder="Adresse..."
                                       value="<?= h($filters['adresse']) ?>">
                            </th>
                            <th data-col="col_ville">
                                <input type="text" name="ville" class="filter-input form-control form-control-sm"
                                       placeholder="Ville..."
                                       value="<?= h($filters['ville']) ?>">
                            </th>
                            <th data-col="col_cp">
                                <input type="text" name="cp" class="filter-input form-control form-control-sm"
                                       placeholder="Code postal..."
                                       value="<?= h($filters['cp']) ?>">
                            </th>
                            <th data-col="col_mode">
                                <select name="mode" class="filter-select form-select form-select-sm">
                                    <option value="">Tous</option>
                                    <option value="DOMICILE"   <?= $filters['mode']==='DOMICILE'   ? 'selected' : '' ?>>Domicile</option>
                                    <option value="POINT_RELAIS" <?= $filters['mode']==='POINT_RELAIS' ? 'selected' : '' ?>>Point relais</option>
                                </select>
                            </th>
                            <th data-col="col_statut">
                                <select name="statut" class="filter-select form-select form-select-sm">
                                    <option value="">Tous</option>
                                    <?php foreach ($statutsList as $s): ?>
                                        <?php
                                        $libelleStatut = $s['libelle'];
                                        if ($s['code'] === 'NOUVEAU') {
                                            $libelleStatut = 'En attente de traitement';
                                        }
                                        ?>
                                        <option value="<?= h($s['code']) ?>" <?= $filters['statut']===$s['code'] ? 'selected' : '' ?>>
                                            <?= h($libelleStatut) ?> (<?= h($s['code']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </th>
                            <th data-col="col_etat">
                                <select name="etat" class="filter-select form-select form-select-sm">
                                    <option value="">Tous</option>
                                    <option value="non_traitee" <?= $filters['etat']==='non_traitee' ? 'selected' : '' ?>>Non traitée</option>
                                    <option value="en_cours"    <?= $filters['etat']==='en_cours'    ? 'selected' : '' ?>>En cours</option>
                                    <option value="terminee"    <?= $filters['etat']==='terminee'    ? 'selected' : '' ?>>Terminée</option>
                                </select>
                            </th>
                            <th data-col="col_date">
                                <input type="date" name="date"
                                       class="filter-input form-control form-control-sm"
                                       value="<?= h($filters['date']) ?>">
                            </th>
                            <th><!-- filtre livreur vide pour l’instant --></th>
                            <th>
                                <button type="submit" class="btn btn-primary btn-sm mb-1">Filtrer</button>
                                <a href="index.php" class="btn btn-outline-secondary btn-sm mb-1">Réinit.</a>
                            </th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php if (empty($rows)): ?>
                            <tr><td colspan="14" class="text-center text-muted">Aucun colis trouvé avec ces filtres.</td></tr>
                        <?php else: ?>
                            <?php foreach ($rows as $r): ?>
                                <?php
                                // Badge statut
                                $badgeClass = 'badge';
                                switch ($r['statut_code']) {
                                    case 'NOUVEAU':      $badgeClass .= ' badge-new';  break;
                                    case 'PREP':         $badgeClass .= ' badge-prep'; break;
                                    case 'EN_LIV':       $badgeClass .= ' badge-liv';  break;
                                    case 'POINT_RELAIS': $badgeClass .= ' badge-relay'; break;
                                    case 'LIVRE':        $badgeClass .= ' badge-done'; break;
                                }

                                // Libellé statut
                                $statutLibelleAffiche = $r['statut_libelle'];
                                if ($r['statut_code'] === 'NOUVEAU') {
                                    $statutLibelleAffiche = 'En attente de traitement';
                                }

                                // État global
                                if ($r['est_nouveau']) {
                                    $etatLabel = 'Non traitée';
                                    $etatClass = 'etat-badge etat-nontraite';
                                } elseif ($r['statut_code'] === 'LIVRE') {
                                    $etatLabel = 'Terminée';
                                    $etatClass = 'etat-badge etat-terminee';
                                } else {
                                    $etatLabel = 'En cours';
                                    $etatClass = 'etat-badge etat-encours';
                                }

                                // Dernier livreur
                                $livreur     = getLastLivreurForExp($pdo, (int)$r['fk_expedition']);
                                $livreurName = $livreur ? trim(($livreur['firstname'] ?? '').' '.($livreur['lastname'] ?? '')) : null;
                                ?>
                                <tr>
                                    <td><?= h($r['exp_ref']) ?></td>
                                    <td><?= h($r['tracking_number']) ?></td>
                                    <td data-col="col_nom"><?= h($r['dest_nom'] ?? '') ?></td>
                                    <td data-col="col_tel"><?= h($r['dest_tel'] ?? '') ?></td>
                                    <td data-col="col_email"><?= h($r['dest_email'] ?? '') ?></td>
                                    <td data-col="col_adresse"><?= h($r['dest_adresse'] ?? '') ?></td>
                                    <td data-col="col_ville"><?= h($r['dest_ville'] ?? '') ?></td>
                                    <td data-col="col_cp"><?= h($r['dest_cp'] ?? '') ?></td>
                                    <td data-col="col_mode"><?= h($r['mode_livraison']) ?></td>
                                    <td data-col="col_statut">
                                        <?php if ($r['statut_code']): ?>
                                            <span class="<?= $badgeClass ?>"><?= h($statutLibelleAffiche) ?></span>
                                        <?php else: ?>
                                            -
                                        <?php endif; ?>
                                    </td>
                                    <td data-col="col_etat">
                                        <span class="<?= $etatClass ?>"><?= h($etatLabel) ?></span>
                                    </td>
                                    <td data-col="col_date"><?= h($r['date_statut_actuel']) ?></td>
                                    <td>
                                        <?php if ($livreurName): ?>
                                            <span class="badge-livreur"><?= h($livreurName) ?></span>
                                        <?php else: ?>
                                            <span class="badge-livreur badge-livreur-none">Non assigné</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="gestion.php?exp=<?= intval($r['fk_expedition']) ?>" class="btn btn-sm btn-secondary mb-1">
                                            Gérer
                                        </a>
                                        <a href="search.php?code=<?= urlencode($r['tracking_number']) ?>" class="btn btn-sm btn-outline-primary mb-1">
                                            Détail
                                        </a>
                                        <a href="historique.php?exp=<?= intval($r['fk_expedition']) ?>" class="btn btn-sm btn-outline-secondary mb-1">
                                            Historique
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </form>
        </div>
    </section>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const toggles   = document.querySelectorAll('.col-toggle');
    const username  = <?= json_encode($_SESSION['tracking_user']['login'] ?? 'anon'); ?>;
    const storageKey = 'trackingadmin_cols_' + username;

    function applyColumnVisibility() {
        toggles.forEach(cb => {
            const key     = cb.getAttribute('data-col-key');
            const visible = cb.checked;
            document.querySelectorAll('[data-col="' + key + '"]').forEach(el => {
                el.style.display = visible ? '' : 'none';
            });
        });
    }

    function loadState() {
        try {
            const raw = localStorage.getItem(storageKey);
            if (!raw) return null;
            return JSON.parse(raw);
        } catch (e) {
            return null;
        }
    }

    function saveState() {
        const state = {};
        toggles.forEach(cb => {
            state[cb.getAttribute('data-col-key')] = cb.checked ? 1 : 0;
        });
        try {
            localStorage.setItem(storageKey, JSON.stringify(state));
        } catch (e) {}
    }

    const saved = loadState();
    if (saved) {
        toggles.forEach(cb => {
            const key = cb.getAttribute('data-col-key');
            if (saved.hasOwnProperty(key)) {
                cb.checked = !!saved[key];
            }
        });
    }

    applyColumnVisibility();

    toggles.forEach(cb => {
        cb.addEventListener('change', function () {
            applyColumnVisibility();
            saveState();
        });
    });
});
</script>

</body>
</html>
