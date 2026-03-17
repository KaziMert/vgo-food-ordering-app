<?php
// Repairs legacy data where Customer_Addresses.city was saved incorrectly (previously hard-coded to Istanbul)
// by setting it based on Zones.city for the selected zone_id.
// Usage: /repair_address_cities.php?run=1

header('Content-Type: text/plain; charset=utf-8');
require_once __DIR__ . '/db.php';

if (!isset($_GET['run']) || $_GET['run'] !== '1') {
    echo "This script repairs Customer_Addresses.city from Zones.city. Append ?run=1 to execute.\n";
    exit;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function hasTable(mysqli $conn, string $table): bool {
    $stmt = $conn->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1");
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $res = $stmt->get_result();
    $ok = ($res && $res->num_rows > 0);
    $stmt->close();
    return $ok;
}

function hasColumn(mysqli $conn, string $table, string $col): bool {
    $stmt = $conn->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    $stmt->bind_param('ss', $table, $col);
    $stmt->execute();
    $res = $stmt->get_result();
    $ok = ($res && $res->num_rows > 0);
    $stmt->close();
    return $ok;
}

if (!hasTable($conn, 'Customer_Addresses')) {
    echo "Customer_Addresses table not found.\n";
    exit;
}
if (!hasTable($conn, 'Zones')) {
    echo "Zones table not found.\n";
    exit;
}
if (!hasColumn($conn, 'Customer_Addresses', 'zone_id') || !hasColumn($conn, 'Customer_Addresses', 'city')) {
    echo "Customer_Addresses.zone_id or Customer_Addresses.city missing.\n";
    exit;
}
if (!hasColumn($conn, 'Zones', 'city')) {
    echo "Zones.city missing.\n";
    exit;
}

// How many are mismatched?
$sqlCount = "SELECT COUNT(*) AS cnt
             FROM Customer_Addresses ca
             JOIN Zones z ON ca.zone_id = z.zone_id
             WHERE ca.zone_id IS NOT NULL
               AND (ca.city IS NULL OR ca.city = '' OR ca.city <> z.city)";
$before = (int)($conn->query($sqlCount)->fetch_assoc()['cnt'] ?? 0);

echo "Mismatched address city rows: {$before}\n";

if ($before === 0) {
    echo "Nothing to repair.\n";
    exit;
}

$conn->begin_transaction();
try {
    $sqlUpdate = "UPDATE Customer_Addresses ca
                  JOIN Zones z ON ca.zone_id = z.zone_id
                  SET ca.city = z.city
                  WHERE ca.zone_id IS NOT NULL
                    AND (ca.city IS NULL OR ca.city = '' OR ca.city <> z.city)";
    $conn->query($sqlUpdate);
    $affected = (int)$conn->affected_rows;
    $conn->commit();

    $after = (int)($conn->query($sqlCount)->fetch_assoc()['cnt'] ?? 0);

    echo "Updated rows: {$affected}\n";
    echo "Remaining mismatched rows: {$after}\n";
    echo "DONE\n";
} catch (Throwable $e) {
    $conn->rollback();
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
