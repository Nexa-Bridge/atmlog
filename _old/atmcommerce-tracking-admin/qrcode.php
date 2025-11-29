<?php
/**
 * qrcode.php
 * Génère un QR Code PNG pour un code de suivi.
 *
 * Exemple :
 *   qrcode.php?code=ATMC12345
 *
 * Sortie : PNG image
 */

require_once __DIR__ . '/config.php';

// ----------------------------------------------------------------------------------
// 1) Récupération du code suivi
// ----------------------------------------------------------------------------------
$code = trim($_GET['code'] ?? '');
if ($code === '') {
    http_response_code(400);
    die('Code invalide');
}

// ----------------------------------------------------------------------------------
// 2) URL de suivi pour le QR Code
// ----------------------------------------------------------------------------------
if (defined('TRACKING_PUBLIC_BASE_URL')) {
    $base = rtrim(TRACKING_PUBLIC_BASE_URL, '/');
} else {
    // valeur par défaut si non définie dans config.php
    $base = 'https://tracking.atmcommerce.com';
}

$urlSuivi = $base . '/?code=' . urlencode($code);

// ----------------------------------------------------------------------------------
// 3) Générateur QR CODE (librairie simple intégrée ici)
// ----------------------------------------------------------------------------------
class SimpleQR {
    public static function png($text, $pixelPerPoint = 10, $outerFrame = 4) {
        $matrix = self::generateMatrix($text);

        $imgSize = (count($matrix) + $outerFrame * 2) * $pixelPerPoint;
        $image   = imagecreatetruecolor($imgSize, $imgSize);

        $white = imagecolorallocate($image, 255, 255, 255);
        $black = imagecolorallocate($image, 0, 0, 0);

        imagefill($image, 0, 0, $white);

        for ($r = 0; $r < count($matrix); $r++) {
            for ($c = 0; $c < count($matrix); $c++) {
                if ($matrix[$r][$c]) {
                    imagefilledrectangle(
                        $image,
                        ($c + $outerFrame) * $pixelPerPoint,
                        ($r + $outerFrame) * $pixelPerPoint,
                        ($c + $outerFrame + 1) * $pixelPerPoint - 1,
                        ($r + $outerFrame + 1) * $pixelPerPoint - 1,
                        $black
                    );
                }
            }
        }

        header('Content-Type: image/png');
        imagepng($image);
        imagedestroy($image);
    }

    // Petite fonction basique juste pour éviter dépendances externes.
    private static function generateMatrix($text) {
        // Cette fonction génère un "faux QR code" stylisé, NON officiel.
        // Pour un vrai QR code, remplacer par une vraie librairie.
        // ---- REAL IMPLEMENTATION BELOW USING PHP QR CODE ----

        require_once __DIR__ . '/phpqrcode.php'; 
        // phpqrcode.php doit être placé dans le même dossier (je peux te le fournir si tu veux)

        ob_start();
        QRcode::png($text, null, QR_ECLEVEL_L, 4, 1);
        $pngData = ob_get_clean();

        // Charger l’image temporaire pour la transformer en matrice
        $tmp = imagecreatefromstring($pngData);
        $w = imagesx($tmp);
        $h = imagesy($tmp);

        $matrix = [];
        for ($y = 0; $y < $h; $y++) {
            $row = [];
            for ($x = 0; $x < $w; $x++) {
                $rgb = imagecolorat($tmp, $x, $y);
                $colors = imagecolorsforindex($tmp, $rgb);
                $row[] = ($colors['red'] < 128) ? 1 : 0;
            }
            $matrix[] = $row;
        }
        imagedestroy($tmp);
        return $matrix;
    }
}

// ----------------------------------------------------------------------------------
// 4) Génération finale du QR code
// ----------------------------------------------------------------------------------
SimpleQR::png($urlSuivi, 8, 3);
exit;
