<?php
declare(strict_types=1);

function application_mailer_dependencies(): void
{
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Email dependencies are missing. Run composer install before using Gmail SMTP.');
    }
    require_once $autoload;
}

function send_application_email(string $recipient, string $subject, string $body): void
{
    $username = trim((string)(getenv('GMAIL_SMTP_USER') ?: ''));
    $password = preg_replace('/\s+/', '', (string)(getenv('GMAIL_SMTP_APP_PASSWORD') ?: ''));
    if (($username === '') !== ($password === '')) {
        throw new RuntimeException('Configure both GMAIL_SMTP_USER and GMAIL_SMTP_APP_PASSWORD.');
    }
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $subject)) {
        throw new RuntimeException('The email address or subject is invalid.');
    }

    if ($username === '') {
        if (!mail($recipient, $subject, $body)) {
            throw new RuntimeException('Email delivery is unavailable. Configure Gmail SMTP or the server mail transport.');
        }
        return;
    }
    if (!filter_var($username, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('GMAIL_SMTP_USER must be a valid Gmail address.');
    }

    application_mailer_dependencies();
    try {
        $mailer = new PHPMailer\PHPMailer\PHPMailer(true);
        $mailer->isSMTP();
        $mailer->Host = 'smtp.gmail.com';
        $mailer->SMTPAuth = true;
        $mailer->Username = $username;
        $mailer->Password = $password;
        $mailer->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mailer->Port = 587;
        $mailer->Timeout = 15;
        $mailer->CharSet = PHPMailer\PHPMailer\PHPMailer::CHARSET_UTF8;
        $mailer->setFrom($username, APP_NAME);
        $mailer->addAddress($recipient);
        $mailer->Subject = $subject;
        $mailer->Body = $body;
        $mailer->send();
    } catch (Throwable $e) {
        $details = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $e->getMessage());
        $details = str_replace([$username, $password, $recipient], '[redacted]', $details);
        $details = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email redacted]', $details);
        error_log('Gmail SMTP delivery failed (' . get_class($e) . '): ' . $details);
        throw new RuntimeException('Gmail could not send the email. Check the Gmail app password and SMTP settings.');
    }
}
