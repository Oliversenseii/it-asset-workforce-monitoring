<?php
session_start();
require_once '../../config/database.php';

$db = (new Database())->getConnection();

if(isset($_GET['id'])) {
    $id = $_GET['id'];
    
    $stmt = $db->prepare("SELECT lh.*, 
                          DATE_FORMAT(lh.date, '%M %d, %Y') as formatted_date,
                          CONCAT(UPPER(u.last_name), ', ', UPPER(u.first_name), ' ', UPPER(LEFT(u.middle_name, 1)), '.') as user_name
                          FROM laptop_history lh
                          LEFT JOIN users u ON lh.user_id = u.id
                          WHERE lh.laptop_id = ?
                          ORDER BY lh.date DESC, lh.id DESC");
    $stmt->execute([$id]);
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach($results as &$row) {
        $row['date'] = $row['formatted_date'];
    }
    
    header('Content-Type: application/json');
    echo json_encode($results);
}
?>