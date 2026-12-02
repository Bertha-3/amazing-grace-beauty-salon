<?php
require_once __DIR__ . '/includes/app.php';
require_once __DIR__ . '/includes/paystack.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

try {
    $secret = paystack_test_secret();
} catch (RuntimeException $e) {
    error_log('Paystack webhook is not configured with a test secret.');
    http_response_code(503);
    exit;
}
if ($secret === null) {
    http_response_code(503);
    exit;
}

$rawBody = file_get_contents('php://input');
$contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($rawBody === false || strlen($rawBody) > 1048576 || $contentLength > 1048576) {
    http_response_code(413);
    exit;
}
$signature = $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '';
$expectedSignature = hash_hmac('sha512', $rawBody, $secret);
if (!is_string($signature) || !hash_equals($expectedSignature, $signature)) {
    http_response_code(401);
    exit;
}

try {
    $event = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    http_response_code(400);
    exit;
}
if (!is_array($event) || !in_array($event['event'] ?? '', ['charge.success', 'charge.failed'], true)) {
    http_response_code(200);
    exit;
}

$reference = $event['data']['reference'] ?? '';
if (!is_string($reference) || !preg_match('/\AAG\d{12}[A-F0-9]{16}\z/', $reference)) {
    http_response_code(400);
    exit;
}

try {
    $transaction = paystack_verify($reference);
    paystack_record_payment(db(), $reference, $transaction);
    http_response_code(200);
    echo 'ok';
} catch (Throwable $e) {
    error_log('Paystack webhook processing failed: ' . $e->getMessage());
    http_response_code(500);
    echo 'Payment notification could not be processed.';
}
