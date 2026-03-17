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

if (!isset($_GET['run']) || $_GET['run'] !== '1') {
    echo "TR şehir+ilçe zone seed. Çalıştırmak için ?run=1 ekleyin.\n";
    echo "Opsiyonel: ?mode=metro (büyükşehirlerde daha fazla ilçe)\n";
    exit;
}
$mode = isset($_GET['mode']) ? strtolower(trim($_GET['mode'])) : 'basic';

if (!hasTable($conn, 'Zones')) { echo "Zones tablosu yok.\n"; exit; }
$hasActive = hasColumn($conn, 'Zones', 'is_active');
$hasFee = hasColumn($conn, 'Zones', 'delivery_fee');

// Şehir -> ilçeler listesi (kısa, pratik). Büyükşehirlerde gerçek ilçe isimleri.
$metro = [
    'İstanbul' => ['Kadıköy','Üsküdar','Beşiktaş','Bakırköy','Maltepe','Sancaktepe'],
    'Ankara' => ['Çankaya','Keçiören','Yenimahalle','Mamak','Sincan'],
    'İzmir' => ['Konak','Karşıyaka','Bornova','Balçova','Buca'],
    'Bursa' => ['Osmangazi','Nilüfer','Yıldırım'],
    'Antalya' => ['Muratpaşa','Kepez','Konyaaltı'],
    'Adana' => ['Seyhan','Çukurova','Yüreğir'],
    'Konya' => ['Selçuklu','Meram','Karatay'],
    'Gaziantep' => ['Şahinbey','Şehitkamil'],
    'Kayseri' => ['Melikgazi','Kocasinan','Talas'],
    'Mersin' => ['Yenişehir','Mezitli','Akdeniz','Toroslar'],
    'Eskişehir' => ['Odunpazarı','Tepebaşı'],
    'Diyarbakır' => ['Bağlar','Kayapınar','Sur'],
    'Samsun' => ['Atakum','İlkadım','Canik'],
    'Sakarya' => ['Adapazarı','Serdivan','Erenler'],
    'Denizli' => ['Pamukkale','Merkezefendi'],
];

// 81 il listesi (kısa isimli, kalan iller için temel ilçeler) — Merkez, Kuzey, Güney olarak çoğaltırız.
$allCities = [
    'Adana','Adıyaman','Afyonkarahisar','Ağrı','Amasya','Ankara','Antalya','Artvin','Aydın','Balıkesir','Bilecik','Bingöl','Bitlis','Bolu','Burdur','Bursa','Çanakkale','Çankırı','Çorum','Denizli','Diyarbakır','Edirne','Elazığ','Erzincan','Erzurum','Eskişehir','Gaziantep','Giresun','Gümüşhane','Hakkari','Hatay','Isparta','Mersin','İstanbul','İzmir','Kars','Kastamonu','Kayseri','Kırklareli','Kırşehir','Kocaeli','Konya','Kütahya','Malatya','Manisa','Kahramanmaraş','Mardin','Muğla','Muş','Nevşehir','Niğde','Ordu','Rize','Sakarya','Samsun','Siirt','Sinop','Sivas','Tekirdağ','Tokat','Trabzon','Tunceli','Şanlıurfa','Uşak','Van','Yozgat','Zonguldak','Aksaray','Bayburt','Karaman','Kırıkkale','Batman','Şırnak','Bartın','Ardahan','Iğdır','Yalova','Karabük','Kilis','Osmaniye','Düzce'
];

$inserted = 0; $skipped = 0; $activated = 0;

// Tam liste modu: database/tr_districts.php dosyasından resmi ilçeleri al.
$fullList = [];
if ($mode === 'full') {
    $dataPath = __DIR__ . '/database/tr_districts.php';
    if (file_exists($dataPath)) {
        try {
            $fullList = include $dataPath;
        } catch (Throwable $e) {
            // ignore and fallback
        }
    }
}

foreach ($allCities as $city) {
    // İlçeler seçimi
    $districts = [];
    if ($mode === 'full' && isset($fullList[$city]) && is_array($fullList[$city]) && count($fullList[$city]) > 0) {
        $districts = $fullList[$city];
    } elseif (isset($metro[$city])) {
        $districts = $metro[$city];
        if ($mode === 'metro') {
            // metro modunda listede olanları kullanıyoruz (zaten yeterli)
        }
    } else {
        // Basit model: Merkez + Kuzey + Güney
        $districts = ['Merkez','Kuzey','Güney'];
    }

    foreach ($districts as $d) {
        // Var mı?
        $stmt = $conn->prepare('SELECT zone_id, ' . ($hasActive ? 'is_active' : '1') . ' as ia FROM Zones WHERE city = ? AND zone_name = ? LIMIT 1');
        $stmt->bind_param('ss', $city, $d);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            // Deaktif ise aktif et
            if ($hasActive && (int)$row['ia'] === 0) {
                $conn->query('UPDATE Zones SET is_active = 1 WHERE zone_id = ' . (int)$row['zone_id']);
                $activated++;
            }
            $skipped++;
            $stmt->close();
            continue;
        }
        $stmt->close();

        // Insert
        $cols = ['city','zone_name'];
        $ph = '?,?';
        $types = 'ss';
        $params = [$city, $d];
        if ($hasFee) { $cols[] = 'delivery_fee'; $ph .= ',?'; $types .= 'd'; $params[] = 19.90; }
        if ($hasActive) { $cols[] = 'is_active'; $ph .= ',?'; $types .= 'i'; $params[] = 1; }

        $stmtI = $conn->prepare('INSERT INTO Zones (' . implode(',', $cols) . ') VALUES (' . $ph . ')');
        $stmtI->bind_param($types, ...$params);
        $stmtI->execute();
        $inserted += (int)$stmtI->affected_rows;
        $stmtI->close();
    }
}

echo "Bitti.\n";
echo "Eklenen zone: {$inserted}\n";
echo "Var olan/atlanan: {$skipped}\n";
if ($hasActive) { echo "Aktifleştirilen: {$activated}\n"; }
