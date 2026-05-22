<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Role-Based Access Control
$user_role = $_SESSION['user_role'] ?? '';

switch ($user_role) {
    case 'IT Admin':
        require_once __DIR__ . '/sidebars/sidebar_itadmin.php';
        break;
    
    case 'IT Support':
        require_once __DIR__ . '/sidebars/sidebar_itsupport.php';
        break;
    
    case 'Team Leader':
        require_once __DIR__ . '/sidebars/sidebar_tl.php';
        break;
    
    case 'Virtual Assistant':
        require_once __DIR__ . '/sidebars/sidebar_va.php';
        break;
    
    case 'Human Resources':
        require_once __DIR__ . '/sidebars/sidebar_hr.php';
        break;
    
    case 'Payroll':
        require_once __DIR__ . '/sidebars/sidebar_payroll.php';
        break;
    
    default:
        header('Location: ../../login.php');
        exit();
}
?>