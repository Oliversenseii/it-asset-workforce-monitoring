<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

header('Content-Type: application/json');

$db = (new Database())->getConnection();
$date = $_GET['date'] ?? date('Y-m-d');

// Get all PCs that haven't been checked on this date
$sql = "SELECT pi.*, 
        CONCAT(u.last_name, ', ', u.first_name, ' ', LEFT(u.middle_name, 1), '.') as user_name,
        u.office as user_office
        FROM pc_inventory pi
        LEFT JOIN users u ON pi.user_id = u.id
        WHERE pi.id NOT IN (
            SELECT pc_id FROM pc_checks WHERE check_date = ?
        )
        ORDER BY u.office ASC, u.last_name ASC, pi.pc_number ASC";

$stmt = $db->prepare($sql);
$stmt->execute([$date]);
$unchecked_pcs = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode($unchecked_pcs);