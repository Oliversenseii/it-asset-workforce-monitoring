<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

header('Content-Type: application/json');

$db = (new Database())->getConnection();
$date = $_GET['date'] ?? date('Y-m-d');

// Get all PC checks for this date with full details
$sql = "SELECT pc.*, 
        pi.pc_number, pi.pc_cpu, pi.pc_ram, pi.pc_mobo,
        CONCAT(u.last_name, ', ', u.first_name, ' ', LEFT(u.middle_name, 1), '.') as user_name,
        u.office as user_office
        FROM pc_checks pc
        JOIN pc_inventory pi ON pc.pc_id = pi.id
        LEFT JOIN users u ON pc.user_id = u.id
        WHERE pc.check_date = ?
        ORDER BY u.office ASC, u.last_name ASC, pi.pc_number ASC";

$stmt = $db->prepare($sql);
$stmt->execute([$date]);
$check_details = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode($check_details);