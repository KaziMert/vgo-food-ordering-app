<?php
header('Content-Type: text/plain; charset=utf-8');
require_once __DIR__ . '/db.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function hasColumn(mysqli $conn, string $table, string $column): bool {
    $sql = "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $res = $stmt->get_result();
    $ok = ($res && $res->num_rows > 0);
    $stmt->close();
    return $ok;
}

$zonesHasActive = hasColumn($conn, 'Zones', 'is_active');
$customersHasZoneId = hasColumn($conn, 'Customers', 'zone_id');
$couriersHasCurrentZoneId = hasColumn($conn, 'Couriers', 'current_zone_id');
$couriersHasZoneId = hasColumn($conn, 'Couriers', 'zone_id');
$addressesHasZoneId = hasColumn($conn, 'Customer_Addresses', 'zone_id');

$zonesSql = 'SELECT zone_id, city, zone_name FROM Zones' . ($zonesHasActive ? ' WHERE is_active = 1' : '') . ' ORDER BY city, zone_name';
$zonesRes = $conn->query($zonesSql);
$zones = [];
while ($row = $zonesRes->fetch_assoc()) {
    $zones[] = [
        'zone_id' => (int)$row['zone_id'],
        'city' => $row['city'],
        'zone_name' => $row['zone_name'],
    ];
}

$totalZones = count($zones);
$okZones = 0;
$badZones = [];

// Prepared statements for counts
$stmtMerchants = $conn->prepare('SELECT COUNT(*) AS cnt FROM Merchants WHERE zone_id = ?');
$stmtProducts = $conn->prepare('SELECT COUNT(*) AS cnt FROM Products p INNER JOIN Merchants m ON p.merchant_id = m.merchant_id WHERE m.zone_id = ?');

$stmtCustomers = null;
if ($customersHasZoneId) {
    $stmtCustomers = $conn->prepare('SELECT COUNT(*) AS cnt FROM Customers WHERE zone_id = ?');
} elseif ($addressesHasZoneId) {
    // Fallback: count distinct users who have an address in this zone
    $stmtCustomers = $conn->prepare('SELECT COUNT(DISTINCT user_id) AS cnt FROM Customer_Addresses WHERE zone_id = ?');
}

$stmtCouriers = null;
if ($couriersHasCurrentZoneId) {
    $stmtCouriers = $conn->prepare('SELECT COUNT(*) AS cnt FROM Couriers WHERE current_zone_id = ?');
} elseif ($couriersHasZoneId) {
    $stmtCouriers = $conn->prepare('SELECT COUNT(*) AS cnt FROM Couriers WHERE zone_id = ?');
} else {
    // last resort: can only count total couriers
    $stmtCouriers = $conn->prepare('SELECT COUNT(*) AS cnt FROM Couriers');
}

echo "Zone coverage check\n";
echo "Zones scanned: {$totalZones}\n\n";
echo "Legend: merchants/customers/couriers/products\n\n";

foreach ($zones as $z) {
    $zoneId = $z['zone_id'];

    $stmtMerchants->bind_param('i', $zoneId);
    $stmtMerchants->execute();
    $mCnt = (int)$stmtMerchants->get_result()->fetch_assoc()['cnt'];

    $cCnt = -1;
    if ($stmtCustomers) {
        $stmtCustomers->bind_param('i', $zoneId);
        $stmtCustomers->execute();
        $cCnt = (int)$stmtCustomers->get_result()->fetch_assoc()['cnt'];
    }

    $stmtCouriers->bind_param('i', $zoneId);
    try {
        $stmtCouriers->execute();
        $rCnt = (int)$stmtCouriers->get_result()->fetch_assoc()['cnt'];
    } catch (Throwable $e) {
        // If the fallback stmt doesn't accept a parameter (total couriers), retry without bind
        $rCnt = 0;
        try {
            $res = $conn->query('SELECT COUNT(*) AS cnt FROM Couriers');
            $rCnt = $res ? (int)$res->fetch_assoc()['cnt'] : 0;
        } catch (Throwable $e2) {
            $rCnt = 0;
        }
    }

    $stmtProducts->bind_param('i', $zoneId);
    $stmtProducts->execute();
    $pCnt = (int)$stmtProducts->get_result()->fetch_assoc()['cnt'];

    $hasAll = ($mCnt >= 1) && ($pCnt >= 1) && ($rCnt >= 1) && ($cCnt >= 1);

    $line = sprintf(
        '%s / %s (zone_id=%d): %d/%d/%d/%d',
        $z['city'],
        $z['zone_name'],
        $zoneId,
        $mCnt,
        $cCnt,
        $rCnt,
        $pCnt
    );

    if ($hasAll) {
        $okZones++;
        echo "OK  - {$line}\n";
    } else {
        echo "MISS- {$line}\n";
        $badZones[] = $line;
    }
}

echo "\nSummary\n";
echo "OK zones: {$okZones}/{$totalZones}\n";
echo "Missing zones: " . count($badZones) . "\n";

if (!empty($badZones)) {
    echo "\nMissing details (first 50)\n";
    $shown = 0;
    foreach ($badZones as $b) {
        echo "- {$b}\n";
        $shown++;
        if ($shown >= 50) {
            break;
        }
    }
}

$stmtMerchants->close();
$stmtProducts->close();
if ($stmtCustomers) {
    $stmtCustomers->close();
}
if ($stmtCouriers) {
    $stmtCouriers->close();
}
