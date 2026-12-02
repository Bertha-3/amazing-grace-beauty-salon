<?php
require_once __DIR__ . '/includes/app.php';
require_once __DIR__ . '/includes/google-auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit('Method not allowed.');
}

$mode = $_GET['mode'] ?? 'signin';
if (!is_string($mode) || !in_array($mode, ['signin', 'link'], true)) {
    http_response_code(400);
    exit('Invalid Google sign-in request.');
}
if ($mode === 'link') {
    require_customer();
}
$settings = google_oauth_settings();
if ($settings === null) {
    flash('error', 'Google sign-in is not configured yet. Please use email and password for now.');
    redirect($mode === 'link' ? 'index.php?page=account' : 'index.php?page=login');
}

try {
    $redirectUri = google_oauth_redirect_uri();
    $state = bin2hex(random_bytes(32));
    $nonce = bin2hex(random_bytes(32));
    $codeVerifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $_SESSION['google_oauth'] = [
        'state' => $state,
        'nonce' => $nonce,
        'code_verifier' => $codeVerifier,
        'mode' => $mode,
        'customer_id' => $mode === 'link' ? (int)customer()['id'] : null,
        'created_at' => time(),
    ];
    $query = http_build_query([
        'client_id' => $settings['client_id'],
        'redirect_uri' => $redirectUri,
        'response_type' => 'code',
        'scope' => 'openid email profile',
        'state' => $state,
        'nonce' => $nonce,
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'prompt' => 'select_account',
    ], '', '&', PHP_QUERY_RFC3986);
    header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . $query);
    exit;
} catch (RuntimeException $e) {
    error_log('Google sign-in initialization failed: ' . $e->getMessage());
    flash('error', 'Google sign-in could not be started. Check the server callback URL configuration.');
    redirect($mode === 'link' ? 'index.php?page=account' : 'index.php?page=login');
}
