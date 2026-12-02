<?php
declare(strict_types=1);

function salon_report(PDO $pdo, string $from, string $to): array
{
    $appointments = $pdo->prepare(
        'SELECT COUNT(*) FROM appointments WHERE appointment_date BETWEEN ? AND ?'
    );
    $appointments->execute([$from, $to]);

    $sales = $pdo->prepare(
        "SELECT COALESCE(SUM(total),0),COUNT(*) FROM orders
         WHERE status<>'cancelled' AND (payment_method<>'paystack' OR payment_status='paid')
         AND DATE(created_at) BETWEEN ? AND ?"
    );
    $sales->execute([$from, $to]);
    [$revenue, $orderCount] = $sales->fetch(PDO::FETCH_NUM);

    $expenses = $pdo->prepare(
        'SELECT COALESCE(SUM(amount),0),COUNT(*) FROM expenses WHERE occurred_on BETWEEN ? AND ?'
    );
    $expenses->execute([$from, $to]);
    [$expenseTotal, $expenseCount] = $expenses->fetch(PDO::FETCH_NUM);

    $best = $pdo->prepare(
        "SELECT oi.product_name,SUM(oi.quantity) quantity,SUM(oi.quantity*oi.unit_price) revenue
         FROM order_items oi JOIN orders o ON o.id=oi.order_id
         WHERE o.status<>'cancelled' AND (o.payment_method<>'paystack' OR o.payment_status='paid')
           AND DATE(o.created_at) BETWEEN ? AND ?
         GROUP BY oi.product_name ORDER BY quantity DESC LIMIT 8"
    );
    $best->execute([$from, $to]);

    $popular = $pdo->prepare(
        "SELECT h.name,COUNT(a.id) bookings FROM appointments a
         JOIN hairstyles h ON h.id=a.hairstyle_id
         WHERE a.status<>'cancelled' AND a.appointment_date BETWEEN ? AND ?
         GROUP BY h.id ORDER BY bookings DESC LIMIT 8"
    );
    $popular->execute([$from, $to]);

    $monthlySales = $pdo->prepare(
        "SELECT DATE_FORMAT(created_at,'%b %Y') label,SUM(total) revenue
         FROM orders WHERE status<>'cancelled' AND (payment_method<>'paystack' OR payment_status='paid')
           AND DATE(created_at) BETWEEN ? AND ?
         GROUP BY YEAR(created_at),MONTH(created_at),label
         ORDER BY YEAR(created_at),MONTH(created_at)"
    );
    $monthlySales->execute([$from, $to]);

    $expenseRows = $pdo->prepare(
        'SELECT category,description,amount,occurred_on FROM expenses WHERE occurred_on BETWEEN ? AND ? ORDER BY occurred_on DESC,id DESC LIMIT 50'
    );
    $expenseRows->execute([$from, $to]);

    $lowStock = (int)$pdo->query(
        'SELECT COUNT(*) FROM products WHERE is_active=1 AND stock<5'
    )->fetchColumn();
    $overdue = (int)$pdo->query(
        "SELECT COUNT(*) FROM appointments WHERE status='pending' AND appointment_date<CURDATE()"
    )->fetchColumn();
    $net = (float)$revenue - (float)$expenseTotal;
    $risks = [];
    if ($lowStock > 0) {
        $risks[] = ['level' => 'medium', 'title' => 'Low stock', 'message' => $lowStock . ' active product(s) have fewer than 5 units. Review stock before they sell out.'];
    }
    if ($overdue > 0) {
        $risks[] = ['level' => 'high', 'title' => 'Overdue pending appointments', 'message' => $overdue . ' appointment request(s) are pending for dates that have passed. Review and contact affected customers.'];
    }
    if ($net < 0) {
        $risks[] = ['level' => 'high', 'title' => 'Negative recorded operating result', 'message' => 'Logged expenses exceed recorded non-cancelled order value for this report period.'];
    } elseif ($expenseCount === 0) {
        $risks[] = ['level' => 'low', 'title' => 'Expense records are incomplete', 'message' => 'No expenses are logged for this period, so profit/loss may be overstated.'];
    }
    if (!$risks) {
        $risks[] = ['level' => 'low', 'title' => 'No current rule-based alerts', 'message' => 'The checks found no low-stock, overdue-booking or negative-result alerts. This is not a guarantee against business risk.'];
    }

    return [
        'appointments' => (int)$appointments->fetchColumn(),
        'orders' => (int)$orderCount,
        'revenue' => (float)$revenue,
        'expense_count' => (int)$expenseCount,
        'expenses' => (float)$expenseTotal,
        'net' => $net,
        'best' => $best->fetchAll(),
        'popular' => $popular->fetchAll(),
        'monthly_sales' => $monthlySales->fetchAll(),
        'expense_rows' => $expenseRows->fetchAll(),
        'risks' => $risks,
    ];
}
