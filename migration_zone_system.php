<?php
// Zone-based delivery system migration
// Run this once to add zone_id columns and implement zone restrictions

include 'db.php';

echo "=== Zone System Migration ===\n\n";

// 1. Add zone_id to Customers table
echo "1. Adding zone_id to Customers...\n";
$result = $conn->query("SHOW COLUMNS FROM Customers LIKE 'zone_id'");
if ($result->num_rows == 0) {
    $conn->query("ALTER TABLE Customers ADD COLUMN zone_id INT NULL");
    $conn->query("ALTER TABLE Customers ADD CONSTRAINT FK_Customers_Zones FOREIGN KEY (zone_id) REFERENCES Zones(zone_id)");
    echo "   Added zone_id column.\n";
} else {
    echo "   zone_id already exists.\n";
}
echo "\n";

// 2. Add zone_id to Merchants table
echo "2. Adding zone_id to Merchants...\n";
$result = $conn->query("SHOW COLUMNS FROM Merchants LIKE 'zone_id'");
if ($result->num_rows == 0) {
    $conn->query("ALTER TABLE Merchants ADD COLUMN zone_id INT NULL");
    $conn->query("ALTER TABLE Merchants ADD CONSTRAINT FK_Merchants_Zones FOREIGN KEY (zone_id) REFERENCES Zones(zone_id)");
    echo "   Added zone_id column.\n";
} else {
    echo "   zone_id already exists.\n";
}
echo "\n";

// 3. Create detailed zones for Istanbul (example: districts)
echo "3. Creating detailed zones for Istanbul districts...\n";
$istanbul_zones = [
    ['Kadıköy', 'Istanbul', 'Kadıköy ve çevre mahalleler'],
    ['Üsküdar', 'Istanbul', 'Üsküdar ve çevre mahalleler'],
    ['Beşiktaş', 'Istanbul', 'Beşiktaş ve çevre mahalleler'],
    ['Şişli', 'Istanbul', 'Şişli ve çevre mahalleler'],
    ['Beyoğlu', 'Istanbul', 'Beyoğlu ve çevre mahalleler'],
    ['Fatih', 'Istanbul', 'Fatih ve çevre mahalleler'],
    ['Bakırköy', 'Istanbul', 'Bakırköy ve çevre mahalleler'],
    ['Ataşehir', 'Istanbul', 'Ataşehir ve çevre mahalleler'],
    ['Kartal', 'Istanbul', 'Kartal ve çevre mahalleler'],
    ['Sancaktepe', 'Istanbul', 'Sancaktepe ve çevre mahalleler'],
    ['Pendik', 'Istanbul', 'Pendik ve çevre mahalleler'],
    ['Maltepe', 'Istanbul', 'Maltepe ve çevre mahalleler'],
    ['Çekmeköy', 'Istanbul', 'Çekmeköy ve çevre mahalleler'],
];

foreach ($istanbul_zones as $zone) {
    $stmt = $conn->prepare("INSERT IGNORE INTO Zones (zone_name, city, coverage_area, is_active) VALUES (?, ?, ?, 1)");
    $stmt->bind_param("sss", $zone[0], $zone[1], $zone[2]);
    $stmt->execute();
    $stmt->close();
}
echo "   Created " . count($istanbul_zones) . " Istanbul district zones.\n\n";

// 4. Update existing customers with random zones (for testing)
echo "4. Assigning zones to existing customers...\n";
$result = $conn->query("SELECT zone_id FROM Zones WHERE is_active = 1 LIMIT 20");
$zone_ids = [];
while ($row = $result->fetch_assoc()) {
    $zone_ids[] = $row['zone_id'];
}

if (count($zone_ids) > 0) {
    $conn->query("UPDATE Customers SET zone_id = " . $zone_ids[array_rand($zone_ids)] . " WHERE zone_id IS NULL");
    echo "   Assigned zones to customers.\n\n";
}

// 5. Update existing merchants with zones
echo "5. Assigning zones to existing merchants...\n";
if (count($zone_ids) > 0) {
    $conn->query("UPDATE Merchants SET zone_id = " . $zone_ids[array_rand($zone_ids)] . " WHERE zone_id IS NULL");
    echo "   Assigned zones to merchants.\n\n";
}

echo "=== Migration Complete ===\n";
echo "Next steps:\n";
echo "1. Update register.php to ask for zone selection\n";
echo "2. Update profile.php to allow zone changes\n";
echo "3. Filter dashboard merchants by customer zone\n";
echo "4. Validate orders against customer/merchant zone match\n";
echo "5. Filter courier deliveries by their current_zone_id\n";
