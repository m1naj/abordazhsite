<?php
require_once __DIR__ . '/../config.php';
header('Content-Type: application/json; charset=utf-8');
requireAdmin();

$pdo->query("TRUNCATE TABLE leads");
echo json_encode(array('ok' => true));
?>