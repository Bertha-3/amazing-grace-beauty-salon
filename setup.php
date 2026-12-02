<?php
require_once __DIR__ . '/includes/app.php';

$error = '';
$done = false;
$upgraded = false;
$upgradeAvailable = false;
try {
    $hasAdminTable = (int)db()->query(
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='administrators'"
    )->fetchColumn() > 0;
    if ($hasAdminTable) {
        $upgradeAvailable = (int)db()->query('SELECT COUNT(*) FROM administrators')->fetchColumn() > 0;
    }
} catch (PDOException $e) {
    $error = 'Could not check the existing database. Confirm the hosting database variables and try again.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $name = trim($_POST['name'] ?? '');
    $email = filter_var(trim($_POST['email'] ?? ''), FILTER_VALIDATE_EMAIL);
    $password = $_POST['password'] ?? '';
    $mode = ($_POST['setup_mode'] ?? '') === 'upgrade' ? 'upgrade' : 'create_admin';
    try {
        if (is_hosted_deployment()) {
            $setupToken = getenv('SALON_SETUP_TOKEN');
            $submittedToken = $_POST['setup_token'] ?? '';
            if ($setupToken === false || $setupToken === '') {
                throw new RuntimeException('Set SALON_SETUP_TOKEN in the hosting service variables before running first-time setup.');
            }
            if (!is_string($submittedToken) || !hash_equals($setupToken, $submittedToken)) {
                throw new RuntimeException('The first-time setup token is incorrect.');
            }
        }
        $pdo = db();
        $sql = file_get_contents(__DIR__ . '/schema.sql');
        if ($sql === false) {
            throw new RuntimeException('Could not read schema.sql.');
        }
        foreach (explode(';', $sql) as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                $pdo->exec($statement);
            }
        }

        $columns = [
            'appointments' => [
                'appointment_type' => "ENUM('standard','special') NOT NULL DEFAULT 'standard'",
                'preferred_time_window' => 'VARCHAR(190) NULL',
                'quoted_price' => 'DECIMAL(10,2) NULL',
                'customer_can_pay' => 'TINYINT(1) NOT NULL DEFAULT 0',
                'customer_phone' => 'VARCHAR(40) NULL',
                'customer_email' => 'VARCHAR(190) NULL',
                'street_address' => 'VARCHAR(255) NULL',
                'country' => 'VARCHAR(100) NULL',
                'region' => 'VARCHAR(100) NULL',
                'location_url' => 'VARCHAR(500) NULL',
                'style_upload' => 'VARCHAR(255) NULL',
            ],
            'orders' => [
                'customer_phone' => "VARCHAR(40) NOT NULL DEFAULT ''",
                'customer_email' => "VARCHAR(190) NOT NULL DEFAULT ''",
                'street_address' => "VARCHAR(255) NOT NULL DEFAULT ''",
                'country' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'region' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'location_url' => 'VARCHAR(500) NULL',
                'shipping_fee' => 'DECIMAL(10,2) NOT NULL DEFAULT 0',
                'payment_reference' => 'VARCHAR(100) NULL UNIQUE',
                'payment_status' => "ENUM('not_required','pending','paid','failed') NOT NULL DEFAULT 'not_required'",
                'stock_deducted' => 'TINYINT(1) NOT NULL DEFAULT 1',
            ],
            'customers' => [
                'google_sub' => 'VARCHAR(255) NULL UNIQUE',
            ],
        ];
        foreach ($columns as $table => $tableColumns) {
            foreach ($tableColumns as $column => $definition) {
                $check = $pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?'
                );
                $check->execute([$table, $column]);
                if ((int)$check->fetchColumn() === 0) {
                    $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
                }
            }
        }

        $adminCount = (int)$pdo->query('SELECT COUNT(*) FROM administrators')->fetchColumn();
        if ($adminCount > 0) {
            if ($mode !== 'upgrade') {
                throw new RuntimeException('An administrator already exists. Use the database upgrade option, or sign in from the admin login page.');
            }
            $done = true;
            $upgraded = true;
        } elseif ($mode === 'upgrade') {
            throw new RuntimeException('No administrator exists yet. Use first-time setup to create the first admin account.');
        } else {
            if (!$name || !$email || strlen($password) < 10) {
                throw new RuntimeException('Enter your name, a valid email address, and a password of at least 10 characters.');
            }
            $stmt = $pdo->prepare('INSERT INTO administrators (name, email, password_hash) VALUES (?, ?, ?)');
            $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $done = true;
            $upgradeAvailable = true;
        }
    } catch (PDOException $e) {
        $error = 'Database setup failed. Confirm the existing database name and MySQL credentials in config/config.php. Details: ' . $e->getMessage();
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    }
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Salon setup</title><link rel="stylesheet" href="assets/css/style.css"></head>
<body class="setup-page"><main class="setup-card">
  <a class="brand brand-dark" href="index.php"><span class="brand-mark">AG</span><span>Amazing Grace<small>BEAUTY SALON</small></span></a>
  <p class="eyebrow">FIRST-TIME SETUP</p><h1>Prepare your salon</h1>
  <p>This installs or upgrades tables inside your existing <strong><?= h(DB_NAME) ?></strong> database. It does not create a database or import customer records.</p>
  <?php if ($done): ?><div class="notice notice-success"><?= $upgraded ? 'Database upgrade completed. Existing salon records were preserved.' : 'Setup is complete. Your administrator account is ready.' ?> Remove <code>SALON_SETUP_TOKEN</code> from the hosting variables now.</div><a class="button button-dark" href="<?= $upgraded ? 'admin.php?page=reports' : 'index.php?page=admin-login' ?>"><?= $upgraded ? 'Return to admin' : 'Sign in to the dashboard' ?></a>
  <?php else: ?>
    <?php if ($error): ?><div class="notice notice-error"><?= h($error) ?></div><?php endif; ?>
    <form method="post" class="form-stack">
      <input type="hidden" name="csrf_token" value="<?= h(csrf_token()) ?>">
      <?php if (is_hosted_deployment()): ?>
        <label>First-time setup token<input type="password" name="setup_token" required autocomplete="off"></label>
      <?php endif; ?>
      <?php if ($upgradeAvailable): ?>
        <input type="hidden" name="setup_mode" value="upgrade">
        <p>This will add the new salon features to your existing database while preserving its records.</p>
        <button class="button button-dark" type="submit">Upgrade database</button>
      <?php else: ?>
        <input type="hidden" name="setup_mode" value="create_admin">
        <label>Your name<input name="name" required maxlength="120" value="<?= h($_POST['name'] ?? '') ?>"></label>
        <label>Administrator email<input type="email" name="email" required value="<?= h($_POST['email'] ?? '') ?>"></label>
        <label>Password (at least 10 characters)<input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
        <button class="button button-dark" type="submit">Initialize database &amp; create admin</button>
      <?php endif; ?>
    </form>
  <?php endif; ?>
</main></body></html>
