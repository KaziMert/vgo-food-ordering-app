<?php
// Diagnoses a specific zone and whether merchants are correctly linked.
// Usage examples:
// - /diagnose_zone.php?zone_id=123
// - /diagnose_zone.php?city=%C4%B0zmir&zone_name=Bal%C3%A7ova

header('Content-Type: text/plain; charset=utf-8');
require_once __DIR__ . '/db.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function hasColumn(mysqli $conn, string $table, string $col): bool {
    $stmt = $conn->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    $stmt->bind_param('ss', $table, $col);
    $stmt->execute();
    $res = $stmt->get_result();
    $ok = ($res && $res->num_rows > 0);
    $stmt->close();
    return $ok;
}

$zoneId = isset($_GET['zone_id']) ? (int)$_GET['zone_id'] : 0;
$city = isset($_GET['city']) ? trim((string)$_GET['city']) : '';
$zoneName = isset($_GET['zone_name']) ? trim((string)$_GET['zone_name']) : '';

if ($zoneId <= 0 && ($city === '' || $zoneName === '')) {
    echo "Provide zone_id OR (city + zone_name).\n";
    exit;
}

if (!hasColumn($conn, 'Zones', 'zone_id') || !hasColumn($conn, 'Zones', 'city') || !hasColumn($conn, 'Zones', 'zone_name')) {
    echo "Zones table schema missing expected columns.\n";
    exit;
}

if ($zoneId <= 0) {
    $stmt = $conn->prepare('SELECT zone_id FROM Zones WHERE city = ? AND zone_name = ? LIMIT 1');
    $stmt->bind_param('ss', $city, $zoneName);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        echo "Zone not found for city='{$city}' zone_name='{$zoneName}'.\n";
        exit;
    }
    $zoneId = (int)$row['zone_id'];
}

$stmt = $conn->prepare('SELECT zone_id, city, zone_name, ' . (hasColumn($conn, 'Zones', 'is_active') ? 'is_active' : '1 as is_active') . ' FROM Zones WHERE zone_id = ? LIMIT 1');
$stmt->bind_param('i', $zoneId);
$stmt->execute();
$z = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$z) {
    echo "Zone not found for zone_id={$zoneId}.\n";
    exit;
}

echo "Zone\n";
echo "- zone_id: {$z['zone_id']}\n";
echo "- city: {$z['city']}\n";
echo "- zone_name: {$z['zone_name']}\n";
echo "- is_active: {$z['is_active']}\n\n";

$merchantsHasZone = hasColumn($conn, 'Merchants', 'zone_id');
$merchantsHasCity = hasColumn($conn, 'Merchants', 'city');
$merchantsHasActive = hasColumn($conn, 'Merchants', 'is_active');

if (!$merchantsHasZone) {
    echo "Merchants.zone_id missing; cannot diagnose linkage.\n";
    exit;
}

$whereActive = $merchantsHasActive ? ' AND is_active = 1' : '';

$stmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM Merchants WHERE zone_id = ?' . $whereActive);
$stmt->bind_param('i', $zoneId);
$stmt->execute();
$mCnt = (int)$stmt->get_result()->fetch_assoc()['cnt'];
$stmt->close();

echo "Merchants linked by zone_id" . ($merchantsHasActive ? " (active only)" : "") . ": {$mCnt}\n";

if ($merchantsHasCity) {
    $zCity = (string)$z['city'];
    $stmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM Merchants WHERE zone_id = ? AND city = ?' . $whereActive);
    $stmt->bind_param('is', $zoneId, $zCity);
    $stmt->execute();
    $mCntCity = (int)$stmt->get_result()->fetch_assoc()['cnt'];
    $stmt->close();
    echo "Merchants with matching city column: {$mCntCity}\n";
}

echo "\nSamples\n";
$sql = 'SELECT merchant_id, store_name' . ($merchantsHasCity ? ', city' : '') . ($merchantsHasActive ? ', is_active' : '') . ' FROM Merchants WHERE zone_id = ? ORDER BY merchant_id DESC LIMIT 10';
$stmt = $conn->prepare($sql);
$stmt->bind_param('i', $zoneId);
$stmt->execute();
$res = $stmt->get_result();
$any = false;
while ($m = $res->fetch_assoc()) {
    $any = true;
    $line = "- #{$m['merchant_id']} {$m['store_name']}";
    if ($merchantsHasCity) $line .= " | city=" . ($m['city'] ?? '');
    if ($merchantsHasActive) $line .= " | is_active=" . ($m['is_active'] ?? '');
    echo $line . "\n";
}
$stmt->close();
if (!$any) {
    echo "- (no merchants)\n";
}

// Address sanity: do users have addresses pointing to this zone?
if (hasColumn($conn, 'Customer_Addresses', 'zone_id')) {
    $stmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM Customer_Addresses WHERE zone_id = ?');
    $stmt->bind_param('i', $zoneId);
    $stmt->execute();
    $aCnt = (int)$stmt->get_result()->fetch_assoc()['cnt'];
    $stmt->close();
    echo "\nAddresses in this zone: {$aCnt}\n";
}
