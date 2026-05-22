<?php
require_once __DIR__ . '/../sidebar_helpers.php';

$user_data = getSidebarUserData();
$sidebar_prefs = fetchSidebarPreferences($user_data['user_id']);

$current_page = basename($_SERVER['PHP_SELF']);
$base_path = calculateBasePath();
$logout_path = calculateLogoutPath();
$is_calendar = isset($_GET['calendar']) && $_GET['calendar'] == '1';

$dashboard_active = isPageActive($current_page, 'Dashboard.php');
$settings_active = isPageActive($current_page, 'settings.php');

$user_management_active = isAnyPageActive($current_page, ['Registration.php', 'team_management.php', 'admin_webmail.php']);
$registration_active = isPageActive($current_page, 'Registration.php');
$team_management_active = isPageActive($current_page, 'team_management.php');
$admin_webmail_active = isPageActive($current_page, 'admin_webmail.php');

$headset_active    = isAnyPageActive($current_page, ['headset_inventory.php', 'headset_brands.php']);
$laptop_active     = isAnyPageActive($current_page, ['laptop_inventory.php', 'laptop_brands.php']);
$pc_active         = isAnyPageActive($current_page, ['pc_inventory.php', 'pc_cpu_brands.php', 'pc_mobo_brands.php']);
$peripherals_active = isAnyPageActive($current_page, ['equipments.php', 'equipment_history.php']);
$attendance_active = isPageActive($current_page, 'attendance.php');

$equipment_dropdown_active = $headset_active || $laptop_active || $pc_active || $peripherals_active;

$announcements_active    = isPageActive($current_page, 'announcements.php');
$my_announcements_active = isPageActive($current_page, 'my_announcements.php');

if (!isset($db)) {
    require_once __DIR__ . '/../../config/database.php';
    $db = (new Database())->getConnection();
}

// Unread announcements count
$_unread_stmt = $db->prepare("
    SELECT COUNT(*) 
    FROM announcement_recipients ar 
    JOIN announcements a ON ar.announcement_id = a.id 
    WHERE ar.user_id = ? AND ar.is_read = 0 AND a.is_active = 1
");
$_unread_stmt->execute([$user_data['user_id']]);
$_unread_count = (int) $_unread_stmt->fetchColumn();

?>

<button id="sidebarToggle" class="hidden lg:block fixed top-6 left-6 z-50 bg-white p-3 rounded-lg border-2 border-gray-300 shadow-lg hover:bg-gray-50 transition-all duration-300">
    <i class="fas fa-bars text-xl text-gray-700"></i>
</button>

<div id="sidebar" class="fixed left-0 top-0 w-72 h-screen sidebar-bg border-r-2 sidebar-border overflow-y-auto z-50 transition-all duration-300 -translate-x-full lg:translate-x-0">
    
    <?php echo renderLogo($base_path); ?>
    
    <nav class="p-5 mt-5 pb-24">
        
        <!-- Dashboard -->
        <a href="Dashboard.php" class="flex items-center px-5 py-4 rounded-xl text-base font-medium transition-colors <?php echo getNavClass($dashboard_active); ?>">
            <i class="fas fa-chart-pie w-6 text-xl sidebar-icon"></i>
            <span class="ml-4 sidebar-text">Dashboard</span>
        </a>

        <!-- Announcements -->
        <a href="announcements.php" class="mt-2 flex items-center px-5 py-4 rounded-xl text-base font-medium transition-colors <?php echo getNavClass($announcements_active); ?>">
            <i class="fas fa-bullhorn w-6 text-xl sidebar-icon"></i>
            <span class="ml-4 sidebar-text">Announcements</span>
        </a>

        <!-- Attendance -->
        <a href="attendance.php" class="mt-2 flex items-center px-5 py-4 rounded-xl text-base font-medium transition-colors <?php echo getNavClass($attendance_active); ?>">
            <i class="fas fa-clock w-6 text-xl sidebar-icon"></i>
            <span class="ml-4 sidebar-text">Attendance</span>
        </a>
        
        <!-- Users Dropdown -->
        <div class="mt-2">
            <button type="button" onclick="toggleDropdown('userManagementDropdown')" class="w-full flex items-center justify-between px-5 py-4 rounded-xl text-base font-medium transition-colors <?php echo getNavClass($user_management_active); ?>">
                <div class="flex items-center">
                    <i class="fas fa-users-cog w-6 text-xl sidebar-icon"></i>
                    <span class="ml-4 sidebar-text">Users</span>
                </div>
                <i class="fas fa-chevron-down text-sm transition-transform duration-200 sidebar-text sidebar-icon" id="userManagementDropdownIcon"></i>
            </button>
            <div id="userManagementDropdown" class="<?php echo $user_management_active ? '' : 'hidden'; ?> ml-10 mt-2 space-y-1 dropdown-content">
                <a href="Registration.php" class="block px-5 py-2 rounded-lg text-sm font-medium <?php echo $registration_active ? 'sidebar-active' : 'sidebar-dropdown-inactive'; ?>">
                    <i class="fas fa-user-edit mr-2"></i>
                    <span class="sidebar-text">Manage Users</span>
                </a>
                <a href="team_management.php" class="block px-5 py-2 rounded-lg text-sm font-medium <?php echo $team_management_active ? 'sidebar-active' : 'sidebar-dropdown-inactive'; ?>">
                    <i class="fas fa-user-friends mr-2"></i>
                    <span class="sidebar-text">Manage Teams</span>
                </a>
                <a href="admin_webmail.php" class="block px-5 py-2 rounded-lg text-sm font-medium <?php echo $admin_webmail_active ? 'sidebar-active' : 'sidebar-dropdown-inactive'; ?>">
                    <i class="fas fa-user-friends mr-2"></i>
                    <span class="sidebar-text">Admin Webmail</span>
                </a>
            </div>
        </div>

        <!-- Equipment Dropdown -->
        <div class="mt-2">
            <button type="button" onclick="toggleDropdown('equipmentDropdown')" class="w-full flex items-center justify-between px-5 py-4 rounded-xl text-base font-medium transition-colors <?php echo getNavClass($equipment_dropdown_active); ?>">
                <div class="flex items-center">
                    <i class="fas fa-layer-group w-6 text-xl sidebar-icon"></i>
                    <span class="ml-4 sidebar-text">Equipment</span>
                </div>
                <i class="fas fa-chevron-down text-sm transition-transform duration-200 sidebar-text sidebar-icon" id="equipmentDropdownIcon"></i>
            </button>
            <div id="equipmentDropdown" class="<?php echo $equipment_dropdown_active ? '' : 'hidden'; ?> ml-10 mt-2 space-y-1 dropdown-content">
                <!-- Headset -->
                <a href="headset_inventory.php" class="block px-5 py-2 rounded-lg text-sm font-medium <?php echo $headset_active ? 'sidebar-active' : 'sidebar-dropdown-inactive'; ?>">
                    <i class="fas fa-headphones mr-2"></i>
                    <span class="sidebar-text">Headset</span>
                </a>
                <!-- Laptop -->
                <a href="laptop_inventory.php" class="block px-5 py-2 rounded-lg text-sm font-medium <?php echo $laptop_active ? 'sidebar-active' : 'sidebar-dropdown-inactive'; ?>">
                    <i class="fas fa-laptop mr-2"></i>
                    <span class="sidebar-text">Laptop</span>
                </a>
                <!-- PC -->
                <a href="pc_inventory.php" class="block px-5 py-2 rounded-lg text-sm font-medium <?php echo $pc_active ? 'sidebar-active' : 'sidebar-dropdown-inactive'; ?>">
                    <i class="fas fa-desktop mr-2"></i>
                    <span class="sidebar-text">PC</span>
                </a>
                <!-- Peripherals -->
                <a href="equipments.php" class="block px-5 py-2 rounded-lg text-sm font-medium <?php echo $peripherals_active ? 'sidebar-active' : 'sidebar-dropdown-inactive'; ?>">
                    <i class="fas fa-boxes mr-2"></i>
                    <span class="sidebar-text">Peripherals</span>
                </a>
            </div>
        </div>
        
        <!-- Divider -->
        <div class="sidebar-divider my-6"></div>

        <!-- Settings -->
        <a href="settings.php" class="flex items-center px-5 py-4 rounded-xl text-base font-medium transition-colors mt-2 <?php echo getNavClass($settings_active); ?>">
            <i class="fas fa-cog w-6 text-xl sidebar-icon"></i>
            <span class="ml-4 sidebar-text">Settings</span>
        </a>
        
        <!-- Logout -->
        <button type="button" onclick="openLogoutModal()" class="w-full flex items-center px-5 py-4 rounded-xl text-base font-medium sidebar-inactive transition-colors">
            <i class="fas fa-sign-out-alt w-6 text-xl sidebar-icon"></i>
            <span class="ml-4 sidebar-text">Logout</span>
        </button>
        
    </nav>
</div>

<!-- Sidebar Overlay (Mobile) -->
<div id="sidebarOverlay" class="fixed inset-0 bg-black/50 hidden z-40 lg:hidden"></div>

<!-- Swipe Indicator (Mobile) -->
<div id="swipeIndicator" class="lg:hidden fixed left-0 top-1/2 -translate-y-1/2 bg-white/90 backdrop-blur-sm p-3 rounded-r-xl border-2 border-l-0 border-gray-300 shadow-lg z-30 transition-opacity duration-300">
    <i class="fas fa-chevron-right text-xl text-gray-700 animate-pulse"></i>
</div>

<!-- Logout Modal -->
<?php echo renderLogoutModal($user_data, $logout_path); ?>

<!-- Sidebar Styles -->
<?php echo renderSidebarCSS($sidebar_prefs); ?>

<!-- Sidebar JavaScript -->
<?php echo renderSidebarJS(); ?>