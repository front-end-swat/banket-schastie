<?php
declare(strict_types=1);

const NOTIFICATION_RETRY_AFTER = 60;

function deliverBookingNotification(PDO $database, int $id, Closure $transport): ?string
{
    $now = time();
    $claim = $database->prepare("
        UPDATE booking_notifications
        SET status = 'sending', attempts = attempts + 1, last_attempt_at = :now
        WHERE booking_id = :id
          AND (
            status IN ('pending', 'failed')
            OR (status = 'sending' AND last_attempt_at < :stale)
          )
    ");
    $claim->execute(['now' => $now, 'id' => $id, 'stale' => $now - NOTIFICATION_RETRY_AFTER]);

    $read = $database->prepare('SELECT b.id, b.date, b.event_time, b.event_type, b.guests, b.service_name, n.status
        FROM booking_notifications n JOIN bookings b ON b.id = n.booking_id WHERE b.id = ?');
    $read->execute([$id]);
    $booking = $read->fetch();
    $hasClaim = $claim->rowCount() > 0;
    if (!$hasClaim || !$booking) {
        return $booking ? $booking['status'] : null;
    }

    $sent = false;
    try {
        $sent = $transport($booking);
    } catch (Throwable) {
        error_log('Unable to send booking notification #' . $id);
    }

    $status = $sent ? 'sent' : 'failed';
    $finish = $database->prepare("UPDATE booking_notifications
        SET status = ?, sent_at = ?
        WHERE booking_id = ? AND status = 'sending' AND last_attempt_at = ?");
    $finish->execute([$status, $sent ? time() : null, $id, $now]);
    return $status;
}

function bookingNotificationText(array $booking): string
{
    $lines = ['Новая заявка №' . $booking['id'] . ' — банкетный зал «Счастье»'];
    foreach ([
        'date' => 'Дата',
        'event_time' => 'Желаемое время (МСК)',
        'event_type' => 'Формат',
        'guests' => 'Гостей',
        'service_name' => 'Пакет',
    ] as $field => $label) {
        if ($booking[$field] !== '') {
            $lines[] = $label . ': ' . $booking[$field];
        }
    }
    $lines[] = 'Контакты и комментарий — в админ-панели.';
    return implode("\n", $lines);
}

function notificationTransport(array $config): ?Closure
{
    $recipient = $config['mail_recipient'] ?: $config['mail_user'];
    if (!$config['mail_password']
        || !filter_var($config['mail_user'], FILTER_VALIDATE_EMAIL)
        || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        return null;
    }

    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        error_log('Composer dependencies unavailable for booking notifications.');
        return null;
    }
    require_once $autoload;

    return static function (array $booking) use ($config, $recipient): bool {
        $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->CharSet = 'UTF-8';
        $mail->SMTPAuth = true;
        $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Host = $config['mail_host'];
        $mail->Port = $config['mail_port'];
        $mail->Timeout = 5;
        $mail->getSMTPInstance()->Timelimit = 5;
        $mail->Username = $config['mail_user'];
        $mail->Password = $config['mail_password'];
        $mail->setFrom($config['mail_user'], 'Банкетный зал «Счастье»');
        $mail->addAddress($recipient);
        $mail->Subject = 'Новая заявка №' . $booking['id'] . ' — «Счастье»';
        $mail->Body = bookingNotificationText($booking);
        $adminUrl = $config['mail_admin_url'];
        if (filter_var($adminUrl, FILTER_VALIDATE_URL) && str_starts_with($adminUrl, 'https://')) {
            $mail->Body .= "\n" . $adminUrl;
        }
        return $mail->send();
    };
}
