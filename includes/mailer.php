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

function sanitize_email_diagnostic(string $details, array $sensitiveValues = []): string
{
    $details = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $details) ?? '';
    $sensitiveValues = array_values(array_filter($sensitiveValues, static fn($value): bool => is_string($value) && $value !== ''));
    $details = str_replace($sensitiveValues, '[redacted]', $details);
    $details = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email redacted]', $details) ?? $details;
    return substr($details, 0, 500);
}

function send_brevo_email(string $recipient, string $subject, string $body, string $apiKey, string $sender): void
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required for Brevo email delivery.');
    }
    if (!filter_var($sender, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('BREVO_SENDER_EMAIL must be a valid verified sender address.');
    }

    $payload = json_encode([
        'sender' => ['name' => APP_NAME, 'email' => $sender],
        'to' => [['email' => $recipient]],
        'subject' => $subject,
        'textContent' => $body,
    ], JSON_THROW_ON_ERROR);
    $curl = curl_init('https://api.brevo.com/v3/smtp/email');
    if ($curl === false) {
        throw new RuntimeException('The Brevo email request could not be initialized.');
    }

    $optionsSet = curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'accept: application/json',
            'api-key: ' . $apiKey,
            'content-type: application/json',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    if (!$optionsSet) {
        $error = curl_error($curl);
        curl_close($curl);
        error_log('Brevo email request setup failed: ' . sanitize_email_diagnostic($error, [$apiKey, $sender, $recipient]));
        throw new RuntimeException('Email delivery is temporarily unavailable. Please try again later.');
    }

    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $error = $response === false ? curl_error($curl) : '';
    curl_close($curl);

    if ($response === false) {
        error_log('Brevo email API connection failed: ' . sanitize_email_diagnostic($error, [$apiKey, $sender, $recipient]));
        throw new RuntimeException('Email delivery is temporarily unavailable. Please try again later.');
    }
    if ($status < 200 || $status >= 300) {
        error_log('Brevo email API returned HTTP ' . $status . ': ' . sanitize_email_diagnostic($response, [$apiKey, $sender, $recipient]));
        throw new RuntimeException('Email delivery is temporarily unavailable. Please try again later.');
    }
}

function send_application_email(string $recipient, string $subject, string $body): void
{
    $brevoApiKey = trim((string)(getenv('BREVO_API_KEY') ?: ''));
    $brevoSender = trim((string)(getenv('BREVO_SENDER_EMAIL') ?: ''));
    $username = trim((string)(getenv('GMAIL_SMTP_USER') ?: ''));
    $password = preg_replace('/\s+/', '', (string)(getenv('GMAIL_SMTP_APP_PASSWORD') ?: ''));
    if (($brevoApiKey === '') !== ($brevoSender === '')) {
        throw new RuntimeException('Configure both BREVO_API_KEY and BREVO_SENDER_EMAIL.');
    }
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $subject)) {
        throw new RuntimeException('The email address or subject is invalid.');
    }

    if ($brevoApiKey !== '') {
        send_brevo_email($recipient, $subject, $body, $brevoApiKey, $brevoSender);
        return;
    }
    if (($username === '') !== ($password === '')) {
        throw new RuntimeException('Configure both GMAIL_SMTP_USER and GMAIL_SMTP_APP_PASSWORD.');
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
        $mailer->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        $mailer->Port = 465;
        $mailer->Timeout = 15;
        $mailer->CharSet = PHPMailer\PHPMailer\PHPMailer::CHARSET_UTF8;
        $mailer->setFrom($username, APP_NAME);
        $mailer->addAddress($recipient);
        $mailer->Subject = $subject;
        $mailer->Body = $body;
        $mailer->send();
    } catch (Throwable $e) {
        $details = sanitize_email_diagnostic($e->getMessage(), [$username, $password, $recipient]);
        error_log('Gmail SMTP delivery failed (' . get_class($e) . '): ' . $details);
        throw new RuntimeException('Gmail could not send the email. Check the Gmail app password and SMTP settings.');
    }
}
