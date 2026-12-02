<?php
require_once __DIR__ . '/includes/app.php';
require_once __DIR__ . '/includes/mailer.php';
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}
verify_csrf();
$entity = $_POST['entity'] ?? '';
$page = $_POST['return_page'] ?? $entity;
$redirect = 'admin.php?page=' . rawurlencode($page);
$definitions = [
    'styles'=>['table'=>'hairstyles','fields'=>['name','description','price','category_id','is_featured','is_active'],'image'=>true],
    'services'=>['table'=>'services','fields'=>['name','description','price','duration_minutes','is_active']],
    'products'=>['table'=>'products','fields'=>['name','description','price','stock','category_id','is_active'],'image'=>true],
    'categories'=>['table'=>'categories','fields'=>['name','kind']],
];
try {
    $action = $_POST['action'] ?? '';
    if ($action === 'save' && isset($definitions[$entity])) {
        $definition = $definitions[$entity];
        $id = (int)($_POST['id'] ?? 0);
        $values = [];
        foreach ($definition['fields'] as $field) {
            $value = $_POST[$field] ?? '';
            if (in_array($field, ['price','duration_minutes','stock','category_id'], true)) {
                if ($value !== '' && !is_numeric($value)) {
                    throw new RuntimeException('Enter a valid number for ' . str_replace('_', ' ', $field) . '.');
                }
                $value = $value === '' ? null : $value;
            } elseif (in_array($field, ['is_active','is_featured'], true)) {
                $value = isset($_POST[$field]) ? 1 : 0;
            } else {
                $value = trim((string)$value);
            }
            $values[$field] = $value;
        }
        foreach (['name','description'] as $required) {
            if (in_array($required, $definition['fields'], true) && $values[$required] === '') {
                throw new RuntimeException(ucfirst($required) . ' is required.');
            }
        }
        if (isset($values['price']) && (float)$values['price'] < 0) {
            throw new RuntimeException('Price cannot be negative.');
        }
        if ($entity === 'categories' && !in_array($values['kind'], ['product','style'], true)) {
            throw new RuntimeException('Choose a valid category type.');
        }
        if ($entity === 'services' && ((int)$values['duration_minutes'] < 1 || (int)$values['duration_minutes'] > 1440)) {
            throw new RuntimeException('Service duration must be between 1 and 1440 minutes.');
        }
        if (in_array($entity, ['products','styles'], true) && $values['category_id'] !== null) {
            $kind = $entity === 'products' ? 'product' : 'style';
            $check = db()->prepare('SELECT id FROM categories WHERE id=? AND kind=?');
            $check->execute([$values['category_id'], $kind]);
            if (!$check->fetchColumn()) {
                throw new RuntimeException('Choose a category of the correct type.');
            }
        }
        if (!empty($definition['image'])) {
            $current = null;
            if ($id) {
                $stmt = db()->prepare('SELECT image FROM ' . $definition['table'] . ' WHERE id=?');
                $stmt->execute([$id]);
                $current = $stmt->fetchColumn() ?: null;
                if ($current === null && $stmt->rowCount() === 0) {
                    throw new RuntimeException('That record could not be found.');
                }
            }
            $values['image'] = upload_image('image', $current);
        }
        if ($id) {
            $assignments = implode(',', array_map(static fn($field) => "`$field`=?", array_keys($values)));
            db()->prepare('UPDATE ' . $definition['table'] . " SET $assignments WHERE id=?")->execute([...array_values($values), $id]);
            audit_log('update', $entity, $id, 'Updated salon listing.');
            flash('success', ucfirst(rtrim($entity, 's')) . ' updated.');
        } else {
            $columns = implode(',', array_map(static fn($field) => "`$field`", array_keys($values)));
            $marks = implode(',', array_fill(0, count($values), '?'));
            db()->prepare('INSERT INTO ' . $definition['table'] . " ($columns) VALUES ($marks)")->execute(array_values($values));
            audit_log('create', $entity, (int)db()->lastInsertId(), 'Created salon listing.');
            flash('success', ucfirst(rtrim($entity, 's')) . ' added.');
        }
    } elseif ($action === 'delete' && in_array($entity, ['styles','services','products','categories'], true)) {
        $table = $definitions[$entity]['table'];
        $id = (int)($_POST['id'] ?? 0);
        db()->prepare("DELETE FROM $table WHERE id=?")->execute([$id]);
        audit_log('delete', $entity, $id, 'Deleted salon listing.');
        flash('success', ucfirst(rtrim($entity, 's')) . ' deleted.');
    } elseif ($action === 'appointment_status') {
        $status = $_POST['status'] ?? '';
        if (!in_array($status, ['pending','confirmed','completed','cancelled'], true)) {
            throw new RuntimeException('Choose a valid appointment status.');
        }
        $id = (int)($_POST['id'] ?? 0);
        $pdo = db();
        $stmt = $pdo->prepare("SELECT a.status,a.appointment_date,a.appointment_time,COALESCE(NULLIF(a.customer_email,''),c.email) AS customer_email FROM appointments a LEFT JOIN customers c ON c.id=a.customer_id WHERE a.id=?");
        $stmt->execute([$id]);
        $appointment = $stmt->fetch();
        if (!$appointment) {
            throw new RuntimeException('Appointment not found.');
        }
        $pdo->prepare('UPDATE appointments SET status=? WHERE id=?')->execute([$status, $id]);
        audit_log('status_change', 'appointment', $id, 'Changed appointment status to ' . $status . '.');
        flash('success', 'Appointment status updated.');
        if ($appointment['status'] !== $status && filter_var($appointment['customer_email'], FILTER_VALIDATE_EMAIL)) {
            try {
                send_application_email(
                    $appointment['customer_email'],
                    'Appointment ' . ucfirst($status) . ' - Amazing Grace Beauty Salon',
                    'Your appointment for ' . $appointment['appointment_date'] . ' at ' .
                    date('g:i A', strtotime($appointment['appointment_time'])) . ' is now ' . $status .
                    ".\n\nThank you,\nAmazing Grace Beauty Salon"
                );
            } catch (RuntimeException $e) {
                error_log('Appointment status email failed for appointment ' . $id . '.');
                flash('error', 'The appointment status was updated, but its email notification could not be sent.');
            }
        }
    } elseif ($action === 'order_status') {
        $status = $_POST['status'] ?? '';
        if (!in_array($status, ['pending','processing','completed','cancelled'], true)) {
            throw new RuntimeException('Choose a valid order status.');
        }
        $pdo = db();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT status,payment_method,payment_status,stock_deducted FROM orders WHERE id=? FOR UPDATE');
        $stmt->execute([(int)($_POST['id'] ?? 0)]);
        $order = $stmt->fetch();
        if (!$order) {
            throw new RuntimeException('Order not found.');
        }
        $oldStatus = $order['status'];
        if ($oldStatus === 'cancelled' && $status !== 'cancelled') {
            throw new RuntimeException('A cancelled order cannot be reopened. Contact the customer to place a new order.');
        }
        if ($status !== 'cancelled' && $order['payment_method'] === 'paystack' && $order['payment_status'] !== 'paid') {
            throw new RuntimeException('A Paystack order cannot be processed until its payment is verified.');
        }
        if ($status === 'cancelled' && $oldStatus !== 'cancelled' && (int)$order['stock_deducted'] === 1) {
            $stmt = $pdo->prepare('SELECT product_id,quantity FROM order_items WHERE order_id=?');
            $stmt->execute([(int)$_POST['id']]);
            foreach ($stmt->fetchAll() as $item) {
                if ($item['product_id']) {
                    $pdo->prepare('UPDATE products SET stock=stock+? WHERE id=?')->execute([$item['quantity'], $item['product_id']]);
                }
            }
            $pdo->prepare('UPDATE orders SET stock_deducted=0 WHERE id=?')->execute([(int)$_POST['id']]);
        }
        $pdo->prepare('UPDATE orders SET status=? WHERE id=?')->execute([$status, (int)$_POST['id']]);
        audit_log('status_change', 'order', (int)$_POST['id'], 'Changed order status to ' . $status . '.');
        $pdo->commit();
        $refundNotice = $status === 'cancelled' && $order['payment_method'] === 'paystack' && $order['payment_status'] === 'paid'
            ? ' Refund the successful Paystack payment separately if appropriate.'
            : '';
        flash('success', 'Order status updated' . ($status === 'cancelled' && (int)$order['stock_deducted'] === 1 ? ' and stock returned.' : '.') . $refundNotice);
    } elseif ($action === 'review_status') {
        $id = (int)($_POST['id'] ?? 0);
        $approved = (int)($_POST['approved'] ?? 0) ? 1 : 0;
        db()->prepare('UPDATE reviews SET is_approved=? WHERE id=?')->execute([$approved, $id]);
        audit_log($approved ? 'approve' : 'hide', 'review', $id, 'Changed review visibility.');
        flash('success', 'Review visibility updated.');
    } elseif ($action === 'expense_add') {
        $category = trim(posted_string('category'));
        $description = trim(posted_string('description'));
        $amount = posted_string('amount');
        $date = posted_string('occurred_on');
        $parsedDate = DateTime::createFromFormat('Y-m-d', $date);
        if ($category === '' || strlen($category) > 100 || $description === '' || strlen($description) > 255 ||
            !preg_match('/\A\d{1,8}(?:\.\d{1,2})?\z/', $amount) || (float)$amount <= 0 ||
            !$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
            throw new RuntimeException('Enter an expense category, description, positive amount and valid date.');
        }
        db()->prepare('INSERT INTO expenses (category,description,amount,occurred_on,recorded_by) VALUES (?,?,?,?,?)')
            ->execute([$category, $description, $amount, $date, admin()['id']]);
        audit_log('create', 'expense', (int)db()->lastInsertId(), 'Recorded a business expense.');
        flash('success', 'Expense recorded.');
    } elseif ($action === 'trend_add') {
        $name = trim(posted_string('name'));
        $sourceUrl = trim(posted_string('source_url'));
        $notes = trim(posted_string('notes'));
        $parts = parse_url($sourceUrl);
        if ($name === '' || strlen($name) > 150 || strlen($sourceUrl) > 500 || strlen($notes) > 500 ||
            !filter_var($sourceUrl, FILTER_VALIDATE_URL) || strtolower($parts['scheme'] ?? '') !== 'https' ||
            !in_array(strtolower($parts['host'] ?? ''), ['trends.google.com', 'www.pinterest.com'], true)) {
            throw new RuntimeException('Enter a trend name and a valid Google Trends or Pinterest HTTPS link.');
        }
        db()->prepare('INSERT INTO trend_suggestions (name,source_url,notes,suggested_by) VALUES (?,?,?,?)')
            ->execute([$name, $sourceUrl, $notes, admin()['id']]);
        audit_log('create', 'trend_suggestion', (int)db()->lastInsertId(), 'Added an externally researched trend suggestion.');
        flash('success', 'Trend suggestion saved for review.');
    } elseif ($action === 'trend_status') {
        $status = posted_string('status');
        $id = (int)($_POST['id'] ?? 0);
        if (!in_array($status, ['suggested','added','dismissed'], true)) {
            throw new RuntimeException('Choose a valid trend review status.');
        }
        db()->prepare("UPDATE trend_suggestions SET status=?,reviewed_at=IF(?='suggested',NULL,NOW()) WHERE id=?")
            ->execute([$status, $status, $id]);
        audit_log('status_change', 'trend_suggestion', $id, 'Changed trend suggestion status to ' . $status . '.');
        flash('success', 'Trend suggestion updated.');
    } elseif ($action === 'settings') {
        $settings = [];
        foreach (['salon_phone','salon_email','salon_address','salon_hours','special_booking_price','outside_accra_shipping_fee'] as $key) {
            $value = trim(posted_string($key));
            if ($key === 'salon_email' && $value && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Enter a valid salon email address.');
            }
            if (in_array($key, ['special_booking_price','outside_accra_shipping_fee'], true) &&
                !preg_match('/\A\d{1,8}(?:\.\d{1,2})?\z/', $value)) {
                throw new RuntimeException('Booking price and shipping fee must be valid non-negative amounts.');
            }
            $settings[$key] = $value;
        }
        $pdo = db();
        $pdo->beginTransaction();
        foreach ($settings as $key => $value) {
            $pdo->prepare('INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute([$key, $value]);
        }
        audit_log('update', 'settings', null, 'Updated salon contact, booking or delivery settings.');
        $pdo->commit();
        flash('success', 'Salon contact details saved.');
    } else {
        throw new RuntimeException('That management action is not available.');
    }
} catch (RuntimeException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('error', $e->getMessage());
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($e instanceof PDOException) {
        error_log('Salon admin database error: ' . $e->getMessage());
        flash('error', 'Could not save your changes. Check for duplicate values or linked records and try again.');
    } else {
        flash('error', $e->getMessage());
    }
}
redirect($redirect);
