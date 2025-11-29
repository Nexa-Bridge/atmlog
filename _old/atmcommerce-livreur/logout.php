<?php
session_start();
$_SESSION['livreur_user'] = null;
unset($_SESSION['livreur_user']);
session_destroy();
header('Location: login.php');
exit;
