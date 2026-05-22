<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/auth/authenticate.php';

$auth = new Auth();
if(!$auth->isLoggedIn()) {
    header("Location: login.php");
    exit();
}

$role = str_replace(' ', '', $_SESSION['user_role']);
$dashboard_path = "pages/{$role}/Dashboard.php";

if(file_exists($dashboard_path)) {
    header("Location: $dashboard_path");
} else {
    echo "Dashboard not found for role: " . $_SESSION['user_role'];
}
exit();
?>