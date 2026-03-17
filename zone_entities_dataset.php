<?php
require_once __DIR__ . '/db.php';

function hasTable(mysqli $conn, string $table): bool {
    $res = $conn->query("SHOW TABLES LIKE '" . $conn->real_escape_string($table) . "'");
    return $res && $res->num_rows > 0;
}
function hasColumn(mysqli $conn, string $table, string $column): bool {
    $res = $conn->query("SHOW COLUMNS FROM `" . $conn->real_escape_string($table) . "` LIKE '" . $conn->real_escape_string($column) . "'");
    return $res && $res->num_rows > 0;
}

$format = isset($_GET['format']) ? strtolower(trim($_GET['format'])) : 'html';
$cityFilter = isset($_GET['city']) ? trim($_GET['city']) : '';

if (!hasTable($conn, 'Zones')) {
    http_response_code(500);
    echo 'Zones table not found.';
    exit;
}

$zonesSql = 'SELECT zone_id, city, zone_name FROM Zones';
$params = [];
$types = '';
if ($cityFilter !== '') {
    $zonesSql .= ' WHERE city = ?';
    $types = 's';
    $params[] = $cityFilter;
}
$zonesSql .= ' ORDER BY city, zone_name';
$stmtZones = $conn->prepare($zonesSql);
if ($types !== '') {
    $stmtZones->bind_param($types, ...$params);
}
$stmtZones->execute();
$zonesRes = $stmtZones->get_result();
$zones = [];
while ($z = $zonesRes->fetch_assoc()) {
    $zones[] = $z;
}
$stmtZones->close();

$useCustomersZoneId = hasTable($conn, 'Customers') && hasColumn($conn, 'Customers', 'zone_id');
$useAddressesZoneId = hasTable($conn, 'Customer_Addresses') && hasColumn($conn, 'Customer_Addresses', 'zone_id');
$hasUsers = hasTable($conn, 'Users');
$hasMerchants = hasTable($conn, 'Merchants');
$merchantsHaveZone = $hasMerchants && hasColumn($conn, 'Merchants', 'zone_id');

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=zone_entities_dataset.csv');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['city', 'zone_name', 'merchant_id', 'merchant_store_name', 'customer_id', 'customer_full_name', 'customer_email']);
    foreach ($zones as $zone) {
        $zoneId = (int)$zone['zone_id'];
        $city = $zone['city'];
        $zoneName = $zone['zone_name'];

        // Merchants
        $merchants = [];
        if ($merchantsHaveZone) {
            $stmtM = $conn->prepare('SELECT merchant_id, store_name FROM Merchants WHERE zone_id = ? ORDER BY store_name');
            $stmtM->bind_param('i', $zoneId);
            $stmtM->execute();
            $resM = $stmtM->get_result();
            while ($m = $resM->fetch_assoc()) {
                $merchants[] = $m;
            }
            $stmtM->close();
        }

        // Customers
        $customers = [];
        if ($useCustomersZoneId && $hasUsers) {
            $stmtC = $conn->prepare('SELECT c.customer_id, u.full_name, u.email FROM Customers c JOIN Users u ON c.user_id = u.user_id WHERE c.zone_id = ? ORDER BY c.customer_id');
            $stmtC->bind_param('i', $zoneId);
            $stmtC->execute();
            $resC = $stmtC->get_result();
            while ($c = $resC->fetch_assoc()) {
                $customers[] = $c;
            }
            $stmtC->close();
        } elseif ($useAddressesZoneId && $hasUsers) {
            $stmtAU = $conn->prepare('SELECT ca.user_id FROM Customer_Addresses ca WHERE ca.zone_id = ? GROUP BY ca.user_id');
            $stmtAU->bind_param('i', $zoneId);
            $stmtAU->execute();
            $resAU = $stmtAU->get_result();
            $userIds = [];
            while ($u = $resAU->fetch_assoc()) { $userIds[] = (int)$u['user_id']; }
            $stmtAU->close();
            foreach ($userIds as $uid) {
                $stmtU = $conn->prepare('SELECT user_id, full_name, email FROM Users WHERE user_id = ?');
                $stmtU->bind_param('i', $uid);
                $stmtU->execute();
                if ($ur = $stmtU->get_result()->fetch_assoc()) {
                    // Try to map to Customers.customer_id if exists
                    $cid = null;
                    if (hasTable($conn, 'Customers')) {
                        $stmtCID = $conn->prepare('SELECT customer_id FROM Customers WHERE user_id = ?');
                        $stmtCID->bind_param('i', $uid);
                        $stmtCID->execute();
                        $cidRes = $stmtCID->get_result();
                        if ($row = $cidRes->fetch_assoc()) { $cid = (int)$row['customer_id']; }
                        $stmtCID->close();
                    }
                    $customers[] = ['customer_id' => $cid, 'full_name' => $ur['full_name'], 'email' => $ur['email']];
                }
                $stmtU->close();
            }
        }

        // Emit CSV rows (cartesian of merchants/customers; if one is empty, emit with blanks)
        if (empty($merchants) && empty($customers)) {
            fputcsv($out, [$city, $zoneName, '', '', '', '', '']);
        } elseif (empty($merchants)) {
            foreach ($customers as $c) {
                fputcsv($out, [$city, $zoneName, '', '', $c['customer_id'], $c['full_name'], $c['email']]);
            }
        } elseif (empty($customers)) {
            foreach ($merchants as $m) {
                fputcsv($out, [$city, $zoneName, $m['merchant_id'], $m['store_name'], '', '', '']);
            }
        } else {
            // Pair by index to keep the CSV concise
            $max = max(count($merchants), count($customers));
            for ($i = 0; $i < $max; $i++) {
                $m = $merchants[$i] ?? ['merchant_id' => '', 'store_name' => ''];
                $c = $customers[$i] ?? ['customer_id' => '', 'full_name' => '', 'email' => ''];
                fputcsv($out, [$city, $zoneName, $m['merchant_id'], $m['store_name'], $c['customer_id'], $c['full_name'], $c['email']]);
            }
        }
    }
    fclose($out);
    exit;
}

// HTML output
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8" />
  <title>İlçe Bazlı Restoran & Müşteri Veriseti</title>
  <style>
    body { font-family: system-ui, Arial, sans-serif; margin: 24px; }
    h1 { font-size: 20px; }
    .controls { margin-bottom: 16px; }
    table { border-collapse: collapse; width: 100%; }
    th, td { border: 1px solid #ddd; padding: 8px; }
    th { background: #f5f5f5; text-align: left; }
    .zone { margin: 24px 0; }
    .zone h2 { font-size: 16px; margin: 0 0 8px; }
    .empty { color: #888; }
  </style>
</head>
<body>
  <h1>İlçe Bazlı Restoran & Müşteri Veriseti</h1>
  <div class="controls">
    <form method="get" action="">
      <label>Şehir: <input type="text" name="city" value="<?php echo htmlspecialchars($cityFilter, ENT_QUOTES); ?>" /></label>
      <button type="submit">Filtrele</button>
      <a href="?<?php echo $cityFilter !== '' ? ('city=' . urlencode($cityFilter) . '&') : ''; ?>format=csv">CSV indir</a>
    </form>
  </div>
  <?php if (empty($zones)) { ?>
    <p class="empty">Bölge bulunamadı.</p>
  <?php } else { ?>
    <?php foreach ($zones as $zone) { 
        $zoneId = (int)$zone['zone_id'];
        $city = $zone['city'];
        $zoneName = $zone['zone_name'];

        // Merchants
        $merchants = [];
        if ($merchantsHaveZone) {
            $stmtM = $conn->prepare('SELECT merchant_id, store_name FROM Merchants WHERE zone_id = ? ORDER BY store_name');
            $stmtM->bind_param('i', $zoneId);
            $stmtM->execute();
            $resM = $stmtM->get_result();
            while ($m = $resM->fetch_assoc()) { $merchants[] = $m; }
            $stmtM->close();
        }
        // Customers
        $customers = [];
        if ($useCustomersZoneId && $hasUsers) {
            $stmtC = $conn->prepare('SELECT c.customer_id, u.full_name, u.email FROM Customers c JOIN Users u ON c.user_id = u.user_id WHERE c.zone_id = ? ORDER BY c.customer_id');
            $stmtC->bind_param('i', $zoneId);
            $stmtC->execute();
            $resC = $stmtC->get_result();
            while ($c = $resC->fetch_assoc()) { $customers[] = $c; }
            $stmtC->close();
        } elseif ($useAddressesZoneId && $hasUsers) {
            $stmtAU = $conn->prepare('SELECT ca.user_id FROM Customer_Addresses ca WHERE ca.zone_id = ? GROUP BY ca.user_id');
            $stmtAU->bind_param('i', $zoneId);
            $stmtAU->execute();
            $resAU = $stmtAU->get_result();
            $userIds = [];
            while ($u = $resAU->fetch_assoc()) { $userIds[] = (int)$u['user_id']; }
            $stmtAU->close();
            foreach ($userIds as $uid) {
                $stmtU = $conn->prepare('SELECT user_id, full_name, email FROM Users WHERE user_id = ?');
                $stmtU->bind_param('i', $uid);
                $stmtU->execute();
                if ($ur = $stmtU->get_result()->fetch_assoc()) {
                    $cid = null;
                    if (hasTable($conn, 'Customers')) {
                        $stmtCID = $conn->prepare('SELECT customer_id FROM Customers WHERE user_id = ?');
                        $stmtCID->bind_param('i', $uid);
                        $stmtCID->execute();
                        $cidRes = $stmtCID->get_result();
                        if ($row = $cidRes->fetch_assoc()) { $cid = (int)$row['customer_id']; }
                        $stmtCID->close();
                    }
                    $customers[] = ['customer_id' => $cid, 'full_name' => $ur['full_name'], 'email' => $ur['email']];
                }
                $stmtU->close();
            }
        }
    ?>
      <div class="zone">
        <h2><?php echo htmlspecialchars($city . ' — ' . $zoneName, ENT_QUOTES); ?></h2>
        <table>
          <thead>
            <tr>
              <th>Restoran ID</th>
              <th>Restoran Adı</th>
              <th>Müşteri ID</th>
              <th>Müşteri Adı</th>
              <th>Müşteri Email</th>
            </tr>
          </thead>
          <tbody>
          <?php if (empty($merchants) && empty($customers)) { ?>
            <tr><td colspan="5" class="empty">Bu ilçe için kayıtlı restoran ve müşteri bulunamadı.</td></tr>
          <?php } else {
              $max = max(count($merchants), count($customers));
              for ($i = 0; $i < $max; $i++) {
                  $m = $merchants[$i] ?? ['merchant_id' => '', 'store_name' => ''];
                  $c = $customers[$i] ?? ['customer_id' => '', 'full_name' => '', 'email' => ''];
          ?>
            <tr>
              <td><?php echo htmlspecialchars((string)$m['merchant_id'], ENT_QUOTES); ?></td>
              <td><?php echo htmlspecialchars($m['store_name'], ENT_QUOTES); ?></td>
              <td><?php echo htmlspecialchars((string)$c['customer_id'], ENT_QUOTES); ?></td>
              <td><?php echo htmlspecialchars($c['full_name'], ENT_QUOTES); ?></td>
              <td><?php echo htmlspecialchars($c['email'], ENT_QUOTES); ?></td>
            </tr>
          <?php } } ?>
          </tbody>
        </table>
      </div>
    <?php } ?>
  <?php } ?>
</body>
</html>
