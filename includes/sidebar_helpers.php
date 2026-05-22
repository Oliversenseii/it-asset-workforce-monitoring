<?php
function getSidebarUserData() {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    
    return [
        'role' => $_SESSION['user_role'] ?? '',
        'user_name' => $_SESSION['user_name'] ?? 'User',
        'user_id' => $_SESSION['user_id'] ?? 0,
        'first_name' => $_SESSION['user_first_name'] ?? '',
        'last_name' => $_SESSION['user_last_name'] ?? '',
        'email' => $_SESSION['user_email'] ?? '',
    ];
}

/**
 * Fetch user profile and sidebar preferences from database
 */
function fetchSidebarPreferences($user_id) {
    $defaults = [
        'profile_image' => null,
        'sidebar_bg_color' => '#ffffff',
        'sidebar_text_color' => '#374151',
        'sidebar_active_bg' => '#e8f5e9',
        'sidebar_active_text' => '#1e7b4b',
    ];
    
    if ($user_id <= 0) {
        return $defaults;
    }
    
    try {
        require_once __DIR__ . '/../config/database.php';
        $db = (new Database())->getConnection();
        $stmt = $db->prepare("
            SELECT profile_image, first_name, last_name, email, 
                   sidebar_bg_color, sidebar_text_color, 
                   sidebar_active_bg, sidebar_active_text 
            FROM users 
            WHERE id = ?
        ");
        $stmt->execute([$user_id]);
        $user_data = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($user_data) {
            $_SESSION['user_first_name'] = $user_data['first_name'] ?? '';
            $_SESSION['user_last_name'] = $user_data['last_name'] ?? '';
            $_SESSION['user_email'] = $user_data['email'] ?? '';
            
            $_SESSION['sidebar_bg_color'] = $user_data['sidebar_bg_color'] ?? $defaults['sidebar_bg_color'];
            $_SESSION['sidebar_text_color'] = $user_data['sidebar_text_color'] ?? $defaults['sidebar_text_color'];
            $_SESSION['sidebar_active_bg'] = $user_data['sidebar_active_bg'] ?? $defaults['sidebar_active_bg'];
            $_SESSION['sidebar_active_text'] = $user_data['sidebar_active_text'] ?? $defaults['sidebar_active_text'];
            
            return [
                'profile_image' => $user_data['profile_image'] ?? null,
                'sidebar_bg_color' => $_SESSION['sidebar_bg_color'],
                'sidebar_text_color' => $_SESSION['sidebar_text_color'],
                'sidebar_active_bg' => $_SESSION['sidebar_active_bg'],
                'sidebar_active_text' => $_SESSION['sidebar_active_text'],
            ];
        }
    } catch(Exception $e) {
        error_log("Sidebar preferences fetch failed: " . $e->getMessage());
    }
    
    return $defaults;
}

/**
 * Calculate base path for assets
 */
function calculateBasePath() {
    $is_in_pages = strpos($_SERVER['PHP_SELF'], '/pages/') !== false;
    return $is_in_pages ? '../../' : '../';
}

/**
 * Calculate logout path
 */
function calculateLogoutPath() {
    $is_in_pages = strpos($_SERVER['PHP_SELF'], '/pages/') !== false;
    return $is_in_pages ? '../../logout.php' : '../logout.php';
}

/**
 * Generate logo HTML
 */
function renderLogo($base_path) {
    return '<div class="px-8 py-7 sidebar-border-bottom">
        <div class="flex items-center justify-center w-full">
            <img src="' . $base_path . 'assets/uploads/img/archers-logo.png" 
                 alt="Archers CS" 
                 class="w-48 h-auto object-contain" 
                 onerror="this.src=\'' . $base_path . 'assets/uploads/img/archers-logo.png\';">
        </div>
    </div>';
}

/**
 * Check if current page is active
 */
function isPageActive($current_page, $page_name) {
    return $current_page === $page_name;
}

/**
 * Check if any page in array is active
 */
function isAnyPageActive($current_page, $pages) {
    return in_array($current_page, $pages);
}

/**
 * Get active/inactive CSS class
 */
function getNavClass($is_active) {
    return $is_active ? 'sidebar-active' : 'sidebar-inactive';
}

/**
 * Render logout modal — readable text sizes only
 */
function renderLogoutModal($user_data, $logout_path) {
    $user_name = htmlspecialchars($user_data['user_name']);
    $user_email = htmlspecialchars($user_data['email']);
    $user_role = htmlspecialchars($user_data['role']);
    $first_letter = strtoupper(substr($user_data['user_name'], 0, 1));
    
    return '
<div id="logoutModal" class="hidden fixed inset-0 z-[9999] flex items-center justify-center p-4">
    <!-- Backdrop -->
    <div onclick="closeLogoutModal()" class="absolute inset-0 bg-black/60 backdrop-blur-sm"></div>

    <!-- Modal Card -->
    <div id="logoutModalCard" class="relative bg-white rounded-2xl shadow-2xl w-full max-w-md mx-auto border-2 border-slate-100 overflow-hidden scale-95 opacity-0 transition-all duration-200">
        
        <!-- Top accent bar -->
        <div class="h-1.5 bg-gradient-to-r from-red-400 via-red-500 to-red-400"></div>

        <!-- Header -->
        <div class="px-8 pt-8 pb-4 text-center">
            <div class="w-20 h-20 bg-red-50 border-4 border-red-200 rounded-full flex items-center justify-center mx-auto mb-5">
                <i class="fas fa-sign-out-alt text-3xl text-red-500"></i>
            </div>
            <h3 class="text-2xl font-extrabold text-gray-900 mb-2">Confirm Logout</h3>
            <p class="text-base text-gray-500 leading-relaxed">
                Are you sure you want to log out?<br>
                <span class="text-lg font-semibold text-gray-700">' . $user_name . '</span> will be signed out.
            </p>
        </div>

        <!-- User Info Card -->
        <div class="px-8 pb-4">
            <div class="flex items-center gap-3 bg-gray-50 border border-gray-200 rounded-xl px-4 py-3">
                <div class="w-10 h-10 rounded-full bg-gradient-to-br from-green-600 to-green-700 flex items-center justify-center text-white text-base font-bold flex-shrink-0">
                    ' . $first_letter . '
                </div>
                <div class="min-w-0 flex-1">
                    <p class="text-base font-bold text-gray-900 truncate">' . $user_name . '</p>
                    <p class="text-m text-gray-400 truncate">' . $user_email . '</p>
                </div>
                <span class="bg-green-100 text-green-700 border border-green-200 rounded-full px-3 py-1 text-m font-bold flex-shrink-0">
                    ' . $user_role . '
                </span>
            </div>
        </div>

        <!-- Action Buttons -->
        <div class="px-8 pb-8 flex gap-3">
            <button onclick="closeLogoutModal()" type="button"
                    class="flex-1 py-3 bg-white text-gray-700 text-base font-bold rounded-xl border-2 border-gray-200 hover:bg-gray-50 transition-colors duration-150 cursor-pointer">
                <i class="fas fa-times mr-2 text-gray-400"></i> Cancel
            </button>
            <a href="' . $logout_path . '"
               class="flex-1 py-3 bg-red-500 hover:bg-red-600 text-white text-base font-bold rounded-xl border-2 border-red-600 text-center flex items-center justify-center gap-2 shadow-lg shadow-red-200 transition-colors duration-150">
                <i class="fas fa-sign-out-alt"></i> Yes, Logout
            </a>
        </div>
    </div>
</div>';
}

/**
 * Render sidebar CSS with dynamic colors
 */
function renderSidebarCSS($colors) {
    return '
<style>
:root {
    --sidebar-bg: ' . $colors['sidebar_bg_color'] . ';
    --sidebar-text: ' . $colors['sidebar_text_color'] . ';
    --sidebar-active-bg: ' . $colors['sidebar_active_bg'] . ';
    --sidebar-active-text: ' . $colors['sidebar_active_text'] . ';
}

.sidebar-bg { background-color: var(--sidebar-bg); }
.sidebar-border { border-color: color-mix(in srgb, var(--sidebar-text) 20%, transparent); }
.sidebar-border-bottom { border-bottom: 2px solid color-mix(in srgb, var(--sidebar-text) 20%, transparent); }
.sidebar-divider { border-top: 2px solid color-mix(in srgb, var(--sidebar-text) 20%, transparent); }

.sidebar-active {
    background-color: var(--sidebar-active-bg);
    color: var(--sidebar-active-text);
}
.sidebar-active .sidebar-icon { color: var(--sidebar-active-text); }
.sidebar-inactive { color: var(--sidebar-text); }
.sidebar-inactive:hover { background-color: color-mix(in srgb, var(--sidebar-text) 10%, transparent); }
.sidebar-inactive .sidebar-icon { color: color-mix(in srgb, var(--sidebar-text) 70%, transparent); }
.sidebar-dropdown-inactive { color: color-mix(in srgb, var(--sidebar-text) 80%, transparent); }
.sidebar-dropdown-inactive:hover { background-color: color-mix(in srgb, var(--sidebar-text) 10%, transparent); }

#sidebar {
    transition: width 0.3s ease, transform 0.3s ease;
    max-height: 100vh;
    overflow-y: auto;
}
#sidebar::-webkit-scrollbar { width: 6px; }
#sidebar::-webkit-scrollbar-track { background: color-mix(in srgb, var(--sidebar-text) 5%, transparent); }
#sidebar::-webkit-scrollbar-thumb { background: color-mix(in srgb, var(--sidebar-text) 30%, transparent); border-radius: 3px; }
#sidebar::-webkit-scrollbar-thumb:hover { background: color-mix(in srgb, var(--sidebar-text) 50%, transparent); }

#sidebar.collapsed { width: 80px; }
#sidebar.collapsed .sidebar-text,
#sidebar.collapsed .dropdown-content { display: none; }
#sidebar.collapsed img { width: 50px !important; }

body.sidebar-collapsed .main-content { margin-left: 80px; }

@media (min-width: 1024px) {
    body:not(.sidebar-collapsed) .main-content { margin-left: 288px; }
}

@media (max-width: 1023px) {
    #sidebar { height: 100vh; }
    #sidebar.collapsed { width: 288px; }
    #sidebar.collapsed .sidebar-text,
    #sidebar.collapsed .dropdown-content { display: block; }
    #sidebar:not(.-translate-x-full) ~ #swipeIndicator { opacity: 0; pointer-events: none; }
}

@keyframes pulse {
    0%, 100% { opacity: 1; }
    50% { opacity: 0.5; }
}
.animate-pulse { animation: pulse 2s cubic-bezier(0.4, 0, 0.6, 1) infinite; }
</style>';
}

/**
 * Render sidebar JavaScript
 */
function renderSidebarJS() {
    return '
<script>
const sidebar = document.getElementById("sidebar");
const overlay = document.getElementById("sidebarOverlay");
const sidebarToggle = document.getElementById("sidebarToggle");
const swipeIndicator = document.getElementById("swipeIndicator");

const sidebarState = localStorage.getItem("sidebarCollapsed");
if (sidebarState === "true" && window.innerWidth >= 1024) {
    sidebar.classList.add("collapsed");
    document.body.classList.add("sidebar-collapsed");
}

function openSidebar() {
    sidebar.classList.remove("-translate-x-full");
    overlay.classList.remove("hidden");
    if (swipeIndicator) swipeIndicator.style.opacity = "0";
}

function closeSidebar() {
    sidebar.classList.add("-translate-x-full");
    overlay.classList.add("hidden");
    if (swipeIndicator && window.innerWidth < 1024) {
        setTimeout(() => { swipeIndicator.style.opacity = "1"; }, 300);
    }
}

function toggleSidebarCollapse() {
    sidebar.classList.toggle("collapsed");
    document.body.classList.toggle("sidebar-collapsed");
    const isCollapsed = sidebar.classList.contains("collapsed");
    localStorage.setItem("sidebarCollapsed", isCollapsed);
    if (isCollapsed) {
        document.querySelectorAll("[id$=\'Dropdown\']").forEach(d => d.classList.add("hidden"));
        document.querySelectorAll("[id$=\'DropdownIcon\']").forEach(i => i.style.transform = "rotate(0deg)");
    }
}

function toggleDropdown(dropdownId) {
    const dropdown = document.getElementById(dropdownId);
    const icon = document.getElementById(dropdownId + "Icon");
    if (sidebar.classList.contains("collapsed") && window.innerWidth >= 1024) return;
    if (dropdown.classList.contains("hidden")) {
        dropdown.classList.remove("hidden");
        icon.style.transform = "rotate(180deg)";
    } else {
        dropdown.classList.add("hidden");
        icon.style.transform = "rotate(0deg)";
    }
}

function openLogoutModal() {
    const modal = document.getElementById("logoutModal");
    const card = document.getElementById("logoutModalCard");
    modal.classList.remove("hidden");
    modal.classList.add("flex");
    document.body.style.overflow = "hidden";
    requestAnimationFrame(() => {
        requestAnimationFrame(() => {
            card.style.transform = "scale(1)";
            card.style.opacity = "1";
        });
    });
}

function closeLogoutModal() {
    const modal = document.getElementById("logoutModal");
    const card = document.getElementById("logoutModalCard");
    card.style.transform = "scale(0.95)";
    card.style.opacity = "0";
    setTimeout(() => {
        modal.classList.add("hidden");
        modal.classList.remove("flex");
        document.body.style.overflow = "";
    }, 200);
}

document.addEventListener("keydown", function(e) {
    if (e.key === "Escape") closeLogoutModal();
});

let touchStartX = 0, touchEndX = 0, touchStartY = 0, touchEndY = 0;
const swipeThreshold = 50;
const verticalThreshold = 100;

if (window.innerWidth < 1024) {
    document.addEventListener("touchstart", function(e) {
        touchStartX = e.changedTouches[0].screenX;
        touchStartY = e.changedTouches[0].screenY;
    }, { passive: true });

    document.addEventListener("touchend", function(e) {
        touchEndX = e.changedTouches[0].screenX;
        touchEndY = e.changedTouches[0].screenY;
        const h = touchEndX - touchStartX;
        const v = Math.abs(touchEndY - touchStartY);
        if (touchStartX < 50 && h > swipeThreshold && v < verticalThreshold) openSidebar();
        if (!sidebar.classList.contains("-translate-x-full") && h < -swipeThreshold && v < verticalThreshold) closeSidebar();
    }, { passive: true });
}

overlay?.addEventListener("click", closeSidebar);
sidebarToggle?.addEventListener("click", toggleSidebarCollapse);
swipeIndicator?.addEventListener("click", openSidebar);

window.addEventListener("resize", function() {
    if (window.innerWidth < 1024) {
        sidebar.classList.remove("collapsed");
        document.body.classList.remove("sidebar-collapsed");
        if (sidebar.classList.contains("-translate-x-full")) swipeIndicator.style.opacity = "1";
    } else {
        if (localStorage.getItem("sidebarCollapsed") === "true") {
            sidebar.classList.add("collapsed");
            document.body.classList.add("sidebar-collapsed");
        }
        if (swipeIndicator) swipeIndicator.style.display = "none";
    }
});
</script>';
}
?>