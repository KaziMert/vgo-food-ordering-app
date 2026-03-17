<?php
session_start();
require_once 'db.php';

// Allow merchants (role_id = 5) to upload their own logo
if (!isset($_SESSION['user_id']) || $_SESSION['role_id'] != 5) {
    echo "Yetkiniz yok. Restoran olarak giriş yapın.";
    exit;
}

$msg = '';
$merchant_id = $_SESSION['merchant_id'] ?? null;

if (!$merchant_id) {
    echo "Restoran bilgisi bulunamadı.";
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['logo'])) {
    $f = $_FILES['logo'];
    if ($f['error'] === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name'])) {
        // Detect mime type (getimagesize doesn't support SVG)
        $mime = '';
        $info = @getimagesize($f['tmp_name']);
        if (is_array($info) && !empty($info['mime'])) {
            $mime = $info['mime'];
        }
        if (!$mime && function_exists('finfo_open')) {
            $fi = @finfo_open(FILEINFO_MIME_TYPE);
            if ($fi) {
                $mime = (string) @finfo_file($fi, $f['tmp_name']);
                @finfo_close($fi);
            }
        }
        if (!$mime && !empty($f['type'])) {
            $mime = (string) $f['type'];
        }

        $origName = (string)($f['name'] ?? '');
        $origExt = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if ((!$mime || $mime === 'text/plain' || $mime === 'application/octet-stream') && $origExt === 'svg') {
            $mime = 'image/svg+xml';
        }
        $allowed = ['image/png','image/jpeg','image/svg+xml','image/webp'];
        
        if (!in_array($mime, $allowed)) {
            $msg = 'Geçersiz dosya tipi. PNG/JPEG/SVG/WEBP kabul ediliyor.';
        } elseif ($f['size'] > 2*1024*1024) {
            $msg = 'Dosya çok büyük (max 2 MB).';
        } else {
            // Create uploads/merchants directory if not exists
            $upload_dir = __DIR__ . '/uploads/merchants';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }
            
            // Choose extension (if GD converts later, we will override to .png)
            $ext = 'png';
            if ($mime === 'image/svg+xml') $ext = 'svg';
            elseif ($mime === 'image/jpeg') $ext = 'jpg';
            elseif ($mime === 'image/webp') $ext = 'webp';
            elseif ($mime === 'image/png') $ext = 'png';

            // Generate unique filename
            $filename = 'merchant_' . $merchant_id . '_' . time() . '.' . $ext;
            $dest = $upload_dir . '/' . $filename;
            $db_path = 'uploads/merchants/' . $filename;
            
            // Process and save image
            if ($mime === 'image/svg+xml') {
                if (move_uploaded_file($f['tmp_name'], $dest)) {
                    // Update database
                    $stmt = $conn->prepare("UPDATE Merchants SET logo_url = ? WHERE merchant_id = ?");
                    $stmt->bind_param("si", $db_path, $merchant_id);
                    if ($stmt->execute()) {
                        $msg = 'Logo başarıyla yüklendi.';
                    } else {
                        $msg = 'Veritabanı güncelleme hatası.';
                    }
                } else {
                    $msg = 'Dosya kaydetme hatası.';
                }
            } else {
                // Convert/resize using GD when available; otherwise store the original file
                $gdOk = function_exists('imagecreatetruecolor') && function_exists('imagepng') && function_exists('imagesx') && function_exists('imagesy');
                $loaderOk = (
                    ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) ||
                    ($mime === 'image/png' && function_exists('imagecreatefrompng')) ||
                    ($mime === 'image/webp' && function_exists('imagecreatefromwebp'))
                );

                if ($gdOk && $loaderOk) {
                    $srcImg = null;
                    if ($mime === 'image/jpeg') $srcImg = @imagecreatefromjpeg($f['tmp_name']);
                    elseif ($mime === 'image/webp') $srcImg = @imagecreatefromwebp($f['tmp_name']);
                    elseif ($mime === 'image/png') $srcImg = @imagecreatefrompng($f['tmp_name']);

                    if ($srcImg !== false && $srcImg !== null) {
                        // Override output to PNG when converting
                        $filename = 'merchant_' . $merchant_id . '_' . time() . '.png';
                        $dest = $upload_dir . '/' . $filename;
                        $db_path = 'uploads/merchants/' . $filename;

                        $w = imagesx($srcImg);
                        $h = imagesy($srcImg);
                        $maxw = 600;

                        if ($w > $maxw) {
                            $nw = $maxw;
                            $nh = (int)($h * $nw / $w);
                            $dstImg = imagecreatetruecolor($nw, $nh);
                            imagesavealpha($dstImg, true);
                            $trans_colour = imagecolorallocatealpha($dstImg, 0, 0, 0, 127);
                            imagefill($dstImg, 0, 0, $trans_colour);
                            imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $nw, $nh, $w, $h);
                            imagepng($dstImg, $dest);
                            imagedestroy($dstImg);
                        } else {
                            imagepng($srcImg, $dest);
                        }
                        imagedestroy($srcImg);

                        // Update database
                        $stmt = $conn->prepare("UPDATE Merchants SET logo_url = ? WHERE merchant_id = ?");
                        $stmt->bind_param("si", $db_path, $merchant_id);
                        if ($stmt->execute()) {
                            $msg = 'Logo başarıyla yüklendi (PNG olarak).';
                        } else {
                            $msg = 'Veritabanı güncelleme hatası.';
                        }
                    } else {
                        $msg = 'Görsel işleme hatası.';
                    }
                } else {
                    if (move_uploaded_file($f['tmp_name'], $dest)) {
                        $stmt = $conn->prepare("UPDATE Merchants SET logo_url = ? WHERE merchant_id = ?");
                        $stmt->bind_param("si", $db_path, $merchant_id);
                        if ($stmt->execute()) {
                            $msg = 'Logo başarıyla yüklendi.';
                        } else {
                            $msg = 'Veritabanı güncelleme hatası.';
                        }
                    } else {
                        $msg = 'Dosya kaydetme hatası.';
                    }
                }
            }
        }
    } else {
        $msg = 'Upload hatası: ' . $f['error'];
    }
}

// Get current logo
$stmt = $conn->prepare("SELECT logo_url FROM Merchants WHERE merchant_id = ?");
$stmt->bind_param("i", $merchant_id);
$stmt->execute();
$current_logo = $stmt->get_result()->fetch_assoc()['logo_url'] ?? null;
?>
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Logo Yükle - VGO</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<?php include 'header.php'; ?>
<div class="container mt-4">
    <h5>Restoran Logosu Yükle / Güncelle</h5>
    <?php if ($msg): ?><div class="alert alert-info"><?php echo htmlspecialchars($msg); ?></div><?php endif; ?>

    <?php if ($current_logo): ?>
    <div class="mb-3">
        <label class="form-label">Mevcut Logo:</label><br>
        <img src="<?php echo htmlspecialchars($current_logo); ?>" alt="Current Logo" class="img-thumbnail" style="max-height: 200px;">
    </div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" class="mb-3">
        <div class="mb-3">
            <label class="form-label">PNG/JPEG/SVG/WEBP dosyası seçin (max 2MB)</label>
            <input type="file" name="logo" accept="image/png,image/jpeg,image/svg+xml,image/webp" class="form-control" required>
        </div>
        <button class="btn btn-primary">Yükle</button>
    </form>

    <h6>Mevcut Logo Önizleme</h6>
    <div class="d-flex gap-3 align-items-center">
        <?php if (file_exists(__DIR__ . '/assets/logo.png')): ?>
            <div>
                <div><strong>assets/logo.png</strong></div>
                <img src="assets/logo.png" alt="Logo" style="height:44px;display:block;margin-bottom:6px;">
                <img src="assets/logo.png" alt="Logo" style="height:80px;display:block;margin-bottom:6px;">
                <img src="assets/logo.png" alt="Logo" style="height:160px;display:block;">
            </div>
        <?php endif; ?>
        <?php if (file_exists(__DIR__ . '/assets/logo.svg')): ?>
            <div>
                <div><strong>assets/logo.svg</strong></div>
                <img src="assets/logo.svg" alt="Logo SVG" style="height:44px;display:block;margin-bottom:6px;">
                <img src="assets/logo.svg" alt="Logo SVG" style="height:80px;display:block;margin-bottom:6px;">
                <img src="assets/logo.svg" alt="Logo SVG" style="height:160px;display:block;">
            </div>
        <?php endif; ?>
    </div>

    <hr>
    <a href="assets/logo.html" class="btn btn-outline-secondary">Logo önizleme sayfasını aç</a>
</div>
</body>
</html>