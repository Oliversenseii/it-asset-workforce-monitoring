<?php
session_start();
require_once '../../config/database.php';

$db = (new Database())->getConnection();

if(isset($_GET['date'])) {
    $check_date = $_GET['date'];
    
    // Get headsets na wala pang check sa selected date
    $stmt = $db->prepare("SELECT hi.*, 
                          CONCAT(u.last_name, ', ', u.first_name, ' ', LEFT(u.middle_name, 1), '.') as user_name,
                          u.office as user_office
                          FROM headset_inventory hi 
                          LEFT JOIN users u ON hi.user_id = u.id 
                          WHERE hi.id NOT IN (
                              SELECT headset_id FROM headset_checks WHERE check_date = ?
                          )
                          ORDER BY u.office, u.last_name, hi.brand");
    $stmt->execute([$check_date]);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    header('Content-Type: application/json');
    echo json_encode($results);
}
?>