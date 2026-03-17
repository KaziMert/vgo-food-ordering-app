<?php

function vgo_table_has_column(mysqli $conn, string $tableName, string $columnName): bool {
    $sql = "SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('ss', $tableName, $columnName);
    $stmt->execute();
    $res = $stmt->get_result();
    $has = ($res && $res->num_rows > 0);
    $stmt->close();
    return $has;
}

function vgo_seed_core_zones(mysqli $conn): array {
    $result = [
        'deactivated' => 0,
        'inserted' => 0,
    ];

    $badZones = ['Zone 1', 'Zone 2', 'Zone 3'];
    $cities = ['Istanbul', 'Ankara', 'İzmir'];

    $hasIsActive = vgo_table_has_column($conn, 'Zones', 'is_active');
    $hasDeliveryFee = vgo_table_has_column($conn, 'Zones', 'delivery_fee');

    $zonesToAdd = [
        // Ankara
        ['Ankara', 'Çankaya', 15.00],
        ['Ankara', 'Keçiören', 15.00],
        ['Ankara', 'Yenimahalle', 15.00],
        ['Ankara', 'Mamak', 15.00],
        ['Ankara', 'Etimesgut', 18.00],
        ['Ankara', 'Sincan', 18.00],
        ['Ankara', 'Altındağ', 15.00],
        ['Ankara', 'Pursaklar', 20.00],
        ['Ankara', 'Gölbaşı', 22.00],

        // Istanbul
        ['Istanbul', 'Kadıköy', 15.00],
        ['Istanbul', 'Üsküdar', 15.00],
        ['Istanbul', 'Beşiktaş', 15.00],
        ['Istanbul', 'Şişli', 15.00],
        ['Istanbul', 'Beyoğlu', 15.00],
        ['Istanbul', 'Fatih', 15.00],
        ['Istanbul', 'Bakırköy', 15.00],
        ['Istanbul', 'Zeytinburnu', 15.00],
        ['Istanbul', 'Ataşehir', 18.00],
        ['Istanbul', 'Kartal', 18.00],
        ['Istanbul', 'Maltepe', 18.00],
        ['Istanbul', 'Pendik', 20.00],
        ['Istanbul', 'Başakşehir', 20.00],
        ['Istanbul', 'Küçükçekmece', 18.00],
        ['Istanbul', 'Bahçelievler', 15.00],
        ['Istanbul', 'Esenler', 18.00],
        ['Istanbul', 'Bağcılar', 18.00],
        ['Istanbul', 'Sarıyer', 18.00],
        ['Istanbul', 'Kağıthane', 15.00],
        ['Istanbul', 'Bayrampaşa', 15.00],
        ['Istanbul', 'Avcılar', 20.00],
        ['Istanbul', 'Ümraniye', 18.00],
        ['Istanbul', 'Beykoz', 20.00],

        // Izmir
        ['İzmir', 'Konak', 15.00],
        ['İzmir', 'Karşıyaka', 15.00],
        ['İzmir', 'Bornova', 15.00],
        ['İzmir', 'Buca', 15.00],
        ['İzmir', 'Çiğli', 18.00],
        ['İzmir', 'Gaziemir', 15.00],
        ['İzmir', 'Balçova', 15.00],
        ['İzmir', 'Bayraklı', 15.00],
        ['İzmir', 'Karabağlar', 15.00],
    ];

    $stmtExists = $conn->prepare('SELECT 1 FROM Zones WHERE city = ? AND zone_name = ? LIMIT 1');

    if ($hasDeliveryFee && $hasIsActive) {
        $stmtInsert = $conn->prepare('INSERT INTO Zones (city, zone_name, delivery_fee, is_active) VALUES (?, ?, ?, 1)');
    } elseif ($hasIsActive) {
        $stmtInsert = $conn->prepare('INSERT INTO Zones (city, zone_name, is_active) VALUES (?, ?, 1)');
    } else {
        $stmtInsert = $conn->prepare('INSERT INTO Zones (city, zone_name) VALUES (?, ?)');
    }

    $insertedByCity = [];

    foreach ($zonesToAdd as $z) {
        $city = $z[0];
        $zoneName = $z[1];
        $fee = $z[2];

        try {
            $stmtExists->bind_param('ss', $city, $zoneName);
            $stmtExists->execute();
            $stmtExists->store_result();
            if ($stmtExists->num_rows > 0) {
                continue;
            }

            if ($hasDeliveryFee && $hasIsActive) {
                $stmtInsert->bind_param('ssd', $city, $zoneName, $fee);
            } elseif ($hasIsActive) {
                $stmtInsert->bind_param('ss', $city, $zoneName);
            } else {
                $stmtInsert->bind_param('ss', $city, $zoneName);
            }

            $stmtInsert->execute();
            $affected = (int)$stmtInsert->affected_rows;
            $result['inserted'] += $affected;
            if ($affected > 0) {
                $insertedByCity[$city] = ($insertedByCity[$city] ?? 0) + $affected;
            }
        } catch (mysqli_sql_exception $e) {
            // Ignore duplicates or transient DB issues.
            continue;
        }
    }

    $stmtExists->close();
    $stmtInsert->close();

    // FK safety: never DELETE placeholder zones. Only deactivate them if we have at least one real zone active for that city.
    if ($hasIsActive) {
        try {
            $stmtDeactivate = $conn->prepare('UPDATE Zones SET is_active = 0 WHERE city = ? AND zone_name = ? AND is_active = 1');
            foreach ($cities as $city) {
                // If we inserted for this city (or the city already has some real zones), we can safely hide placeholders from UI.
                $hasReal = false;
                $stmtHasReal = $conn->prepare("SELECT 1 FROM Zones WHERE city = ? AND zone_name NOT IN ('Zone 1','Zone 2','Zone 3') AND is_active = 1 LIMIT 1");
                $stmtHasReal->bind_param('s', $city);
                $stmtHasReal->execute();
                $resReal = $stmtHasReal->get_result();
                $hasReal = ($resReal && $resReal->num_rows > 0);
                $stmtHasReal->close();

                if (!$hasReal) {
                    continue;
                }

                foreach ($badZones as $bad) {
                    $stmtDeactivate->bind_param('ss', $city, $bad);
                    $stmtDeactivate->execute();
                    $result['deactivated'] += (int)$stmtDeactivate->affected_rows;
                }
            }
            $stmtDeactivate->close();
        } catch (mysqli_sql_exception $e) {
            // Ignore
        }
    }

    return $result;
}

function vgo_zones_look_broken(mysqli $conn): bool {
    // Fast check: placeholders exist?
    $placeholders = $conn->query("SELECT 1 FROM Zones WHERE zone_name IN ('Zone 1','Zone 2','Zone 3') LIMIT 1");
    if ($placeholders && $placeholders->num_rows > 0) {
        return true;
    }

    // Count sanity checks
    $counts = [
        'Ankara' => 5,
        'Istanbul' => 10,
        'İzmir' => 5,
    ];

    $stmt = $conn->prepare('SELECT COUNT(*) AS cnt FROM Zones WHERE city = ? AND is_active = 1');
    foreach ($counts as $city => $min) {
        $stmt->bind_param('s', $city);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $cnt = $row ? (int)$row['cnt'] : 0;
        if ($cnt < $min) {
            $stmt->close();
            return true;
        }
    }
    $stmt->close();

    return false;
}
