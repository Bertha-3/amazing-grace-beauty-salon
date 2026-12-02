<?php
require_once __DIR__ . '/includes/app.php';
require_once __DIR__ . '/includes/paystack.php';

$reference = $_GET['reference'] ?? '';
if (!is_string($reference) || !preg_match('/\AAG\d{12}[A-F0-9]{16}\z/', $reference)) {
    flash('error', 'We could not verify that payment. Check your orders or contact the salon.');
    redirect(customer() ? 'index.php?page=account' : 'index.php?page=login');
}

try {
    $pdo = db();
    $orderQuery = $pdo->prepare('SELECT id,customer_id,order_number,payment_status FROM orders WHERE payment_reference=?');
    $orderQuery->execute([$reference]);
    $order = $orderQuery->fetch();
    if (!$order) {
        throw new RuntimeException('We could not find the order for this payment.');
    }

    $transaction = paystack_verify($reference);
    $result = paystack_record_payment($pdo, $reference, $transaction);
    if (!$result['paid']) {
        flash('error', 'Payment was not completed. Your order was not charged; you can return to checkout and try again.');
    } elseif (!$result['stock_available']) {
        error_log('Paystack payment confirmed but inventory needs review for order ' . $order['order_number'] . '.');
        flash('error', 'Payment was verified, but an item needs stock review. Please contact the salon and quote order ' . $order['order_number'] . '.');
    } else {
        if (customer() && (int)customer()['id'] === (int)$order['customer_id']) {
            unset($_SESSION['cart']);
        }
        flash('success', 'Paystack test payment verified for order ' . $order['order_number'] . '.');
    }

    if (customer() && (int)customer()['id'] === (int)$order['customer_id']) {
        redirect('index.php?page=account');
    }
    redirect('index.php?page=login');
} catch (RuntimeException $e) {
    error_log('Paystack callback could not verify payment: ' . $e->getMessage());
    flash('error', 'We could not verify this Paystack payment. Please contact the salon before trying to pay again.');
    redirect(customer() ? 'index.php?page=account' : 'index.php?page=login');
} catch (Throwable $e) {
    error_log('Paystack callback error: ' . $e->getMessage());
    flash('error', 'We could not verify this Paystack payment. Please contact the salon before trying to pay again.');
    redirect(customer() ? 'index.php?page=account' : 'index.php?page=login');
}
