<?php
/**
 * Virtual Assistant Sidebar
 * Limited access - Dashboard, My Announcements, and Settings
 */

require_once __DIR__ . '/../sidebar_helpers.php';

// Get user data and preferences
$user_data = getSidebarUserData();
$sidebar_prefs = fetchSidebarPreferences($user_data['user_id']);

// Calculate paths
$current_page = basename($_SERVER['PHP_SELF']);
$base_path = calculateBasePath();
$logout_path = calculateLogoutPath();

// Check active states
$dashboard_active = isPageActive($current_page, 'Dashboard.php');
$settings_active = isPageActive($current_page, 'settings.php');
$my_announcements_active = isPageActive($current_page, 'my_announcements.php');

// Get unread announcement count for bell badge
if (!isset($db)) {
    require_once __DIR__ . '/../../config/database.php';
    $db = (new Database())->getConnection();
}
$_unread_stmt = $db->prepare("
    SELECT COUNT(*) 
    FROM announcement_recipients ar 
    JOIN announcements a ON ar.announcement_id = a.id 
    WHERE ar.user_id = ? AND ar.is_read = 0 AND a.is_active = 1
");
$_unread_stmt->execute([$user_data['user_id']]);
$_unread_count = (int) $_unread_stmt->fetchColumn();

?>

<!-- Sidebar Toggle Button -->
<button id="sidebarToggle" class="hidden lg:block fixed top-6 left-6 z-50 bg-white p-3 rounded-lg border-2 border-gray-300 shadow-lg hover:bg-gray-50 transition-all duration-300">
    <i class="fas fa-bars text-xl text-gray-700"></i>
</button>

<!-- Main Sidebar -->
<div id="sidebar" class="fixed left-0 top-0 w-72 h-screen sidebar-bg border-r-2 sidebar-border overflow-y-auto z-50 transition-all duration-300 -translate-x-full lg:translate-x-0">
    
    <!-- Logo -->
    <?php echo renderLogo($base_path); ?>
    
    <nav class="p-5 mt-5 pb-24">
        
        <!-- Dashboard -->
        <a href="Dashboard.php" class="flex items-center px-5 py-4 rounded-xl text-base font-medium transition-colors <?php echo getNavClass($dashboard_active); ?>">
            <i class="fas fa-chart-pie w-6 text-xl sidebar-icon"></i>
            <span class="ml-4 sidebar-text">Dashboard</span>
        </a>
        
        <!-- My Announcements (with dynamic bell) -->
        <a href="my_announcements.php" class="flex items-center justify-between px-5 py-4 rounded-xl text-base font-medium transition-colors mt-2 <?php echo getNavClass($my_announcements_active); ?>">
            <div class="flex items-center gap-4">
                <!-- Bell icon with dynamic badge -->
                <div class="relative w-6 flex items-center justify-center">
                    <i id="sidebar-bell-icon" class="fas fa-bell text-xl sidebar-icon transition-colors duration-300 <?php echo $_unread_count > 0 ? 'text-red-500 sidebar-bell-active' : ''; ?>"></i>
                    <!-- Red badge: visible only when unread > 0 -->
                    <span id="sidebar-bell-badge"
                          class="absolute -top-2 -right-2 min-w-[18px] h-[18px] px-1 bg-red-500 text-white text-[10px] font-bold rounded-full flex items-center justify-center border border-white transition-all duration-300 <?php echo $_unread_count > 0 ? '' : 'hidden'; ?>">
                        <?php echo $_unread_count > 99 ? '99+' : $_unread_count; ?>
                    </span>
                </div>
                <span class="sidebar-text">Announcements</span>
            </div>
        </a>
        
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

<!-- Bell wiggle animation -->
<style>
@keyframes sidebar-bell-wiggle {
    0%, 100% { transform: rotate(0deg); }
    15%       { transform: rotate(-18deg); }
    30%       { transform: rotate(16deg); }
    45%       { transform: rotate(-12deg); }
    60%       { transform: rotate(10deg); }
    75%       { transform: rotate(-6deg); }
    90%       { transform: rotate(4deg); }
}

.sidebar-bell-active {
    animation: sidebar-bell-wiggle 2.4s ease-in-out infinite;
    transform-origin: top center;
}

#sidebar-bell-badge {
    animation: pulse-badge 2s ease-in-out infinite;
}

@keyframes pulse-badge {
    0%, 100% { transform: scale(1); }
    50%       { transform: scale(1.15); }
}
</style>

<!-- Dynamic bell polling via AJAX -->
<script>
(function () {
    const badge   = document.getElementById('sidebar-bell-badge');
    const bellIcon = document.getElementById('sidebar-bell-icon');

    if (!badge || !bellIcon) return;

    function updateBell(count) {
        if (count > 0) {
            // Show badge with count
            badge.textContent = count > 99 ? '99+' : count;
            badge.classList.remove('hidden');

            // Make bell red + wiggling
            bellIcon.classList.add('text-red-500', 'sidebar-bell-active');
            bellIcon.classList.remove('sidebar-icon-muted');
        } else {
            // Hide badge entirely
            badge.classList.add('hidden');

            // Bell back to neutral
            bellIcon.classList.remove('text-red-500', 'sidebar-bell-active');
        }
    }

    function pollUnreadCount() {
        fetch('<?php echo $base_path; ?>api/unread_count.php', {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(function (res) { return res.ok ? res.json() : null; })
        .then(function (data) {
            if (data && typeof data.unread_count === 'number') {
                updateBell(data.unread_count);
            }
        })
        .catch(function () { /* silent fail — keep last known state */ });
    }

    // Poll every 30 seconds
    setInterval(pollUnreadCount, 30000);

    // Also refresh bell whenever the page becomes visible again (tab switch)
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') pollUnreadCount();
    });
})();
</script>

<!-- Sidebar JavaScript -->
<?php echo renderSidebarJS(); ?>