<?php
$servername = "localhost";
$username = "root";
$password = "mysql"; // AMPPS varsayılan şifresi genellikle 'mysql'dir.
$dbname = "VGO";     // SQL kodunda belirttiğin veritabanı adı.

// Bağlantı oluşturma
$conn = new mysqli($servername, $username, $password, $dbname);

// Bağlantı kontrolü
if ($conn->connect_error) {
    die("Bağlantı hatası: " . $conn->connect_error);
}

// Türkçe karakter desteği
$conn->set_charset("utf8mb4");
$conn->query("SET NAMES utf8mb4");
$conn->query("SET CHARACTER SET utf8mb4");
?>