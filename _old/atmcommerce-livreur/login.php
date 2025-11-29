<?php
session_start();

// Si déjà connecté, on va directement sur l'accueil livreur
if (!empty($_SESSION['livreur_user'])) {
    header('Location: index.php');
    exit;
}

/*
 * On charge l'environnement Dolibarr
 * Pour tracking-admin tu avais : __DIR__ . '/../erp/htdocs'
 * Ici, comme la racine est /home/atmcomx/livreur,
 * Dolibarr est normalement dans /home/atmcomx/www/erp/htdocs
 */
$dolibarrDir = __DIR__ . '/../www/erp/htdocs';
require_once $dolibarrDir . '/master.inc.php';
require_once DOL_DOCUMENT_ROOT . '/core/login/functions_dolibarr.php';

// Petite fonction d'échappement si pas déjà définie
if (!function_exists('h')) {
    function h($s) {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    }
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $login    = trim($_POST['login'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($login === '' || $password === '') {
        $error = 'Veuillez saisir votre identifiant et votre mot de passe.';
    } else {
        global $db, $conf;

        $entity = isset($conf->entity) ? (int) $conf->entity : 1;

        // ✅ Fonction native Dolibarr : vérifie login + mot de passe + entité
        $resultLogin = check_user_password_dolibarr($login, $password, $entity);

        if ($resultLogin !== '') {
            // On récupère les infos de l'utilisateur Dolibarr
            $sql = "SELECT rowid, login, firstname, lastname, admin, email
                    FROM ".MAIN_DB_PREFIX."user
                    WHERE login = '".$db->escape($resultLogin)."'
                    LIMIT 1";

            $resql = $db->query($sql);
            if ($resql) {
                $obj = $db->fetch_object($resql);

                // 🔐 Session spécifique livreur
                $_SESSION['livreur_user'] = [
                    'id'        => (int) $obj->rowid,
                    'login'     => $obj->login,
                    'firstname' => $obj->firstname,
                    'lastname'  => $obj->lastname,
                    'email'     => $obj->email,
                    'admin'     => (int) $obj->admin,
                ];

                // Redirection : si on avait une URL de retour
                if (!empty($_GET['redirect'])) {
                    header('Location: ' . $_GET['redirect']);
                } else {
                    header('Location: index.php');
                }
                exit;
            } else {
                $error = 'Erreur interne lors de la récupération de l’utilisateur.';
            }
        } else {
            // Message d’erreur standard Dolibarr si disponible
            if (!empty($_SESSION["dol_loginmesg"])) {
                $error = $_SESSION["dol_loginmesg"];
            } else {
                $error = 'Identifiant ou mot de passe incorrect.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Connexion - Interface livreur</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <!-- BOOTSTRAP 5 -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">

    <!-- ICONES -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">

    <!-- STYLE LIVREUR -->
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body class="bg-light page-login">

<div class="d-flex align-items-center justify-content-center min-vh-100">
    <div class="card shadow-sm" style="max-width: 420px; width: 100%;">
        <div class="card-header bg-dark text-white text-center">
            <h1 class="h5 mb-0">
                <i class="bi bi-truck"></i> Interface livreur
            </h1>
        </div>

        <div class="card-body p-4">

            <h2 class="h5 mb-3 text-center">Connexion</h2>
            <p class="text-muted small text-center mb-4">
                Identifiez-vous avec vos accès Dolibarr
            </p>

            <?php if (!empty($error)): ?>
                <div class="alert alert-danger py-2 small">
                    <?= h($error) ?>
                </div>
            <?php endif; ?>

            <form method="post" autocomplete="off">
                <div class="mb-3">
                    <label for="login" class="form-label">Identifiant Dolibarr</label>
                    <input
                        type="text"
                        name="login"
                        id="login"
                        class="form-control"
                        required
                        autofocus
                        placeholder="Votre login"
                    >
                </div>

                <div class="mb-3">
                    <label for="password" class="form-label">Mot de passe</label>
                    <input
                        type="password"
                        name="password"
                        id="password"
                        class="form-control"
                        required
                        placeholder="Votre mot de passe"
                    >
                </div>

                <button type="submit" class="btn btn-primary w-100">
                    <i class="bi bi-box-arrow-in-right"></i> Se connecter
                </button>
            </form>
        </div>

        <div class="card-footer text-center small text-muted">
            &copy; <?= date('Y') ?> ATM Commerce · Interface livreur
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
