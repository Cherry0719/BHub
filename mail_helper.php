<?php

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/PHPMailer/src/Exception.php';
require_once __DIR__ . '/PHPMailer/src/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/src/SMTP.php';

function sendBayanihanEmail(string $toEmail, string $toName, string $subject, string $htmlBody, string $altBody = ''): bool
{
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    try {
        $mail = new PHPMailer(true);

        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com';
        $mail->SMTPAuth   = true;
        $mail->Username   = 'andalcherry0@gmail.com';
        $mail->Password   = 'vgpxvghgudvtffay';
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;
        $mail->SMTPDebug   = 0;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom('andalcherry0@gmail.com', 'Bayanihan Hub');
        $mail->addAddress($toEmail, $toName !== '' ? $toName : $toEmail);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = '
            <div style="font-family:Arial,sans-serif;padding:24px;color:#123b68;max-width:600px;margin:auto;border:1px solid #d9eaf4;border-radius:8px;">
                <h2 style="color:#07539b;margin-top:0;">Bayanihan Hub</h2>
                <p>Hello <strong>' . htmlspecialchars($toName !== '' ? $toName : 'Member', ENT_QUOTES, 'UTF-8') . '</strong>,</p>
                ' . $htmlBody . '
                <p style="margin-top:20px;">Thank you,<br><strong>Bayanihan Hub Team</strong></p>
            </div>';
        $mail->AltBody = $altBody !== '' ? $altBody : strip_tags($htmlBody);

        return $mail->send();
    } catch (Exception $e) {
        error_log('PHPMailer send error: ' . $e->getMessage());
        return false;
    }
}