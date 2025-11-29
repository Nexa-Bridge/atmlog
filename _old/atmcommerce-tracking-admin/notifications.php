<?php
// notifications.php
// Fonctions centralisées pour l'envoi d'emails / SMS

require_once __DIR__ . '/config.php';

/**
 * Envoi d'email HTML
 */
function sendNotificationEmail(string $to, string $subject, string $htmlBody, ?string $replyTo = null): bool
{
    if (empty($to)) {
        return false;
    }

    // IDENTITÉ ATMCOM
    // ➜ Email d'envoi : contact@atmcommerce.com
    // ➜ Nom affiché : ATMCOM
    $fromEmail = defined('NOTIF_FROM_EMAIL') ? NOTIF_FROM_EMAIL : 'contact@atmcommerce.com';
    $fromName  = defined('NOTIF_FROM_NAME')  ? NOTIF_FROM_NAME  : 'ATMCOM';

    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    $headers  = "From: {$fromName} <{$fromEmail}>\r\n";
    if ($replyTo) {
        $headers .= "Reply-To: {$replyTo}\r\n";
    }
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: text/html; charset=UTF-8\r\n";

    return @mail($to, $encodedSubject, $htmlBody, $headers);
}

/**
 * Stub générique pour SMS.
 * À remplacer par un vrai provider (Twilio, OVH SMS, etc.)
 */
function sendNotificationSMS(string $phone, string $message): bool
{
    if (empty($phone) || empty($message)) {
        return false;
    }

    // TODO : Intégrer ton provider SMS ici
    return false;
}

/**
 * URL publique de suivi
 */
function buildTrackingUrl(string $code): string
{
    if (defined('TRACKING_PUBLIC_BASE_URL')) {
        $base = rtrim(TRACKING_PUBLIC_BASE_URL, '/');
    } else {
        $base = 'https://tracking.atmcommerce.com';
    }

    return $base . '/?code=' . urlencode($code);
}

/**
 * Template global d'email – style centré, propre, professionnel
 */
function wrapEmailTemplate(string $title, string $content): string
{
    return '
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>
</head>
<body style="margin:0;padding:0;background:#f3f4f6;">
  <div style="width:100%;padding:20px 0;background:#f3f4f6;font-family:Arial,Helvetica,sans-serif;">
    <div style="
        max-width:600px;
        margin:0 auto;
        background:#ffffff;
        border-radius:10px;
        box-shadow:0 4px 12px rgba(0,0,0,0.06);
        overflow:hidden;
        border:1px solid #e5e7eb;
    ">
      <!-- HEADER -->
      <div style="background:#0d6efd;padding:18px 20px;text-align:center;">
        <div style="font-size:22px;font-weight:700;color:#ffffff;letter-spacing:1px;">
          ATMCOM
        </div>
        <div style="font-size:13px;color:#e5e7eb;margin-top:4px;">
          Suivi & notifications de vos livraisons
        </div>
      </div>

      <!-- CONTENU -->
      <div style="padding:24px 22px 26px 22px;text-align:center;color:#111827;font-size:14px;line-height:1.6;">
        <h2 style="
            margin:0 0 16px 0;
            font-size:18px;
            font-weight:600;
            color:#0d6efd;
        ">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h2>

        ' . $content . '

      </div>

      <!-- FOOTER -->
      <div style="background:#f9fafb;padding:14px 18px;text-align:center;font-size:11px;color:#6b7280;">
        <div> ATMCOM</div>
        <div style="margin-top:4px;">
          Cet email est généré automatiquement, merci de ne pas y répondre.
        </div>
      </div>
    </div>
  </div>
</body>
</html>';
}

/**
 * Notification à chaque changement de statut.
 *
 * $expRow : infos expédition (ref, tracking, destinataire, etc.)
 * $stat   : statut (id, code, libelle)
 */
function notifyStatusChange(array $expRow, array $stat, string $commentaire = ''): void
{
    $destEmail = $expRow['dest_email'] ?? '';
    $destTel   = $expRow['dest_tel'] ?? '';
    $ref       = $expRow['ref'] ?? '';
    $codeSuivi = $expRow['tracking_number'] ?: $ref;
    $urlSuivi  = $codeSuivi ? buildTrackingUrl($codeSuivi) : '';

    // =======================
    // EMAIL CLIENT
    // =======================
    if (!empty($destEmail)) {
        $nomClient   = $expRow['dest_nom'] ?? '';
        $statLibelle = $stat['libelle'] ?? '';
        $statCode    = $stat['code'] ?? '';

        $subject = 'Mise à jour de votre colis ' . ($ref ? '– ' . $ref : '');

        // Contenu centré, lisible, professionnel
        $htmlContent = '
          <p style="margin:0 0 12px 0;font-size:14px;">
            Bonjour <strong>' . htmlspecialchars($nomClient, ENT_QUOTES, 'UTF-8') . '</strong>,
          </p>

          <p style="margin:0 0 14px 0;font-size:14px;">
            Le statut de votre colis vient d\'être mis à jour.
          </p>

          <div style="
              display:inline-block;
              padding:10px 18px;
              margin:6px 0 14px 0;
              border-radius:999px;
              background:#eff6ff;
              border:1px solid #bfdbfe;
              font-size:14px;
              font-weight:600;
              color:#1d4ed8;
          ">
            ' . htmlspecialchars($statLibelle, ENT_QUOTES, 'UTF-8') . ' 
            ' . ($statCode ? ' <span style="font-weight:400;">(' . htmlspecialchars($statCode, ENT_QUOTES, 'UTF-8') . ')</span>' : '') . '
          </div>';

        if ($commentaire !== '') {
            $htmlContent .= '
          <p style="margin:0 0 14px 0;font-size:13px;color:#4b5563;">
            <strong>Message du service livraison :</strong><br>
            ' . nl2br(htmlspecialchars($commentaire, ENT_QUOTES, 'UTF-8')) . '
          </p>';
        }

        // Bloc infos colis
        $htmlContent .= '
          <div style="
              margin:18px auto 14px auto;
              padding:12px 16px;
              max-width:420px;
              border-radius:8px;
              background:#f9fafb;
              border:1px solid #e5e7eb;
              text-align:left;
              font-size:13px;
              color:#111827;
          ">
            <div style="font-weight:600;margin-bottom:6px;">Informations de votre colis</div>
            ' . ($ref ? '<div><strong>Référence :</strong> ' . htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') . '</div>' : '') . '
            ' . ($codeSuivi ? '<div><strong>Code de suivi :</strong> ' . htmlspecialchars($codeSuivi, ENT_QUOTES, 'UTF-8') . '</div>' : '') . '
          </div>';

        // Bouton / lien de suivi
        if ($urlSuivi) {
            $htmlContent .= '
          <p style="margin:10px 0 0 0;">
            <a href="' . $urlSuivi . '" 
               style="
                 display:inline-block;
                 padding:10px 22px;
                 border-radius:999px;
                 background:#0d6efd;
                 color:#ffffff;
                 text-decoration:none;
                 font-size:14px;
                 font-weight:600;
               ">
               Consulter le suivi de mon colis
            </a>
          </p>

          <p style="margin:8px 0 0 0;font-size:11px;color:#6b7280;">
            Si le bouton ne fonctionne pas, copiez/collez ce lien dans votre navigateur :<br>
            <span style="word-break:break-all;color:#2563eb;">' . htmlspecialchars($urlSuivi, ENT_QUOTES, 'UTF-8') . '</span>
          </p>';
        }

        $emailHtml = wrapEmailTemplate('Mise à jour de votre colis', $htmlContent);
        sendNotificationEmail($destEmail, $subject, $emailHtml);
    }

    // =======================
    // SMS CLIENT (si branché)
    // =======================
    if (!empty($destTel)) {
        $sms  = "ATMCOM : mise a jour pour votre colis";
        if ($ref) {
            $sms .= " " . $ref;
        }
        if (!empty($stat['libelle'])) {
            $sms .= " – " . $stat['libelle'];
        }
        if ($commentaire !== '') {
            $sms .= " | " . $commentaire;
        }
        sendNotificationSMS($destTel, $sms);
    }
}

/**
 * Notification spécifique "colis livré avec photo"
 * appelée quand statut = LIVRE et qu’une photo est ajoutée.
 */
function notifyDeliveredWithPhoto(array $expRow, string $photoUrl, string $photoComment = ''): void
{
    $destEmail = $expRow['dest_email'] ?? '';
    $destTel   = $expRow['dest_tel'] ?? '';
    $ref       = $expRow['ref'] ?? '';
    $codeSuivi = $expRow['tracking_number'] ?: $ref;
    $urlSuivi  = $codeSuivi ? buildTrackingUrl($codeSuivi) : '';

    // =======================
    // EMAIL CLIENT
    // =======================
    if (!empty($destEmail)) {
        $nomClient = $expRow['dest_nom'] ?? '';
        $subject   = 'Votre colis a été livré – preuve photo disponible';

        $htmlContent = '
          <p style="margin:0 0 12px 0;font-size:14px;">
            Bonjour <strong>' . htmlspecialchars($nomClient, ENT_QUOTES, 'UTF-8') . '</strong>,
          </p>

          <p style="margin:0 0 14px 0;font-size:14px;">
            Nous vous informons que votre colis a été <strong>livré</strong>.
          </p>

          <p style="margin:0 0 12px 0;font-size:13px;color:#4b5563;">
            Une photo a été enregistrée comme preuve de livraison.
          </p>';

        if ($photoComment !== '') {
            $htmlContent .= '
          <p style="margin:0 0 14px 0;font-size:13px;color:#4b5563;">
            <strong>Commentaire :</strong><br>
            ' . nl2br(htmlspecialchars($photoComment, ENT_QUOTES, 'UTF-8')) . '
          </p>';
        }

        // Bloc infos colis
        $htmlContent .= '
          <div style="
              margin:18px auto 14px auto;
              padding:12px 16px;
              max-width:420px;
              border-radius:8px;
              background:#f9fafb;
              border:1px solid #e5e7eb;
              text-align:left;
              font-size:13px;
              color:#111827;
          ">
            <div style="font-weight:600;margin-bottom:6px;">Informations de votre colis</div>
            ' . ($ref ? '<div><strong>Référence :</strong> ' . htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') . '</div>' : '') . '
            ' . ($codeSuivi ? '<div><strong>Code de suivi :</strong> ' . htmlspecialchars($codeSuivi, ENT_QUOTES, 'UTF-8') . '</div>' : '') . '
          </div>';

        if ($urlSuivi) {
            $htmlContent .= '
          <p style="margin:10px 0 0 0;">
            <a href="' . $urlSuivi . '" 
               style="
                 display:inline-block;
                 padding:10px 22px;
                 border-radius:999px;
                 background:#0d6efd;
                 color:#ffffff;
                 text-decoration:none;
                 font-size:14px;
                 font-weight:600;
               ">
               Voir le suivi et la photo de livraison
            </a>
          </p>

          <p style="margin:8px 0 0 0;font-size:11px;color:#6b7280;">
            Si le bouton ne fonctionne pas, copiez/collez ce lien dans votre navigateur :<br>
            <span style="word-break:break-all;color:#2563eb;">' . htmlspecialchars($urlSuivi, ENT_QUOTES, 'UTF-8') . '</span>
          </p>';
        }

        $emailHtml = wrapEmailTemplate('Votre colis a été livré', $htmlContent);
        sendNotificationEmail($destEmail, $subject, $emailHtml);
    }

    // =======================
    // SMS CLIENT
    // =======================
    if (!empty($destTel)) {
        $sms  = "ATMCOM : votre colis";
        if ($ref) {
            $sms .= " " . $ref;
        }
        $sms .= " a ete livre. Preuve photo disponible en suivi.";
        sendNotificationSMS($destTel, $sms);
    }
}
