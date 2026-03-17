<?php
// Test müşteri hesabı oluştur
require 'db.php';

$email = 'test_customer_' . time() . '@example.com';
$password = 'password123';
$phone = '5551234567';
$fullname = 'Test Müşteri';

// User kaydı
$hashed_pwd = password_hash($password, PASSWORD_DEFAULT);
$stmt = $conn->prepare("INSERT INTO Users (role_id, full_name, email, password_hash, phone, created_at) VALUES (4, ?, ?, ?, ?, NOW())");
$stmt->bind_param("ssss", $fullname, $email, $hashed_pwd, $phone);
$stmt->execute();
$user_id = $stmt->insert_id;
$stmt->close();

// Customer kaydı
$stmt = $conn->prepare("INSERT INTO Customers (user_id) VALUES (?)");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$stmt->close();

echo "Müşteri hesabı oluşturuldu:\n";
echo "E-posta: " . $email . "\n";
echo "Şifre: " . $password . "\n";
echo "Telefon: " . $phone . "\n";
?>
