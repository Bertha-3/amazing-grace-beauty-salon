<?php
declare(strict_types=1);

function paystack_test_secret(): ?string
{
    $secret = getenv('PAYSTACK_SECRET_KEY');
    if ($secret === false || trim($secret) === '') {
        return null;
    }
    $secret = trim($secret);
    if (strpos($secret, 'sk_test_') !== 0) {
        throw new RuntimeException('Paystack is configured for test payments only. Use a secret key beginning with sk_test_.');
    }
    return $secret;
}

function paystack_api_request(string $method, string $endpoint, ?array $payload = null): array
{
    $secret = paystack_test_secret();
    if ($secret === null) {
        throw new RuntimeException('Paystack test payments are not configured. Add PAYSTACK_SECRET_KEY to the server environment.');
    }

    $headers = [
        'Authorization: Bearer ' . $secret,
        'Accept: application/json',
        'Content-Type: application/json',
    ];
    $options = [
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'timeout' => 20,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
        ],
    ];
    if ($payload !== null) {
        $options['http']['content'] = json_encode($payload, JSON_THROW_ON_ERROR);
    }

    $context = stream_context_create($options);
    $response = @file_get_contents('https://api.paystack.co/' . ltrim($endpoint, '/'), false, $context);
    if ($response === false) {
        $error = error_get_last();
        error_log('Paystack API connection failed: ' . ($error['message'] ?? 'unknown network error'));
        throw new RuntimeException('Paystack could not be reached. Please try again shortly.');
    }

    $statusLine = $http_response_header[0] ?? '';
    if (!preg_match('/\s([0-9]{3})\s/', $statusLine, $statusMatch) || (int)$statusMatch[1] < 200 || (int)$statusMatch[1] >= 300) {
        error_log('Paystack API returned HTTP ' . ($statusMatch[1] ?? 'unknown') . '.');
        throw new RuntimeException('Paystack could not process the payment request. Please try again.');
    }

    try {
        $decoded = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        error_log('Paystack API returned invalid JSON: ' . $e->getMessage());
        throw new RuntimeException('Paystack returned an invalid response. Please try again.');
    }
    if (!is_array($decoded) || empty($decoded['status']) || !array_key_exists('data', $decoded) || !is_array($decoded['data'])) {
        error_log('Paystack API rejected a request: ' . (is_array($decoded) ? (string)($decoded['message'] ?? 'invalid response') : 'invalid response'));
        throw new RuntimeException('Paystack could not process the payment request. Check the test key and try again.');
    }
    return $decoded['data'];
}

function paystack_initialize(string $email, int $amount, string $reference, string $callbackUrl, int $orderId): string
{
    $data = paystack_api_request('POST', 'transaction/initialize', [
        'email' => $email,
        'amount' => $amount,
        'currency' => 'GHS',
        'reference' => $reference,
        'callback_url' => $callbackUrl,
        'metadata' => ['order_id' => $orderId],
    ]);

    $authorizationUrl = $data['authorization_url'] ?? '';
    $parts = is_string($authorizationUrl) ? parse_url($authorizationUrl) : false;
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' ||
        strtolower($parts['host'] ?? '') !== 'checkout.paystack.com' ||
        !hash_equals($reference, (string)($data['reference'] ?? ''))) {
        error_log('Paystack returned an invalid authorization URL or payment reference.');
        throw new RuntimeException('Paystack returned an invalid checkout response. Please try again.');
    }
    return $authorizationUrl;
}

function paystack_verify(string $reference): array
{
    return paystack_api_request('GET', 'transaction/verify/' . rawurlencode($reference));
}

function paystack_amount_in_subunit(string $amount): int
{
    if (!preg_match('/\A(\d+)(?:\.(\d{1,2}))?\z/', $amount, $matches)) {
        throw new RuntimeException('The order total is not a valid Paystack amount.');
    }
    $major = (int)$matches[1];
    $minor = (int)str_pad($matches[2] ?? '', 2, '0');
    return ($major * 100) + $minor;
}

function paystack_record_payment(PDO $pdo, string $reference, array $transaction): array
{
    if (($transaction['reference'] ?? '') !== $reference || ($transaction['currency'] ?? '') !== 'GHS') {
        throw new RuntimeException('Payment details did not match this order. Contact the salon before trying again.');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id,customer_id,customer_email,total,status,payment_status,stock_deducted FROM orders WHERE payment_reference=? FOR UPDATE');
        $stmt->execute([$reference]);
        $order = $stmt->fetch();
        if (!$order) {
            throw new RuntimeException('We could not find the order for this payment.');
        }

        $expectedAmount = paystack_amount_in_subunit((string)$order['total']);
        if ((int)($transaction['amount'] ?? -1) !== $expectedAmount) {
            throw new RuntimeException('The payment amount did not match this order. Contact the salon for help.');
        }
        $paymentEmail = strtolower(trim((string)($transaction['customer']['email'] ?? '')));
        if ($paymentEmail === '' || !hash_equals(strtolower($order['customer_email']), $paymentEmail)) {
            throw new RuntimeException('The payment email did not match this order. Contact the salon for help.');
        }

        $gatewayStatus = (string)($transaction['status'] ?? '');
        if ($gatewayStatus !== 'success') {
            if ($order['payment_status'] !== 'paid') {
                $pdo->prepare("UPDATE orders SET payment_status='failed',status='cancelled' WHERE id=?")
                    ->execute([$order['id']]);
            }
            $pdo->commit();
            return ['order' => $order, 'paid' => false, 'stock_available' => false];
        }

        if ($order['payment_status'] !== 'paid') {
            $stockAvailable = true;
            $items = $pdo->prepare('SELECT product_id,quantity FROM order_items WHERE order_id=? ORDER BY product_id FOR UPDATE');
            $items->execute([$order['id']]);
            $orderItems = $items->fetchAll();
            foreach ($orderItems as $item) {
                if (!$item['product_id']) {
                    $stockAvailable = false;
                    break;
                }
                $stock = $pdo->prepare('SELECT stock FROM products WHERE id=? FOR UPDATE');
                $stock->execute([$item['product_id']]);
                $available = $stock->fetchColumn();
                if ($available === false || (int)$available < (int)$item['quantity']) {
                    $stockAvailable = false;
                    break;
                }
            }
            if ($stockAvailable && $order['status'] !== 'cancelled') {
                foreach ($orderItems as $item) {
                    $pdo->prepare('UPDATE products SET stock=stock-? WHERE id=?')
                        ->execute([$item['quantity'], $item['product_id']]);
                }
                $pdo->prepare("UPDATE orders SET payment_status='paid',stock_deducted=1 WHERE id=?")
                    ->execute([$order['id']]);
            } else {
                $stockAvailable = false;
                $pdo->prepare("UPDATE orders SET payment_status='paid',stock_deducted=0 WHERE id=?")
                    ->execute([$order['id']]);
            }
        } else {
            $stockAvailable = (bool)$order['stock_deducted'];
        }

        $pdo->commit();
        $order['payment_status'] = 'paid';
        return ['order' => $order, 'paid' => true, 'stock_available' => $stockAvailable];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
