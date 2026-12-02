<?php
declare(strict_types=1);

function google_oauth_settings(): ?array
{
    $clientId = trim((string)(getenv('GOOGLE_CLIENT_ID') ?: ''));
    $clientSecret = trim((string)(getenv('GOOGLE_CLIENT_SECRET') ?: ''));
    if ($clientId === '' || $clientSecret === '') {
        return null;
    }
    return ['client_id' => $clientId, 'client_secret' => $clientSecret];
}

function google_oauth_redirect_uri(): string
{
    $uri = trim((string)(getenv('GOOGLE_REDIRECT_URI') ?: base_url('google-callback.php')));
    $parts = parse_url($uri);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = strtolower((string)($parts['host'] ?? ''));
    $isLocal = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    $validScheme = $scheme === 'https' || ($scheme === 'http' && $isLocal);
    if (!$validScheme || $host === '' || isset($parts['user']) || isset($parts['pass']) ||
        isset($parts['query']) || isset($parts['fragment']) ||
        basename(rawurldecode((string)($parts['path'] ?? ''))) !== 'google-callback.php') {
        throw new RuntimeException('Google sign-in requires a valid HTTPS callback URL ending in /google-callback.php.');
    }
    return $uri;
}

function google_verify_authorization_code(string $code, string $redirectUri, array $flow): array
{
    $settings = google_oauth_settings();
    if ($settings === null) {
        throw new RuntimeException('Google sign-in is not configured on this server.');
    }
    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new RuntimeException('Google sign-in dependencies are missing. Run composer install.');
    }
    require_once $autoload;

    $http = new GuzzleHttp\Client([
        'timeout' => 15,
        'connect_timeout' => 5,
        'allow_redirects' => false,
    ]);
    $response = $http->post('https://oauth2.googleapis.com/token', [
        'form_params' => [
            'code' => $code,
            'client_id' => $settings['client_id'],
            'client_secret' => $settings['client_secret'],
            'redirect_uri' => $redirectUri,
            'grant_type' => 'authorization_code',
            'code_verifier' => $flow['code_verifier'],
        ],
    ]);

    try {
        $tokens = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException('Google returned an invalid sign-in response.');
    }
    if (!is_array($tokens) || !is_string($tokens['id_token'] ?? null)) {
        throw new RuntimeException('Google did not return a valid identity token.');
    }

    $verifiedClaims = (new Google\Auth\AccessToken())->verify(
        $tokens['id_token'],
        ['audience' => $settings['client_id']]
    );
    if (!is_array($verifiedClaims)) {
        throw new RuntimeException('Google identity verification failed.');
    }
    $nonce = $verifiedClaims['nonce'] ?? '';
    $authorizedParty = $verifiedClaims['azp'] ?? $settings['client_id'];
    $email = filter_var($verifiedClaims['email'] ?? '', FILTER_VALIDATE_EMAIL);
    $emailVerified = ($verifiedClaims['email_verified'] ?? false) === true
        || ($verifiedClaims['email_verified'] ?? '') === 'true';
    $issuer = $verifiedClaims['iss'] ?? '';
    $subject = $verifiedClaims['sub'] ?? '';
    $issuedAt = (int)($verifiedClaims['iat'] ?? 0);
    if (!is_string($nonce) || !hash_equals($flow['nonce'], $nonce) ||
        !hash_equals($settings['client_id'], (string)$authorizedParty) ||
        !in_array($issuer, ['https://accounts.google.com', 'accounts.google.com'], true) ||
        !$email || strlen($email) > 190 || !$emailVerified ||
        !is_string($subject) || $subject === '' || strlen($subject) > 255 ||
        $issuedAt < 1 || $issuedAt > time() + 60) {
        throw new RuntimeException('Google did not provide a verified account for this sign-in.');
    }

    $name = trim((string)($verifiedClaims['name'] ?? ''));
    if ($name === '') {
        $name = strstr($email, '@', true) ?: 'Salon customer';
    }
    if (preg_match('/^.{0,120}/us', $name, $nameMatch) === 1) {
        $name = $nameMatch[0];
    }
    return [
        'sub' => $subject,
        'email' => $email,
        'name' => $name,
    ];
}
