<?php
// One-time seeder: ensures minimum merchants/customers/couriers per zone.
// Usage: open in browser: /seed_geo_entities.php?run=1

header('Content-Type: text/plain; charset=utf-8');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/zones_seed.php';

// Support CLI usage: php seed_geo_entities.php run=1 batch=100 min=2 products=10 addresses=2 favorites=2 orders=1 items=2
if (PHP_SAPI === 'cli') {
    global $argv;
    foreach ($argv as $idx => $arg) {
        if ($idx === 0) continue; // skip script name
        $parts = explode('=', $arg, 2);
        if (count($parts) === 2) {
            $_GET[$parts[0]] = $parts[1];
        } else {
            // allow flags like debug or run
            $_GET[$arg] = '1';
        }
    }
}

if (!isset($_GET['run']) || $_GET['run'] !== '1') {
    echo "This script seeds data. Use browser with ?run=1 or CLI: php seed_geo_entities.php run=1 [key=value ...]" . "\n";
    exit;
}

// When seeding thousands of zones (full Turkey districts), a single request can time out.
// Support batch execution via cursor & batch params so the process can be resumed.
@set_time_limit(0);

$cursor = isset($_GET['cursor']) ? max(0, (int)$_GET['cursor']) : 0; // last processed zone_id
$batch = isset($_GET['batch']) ? max(1, (int)$_GET['batch']) : 50;   // zones per run
$batch = min($batch, 200);

$debug = isset($_GET['debug']) && $_GET['debug'] === '1';
$debugErrors = [];
function dbg_add(array &$debugErrors, bool $debug, string $msg): void {
    if (!$debug) {
        return;
    }
    if (count($debugErrors) >= 200) {
        return;
    }
    $debugErrors[] = $msg;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function hasColumn(mysqli $conn, string $tableName, string $columnName): bool {
    $sql = "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('ss', $tableName, $columnName);
    $stmt->execute();
    $res = $stmt->get_result();
    $has = ($res && $res->num_rows > 0);
    $stmt->close();
    return $has;
}

function hasTable(mysqli $conn, string $tableName): bool {
    $sql = "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('s', $tableName);
    $stmt->execute();
    $res = $stmt->get_result();
    $has = ($res && $res->num_rows > 0);
    $stmt->close();
    return $has;
}

function getRoleId(mysqli $conn, string $roleName, int $fallback): int {
    $stmt = $conn->prepare('SELECT role_id FROM Roles WHERE role_name = ? LIMIT 1');
    $stmt->bind_param('s', $roleName);
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return $row ? (int)$row['role_id'] : $fallback;
}

function insertUser(mysqli $conn, int $roleId, string $fullName, string $email, string $phone, string $plainPassword): int {
    $hash = password_hash($plainPassword, PASSWORD_DEFAULT);

    $columns = ['role_id', 'full_name', 'email', 'phone', 'password_hash'];
    $placeholders = '?,?,?,?,?';

    $hasStatus = hasColumn($conn, 'Users', 'status');
    $hasCreatedAt = hasColumn($conn, 'Users', 'created_at');

    if ($hasStatus) {
        $columns[] = 'status';
        $placeholders .= ',?';
    }
    if ($hasCreatedAt) {
        $columns[] = 'created_at';
        $placeholders .= ',?';
    }

    $sql = 'INSERT INTO Users (' . implode(',', $columns) . ') VALUES (' . $placeholders . ')';
    $stmt = $conn->prepare($sql);

    $types = 'issss';
    $params = [$roleId, $fullName, $email, $phone, $hash];
    if ($hasStatus) {
        $types .= 's';
        $params[] = 'active';
    }
    if ($hasCreatedAt) {
        $types .= 's';
        $params[] = date('Y-m-d H:i:s');
    }

    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $newId = (int)$conn->insert_id;
    $stmt->close();
    return $newId;
}

function ensureProductsForMerchant(mysqli $conn, int $merchantId, int $count): int {
    $inserted = 0;

    $stmtCount = $conn->prepare('SELECT COUNT(*) AS cnt FROM Products WHERE merchant_id = ?');
    $stmtCount->bind_param('i', $merchantId);
    $stmtCount->execute();
    $row = $stmtCount->get_result()->fetch_assoc();
    $existing = (int)$row['cnt'];
    $stmtCount->close();

    $needed = max(0, $count - $existing);
    if ($needed === 0) {
        return 0;
    }

    $hasDesc = hasColumn($conn, 'Products', 'description');
    $hasCategory = hasColumn($conn, 'Products', 'category');
    $hasIsActive = hasColumn($conn, 'Products', 'is_active');

    $baseColumns = ['merchant_id', 'product_name', 'price'];
    $basePlaceholders = '?,?,?';
    $types = 'isd';

    if ($hasDesc) {
        $baseColumns[] = 'description';
        $basePlaceholders .= ',?';
        $types .= 's';
    }
    if ($hasCategory) {
        $baseColumns[] = 'category';
        $basePlaceholders .= ',?';
        $types .= 's';
    }
    if ($hasIsActive) {
        $baseColumns[] = 'is_active';
        $basePlaceholders .= ',?';
        $types .= 'i';
    }

    $stmt = $conn->prepare('INSERT INTO Products (' . implode(',', $baseColumns) . ') VALUES (' . $basePlaceholders . ')');

    for ($i = 1; $i <= $needed; $i++) {
        $name = 'Seed Product ' . $i;
        $price = 49.90 + ($i * 5);
        $params = [$merchantId, $name, $price];
        if ($hasDesc) {
            $params[] = 'Seeded product';
        }
        if ($hasCategory) {
            $params[] = 'Seed';
        }
        if ($hasIsActive) {
            $params[] = 1;
        }

        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $inserted += (int)$stmt->affected_rows;
    }

    $stmt->close();
    return $inserted;
}

function ensureAddressesForUser(mysqli $conn, int $userId, string $city, int $zoneId, string $zoneName, int $targetCount): int {
    if (!hasTable($conn, 'Customer_Addresses')) {
        return 0;
    }

    $stmtCount = $conn->prepare('SELECT COUNT(*) AS cnt FROM Customer_Addresses WHERE user_id = ?');
    $stmtCount->bind_param('i', $userId);
    $stmtCount->execute();
    $existing = (int)$stmtCount->get_result()->fetch_assoc()['cnt'];
    $stmtCount->close();

    $needed = max(0, $targetCount - $existing);
    if ($needed === 0) {
        return 0;
    }

    $hasCity = hasColumn($conn, 'Customer_Addresses', 'city');
    $hasZoneId = hasColumn($conn, 'Customer_Addresses', 'zone_id');
    $hasIsDefault = hasColumn($conn, 'Customer_Addresses', 'is_default');
    $hasPostal = hasColumn($conn, 'Customer_Addresses', 'postal_code');

    $created = 0;
    for ($i = 0; $i < $needed; $i++) {
        $title = ($existing + $i) === 0 ? 'Ev' : (($existing + $i) === 1 ? 'İş' : ('Adres ' . ($existing + $i + 1)));
        $addrLine = "{$zoneName}, {$city} - Seed";

        $cols = ['user_id', 'title', 'address_line'];
        $ph = '?,?,?';
        $types = 'iss';
        $params = [$userId, $title, $addrLine];

        if ($hasCity) {
            $cols[] = 'city';
            $ph .= ',?';
            $types .= 's';
            $params[] = $city;
        }
        if ($hasPostal) {
            $cols[] = 'postal_code';
            $ph .= ',?';
            $types .= 's';
            $params[] = '00000';
        }
        if ($hasZoneId) {
            $cols[] = 'zone_id';
            $ph .= ',?';
            $types .= 'i';
            $params[] = $zoneId;
        }
        if ($hasIsDefault) {
            $cols[] = 'is_default';
            $ph .= ',?';
            $types .= 'i';
            // only the first address defaults
            $params[] = (($existing + $i) === 0) ? 1 : 0;
        }

        $stmt = $conn->prepare('INSERT INTO Customer_Addresses (' . implode(',', $cols) . ') VALUES (' . $ph . ')');
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $created += (int)$stmt->affected_rows;
        $stmt->close();
    }

    return $created;
}

function ensureFavoritesForUser(mysqli $conn, int $userId, array $merchantIds, int $targetCount): int {
    if (!hasTable($conn, 'Favorites') || empty($merchantIds)) {
        return 0;
    }

    $stmtCount = $conn->prepare('SELECT COUNT(*) AS cnt FROM Favorites WHERE user_id = ?');
    $stmtCount->bind_param('i', $userId);
    $stmtCount->execute();
    $existing = (int)$stmtCount->get_result()->fetch_assoc()['cnt'];
    $stmtCount->close();

    $needed = max(0, $targetCount - $existing);
    if ($needed === 0) {
        return 0;
    }

    $created = 0;
    $stmtIns = $conn->prepare('INSERT IGNORE INTO Favorites (user_id, merchant_id) VALUES (?, ?)');

    // deterministic shuffle per user
    $pool = $merchantIds;
    shuffle($pool);
    $tries = 0;
    $idx = 0;
    while ($created < $needed && $tries < 50 && $idx < count($pool)) {
        $mid = (int)$pool[$idx++];
        $stmtIns->bind_param('ii', $userId, $mid);
        $stmtIns->execute();
        $created += (int)$stmtIns->affected_rows;
        $tries++;
    }
    $stmtIns->close();
    return $created;
}

function ensureOrdersForCustomer(mysqli $conn, int $customerId, int $userId, int $zoneId, int $addressId, array $merchantIds, array $courierIds, int $ordersTarget, int $itemsPerOrder): array {
    $out = ['orders' => 0, 'items' => 0, 'deliveries' => 0];

    if (!hasTable($conn, 'Orders') || !hasTable($conn, 'Order_Items') || empty($merchantIds)) {
        return $out;
    }

    $stmtCount = $conn->prepare('SELECT COUNT(*) AS cnt FROM Orders WHERE customer_id = ?');
    $stmtCount->bind_param('i', $customerId);
    $stmtCount->execute();
    $existing = (int)$stmtCount->get_result()->fetch_assoc()['cnt'];
    $stmtCount->close();

    $needed = max(0, $ordersTarget - $existing);
    if ($needed === 0) {
        return $out;
    }

    $hasDiscount = hasColumn($conn, 'Orders', 'discount_amount');
    $hasDeliveryCost = hasColumn($conn, 'Orders', 'delivery_cost');
    $hasCoupon = hasColumn($conn, 'Orders', 'coupon_code');
    $hasOrderDate = hasColumn($conn, 'Orders', 'order_date');

    $hasDeliveryTable = hasTable($conn, 'Deliveries');
    $deliveryHasCourier = $hasDeliveryTable && hasColumn($conn, 'Deliveries', 'courier_id');
    $deliveryHasStatus = $hasDeliveryTable && hasColumn($conn, 'Deliveries', 'status');

    $stmtOrderIns = $conn->prepare(
        'INSERT INTO Orders (customer_id, merchant_id, zone_id, address_id, delivery_address, order_date, status, total_price, discount_amount, delivery_cost, coupon_code, payment_method) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    // If schema differs, fall back to minimal required set
    $canUseFullInsert = true;
    foreach (['customer_id','merchant_id','zone_id','order_date','status','total_price','payment_method'] as $col) {
        if (!hasColumn($conn, 'Orders', $col)) {
            $canUseFullInsert = false;
            break;
        }
    }
    if (!$canUseFullInsert) {
        $stmtOrderIns->close();
        $stmtOrderIns = $conn->prepare('INSERT INTO Orders (customer_id, merchant_id, zone_id, order_date, status, total_price, payment_method) VALUES (?, ?, ?, ?, ?, ?, ?)');
    }

    $stmtItemIns = $conn->prepare('INSERT INTO Order_Items (order_id, product_name, quantity, unit_price, total_price) VALUES (?, ?, ?, ?, ?)');

    $stmtDeliveryIns = null;
    if ($hasDeliveryTable && hasColumn($conn, 'Deliveries', 'order_id')) {
        if ($deliveryHasCourier && $deliveryHasStatus) {
            $stmtDeliveryIns = $conn->prepare('INSERT IGNORE INTO Deliveries (order_id, courier_id, status) VALUES (?, ?, ?)');
        } elseif ($deliveryHasCourier) {
            $stmtDeliveryIns = $conn->prepare('INSERT IGNORE INTO Deliveries (order_id, courier_id) VALUES (?, ?)');
        } elseif ($deliveryHasStatus) {
            $stmtDeliveryIns = $conn->prepare('INSERT IGNORE INTO Deliveries (order_id, status) VALUES (?, ?)');
        } else {
            $stmtDeliveryIns = $conn->prepare('INSERT IGNORE INTO Deliveries (order_id) VALUES (?)');
        }
    }

    for ($i = 0; $i < $needed; $i++) {
        $merchantId = (int)$merchantIds[array_rand($merchantIds)];

        // pick some products
        $prodRes = $conn->query('SELECT product_name, price FROM Products WHERE merchant_id = ' . (int)$merchantId . ' AND is_active = 1 ORDER BY product_id DESC LIMIT 25');
        $products = [];
        if ($prodRes) {
            while ($r = $prodRes->fetch_assoc()) {
                $products[] = $r;
            }
        }
        if (empty($products)) {
            // seed minimal products if none
            ensureProductsForMerchant($conn, $merchantId, 8);
            $prodRes = $conn->query('SELECT product_name, price FROM Products WHERE merchant_id = ' . (int)$merchantId . ' ORDER BY product_id DESC LIMIT 25');
            if ($prodRes) {
                while ($r = $prodRes->fetch_assoc()) {
                    $products[] = $r;
                }
            }
        }

        $pickCount = min($itemsPerOrder, max(1, count($products)));
        shuffle($products);
        $picked = array_slice($products, 0, $pickCount);

        $total = 0.0;
        foreach ($picked as $p) {
            $total += (float)$p['price'];
        }

        $now = date('Y-m-d H:i:s');
        $status = 'delivered';
        $payment = 'cash';
        $deliveryAddress = 'Seed address';

        $conn->begin_transaction();
        try {
            if ($canUseFullInsert) {
                $discount = 0.0;
                $deliveryCost = 0.0;
                $coupon = null;

                $stmtOrderIns->bind_param(
                    'iiiisssdddss',
                    $customerId,
                    $merchantId,
                    $zoneId,
                    $addressId,
                    $deliveryAddress,
                    $now,
                    $status,
                    $total,
                    $discount,
                    $deliveryCost,
                    $coupon,
                    $payment
                );
            } else {
                $stmtOrderIns->bind_param('iiissds', $customerId, $merchantId, $zoneId, $now, $status, $total, $payment);
            }
            $stmtOrderIns->execute();
            $orderId = (int)$conn->insert_id;
            $out['orders']++;

            foreach ($picked as $p) {
                $qty = 1;
                $unit = (float)$p['price'];
                $lineTotal = $unit * $qty;
                $name = $p['product_name'];
                $stmtItemIns->bind_param('isidd', $orderId, $name, $qty, $unit, $lineTotal);
                $stmtItemIns->execute();
                $out['items'] += (int)$stmtItemIns->affected_rows;
            }

            if ($stmtDeliveryIns) {
                $courierId = !empty($courierIds) ? (int)$courierIds[array_rand($courierIds)] : null;
                $dStatus = 'delivered';
                if ($deliveryHasCourier && $deliveryHasStatus && $courierId !== null) {
                    $stmtDeliveryIns->bind_param('iis', $orderId, $courierId, $dStatus);
                } elseif ($deliveryHasCourier && $courierId !== null) {
                    $stmtDeliveryIns->bind_param('ii', $orderId, $courierId);
                } elseif ($deliveryHasStatus) {
                    $stmtDeliveryIns->bind_param('is', $orderId, $dStatus);
                } else {
                    $stmtDeliveryIns->bind_param('i', $orderId);
                }
                $stmtDeliveryIns->execute();
                $out['deliveries'] += (int)$stmtDeliveryIns->affected_rows;
            }

            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
        }
    }

    $stmtOrderIns->close();
    $stmtItemIns->close();
    if ($stmtDeliveryIns) {
        $stmtDeliveryIns->close();
    }

    return $out;
}

// 0) Make sure zones are sane first
try {
    if (function_exists('vgo_zones_look_broken') && vgo_zones_look_broken($conn)) {
        vgo_seed_core_zones($conn);
    }
} catch (Throwable $e) {
    // ignore
}

$roleCourier = getRoleId($conn, 'Courier', 3);
$roleCustomer = getRoleId($conn, 'Customer', 4);
$roleMerchant = getRoleId($conn, 'Merchant', 5);

$minPerZone = isset($_GET['min']) ? max(1, (int)$_GET['min']) : 2;
$productsPerMerchant = isset($_GET['products']) ? max(1, (int)$_GET['products']) : 10;
$addressesPerCustomer = isset($_GET['addresses']) ? max(1, (int)$_GET['addresses']) : 2;
$favoritesPerCustomer = isset($_GET['favorites']) ? max(0, (int)$_GET['favorites']) : 2;
$ordersPerCustomer = isset($_GET['orders']) ? max(0, (int)$_GET['orders']) : 1;
$itemsPerOrder = isset($_GET['items']) ? max(1, (int)$_GET['items']) : 2;

// Safety cap
$minPerZone = min($minPerZone, 5);
$productsPerMerchant = min($productsPerMerchant, 25);
$ordersPerCustomer = min($ordersPerCustomer, 5);
$favoritesPerCustomer = min($favoritesPerCustomer, 20);

$plainPassword = '123456';

$zonesHasActive = hasColumn($conn, 'Zones', 'is_active');

$zonesSql = 'SELECT zone_id, city, zone_name FROM Zones';
$where = [];
if ($zonesHasActive) {
    $where[] = 'is_active = 1';
}
if ($cursor > 0) {
    $where[] = 'zone_id > ' . (int)$cursor;
}
if (!empty($where)) {
    $zonesSql .= ' WHERE ' . implode(' AND ', $where);
}
$zonesSql .= ' ORDER BY zone_id ASC LIMIT ' . (int)$batch;

$zonesRes = $conn->query($zonesSql);
$zones = [];
while ($z = $zonesRes->fetch_assoc()) {
    $zones[] = [
        'zone_id' => (int)$z['zone_id'],
        'city' => $z['city'],
        'zone_name' => $z['zone_name'],
    ];
}

echo "Zones (batch): " . count($zones) . " (cursor_in={$cursor}, batch={$batch})\n";

echo "Seeding per zone: min={$minPerZone}, products/merchant={$productsPerMerchant}, addresses/customer={$addressesPerCustomer}, favorites/customer={$favoritesPerCustomer}, orders/customer={$ordersPerCustomer}, items/order={$itemsPerOrder}\n";

$createdUsers = 0;
$createdMerchants = 0;
$createdCustomers = 0;
$createdCouriers = 0;
$createdProducts = 0;
$createdAddresses = 0;
$createdFavorites = 0;
$createdOrders = 0;
$createdOrderItems = 0;
$createdDeliveries = 0;

foreach ($zones as $zone) {
    $zoneId = $zone['zone_id'];
    $city = $zone['city'];
    $zoneName = $zone['zone_name'];

    // Merchants
    $mCnt = 0;
    if (hasColumn($conn, 'Merchants', 'zone_id')) {
        $stmtM = $conn->prepare('SELECT COUNT(*) AS cnt FROM Merchants WHERE zone_id = ?');
        $stmtM->bind_param('i', $zoneId);
        $stmtM->execute();
        $mCnt = (int)$stmtM->get_result()->fetch_assoc()['cnt'];
        $stmtM->close();
    } else {
        dbg_add($debugErrors, $debug, 'Merchants.zone_id missing; cannot seed merchants per zone');
    }

    for ($i = $mCnt; $i < $minPerZone; $i++) {
        $suffix = $zoneId . '_' . ($i + 1) . '_' . substr((string)microtime(true), -6);
        $email = "m_{$suffix}@vgo.local";
        $phone = '5' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        $fullName = "Merchant {$city} {$zoneName} {$i}";

        $conn->begin_transaction();
        try {
            $userId = insertUser($conn, $roleMerchant, $fullName, $email, $phone, $plainPassword);
            $createdUsers++;

            $storeName = "{$zoneName} Dukkan " . ($i + 1);
            $tax = 'TAX' . $zoneId . str_pad((string)random_int(0, 99999), 5, '0', STR_PAD_LEFT);
            $address = "{$zoneName}, {$city}";

            $merchantCols = ['user_id', 'store_name', 'tax_number', 'address'];
            $merchantPlaceholders = '?,?,?,?';
            $types = 'isss';
            $params = [$userId, $storeName, $tax, $address];

            if (hasColumn($conn, 'Merchants', 'city')) {
                $merchantCols[] = 'city';
                $merchantPlaceholders .= ',?';
                $types .= 's';
                $params[] = $city;
            }
            if (hasColumn($conn, 'Merchants', 'zone_id')) {
                $merchantCols[] = 'zone_id';
                $merchantPlaceholders .= ',?';
                $types .= 'i';
                $params[] = $zoneId;
            }

            $hasOpen = hasColumn($conn, 'Merchants', 'opening_time');
            $hasClose = hasColumn($conn, 'Merchants', 'closing_time');
            $hasIsActive = hasColumn($conn, 'Merchants', 'is_active');
            $hasAvgPrep = hasColumn($conn, 'Merchants', 'avg_preparation_time');
            $hasRating = hasColumn($conn, 'Merchants', 'rating_avg');

            if ($hasOpen) {
                $merchantCols[] = 'opening_time';
                $merchantPlaceholders .= ',?';
                $types .= 's';
                $params[] = '09:00:00';
            }
            if ($hasClose) {
                $merchantCols[] = 'closing_time';
                $merchantPlaceholders .= ',?';
                $types .= 's';
                $params[] = '23:00:00';
            }
            if ($hasAvgPrep) {
                $merchantCols[] = 'avg_preparation_time';
                $merchantPlaceholders .= ',?';
                $types .= 'i';
                $params[] = 25;
            }
            if ($hasRating) {
                $merchantCols[] = 'rating_avg';
                $merchantPlaceholders .= ',?';
                $types .= 'd';
                $params[] = 0.0;
            }
            if ($hasIsActive) {
                $merchantCols[] = 'is_active';
                $merchantPlaceholders .= ',?';
                $types .= 'i';
                $params[] = 1;
            }

            $stmtInsM = $conn->prepare('INSERT INTO Merchants (' . implode(',', $merchantCols) . ') VALUES (' . $merchantPlaceholders . ')');
            $stmtInsM->bind_param($types, ...$params);
            $stmtInsM->execute();
            $createdMerchants += (int)$stmtInsM->affected_rows;
            $merchantId = (int)$conn->insert_id;
            $stmtInsM->close();

            $createdProducts += ensureProductsForMerchant($conn, $merchantId, $productsPerMerchant);

            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            // Ignore duplicates and continue
            dbg_add($debugErrors, $debug, "Merchant seed failed zone_id={$zoneId}: " . $e->getMessage());
        }
    }

    // Customers
    $cCnt = 0;
    if (hasColumn($conn, 'Customers', 'zone_id')) {
        $stmtC = $conn->prepare('SELECT COUNT(*) AS cnt FROM Customers WHERE zone_id = ?');
        $stmtC->bind_param('i', $zoneId);
        $stmtC->execute();
        $cCnt = (int)$stmtC->get_result()->fetch_assoc()['cnt'];
        $stmtC->close();
    } elseif (hasTable($conn, 'Customer_Addresses') && hasColumn($conn, 'Customer_Addresses', 'zone_id')) {
        $stmtC = $conn->prepare('SELECT COUNT(DISTINCT user_id) AS cnt FROM Customer_Addresses WHERE zone_id = ?');
        $stmtC->bind_param('i', $zoneId);
        $stmtC->execute();
        $cCnt = (int)$stmtC->get_result()->fetch_assoc()['cnt'];
        $stmtC->close();
    } else {
        dbg_add($debugErrors, $debug, 'No Customers.zone_id or Customer_Addresses.zone_id; cannot count customers per zone');
    }

    for ($i = $cCnt; $i < $minPerZone; $i++) {
        $suffix = $zoneId . '_' . ($i + 1) . '_' . substr((string)microtime(true), -6);
        $email = "c_{$suffix}@vgo.local";
        $phone = '5' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        $fullName = "Customer {$city} {$zoneName} {$i}";

        $conn->begin_transaction();
        try {
            $userId = insertUser($conn, $roleCustomer, $fullName, $email, $phone, $plainPassword);
            $createdUsers++;

            // Customers table in this project commonly includes extra columns.
            $custCols = ['user_id'];
            $custPlaceholders = '?';
            $custTypes = 'i';
            $custParams = [$userId];

            if (hasColumn($conn, 'Customers', 'zone_id')) {
                $custCols[] = 'zone_id';
                $custPlaceholders .= ',?';
                $custTypes .= 'i';
                $custParams[] = $zoneId;
            }
            if (hasColumn($conn, 'Customers', 'default_address')) {
                $custCols[] = 'default_address';
                $custPlaceholders .= ',?';
                $custTypes .= 's';
                $custParams[] = "{$zoneName}, {$city}";
            }
            if (hasColumn($conn, 'Customers', 'city')) {
                $custCols[] = 'city';
                $custPlaceholders .= ',?';
                $custTypes .= 's';
                $custParams[] = $city;
            }
            if (hasColumn($conn, 'Customers', 'postal_code')) {
                $custCols[] = 'postal_code';
                $custPlaceholders .= ',?';
                $custTypes .= 's';
                $custParams[] = '00000';
            }
            if (hasColumn($conn, 'Customers', 'saved_payment_method')) {
                $custCols[] = 'saved_payment_method';
                $custPlaceholders .= ',?';
                $custTypes .= 's';
                $custParams[] = 'cash';
            }
            if (hasColumn($conn, 'Customers', 'loyalty_points')) {
                $custCols[] = 'loyalty_points';
                $custPlaceholders .= ',?';
                $custTypes .= 'i';
                $custParams[] = 0;
            }
            if (hasColumn($conn, 'Customers', 'preferred_language')) {
                $custCols[] = 'preferred_language';
                $custPlaceholders .= ',?';
                $custTypes .= 's';
                $custParams[] = 'tr';
            }

            $stmtInsC = $conn->prepare('INSERT INTO Customers (' . implode(',', $custCols) . ') VALUES (' . $custPlaceholders . ')');
            $stmtInsC->bind_param($custTypes, ...$custParams);
            $stmtInsC->execute();
            $createdCustomers += (int)$stmtInsC->affected_rows;
            $stmtInsC->close();

            $createdAddresses += ensureAddressesForUser($conn, $userId, $city, $zoneId, $zoneName, $addressesPerCustomer);

            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            dbg_add($debugErrors, $debug, "Customer seed failed zone_id={$zoneId}: " . $e->getMessage());
        }
    }

    // Couriers
    $rCnt = 0;
    if (hasColumn($conn, 'Couriers', 'current_zone_id')) {
        $stmtR = $conn->prepare('SELECT COUNT(*) AS cnt FROM Couriers WHERE current_zone_id = ?');
        $stmtR->bind_param('i', $zoneId);
        $stmtR->execute();
        $rCnt = (int)$stmtR->get_result()->fetch_assoc()['cnt'];
        $stmtR->close();
    } elseif (hasColumn($conn, 'Couriers', 'zone_id')) {
        $stmtR = $conn->prepare('SELECT COUNT(*) AS cnt FROM Couriers WHERE zone_id = ?');
        $stmtR->bind_param('i', $zoneId);
        $stmtR->execute();
        $rCnt = (int)$stmtR->get_result()->fetch_assoc()['cnt'];
        $stmtR->close();
    } else {
        dbg_add($debugErrors, $debug, 'No Couriers.current_zone_id or Couriers.zone_id; cannot count couriers per zone');
    }

    for ($i = $rCnt; $i < $minPerZone; $i++) {
        $suffix = $zoneId . '_' . ($i + 1) . '_' . substr((string)microtime(true), -6);
        $email = "r_{$suffix}@vgo.local";
        $phone = '5' . str_pad((string)random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
        $fullName = "Courier {$city} {$zoneName} {$i}";

        $conn->begin_transaction();
        try {
            $userId = insertUser($conn, $roleCourier, $fullName, $email, $phone, $plainPassword);
            $createdUsers++;

            // Couriers often require license_number and may include other stats.
            $courierCols = ['user_id'];
            $courierPh = '?';
            $courierTypes = 'i';
            $courierParams = [$userId];

            if (hasColumn($conn, 'Couriers', 'vehicle_type')) {
                $courierCols[] = 'vehicle_type';
                $courierPh .= ',?';
                $courierTypes .= 's';
                $courierParams[] = 'motorcycle';
            }
            if (hasColumn($conn, 'Couriers', 'vehicle_plate')) {
                $courierCols[] = 'vehicle_plate';
                $courierPh .= ',?';
                $courierTypes .= 's';
                $courierParams[] = '34SEED' . str_pad((string)random_int(0, 999), 3, '0', STR_PAD_LEFT);
            }
            if (hasColumn($conn, 'Couriers', 'license_number')) {
                $courierCols[] = 'license_number';
                $courierPh .= ',?';
                $courierTypes .= 's';
                $courierParams[] = 'LIC' . $zoneId . str_pad((string)random_int(0, 99999), 5, '0', STR_PAD_LEFT);
            }

            if (hasColumn($conn, 'Couriers', 'current_zone_id')) {
                $courierCols[] = 'current_zone_id';
                $courierPh .= ',?';
                $courierTypes .= 'i';
                $courierParams[] = $zoneId;
            } elseif (hasColumn($conn, 'Couriers', 'zone_id')) {
                $courierCols[] = 'zone_id';
                $courierPh .= ',?';
                $courierTypes .= 'i';
                $courierParams[] = $zoneId;
            }

            if (hasColumn($conn, 'Couriers', 'is_available')) {
                $courierCols[] = 'is_available';
                $courierPh .= ',?';
                $courierTypes .= 'i';
                $courierParams[] = 1;
            }
            if (hasColumn($conn, 'Couriers', 'rating_avg')) {
                $courierCols[] = 'rating_avg';
                $courierPh .= ',?';
                $courierTypes .= 'd';
                $courierParams[] = 0.0;
            }
            if (hasColumn($conn, 'Couriers', 'total_deliveries')) {
                $courierCols[] = 'total_deliveries';
                $courierPh .= ',?';
                $courierTypes .= 'i';
                $courierParams[] = 0;
            }

            $stmtInsR = $conn->prepare('INSERT INTO Couriers (' . implode(',', $courierCols) . ') VALUES (' . $courierPh . ')');
            $stmtInsR->bind_param($courierTypes, ...$courierParams);
            $stmtInsR->execute();
            $createdCouriers += (int)$stmtInsR->affected_rows;
            $stmtInsR->close();

            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            dbg_add($debugErrors, $debug, "Courier seed failed zone_id={$zoneId}: " . $e->getMessage());
        }
    }

    // Enrichment for this zone: favorites + orders for customers
    // Merchant IDs in zone
    $merchantIds = [];
    if (hasTable($conn, 'Merchants')) {
        $mWhere = hasColumn($conn, 'Merchants', 'zone_id') ? (' WHERE zone_id = ' . (int)$zoneId) : '';
        $mRes = $conn->query('SELECT merchant_id FROM Merchants' . $mWhere);
        if ($mRes) {
            while ($mr = $mRes->fetch_assoc()) {
                $merchantIds[] = (int)$mr['merchant_id'];
            }
        }
    }
    // Courier IDs in zone
    $courierIds = [];
    if (hasTable($conn, 'Couriers')) {
        $czCol = hasColumn($conn, 'Couriers', 'current_zone_id') ? 'current_zone_id' : (hasColumn($conn, 'Couriers', 'zone_id') ? 'zone_id' : '');
        $cRes = null;
        if ($czCol !== '') {
            $cRes = $conn->query('SELECT courier_id FROM Couriers WHERE ' . $czCol . ' = ' . (int)$zoneId);
        } else {
            dbg_add($debugErrors, $debug, 'No courier zone column; skipping courier enrichment');
        }
        if ($cRes) {
            while ($cr = $cRes->fetch_assoc()) {
                $courierIds[] = (int)$cr['courier_id'];
            }
        }
    }

    if (!empty($merchantIds) && hasTable($conn, 'Customers')) {
        $custRes = $conn->query('SELECT customer_id, user_id FROM Customers WHERE zone_id = ' . (int)$zoneId . ' ORDER BY customer_id DESC');
        if ($custRes) {
            while ($cu = $custRes->fetch_assoc()) {
                $cUserId = (int)$cu['user_id'];
                $cCustomerId = (int)$cu['customer_id'];

                if ($favoritesPerCustomer > 0) {
                    $createdFavorites += ensureFavoritesForUser($conn, $cUserId, $merchantIds, $favoritesPerCustomer);
                }

                if ($ordersPerCustomer > 0 && hasTable($conn, 'Customer_Addresses')) {
                    $addrId = 0;
                    $addrRes = $conn->query('SELECT address_id FROM Customer_Addresses WHERE user_id = ' . (int)$cUserId . ' ORDER BY is_default DESC, address_id ASC LIMIT 1');
                    if ($addrRes && ($ar = $addrRes->fetch_assoc())) {
                        $addrId = (int)$ar['address_id'];
                    }
                    if ($addrId > 0) {
                        $orderOut = ensureOrdersForCustomer($conn, $cCustomerId, $cUserId, $zoneId, $addrId, $merchantIds, $courierIds, $ordersPerCustomer, $itemsPerOrder);
                        $createdOrders += $orderOut['orders'];
                        $createdOrderItems += $orderOut['items'];
                        $createdDeliveries += $orderOut['deliveries'];
                    }
                }
            }
        }
    }
}

// Progress markers for batch execution
$lastZoneId = 0;
if (!empty($zones)) {
    $last = $zones[count($zones) - 1];
    $lastZoneId = (int)$last['zone_id'];
}
$done = (count($zones) < $batch);
echo "\nPROGRESS cursor_in={$cursor} cursor_out={$lastZoneId} batch={$batch} done=" . ($done ? '1' : '0') . "\n";

echo "\nDone.\n";
echo "Users created: {$createdUsers}\n";
echo "Merchants created: {$createdMerchants}\n";
echo "Products created: {$createdProducts}\n";
echo "Customers created: {$createdCustomers}\n";
echo "Addresses created: {$createdAddresses}\n";
echo "Couriers created: {$createdCouriers}\n";
echo "Favorites created: {$createdFavorites}\n";
echo "Orders created: {$createdOrders}\n";
echo "Order items created: {$createdOrderItems}\n";
echo "Deliveries created: {$createdDeliveries}\n";
echo "Default password for seeded users: {$plainPassword}\n";

if ($debug && !empty($debugErrors)) {
    echo "\n--- DEBUG ERRORS (first " . count($debugErrors) . ") ---\n";
    foreach ($debugErrors as $msg) {
        echo $msg . "\n";
    }
}
