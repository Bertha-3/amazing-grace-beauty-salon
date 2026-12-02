<?php
require_once __DIR__ . '/includes/app.php';
require_once __DIR__ . '/includes/google-auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit('Method not allowed.');
}

$flow = $_SESSION['google_oauth'] ?? null;
unset($_SESSION['google_oauth']);
$signinPage = 'index.php?page=login';
if (!is_array($flow) || !isset($flow['state'], $flow['nonce'], $flow['code_verifier'], $flow['mode'], $flow['created_at']) ||
    !is_string($flow['state']) || !is_string($flow['nonce']) || !is_string($flow['code_verifier']) ||
    !in_array($flow['mode'], ['signin', 'link'], true) ||
    !is_int($flow['created_at']) || $flow['created_at'] < time() - 600 ||
    !is_string($_GET['state'] ?? null) || !hash_equals($flow['state'], $_GET['state'])) {
    flash('error', 'Google sign-in expired or could not be verified. Please try again.');
    redirect(customer() ? 'index.php?page=account' : $signinPage);
}
if ($flow['mode'] === 'link') {
    $signinPage = 'index.php?page=account';
    if (!customer() || (int)customer()['id'] !== (int)($flow['customer_id'] ?? 0)) {
        flash('error', 'Sign in to your salon account again before connecting Google.');
        redirect('index.php?page=login');
    }
}
if (!empty($_GET['error'])) {
    flash('info', 'Google sign-in was cancelled.');
    redirect($signinPage);
}
if (!is_string($_GET['code'] ?? null) || strlen($_GET['code']) > 2048) {
    flash('error', 'Google did not return a valid sign-in code. Please try again.');
    redirect($signinPage);
}

try {
    $identity = google_verify_authorization_code(
        $_GET['code'],
        google_oauth_redirect_uri(),
        $flow
    );
    $pdo = db();

    if ($flow['mode'] === 'link') {
        $customerId = (int)$flow['customer_id'];
        $existing = $pdo->prepare('SELECT id,google_sub FROM customers WHERE id=?');
        $existing->execute([$customerId]);
        $customerRow = $existing->fetch();
        if (!$customerRow) {
            throw new RuntimeException('The salon account could not be found.');
        }
        if ($customerRow['google_sub'] !== null && !hash_equals($customerRow['google_sub'], $identity['sub'])) {
            throw new RuntimeException('A different Google account is already connected. Contact the salon if you need help changing it.');
        }
        $linkedElsewhere = $pdo->prepare('SELECT id FROM customers WHERE google_sub=? AND id<>?');
        $linkedElsewhere->execute([$identity['sub'], $customerId]);
        if ($linkedElsewhere->fetchColumn()) {
            throw new RuntimeException('That Google account is already connected to another salon account.');
        }
        $pdo->prepare('UPDATE customers SET google_sub=? WHERE id=?')->execute([$identity['sub'], $customerId]);
        flash('success', 'Google sign-in is now connected to your account.');
        redirect('index.php?page=account');
    }

    $byGoogleId = $pdo->prepare('SELECT id,name,email,phone FROM customers WHERE google_sub=?');
    $byGoogleId->execute([$identity['sub']]);
    $customerRow = $byGoogleId->fetch();
    if (!$customerRow) {
        $byEmail = $pdo->prepare('SELECT id FROM customers WHERE email=?');
        $byEmail->execute([$identity['email']]);
        if ($byEmail->fetchColumn()) {
            throw new RuntimeException('An account already uses this email. Sign in with your password first, then connect Google from your account page.');
        }
        $randomPassword = bin2hex(random_bytes(32));
        $insert = $pdo->prepare('INSERT INTO customers (name,email,phone,password_hash,google_sub) VALUES (?,?,?,?,?)');
        $insert->execute([
            $identity['name'],
            $identity['email'],
            '',
            password_hash($randomPassword, PASSWORD_DEFAULT),
            $identity['sub'],
        ]);
        $customerRow = [
            'id' => (int)$pdo->lastInsertId(),
            'name' => $identity['name'],
            'email' => $identity['email'],
            'phone' => '',
        ];
    }

    session_regenerate_id(true);
    unset($_SESSION['admin']);
    $_SESSION['customer'] = [
        'id' => (int)$customerRow['id'],
        'name' => $customerRow['name'],
        'email' => $customerRow['email'],
        'phone' => $customerRow['phone'],
    ];
    flash('success', 'You are signed in with Google.');
    redirect('index.php?page=account');
} catch (PDOException $e) {
    error_log('Google account update failed (' . $e->getCode() . ').');
    flash('error', 'Google sign-in could not be completed. If you already have an account, sign in with your password and connect Google from your account page.');
    redirect($signinPage);
} catch (Throwable $e) {
    if ($e instanceof RuntimeException) {
        flash('error', $e->getMessage());
    } else {
        error_log('Google sign-in verification failed (' . get_class($e) . ').');
        flash('error', 'Google sign-in could not be verified. Please try again or use email and password.');
    }
    redirect($signinPage);
}
