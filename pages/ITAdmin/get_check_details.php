<?php
session_start();
require_once '../../config/database.php';

$db = (new Database())->getConnection();

if(isset($_GET['date'])) {
    $date = $_GET['date'];
    
    $stmt = $db->prepare("SELECT 
                          hc.*, 
                          hi.serial_number, 
                          hi.brand,
                          CONCAT(u.last_name, ', ', u.first_name, ' ', LEFT(u.middle_name, 1), '.') as user_name,
                          u.office as user_office
                          FROM headset_checks hc
                          JOIN headset_inventory hi ON hc.headset_id = hi.id
                          LEFT JOIN users u ON hc.user_id = u.id
                          WHERE hc.check_date = ?
                          ORDER BY u.office, u.last_name");
    $stmt->execute([$date]);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    header('Content-Type: application/json');
    echo json_encode($results);
}
?>