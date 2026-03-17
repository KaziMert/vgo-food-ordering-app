<?php
session_start();
header('Content-Type: text/html; charset=utf-8');
include 'db.php';
@include_once __DIR__ . '/address_helper.php';
@include_once __DIR__ . '/notifications_helper.php';

function render_order_error(string $message, int $httpCode = 400): void {
    http_response_code($httpCode);
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>Hata - VGO</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">';
    echo '</head><body class="bg-light"><div class="container mt-5" style="max-width:720px">';
    echo '<div class="alert alert-danger">' . htmlspecialchars($message) . '</div>';
    echo '<a class="btn btn-primary" href="checkout.php">Checkout\'a Dön</a> ';
    echo '<a class="btn btn-outline-secondary" href="dashboard.php">Dashboard\'a Dön</a>';
    echo '</div></body></html>';
    exit;
}

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 4) {
    render_order_error('Giriş yapmanız gerekiyor.', 403);
}
$user_id = (int)$_SESSION['user_id'];
$merchant_id = isset($_POST['merchant_id']) ? (int)$_POST['merchant_id'] : 0;
$payment_method = isset($_POST['payment_method']) ? (string)$_POST['payment_method'] : 'card';
$allowedPaymentMethods = ['card', 'cash'];
if (!in_array($payment_method, $allowedPaymentMethods, true)) {
    $payment_method = 'card';
}
$product_names = $_POST['product_name'] ?? [];
$qtys = $_POST['quantity'] ?? [];
$unit_prices = $_POST['unit_price'] ?? [];

// If no posted items, try to load from cart
if (!$merchant_id || count($product_names) == 0) {
    // try cart
    $stmt = $conn->prepare("SELECT c.cart_id, c.merchant_id FROM Carts c JOIN Cart_Items ci ON ci.cart_id = c.cart_id WHERE c.user_id=? ORDER BY c.created_at DESC LIMIT 1");
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $c = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$c) {
        // fallback: latest cart even if empty
        $stmt = $conn->prepare("SELECT cart_id, merchant_id FROM Carts WHERE user_id=? ORDER BY created_at DESC LIMIT 1");
        $stmt->bind_param('i', $user_id);
        $stmt->execute();
        $c = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
    if ($c) {
        if (!$merchant_id) $merchant_id = (int)$c['merchant_id'];
        $stmt = $conn->prepare("SELECT product_name, quantity, unit_price, total_price FROM Cart_Items WHERE cart_id=?");
        $stmt->bind_param('i', $c['cart_id']);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $product_names[] = $r['product_name'];
            $qtys[] = (int)$r['quantity'];
            $unit_prices[] = (float)$r['unit_price'];
        }
        $stmt->close();
    }
    if (!$merchant_id || count($product_names) == 0) {
        render_order_error('Sepetiniz boş görünüyor. Lütfen ürün ekleyip tekrar deneyin.', 400);
    }
}

// Get customer info including zone
$stmt = $conn->prepare("SELECT customer_id, zone_id FROM Customers WHERE user_id = ? LIMIT 1");
$stmt->bind_param('i', $user_id);
$stmt->execute();
$c = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$c) { http_response_code(400); echo "no_customer"; exit; }
$customer_id = $c['customer_id'];
$customer_zone_id = $c['zone_id'];

// Resolve delivery address
ensure_default_address($conn, $user_id);
$address_id = isset($_POST['address_id']) ? (int)$_POST['address_id'] : (int)($_SESSION['selected_address_id'] ?? 0);
$address = null;
if ($address_id) {
    $stmt = $conn->prepare("SELECT ca.address_id, ca.address_line, ca.zone_id FROM Customer_Addresses ca WHERE ca.address_id = ? AND ca.user_id = ? LIMIT 1");
    $stmt->bind_param('ii', $address_id, $user_id);
    $stmt->execute();
    $address = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}
if (!$address) {
    $address = resolve_active_address($conn, $user_id);
}
if (!$address) { http_response_code(400); echo "no_address"; exit; }
$address_zone_id = $address['zone_id'] ?? null;

// Validate merchant exists and get merchant zone
$stmt = $conn->prepare("SELECT merchant_id, user_id, zone_id FROM Merchants WHERE merchant_id = ? LIMIT 1");
$stmt->bind_param('i', $merchant_id);
$stmt->execute();
$m = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$m) { http_response_code(404); echo "merchant_not_found"; exit; }
$merchant_user = $m['user_id'];
$merchant_zone_id = $m['zone_id'];

// Zone validation: selected address zone must match merchant zone
if ($address_zone_id && $merchant_zone_id && $address_zone_id != $merchant_zone_id) {
    render_order_error('Seçili adres bölgesi ile sepetinizdeki mağaza bölgesi uyuşmuyor. Lütfen adresi değiştirin veya sepeti temizleyip tekrar deneyin.', 403);
}

// Use address zone primarily, fallback to merchant/customer
$zone_id = $address_zone_id ?: ($merchant_zone_id ?: ($customer_zone_id ?: 1));

// compute total
$total = 0.0;
$items = [];
for ($i=0;$i<count($product_names);$i++) {
    $name = trim($product_names[$i]);
    $q = (int)$qtys[$i]; if ($q < 1) $q = 1;
    $p = (float)$unit_prices[$i]; if ($p < 0) $p = 0;
    $line = $q * $p;
    $total += $line;
    $items[] = ['product_name'=>$name,'quantity'=>$q,'unit_price'=>$p,'total_price'=>$line];
}

$delivery_address = $address['address_line'] ?? '';
$stmt = $conn->prepare("INSERT INTO Orders (customer_id, merchant_id, zone_id, address_id, delivery_address, order_date, status, total_price, payment_method, created_at) VALUES (?, ?, ?, ?, ?, NOW(), 'pending', ?, ?, NOW())");
$stmt->bind_param('iiiisds', $customer_id, $merchant_id, $zone_id, $address['address_id'], $delivery_address, $total, $payment_method);
$ok = $stmt->execute();
if (!$ok) { render_order_error('Sipariş oluşturulamadı. Lütfen daha sonra tekrar deneyin.', 500); }
$order_id = $conn->insert_id;
$stmt->close();

// Insert items
$stmt = $conn->prepare("INSERT INTO Order_Items (order_id, product_name, quantity, unit_price, total_price) VALUES (?, ?, ?, ?, ?)");
foreach ($items as $it) {
    $stmt->bind_param('isidd', $order_id, $it['product_name'], $it['quantity'], $it['unit_price'], $it['total_price']);
    $stmt->execute();
}
$stmt->close();

// Clear cart after order
$conn->query("DELETE ci FROM Cart_Items ci JOIN Carts c ON ci.cart_id=c.cart_id WHERE c.user_id=".(int)$user_id);

// Notify merchant
if (!empty($merchant_user)) {
    notify_user($conn, $merchant_user, null, $order_id, null, 'new_order', 'Yeni bir siparişiniz var.');
}

// Notify customer
notify_user($conn, $user_id, null, $order_id, null, 'order_confirmed', 'Siparişiniz alındı.');

// redirect to order details
header('Location: order_details.php?id=' . $order_id);
exit;