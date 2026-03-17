<?php
session_start();
include 'db.php';

if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 5) {
    header('Location: login.php');
    exit;
}
$user_id = $_SESSION['user_id'];

// merchant
$stmt = $conn->prepare("SELECT * FROM Merchants WHERE user_id = ? LIMIT 1");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$res = $stmt->get_result();
$merchant = $res->fetch_assoc();
$stmt->close();
if (!$merchant) { echo "Mağaza bulunamadı."; exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $store = trim($_POST['store_name']);
    $addr = trim($_POST['address']);
    $city = trim($_POST['city']);
    $open = $_POST['opening_time'];
    $close = $_POST['closing_time'];
    $stmt = $conn->prepare("UPDATE Merchants SET store_name = ?, address = ?, city = ?, opening_time = ?, closing_time = ? WHERE merchant_id = ?");
    $stmt->bind_param("sssssi", $store, $addr, $city, $open, $close, $merchant['merchant_id']);
    if ($stmt->execute()) { $msg = 'Güncellendi.'; }
    $stmt->close();
    // reload
    $stmt = $conn->prepare("SELECT * FROM Merchants WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $res = $stmt->get_result();
    $merchant = $res->fetch_assoc();
    $stmt->close();
}
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Mağaza Ayarları - <?php echo htmlspecialchars($merchant['store_name']); ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container mt-4">
    <a href="merchant_dashboard.php">&larr; Geri</a>
    <h4 class="mt-3">Mağaza Ayarları</h4>
    <?php if(isset($msg)): ?><div class="alert alert-success"><?php echo htmlspecialchars($msg); ?></div><?php endif; ?>

    <div class="card">
        <div class="card-body">
            <form method="POST">
                <div class="mb-3">
                    <label class="form-label">Mağaza Adı</label>
                    <input name="store_name" class="form-control" value="<?php echo htmlspecialchars($merchant['store_name']); ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Adres</label>
                    <input name="address" class="form-control" value="<?php echo htmlspecialchars($merchant['address']); ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Şehir</label>
                    <input name="city" class="form-control" value="<?php echo htmlspecialchars($merchant['city']); ?>">
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Açılış</label>
                        <input type="time" name="opening_time" class="form-control" value="<?php echo htmlspecialchars($merchant['opening_time']); ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Kapanış</label>
                        <input type="time" name="closing_time" class="form-control" value="<?php echo htmlspecialchars($merchant['closing_time']); ?>">
                    </div>
                </div>
                <button class="btn btn-primary">Kaydet</button>
                <a href="upload_logo.php" class="btn btn-secondary">Logo Yükle</a>
            </form>
        </div>
    </div>
</div>
</body>
</html>