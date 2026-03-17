<?php
session_start();
@include_once __DIR__ . '/db.php';
@include_once __DIR__ . '/notifications_helper.php';
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user_id'])) { http_response_code(403); echo json_encode(['ok'=>false,'error'=>'login_required']); exit; }
$order_id = (int)($_POST['order_id'] ?? 0);
if (!$order_id) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'missing']); exit; }

// Verify ownership (customer)
$stmt = $conn->prepare("SELECT o.order_id, o.customer_id, c.user_id AS customer_user_id, m.user_id AS merchant_user_id FROM Orders o JOIN Customers c ON o.customer_id=c.customer_id JOIN Merchants m ON o.merchant_id=m.merchant_id WHERE o.order_id=? LIMIT 1");
$stmt->bind_param('i', $order_id);
$stmt->execute();
$o = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$o) { http_response_code(404); echo json_encode(['ok'=>false,'error'=>'not_found']); exit; }
if (($_SESSION['role_id'] ?? 0) != 4 || $_SESSION['user_id'] != $o['customer_user_id']) { http_response_code(403); echo json_encode(['ok'=>false,'error'=>'forbidden']); exit; }

// simulate payment approved: move to preparing AND create delivery record
$conn->begin_transaction();
try {
    $stmt = $conn->prepare("UPDATE Orders SET status='preparing' WHERE order_id=?");
    $stmt->bind_param('i', $order_id);
    $stmt->execute();
    $stmt->close();

    // Create delivery record if doesn't exist (unassigned)
    $stmt = $conn->prepare("SELECT delivery_id FROM Deliveries WHERE order_id = ? LIMIT 1");
    $stmt->bind_param('i', $order_id);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$existing) {
        $stmt = $conn->prepare("INSERT INTO Deliveries (order_id, courier_id, status, created_at) VALUES (?, NULL, 'unassigned', NOW())");
        $stmt->bind_param('i', $order_id);
        $stmt->execute();
        $stmt->close();
    }

    $conn->commit();
    $ok = true;

    // notify merchant to start preparing
    notify_user($conn, $o['merchant_user_id'], null, $order_id, null, 'payment_approved', 'Ödeme onaylandı, sipariş hazırlanmaya başlanabilir.');
    notify_user($conn, $o['customer_user_id'], null, $order_id, null, 'payment_approved', 'Ödemeniz onaylandı, siparişiniz hazırlanıyor.');
} catch (Exception $e) {
    $conn->rollback();
    $ok = false;
}

echo json_encode(['ok'=>$ok]);
