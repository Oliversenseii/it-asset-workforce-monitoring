<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

// Enable error reporting for debugging
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

$db = (new Database())->getConnection();
$current_user_id = $_SESSION['user_id'];

// Get all equipment types for dropdown
$equipment_types_stmt = $db->query("SELECT DISTINCT type_of_equipment FROM equipment_inventory WHERE type_of_equipment IS NOT NULL ORDER BY type_of_equipment ASC");
$equipment_types = $equipment_types_stmt->fetchAll(PDO::FETCH_COLUMN);

// Define default equipment types
$default_types = [
    'Display Equipment',
    'Input Device', 
    'Audio Device',
    'Video Device',
    'Cable/Connector',
    'Network Equipment',
    'Storage Device',
    'Memory Module',
    'Hardware Component',
    'Network Device',
    'Network Component',
    'Accessory',
    'Computer Hardware'
];

// Merge and remove duplicates
$equipment_types = array_unique(array_merge($default_types, $equipment_types));
sort($equipment_types);

// VALIDATION
$errors = [];
$success = '';

// HANDLE DELETE
if(isset($_POST['delete_id'])) {
    $id = $_POST['delete_id'];
    
    // Get equipment info before deletion
    $stmt = $db->prepare("SELECT equipment_name, quantity FROM equipment_inventory WHERE id = ?");
    $stmt->execute([$id]);
    $equipment = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if($equipment) {
        // Log to history
        $history_stmt = $db->prepare("INSERT INTO equipment_history (equipment_id, equipment_name, quantity_before, quantity_after, action, changed_by, notes) VALUES (?, ?, ?, 0, 'DELETED', ?, 'Equipment deleted')");
        $history_stmt->execute([$id, $equipment['equipment_name'], $equipment['quantity'], $current_user_id]);
        
        // Delete equipment
        $delete_stmt = $db->prepare("DELETE FROM equipment_inventory WHERE id = ?");
        $delete_stmt->execute([$id]);
        
        $_SESSION['success'] = 'Equipment deleted successfully';
    }
    
    header("Location: equipments.php");
    exit();
}

// HANDLE ADD/EDIT
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if($_POST['action'] == 'save_equipment') {
        $equipment_name = trim($_POST['equipment_name'] ?? '');
        $quantity = (int)($_POST['quantity'] ?? 0);
        $date_of_inventory = $_POST['date_of_inventory'] ?? '';
        $date_of_check = !empty($_POST['date_of_check']) ? $_POST['date_of_check'] : null;
        $type_of_equipment = trim($_POST['type_of_equipment'] ?? '');
        $office = !empty($_POST['office']) ? $_POST['office'] : null;
        $notes = trim($_POST['notes'] ?? '');
        $status = $_POST['status'] ?? 'Available';
        $equipment_id = $_POST['equipment_id'] ?? '';
        
        // VALIDATION
        if(empty($equipment_name)) $errors[] = 'Equipment name is required';
        if($quantity < 0) $errors[] = 'Quantity cannot be negative';
        if(empty($date_of_inventory)) $errors[] = 'Date of inventory is required';
        
        // IF NO ERRORS, PROCEED
        if(empty($errors)) {
            if(!empty($equipment_id)) {
                // EDIT - Get old quantity for history
                $old_stmt = $db->prepare("SELECT quantity FROM equipment_inventory WHERE id = ?");
                $old_stmt->execute([$equipment_id]);
                $old_data = $old_stmt->fetch(PDO::FETCH_ASSOC);
                $old_quantity = $old_data['quantity'];
                
                $stmt = $db->prepare("UPDATE equipment_inventory SET 
                    equipment_name = ?, quantity = ?, date_of_inventory = ?, date_of_check = ?, 
                    type_of_equipment = ?, office = ?, notes = ?, status = ? WHERE id = ?");
                $stmt->execute([$equipment_name, $quantity, $date_of_inventory, $date_of_check, $type_of_equipment, $office, $notes, $status, $equipment_id]);
                
                // Log to history if quantity changed
                if($old_quantity != $quantity) {
                    $history_stmt = $db->prepare("INSERT INTO equipment_history (equipment_id, equipment_name, quantity_before, quantity_after, action, changed_by, notes) VALUES (?, ?, ?, ?, 'UPDATED', ?, ?)");
                    $history_stmt->execute([$equipment_id, $equipment_name, $old_quantity, $quantity, $current_user_id, "Quantity updated from $old_quantity to $quantity"]);
                }
                
                $_SESSION['success'] = 'Equipment updated successfully';
            } else {
                // ADD
                $stmt = $db->prepare("INSERT INTO equipment_inventory 
                    (equipment_name, quantity, date_of_inventory, date_of_check, type_of_equipment, office, notes, status, created_by) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$equipment_name, $quantity, $date_of_inventory, $date_of_check, $type_of_equipment, $office, $notes, $status, $current_user_id]);
                
                // Log to history
                $new_id = $db->lastInsertId();
                $history_stmt = $db->prepare("INSERT INTO equipment_history (equipment_id, equipment_name, quantity_before, quantity_after, action, changed_by, notes) VALUES (?, ?, 0, ?, 'CREATED', ?, 'New equipment added')");
                $history_stmt->execute([$new_id, $equipment_name, $quantity, $current_user_id]);
                
                $_SESSION['success'] = 'Equipment added successfully';
            }
            
            header("Location: equipments.php");
            exit();
        }
    }
}

// FILTERS
$office_filter = $_GET['office'] ?? '';
$type_filter = $_GET['type'] ?? '';
$status_filter = $_GET['status'] ?? '';
$search = $_GET['search'] ?? '';
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = 15;
$offset = ($page - 1) * $limit;

// BUILD QUERY
$where_clause = "WHERE 1=1";
$params = [];

if(!empty($office_filter)) {
    $where_clause .= " AND ei.office = ?";
    $params[] = $office_filter;
}

if(!empty($type_filter)) {
    $where_clause .= " AND ei.type_of_equipment = ?";
    $params[] = $type_filter;
}

if(!empty($status_filter)) {
    $where_clause .= " AND ei.status = ?";
    $params[] = $status_filter;
}

if(!empty($search)) {
    $where_clause .= " AND (ei.equipment_name LIKE ? OR ei.notes LIKE ? OR ei.type_of_equipment LIKE ?)";
    $search_param = "%$search%";
    for($i=0; $i<3; $i++) $params[] = $search_param;
}

// GET TOTAL COUNT
$count_sql = "SELECT COUNT(*) as total FROM equipment_inventory ei $where_clause";
$count_stmt = $db->prepare($count_sql);
$count_stmt->execute($params);
$total_items = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
$total_pages = ceil($total_items / $limit);

// GET EQUIPMENT
$sql = "SELECT ei.*, 
        CONCAT(u.last_name, ', ', u.first_name) as created_by_name
        FROM equipment_inventory ei 
        LEFT JOIN users u ON ei.created_by = u.id 
        $where_clause 
        ORDER BY ei.date_of_inventory DESC, ei.equipment_name ASC 
        LIMIT ? OFFSET ?";
$stmt = $db->prepare($sql);

$param_index = 1;
foreach($params as $param) {
    $stmt->bindValue($param_index, $param, PDO::PARAM_STR);
    $param_index++;
}
$stmt->bindValue($param_index, $limit, PDO::PARAM_INT);
$param_index++;
$stmt->bindValue($param_index, $offset, PDO::PARAM_INT);
$stmt->execute();
$equipment_list = $stmt->fetchAll(PDO::FETCH_ASSOC);

// GET STATISTICS - Dynamic based on office filter
$stats_where = "WHERE 1=1";
$stats_params = [];

if(!empty($office_filter)) {
    $stats_where .= " AND office = ?";
    $stats_params[] = $office_filter;
}

$stats_sql = "SELECT 
    COUNT(*) as total_items,
    COALESCE(SUM(quantity), 0) as total_quantity,
    COALESCE(SUM(CASE WHEN status = 'In Use' THEN quantity ELSE 0 END), 0) as in_use,
    COALESCE(SUM(CASE WHEN status = 'Available' THEN quantity ELSE 0 END), 0) as available,
    COALESCE(SUM(CASE WHEN status = 'Defective' THEN quantity ELSE 0 END), 0) as defective
    FROM equipment_inventory 
    $stats_where";

$stats_stmt = $db->prepare($stats_sql);
$stats_stmt->execute($stats_params);
$stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);

// Ensure all values are integers (fallback in case COALESCE doesn't work)
$stats['total_items'] = (int)($stats['total_items'] ?? 0);
$stats['total_quantity'] = (int)($stats['total_quantity'] ?? 0);
$stats['in_use'] = (int)($stats['in_use'] ?? 0);
$stats['available'] = (int)($stats['available'] ?? 0);
$stats['defective'] = (int)($stats['defective'] ?? 0);

// GET EDIT ITEM
$edit_item = null;
if(isset($_GET['edit'])) {
    $stmt = $db->prepare("SELECT * FROM equipment_inventory WHERE id = ?");
    $stmt->execute([$_GET['edit']]);
    $edit_item = $stmt->fetch(PDO::FETCH_ASSOC);
}

// SESSION MESSAGES
if(isset($_SESSION['success'])) {
    $success = $_SESSION['success'];
    unset($_SESSION['success']);
}

require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebar.php';
?>

<!-- MAIN CONTENT -->
<div class="lg:ml-72 min-h-screen bg-gray-50 p-8 md:p-10 lg:p-12">
    
    <!-- HEADER -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-5 mb-8">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">Equipment Inventory</h1>
            <p class="text-base lg:text-lg text-gray-600 mt-2 font-medium">
                <?php echo number_format((int)$stats['total_quantity']); ?> total equipment pieces
                <?php if(!empty($office_filter)): ?>
                    <span class="ml-2 px-3 py-1 rounded-full text-sm font-bold <?php echo $office_filter == 'Camerino' ? 'bg-indigo-100 text-indigo-800' : 'bg-purple-100 text-purple-800'; ?>">
                        <?php echo $office_filter; ?> Office
                    </span>
                <?php endif; ?>
            </p>
        </div>
        
        <!-- BUTTONS -->
        <div class="grid grid-cols-2 sm:flex gap-2 sm:gap-3">
            <!-- View History -->
            <a href="equipment_history.php" class="px-3 py-3 sm:px-6 sm:py-3 md:px-8 md:py-4 bg-indigo-600 text-white rounded-xl text-xs sm:text-sm md:text-base font-semibold hover:bg-indigo-700 transition-colors shadow-lg shadow-indigo-600/20 flex flex-col sm:flex-row items-center justify-center gap-1 sm:gap-2">
                <i class="fas fa-history text-lg sm:text-lg"></i>
                <span class="text-center">View History</span>
            </a>
            
            <!-- Add New Equipment -->
            <button onclick="openAddModal()" 
                    class="px-3 py-3 sm:px-6 sm:py-3 md:px-8 md:py-4 bg-[#1e7b4b] text-white rounded-xl text-xs sm:text-sm md:text-base font-semibold hover:bg-[#0c4a2e] transition-colors shadow-lg shadow-[#1e7b4b]/20 flex flex-col sm:flex-row items-center justify-center gap-1 sm:gap-2">
                <i class="fas fa-plus-circle text-lg sm:text-lg"></i>
                <span class="text-center">Add New Equipment</span>
            </button>
        </div>
    </div>

    <!-- STATISTICS CARDS -->
    <div class="grid grid-cols-2 md:grid-cols-5 gap-4 mb-8">
        <div class="bg-white rounded-xl border-2 border-gray-200 p-5 shadow-sm">
            <div class="text-3xl font-bold text-gray-900"><?php echo (int)$stats['total_items']; ?></div>
            <div class="text-base text-gray-600 mt-1">Total Items</div>
        </div>
        <div class="bg-white rounded-xl border-2 border-gray-200 p-5 shadow-sm">
            <div class="text-3xl font-bold text-blue-600"><?php echo number_format((int)$stats['total_quantity']); ?></div>
            <div class="text-base text-gray-600 mt-1">Total Quantity</div>
        </div>
        <div class="bg-white rounded-xl border-2 border-emerald-200 p-5 shadow-sm">
            <div class="text-3xl font-bold text-emerald-600"><?php echo number_format((int)$stats['available']); ?></div>
            <div class="text-base text-gray-600 mt-1">Available</div>
        </div>
        <div class="bg-white rounded-xl border-2 border-blue-200 p-5 shadow-sm">
            <div class="text-3xl font-bold text-blue-600"><?php echo number_format((int)$stats['in_use']); ?></div>
            <div class="text-base text-gray-600 mt-1">In Use</div>
        </div>
        <div class="bg-white rounded-xl border-2 border-rose-200 p-5 shadow-sm">
            <div class="text-3xl font-bold text-rose-600"><?php echo number_format((int)$stats['defective']); ?></div>
            <div class="text-base text-gray-600 mt-1">Defective</div>
        </div>
    </div>

    <!-- OFFICE TABS -->
    <!-- <div class="flex flex-wrap items-center gap-2 mb-6">
        <a href="?office=&status=<?php echo $status_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-6 py-3 rounded-full text-base font-bold transition-all border-2 <?php echo empty($office_filter) ? 'bg-[#1e7b4b] text-white border-[#1e7b4b]' : 'border-gray-300 text-gray-700 hover:bg-gray-100'; ?>">
            All Offices
        </a>
        <a href="?office=Camerino&status=<?php echo $status_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-6 py-3 rounded-full text-base font-bold transition-all border-2 <?php echo $office_filter == 'Camerino' ? 'bg-indigo-600 text-white border-indigo-600' : 'border-gray-300 text-gray-700 hover:bg-gray-100'; ?>">
            Camerino
        </a>
        <a href="?office=Guevarra&status=<?php echo $status_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-6 py-3 rounded-full text-base font-bold transition-all border-2 <?php echo $office_filter == 'Guevarra' ? 'bg-purple-600 text-white border-purple-600' : 'border-gray-300 text-gray-700 hover:bg-gray-100'; ?>">
            Guevarra
        </a>
    </div> -->

    <!-- ERROR/SUCCESS MESSAGES -->
    <?php if(!empty($errors)): ?>
        <div class="mb-8 p-5 bg-red-50 border-2 border-red-200 text-red-800 rounded-xl text-base font-medium">
            <ul class="list-disc list-inside text-base"><?php foreach($errors as $error) echo "<li>$error</li>"; ?></ul>
        </div>
    <?php endif; ?>

    <?php if($success): ?>
        <div class="mb-8 p-5 bg-emerald-50 border-2 border-emerald-200 text-emerald-800 rounded-xl text-base font-medium">
            <?php echo $success; ?>
        </div>
    <?php endif; ?>

    <!-- SEARCH & FILTERS -->
    <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
        <div class="md:col-span-1">
            <div class="relative">
                <i class="fas fa-search absolute left-5 top-1/2 -translate-y-1/2 text-gray-500 text-xl"></i>
                <input type="text" id="searchInput" placeholder="Search equipment..." 
                    value="<?php echo htmlspecialchars($search); ?>"
                    class="w-full pl-14 pr-5 py-4 bg-white border-2 border-gray-200 rounded-xl text-lg focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all shadow-sm">
            </div>
        </div>
        <div>
            <select id="officeFilter" onchange="applyFilters()" 
                    class="w-full px-5 py-4 bg-white border-2 border-gray-200 rounded-xl text-lg appearance-none cursor-pointer focus:outline-none focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 font-medium shadow-sm">
                <option value="">All Offices</option>
                <option value="Camerino" <?php echo $office_filter == 'Camerino' ? 'selected' : ''; ?>>Camerino</option>
                <option value="Guevarra" <?php echo $office_filter == 'Guevarra' ? 'selected' : ''; ?>>Guevarra</option>
            </select>
        </div>
        <div>
            <select id="statusFilter" onchange="applyFilters()" 
                    class="w-full px-5 py-4 bg-white border-2 border-gray-200 rounded-xl text-lg appearance-none cursor-pointer focus:outline-none focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 font-medium shadow-sm">
                <option value="">All Status</option>
                <option value="Available" <?php echo $status_filter == 'Available' ? 'selected' : ''; ?>>Available</option>
                <option value="In Use" <?php echo $status_filter == 'In Use' ? 'selected' : ''; ?>>In Use</option>
                <option value="Defective" <?php echo $status_filter == 'Defective' ? 'selected' : ''; ?>>Defective</option>
                <option value="Pedestal" <?php echo $status_filter == 'Pedestal' ? 'selected' : ''; ?>>Pedestal</option>
            </select>
        </div>
        <div>
            <button onclick="resetFilters()" class="w-full px-5 py-4 bg-gray-200 hover:bg-gray-300 text-gray-700 rounded-xl text-lg font-semibold transition-colors shadow-sm">
                <i class="fas fa-redo mr-2"></i>Reset Filters
            </button>
        </div>
    </div>

    <!-- EQUIPMENT TABLE -->
    <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-lg">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr class="bg-gradient-to-r from-gray-100 to-gray-50 border-b-2 border-gray-300">
                        <th class="text-left px-6 py-5 text-base font-bold text-gray-700 uppercase tracking-wider">Equipment Name</th>
                        <th class="text-center px-6 py-5 text-base font-bold text-gray-700 uppercase tracking-wider">Quantity</th>
                        <th class="text-left px-6 py-5 text-base font-bold text-gray-700 uppercase tracking-wider">Type</th>
                        <th class="text-left px-6 py-5 text-base font-bold text-gray-700 uppercase tracking-wider">Office</th>
                        <th class="text-left px-6 py-5 text-base font-bold text-gray-700 uppercase tracking-wider">Status</th>
                        <th class="text-left px-6 py-5 text-base font-bold text-gray-700 uppercase tracking-wider">Notes</th>
                        <th class="text-right px-6 py-5 text-base font-bold text-gray-700 uppercase tracking-wider">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(empty($equipment_list)): ?>
                    <tr><td colspan="7" class="px-6 py-16 text-center bg-gray-50">
                        <i class="fas fa-box-open text-5xl text-gray-300 mb-4"></i>
                        <p class="text-xl font-semibold text-gray-700">No equipment found</p>
                        <p class="text-base text-gray-500 mt-2">Add new equipment to get started</p>
                    </td></tr>
                    <?php else: ?>
                        <?php foreach($equipment_list as $item): ?>
                        <tr class="border-b border-gray-200 hover:bg-blue-50/30 transition-colors">
                            <td class="px-6 py-5">
                                <div class="font-semibold text-gray-900 text-lg"><?php echo htmlspecialchars($item['equipment_name']); ?></div>
                            </td>
                            <td class="px-6 py-5 text-center">
                                <span class="px-4 py-2 bg-blue-100 text-blue-800 rounded-full text-xl font-bold"><?php echo $item['quantity']; ?></span>
                            </td>
                            <td class="px-6 py-5">
                                <?php if($item['type_of_equipment']): ?>
                                    <span class="text-base text-gray-700"><?php echo htmlspecialchars($item['type_of_equipment']); ?></span>
                                <?php else: ?>
                                    <span class="text-gray-400">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-6 py-5">
                                <?php if($item['office']): ?>
                                    <?php
                                    $office_colors = [
                                        'Camerino' => 'bg-indigo-100 text-indigo-800',
                                        'Guevarra' => 'bg-purple-100 text-purple-800'
                                    ];
                                    $office_class = $office_colors[$item['office']] ?? 'bg-gray-100 text-gray-800';
                                    ?>
                                    <span class="px-3 py-1.5 <?php echo $office_class; ?> rounded-full text-base font-semibold"><?php echo htmlspecialchars($item['office']); ?></span>
                                <?php else: ?>
                                    <span class="text-gray-400">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-6 py-5">
                                <?php
                                $status_colors = [
                                    'Available' => 'bg-emerald-100 text-emerald-800',
                                    'In Use' => 'bg-blue-100 text-blue-800',
                                    'Defective' => 'bg-rose-100 text-rose-800',
                                    'Pedestal' => 'bg-amber-100 text-amber-800'
                                ];
                                $stat_class = $status_colors[$item['status']] ?? 'bg-gray-100 text-gray-800';
                                ?>
                                <span class="px-3 py-1.5 <?php echo $stat_class; ?> rounded-full text-base font-semibold"><?php echo $item['status']; ?></span>
                            </td>
                            <td class="px-6 py-5">
                                <?php if($item['notes']): ?>
                                    <div class="text-sm text-gray-600 max-w-xs"><?php echo htmlspecialchars($item['notes']); ?></div>
                                <?php else: ?>
                                    <span class="text-gray-400">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-6 py-5 text-right">
                                <button onclick='openEditModal(<?php echo json_encode($item); ?>)' class="px-4 py-2 bg-amber-400 hover:bg-amber-500 text-gray-900 rounded-lg text-base font-bold mr-2">EDIT</button>
                                <button onclick="openDeleteModal(<?php echo $item['id']; ?>, '<?php echo addslashes($item['equipment_name']); ?>')" class="px-4 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-base font-bold">DELETE</button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- PAGINATION -->
    <div class="flex flex-col items-center justify-center gap-4 mt-8">
        <div class="text-base font-semibold text-gray-700">Page <?php echo $page; ?> of <?php echo $total_pages; ?> (<?php echo $total_items; ?> items)</div>
        <?php if($total_pages > 1): ?>
        <div class="flex items-center gap-2">
            <?php if($page > 1): ?>
                <a href="?page=<?php echo $page-1; ?>&office=<?php echo $office_filter; ?>&status=<?php echo $status_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">Prev</a>
            <?php else: ?>
                <span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-gray-400 bg-gray-50 cursor-not-allowed text-base font-bold">Prev</span>
            <?php endif; ?>
            
            <?php
            $start = max(1, $page - 2);
            $end = min($total_pages, $page + 2);
            
            if($start > 1) {
                echo '<a href="?page=1&office='.$office_filter.'&status='.$status_filter.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">1</a>';
                if($start > 2) echo '<span class="px-4 py-2 text-gray-500 font-bold text-lg">...</span>';
            }
            
            for($i = $start; $i <= $end; $i++): ?>
                <a href="?page=<?php echo $i; ?>&office=<?php echo $office_filter; ?>&status=<?php echo $status_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 rounded-lg text-base font-bold transition-all border-2 <?php echo $i == $page ? 'bg-[#1e7b4b] text-white border-[#1e7b4b]' : 'border-gray-300 text-gray-700 hover:bg-gray-100'; ?>"><?php echo $i; ?></a>
            <?php endfor;
            
            if($end < $total_pages) {
                if($end < $total_pages - 1) echo '<span class="px-4 py-2 text-gray-500 font-bold text-lg">...</span>';
                echo '<a href="?page='.$total_pages.'&office='.$office_filter.'&status='.$status_filter.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">'.$total_pages.'</a>';
            } ?>
            
            <?php if($page < $total_pages): ?>
                <a href="?page=<?php echo $page+1; ?>&office=<?php echo $office_filter; ?>&status=<?php echo $status_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">Next</a>
            <?php else: ?>
                <span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-gray-400 bg-gray-50 cursor-not-allowed text-base font-bold">Next</span>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- ADD EQUIPMENT MODAL -->
<div id="addModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-3xl mx-4 max-h-[90vh] overflow-y-auto shadow-2xl border-2 border-gray-200">
        <div class="flex items-center justify-between px-8 py-6 border-b-2 border-gray-200 bg-gradient-to-r from-gray-50 to-white sticky top-0">
            <h3 class="text-2xl font-bold text-gray-900">Add New Equipment</h3>
            <button onclick="closeAddModal()" class="text-gray-500 hover:text-gray-700 hover:bg-gray-100 p-2 rounded-lg"><i class="fas fa-times text-xl"></i></button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_equipment">
            <div class="p-8">
                <div class="grid grid-cols-2 gap-6">
                    <div class="col-span-2">
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Equipment Name *</label>
                        <input type="text" name="equipment_name" required class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 bg-gray-50">
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Quantity *</label>
                        <input type="number" name="quantity" required min="0" value="0" class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 bg-gray-50">
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Type of Equipment</label>
                        <input type="text" name="type_of_equipment" placeholder="e.g., Jabra (79), Mpow (8)" class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 bg-gray-50">
                        <p class="text-xs text-gray-500 mt-1">Optional - Enter brand/model details</p>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Office</label>
                        <select name="office" class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 bg-gray-50">
                            <option value="">— Not Assigned —</option>
                            <option value="Camerino">Camerino</option>
                            <option value="Guevarra">Guevarra</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Status</label>
                        <select name="status" required class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 bg-gray-50">
                            <option value="Available">Available</option>
                            <option value="In Use">In Use</option>
                            <option value="Defective">Defective</option>
                            <option value="Pedestal">Pedestal</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Date of Inventory *</label>
                        <input type="date" name="date_of_inventory" required class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 bg-gray-50" value="<?php echo date('Y-m-d'); ?>">
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Date of Check</label>
                        <input type="date" name="date_of_check" class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 bg-gray-50">
                    </div>
                    <div class="col-span-2">
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Notes</label>
                        <textarea name="notes" rows="3" class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 bg-gray-50" placeholder="Additional information about the equipment..."></textarea>
                    </div>
                </div>
            </div>
            <div class="flex justify-end gap-4 px-8 py-6 border-t-2 border-gray-200 bg-gray-50 sticky bottom-0">
                <button type="button" onclick="closeAddModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-200 rounded-xl border-2 border-gray-300">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] shadow-lg shadow-[#1e7b4b]/30"><i class="fas fa-save mr-2"></i>Save Equipment</button>
            </div>
        </form>
    </div>
</div>

<!-- EDIT MODAL -->
<div id="editModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-3xl mx-4 max-h-[90vh] overflow-y-auto shadow-2xl border-2 border-gray-200">
        <div class="flex items-center justify-between px-8 py-6 border-b-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white sticky top-0">
            <h3 class="text-2xl font-bold text-gray-900">Edit Equipment</h3>
            <button onclick="closeEditModal()" class="text-gray-500 hover:text-gray-700 hover:bg-gray-100 p-2 rounded-lg"><i class="fas fa-times text-xl"></i></button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_equipment">
            <input type="hidden" name="equipment_id" id="edit_equipment_id">
            <div class="p-8">
                <div class="grid grid-cols-2 gap-6">
                    <div class="col-span-2">
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Equipment Name *</label>
                        <input type="text" name="equipment_name" id="edit_equipment_name" required class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 bg-gray-50">
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Quantity *</label>
                        <input type="number" name="quantity" id="edit_quantity" required min="0" class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 bg-gray-50">
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Type of Equipment</label>
                        <input type="text" name="type_of_equipment" id="edit_type_of_equipment" placeholder="e.g., Jabra (79), Mpow (8)" class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 bg-gray-50">
                        <p class="text-xs text-gray-500 mt-1">Optional - Enter brand/model details</p>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Office</label>
                        <select name="office" id="edit_office" class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 bg-gray-50">
                            <option value="">— Not Assigned —</option>
                            <option value="Camerino">Camerino</option>
                            <option value="Guevarra">Guevarra</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Status</label>
                        <select name="status" id="edit_status" required class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 bg-gray-50">
                            <option value="Available">Available</option>
                            <option value="In Use">In Use</option>
                            <option value="Defective">Defective</option>
                            <option value="Pedestal">Pedestal</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Date of Inventory *</label>
                        <input type="date" name="date_of_inventory" id="edit_date_of_inventory" required class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 bg-gray-50">
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Date of Check</label>
                        <input type="date" name="date_of_check" id="edit_date_of_check" class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 bg-gray-50">
                    </div>
                    <div class="col-span-2">
                        <label class="block text-base font-bold text-gray-700 mb-2 uppercase tracking-wider">Notes</label>
                        <textarea name="notes" id="edit_notes" rows="3" class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 bg-gray-50"></textarea>
                    </div>
                </div>
            </div>
            <div class="flex justify-end gap-4 px-8 py-6 border-t-2 border-gray-200 bg-amber-50/30 sticky bottom-0">
                <button type="button" onclick="closeEditModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-200 rounded-xl border-2 border-gray-300">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-amber-500 text-gray-900 rounded-xl text-base font-bold hover:bg-amber-600 shadow-lg shadow-amber-500/30 border-2 border-amber-400"><i class="fas fa-save mr-2"></i>Update Equipment</button>
            </div>
        </form>
    </div>
</div>

<!-- DELETE CONFIRMATION MODAL -->
<div id="deleteModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md mx-4 shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-6 border-b-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <h3 class="text-2xl font-bold text-gray-900">Delete Equipment</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200 shadow-lg">
                <i class="fas fa-trash-alt text-3xl text-rose-600"></i>
            </div>
            <p class="text-xl font-bold text-gray-900 mb-3">Are you sure?</p>
            <p class="text-base text-gray-700 mb-2 font-medium">You are about to delete:</p>
            <p class="text-lg font-extrabold text-rose-700 mb-2 bg-rose-50 p-3 rounded-xl border-2 border-rose-200" id="delete_item_name"></p>
            <p class="text-sm text-gray-600 mt-4 font-medium bg-gray-100 p-3 rounded-xl">This action cannot be undone</p>
        </div>
        <div class="flex justify-end gap-4 px-8 py-6 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button onclick="closeDeleteModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-200 rounded-xl border-2 border-gray-300">Cancel</button>
            <form method="POST" class="inline">
                <input type="hidden" name="delete_id" id="delete_id">
                <button type="submit" class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 shadow-lg shadow-rose-600/30 border-2 border-rose-500">
                    <i class="fas fa-trash-alt mr-2"></i>Delete Equipment
                </button>
            </form>
        </div>
    </div>
</div>

<script>
let searchTimeout;
const searchInput = document.getElementById('searchInput');
if(searchInput) {
    searchInput.addEventListener('input', function() {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(() => {
            const url = new URL(window.location.href);
            url.searchParams.set('search', this.value);
            url.searchParams.set('page', '1');
            window.location.href = url.toString();
        }, 500);
    });
}

function applyFilters() {
    const url = new URL(window.location.href);
    url.searchParams.set('search', document.getElementById('searchInput').value);
    url.searchParams.set('office', document.getElementById('officeFilter').value);
    url.searchParams.set('status', document.getElementById('statusFilter').value);
    url.searchParams.set('page', '1');
    window.location.href = url.toString();
}

function resetFilters() {
    window.location.href = 'equipments.php';
}

function openAddModal() { 
    document.getElementById('addModal').classList.remove('hidden'); 
    document.body.style.overflow = 'hidden'; 
}

function closeAddModal() { 
    document.getElementById('addModal').classList.add('hidden'); 
    document.body.style.overflow = 'auto'; 
}

function openEditModal(item) {
    document.getElementById('edit_equipment_id').value = item.id;
    document.getElementById('edit_equipment_name').value = item.equipment_name;
    document.getElementById('edit_quantity').value = item.quantity;
    document.getElementById('edit_type_of_equipment').value = item.type_of_equipment || '';
    document.getElementById('edit_office').value = item.office || '';
    document.getElementById('edit_status').value = item.status;
    document.getElementById('edit_date_of_inventory').value = item.date_of_inventory;
    document.getElementById('edit_date_of_check').value = item.date_of_check || '';
    document.getElementById('edit_notes').value = item.notes || '';
    document.getElementById('editModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}

function closeEditModal() { 
    document.getElementById('editModal').classList.add('hidden'); 
    document.body.style.overflow = 'auto'; 
}

function openDeleteModal(id, name) {
    document.getElementById('delete_item_name').innerText = name;
    document.getElementById('delete_id').value = id;
    document.getElementById('deleteModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}

function closeDeleteModal() { 
    document.getElementById('deleteModal').classList.add('hidden'); 
    document.body.style.overflow = 'auto'; 
}

window.addEventListener('click', function(e) { 
    if(e.target.classList.contains('fixed')) { 
        closeAddModal(); 
        closeEditModal(); 
        closeDeleteModal(); 
    } 
});

document.addEventListener('keydown', function(e) { 
    if(e.key === 'Escape') { 
        closeAddModal(); 
        closeEditModal(); 
        closeDeleteModal(); 
    } 
});

<?php if($edit_item): ?> 
window.addEventListener('load', function() { 
    openEditModal(<?php echo json_encode($edit_item); ?>); 
}); 
<?php endif; ?>
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>