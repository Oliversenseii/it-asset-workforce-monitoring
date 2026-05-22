<?php
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebar.php';
require_once $root_path . '/config/database.php';

$db = (new Database())->getConnection();

// Set timezone to Philippines
date_default_timezone_set('Asia/Manila');

// ========================================
// USER STATISTICS (excludes archived users)
// ========================================
$user_stats = $db->query("SELECT 
    COUNT(*) as total,
    SUM(CASE WHEN role = 'IT Admin' THEN 1 ELSE 0 END) as it_admins,
    SUM(CASE WHEN role = 'IT Support' THEN 1 ELSE 0 END) as it_support,
    SUM(CASE WHEN role = 'Team Leader' THEN 1 ELSE 0 END) as team_leaders,
    SUM(CASE WHEN role = 'Virtual Assistant' THEN 1 ELSE 0 END) as vas,
    SUM(CASE WHEN role = 'Human Resources' THEN 1 ELSE 0 END) as hr,
    SUM(CASE WHEN role = 'Payroll' THEN 1 ELSE 0 END) as payroll,
    SUM(CASE WHEN office = 'Camerino' THEN 1 ELSE 0 END) as camerino,
    SUM(CASE WHEN office = 'Guevarra' THEN 1 ELSE 0 END) as guevarra
    FROM users WHERE is_archived = 0")->fetch(PDO::FETCH_ASSOC);

// ========================================
// HEADSET STATISTICS
// ========================================
$headset_stats = $db->query("SELECT 
    COUNT(*) as total,
    SUM(CASE WHEN status = 'Used' THEN 1 ELSE 0 END) as used,
    SUM(CASE WHEN status = 'Not Used' THEN 1 ELSE 0 END) as not_used,
    SUM(CASE WHEN status = 'Free' THEN 1 ELSE 0 END) as free,
    SUM(CASE WHEN condition_status = 'New' THEN 1 ELSE 0 END) as new_cond,
    SUM(CASE WHEN condition_status = 'Old' THEN 1 ELSE 0 END) as old_cond,
    SUM(CASE WHEN user_id IS NULL THEN 1 ELSE 0 END) as unassigned
    FROM headset_inventory")->fetch(PDO::FETCH_ASSOC);

$headsets_cam_final = $db->query("SELECT COUNT(*) as count FROM headset_inventory hi LEFT JOIN users u ON hi.user_id = u.id WHERE u.office = 'Camerino' AND u.is_archived = 0")->fetch(PDO::FETCH_ASSOC)['count'];
$headsets_gue_final = $db->query("SELECT COUNT(*) as count FROM headset_inventory hi LEFT JOIN users u ON hi.user_id = u.id WHERE u.office = 'Guevarra' AND u.is_archived = 0")->fetch(PDO::FETCH_ASSOC)['count'];
$headset_total = $headset_stats['total'];

// ========================================
// LAPTOP STATISTICS
// ========================================
$laptop_stats = $db->query("SELECT 
    COUNT(*) as total,
    SUM(CASE WHEN status = 'Active' THEN 1 ELSE 0 END) as active,
    SUM(CASE WHEN status = 'Maintenance' THEN 1 ELSE 0 END) as maintenance,
    SUM(CASE WHEN status = 'Returned' THEN 1 ELSE 0 END) as returned,
    SUM(CASE WHEN status = 'Lost' THEN 1 ELSE 0 END) as lost,
    SUM(CASE WHEN notes = 'Hybrid' THEN 1 ELSE 0 END) as hybrid,
    SUM(CASE WHEN notes = 'WFH' THEN 1 ELSE 0 END) as wfh
    FROM laptop_inventory")->fetch(PDO::FETCH_ASSOC);

$laptops_cam_final = $db->query("SELECT COUNT(*) as count FROM laptop_inventory li LEFT JOIN users u ON li.user_id = u.id WHERE u.office = 'Camerino' AND u.is_archived = 0")->fetch(PDO::FETCH_ASSOC)['count'];
$laptops_gue_final = $db->query("SELECT COUNT(*) as count FROM laptop_inventory li LEFT JOIN users u ON li.user_id = u.id WHERE u.office = 'Guevarra' AND u.is_archived = 0")->fetch(PDO::FETCH_ASSOC)['count'];
$laptop_total = $laptop_stats['total'];

// ========================================
// PC STATISTICS
// ========================================
$pc_stats = $db->query("SELECT 
    COUNT(*) as total,
    SUM(CASE WHEN condition_status = 'Used' THEN 1 ELSE 0 END) as used,
    SUM(CASE WHEN condition_status = 'Available' THEN 1 ELSE 0 END) as available,
    SUM(CASE WHEN condition_status = 'Defective' THEN 1 ELSE 0 END) as defective,
    SUM(CASE WHEN user_id IS NULL THEN 1 ELSE 0 END) as unassigned
    FROM pc_inventory")->fetch(PDO::FETCH_ASSOC);

$pcs_cam_final = $db->query("SELECT COUNT(*) as count FROM pc_inventory pi LEFT JOIN users u ON pi.user_id = u.id WHERE u.office = 'Camerino' AND u.is_archived = 0")->fetch(PDO::FETCH_ASSOC)['count'];
$pcs_gue_final = $db->query("SELECT COUNT(*) as count FROM pc_inventory pi LEFT JOIN users u ON pi.user_id = u.id WHERE u.office = 'Guevarra' AND u.is_archived = 0")->fetch(PDO::FETCH_ASSOC)['count'];
$pc_total = $pc_stats['total'];

$pc_cpus = $db->query("SELECT pc_cpu, COUNT(*) as count 
    FROM pc_inventory 
    GROUP BY pc_cpu 
    ORDER BY count DESC 
    LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);

// ========================================
// EQUIPMENT STATISTICS
// ========================================
$equipment_cam = $db->query("SELECT COALESCE(SUM(quantity), 0) as total FROM equipment_inventory WHERE office = 'Camerino'")->fetch(PDO::FETCH_ASSOC)['total'];
$equipment_gue = $db->query("SELECT COALESCE(SUM(quantity), 0) as total FROM equipment_inventory WHERE office = 'Guevarra'")->fetch(PDO::FETCH_ASSOC)['total'];
$equipment_total = $db->query("SELECT COALESCE(SUM(quantity), 0) as total FROM equipment_inventory")->fetch(PDO::FETCH_ASSOC)['total'];

$equipment_stats = [
    'total_items'    => $db->query("SELECT COUNT(*) as total FROM equipment_inventory")->fetch(PDO::FETCH_ASSOC)['total'],
    'total_quantity' => $equipment_total,
    'camerino_qty'   => $equipment_cam,
    'guevarra_qty'   => $equipment_gue
];

$top_equipment = $db->query("SELECT equipment_name, SUM(quantity) as total_qty 
    FROM equipment_inventory 
    GROUP BY equipment_name 
    ORDER BY total_qty DESC 
    LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);

// ========================================
// CURRENT USER
// ========================================
$current_user_id = $_SESSION['user_id'];
$user_stmt = $db->prepare("SELECT profile_image, first_name, last_name, email, role FROM users WHERE id = ?");
$user_stmt->execute([$current_user_id]);
$current_user = $user_stmt->fetch(PDO::FETCH_ASSOC);
$role = $current_user['role'];

// Utilization rates
$headset_utilization = $headset_total > 0 ? round((($headset_stats['used'] + $headset_stats['not_used']) / $headset_total) * 100) : 0;
$laptop_utilization  = $laptop_total  > 0 ? round(($laptop_stats['active'] / $laptop_total) * 100) : 0;
$pc_utilization      = $pc_total      > 0 ? round(($pc_stats['used'] / $pc_total) * 100) : 0;
$va_percentage       = $user_stats['total'] > 0 ? round(($user_stats['vas'] / $user_stats['total']) * 100) : 0;

$new_percentage = $headset_total > 0 ? round(($headset_stats['new_cond'] / $headset_total) * 100) : 0;
$remote_total   = $laptop_stats['hybrid'] + $laptop_stats['wfh'];
?>

<!-- Chart.js CDN -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2.2.0/dist/chartjs-plugin-datalabels.min.js"></script>

<style>
/* Counter animation — numbers start at 0 and count up */
.count-up {
    display: inline-block;
}

/* Staggered fade-in for cards */
@keyframes fadeSlideUp {
    from { opacity: 0; transform: translateY(20px); }
    to   { opacity: 1; transform: translateY(0); }
}
.anim-card {
    opacity: 0;
    animation: fadeSlideUp 0.5s ease forwards;
}
.anim-card:nth-child(1) { animation-delay: 0.05s; }
.anim-card:nth-child(2) { animation-delay: 0.12s; }
.anim-card:nth-child(3) { animation-delay: 0.19s; }
.anim-card:nth-child(4) { animation-delay: 0.26s; }
.anim-card:nth-child(5) { animation-delay: 0.33s; }
.anim-card:nth-child(6) { animation-delay: 0.40s; }

@keyframes fadeIn {
    from { opacity: 0; transform: translateY(12px); }
    to   { opacity: 1; transform: translateY(0); }
}
.anim-section {
    opacity: 0;
    animation: fadeIn 0.5s ease forwards;
}
.anim-section.d1 { animation-delay: 0.3s; }
.anim-section.d2 { animation-delay: 0.4s; }
.anim-section.d3 { animation-delay: 0.5s; }
.anim-section.d4 { animation-delay: 0.6s; }
.anim-section.d5 { animation-delay: 0.7s; }
</style>

<!-- MAIN CONTENT -->
<div class="lg:ml-72 min-h-screen bg-gray-50/70 p-5 sm:p-6 md:p-8 lg:p-10">

    <!-- USER ROLE CARDS -->
    <div class="mb-8 anim-section d1">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-3xl font-bold text-gray-800">User Management Overview</h2>
            <div class="flex items-center gap-2">
                <span class="text-xl text-gray-600 font-medium">Total Users:</span>
                <span class="text-xl font-bold text-[#1e7b4b] count-up" data-target="<?php echo $user_stats['total']; ?>">0</span>
            </div>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4 lg:gap-5">

            <!-- IT Admins -->
            <a href="Registration.php?filter=it_admin" class="block group anim-card">
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 group-hover:shadow-md group-hover:-translate-y-1 transition-all duration-300 overflow-hidden">
                    <div class="h-1.5 bg-indigo-500 w-full"></div>
                    <div class="p-5 flex flex-col items-center text-center gap-3">
                        <div class="w-16 h-16 rounded-2xl bg-indigo-50 flex items-center justify-center mt-1">
                            <i class="fas fa-user-tie text-4xl text-indigo-600"></i>
                        </div>
                        <div>
                            <p class="text-base font-semibold text-gray-600 uppercase tracking-widest mb-1">IT Admins</p>
                            <h3 class="text-4xl font-extrabold text-gray-800 count-up" data-target="<?php echo $user_stats['it_admins']; ?>">0</h3>
                        </div>
                    </div>
                </div>
            </a>

            <!-- IT Support -->
            <a href="Registration.php?filter=it_support" class="block group anim-card">
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 group-hover:shadow-md group-hover:-translate-y-1 transition-all duration-300 overflow-hidden">
                    <div class="h-1.5 bg-blue-500 w-full"></div>
                    <div class="p-5 flex flex-col items-center text-center gap-3">
                        <div class="w-16 h-16 rounded-2xl bg-blue-50 flex items-center justify-center mt-1">
                            <i class="fas fa-user-friends text-4xl text-blue-600"></i>
                        </div>
                        <div>
                            <p class="text-base font-semibold text-gray-600 uppercase tracking-widest mb-1">IT Support</p>
                            <h3 class="text-4xl font-extrabold text-gray-800 count-up" data-target="<?php echo $user_stats['it_support']; ?>">0</h3>
                        </div>
                    </div>
                </div>
            </a>

            <!-- Team Leaders -->
            <a href="Registration.php?filter=team_leader" class="block group anim-card">
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 group-hover:shadow-md group-hover:-translate-y-1 transition-all duration-300 overflow-hidden">
                    <div class="h-1.5 bg-purple-500 w-full"></div>
                    <div class="p-5 flex flex-col items-center text-center gap-3">
                        <div class="w-16 h-16 rounded-2xl bg-purple-50 flex items-center justify-center mt-1">
                            <i class="fas fa-users-cog text-4xl text-purple-600"></i>
                        </div>
                        <div>
                            <p class="text-base font-semibold text-gray-600 uppercase tracking-widest mb-1">Team Leaders</p>
                            <h3 class="text-4xl font-extrabold text-gray-800 count-up" data-target="<?php echo $user_stats['team_leaders']; ?>">0</h3>
                        </div>
                    </div>
                </div>
            </a>

            <!-- Virtual Assistants -->
            <a href="Registration.php?filter=va" class="block group anim-card">
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 group-hover:shadow-md group-hover:-translate-y-1 transition-all duration-300 overflow-hidden">
                    <div class="h-1.5 bg-amber-500 w-full"></div>
                    <div class="p-5 flex flex-col items-center text-center gap-3">
                        <div class="w-16 h-16 rounded-2xl bg-amber-50 flex items-center justify-center mt-1">
                            <i class="fas fa-user-clock text-4xl text-amber-600"></i>
                        </div>
                        <div>
                            <p class="text-base font-semibold text-gray-600 uppercase tracking-widest mb-1">Virtual Asst.</p>
                            <h3 class="text-4xl font-extrabold text-gray-800 count-up" data-target="<?php echo $user_stats['vas']; ?>">0</h3>
                        </div>
                    </div>
                </div>
            </a>

            <!-- Human Resources -->
            <a href="Registration.php?filter=hr" class="block group anim-card">
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 group-hover:shadow-md group-hover:-translate-y-1 transition-all duration-300 overflow-hidden">
                    <div class="h-1.5 bg-teal-500 w-full"></div>
                    <div class="p-5 flex flex-col items-center text-center gap-3">
                        <div class="w-16 h-16 rounded-2xl bg-teal-50 flex items-center justify-center mt-1">
                            <i class="fas fa-people-group text-4xl text-teal-600"></i>
                        </div>
                        <div>
                            <p class="text-base font-semibold text-gray-600 uppercase tracking-widest mb-1">Human Res.</p>
                            <h3 class="text-4xl font-extrabold text-gray-800 count-up" data-target="<?php echo $user_stats['hr']; ?>">0</h3>
                        </div>
                    </div>
                </div>
            </a>

            <!-- Payroll -->
            <a href="Registration.php?filter=payroll" class="block group anim-card">
                <div class="bg-white rounded-2xl shadow-sm border border-gray-100 group-hover:shadow-md group-hover:-translate-y-1 transition-all duration-300 overflow-hidden">
                    <div class="h-1.5 bg-rose-500 w-full"></div>
                    <div class="p-5 flex flex-col items-center text-center gap-3">
                        <div class="w-16 h-16 rounded-2xl bg-rose-50 flex items-center justify-center mt-1">
                            <i class="fas fa-money-check-dollar text-4xl text-rose-600"></i>
                        </div>
                        <div>
                            <p class="text-base font-semibold text-gray-600 uppercase tracking-widest mb-1">Payroll</p>
                            <h3 class="text-4xl font-extrabold text-gray-800 count-up" data-target="<?php echo $user_stats['payroll']; ?>">0</h3>
                        </div>
                    </div>
                </div>
            </a>

        </div>
    </div>

    <!-- ANALYTICS INSIGHT CARDS -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6 mb-8 anim-section d2">
        <div class="bg-gradient-to-br from-blue-500 to-blue-600 rounded-2xl p-6 text-white shadow-lg">
            <div class="flex items-center justify-between mb-4">
                <div class="w-12 h-12 bg-white/20 rounded-xl flex items-center justify-center">
                    <i class="fas fa-chart-pie text-2xl"></i>
                </div>
                <span class="text-4xl font-bold count-up" data-target="<?php echo $va_percentage; ?>" data-suffix="%">0%</span>
            </div>
            <h3 class="text-lg font-semibold">VA Workforce</h3>
            <p class="text-blue-100 text-sm mt-1">
                <span class="count-up" data-target="<?php echo $user_stats['vas']; ?>">0</span>
                of
                <span class="count-up" data-target="<?php echo $user_stats['total']; ?>">0</span>
                total users
            </p>
        </div>

        <div class="bg-gradient-to-br from-purple-500 to-purple-600 rounded-2xl p-6 text-white shadow-lg">
            <div class="flex items-center justify-between mb-4">
                <div class="w-12 h-12 bg-white/20 rounded-xl flex items-center justify-center">
                    <i class="fas fa-signal text-2xl"></i>
                </div>
                <span class="text-4xl font-bold count-up" data-target="<?php echo $headset_utilization; ?>" data-suffix="%">0%</span>
            </div>
            <h3 class="text-lg font-semibold">Headset Utilization</h3>
            <p class="text-purple-100 text-sm mt-1">
                <span class="count-up" data-target="<?php echo $headset_stats['used'] + $headset_stats['not_used']; ?>">0</span>
                assigned of
                <span class="count-up" data-target="<?php echo $headset_total; ?>">0</span>
            </p>
        </div>

        <div class="bg-gradient-to-br from-green-500 to-green-600 rounded-2xl p-6 text-white shadow-lg">
            <div class="flex items-center justify-between mb-4">
                <div class="w-12 h-12 bg-white/20 rounded-xl flex items-center justify-center">
                    <i class="fas fa-chart-line text-2xl"></i>
                </div>
                <span class="text-4xl font-bold count-up" data-target="<?php echo $laptop_utilization; ?>" data-suffix="%">0%</span>
            </div>
            <h3 class="text-lg font-semibold">Laptop Active Rate</h3>
            <p class="text-green-100 text-sm mt-1">
                <span class="count-up" data-target="<?php echo $laptop_stats['active']; ?>">0</span>
                active laptops
            </p>
        </div>

        <div class="bg-gradient-to-br from-orange-500 to-orange-600 rounded-2xl p-6 text-white shadow-lg">
            <div class="flex items-center justify-between mb-4">
                <div class="w-12 h-12 bg-white/20 rounded-xl flex items-center justify-center">
                    <i class="fas fa-percentage text-2xl"></i>
                </div>
                <span class="text-4xl font-bold count-up" data-target="<?php echo $pc_utilization; ?>" data-suffix="%">0%</span>
            </div>
            <h3 class="text-lg font-semibold">PC Usage Rate</h3>
            <p class="text-orange-100 text-sm mt-1">
                <span class="count-up" data-target="<?php echo $pc_stats['used']; ?>">0</span>
                PCs in use
            </p>
        </div>
    </div>

    <!-- KEY STATISTICS -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8 anim-section d3">
        <!-- Office Distribution -->
        <div class="bg-white rounded-2xl border-2 border-gray-200 p-6 shadow-lg">
            <h3 class="text-lg font-bold text-gray-900 mb-4 flex items-center gap-2">
                <i class="fas fa-building text-indigo-600"></i>
                Office Distribution
            </h3>
            <div class="space-y-3">
                <div class="flex justify-between items-center">
                    <span class="text-gray-600 font-medium">Camerino Office:</span>
                    <span class="text-2xl font-bold text-gray-900 count-up" data-target="<?php echo $user_stats['camerino']; ?>">0</span>
                </div>
                <div class="w-full h-2 bg-gray-100 rounded-full overflow-hidden">
                    <div class="h-full bg-indigo-500 progress-bar" data-width="<?php echo $user_stats['total'] > 0 ? round(($user_stats['camerino'] / $user_stats['total']) * 100) : 0; ?>" style="width:0%"></div>
                </div>
                <div class="flex justify-between items-center mt-4">
                    <span class="text-gray-600 font-medium">Guevarra Office:</span>
                    <span class="text-2xl font-bold text-gray-900 count-up" data-target="<?php echo $user_stats['guevarra']; ?>">0</span>
                </div>
                <div class="w-full h-2 bg-gray-100 rounded-full overflow-hidden">
                    <div class="h-full bg-rose-500 progress-bar" data-width="<?php echo $user_stats['total'] > 0 ? round(($user_stats['guevarra'] / $user_stats['total']) * 100) : 0; ?>" style="width:0%"></div>
                </div>
            </div>
        </div>

        <!-- Headset Condition -->
        <div class="bg-white rounded-2xl border-2 border-gray-200 p-6 shadow-lg">
            <h3 class="text-lg font-bold text-gray-900 mb-4 flex items-center gap-2">
                <i class="fas fa-headphones text-purple-600"></i>
                Headset Condition
            </h3>
            <div class="space-y-4">
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-2">
                        <div class="w-3 h-3 bg-emerald-500 rounded-full"></div>
                        <span class="text-gray-600">New</span>
                    </div>
                    <span class="text-2xl font-bold text-gray-900 count-up" data-target="<?php echo $headset_stats['new_cond']; ?>">0</span>
                </div>
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-2">
                        <div class="w-3 h-3 bg-amber-500 rounded-full"></div>
                        <span class="text-gray-600">Old</span>
                    </div>
                    <span class="text-2xl font-bold text-gray-900 count-up" data-target="<?php echo $headset_stats['old_cond']; ?>">0</span>
                </div>
                <div class="pt-3 border-t border-gray-200">
                    <p class="text-sm text-gray-500">
                        <span class="count-up font-semibold text-gray-700" data-target="<?php echo $new_percentage; ?>" data-suffix="%">0%</span>
                        of headsets are in new condition
                    </p>
                </div>
            </div>
        </div>

        <!-- Laptop Work Mode -->
        <div class="bg-white rounded-2xl border-2 border-gray-200 p-6 shadow-lg">
            <h3 class="text-lg font-bold text-gray-900 mb-4 flex items-center gap-2">
                <i class="fas fa-laptop-house text-green-600"></i>
                Laptop Work Mode
            </h3>
            <div class="space-y-4">
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-2">
                        <div class="w-3 h-3 bg-blue-500 rounded-full"></div>
                        <span class="text-gray-600">Hybrid</span>
                    </div>
                    <span class="text-2xl font-bold text-gray-900 count-up" data-target="<?php echo $laptop_stats['hybrid']; ?>">0</span>
                </div>
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-2">
                        <div class="w-3 h-3 bg-purple-500 rounded-full"></div>
                        <span class="text-gray-600">WFH</span>
                    </div>
                    <span class="text-2xl font-bold text-gray-900 count-up" data-target="<?php echo $laptop_stats['wfh']; ?>">0</span>
                </div>
                <div class="pt-3 border-t border-gray-200">
                    <p class="text-sm text-gray-500">
                        <span class="count-up font-semibold text-gray-700" data-target="<?php echo $remote_total; ?>">0</span>
                        laptops for remote work
                    </p>
                </div>
            </div>
        </div>
    </div>

    <!-- PC CPU + EQUIPMENT CHARTS -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8 anim-section d4">
        <div class="bg-white rounded-2xl border-2 border-gray-200 p-6 shadow-lg">
            <div class="flex items-center justify-between mb-6">
                <h2 class="text-xl font-bold text-gray-900">PC CPU Distribution</h2>
                <div class="px-3 py-1 bg-orange-50 text-orange-700 rounded-full text-sm font-semibold">
                    <span class="count-up" data-target="<?php echo $pc_total; ?>">0</span> PCs
                </div>
            </div>
            <div class="relative" style="height: 400px;">
                <canvas id="pcCpuChart"></canvas>
            </div>
        </div>

        <div class="bg-white rounded-2xl border-2 border-gray-200 p-6 shadow-lg">
            <div class="flex items-center justify-between mb-6">
                <h2 class="text-xl font-bold text-gray-900">Top 10 Equipment</h2>
                <div class="px-3 py-1 bg-amber-50 text-amber-700 rounded-full text-sm font-semibold">
                    <span class="count-up" data-target="<?php echo $equipment_stats['total_quantity']; ?>">0</span> Items
                </div>
            </div>
            <div class="relative" style="height: 400px;">
                <canvas id="equipmentChart"></canvas>
            </div>
        </div>
    </div>

    <!-- HEADSET STATUS -->
    <div class="grid grid-cols-1 gap-6 mb-8 anim-section d5">
        <div class="bg-white rounded-2xl border-2 border-gray-200 p-6 shadow-lg">
            <div class="flex items-center justify-between mb-6">
                <h2 class="text-xl font-bold text-gray-900">Headset Status</h2>
                <div class="px-3 py-1 bg-purple-50 text-purple-700 rounded-full text-sm font-semibold">
                    <span class="count-up" data-target="<?php echo $headset_total; ?>">0</span> Units
                </div>
            </div>
            <div class="relative h-80">
                <canvas id="headsetStatusChart"></canvas>
            </div>
        </div>
    </div>

    <!-- OFFICE COMPARISON -->
    <div class="grid grid-cols-1 gap-6 anim-section d5">
        <div class="bg-white rounded-2xl border-2 border-gray-200 p-6 shadow-lg">
            <div class="flex items-center justify-between mb-6">
                <h2 class="text-xl font-bold text-gray-900">Inventory by Office Comparison</h2>
                <div class="flex gap-2">
                    <div class="px-3 py-1 bg-indigo-50 text-indigo-700 rounded-full text-sm font-semibold">Camerino</div>
                    <div class="px-3 py-1 bg-rose-50 text-rose-700 rounded-full text-sm font-semibold">Guevarra</div>
                </div>
            </div>
            <div class="relative" style="height: 400px;">
                <canvas id="officeComparisonChart"></canvas>
            </div>
        </div>
    </div>

</div>

<script>
// ══════════════════════════════════════════════════════════════
//  COUNT-UP ANIMATION
// ══════════════════════════════════════════════════════════════
(function runCounters() {
    const DURATION = 1200;
    const EASE = t => t < 0.5 ? 2 * t * t : -1 + (4 - 2 * t) * t;

    function animateCounter(el) {
        const target = parseInt(el.dataset.target, 10);
        const suffix = el.dataset.suffix || '';
        if (isNaN(target) || target === 0) {
            el.textContent = '0' + suffix;
            return;
        }

        const start = performance.now();

        function tick(now) {
            const elapsed = now - start;
            const progress = Math.min(elapsed / DURATION, 1);
            const eased = EASE(progress);
            const current = Math.round(eased * target);
            el.textContent = current.toLocaleString() + suffix;
            if (progress < 1) requestAnimationFrame(tick);
            else el.textContent = target.toLocaleString() + suffix;
        }

        requestAnimationFrame(tick);
    }

    const observer = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting && !entry.target.dataset.counted) {
                entry.target.dataset.counted = 'true';
                animateCounter(entry.target);
                observer.unobserve(entry.target);
            }
        });
    }, { threshold: 0.1 });

    document.querySelectorAll('.count-up').forEach(el => observer.observe(el));

    const barObserver = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting && !entry.target.dataset.animated) {
                entry.target.dataset.animated = 'true';
                const targetW = entry.target.dataset.width + '%';
                entry.target.style.transition = 'width 1.2s cubic-bezier(0.4,0,0.2,1)';
                setTimeout(() => entry.target.style.width = targetW, 50);
                barObserver.unobserve(entry.target);
            }
        });
    }, { threshold: 0.1 });

    document.querySelectorAll('.progress-bar').forEach(el => barObserver.observe(el));
})();

// ══════════════════════════════════════════════════════════════
//  CHART.JS CHARTS
// ══════════════════════════════════════════════════════════════
Chart.defaults.font.family = "'Inter', 'system-ui', 'sans-serif'";
Chart.defaults.font.size = 13;
Chart.defaults.color = '#374151';

const colors = {
    blue:   ['#3B82F6', '#60A5FA', '#93C5FD', '#DBEAFE'],
    purple: ['#8B5CF6', '#A78BFA', '#C4B5FD', '#EDE9FE'],
    green:  ['#10B981', '#34D399', '#6EE7B7', '#D1FAE5'],
    orange: ['#F97316', '#FB923C', '#FDBA74', '#FED7AA'],
    amber:  ['#F59E0B', '#FCD34D', '#FDE68A', '#FEF3C7', '#D97706', '#B45309', '#92400E', '#78350F', '#F59E0B', '#FCD34D']
};

(function initCharts() {

    // 1. HEADSET STATUS (Horizontal Bar)
    new Chart(document.getElementById('headsetStatusChart'), {
        type: 'bar',
        data: {
            labels: ['Used', 'Not Used', 'Free', 'Unassigned'],
            datasets: [{
                label: 'Headsets',
                data: [
                    <?php echo $headset_stats['used']; ?>,
                    <?php echo $headset_stats['not_used']; ?>,
                    <?php echo $headset_stats['free']; ?>,
                    <?php echo $headset_stats['unassigned']; ?>
                ],
                backgroundColor: colors.purple,
                borderRadius: 8,
                borderSkipped: false
            }]
        },
        plugins: [ChartDataLabels],
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 1000, easing: 'easeOutQuart' },
            plugins: {
                legend: { display: false },
                datalabels: {
                    color: '#374151',
                    font: { weight: 'bold', size: 14 },
                    anchor: 'end',
                    align: 'end',
                    offset: 4,
                    formatter: (v) => v
                }
            },
            scales: {
                x: { beginAtZero: true, grid: { display: true, color: '#F3F4F6' } },
                y: { grid: { display: false } }
            }
        }
    });

    // 2. PC CPU (Doughnut)
    new Chart(document.getElementById('pcCpuChart'), {
        type: 'doughnut',
        data: {
            labels: [<?php foreach($pc_cpus as $cpu) echo "'" . addslashes($cpu['pc_cpu']) . "',"; ?>],
            datasets: [{
                data: [<?php foreach($pc_cpus as $cpu) echo $cpu['count'] . ','; ?>],
                backgroundColor: colors.orange,
                borderWidth: 3,
                borderColor: '#fff'
            }]
        },
        plugins: [ChartDataLabels],
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 1000, easing: 'easeOutQuart' },
            layout: { padding: { top: 30, bottom: 30, left: 20, right: 20 } },
            plugins: {
                legend: {
                    position: 'bottom',
                    labels: { padding: 40, usePointStyle: true, font: { size: 12, weight: '600' } }
                },
                datalabels: {
                    color: '#1F2937',
                    font: { weight: 'bold', size: 13 },
                    anchor: 'end',
                    align: 'end',
                    offset: 8,
                    formatter: (v) => v
                }
            }
        }
    });

    // 3. EQUIPMENT (Horizontal Bar)
    new Chart(document.getElementById('equipmentChart'), {
        type: 'bar',
        data: {
            labels: [<?php foreach($top_equipment as $eq) echo "'" . addslashes($eq['equipment_name']) . "',"; ?>],
            datasets: [{
                label: 'Quantity',
                data: [<?php foreach($top_equipment as $eq) echo $eq['total_qty'] . ','; ?>],
                backgroundColor: colors.amber,
                borderRadius: 8,
                borderSkipped: false
            }]
        },
        plugins: [ChartDataLabels],
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 1000, easing: 'easeOutQuart' },
            plugins: {
                legend: { display: false },
                datalabels: {
                    color: '#374151',
                    font: { weight: 'bold', size: 14 },
                    anchor: 'end',
                    align: 'end',
                    offset: 4,
                    formatter: (v) => v
                }
            },
            scales: {
                x: { beginAtZero: true, grid: { color: '#F3F4F6' } },
                y: { grid: { display: false } }
            }
        }
    });

    // 4. OFFICE COMPARISON (Grouped Bar)
    new Chart(document.getElementById('officeComparisonChart'), {
        type: 'bar',
        data: {
            labels: ['Users', 'Headsets', 'Laptops', 'PCs', 'Equipment'],
            datasets: [
                {
                    label: 'Camerino',
                    data: [
                        <?php echo $user_stats['camerino']; ?>,
                        <?php echo $headsets_cam_final; ?>,
                        <?php echo $laptops_cam_final; ?>,
                        <?php echo $pcs_cam_final; ?>,
                        <?php echo $equipment_stats['camerino_qty']; ?>
                    ],
                    backgroundColor: '#6366F1',
                    borderRadius: 8,
                    borderSkipped: false
                },
                {
                    label: 'Guevarra',
                    data: [
                        <?php echo $user_stats['guevarra']; ?>,
                        <?php echo $headsets_gue_final; ?>,
                        <?php echo $laptops_gue_final; ?>,
                        <?php echo $pcs_gue_final; ?>,
                        <?php echo $equipment_stats['guevarra_qty']; ?>
                    ],
                    backgroundColor: '#EC4899',
                    borderRadius: 8,
                    borderSkipped: false
                }
            ]
        },
        plugins: [ChartDataLabels],
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 1000, easing: 'easeOutQuart' },
            plugins: {
                legend: {
                    position: 'top',
                    labels: { padding: 15, usePointStyle: true, font: { size: 14, weight: '600' } }
                },
                datalabels: {
                    color: '#374151',
                    font: { weight: 'bold', size: 14 },
                    anchor: 'end',
                    align: 'top',
                    offset: -4,
                    formatter: (v) => v
                }
            },
            scales: {
                y: { beginAtZero: true, grid: { color: '#F3F4F6' } },
                x: { grid: { display: false } }
            }
        }
    });
})();
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>