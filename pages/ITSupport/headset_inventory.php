<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

$db = (new Database())->getConnection();
$current_user_id = $_SESSION['user_id'];

// ── Ensure defect columns exist (MySQL 5.7+ compatible) ─────────────────────
$cols = array_column($db->query("SHOW COLUMNS FROM headset_inventory")->fetchAll(PDO::FETCH_ASSOC), "Field");
if (!in_array("defect_status", $cols)) {
    $db->exec("ALTER TABLE headset_inventory ADD COLUMN defect_status VARCHAR(50) NULL DEFAULT NULL");
}
if (!in_array("defect_notes", $cols)) {
    $db->exec("ALTER TABLE headset_inventory ADD COLUMN defect_notes TEXT NULL DEFAULT NULL");
}

$users_stmt = $db->query("SELECT id, first_name, last_name, middle_name, office 
                          FROM users 
                          WHERE id NOT IN (SELECT user_id FROM headset_inventory WHERE user_id IS NOT NULL)
                          ORDER BY last_name ASC");
$unassigned_users = $users_stmt->fetchAll(PDO::FETCH_ASSOC);

$all_users_stmt = $db->query("SELECT id, first_name, last_name, middle_name, office FROM users ORDER BY last_name ASC");
$all_users = $all_users_stmt->fetchAll(PDO::FETCH_ASSOC);

$headset_brands_stmt = $db->query("SELECT brand_name FROM headset_brands ORDER BY brand_name ASC");
$headset_brands = $headset_brands_stmt->fetchAll(PDO::FETCH_ASSOC);

$brands_from_db = $db->query("SELECT brand_name FROM headset_brands ORDER BY brand_name ASC")->fetchAll(PDO::FETCH_COLUMN);
$brands = $brands_from_db;

$errors = [];
$success = '';

// HANDLE DELETE
if(isset($_POST['delete_id'])) {
    $id = $_POST['delete_id'];
    $stmt = $db->prepare("DELETE FROM headset_inventory WHERE id = ?");
    $stmt->execute([$id]);
    $_SESSION['success'] = 'Headset deleted successfully';
    header("Location: headset_inventory.php");
    exit();
}

// HANDLE DELETE CHECK BY DATE
if(isset($_POST['delete_check_date'])) {
    $check_date = $_POST['delete_check_date'];
    $stmt = $db->prepare("DELETE FROM headset_checks WHERE check_date = ?");
    $stmt->execute([$check_date]);
    $_SESSION['success'] = 'Check records for ' . date('F j, Y', strtotime($check_date)) . ' deleted successfully';
    header("Location: headset_inventory.php?calendar=1");
    exit();
}

// HANDLE ADD/EDIT
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if($_POST['action'] == 'save_headset') {
        $user_id = !empty($_POST['user_id']) ? $_POST['user_id'] : null;
        $serial_number = trim($_POST['serial_number'] ?? '');
        $brand = $_POST['brand'] ?? '';
        $condition_status = $_POST['condition_status'] ?? '';
        $status = $_POST['status'] ?? '';
        $date_received = $_POST['date_received'] ?? '';
        $notes = trim($_POST['notes'] ?? '');
        $inventory_id = $_POST['inventory_id'] ?? '';

        // Defect fields
        $defect_status = null;
        $defect_notes  = null;
        if ($status === 'Defective') {
            $defect_status = $_POST['defect_status'] ?? 'Pending';
            $defect_notes  = trim($_POST['defect_notes'] ?? '');
        }

        if(empty($serial_number)) $errors[] = 'Serial number is required';
        if(empty($brand)) $errors[] = 'Brand is required';
        if(empty($condition_status)) $errors[] = 'Condition is required';
        if(empty($status)) $errors[] = 'Status is required';
        if(empty($date_received)) $errors[] = 'Date received is required';
        if($status === 'Defective' && empty($defect_status)) $errors[] = 'Defect status is required';

        if(empty($errors)) {
            if(!empty($inventory_id)) {
                $check_sql = "SELECT id FROM headset_inventory WHERE serial_number = ? AND id != ?";
                $check_stmt = $db->prepare($check_sql);
                $check_stmt->execute([$serial_number, $inventory_id]);
            } else {
                $check_sql = "SELECT id FROM headset_inventory WHERE serial_number = ?";
                $check_stmt = $db->prepare($check_sql);
                $check_stmt->execute([$serial_number]);
            }
            if($check_stmt->rowCount() > 0) $errors[] = 'Serial number already exists';
        }

        if(empty($errors)) {
            if(!empty($inventory_id)) {
                $stmt = $db->prepare("UPDATE headset_inventory SET 
                    user_id = ?, serial_number = ?, brand = ?, condition_status = ?, 
                    status = ?, date_received = ?, notes = ?, defect_status = ?, defect_notes = ?
                    WHERE id = ?");
                $stmt->execute([$user_id, $serial_number, $brand, $condition_status, $status, $date_received, $notes, $defect_status, $defect_notes, $inventory_id]);
                $_SESSION['success'] = 'Headset updated successfully';
            } else {
                $stmt = $db->prepare("INSERT INTO headset_inventory 
                    (user_id, serial_number, brand, condition_status, status, date_received, notes, defect_status, defect_notes) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$user_id, $serial_number, $brand, $condition_status, $status, $date_received, $notes, $defect_status, $defect_notes]);
                $_SESSION['success'] = 'Headset added successfully';
            }
            header("Location: headset_inventory.php");
            exit();
        }
    }

    if($_POST['action'] == 'save_checks') {
        $check_date = $_POST['check_date'];
        $headset_ids = $_POST['headset_ids'] ?? [];
        $conditions = $_POST['conditions'] ?? [];
        $statuses = $_POST['statuses'] ?? [];
        $remarks = $_POST['remarks'] ?? [];

        $existing_stmt = $db->prepare("SELECT headset_id FROM headset_checks WHERE check_date = ?");
        $existing_stmt->execute([$check_date]);
        $existing_checks = $existing_stmt->fetchAll(PDO::FETCH_COLUMN);

        $insert_stmt = $db->prepare("INSERT INTO headset_checks 
            (headset_id, user_id, check_date, condition_status, status, remarks, checked_by) 
            VALUES (?, ?, ?, ?, ?, ?, ?)");
        $update_stmt = $db->prepare("UPDATE headset_checks SET 
            condition_status = ?, status = ?, remarks = ?, checked_by = ? 
            WHERE headset_id = ? AND check_date = ?");

        $updated_count = 0;
        $inserted_count = 0;

        foreach($headset_ids as $index => $headset_id) {
            if(!empty($headset_id)) {
                $user_stmt = $db->prepare("SELECT user_id FROM headset_inventory WHERE id = ?");
                $user_stmt->execute([$headset_id]);
                $headset_user = $user_stmt->fetch(PDO::FETCH_ASSOC);
                $headset_user_id = $headset_user['user_id'] ?? null;

                $condition = $conditions[$index] ?? 'Old';
                $status_val = $statuses[$index] ?? 'Used';
                $remark = $remarks[$index] ?? '';

                if(in_array($headset_id, $existing_checks)) {
                    $update_stmt->execute([$condition, $status_val, $remark, $current_user_id, $headset_id, $check_date]);
                    $updated_count++;
                } else {
                    $insert_stmt->execute([$headset_id, $headset_user_id, $check_date, $condition, $status_val, $remark, $current_user_id]);
                    $inserted_count++;
                }
            }
        }

        $_SESSION['success'] = "Daily checks saved for " . date('F j, Y', strtotime($check_date)) . ". Updated: $updated_count, Inserted: $inserted_count";
        header("Location: headset_inventory.php");
        exit();
    }
}

$office_filter = $_GET['office'] ?? '';
$status_filter = $_GET['status'] ?? '';
$brand_filter = $_GET['brand'] ?? '';
$search = $_GET['search'] ?? '';
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = 10;
$offset = ($page - 1) * $limit;

$calendar_view = isset($_GET['calendar']) ? true : false;

if(!$calendar_view) {
    $where_clause = "WHERE 1=1";
    $params = [];

    if(!empty($office_filter)) {
        if($office_filter == 'unassigned') {
            $where_clause .= " AND hi.user_id IS NULL";
        } else {
            $where_clause .= " AND u.office = ?";
            $params[] = $office_filter;
        }
    }
    if(!empty($status_filter)) { $where_clause .= " AND hi.status = ?"; $params[] = $status_filter; }
    if(!empty($brand_filter)) { $where_clause .= " AND hi.brand = ?"; $params[] = $brand_filter; }
    if(!empty($search)) {
        $where_clause .= " AND (hi.serial_number LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR hi.brand LIKE ?)";
        $search_param = "%$search%";
        for($i=0; $i<4; $i++) $params[] = $search_param;
    }

    $count_sql = "SELECT COUNT(*) as total FROM headset_inventory hi LEFT JOIN users u ON hi.user_id = u.id $where_clause";
    $count_stmt = $db->prepare($count_sql);
    $count_stmt->execute($params);
    $total_items = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
    $total_pages = ceil($total_items / $limit);

    $sql = "SELECT hi.*, 
            CONCAT(u.last_name, ', ', u.first_name, ' ', LEFT(u.middle_name, 1), '.') as user_name,
            u.office as user_office
            FROM headset_inventory hi 
            LEFT JOIN users u ON hi.user_id = u.id 
            $where_clause 
            ORDER BY hi.date_received DESC, hi.id DESC 
            LIMIT ? OFFSET ?";
    $stmt = $db->prepare($sql);

    $param_index = 1;
    foreach($params as $param) { $stmt->bindValue($param_index, $param, PDO::PARAM_STR); $param_index++; }
    $stmt->bindValue($param_index, $limit, PDO::PARAM_INT); $param_index++;
    $stmt->bindValue($param_index, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $inventory = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // ── TEMP DEBUG: visit ?debug=1 to see raw DB values ─────────
    if(isset($_GET['debug'])) {
        header('Content-Type: text/plain');
        echo "=== COLUMN CHECK ===
";
        $all_cols = array_column($db->query("SHOW COLUMNS FROM headset_inventory")->fetchAll(PDO::FETCH_ASSOC), "Field");
        echo implode(", ", $all_cols) . "

";
        echo "=== INVENTORY ROWS ===
";
        $raw = $db->query("SELECT id, status, defect_status, defect_notes FROM headset_inventory")->fetchAll(PDO::FETCH_ASSOC);
        foreach($raw as $r) {
            echo "ID:{$r['id']} | status=" . var_export($r['status'],true) . " | defect_status=" . var_export($r['defect_status'],true) . " | defect_notes=" . var_export($r['defect_notes'],true) . "
";
        }
        exit();
    }

    $doc_counts = [];
    if (!empty($inventory)) {
        $ids = array_column($inventory, 'id');
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $dc_stmt = $db->prepare("SELECT headset_id, COUNT(*) as cnt FROM headset_documents WHERE headset_id IN ($placeholders) GROUP BY headset_id");
        $dc_stmt->execute($ids);
        foreach ($dc_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $doc_counts[$row['headset_id']] = (int)$row['cnt'];
        }
    }

    $stmt_cam = $db->prepare("SELECT COUNT(*) as total FROM headset_inventory hi LEFT JOIN users u ON hi.user_id = u.id WHERE u.office = 'Camerino'");
    $stmt_cam->execute();
    $cam_count = $stmt_cam->fetch(PDO::FETCH_ASSOC)['total'];

    $stmt_gue = $db->prepare("SELECT COUNT(*) as total FROM headset_inventory hi LEFT JOIN users u ON hi.user_id = u.id WHERE u.office = 'Guevarra'");
    $stmt_gue->execute();
    $gue_count = $stmt_gue->fetch(PDO::FETCH_ASSOC)['total'];

    $stmt_unassigned = $db->prepare("SELECT COUNT(*) as total FROM headset_inventory WHERE user_id IS NULL");
    $stmt_unassigned->execute();
    $unassigned_count = $stmt_unassigned->fetch(PDO::FETCH_ASSOC)['total'];

    // Total headsets
    $total_all = $db->query("SELECT COUNT(*) FROM headset_inventory")->fetchColumn();
    // Used headsets
    $total_used = $db->query("SELECT COUNT(*) FROM headset_inventory WHERE status = 'Used'")->fetchColumn();
    // Free/unassigned headsets
    $total_free = $db->query("SELECT COUNT(*) FROM headset_inventory WHERE user_id IS NULL")->fetchColumn();
    // Defective headsets
    $total_defective = $db->query("SELECT COUNT(*) FROM headset_inventory WHERE status = 'Defective'")->fetchColumn();
}

if($calendar_view) {
    $check_history = $db->query("SELECT check_date, COUNT(*) as total_checks FROM headset_checks GROUP BY check_date ORDER BY check_date DESC")->fetchAll(PDO::FETCH_ASSOC);
}

$edit_item = null;
if(isset($_GET['edit'])) {
    $stmt = $db->prepare("SELECT * FROM headset_inventory WHERE id = ?");
    $stmt->execute([$_GET['edit']]);
    $edit_item = $stmt->fetch(PDO::FETCH_ASSOC);
}

if(isset($_SESSION['success'])) { $success = $_SESSION['success']; unset($_SESSION['success']); }

require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebar.php';
?>

<!-- MAIN CONTENT -->
<div class="lg:ml-72 min-h-screen bg-gray-50 p-6 md:p-8 lg:p-10">

    <?php if($calendar_view): ?>
    <!-- ══════════════════════ CALENDAR / CHECK HISTORY VIEW ══════════════════════ -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-8 pb-6 border-b-2 border-gray-200">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 tracking-tight">Check History</h1>
            <p class="text-lg text-gray-600 mt-1 font-medium">Daily headset inspection records</p>
        </div>
        <div class="flex flex-wrap gap-3">
            <a href="headset_inventory.php"
               class="px-6 py-3 bg-gray-600 text-white rounded-xl text-base font-bold hover:bg-gray-700 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-gray-700">
                <i class="fas fa-arrow-left"></i> Back to Inventory
            </a>
        </div>
    </div>

    <?php if($success): ?>
        <div class="mb-6 p-4 bg-emerald-50 border-2 border-emerald-300 text-emerald-800 rounded-xl text-base font-semibold flex items-center gap-3">
            <i class="fas fa-check-circle text-emerald-500 text-xl"></i><?php echo $success; ?>
        </div>
    <?php endif; ?>

    <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-lg">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr class="bg-gray-100 border-b-2 border-gray-300">
                        <th class="text-center px-4 py-4 text-base font-bold text-gray-600 uppercase tracking-wider w-12">#</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Date</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Total Headsets Checked</th>
                        <th class="text-right px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(empty($check_history)): ?>
                    <tr>
                        <td colspan="4" class="px-6 py-16 text-center bg-gray-50">
                            <i class="fas fa-calendar-times text-5xl text-gray-300 mb-4 block"></i>
                            <p class="text-xl font-bold text-gray-700">No check records found</p>
                            <p class="text-base text-gray-500 mt-1">Click "New Daily Check" to start recording</p>
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php foreach($check_history as $i => $check): ?>
                        <tr class="border-b border-gray-200 hover:bg-blue-50/30 transition-colors">
                            <td class="px-4 py-4 text-center"><span class="text-base font-bold text-gray-400"><?php echo $i + 1; ?></span></td>
                            <td class="px-5 py-4">
                                <div class="font-bold text-gray-900 text-base"><?php echo date('F j, Y', strtotime($check['check_date'])); ?></div>
                                <div class="text-base text-gray-500"><?php echo date('l', strtotime($check['check_date'])); ?></div>
                            </td>
                            <td class="px-5 py-4">
                                <span class="px-3 py-1 bg-blue-100 text-blue-800 border border-blue-300 rounded-full text-base font-bold">
                                    <?php echo $check['total_checks']; ?> headsets
                                </span>
                            </td>
                            <td class="px-5 py-4 text-right whitespace-nowrap">
                                <button onclick="openViewDetailsModal('<?php echo $check['check_date']; ?>')"
                                        class="px-3.5 py-2 bg-blue-500 hover:bg-blue-600 text-white rounded-lg text-base font-bold mr-1.5 transition-colors inline-flex items-center gap-1.5 border border-blue-600 shadow-sm">
                                    <i class="fas fa-eye"></i>VIEW
                                </button>
                                <button onclick="openDeleteCheckModal('<?php echo $check['check_date']; ?>')"
                                        class="px-3.5 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-base font-bold transition-colors inline-flex items-center gap-1.5 border border-rose-700 shadow-sm">
                                    <i class="fas fa-trash"></i>DELETE
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php else: ?>
    <!-- ══════════════════════ INVENTORY VIEW ══════════════════════ -->

    <!-- Header -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-8 pb-6 border-b-2 border-gray-200">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">Headset Inventory</h1>
            <p class="text-lg text-gray-600 mt-1 font-medium">Manage and track all headset equipment</p>
        </div>
        <div class="flex flex-wrap gap-3">
            <a href="headset_brands.php"
               class="px-6 py-3 bg-indigo-600 text-white rounded-xl text-base font-bold hover:bg-indigo-700 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-indigo-700">
                <i class="fas fa-cog"></i> Manage Brands
            </a>
            <a href="headset_inventory.php?calendar=1"
               class="px-6 py-3 bg-purple-600 text-white rounded-xl text-base font-bold hover:bg-purple-700 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-purple-700">
                <i class="fas fa-history"></i> View History
            </a>
            <button onclick="openDailyCheckModal()"
                    class="px-6 py-3 bg-blue-600 text-white rounded-xl text-base font-bold hover:bg-blue-700 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-blue-700">
                <i class="fas fa-clipboard-check"></i> Daily Check
            </button>
            <button onclick="openAddModal()"
                    class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-[#165c38]">
                <i class="fas fa-plus"></i> Add New Headset
            </button>
        </div>
    </div>

    <!-- Alerts -->
    <?php if(!empty($errors)): ?>
        <div class="mb-6 p-4 bg-red-50 border-2 border-red-300 text-red-800 rounded-xl text-base font-semibold flex items-start gap-3">
            <i class="fas fa-exclamation-circle text-red-500 text-xl mt-0.5"></i>
            <ul class="list-disc list-inside"><?php foreach($errors as $error) echo "<li>$error</li>"; ?></ul>
        </div>
    <?php endif; ?>
    <?php if($success): ?>
        <div class="mb-6 p-4 bg-emerald-50 border-2 border-emerald-300 text-emerald-800 rounded-xl text-base font-semibold flex items-center gap-3">
            <i class="fas fa-check-circle text-emerald-500 text-xl"></i><?php echo $success; ?>
        </div>
    <?php endif; ?>

    <!-- Filters Row + Dynamic Total Count -->
    <div class="flex flex-wrap items-end justify-between gap-4 mb-5">
        <!-- Left: filters -->
        <div class="flex flex-wrap items-end gap-4">
            <!-- Search -->
            <div class="w-[304px]">
                <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Search</label>
                <div class="relative">
                    <i class="fas fa-search absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                    <input type="text" id="searchInput" placeholder="Search serial, name, brand..."
                           value="<?php echo htmlspecialchars($search); ?>"
                           class="w-full pl-10 pr-4 py-2.5 bg-white border-2 border-gray-300 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all hover:border-gray-400">
                </div>
            </div>
            <!-- Office -->
            <div class="w-44">
                <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Office</label>
                <div class="relative">
                    <select onchange="applyOfficeFilter(this.value)"
                            class="w-full px-4 py-2.5 pr-10 bg-white border-2 border-gray-300 rounded-xl text-base font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                        <option value="" <?php echo empty($office_filter) ? 'selected' : ''; ?>>All Offices</option>
                        <option value="Camerino" <?php echo $office_filter === 'Camerino' ? 'selected' : ''; ?>>Camerino</option>
                        <option value="Guevarra" <?php echo $office_filter === 'Guevarra' ? 'selected' : ''; ?>>Guevarra</option>
                        <option value="unassigned" <?php echo $office_filter === 'unassigned' ? 'selected' : ''; ?>>Unassigned</option>
                    </select>
                    <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none"></i>
                </div>
            </div>
            <!-- Status -->
            <div class="w-44">
                <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Status</label>
                <div class="relative">
                    <select id="statusFilter" onchange="applyFilters()"
                            class="w-full px-4 py-2.5 pr-10 bg-white border-2 border-gray-300 rounded-xl text-base font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                        <option value="">All Status</option>
                        <option value="Used" <?php echo $status_filter == 'Used' ? 'selected' : ''; ?>>Used</option>
                        <option value="Not Used" <?php echo $status_filter == 'Not Used' ? 'selected' : ''; ?>>Not Used</option>
                        <option value="Free" <?php echo $status_filter == 'Free' ? 'selected' : ''; ?>>Free</option>
                        <option value="Defective" <?php echo $status_filter == 'Defective' ? 'selected' : ''; ?>>Defective</option>
                    </select>
                    <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none"></i>
                </div>
            </div>
            <!-- Brand -->
            <div class="w-44">
                <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Brand</label>
                <div class="relative">
                    <select id="brandFilter" onchange="applyFilters()"
                            class="w-full px-4 py-2.5 pr-10 bg-white border-2 border-gray-300 rounded-xl text-base font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                        <option value="">All Brands</option>
                        <?php foreach($headset_brands as $brand): ?>
                            <option value="<?php echo htmlspecialchars($brand['brand_name']); ?>" <?php echo $brand_filter == $brand['brand_name'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($brand['brand_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none"></i>
                </div>
            </div>
        </div>

        <!-- Right: Dynamic total count badge -->
        <div class="flex items-end pb-0.5">
            <div class="flex items-center gap-3 bg-white border-2 border-gray-200 rounded-xl px-5 py-3 shadow-md">
                <div class="w-10 h-10 bg-[#1e7b4b]/10 rounded-lg flex items-center justify-center border border-[#1e7b4b]/20">
                    <i class="fas fa-headphones text-[#1e7b4b] text-lg"></i>
                </div>
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-wider leading-none mb-1">Showing</p>
                    <p class="text-xl font-bold text-gray-900 leading-none">
                        <span id="dynamicTotalCount"><?php echo $total_items; ?></span>
                        <span class="text-base font-semibold text-gray-500 ml-1"><?php echo ($total_items == 1) ? 'headset' : 'headsets'; ?></span>
                    </p>
                </div>
            </div>
        </div>
    </div>

    <!-- Inventory Table -->
    <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-lg">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr class="bg-gray-100 border-b-2 border-gray-300">
                        <th class="text-center px-4 py-4 text-base font-bold text-gray-600 uppercase tracking-wider w-12">#</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Name</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Serial Number</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Brand</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Condition</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Status</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Date Received</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">PDF Docs</th>
                        <th class="text-right px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(empty($inventory)): ?>
                    <tr>
                        <td colspan="9" class="px-6 py-16 text-center bg-gray-50">
                            <i class="fas fa-headphones text-5xl text-gray-300 mb-4 block"></i>
                            <p class="text-xl font-bold text-gray-700">No headsets found</p>
                            <p class="text-base text-gray-500 mt-1">Add a new headset to get started</p>
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php foreach($inventory as $row_num => $item):
                            $doc_count = $doc_counts[$item['id']] ?? 0;
                            $condition_colors = ['New'=>'bg-emerald-100 text-emerald-800 border-emerald-300','Old'=>'bg-amber-100 text-amber-800 border-amber-300','2nd hand'=>'bg-orange-100 text-orange-800 border-orange-300','3rd hand'=>'bg-rose-100 text-rose-800 border-rose-300'];
                            $cond_class = $condition_colors[$item['condition_status']] ?? 'bg-gray-100 text-gray-800 border-gray-300';
                            $status_colors = ['Used'=>'bg-blue-100 text-blue-800 border-blue-300','Not Used'=>'bg-gray-100 text-gray-800 border-gray-300','Free'=>'bg-emerald-100 text-emerald-800 border-emerald-300','Defective'=>'bg-rose-100 text-rose-800 border-rose-300'];
                            $stat_class = $status_colors[$item['status']] ?? 'bg-gray-100 text-gray-500 border-gray-300';
                            $status_label = !empty($item['status']) ? $item['status'] : '—';

                            // Defect sub-badge colors
                            $defect_badge_colors = [
                                'Pending'   => 'bg-amber-100 text-amber-800 border-amber-400',
                                'Paid'      => 'bg-emerald-100 text-emerald-800 border-emerald-400',
                                'Disregard' => 'bg-gray-100 text-gray-600 border-gray-300',
                            ];
                            $is_defective = $item['status'] === 'Defective';
                        ?>
                        <tr class="border-b border-gray-200 hover:bg-blue-50/30 transition-colors <?php echo $is_defective ? 'bg-rose-50/40' : ''; ?>">
                            <td class="px-4 py-4 text-center"><span class="text-base font-bold text-gray-400"><?php echo ($offset + $row_num + 1); ?></span></td>
                            <td class="px-5 py-4">
                                <div class="font-bold text-gray-900 text-base leading-snug"><?php echo htmlspecialchars($item['user_name'] ?? '—'); ?></div>
                                <div class="text-base text-gray-400 mt-0.5"><?php echo $item['user_office'] ?? ''; ?></div>
                            </td>
                            <td class="px-5 py-4 font-mono text-base text-gray-700"><?php echo htmlspecialchars($item['serial_number']); ?></td>
                            <td class="px-5 py-4">
                                <span class="px-3 py-1 bg-indigo-100 text-indigo-800 border border-indigo-300 rounded-full text-base font-bold"><?php echo $item['brand']; ?></span>
                            </td>
                            <td class="px-5 py-4">
                                <span class="px-3 py-1 <?php echo $cond_class; ?> rounded-full text-base font-bold border"><?php echo $item['condition_status']; ?></span>
                            </td>
                            <!-- STATUS CELL — dynamic: normal badge, or defective card with sub-badge + notes -->
                            <td class="px-5 py-4 min-w-[180px]">
                                <?php if($is_defective): ?>
                                    <!-- Defective: full card layout -->
                                    <div class="inline-flex flex-col gap-1.5">
                                        <!-- Row 1: Defective badge + sub-status badge -->
                                        <div class="flex items-center gap-1.5 flex-wrap">
                                            <span class="px-3 py-1 bg-rose-100 text-rose-800 border border-rose-300 rounded-full text-base font-bold leading-none">
                                                <i class="fas fa-exclamation-triangle mr-1 text-xs"></i>Defective
                                            </span>
                                            <?php if(!empty($item['defect_status'])): ?>
                                                <?php $dc = $defect_badge_colors[$item['defect_status']] ?? 'bg-gray-100 text-gray-700 border-gray-300'; ?>
                                                <span class="px-2.5 py-1 <?php echo $dc; ?> rounded-full text-xs font-bold border leading-none">
                                                    <?php echo htmlspecialchars($item['defect_status']); ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <!-- Row 2: Defect notes -->
                                        <?php if(!empty($item['defect_notes'])): ?>
                                            <div class="flex items-start gap-1 max-w-[220px]">
                                                <i class="fas fa-sticky-note text-rose-400 text-xs mt-0.5 flex-shrink-0"></i>
                                                <span class="text-xs text-rose-700 font-medium leading-snug break-words"
                                                      title="<?php echo htmlspecialchars($item['defect_notes']); ?>">
                                                    <?php echo htmlspecialchars(mb_strlen($item['defect_notes']) > 60 ? mb_substr($item['defect_notes'],0,60).'…' : $item['defect_notes']); ?>
                                                </span>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <!-- Normal status badge -->
                                    <span class="px-3 py-1 <?php echo $stat_class; ?> rounded-full text-base font-bold border">
                                        <?php echo htmlspecialchars($status_label); ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="px-5 py-4">
                                <div class="text-base font-semibold text-gray-800"><?php echo date('M d, Y', strtotime($item['date_received'])); ?></div>
                            </td>
                            <td class="px-5 py-4">
                                <button onclick="openDocsModal(<?php echo $item['id']; ?>, '<?php echo htmlspecialchars($item['serial_number'], ENT_QUOTES); ?>')"
                                        title="<?php echo $doc_count; ?> PDF(s) attached"
                                        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg text-base font-bold border transition-colors
                                               <?php echo $doc_count > 0 ? 'bg-rose-100 hover:bg-rose-200 text-rose-700 border-rose-300' : 'bg-gray-100 hover:bg-gray-200 text-gray-500 border-gray-300'; ?>">
                                    <i class="fas fa-file-pdf"></i> <?php echo $doc_count; ?>/5
                                </button>
                            </td>
                            <td class="px-5 py-4 text-right whitespace-nowrap">
                                <button onclick='openEditModal(<?php echo json_encode($item); ?>)'
                                        class="px-3.5 py-2 bg-amber-400 hover:bg-amber-500 text-gray-900 rounded-lg text-base font-bold mr-1.5 transition-colors inline-flex items-center gap-1.5 border border-amber-500 shadow-sm">
                                    <i class="fas fa-edit"></i>EDIT
                                </button>
                                <button onclick="openDeleteModal(<?php echo $item['id']; ?>, '<?php echo $item['serial_number']; ?>')"
                                        class="px-3.5 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-base font-bold transition-colors inline-flex items-center gap-1.5 border border-rose-700 shadow-sm">
                                    <i class="fas fa-trash"></i>DELETE
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Pagination -->
    <div class="flex flex-col items-center justify-center gap-4 mt-8">
        <div class="text-base font-semibold text-gray-700">Page <?php echo $page; ?> of <?php echo max(1,$total_pages); ?> (<?php echo $total_items; ?> items)</div>
        <?php if($total_pages > 1): ?>
        <div class="flex items-center gap-2">
            <?php if($page > 1): ?><a href="?page=<?php echo $page-1; ?>&office=<?php echo $office_filter; ?>&status=<?php echo $status_filter; ?>&brand=<?php echo $brand_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">Prev</a><?php else: ?><span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-gray-400 bg-gray-50 cursor-not-allowed text-base font-bold">Prev</span><?php endif; ?>
            <?php
            $start = max(1, $page - 2); $end = min($total_pages, $page + 2);
            if($start > 1) { echo '<a href="?page=1&office='.$office_filter.'&status='.$status_filter.'&brand='.$brand_filter.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">1</a>'; if($start > 2) echo '<span class="px-4 py-2 text-gray-500 font-bold text-lg">...</span>'; }
            for($i = $start; $i <= $end; $i++): ?>
                <a href="?page=<?php echo $i; ?>&office=<?php echo $office_filter; ?>&status=<?php echo $status_filter; ?>&brand=<?php echo $brand_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 rounded-lg text-base font-bold transition-all border-2 <?php echo $i == $page ? 'bg-[#1e7b4b] text-white border-[#1e7b4b]' : 'border-gray-300 text-gray-700 hover:bg-gray-100'; ?>"><?php echo $i; ?></a>
            <?php endfor;
            if($end < $total_pages) { if($end < $total_pages - 1) echo '<span class="px-4 py-2 text-gray-500 font-bold text-lg">...</span>'; echo '<a href="?page='.$total_pages.'&office='.$office_filter.'&status='.$status_filter.'&brand='.$brand_filter.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">'.$total_pages.'</a>'; } ?>
            <?php if($page < $total_pages): ?><a href="?page=<?php echo $page+1; ?>&office=<?php echo $office_filter; ?>&status=<?php echo $status_filter; ?>&brand=<?php echo $brand_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">Next</a><?php else: ?><span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-gray-400 bg-gray-50 cursor-not-allowed text-base font-bold">Next</span><?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <?php endif; ?>
</div>


<!-- ══════════════════════════════════════════════════════════
     PDF DOCUMENTS MODAL
══════════════════════════════════════════════════════════ -->
<div id="docsModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-2xl mx-4 max-h-[90vh] overflow-y-auto shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-xl font-bold text-gray-900 flex items-center gap-2"><i class="fas fa-file-pdf text-rose-600"></i> PDF Documents</h3>
                    <p class="text-base text-gray-500 mt-0.5 font-medium" id="docsModalSubtitle">Serial: —</p>
                </div>
                <button onclick="closeDocsModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
            </div>
        </div>
        <div class="p-6">
            <div class="flex items-center justify-between mb-5">
                <p class="text-base font-bold text-gray-600 uppercase tracking-wider" id="docsCountLabel">0 / 5 files</p>
                <label id="uploadLabel" class="cursor-pointer flex items-center gap-2 px-5 py-2.5 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 transition-colors shadow-md border-2 border-rose-700">
                    <i class="fas fa-upload"></i> Upload PDF
                    <input type="file" id="docFileInput" accept="application/pdf" class="hidden" onchange="handleDocUpload()">
                </label>
            </div>
            <div id="docUploadProgress" class="hidden mb-4 p-4 bg-rose-50 border-2 border-rose-200 rounded-xl flex items-center gap-3">
                <i class="fas fa-spinner fa-spin text-rose-600 text-xl"></i>
                <span class="text-rose-700 font-semibold text-base">Uploading, please wait...</span>
            </div>
            <div id="docUploadResult" class="hidden mb-4"></div>
            <div id="docsList" class="space-y-3">
                <div class="flex items-center justify-center gap-3 py-10 text-gray-400"><i class="fas fa-spinner fa-spin text-2xl"></i></div>
            </div>
        </div>
        <div class="flex justify-end px-6 py-5 border-t-2 border-gray-200 bg-gray-50 sticky bottom-0">
            <button onclick="closeDocsModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Close</button>
        </div>
    </div>
</div>

<!-- PDF INLINE VIEWER -->
<div id="pdfViewerModal" class="fixed inset-0 bg-black/80 flex items-center justify-center hidden z-[60] p-4">
    <div class="bg-white rounded-2xl w-full max-w-5xl mx-4 shadow-2xl border-2 border-gray-200 flex flex-col" style="height:90vh;">
        <div class="flex items-center justify-between px-6 py-4 border-b-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white flex-shrink-0">
            <h3 class="text-xl font-bold text-gray-900 flex items-center gap-2">
                <i class="fas fa-file-pdf text-rose-500 text-xl"></i>
                <span id="pdfViewerTitle" class="truncate max-w-md text-base"></span>
            </h3>
            <div class="flex items-center gap-2">
                <a id="pdfDownloadLink" href="#" class="px-5 py-2.5 bg-blue-600 text-white rounded-lg text-base font-bold hover:bg-blue-700 flex items-center gap-2 border border-blue-700"><i class="fas fa-download"></i> Download</a>
                <button onclick="closePdfViewer()" class="text-gray-400 hover:text-gray-700 hover:bg-gray-100 p-2 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
            </div>
        </div>
        <div class="flex-1 overflow-hidden rounded-b-2xl">
            <iframe id="pdfViewerFrame" src="" class="w-full h-full border-0" title="PDF Viewer"></iframe>
        </div>
    </div>
</div>

<!-- DELETE DOC CONFIRM -->
<div id="deleteDocModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-[70] p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md mx-4 shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <h3 class="text-xl font-bold text-gray-900">Delete Document</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200"><i class="fas fa-file-pdf text-3xl text-rose-600"></i></div>
            <p class="text-xl font-bold text-gray-900 mb-3">Delete this document?</p>
            <p class="text-base font-semibold text-rose-700 bg-rose-50 p-3 rounded-xl border-2 border-rose-200 truncate" id="deleteDocFileName"></p>
            <p class="text-base text-gray-500 mt-3 bg-gray-100 p-3 rounded-xl font-medium">This action cannot be undone.</p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button onclick="closeDeleteDocModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <button onclick="confirmDeleteDoc()" id="confirmDeleteDocBtn" class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 border-2 border-rose-700 shadow-lg transition-colors">
                <i class="fas fa-trash-alt mr-2"></i>Delete
            </button>
        </div>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     ADD HEADSET MODAL
══════════════════════════════════════════════════════════ -->
<div id="addModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div id="addModalBox" class="bg-white rounded-2xl w-full max-w-2xl mx-4 max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200 transition-all duration-300">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-xl font-bold text-gray-900">Add New Headset</h3>
                    <p class="text-base text-gray-500 mt-0.5 font-medium">Fill in the details below</p>
                </div>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="expandModal('addModalBox','addExpandIcon')" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors" title="Expand">
                        <i id="addExpandIcon" class="fas fa-expand-alt text-lg"></i>
                    </button>
                    <button onclick="closeAddModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
                </div>
            </div>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_headset">
            <div class="p-8 space-y-5">

                <!-- Assign to User -->
                <div class="bg-gradient-to-br from-[#1e7b4b]/5 to-emerald-50 border-2 border-[#1e7b4b]/20 rounded-2xl p-5">
                    <div class="flex items-center gap-3 mb-4">
                        <div class="w-10 h-10 bg-[#1e7b4b] rounded-xl flex items-center justify-center shadow-md flex-shrink-0">
                            <i class="fas fa-user text-white text-base"></i>
                        </div>
                        <div>
                            <p class="text-base font-bold text-gray-800">Assign to User</p>
                            <p class="text-base text-gray-500">Select an agent to assign this headset to</p>
                        </div>
                    </div>
                    <div class="relative">
                        <div class="absolute left-4 top-1/2 -translate-y-1/2 pointer-events-none">
                            <i class="fas fa-user-circle text-[#1e7b4b] text-lg"></i>
                        </div>
                        <select name="user_id"
                                class="w-full pl-11 pr-10 py-3.5 bg-white border-2 border-[#1e7b4b]/30 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all appearance-none cursor-pointer hover:border-[#1e7b4b]/50 shadow-sm">
                            <option value="">— Leave Unassigned —</option>
                            <?php foreach($unassigned_users as $user): ?>
                                <option value="<?php echo $user['id']; ?>">
                                    <?php echo htmlspecialchars($user['last_name'] . ', ' . $user['first_name'] . ' ' . strtoupper(substr($user['middle_name']??'',0,1)) . '. (' . $user['office'] . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <i class="fas fa-chevron-down absolute right-4 top-1/2 -translate-y-1/2 text-[#1e7b4b] pointer-events-none"></i>
                    </div>
                    <p class="text-base text-gray-400 mt-2.5 flex items-center gap-1.5">
                        <i class="fas fa-info-circle text-[#1e7b4b]/60"></i>
                        Only users without an assigned headset are listed
                    </p>
                </div>

                <!-- Serial Number -->
                <div>
                    <label class="block text-base font-bold text-gray-700 mb-2">Serial Number <span class="text-red-500">*</span></label>
                    <input type="text" name="serial_number" required
                           class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all"
                           placeholder="e.g. SN-2024-00123">
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Brand <span class="text-red-500">*</span></label>
                        <div class="relative">
                            <select name="brand" required class="w-full px-4 py-3 pr-10 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all appearance-none">
                                <option value="">Select brand</option>
                                <?php foreach($headset_brands as $brand): ?>
                                    <option value="<?php echo htmlspecialchars($brand['brand_name']); ?>"><?php echo htmlspecialchars($brand['brand_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
                        </div>
                        <p class="text-base text-gray-400 mt-1.5"><a href="headset_brands.php" class="text-[#1e7b4b] hover:underline font-medium"><i class="fas fa-cog mr-1"></i>Manage Brands</a></p>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Condition <span class="text-red-500">*</span></label>
                        <div class="relative">
                            <select name="condition_status" required class="w-full px-4 py-3 pr-10 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all appearance-none">
                                <option value="">Select condition</option>
                                <option value="New">New</option><option value="Old">Old</option><option value="2nd hand">2nd hand</option><option value="3rd hand">3rd hand</option>
                            </select>
                            <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
                        </div>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Status <span class="text-red-500">*</span></label>
                        <div class="relative">
                            <select name="status" id="add_status" required onchange="toggleDefectFields('add')"
                                    class="w-full px-4 py-3 pr-10 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all appearance-none">
                                <option value="">Select status</option>
                                <option value="Used">Used</option>
                                <option value="Not Used">Not Used</option>
                                <option value="Free">Free</option>
                                <option value="Defective">Defective</option>
                            </select>
                            <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
                        </div>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Date Received <span class="text-red-500">*</span></label>
                        <input type="date" name="date_received" required
                               class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all"
                               value="<?php echo date('Y-m-d'); ?>">
                    </div>
                </div>

                <!-- ══ DEFECT FIELDS (Add) — shown only when status = Defective ══ -->
                <div id="add_defect_section" class="hidden">
                    <div class="bg-gradient-to-br from-rose-50 to-white border-2 border-rose-300 rounded-2xl p-5 space-y-4">
                        <div class="flex items-center gap-3 mb-1">
                            <div class="w-10 h-10 bg-rose-600 rounded-xl flex items-center justify-center shadow-md flex-shrink-0">
                                <i class="fas fa-exclamation-triangle text-white text-base"></i>
                            </div>
                            <div>
                                <p class="text-base font-bold text-rose-800">Defect Information</p>
                                <p class="text-base text-rose-600">Provide details about the defect</p>
                            </div>
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Defect Status <span class="text-red-500">*</span></label>
                            <div class="relative">
                                <select name="defect_status" id="add_defect_status"
                                        class="w-full px-4 py-3 pr-10 border-2 border-rose-300 rounded-xl text-base font-medium focus:border-rose-500 focus:ring-4 focus:ring-rose-500/10 transition-all appearance-none bg-white">
                                    <option value="Pending">Pending</option>
                                    <option value="Paid">Paid</option>
                                    <option value="Disregard">Disregard</option>
                                </select>
                                <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-rose-500 pointer-events-none"></i>
                            </div>
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Defect Notes</label>
                            <textarea name="defect_notes" id="add_defect_notes" rows="3"
                                      class="w-full px-4 py-3 border-2 border-rose-300 rounded-xl text-base font-medium focus:border-rose-500 focus:ring-4 focus:ring-rose-500/10 transition-all resize-none bg-white"
                                      placeholder="e.g. Distorted audio, broken mic, cable damage..."></textarea>
                        </div>
                    </div>
                </div>

                <div>
                    <label class="block text-base font-bold text-gray-700 mb-2">Notes</label>
                    <textarea name="notes" rows="3"
                              class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all resize-none"
                              placeholder="Optional notes..."></textarea>
                </div>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white sticky bottom-0">
                <button type="button" onclick="closeAddModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-[#165c38]">
                    <i class="fas fa-save"></i> Save Headset
                </button>
            </div>
        </form>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     EDIT HEADSET MODAL
══════════════════════════════════════════════════════════ -->
<div id="editModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div id="editModalBox" class="bg-white rounded-2xl w-full max-w-2xl mx-4 max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200 transition-all duration-300">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-xl font-bold text-gray-900">Edit Headset</h3>
                    <p class="text-base text-gray-500 mt-0.5 font-medium">Update the headset information</p>
                </div>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="expandModal('editModalBox','editExpandIcon')" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors" title="Expand">
                        <i id="editExpandIcon" class="fas fa-expand-alt text-lg"></i>
                    </button>
                    <button onclick="closeEditModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
                </div>
            </div>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_headset">
            <input type="hidden" name="inventory_id" id="edit_inventory_id">
            <div class="p-8 space-y-5">

                <!-- Assigned User — READ ONLY -->
                <div class="bg-gradient-to-br from-amber-500/5 to-amber-50 border-2 border-amber-400/25 rounded-2xl p-5">
                    <div class="flex items-center gap-3 mb-4">
                        <div class="w-10 h-10 bg-amber-400 rounded-xl flex items-center justify-center shadow-md flex-shrink-0">
                            <i class="fas fa-user text-gray-900 text-base"></i>
                        </div>
                        <div>
                            <p class="text-base font-bold text-gray-800">Assigned User</p>
                            <p class="text-base text-gray-500">The agent currently assigned to this headset</p>
                        </div>
                    </div>
                    <div id="currentAssignedDisplay" class="flex items-center gap-3 p-4 bg-white rounded-xl border-2 border-amber-200">
                        <div class="w-10 h-10 bg-amber-100 rounded-xl flex items-center justify-center flex-shrink-0 border-2 border-amber-200">
                            <i class="fas fa-user-check text-amber-600 text-base"></i>
                        </div>
                        <div class="min-w-0 flex-1">
                            <p class="text-base font-bold text-gray-800 truncate" id="currentAssignedName">—</p>
                            <p class="text-base text-gray-500" id="currentAssignedOffice">—</p>
                        </div>
                        <span id="currentAssignedBadge" class="px-2.5 py-1 bg-amber-100 text-amber-700 border border-amber-300 rounded-full text-base font-bold whitespace-nowrap">Assigned</span>
                    </div>
                    <input type="hidden" name="user_id" id="edit_user_id">
                    <p class="text-base text-gray-400 mt-2.5 flex items-center gap-1.5">
                        <i class="fas fa-lock text-amber-400/80"></i>
                        User assignment is view-only and cannot be changed here
                    </p>
                </div>

                <!-- Serial Number -->
                <div>
                    <label class="block text-base font-bold text-gray-700 mb-2">Serial Number <span class="text-red-500">*</span></label>
                    <input type="text" name="serial_number" id="edit_serial_number" required
                           class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Brand <span class="text-red-500">*</span></label>
                        <div class="relative">
                            <select name="brand" id="edit_brand" required class="w-full px-4 py-3 pr-10 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all appearance-none">
                                <?php foreach($headset_brands as $brand): ?>
                                    <option value="<?php echo htmlspecialchars($brand['brand_name']); ?>"><?php echo htmlspecialchars($brand['brand_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
                        </div>
                        <p class="text-base text-gray-400 mt-1.5"><a href="headset_brands.php" class="text-amber-600 hover:underline font-medium"><i class="fas fa-cog mr-1"></i>Manage Brands</a></p>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Condition <span class="text-red-500">*</span></label>
                        <div class="relative">
                            <select name="condition_status" id="edit_condition" required class="w-full px-4 py-3 pr-10 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all appearance-none">
                                <option value="New">New</option><option value="Old">Old</option><option value="2nd hand">2nd hand</option><option value="3rd hand">3rd hand</option>
                            </select>
                            <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
                        </div>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Status <span class="text-red-500">*</span></label>
                        <div class="relative">
                            <select name="status" id="edit_status" required onchange="toggleDefectFields('edit')"
                                    class="w-full px-4 py-3 pr-10 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all appearance-none">
                                <option value="Used">Used</option>
                                <option value="Not Used">Not Used</option>
                                <option value="Free">Free</option>
                                <option value="Defective">Defective</option>
                            </select>
                            <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
                        </div>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Date Received <span class="text-red-500">*</span></label>
                        <input type="date" name="date_received" id="edit_date_received" required
                               class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                    </div>
                </div>

                <!-- ══ DEFECT FIELDS (Edit) — shown only when status = Defective ══ -->
                <div id="edit_defect_section" class="hidden">
                    <div class="bg-gradient-to-br from-rose-50 to-white border-2 border-rose-300 rounded-2xl p-5 space-y-4">
                        <div class="flex items-center gap-3 mb-1">
                            <div class="w-10 h-10 bg-rose-600 rounded-xl flex items-center justify-center shadow-md flex-shrink-0">
                                <i class="fas fa-exclamation-triangle text-white text-base"></i>
                            </div>
                            <div>
                                <p class="text-base font-bold text-rose-800">Defect Information</p>
                                <p class="text-base text-rose-600">Update the defect details</p>
                            </div>
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Defect Status <span class="text-red-500">*</span></label>
                            <div class="relative">
                                <select name="defect_status" id="edit_defect_status"
                                        class="w-full px-4 py-3 pr-10 border-2 border-rose-300 rounded-xl text-base font-medium focus:border-rose-500 focus:ring-4 focus:ring-rose-500/10 transition-all appearance-none bg-white">
                                    <option value="Pending">Pending</option>
                                    <option value="Paid">Paid</option>
                                    <option value="Disregard">Disregard</option>
                                </select>
                                <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-rose-500 pointer-events-none"></i>
                            </div>
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Defect Notes</label>
                            <textarea name="defect_notes" id="edit_defect_notes" rows="3"
                                      class="w-full px-4 py-3 border-2 border-rose-300 rounded-xl text-base font-medium focus:border-rose-500 focus:ring-4 focus:ring-rose-500/10 transition-all resize-none bg-white"
                                      placeholder="e.g. Distorted audio, broken mic, cable damage..."></textarea>
                        </div>
                    </div>
                </div>

                <div>
                    <label class="block text-base font-bold text-gray-700 mb-2">Notes</label>
                    <textarea name="notes" id="edit_notes" rows="3"
                              class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all resize-none"></textarea>
                </div>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white sticky bottom-0">
                <button type="button" onclick="closeEditModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-amber-400 text-gray-900 rounded-xl text-base font-bold hover:bg-amber-500 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-amber-500">
                    <i class="fas fa-save"></i> Update Headset
                </button>
            </div>
        </form>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     DAILY CHECK MODAL
══════════════════════════════════════════════════════════ -->
<div id="dailyCheckModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div id="dailyCheckModalContent" class="bg-white rounded-2xl w-full max-w-6xl mx-4 max-h-[90vh] overflow-y-auto shadow-2xl border-2 border-gray-200 transition-all duration-300">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-blue-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <h3 class="text-xl font-bold text-gray-900 flex items-center gap-3"><i class="fas fa-clipboard-check text-blue-600"></i>Daily Headset Check</h3>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="toggleFullscreen()" id="fullscreenBtn" class="text-gray-400 hover:text-gray-700 hover:bg-gray-100 p-2 rounded-lg transition-colors" title="Toggle Fullscreen"><i class="fas fa-expand text-lg"></i></button>
                    <button onclick="closeDailyCheckModal()" class="text-gray-400 hover:text-gray-700 hover:bg-gray-100 p-2 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
                </div>
            </div>
        </div>
        <form method="POST" id="dailyCheckForm">
            <input type="hidden" name="action" value="save_checks">
            <div class="p-8">
                <div class="mb-6">
                    <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Check Date</label>
                    <input type="date" name="check_date" id="check_date" value="<?php echo date('Y-m-d'); ?>"
                           class="w-full md:w-64 px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-blue-600 focus:ring-4 focus:ring-blue-600/10 transition-all"
                           onchange="loadHeadsetsForDate(this.value)">
                </div>
                <div class="flex items-center gap-2 mb-6 border-b-2 border-gray-200 pb-2">
                    <button type="button" onclick="filterDailyCheck('all')" id="tab-all" class="daily-tab-btn px-6 py-3 rounded-t-lg text-base font-bold transition-all" data-office="all">All Offices</button>
                    <button type="button" onclick="filterDailyCheck('Camerino')" id="tab-Camerino" class="daily-tab-btn px-6 py-3 rounded-t-lg text-base font-bold transition-all" data-office="Camerino">Camerino</button>
                    <button type="button" onclick="filterDailyCheck('Guevarra')" id="tab-Guevarra" class="daily-tab-btn px-6 py-3 rounded-t-lg text-base font-bold transition-all" data-office="Guevarra">Guevarra</button>
                </div>
                <div class="flex items-center mb-4 p-3 bg-gray-50 rounded-lg border border-gray-200">
                    <input type="checkbox" id="selectAll" class="w-5 h-5 text-blue-600 border-2 border-gray-300 rounded focus:ring-blue-600/20">
                    <label for="selectAll" class="ml-3 text-base font-bold text-gray-700">Select All Visible Headsets</label>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr class="bg-gray-100 border-b-2 border-gray-300">
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase w-10">✓</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">User</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">Office</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">Serial</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">Brand</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">Condition</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">Status</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">Remarks</th>
                            </tr>
                        </thead>
                        <tbody id="dailyCheckTableBody">
                            <tr><td colspan="8" class="px-4 py-8 text-center text-gray-500">Loading headsets...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-blue-50/30 sticky bottom-0">
                <button type="button" onclick="closeDailyCheckModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-blue-600 text-white rounded-xl text-base font-bold hover:bg-blue-700 shadow-lg inline-flex items-center gap-2 border-2 border-blue-700 transition-colors">
                    <i class="fas fa-save"></i>Save Daily Checks
                </button>
            </div>
        </form>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     VIEW DETAILS MODAL
══════════════════════════════════════════════════════════ -->
<div id="viewDetailsModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-6xl mx-4 max-h-[90vh] overflow-y-auto shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-blue-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <h3 class="text-xl font-bold text-gray-900 flex items-center gap-3"><i class="fas fa-calendar-day text-blue-600"></i>Check Details for <span id="detailsDate" class="text-blue-600 ml-1"></span></h3>
                <button onclick="closeViewDetailsModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
            </div>
        </div>
        <div class="p-8">
            <div class="flex items-center gap-2 mb-6 border-b-2 border-gray-200 pb-2">
                <button type="button" onclick="filterDetails('all')" class="details-tab-btn px-6 py-3 rounded-t-lg text-base font-bold transition-all border-b-2 border-transparent hover:border-blue-500" data-office="all">All Offices</button>
                <button type="button" onclick="filterDetails('Camerino')" class="details-tab-btn px-6 py-3 rounded-t-lg text-base font-bold transition-all border-b-2 border-transparent hover:border-indigo-500" data-office="Camerino">Camerino</button>
                <button type="button" onclick="filterDetails('Guevarra')" class="details-tab-btn px-6 py-3 rounded-t-lg text-base font-bold transition-all border-b-2 border-transparent hover:border-rose-500" data-office="Guevarra">Guevarra</button>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr class="bg-gray-100 border-b-2 border-gray-300">
                            <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">User</th>
                            <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">Office</th>
                            <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">Serial Number</th>
                            <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">Brand</th>
                            <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">Condition</th>
                            <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">Status</th>
                            <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase">Remarks</th>
                        </tr>
                    </thead>
                    <tbody id="detailsTableBody"></tbody>
                </table>
            </div>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-blue-50/30 sticky bottom-0">
            <button onclick="closeViewDetailsModal()" class="px-6 py-3 bg-blue-600 text-white rounded-xl text-base font-bold hover:bg-blue-700 transition-colors border-2 border-blue-700 shadow-lg">Close</button>
        </div>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     DELETE HEADSET MODAL
══════════════════════════════════════════════════════════ -->
<div id="deleteModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md mx-4 shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <h3 class="text-xl font-bold text-gray-900">Delete Headset</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200"><i class="fas fa-trash text-xl text-rose-600"></i></div>
            <p class="text-xl font-bold text-gray-900 mb-2">Are you sure?</p>
            <p class="text-base text-gray-600 mb-3 font-medium">You are about to delete headset:</p>
            <p class="text-base font-extrabold text-gray-900 mb-4 bg-gray-50 p-3 rounded-xl border-2 border-gray-200 font-mono" id="delete_item_name"></p>
            <p class="text-base text-gray-600 bg-rose-50 p-3 rounded-xl border-2 border-rose-200 font-medium">
                <i class="fas fa-exclamation-triangle text-rose-600 mr-2"></i>
                This action cannot be undone. All attached PDFs will also be deleted.
            </p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button onclick="closeDeleteModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <form method="POST" class="inline">
                <input type="hidden" name="delete_id" id="delete_id">
                <button type="submit" class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 transition-colors border-2 border-rose-700 shadow-lg">
                    <i class="fas fa-trash mr-2"></i>Delete Permanently
                </button>
            </form>
        </div>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     DELETE CHECK MODAL
══════════════════════════════════════════════════════════ -->
<div id="deleteCheckModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md mx-4 shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <h3 class="text-xl font-bold text-gray-900">Delete Check Record</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200"><i class="fas fa-calendar-times text-3xl text-rose-600"></i></div>
            <p class="text-xl font-bold text-gray-900 mb-2">Are you sure?</p>
            <p class="text-base text-gray-600 mb-3 font-medium">You are about to delete check record for:</p>
            <p class="text-base font-extrabold text-gray-900 mb-4 bg-gray-50 p-3 rounded-xl border-2 border-gray-200" id="delete_check_date"></p>
            <p class="text-base text-gray-600 bg-rose-50 p-3 rounded-xl border-2 border-rose-200 font-medium">
                <i class="fas fa-exclamation-triangle text-rose-600 mr-2"></i>This action cannot be undone.
            </p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button onclick="closeDeleteCheckModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <form method="POST" class="inline">
                <input type="hidden" name="delete_check_date" id="delete_check_date_input">
                <button type="submit" class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 transition-colors border-2 border-rose-700 shadow-lg">
                    <i class="fas fa-trash mr-2"></i>Delete Record
                </button>
            </form>
        </div>
    </div>
</div>


<script>
// ── Expand state tracker ──────────────────────────────────────
const expandState = { addModalBox: false, editModalBox: false };

function expandModal(boxId, iconId) {
    const box  = document.getElementById(boxId);
    const icon = document.getElementById(iconId);
    expandState[boxId] = !expandState[boxId];
    if (expandState[boxId]) {
        box.classList.remove('max-w-2xl'); box.classList.add('max-w-4xl');
        icon.classList.replace('fa-expand-alt', 'fa-compress-alt');
    } else {
        box.classList.remove('max-w-4xl'); box.classList.add('max-w-2xl');
        icon.classList.replace('fa-compress-alt', 'fa-expand-alt');
    }
}

// ══════════════════════════════════════════════════════════════
// DEFECT FIELDS TOGGLE
// ══════════════════════════════════════════════════════════════
function toggleDefectFields(prefix) {
    const statusEl  = document.getElementById(prefix + '_status');
    const section   = document.getElementById(prefix + '_defect_section');
    const defSelect = document.getElementById(prefix + '_defect_status');

    if (!statusEl || !section) return;

    if (statusEl.value === 'Defective') {
        section.classList.remove('hidden');
        if (defSelect) defSelect.required = true;
    } else {
        section.classList.add('hidden');
        if (defSelect) defSelect.required = false;
        // Clear defect fields so they don't submit stale data
        const defNotes = document.getElementById(prefix + '_defect_notes');
        if (defSelect) defSelect.value = 'Pending';
        if (defNotes)  defNotes.value  = '';
    }
}

// ── PDF DOCS ──────────────────────────────────────────────────
let currentHeadsetId   = null;
let pendingDeleteDocId = null;

function openDocsModal(headsetId, serial) {
    currentHeadsetId = headsetId;
    document.getElementById('docsModalSubtitle').textContent = 'Serial: ' + serial;
    document.getElementById('docsModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    loadHeadsetDocs();
}
function closeDocsModal() {
    document.getElementById('docsModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
    currentHeadsetId = null;
}

function loadHeadsetDocs() {
    const list  = document.getElementById('docsList');
    const count = document.getElementById('docsCountLabel');
    const label = document.getElementById('uploadLabel');
    const input = document.getElementById('docFileInput');
    list.innerHTML = `<div class="flex items-center justify-center gap-3 py-10 text-gray-400"><i class="fas fa-spinner fa-spin text-2xl"></i><span>Loading...</span></div>`;
    fetch(`headset_documents.php?headset_id=${currentHeadsetId}`)
        .then(r => r.json())
        .then(data => {
            const n = data.count || 0;
            count.textContent = `${n} / 5 files`;
            if (n >= 5) { label.classList.add('opacity-40','pointer-events-none'); input.disabled = true; }
            else { label.classList.remove('opacity-40','pointer-events-none'); input.disabled = false; }
            if (!data.documents || n === 0) {
                list.innerHTML = `<div class="text-center py-12 bg-gray-50 rounded-xl border-2 border-dashed border-gray-300"><i class="fas fa-file-pdf text-5xl text-gray-200 mb-3 block"></i><p class="text-base font-semibold text-gray-400">No PDFs attached yet</p><p class="text-base text-gray-400 mt-1">Upload up to 5 PDF files for this headset</p></div>`;
                return;
            }
            list.innerHTML = data.documents.map(doc => `
                <div class="flex items-center gap-4 p-4 bg-white border-2 border-gray-200 rounded-xl hover:border-rose-300 hover:bg-rose-50/20 transition-all">
                    <div class="w-11 h-11 bg-rose-100 rounded-xl flex items-center justify-center flex-shrink-0 border-2 border-rose-200"><i class="fas fa-file-pdf text-rose-600 text-lg"></i></div>
                    <div class="min-w-0 flex-1">
                        <p class="font-bold text-gray-800 truncate text-base" title="${doc.file_name}">${doc.file_name}</p>
                        <p class="text-base text-gray-400 mt-0.5">${doc.file_size_formatted} &bull; ${doc.created_at_formatted}${doc.uploaded_by_name ? ' &bull; ' + doc.uploaded_by_name : ''}</p>
                    </div>
                    <div class="flex items-center gap-2 flex-shrink-0">
                        <button onclick="viewPdf(${doc.id},'${doc.file_name.replace(/'/g,"\\'")}')" class="px-3.5 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-base font-bold border border-blue-700 transition-colors"><i class="fas fa-eye mr-1"></i>View</button>
                        <button onclick="openDeleteDocModal(${doc.id},'${doc.file_name.replace(/'/g,"\\'")}')" class="px-3.5 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-base font-bold border border-rose-700 transition-colors"><i class="fas fa-trash"></i></button>
                    </div>
                </div>`).join('');
        })
        .catch(() => { list.innerHTML = `<div class="p-4 bg-red-50 border-2 border-red-200 text-red-700 rounded-xl font-semibold">Error loading documents.</div>`; });
}

function handleDocUpload() {
    const input = document.getElementById('docFileInput');
    const file  = input.files[0];
    if (!file) return;
    const progress = document.getElementById('docUploadProgress');
    const result   = document.getElementById('docUploadResult');
    progress.classList.remove('hidden'); result.classList.add('hidden');
    const fd = new FormData();
    fd.append('action','upload'); fd.append('headset_id', currentHeadsetId); fd.append('pdf_file', file);
    fetch('headset_documents.php', { method:'POST', body:fd })
        .then(r => r.json())
        .then(data => {
            progress.classList.add('hidden'); input.value = '';
            if (data.success) {
                result.innerHTML = `<div class="p-3 bg-emerald-50 border-2 border-emerald-200 text-emerald-800 rounded-xl font-semibold flex items-center gap-2"><i class="fas fa-check-circle"></i>${data.message}</div>`;
                result.classList.remove('hidden'); loadHeadsetDocs();
                setTimeout(() => result.classList.add('hidden'), 4000);
            } else {
                result.innerHTML = `<div class="p-3 bg-red-50 border-2 border-red-200 text-red-800 rounded-xl font-semibold flex items-center gap-2"><i class="fas fa-exclamation-circle"></i>${data.message}</div>`;
                result.classList.remove('hidden');
            }
        })
        .catch(() => { progress.classList.add('hidden'); input.value = ''; result.innerHTML = `<div class="p-3 bg-red-50 border-2 border-red-200 text-red-800 rounded-xl font-semibold">Upload failed. Try again.</div>`; result.classList.remove('hidden'); });
}

function viewPdf(docId, fileName) {
    const url = `headset_documents.php?view=${docId}`;
    document.getElementById('pdfViewerTitle').textContent = fileName;
    document.getElementById('pdfViewerFrame').src = url;
    document.getElementById('pdfDownloadLink').href = url;
    document.getElementById('pdfDownloadLink').download = fileName;
    document.getElementById('pdfViewerModal').classList.remove('hidden');
}
function closePdfViewer() { document.getElementById('pdfViewerModal').classList.add('hidden'); document.getElementById('pdfViewerFrame').src = ''; }

function openDeleteDocModal(docId, fileName) {
    pendingDeleteDocId = docId;
    document.getElementById('deleteDocFileName').textContent = fileName;
    document.getElementById('deleteDocModal').classList.remove('hidden');
}
function closeDeleteDocModal() { document.getElementById('deleteDocModal').classList.add('hidden'); pendingDeleteDocId = null; }
function confirmDeleteDoc() {
    if (!pendingDeleteDocId) return;
    const btn = document.getElementById('confirmDeleteDocBtn');
    btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i>Deleting...'; btn.disabled = true;
    const fd = new FormData(); fd.append('action','delete'); fd.append('doc_id', pendingDeleteDocId);
    fetch('headset_documents.php', { method:'POST', body:fd }).then(r => r.json()).then(data => {
        btn.innerHTML = '<i class="fas fa-trash-alt mr-2"></i>Delete'; btn.disabled = false;
        closeDeleteDocModal(); if (data.success) loadHeadsetDocs();
    }).catch(() => { btn.innerHTML = '<i class="fas fa-trash-alt mr-2"></i>Delete'; btn.disabled = false; closeDeleteDocModal(); });
}

// ── Inventory Modals ──────────────────────────────────────────
function openAddModal()  { 
    document.getElementById('addModal').classList.remove('hidden'); 
    document.body.style.overflow = 'hidden'; 
}
function closeAddModal() { 
    if (expandState['addModalBox']) expandModal('addModalBox','addExpandIcon');
    document.getElementById('addModal').classList.add('hidden'); 
    document.body.style.overflow = 'auto'; 
}

// All users data for the edit modal assigned user display
const allUsersData = <?php echo json_encode($all_users); ?>;

function openEditModal(item) {
    document.getElementById('edit_inventory_id').value  = item.id;
    document.getElementById('edit_serial_number').value = item.serial_number;
    document.getElementById('edit_brand').value         = item.brand;
    document.getElementById('edit_condition').value     = item.condition_status;
    document.getElementById('edit_status').value        = item.status;
    document.getElementById('edit_date_received').value = item.date_received;
    document.getElementById('edit_notes').value         = item.notes || '';

    // Populate defect fields
    if (item.status === 'Defective') {
        document.getElementById('edit_defect_section').classList.remove('hidden');
        document.getElementById('edit_defect_status').value = item.defect_status || 'Pending';
        document.getElementById('edit_defect_notes').value  = item.defect_notes  || '';
        document.getElementById('edit_defect_status').required = true;
    } else {
        document.getElementById('edit_defect_section').classList.add('hidden');
        document.getElementById('edit_defect_status').required = false;
        document.getElementById('edit_defect_status').value = 'Pending';
        document.getElementById('edit_defect_notes').value  = '';
    }

    // Set hidden user_id
    document.getElementById('edit_user_id').value = item.user_id || '';

    // Populate read-only display card
    if (item.user_id) {
        const user = allUsersData.find(u => u.id == item.user_id);
        if (user) {
            document.getElementById('currentAssignedName').textContent =
                user.last_name + ', ' + user.first_name +
                (user.middle_name ? ' ' + user.middle_name.charAt(0).toUpperCase() + '.' : '');
            document.getElementById('currentAssignedOffice').textContent = user.office || '—';
            document.getElementById('currentAssignedBadge').textContent = 'Assigned';
            document.getElementById('currentAssignedBadge').className = 'px-2.5 py-1 bg-amber-100 text-amber-700 border border-amber-300 rounded-full text-base font-bold whitespace-nowrap';
        } else {
            document.getElementById('currentAssignedName').textContent = 'Unknown User';
            document.getElementById('currentAssignedOffice').textContent = '—';
            document.getElementById('currentAssignedBadge').textContent = 'Assigned';
        }
    } else {
        document.getElementById('currentAssignedName').textContent = 'No user assigned';
        document.getElementById('currentAssignedOffice').textContent = '—';
        document.getElementById('currentAssignedBadge').textContent = 'Unassigned';
        document.getElementById('currentAssignedBadge').className = 'px-2.5 py-1 bg-gray-100 text-gray-600 border border-gray-300 rounded-full text-base font-bold whitespace-nowrap';
    }

    document.getElementById('editModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeEditModal() { 
    if (expandState['editModalBox']) expandModal('editModalBox','editExpandIcon');
    document.getElementById('editModal').classList.add('hidden'); 
    document.body.style.overflow = 'auto'; 
}

function openDeleteModal(id, serial) {
    document.getElementById('delete_item_name').innerText = serial;
    document.getElementById('delete_id').value = id;
    document.getElementById('deleteModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeDeleteModal() { document.getElementById('deleteModal').classList.add('hidden'); document.body.style.overflow = 'auto'; }

// ── Check Modals ──────────────────────────────────────────────
function openDeleteCheckModal(date) {
    document.getElementById('delete_check_date').innerText = date;
    document.getElementById('delete_check_date_input').value = date;
    document.getElementById('deleteCheckModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeDeleteCheckModal() { document.getElementById('deleteCheckModal').classList.add('hidden'); document.body.style.overflow = 'auto'; }

// ── Filter helpers ────────────────────────────────────────────
let searchTimeout;
const searchInput = document.getElementById('searchInput');
if(searchInput) {
    searchInput.addEventListener('input', function() {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(() => {
            const url = new URL(window.location.href);
            url.searchParams.set('search', this.value); url.searchParams.set('page','1');
            window.location.href = url.toString();
        }, 500);
    });
}

function applyFilters() {
    const url = new URL(window.location.href);
    url.searchParams.set('search', document.getElementById('searchInput')?.value || '');
    url.searchParams.set('status', document.getElementById('statusFilter').value);
    url.searchParams.set('brand', document.getElementById('brandFilter').value);
    url.searchParams.set('page', '1');
    window.location.href = url.toString();
}

function applyOfficeFilter(val) {
    const url = new URL(window.location.href);
    if (val) url.searchParams.set('office', val); else url.searchParams.delete('office');
    url.searchParams.set('page', '1');
    window.location.href = url.toString();
}

// ── Daily Check ───────────────────────────────────────────────
let uncheckedHeadsets = [];
let isFullscreen = false;

function toggleFullscreen() {
    const modal = document.getElementById('dailyCheckModalContent');
    const icon  = document.querySelector('#fullscreenBtn i');
    isFullscreen = !isFullscreen;
    if (isFullscreen) {
        modal.classList.remove('max-w-6xl','mx-4','max-h-[90vh]','rounded-2xl');
        modal.classList.add('w-screen','h-screen','max-w-none','m-0');
        icon.classList.replace('fa-expand','fa-compress');
    } else {
        modal.classList.remove('w-screen','h-screen','max-w-none','m-0');
        modal.classList.add('max-w-6xl','mx-4','max-h-[90vh]','rounded-2xl');
        icon.classList.replace('fa-compress','fa-expand');
    }
}

function loadHeadsetsForDate(date) {
    const tableBody = document.getElementById('dailyCheckTableBody');
    tableBody.innerHTML = '<tr><td colspan="8" class="px-4 py-8 text-center text-gray-500">Loading headsets...</td></tr>';
    fetch(`get_unchecked_headsets.php?date=${date}`)
        .then(r => r.json())
        .then(data => { uncheckedHeadsets = data; renderDailyCheckTable('all'); })
        .catch(() => { tableBody.innerHTML = '<tr><td colspan="8" class="px-4 py-8 text-center text-red-500">Error loading headsets</td></tr>'; });
}

function setDailyCheckTabActive(office) {
    document.querySelectorAll('.daily-tab-btn').forEach(tab => {
        tab.classList.remove('bg-blue-600','bg-indigo-600','bg-rose-600','text-white','shadow-md','text-gray-600');
        tab.classList.add('text-gray-600');
    });
    const activeTab = document.querySelector(`.daily-tab-btn[data-office="${office}"]`);
    if (activeTab) {
        activeTab.classList.remove('text-gray-600');
        if (office === 'all') activeTab.classList.add('bg-blue-600','text-white','shadow-md');
        else if (office === 'Camerino') activeTab.classList.add('bg-indigo-600','text-white','shadow-md');
        else if (office === 'Guevarra') activeTab.classList.add('bg-rose-600','text-white','shadow-md');
    }
}

function renderDailyCheckTable(office) {
    const data = uncheckedHeadsets || [];
    const filteredData = office === 'all' ? data : data.filter(item => item.user_office && item.user_office === office);
    let html = '';
    if(filteredData.length === 0) {
        html = `<tr><td colspan="8" class="px-4 py-8 text-center text-gray-500">No unchecked headsets found for this date and office</td></tr>`;
    } else {
        filteredData.forEach(item => {
            html += `<tr class="border-b border-gray-200 hover:bg-blue-50/30 daily-check-row" data-office="${item.user_office || 'Unassigned'}">
                <td class="px-4 py-3"><input type="checkbox" name="headset_ids[]" value="${item.id}" class="headset-checkbox w-4 h-4 text-blue-600 border-2 border-gray-300 rounded"></td>
                <td class="px-4 py-3 text-base">${item.user_name || 'Unassigned'}</td>
                <td class="px-4 py-3">${item.user_office === 'Camerino' ? '<span class="px-2 py-1 bg-indigo-100 text-indigo-800 rounded-full text-base font-bold border border-indigo-300">Camerino</span>' : item.user_office === 'Guevarra' ? '<span class="px-2 py-1 bg-rose-100 text-rose-800 rounded-full text-base font-bold border border-rose-300">Guevarra</span>' : '<span class="px-2 py-1 bg-gray-100 text-gray-700 rounded-full text-base font-bold border border-gray-300">Unassigned</span>'}</td>
                <td class="px-4 py-3 font-mono text-base">${item.serial_number}</td>
                <td class="px-4 py-3"><span class="px-2 py-1 bg-indigo-100 text-indigo-800 rounded-full text-base font-bold border border-indigo-300">${item.brand}</span></td>
                <td class="px-4 py-3"><select name="conditions[]" class="px-2 py-1 border border-gray-300 rounded-lg text-base"><option value="New" ${item.condition_status==='New'?'selected':''}>New</option><option value="Old" ${item.condition_status==='Old'?'selected':''}>Old</option><option value="2nd hand" ${item.condition_status==='2nd hand'?'selected':''}>2nd hand</option><option value="3rd hand" ${item.condition_status==='3rd hand'?'selected':''}>3rd hand</option></select></td>
                <td class="px-4 py-3"><select name="statuses[]" class="px-2 py-1 border border-gray-300 rounded-lg text-base"><option value="Used" ${item.status==='Used'?'selected':''}>Used</option><option value="Not Used" ${item.status==='Not Used'?'selected':''}>Not Used</option><option value="Free" ${item.status==='Free'?'selected':''}>Free</option><option value="Defective" ${item.status==='Defective'?'selected':''}>Defective</option></select></td>
                <td class="px-4 py-3"><input type="text" name="remarks[]" class="px-2 py-1 border border-gray-300 rounded-lg text-base w-full" placeholder="Optional" value="${item.notes||''}"></td>
            </tr>`;
        });
    }
    document.getElementById('dailyCheckTableBody').innerHTML = html;
    document.getElementById('selectAll').checked = false;
    setDailyCheckTabActive(office);
}

function openDailyCheckModal() {
    document.getElementById('dailyCheckModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    loadHeadsetsForDate(document.getElementById('check_date').value);
}
function closeDailyCheckModal() {
    document.getElementById('dailyCheckModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
    if (isFullscreen) toggleFullscreen();
}
function filterDailyCheck(office) { renderDailyCheckTable(office); }

// ── View Details Modal ────────────────────────────────────────
let detailsData = [];
function openViewDetailsModal(date) {
    const dateObj = new Date(date + 'T00:00:00');
    document.getElementById('detailsDate').innerText = dateObj.toLocaleDateString('en-US', { year:'numeric', month:'long', day:'numeric' });
    document.getElementById('viewDetailsModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    fetch(`get_check_details.php?date=${date}`)
        .then(r => r.json())
        .then(data => { detailsData = data; renderDetailsTable('all'); })
        .catch(() => { document.getElementById('detailsTableBody').innerHTML = '<tr><td colspan="7" class="px-4 py-8 text-center text-red-500">Error loading data</td></tr>'; });
}
function renderDetailsTable(office) {
    document.querySelectorAll('.details-tab-btn').forEach(tab => {
        tab.classList.remove('border-blue-500','border-indigo-500','border-rose-500');
        tab.classList.add('border-transparent');
        if(tab.dataset.office === office) {
            if(office==='all') tab.classList.add('border-blue-500');
            else if(office==='Camerino') tab.classList.add('border-indigo-500');
            else if(office==='Guevarra') tab.classList.add('border-rose-500');
        }
    });
    const filteredData = office === 'all' ? detailsData : detailsData.filter(item => item.user_office && item.user_office === office);
    let html = filteredData.length === 0 ? `<tr><td colspan="7" class="px-4 py-8 text-center text-gray-500">No records found for this office</td></tr>` : '';
    filteredData.forEach(item => {
        html += `<tr class="border-b border-gray-200 hover:bg-blue-50/30">
            <td class="px-4 py-3 text-base">${item.user_name||'—'}</td>
            <td class="px-4 py-3">${item.user_office==='Camerino'?'<span class="px-2 py-1 bg-indigo-100 text-indigo-800 rounded-full text-base font-bold border border-indigo-300">Camerino</span>':item.user_office==='Guevarra'?'<span class="px-2 py-1 bg-rose-100 text-rose-800 rounded-full text-base font-bold border border-rose-300">Guevarra</span>':'<span class="px-2 py-1 bg-gray-100 text-gray-700 rounded-full text-base font-bold border border-gray-300">Unassigned</span>'}</td>
            <td class="px-4 py-3 font-mono text-base">${item.serial_number}</td>
            <td class="px-4 py-3"><span class="px-2 py-1 bg-indigo-100 text-indigo-800 rounded-full text-base font-bold border border-indigo-300">${item.brand}</span></td>
            <td class="px-4 py-3 text-base">${item.condition_status}</td>
            <td class="px-4 py-3 text-base">${item.status}</td>
            <td class="px-4 py-3 text-base">${item.remarks||'—'}</td>
        </tr>`;
    });
    document.getElementById('detailsTableBody').innerHTML = html;
}
function filterDetails(office) { renderDetailsTable(office); }
function closeViewDetailsModal() { document.getElementById('viewDetailsModal').classList.add('hidden'); document.body.style.overflow = 'auto'; }

// ── Select All checkbox ───────────────────────────────────────
document.getElementById('selectAll')?.addEventListener('change', function() {
    document.querySelectorAll('.daily-check-row:not([style*="display: none"]) .headset-checkbox').forEach(cb => cb.checked = this.checked);
});

// ── Keyboard / backdrop close ─────────────────────────────────
document.addEventListener('keydown', function(e) {
    if(e.key === 'Escape') {
        closePdfViewer(); closeDeleteDocModal(); closeDocsModal();
        closeAddModal(); closeEditModal(); closeDeleteModal();
        closeDailyCheckModal(); closeViewDetailsModal(); closeDeleteCheckModal();
    }
});
window.addEventListener('click', function(e) {
    if(e.target.classList.contains('fixed')) {
        closeDocsModal(); closePdfViewer(); closeDeleteDocModal();
        closeAddModal(); closeEditModal(); closeDeleteModal();
        closeDailyCheckModal(); closeViewDetailsModal(); closeDeleteCheckModal();
    }
});

<?php if($edit_item): ?>
window.addEventListener('load', function() { openEditModal(<?php echo json_encode($edit_item); ?>); });
<?php endif; ?>
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>