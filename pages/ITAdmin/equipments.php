<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

$db = (new Database())->getConnection();
$current_user_id = $_SESSION['user_id'];

$equipment_types_stmt = $db->query("SELECT DISTINCT type_of_equipment FROM equipment_inventory WHERE type_of_equipment IS NOT NULL ORDER BY type_of_equipment ASC");
$equipment_types = $equipment_types_stmt->fetchAll(PDO::FETCH_COLUMN);

$default_types = [
    'Display Equipment','Input Device','Audio Device','Video Device',
    'Cable/Connector','Network Equipment','Storage Device','Memory Module',
    'Hardware Component','Network Device','Network Component','Accessory','Computer Hardware'
];
$equipment_types = array_unique(array_merge($default_types, $equipment_types));
sort($equipment_types);

$errors = [];
$success = '';

// HANDLE DELETE
if(isset($_POST['delete_id'])) {
    $id = $_POST['delete_id'];
    $stmt = $db->prepare("SELECT equipment_name, quantity FROM equipment_inventory WHERE id = ?");
    $stmt->execute([$id]);
    $equipment = $stmt->fetch(PDO::FETCH_ASSOC);
    if($equipment) {
        $history_stmt = $db->prepare("INSERT INTO equipment_history (equipment_id, equipment_name, quantity_before, quantity_after, action, changed_by, notes) VALUES (?, ?, ?, 0, 'DELETED', ?, 'Equipment deleted')");
        $history_stmt->execute([$id, $equipment['equipment_name'], $equipment['quantity'], $current_user_id]);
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
        $equipment_to_add = [];
        if (isset($_POST['equipment']) && is_array($_POST['equipment'])) {
            $equipment_to_add = $_POST['equipment'];
        } else {
            $equipment_to_add[] = [
                'equipment_name'      => trim($_POST['equipment_name'] ?? ''),
                'quantity'            => (int)($_POST['quantity'] ?? 0),
                'quantity_available'  => (int)($_POST['quantity_available'] ?? 0),
                'quantity_in_use'     => (int)($_POST['quantity_in_use'] ?? 0),
                'quantity_defective'  => (int)($_POST['quantity_defective'] ?? 0),
                'quantity_in_pedestal'=> (int)($_POST['quantity_in_pedestal'] ?? 0),
                'quantity_not_used'   => (int)($_POST['quantity_not_used'] ?? 0),
                'date_of_inventory'   => $_POST['date_of_inventory'] ?? '',
                'date_of_check'       => !empty($_POST['date_of_check']) ? $_POST['date_of_check'] : null,
                'type_of_equipment'   => trim($_POST['type_of_equipment'] ?? ''),
                'office'              => !empty($_POST['office']) ? $_POST['office'] : null,
                'notes'               => trim($_POST['notes'] ?? ''),
                'equipment_id'        => $_POST['equipment_id'] ?? ''
            ];
        }

        $all_errors = [];
        $success_count = 0;

        foreach ($equipment_to_add as $index => $eq) {
            $item_errors = [];
            $n     = $index + 1;
            $qty   = (int)$eq['quantity'];
            $avail = (int)$eq['quantity_available'];
            $inuse = (int)$eq['quantity_in_use'];
            $def   = (int)$eq['quantity_defective'];
            $ped   = (int)$eq['quantity_in_pedestal'];
            $nused = (int)$eq['quantity_not_used'];

            if(empty($eq['equipment_name']))  $item_errors[] = "Equipment $n: Name is required";
            if($qty < 0)                       $item_errors[] = "Equipment $n: Quantity cannot be negative";
            if(empty($eq['date_of_inventory']))$item_errors[] = "Equipment $n: Date of inventory is required";

            $sum = $avail + $inuse + $def + $ped + $nused;
            if($sum != $qty) $item_errors[] = "Equipment $n: Status quantities ($sum) must equal total quantity ($qty)";

            if (!empty($item_errors)) { $all_errors = array_merge($all_errors, $item_errors); continue; }

            if(!empty($eq['equipment_id'])) {
                $old_stmt = $db->prepare("SELECT quantity FROM equipment_inventory WHERE id = ?");
                $old_stmt->execute([$eq['equipment_id']]);
                $old_qty = $old_stmt->fetch(PDO::FETCH_ASSOC)['quantity'];

                $stmt = $db->prepare("UPDATE equipment_inventory SET equipment_name=?,quantity=?,quantity_available=?,quantity_in_use=?,quantity_defective=?,quantity_in_pedestal=?,quantity_not_used=?,date_of_inventory=?,date_of_check=?,type_of_equipment=?,office=?,notes=? WHERE id=?");
                $stmt->execute([$eq['equipment_name'],$qty,$avail,$inuse,$def,$ped,$nused,$eq['date_of_inventory'],$eq['date_of_check'],$eq['type_of_equipment'],$eq['office'],$eq['notes'],$eq['equipment_id']]);

                if($old_qty != $qty) {
                    $h = $db->prepare("INSERT INTO equipment_history (equipment_id,equipment_name,quantity_before,quantity_after,action,changed_by,notes) VALUES (?,?,?,?,'UPDATED',?,?)");
                    $h->execute([$eq['equipment_id'],$eq['equipment_name'],$old_qty,$qty,$current_user_id,"Quantity updated from $old_qty to $qty"]);
                }
            } else {
                $stmt = $db->prepare("INSERT INTO equipment_inventory (equipment_name,quantity,quantity_available,quantity_in_use,quantity_defective,quantity_in_pedestal,quantity_not_used,date_of_inventory,date_of_check,type_of_equipment,office,notes,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
                $stmt->execute([$eq['equipment_name'],$qty,$avail,$inuse,$def,$ped,$nused,$eq['date_of_inventory'],$eq['date_of_check'],$eq['type_of_equipment'],$eq['office'],$eq['notes'],$current_user_id]);
                $new_id = $db->lastInsertId();
                $h = $db->prepare("INSERT INTO equipment_history (equipment_id,equipment_name,quantity_before,quantity_after,action,changed_by,notes) VALUES (?,?,0,?,'CREATED',?,?)");
                $h->execute([$new_id,$eq['equipment_name'],$qty,$current_user_id,"New equipment added"]);
            }
            $success_count++;
        }

        if ($success_count > 0) {
            $_SESSION['success'] = isset($_POST['equipment_id']) && !empty($_POST['equipment_id'])
                ? 'Equipment updated successfully'
                : ($success_count > 1 ? "$success_count equipment items created successfully" : 'Equipment added successfully');
        }
        if (!empty($all_errors)) { $errors = $all_errors; }
        else { header("Location: equipments.php"); exit(); }
    }
}

// FILTERS
$office_filter  = $_GET['office'] ?? '';
$type_filter    = $_GET['type'] ?? '';
$status_filter  = $_GET['status'] ?? '';
$search         = $_GET['search'] ?? '';
$page           = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit          = 10;
$offset         = ($page - 1) * $limit;

$where_clause = "WHERE 1=1";
$params = [];
if(!empty($office_filter)) { $where_clause .= " AND ei.office = ?"; $params[] = $office_filter; }
if(!empty($type_filter))   { $where_clause .= " AND ei.type_of_equipment = ?"; $params[] = $type_filter; }
if(!empty($status_filter)) {
    if($status_filter == 'Available')   $where_clause .= " AND ei.quantity_available > 0";
    elseif($status_filter == 'In Use')  $where_clause .= " AND ei.quantity_in_use > 0";
    elseif($status_filter == 'Defective') $where_clause .= " AND ei.quantity_defective > 0";
    elseif($status_filter == 'In Pedestal') $where_clause .= " AND ei.quantity_in_pedestal > 0";
    elseif($status_filter == 'Not Used') $where_clause .= " AND ei.quantity_not_used > 0";
}
if(!empty($search)) {
    $where_clause .= " AND (ei.equipment_name LIKE ? OR ei.notes LIKE ? OR ei.type_of_equipment LIKE ?)";
    $sp = "%$search%"; $params[] = $sp; $params[] = $sp; $params[] = $sp;
}

$count_stmt = $db->prepare("SELECT COUNT(*) as total FROM equipment_inventory ei $where_clause");
$count_stmt->execute($params);
$total_items = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
$total_pages = ceil($total_items / $limit);

$sql = "SELECT ei.* FROM equipment_inventory ei $where_clause ORDER BY ei.date_of_inventory DESC, ei.equipment_name ASC LIMIT ? OFFSET ?";
$stmt = $db->prepare($sql);
$pi = 1;
foreach($params as $p) { $stmt->bindValue($pi, $p, PDO::PARAM_STR); $pi++; }
$stmt->bindValue($pi, $limit, PDO::PARAM_INT); $pi++;
$stmt->bindValue($pi, $offset, PDO::PARAM_INT);
$stmt->execute();
$equipment_list = $stmt->fetchAll(PDO::FETCH_ASSOC);

$edit_item = null;
if(isset($_GET['edit'])) {
    $stmt = $db->prepare("SELECT * FROM equipment_inventory WHERE id = ?");
    $stmt->execute([$_GET['edit']]);
    $edit_item = $stmt->fetch(PDO::FETCH_ASSOC);
}

if(isset($_SESSION['success'])) { $success = $_SESSION['success']; unset($_SESSION['success']); }

// Current user
$stmt = $db->prepare("SELECT profile_image, first_name, last_name, email, role FROM users WHERE id = ?");
$stmt->execute([$current_user_id]);
$current_user = $stmt->fetch(PDO::FETCH_ASSOC);
$user_name    = $current_user['first_name'] . ' ' . $current_user['last_name'];
$first_letter = strtoupper(substr($current_user['first_name'], 0, 1));
$role         = $current_user['role'];

require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebar.php';
?>

<div class="lg:ml-72 min-h-screen bg-gray-50 p-6 md:p-8 lg:p-10">

    <!-- ══════════════════════ HEADER ══════════════════════ -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-8 pb-6 border-b-2 border-gray-200">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">Equipment Inventory</h1>
            <p class="text-lg text-gray-600 mt-1 font-medium">Manage and track all equipment items
                <?php if(!empty($office_filter)): ?>
                    — <span class="font-bold <?php echo $office_filter=='Camerino' ? 'text-indigo-700' : 'text-rose-700'; ?>"><?php echo $office_filter; ?> Office</span>
                <?php endif; ?>
            </p>
        </div>
        
        <div class="ml-auto flex items-end gap-3">
            <!-- View History button -->
            <a href="equipment_history.php"
               class="px-5 py-3 bg-indigo-600 text-white rounded-xl text-m font-bold hover:bg-indigo-700 transition-colors shadow-md flex items-center gap-2 border-2 border-indigo-700">
                <i class="fas fa-history"></i> View History
            </a>
            <button onclick="openAddModal()"
                    class="px-5 py-3 bg-[#1e7b4b] text-white rounded-xl text-m font-bold hover:bg-[#0c4a2e] transition-colors shadow-md flex items-center gap-2 border-2 border-[#165c38]">
                <i class="fas fa-plus"></i> Add Equipment
            </button>
        </div>
    </div>

    <!-- ══════════════════════ ALERTS ══════════════════════ -->
    <?php if(!empty($errors)): ?>
    <div class="mb-6 p-4 bg-red-50 border-2 border-red-300 text-red-800 rounded-xl text-m font-semibold flex items-start gap-3">
        <i class="fas fa-exclamation-circle text-red-500 text-lg mt-0.5"></i>
        <ul class="list-disc list-inside"><?php foreach($errors as $e) echo "<li>$e</li>"; ?></ul>
    </div>
    <?php endif; ?>
    <?php if($success): ?>
    <div class="mb-6 p-4 bg-emerald-50 border-2 border-emerald-300 text-emerald-800 rounded-xl text-m font-semibold flex items-center gap-3">
        <i class="fas fa-check-circle text-emerald-500 text-lg"></i><?php echo $success; ?>
    </div>
    <?php endif; ?>

    <!-- ══════════════════════ FILTERS ══════════════════════ -->
    <div class="flex flex-wrap items-end justify-between gap-4 mb-5">
        <!-- Left: filters -->
        <div class="flex flex-wrap items-end gap-4">
            <!-- Search -->
            <div class="w-64">
                <label class="block text-m font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Search</label>
                <div class="relative">
                    <i class="fas fa-search absolute left-4 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                    <input type="text" id="searchInput" placeholder="Search equipment..."
                           value="<?php echo htmlspecialchars($search); ?>"
                           class="w-full pl-11 pr-4 py-3 bg-white border-2 border-gray-300 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all hover:border-gray-400">
                </div>
            </div>
            <!-- Office -->
            <div class="w-44">
                <label class="block text-m font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Office</label>
                <div class="relative">
                    <select id="officeFilter" onchange="applyFilters()"
                            class="w-full px-4 py-3 pr-10 bg-white border-2 border-gray-300 rounded-xl text-m font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                        <option value="">All Offices</option>
                        <option value="Camerino" <?php echo $office_filter=='Camerino' ? 'selected' : ''; ?>>Camerino</option>
                        <option value="Guevarra" <?php echo $office_filter=='Guevarra' ? 'selected' : ''; ?>>Guevarra</option>
                    </select>
                    <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
                </div>
            </div>
            <!-- Status -->
            <div class="w-44">
                <label class="block text-m font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Status</label>
                <div class="relative">
                    <select id="statusFilter" onchange="applyFilters()"
                            class="w-full px-4 py-3 pr-10 bg-white border-2 border-gray-300 rounded-xl text-m font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                        <option value="">All Status</option>
                        <option value="Available"   <?php echo $status_filter=='Available'   ? 'selected' : ''; ?>>Available</option>
                        <option value="In Use"       <?php echo $status_filter=='In Use'       ? 'selected' : ''; ?>>In Use</option>
                        <option value="Defective"    <?php echo $status_filter=='Defective'    ? 'selected' : ''; ?>>Defective</option>
                        <option value="In Pedestal"  <?php echo $status_filter=='In Pedestal'  ? 'selected' : ''; ?>>In Pedestal</option>
                        <option value="Not Used"     <?php echo $status_filter=='Not Used'     ? 'selected' : ''; ?>>Not Used</option>
                    </select>
                    <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
                </div>
            </div>
        </div>

        <!-- Right: Dynamic total count + View History -->
        <div class="flex items-end gap-3 pb-0.5">
            <!-- Dynamic total count badge -->
            <div class="flex items-center gap-3 bg-white border-2 border-gray-200 rounded-xl px-5 py-3 shadow-md">
                <div class="w-10 h-10 bg-[#1e7b4b]/10 rounded-lg flex items-center justify-center border border-[#1e7b4b]/20">
                    <i class="fas fa-boxes text-[#1e7b4b] text-lg"></i>
                </div>
                <div>
                    <p class="text-m font-bold text-gray-500 uppercase tracking-wider leading-none mb-1">Showing</p>
                    <p class="text-xl font-bold text-gray-900 leading-none">
                        <span id="dynamicTotalCount"><?php echo $total_items; ?></span>
                        <span class="text-m font-semibold text-gray-500 ml-1"><?php echo ($total_items == 1) ? 'item' : 'items'; ?></span>
                    </p>
                </div>
            </div>
        </div>
    </div>

    <!-- ══════════════════════ TABLE ══════════════════════ -->
    <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-lg">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr class="bg-gray-100 border-b-2 border-gray-300">
                        <th class="text-center px-4 py-4 text-m font-bold text-gray-600 uppercase tracking-wider w-12">#</th>
                        <th class="text-left px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Equipment Name</th>
                        <th class="text-center px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Total Qty</th>
                        <th class="text-left px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Status Breakdown</th>
                        <th class="text-left px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Type</th>
                        <th class="text-left px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Office</th>
                        <th class="text-right px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(empty($equipment_list)): ?>
                    <tr>
                        <td colspan="7" class="px-6 py-16 text-center bg-gray-50">
                            <i class="fas fa-box-open text-xl text-gray-300 mb-4 block"></i>
                            <p class="text-lg font-bold text-gray-700">No equipment found</p>
                            <p class="text-m text-gray-500 mt-1">Try adjusting your filters or add new equipment</p>
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php $counter = $offset + 1; foreach($equipment_list as $item): ?>
                        <tr class="border-b border-gray-200 hover:bg-blue-50/30 transition-colors">
                            <!-- # -->
                            <td class="px-4 py-4 text-center">
                                <span class="text-m font-bold text-gray-400"><?php echo $counter++; ?></span>
                            </td>
                            <!-- Name -->
                            <td class="px-5 py-4">
                                <div class="font-bold text-gray-900 text-m leading-snug"><?php echo htmlspecialchars($item['equipment_name']); ?></div>
                            </td>
                            <!-- Total Qty -->
                            <td class="px-5 py-4 text-center">
                                <span class="px-3 py-1 bg-blue-100 text-blue-800 border border-blue-300 rounded-full text-m font-bold"><?php echo $item['quantity']; ?></span>
                            </td>
                            <!-- Status breakdown -->
                            <td class="px-5 py-4">
                                <div class="flex flex-col gap-1.5">
                                    <?php if($item['quantity_available'] > 0): ?>
                                    <div class="flex items-center justify-between gap-3">
                                        <span class="text-m text-gray-600 font-medium">Available:</span>
                                        <span class="px-2.5 py-0.5 bg-emerald-100 text-emerald-800 border border-emerald-300 rounded-full text-m font-bold"><?php echo $item['quantity_available']; ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if($item['quantity_in_use'] > 0): ?>
                                    <div class="flex items-center justify-between gap-3">
                                        <span class="text-m text-gray-600 font-medium">In Use:</span>
                                        <span class="px-2.5 py-0.5 bg-sky-100 text-sky-800 border border-sky-300 rounded-full text-m font-bold"><?php echo $item['quantity_in_use']; ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if($item['quantity_defective'] > 0): ?>
                                    <div class="flex items-center justify-between gap-3">
                                        <span class="text-m text-gray-600 font-medium">Defective:</span>
                                        <span class="px-2.5 py-0.5 bg-rose-100 text-rose-800 border border-rose-300 rounded-full text-m font-bold"><?php echo $item['quantity_defective']; ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if($item['quantity_in_pedestal'] > 0): ?>
                                    <div class="flex items-center justify-between gap-3">
                                        <span class="text-m text-gray-600 font-medium">In Pedestal:</span>
                                        <span class="px-2.5 py-0.5 bg-indigo-100 text-indigo-800 border border-indigo-300 rounded-full text-m font-bold"><?php echo $item['quantity_in_pedestal']; ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <?php if($item['quantity_not_used'] > 0): ?>
                                    <div class="flex items-center justify-between gap-3">
                                        <span class="text-m text-gray-600 font-medium">Not Used:</span>
                                        <span class="px-2.5 py-0.5 bg-gray-200 text-gray-700 border border-gray-300 rounded-full text-m font-bold"><?php echo $item['quantity_not_used']; ?></span>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <!-- Type -->
                            <td class="px-5 py-4">
                                <?php if($item['type_of_equipment']): ?>
                                    <span class="text-m text-gray-700 font-medium"><?php echo htmlspecialchars($item['type_of_equipment']); ?></span>
                                <?php else: ?>
                                    <span class="text-m text-gray-400 italic">—</span>
                                <?php endif; ?>
                            </td>
                            <!-- Office -->
                            <td class="px-5 py-4">
                                <?php if($item['office']): ?>
                                    <?php $oc = $item['office']=='Camerino' ? 'bg-indigo-100 text-indigo-800 border-indigo-300' : 'bg-rose-100 text-rose-800 border-rose-300'; ?>
                                    <span class="px-3 py-1 <?php echo $oc; ?> rounded-full text-m font-bold border"><?php echo htmlspecialchars($item['office']); ?></span>
                                <?php else: ?>
                                    <span class="px-3 py-1 bg-amber-100 text-amber-800 border border-amber-300 rounded-full text-m font-bold">Unassigned</span>
                                <?php endif; ?>
                            </td>
                            <!-- Actions -->
                            <td class="px-5 py-4 text-right whitespace-nowrap">
                                <button onclick='openEditModal(<?php echo json_encode($item); ?>)'
                                        class="px-3.5 py-2 bg-amber-400 hover:bg-amber-500 text-gray-900 rounded-lg text-m font-bold transition-colors mr-1.5 inline-flex items-center gap-1.5 border border-amber-500 shadow-sm">
                                    <i class="fas fa-edit"></i>EDIT
                                </button>
                                <button onclick="openDeleteModal(<?php echo $item['id']; ?>, '<?php echo addslashes($item['equipment_name']); ?>')"
                                        class="px-3.5 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-m font-bold transition-colors inline-flex items-center gap-1.5 border border-rose-700 shadow-sm">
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

    <!-- ══════════════════════ PAGINATION ══════════════════════ -->
    <?php if($total_pages > 1): ?>
    <div class="flex flex-col items-center justify-center gap-3 mt-6">
        <p class="text-m font-semibold text-gray-600">Page <?php echo $page; ?> of <?php echo $total_pages; ?> (<?php echo $total_items; ?> items)</p>
        <div class="flex items-center gap-2">
            <?php if($page > 1): ?>
                <a href="?page=<?php echo $page-1; ?>&office=<?php echo $office_filter; ?>&status=<?php echo $status_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m text-gray-700 hover:bg-gray-100 font-bold">Prev</a>
            <?php else: ?>
                <span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-m text-gray-400 bg-gray-50 cursor-not-allowed font-bold">Prev</span>
            <?php endif; ?>
            <?php
            $start = max(1, $page - 2); $end = min($total_pages, $page + 2);
            if($start > 1) { echo '<a href="?page=1&office='.$office_filter.'&status='.$status_filter.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m text-gray-700 hover:bg-gray-100 font-bold">1</a>'; if($start > 2) echo '<span class="text-gray-400 font-bold px-1">...</span>'; }
            for($i=$start; $i<=$end; $i++): ?>
                <a href="?page=<?php echo $i; ?>&office=<?php echo $office_filter; ?>&status=<?php echo $status_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 rounded-lg text-m font-bold transition-all border-2 <?php echo $i==$page ? 'bg-[#1e7b4b] text-white border-[#1e7b4b]' : 'border-gray-300 text-gray-700 hover:bg-gray-100'; ?>"><?php echo $i; ?></a>
            <?php endfor;
            if($end < $total_pages) { if($end < $total_pages-1) echo '<span class="text-gray-400 font-bold px-1">...</span>'; echo '<a href="?page='.$total_pages.'&office='.$office_filter.'&status='.$status_filter.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m text-gray-700 hover:bg-gray-100 font-bold">'.$total_pages.'</a>'; } ?>
            <?php if($page < $total_pages): ?>
                <a href="?page=<?php echo $page+1; ?>&office=<?php echo $office_filter; ?>&status=<?php echo $status_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m text-gray-700 hover:bg-gray-100 font-bold">Next</a>
            <?php else: ?>
                <span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-m text-gray-400 bg-gray-50 cursor-not-allowed font-bold">Next</span>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>


<!-- ══════════════════════════════════════════════════════════
     ADD MODAL
══════════════════════════════════════════════════════════ -->
<div id="addModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-4xl max-h-[92vh] flex flex-col shadow-2xl border-2 border-gray-200 modal-draggable">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white sticky top-0 z-10 modal-header cursor-move flex-shrink-0">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-lg font-bold text-gray-900">Add New Equipment</h3>
                    <p class="text-m text-gray-500 mt-0.5 font-medium">Fill in the details for each equipment item</p>
                </div>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="minimizeModal('addModal','Add New Equipment')"
                            class="text-gray-500 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors font-black text-xl leading-none px-3" title="Minimize">−</button>
                    <button type="button" onclick="closeAddModal()"
                            class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors" title="Close">
                        <i class="fas fa-times text-lg"></i>
                    </button>
                </div>
            </div>
        </div>
        <!-- Tabs -->
        <div id="tabsNav" class="flex items-center gap-2 px-8 py-3 bg-gray-50 border-b border-gray-200 overflow-x-auto flex-shrink-0"></div>
        <form method="POST" id="addEquipmentForm" class="flex-1 flex flex-col overflow-hidden">
            <input type="hidden" name="action" value="save_equipment">
            <div id="tabsContent" class="flex-1 overflow-y-auto p-8"></div>
            <div class="flex justify-between items-center gap-4 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white flex-shrink-0">
                <button type="button" onclick="addAnotherEquipment()"
                        class="px-5 py-3 bg-blue-500 text-white rounded-xl text-m font-bold hover:bg-blue-600 transition-colors shadow-md flex items-center gap-2 border-2 border-blue-600">
                    <i class="fas fa-plus"></i> Add Another
                </button>
                <div class="flex gap-3">
                    <button type="button" onclick="closeAddModal()"
                            class="px-5 py-3 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                    <button type="submit"
                            class="px-5 py-3 bg-[#1e7b4b] text-white rounded-xl text-m font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg border-2 border-[#165c38] flex items-center gap-2">
                        <i class="fas fa-save"></i>Save All
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     EDIT MODAL
══════════════════════════════════════════════════════════ -->
<div id="editModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-3xl max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200 modal-draggable">
        <div class="px-8 py-5 border-b-2 border-amber-200 bg-gradient-to-r from-amber-50 to-white sticky top-0 z-10 modal-header cursor-move">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-lg font-bold text-gray-900">Edit Equipment</h3>
                    <p id="editEquipmentSubtitle" class="text-m text-gray-500 mt-0.5 font-medium"></p>
                </div>
                <div class="flex items-center gap-2">
                    <button id="editMinimizeBtn" type="button"
                            class="text-amber-700 hover:text-amber-900 p-2 hover:bg-amber-100 rounded-lg transition-colors font-black text-xl leading-none px-3" title="Minimize">−</button>
                    <button type="button" onclick="closeEditModal()"
                            class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors" title="Close">
                        <i class="fas fa-times text-lg"></i>
                    </button>
                </div>
            </div>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_equipment">
            <input type="hidden" name="equipment_id" id="edit_equipment_id">
            <div class="p-8 space-y-6">

                <div>
                    <label class="block text-m font-bold text-gray-700 mb-2 uppercase tracking-wider">Equipment Name <span class="text-red-500">*</span></label>
                    <input type="text" name="equipment_name" id="edit_equipment_name" required
                           class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all bg-gray-50">
                </div>

                <div class="grid grid-cols-2 gap-5">
                    <div>
                        <label class="block text-m font-bold text-gray-700 mb-2 uppercase tracking-wider">Total Quantity <span class="text-red-500">*</span></label>
                        <input type="number" name="quantity" id="edit_quantity" required min="0" onchange="updateEditStatusSum()"
                               class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all bg-gray-50">
                    </div>
                    <div>
                        <label class="block text-m font-bold text-gray-700 mb-2 uppercase tracking-wider">Type of Equipment</label>
                        <input type="text" name="type_of_equipment" id="edit_type_of_equipment" placeholder="e.g., Monitor, Keyboard"
                               class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all bg-gray-50">
                    </div>
                </div>

                <!-- Status Distribution -->
                <div>
                    <h4 class="font-bold text-gray-900 mb-4 text-m uppercase tracking-wider">Status Distribution</h4>
                    <div class="grid grid-cols-5 gap-3">
                        <div>
                            <label class="block text-m font-bold text-emerald-700 mb-2">Available</label>
                            <input type="number" name="quantity_available" id="edit_quantity_available" min="0" value="0" onchange="updateEditStatusSum()"
                                   class="w-full px-3 py-2 border-2 border-emerald-300 rounded-lg text-m focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10 bg-white font-semibold">
                        </div>
                        <div>
                            <label class="block text-m font-bold text-sky-700 mb-2">In Use</label>
                            <input type="number" name="quantity_in_use" id="edit_quantity_in_use" min="0" value="0" onchange="updateEditStatusSum()"
                                   class="w-full px-3 py-2 border-2 border-sky-300 rounded-lg text-m focus:border-sky-500 focus:ring-4 focus:ring-sky-500/10 bg-white font-semibold">
                        </div>
                        <div>
                            <label class="block text-m font-bold text-rose-700 mb-2">Defective</label>
                            <input type="number" name="quantity_defective" id="edit_quantity_defective" min="0" value="0" onchange="updateEditStatusSum()"
                                   class="w-full px-3 py-2 border-2 border-rose-300 rounded-lg text-m focus:border-rose-500 focus:ring-4 focus:ring-rose-500/10 bg-white font-semibold">
                        </div>
                        <div>
                            <label class="block text-m font-bold text-indigo-700 mb-2">In Pedestal</label>
                            <input type="number" name="quantity_in_pedestal" id="edit_quantity_in_pedestal" min="0" value="0" onchange="updateEditStatusSum()"
                                   class="w-full px-3 py-2 border-2 border-indigo-300 rounded-lg text-m focus:border-indigo-500 focus:ring-4 focus:ring-indigo-500/10 bg-white font-semibold">
                        </div>
                        <div>
                            <label class="block text-m font-bold text-gray-700 mb-2">Not Used</label>
                            <input type="number" name="quantity_not_used" id="edit_quantity_not_used" min="0" value="0" onchange="updateEditStatusSum()"
                                   class="w-full px-3 py-2 border-2 border-gray-400 rounded-lg text-m focus:border-gray-500 focus:ring-4 focus:ring-gray-500/10 bg-white font-semibold">
                        </div>
                    </div>
                    <div id="edit_status_sum_message" class="mt-3 text-m font-semibold"></div>
                </div>

                <div class="grid grid-cols-2 gap-5">
                    <div>
                        <label class="block text-m font-bold text-gray-700 mb-2 uppercase tracking-wider">Office</label>
                        <select name="office" id="edit_office"
                                class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all bg-gray-50">
                            <option value="">— Not Assigned —</option>
                            <option value="Camerino">Camerino</option>
                            <option value="Guevarra">Guevarra</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-m font-bold text-gray-700 mb-2 uppercase tracking-wider">Date of Inventory <span class="text-red-500">*</span></label>
                        <input type="date" name="date_of_inventory" id="edit_date_of_inventory" required
                               class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all bg-gray-50">
                    </div>
                </div>

                <div>
                    <label class="block text-m font-bold text-gray-700 mb-2 uppercase tracking-wider">Date of Check</label>
                    <input type="date" name="date_of_check" id="edit_date_of_check"
                           class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all bg-gray-50">
                </div>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white sticky bottom-0">
                <button type="button" onclick="closeEditModal()"
                        class="px-5 py-3 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit"
                        class="px-5 py-3 bg-amber-400 text-gray-900 rounded-xl text-m font-bold hover:bg-amber-500 transition-colors shadow-lg border-2 border-amber-500 flex items-center gap-2">
                    <i class="fas fa-save"></i>Update Equipment
                </button>
            </div>
        </form>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     DELETE MODAL
══════════════════════════════════════════════════════════ -->
<div id="deleteModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-rose-200 bg-gradient-to-r from-rose-50 to-white">
            <h3 class="text-lg font-bold text-gray-900">Delete Equipment</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200">
                <i class="fas fa-trash text-lg text-rose-600"></i>
            </div>
            <p class="text-lg font-bold text-gray-900 mb-2">Are you sure?</p>
            <p class="text-m text-gray-600 mb-3 font-medium">You are about to permanently delete:</p>
            <p class="text-lg font-extrabold text-rose-700 mb-4 bg-rose-50 p-3 rounded-xl border-2 border-rose-200" id="delete_item_name"></p>
            <p class="text-m text-gray-600 bg-amber-50 p-3 rounded-xl border-2 border-amber-200 font-medium">
                <i class="fas fa-exclamation-triangle text-amber-500 mr-2"></i>This action cannot be undone.
            </p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button onclick="closeDeleteModal()"
                    class="px-5 py-3 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <form method="POST" class="inline">
                <input type="hidden" name="delete_id" id="delete_id">
                <button type="submit"
                        class="px-5 py-3 bg-rose-600 text-white rounded-xl text-m font-bold hover:bg-rose-700 transition-colors border-2 border-rose-700 shadow-lg flex items-center gap-2">
                    <i class="fas fa-trash"></i>Delete Permanently
                </button>
            </form>
        </div>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     NAVIGATION WARNING MODAL
══════════════════════════════════════════════════════════ -->
<div id="navigationWarningModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-[70] p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-amber-200 bg-gradient-to-r from-amber-50 to-white">
            <h3 class="text-lg font-bold text-gray-900">Unsaved Changes</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-amber-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-amber-200">
                <i class="fas fa-exclamation-triangle text-lg text-amber-600"></i>
            </div>
            <p class="text-lg font-bold text-gray-900 mb-2">You have minimized modals</p>
            <p class="text-m text-gray-600 mb-3 font-medium">Navigating away will lose your unsaved work in:</p>
            <div id="minimizedModalsList" class="text-m text-gray-600 bg-gray-50 p-3 rounded-xl border-2 border-gray-200 font-medium"></div>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white">
            <button onclick="closeNavigationWarning()"
                    class="px-5 py-3 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Stay Here</button>
            <button onclick="confirmNavigation()"
                    class="px-5 py-3 bg-amber-400 text-gray-900 rounded-xl text-m font-bold hover:bg-amber-500 transition-colors border-2 border-amber-500">Continue Anyway</button>
        </div>
    </div>
</div>

<!-- Minimized pills container -->
<div id="minimizedContainer" class="fixed bottom-6 left-6 z-[60] flex flex-row flex-wrap gap-3 max-w-[85vw] pointer-events-none"></div>


<script>
let equipmentFormCount = 0;
let activeTabIndex = 0;
let pendingNavigationHref = null;

// ── Tab form content ──────────────────────────────────────────
function createEquipmentFormContent(index) {
    return `
        <div>
            <label class="block text-m font-bold text-gray-700 mb-2 uppercase tracking-wider">Equipment Name <span class="text-red-500">*</span></label>
            <input type="text" name="equipment[${index}][equipment_name]" required
                   class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all bg-gray-50">
        </div>
        <div class="grid grid-cols-2 gap-5 mt-5">
            <div>
                <label class="block text-m font-bold text-gray-700 mb-2 uppercase tracking-wider">Total Quantity <span class="text-red-500">*</span></label>
                <input type="number" name="equipment[${index}][quantity]" id="quantity_${index}" required min="0" value="0" onchange="updateStatusSum(${index})"
                       class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all bg-gray-50">
            </div>
            <div>
                <label class="block text-m font-bold text-gray-700 mb-2 uppercase tracking-wider">Type of Equipment</label>
                <input type="text" name="equipment[${index}][type_of_equipment]" placeholder="e.g., Monitor, Keyboard"
                       class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all bg-gray-50">
            </div>
        </div>
        <div class="mt-5">
            <h4 class="font-bold text-gray-900 mb-4 text-m uppercase tracking-wider">Status Distribution <span class="text-red-500">*</span></h4>
            <div class="grid grid-cols-5 gap-3">
                <div><label class="block text-m font-bold text-emerald-700 mb-2">Available</label><input type="number" name="equipment[${index}][quantity_available]" id="quantity_available_${index}" min="0" value="0" onchange="updateStatusSum(${index})" class="w-full px-3 py-2 border-2 border-emerald-300 rounded-lg text-m bg-white font-semibold focus:border-emerald-500 focus:ring-4 focus:ring-emerald-500/10"></div>
                <div><label class="block text-m font-bold text-sky-700 mb-2">In Use</label><input type="number" name="equipment[${index}][quantity_in_use]" id="quantity_in_use_${index}" min="0" value="0" onchange="updateStatusSum(${index})" class="w-full px-3 py-2 border-2 border-sky-300 rounded-lg text-m bg-white font-semibold focus:border-sky-500 focus:ring-4 focus:ring-sky-500/10"></div>
                <div><label class="block text-m font-bold text-rose-700 mb-2">Defective</label><input type="number" name="equipment[${index}][quantity_defective]" id="quantity_defective_${index}" min="0" value="0" onchange="updateStatusSum(${index})" class="w-full px-3 py-2 border-2 border-rose-300 rounded-lg text-m bg-white font-semibold focus:border-rose-500 focus:ring-4 focus:ring-rose-500/10"></div>
                <div><label class="block text-m font-bold text-indigo-700 mb-2">In Pedestal</label><input type="number" name="equipment[${index}][quantity_in_pedestal]" id="quantity_in_pedestal_${index}" min="0" value="0" onchange="updateStatusSum(${index})" class="w-full px-3 py-2 border-2 border-indigo-300 rounded-lg text-m bg-white font-semibold focus:border-indigo-500 focus:ring-4 focus:ring-indigo-500/10"></div>
                <div><label class="block text-m font-bold text-gray-700 mb-2">Not Used</label><input type="number" name="equipment[${index}][quantity_not_used]" id="quantity_not_used_${index}" min="0" value="0" onchange="updateStatusSum(${index})" class="w-full px-3 py-2 border-2 border-gray-400 rounded-lg text-m bg-white font-semibold focus:border-gray-500 focus:ring-4 focus:ring-gray-500/10"></div>
            </div>
            <div id="status_sum_message_${index}" class="mt-3 text-m font-semibold"></div>
        </div>
        <div class="grid grid-cols-2 gap-5 mt-5">
            <div>
                <label class="block text-m font-bold text-gray-700 mb-2 uppercase tracking-wider">Office</label>
                <select name="equipment[${index}][office]" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all bg-gray-50">
                    <option value="">— Not Assigned —</option>
                    <option value="Camerino">Camerino</option>
                    <option value="Guevarra">Guevarra</option>
                </select>
            </div>
            <div>
                <label class="block text-m font-bold text-gray-700 mb-2 uppercase tracking-wider">Date of Inventory <span class="text-red-500">*</span></label>
                <input type="date" name="equipment[${index}][date_of_inventory]" required value="<?php echo date('Y-m-d'); ?>"
                       class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all bg-gray-50">
            </div>
        </div>
        <div class="mt-5">
            <label class="block text-m font-bold text-gray-700 mb-2 uppercase tracking-wider">Date of Check</label>
            <input type="date" name="equipment[${index}][date_of_check]"
                   class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all bg-gray-50">
        </div>
    `;
}

function updateStatusSum(index) {
    const qty   = parseInt(document.getElementById(`quantity_${index}`).value) || 0;
    const avail = parseInt(document.getElementById(`quantity_available_${index}`).value) || 0;
    const inuse = parseInt(document.getElementById(`quantity_in_use_${index}`).value) || 0;
    const def   = parseInt(document.getElementById(`quantity_defective_${index}`).value) || 0;
    const ped   = parseInt(document.getElementById(`quantity_in_pedestal_${index}`).value) || 0;
    const nused = parseInt(document.getElementById(`quantity_not_used_${index}`).value) || 0;
    const sum   = avail + inuse + def + ped + nused;
    const msg   = document.getElementById(`status_sum_message_${index}`);
    if(sum === qty)      msg.innerHTML = '<span class="text-emerald-600"><i class="fas fa-check-circle mr-2"></i>Status quantities match total ✓</span>';
    else if(sum < qty)   msg.innerHTML = `<span class="text-amber-600"><i class="fas fa-exclamation-triangle mr-2"></i>Sum (${sum}) is less than total (${qty}). Missing: ${qty-sum}</span>`;
    else                 msg.innerHTML = `<span class="text-rose-600"><i class="fas fa-times-circle mr-2"></i>Sum (${sum}) exceeds total (${qty}). Excess: ${sum-qty}</span>`;
}

function updateEditStatusSum() {
    const qty   = parseInt(document.getElementById('edit_quantity').value) || 0;
    const avail = parseInt(document.getElementById('edit_quantity_available').value) || 0;
    const inuse = parseInt(document.getElementById('edit_quantity_in_use').value) || 0;
    const def   = parseInt(document.getElementById('edit_quantity_defective').value) || 0;
    const ped   = parseInt(document.getElementById('edit_quantity_in_pedestal').value) || 0;
    const nused = parseInt(document.getElementById('edit_quantity_not_used').value) || 0;
    const sum   = avail + inuse + def + ped + nused;
    const msg   = document.getElementById('edit_status_sum_message');
    if(sum === qty)      msg.innerHTML = '<span class="text-emerald-600"><i class="fas fa-check-circle mr-2"></i>Status quantities match total ✓</span>';
    else if(sum < qty)   msg.innerHTML = `<span class="text-amber-600"><i class="fas fa-exclamation-triangle mr-2"></i>Sum (${sum}) is less than total (${qty}). Missing: ${qty-sum}</span>`;
    else                 msg.innerHTML = `<span class="text-rose-600"><i class="fas fa-times-circle mr-2"></i>Sum (${sum}) exceeds total (${qty}). Excess: ${sum-qty}</span>`;
}

// ── Tabs ──────────────────────────────────────────────────────
function updateTabStyles() {
    document.querySelectorAll('#tabsNav button').forEach(btn => {
        const i = parseInt(btn.dataset.tabIndex);
        btn.className = i === activeTabIndex
            ? 'flex items-center gap-2 px-4 py-2 rounded-lg text-m font-bold transition-all bg-[#1e7b4b] text-white shadow-md'
            : 'flex items-center gap-2 px-4 py-2 rounded-lg text-m font-bold transition-all bg-white text-gray-700 hover:bg-gray-100 border border-gray-200';
    });
}
function switchTab(index) {
    activeTabIndex = index;
    document.querySelectorAll('.equipment-tab-content').forEach(c => c.classList.add('hidden'));
    const el = document.querySelector(`.equipment-tab-content[data-tab-index="${index}"]`);
    if(el) el.classList.remove('hidden');
    updateTabStyles();
}
function addAnotherEquipment() {
    const nav = document.getElementById('tabsNav');
    const content = document.getElementById('tabsContent');
    const idx = equipmentFormCount;
    const btn = document.createElement('button');
    btn.type = 'button'; btn.dataset.tabIndex = idx;
    btn.innerHTML = `<span>Equipment ${idx+1}</span>${idx > 0 ? `<i class="fas fa-times text-m hover:text-rose-500 ml-1" onclick="event.stopPropagation();removeEquipmentTab(${idx})"></i>` : ''}`;
    btn.onclick = () => switchTab(idx);
    nav.appendChild(btn);
    const div = document.createElement('div');
    div.className = 'equipment-tab-content hidden'; div.dataset.tabIndex = idx;
    div.innerHTML = createEquipmentFormContent(idx);
    content.appendChild(div);
    equipmentFormCount++;
    switchTab(idx);
}
function removeEquipmentTab(index) {
    document.querySelector(`#tabsNav button[data-tab-index="${index}"]`)?.remove();
    document.querySelector(`#tabsContent .equipment-tab-content[data-tab-index="${index}"]`)?.remove();
    const remaining = document.querySelectorAll('#tabsNav button');
    if(remaining.length) switchTab(parseInt(remaining[0].dataset.tabIndex));
}

// ── Modal open/close ──────────────────────────────────────────
function openAddModal() {
    document.getElementById('tabsNav').innerHTML = '';
    document.getElementById('tabsContent').innerHTML = '';
    equipmentFormCount = 0; activeTabIndex = 0;
    addAnotherEquipment();
    document.getElementById('addModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeAddModal() {
    document.getElementById('addModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}
function openEditModal(item) {
    document.getElementById('edit_equipment_id').value      = item.id;
    document.getElementById('edit_equipment_name').value    = item.equipment_name;
    document.getElementById('edit_quantity').value          = item.quantity;
    document.getElementById('edit_quantity_available').value  = item.quantity_available || 0;
    document.getElementById('edit_quantity_in_use').value     = item.quantity_in_use || 0;
    document.getElementById('edit_quantity_defective').value  = item.quantity_defective || 0;
    document.getElementById('edit_quantity_in_pedestal').value= item.quantity_in_pedestal || 0;
    document.getElementById('edit_quantity_not_used').value   = item.quantity_not_used || 0;
    document.getElementById('edit_type_of_equipment').value   = item.type_of_equipment || '';
    document.getElementById('edit_office').value             = item.office || '';
    document.getElementById('edit_date_of_inventory').value  = item.date_of_inventory;
    document.getElementById('edit_date_of_check').value      = item.date_of_check || '';
    document.getElementById('editEquipmentSubtitle').textContent = `— ${item.equipment_name}`;
    document.getElementById('editMinimizeBtn').onclick = () => minimizeModal('editModal', `Edit Equipment — ${item.equipment_name}`);
    updateEditStatusSum();
    document.getElementById('editModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeEditModal() {
    document.getElementById('editModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}
function openDeleteModal(id, name) {
    document.getElementById('delete_item_name').textContent = name;
    document.getElementById('delete_id').value = id;
    document.getElementById('deleteModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeDeleteModal() {
    document.getElementById('deleteModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

// ── Minimize / Restore ────────────────────────────────────────
function minimizeModal(modalId, title) {
    const modal = document.getElementById(modalId);
    if(!modal || modal.classList.contains('hidden')) return;
    modal.classList.add('hidden');
    document.body.style.overflow = 'auto';
    const container = document.getElementById('minimizedContainer');
    const pill = document.createElement('div');
    pill.className = 'bg-slate-800 text-white px-5 py-2.5 rounded-xl shadow-2xl flex items-center gap-3 cursor-pointer hover:bg-slate-700 transition min-w-[180px] max-w-[320px] border border-slate-700 pointer-events-auto';
    pill.dataset.modalId = modalId;
    pill.innerHTML = `<div class="flex items-center gap-2 flex-1 min-w-0"><i class="fas fa-window-minimize text-m opacity-80"></i><span class="font-medium text-m truncate">${title}</span></div><div class="flex items-center gap-1.5"><button class="text-slate-300 hover:text-white p-1 rounded hover:bg-slate-600/50 transition" onclick="event.stopPropagation();restoreModal('${modalId}')" title="Restore"><i class="fas fa-window-maximize text-m"></i></button><button class="text-slate-300 hover:text-rose-300 p-1 rounded hover:bg-slate-600/50 transition" onclick="event.stopPropagation();closeMinimized('${modalId}')" title="Close"><i class="fas fa-times text-m"></i></button></div>`;
    pill.onclick = (e) => { if(!e.target.closest('button')) restoreModal(modalId); };
    container.appendChild(pill);
    let minimized = JSON.parse(sessionStorage.getItem('minimizedModals') || '[]');
    if(!minimized.some(m => m.id === modalId)) { minimized.push({id:modalId,title}); sessionStorage.setItem('minimizedModals', JSON.stringify(minimized)); }
}
function restoreModal(modalId) {
    const modal = document.getElementById(modalId);
    if(!modal) return;
    modal.classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    document.querySelector(`[data-modal-id="${modalId}"]`)?.remove();
    let minimized = JSON.parse(sessionStorage.getItem('minimizedModals') || '[]');
    sessionStorage.setItem('minimizedModals', JSON.stringify(minimized.filter(m => m.id !== modalId)));
}
function closeMinimized(modalId) {
    document.getElementById(modalId)?.classList.add('hidden');
    document.querySelector(`[data-modal-id="${modalId}"]`)?.remove();
    let minimized = JSON.parse(sessionStorage.getItem('minimizedModals') || '[]');
    sessionStorage.setItem('minimizedModals', JSON.stringify(minimized.filter(m => m.id !== modalId)));
    if(!document.querySelectorAll('#minimizedContainer > div').length) document.body.style.overflow = 'auto';
}

// ── Navigation warning ────────────────────────────────────────
function showNavigationWarning(href) {
    const minimized = JSON.parse(sessionStorage.getItem('minimizedModals') || '[]');
    if(!minimized.length) { window.location.href = href; return; }
    pendingNavigationHref = href;
    document.getElementById('minimizedModalsList').innerHTML = minimized.map(m => `<div>• ${m.title}</div>`).join('');
    document.getElementById('navigationWarningModal').classList.remove('hidden');
}
function closeNavigationWarning() { document.getElementById('navigationWarningModal').classList.add('hidden'); pendingNavigationHref = null; }
function confirmNavigation() { sessionStorage.removeItem('minimizedModals'); if(pendingNavigationHref) window.location.href = pendingNavigationHref; }

// ── Filters / Search ──────────────────────────────────────────
let searchTimeout;
document.getElementById('searchInput')?.addEventListener('input', function() {
    clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => {
        const url = new URL(window.location.href);
        url.searchParams.set('search', this.value);
        url.searchParams.set('page', '1');
        window.location.href = url.toString();
    }, 500);
});
function applyFilters() {
    const url = new URL(window.location.href);
    url.searchParams.set('office', document.getElementById('officeFilter').value);
    url.searchParams.set('status', document.getElementById('statusFilter').value);
    url.searchParams.set('search', document.getElementById('searchInput').value);
    url.searchParams.set('page', '1');
    window.location.href = url.toString();
}
function resetFilters() { window.location.href = 'equipments.php'; }

// ── Draggable ─────────────────────────────────────────────────
function makeDraggable(modalId) {
    const modal = document.getElementById(modalId);
    const header = modal?.querySelector('.modal-header');
    if(!header) return;
    let isDragging = false, startX, startY, initLeft, initTop;
    header.addEventListener('mousedown', e => {
        if(e.target.closest('button')) return;
        isDragging = true; startX = e.clientX; startY = e.clientY;
        const rect = modal.getBoundingClientRect();
        initLeft = rect.left; initTop = rect.top;
        modal.style.position = 'absolute'; modal.style.transform = 'none';
    });
    document.addEventListener('mousemove', e => {
        if(!isDragging) return;
        modal.style.left = (initLeft + e.clientX - startX) + 'px';
        modal.style.top  = (initTop  + e.clientY - startY) + 'px';
    });
    document.addEventListener('mouseup', () => isDragging = false);
}

// ── Keyboard / backdrop ───────────────────────────────────────
document.addEventListener('keydown', e => {
    if(e.key === 'Escape') { closeAddModal(); closeEditModal(); closeDeleteModal(); closeNavigationWarning(); }
});
window.addEventListener('click', e => {
    if(e.target.classList.contains('fixed') && !e.target.closest('#minimizedContainer')) {
        closeAddModal(); closeEditModal(); closeDeleteModal(); closeNavigationWarning();
    }
});

// ── Init ──────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', function() {
    makeDraggable('addModal');
    makeDraggable('editModal');
    JSON.parse(sessionStorage.getItem('minimizedModals') || '[]').forEach(item => {
        if(document.getElementById(item.id)) minimizeModal(item.id, item.title);
    });
    // Intercept nav links when modals are minimized
    document.addEventListener('click', function(e) {
        const link = e.target.closest('a[href]');
        if(link && !link.href.includes('#') && link.href.startsWith(window.location.origin)) {
            const minimized = JSON.parse(sessionStorage.getItem('minimizedModals') || '[]');
            if(minimized.length) { e.preventDefault(); showNavigationWarning(link.href); }
        }
    });
    <?php if($edit_item): ?>
    openEditModal(<?php echo json_encode($edit_item); ?>);
    <?php endif; ?>
});
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>