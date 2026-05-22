<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

$db = (new Database())->getConnection();
$current_user_id = $_SESSION['user_id'];

$users_stmt = $db->query("SELECT id, first_name, last_name, middle_name, office 
                          FROM users 
                          WHERE id NOT IN (SELECT user_id FROM pc_inventory WHERE user_id IS NOT NULL)
                          ORDER BY last_name ASC");
$unassigned_users = $users_stmt->fetchAll(PDO::FETCH_ASSOC);

$all_users_stmt = $db->query("SELECT id, first_name, last_name, middle_name, office FROM users ORDER BY last_name ASC");
$all_users = $all_users_stmt->fetchAll(PDO::FETCH_ASSOC);

$cpu_brands_stmt = $db->query("SELECT brand_name FROM pc_cpu_brands ORDER BY brand_name ASC");
$cpu_brands = $cpu_brands_stmt->fetchAll(PDO::FETCH_ASSOC);

$mobo_brands_stmt = $db->query("SELECT brand_name FROM pc_mobo_brands ORDER BY brand_name ASC");
$mobo_brands = $mobo_brands_stmt->fetchAll(PDO::FETCH_ASSOC);

$condition_counts = [];
$errors = [];
$success = '';

// HANDLE DELETE
if(isset($_POST['delete_id'])) {
    $id = $_POST['delete_id'];
    $stmt = $db->prepare("DELETE FROM pc_inventory WHERE id = ?");
    $stmt->execute([$id]);
    $_SESSION['success'] = 'PC deleted successfully';
    header("Location: pc_inventory.php");
    exit();
}

// HANDLE DELETE CHECK BY DATE
if(isset($_POST['delete_check_date'])) {
    $check_date = $_POST['delete_check_date'];
    $stmt = $db->prepare("DELETE FROM pc_checks WHERE check_date = ?");
    $stmt->execute([$check_date]);
    $_SESSION['success'] = 'Check records for ' . date('F j, Y', strtotime($check_date)) . ' deleted successfully';
    header("Location: pc_inventory.php?calendar=1");
    exit();
}

// HANDLE ADD/EDIT
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if($_POST['action'] == 'save_pc') {
        $user_id          = !empty($_POST['user_id']) ? $_POST['user_id'] : null;
        $pc_number        = trim($_POST['pc_number']       ?? '');
        $pc_cpu           = $_POST['pc_cpu']               ?? '';
        $pc_ram           = trim($_POST['pc_ram']          ?? '');
        $pc_mobo          = $_POST['pc_mobo']              ?? '';
        $condition_status = $_POST['condition_status']     ?? '';
        $ip_address       = trim($_POST['ip_address']      ?? '');
        $date_received    = $_POST['date_received']        ?? '';
        $notes            = trim($_POST['notes']           ?? '');
        $inventory_id     = $_POST['inventory_id']         ?? '';

        if(empty($pc_number))        $errors[] = 'PC number is required';
        if(empty($pc_cpu))           $errors[] = 'CPU is required';
        if(empty($pc_ram))           $errors[] = 'RAM is required';
        if(empty($pc_mobo))          $errors[] = 'Motherboard is required';
        if(empty($condition_status)) $errors[] = 'Condition is required';
        if(empty($date_received))    $errors[] = 'Date received is required';

        if(empty($errors)) {
            if(!empty($inventory_id)) {
                $check_stmt = $db->prepare("SELECT id FROM pc_inventory WHERE pc_number = ? AND id != ?");
                $check_stmt->execute([$pc_number, $inventory_id]);
            } else {
                $check_stmt = $db->prepare("SELECT id FROM pc_inventory WHERE pc_number = ?");
                $check_stmt->execute([$pc_number]);
            }
            if($check_stmt->rowCount() > 0) $errors[] = 'PC number already exists';
        }

        if(empty($errors)) {
            if(!empty($inventory_id)) {
                $stmt = $db->prepare("UPDATE pc_inventory SET 
                    user_id=?, pc_number=?, pc_cpu=?, pc_ram=?, pc_mobo=?,
                    condition_status=?, ip_address=?, date_received=?, notes=? WHERE id=?");
                $stmt->execute([$user_id,$pc_number,$pc_cpu,$pc_ram,$pc_mobo,$condition_status,$ip_address,$date_received,$notes,$inventory_id]);
                $_SESSION['success'] = 'PC updated successfully';
            } else {
                $stmt = $db->prepare("INSERT INTO pc_inventory 
                    (user_id,pc_number,pc_cpu,pc_ram,pc_mobo,condition_status,ip_address,date_received,notes) 
                    VALUES (?,?,?,?,?,?,?,?,?)");
                $stmt->execute([$user_id,$pc_number,$pc_cpu,$pc_ram,$pc_mobo,$condition_status,$ip_address,$date_received,$notes]);
                $_SESSION['success'] = 'PC added successfully';
            }
            header("Location: pc_inventory.php");
            exit();
        }
    }

    if($_POST['action'] == 'save_checks') {
        $check_date   = $_POST['check_date'];
        $pc_ids       = $_POST['pc_ids']       ?? [];
        $conditions   = $_POST['conditions']   ?? [];
        $ip_addresses = $_POST['ip_addresses'] ?? [];
        $remarks      = $_POST['remarks']      ?? [];

        $existing_stmt = $db->prepare("SELECT pc_id FROM pc_checks WHERE check_date = ?");
        $existing_stmt->execute([$check_date]);
        $existing_checks = $existing_stmt->fetchAll(PDO::FETCH_COLUMN);

        $insert_stmt = $db->prepare("INSERT INTO pc_checks (pc_id,user_id,check_date,condition_status,ip_address,remarks,checked_by) VALUES (?,?,?,?,?,?,?)");
        $update_stmt = $db->prepare("UPDATE pc_checks SET condition_status=?,ip_address=?,remarks=?,checked_by=? WHERE pc_id=? AND check_date=?");

        $updated_count = 0; $inserted_count = 0;
        foreach($pc_ids as $index => $pc_id) {
            if(!empty($pc_id)) {
                $user_stmt = $db->prepare("SELECT user_id FROM pc_inventory WHERE id = ?");
                $user_stmt->execute([$pc_id]);
                $pc_user    = $user_stmt->fetch(PDO::FETCH_ASSOC);
                $pc_user_id = $pc_user['user_id'] ?? null;
                $condition  = $conditions[$index]   ?? 'Available';
                $ip_addr    = $ip_addresses[$index] ?? '';
                $remark     = $remarks[$index]       ?? '';

                if(in_array($pc_id, $existing_checks)) {
                    $update_stmt->execute([$condition,$ip_addr,$remark,$current_user_id,$pc_id,$check_date]);
                    $updated_count++;
                } else {
                    $insert_stmt->execute([$pc_id,$pc_user_id,$check_date,$condition,$ip_addr,$remark,$current_user_id]);
                    $inserted_count++;
                }
            }
        }
        $_SESSION['success'] = "Daily checks saved for " . date('F j, Y', strtotime($check_date)) . ". Updated: $updated_count, Inserted: $inserted_count";
        header("Location: pc_inventory.php");
        exit();
    }
}

// FILTERS
$office_filter    = $_GET['office']    ?? '';
$condition_filter = $_GET['condition'] ?? '';
$search           = $_GET['search']    ?? '';
$page             = isset($_GET['page']) ? max(1,(int)$_GET['page']) : 1;
$limit            = 10;
$offset           = ($page - 1) * $limit;
$calendar_view    = isset($_GET['calendar']);

if(!$calendar_view) {
    $where_clause = "WHERE 1=1";
    $params = [];

    if(!empty($office_filter)) {
        if($office_filter == 'unassigned') { $where_clause .= " AND pi.user_id IS NULL"; }
        else { $where_clause .= " AND u.office = ?"; $params[] = $office_filter; }
    }
    if(!empty($condition_filter)) { $where_clause .= " AND pi.condition_status = ?"; $params[] = $condition_filter; }
    if(!empty($search)) {
        $where_clause .= " AND (pi.pc_number LIKE ? OR u.first_name LIKE ? OR u.last_name LIKE ? OR pi.pc_cpu LIKE ? OR pi.ip_address LIKE ?)";
        $sp = "%$search%"; for($i=0;$i<5;$i++) $params[] = $sp;
    }

    $count_stmt = $db->prepare("SELECT COUNT(*) as total FROM pc_inventory pi LEFT JOIN users u ON pi.user_id = u.id $where_clause");
    $count_stmt->execute($params);
    $total_items = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
    $total_pages = ceil($total_items / $limit);

    $sql = "SELECT pi.*, 
            CONCAT(u.last_name,', ',u.first_name,' ',LEFT(u.middle_name,1),'.') as user_name,
            u.office as user_office
            FROM pc_inventory pi 
            LEFT JOIN users u ON pi.user_id = u.id 
            $where_clause 
            ORDER BY pi.date_received DESC, pi.id DESC 
            LIMIT ? OFFSET ?";
    $stmt = $db->prepare($sql);
    $pi = 1;
    foreach($params as $param) { $stmt->bindValue($pi, $param, PDO::PARAM_STR); $pi++; }
    $stmt->bindValue($pi, $limit, PDO::PARAM_INT); $pi++;
    $stmt->bindValue($pi, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $inventory = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Stats
    $total_all       = $db->query("SELECT COUNT(*) FROM pc_inventory")->fetchColumn();
    $total_used      = $db->query("SELECT COUNT(*) FROM pc_inventory WHERE condition_status='Used'")->fetchColumn();
    $total_available = $db->query("SELECT COUNT(*) FROM pc_inventory WHERE condition_status='Available'")->fetchColumn();
    $total_defective = $db->query("SELECT COUNT(*) FROM pc_inventory WHERE condition_status='Defective'")->fetchColumn();

    foreach(['Used','Available','Defective'] as $condition) {
        if(!empty($office_filter)) {
            if($office_filter == 'unassigned') {
                $s = $db->prepare("SELECT COUNT(*) as total FROM pc_inventory WHERE condition_status=? AND user_id IS NULL");
                $s->execute([$condition]);
            } else {
                $s = $db->prepare("SELECT COUNT(*) as total FROM pc_inventory pi LEFT JOIN users u ON pi.user_id=u.id WHERE pi.condition_status=? AND u.office=?");
                $s->execute([$condition,$office_filter]);
            }
        } else {
            $s = $db->prepare("SELECT COUNT(*) as total FROM pc_inventory WHERE condition_status=?");
            $s->execute([$condition]);
        }
        $condition_counts[$condition] = $s->fetch(PDO::FETCH_ASSOC)['total'];
    }

    $doc_counts = [];
    if(!empty($inventory)) {
        $ids = array_column($inventory,'id');
        $placeholders = implode(',', array_fill(0,count($ids),'?'));
        $dc_stmt = $db->prepare("SELECT pc_id, COUNT(*) as cnt FROM pc_documents WHERE pc_id IN ($placeholders) GROUP BY pc_id");
        $dc_stmt->execute($ids);
        foreach($dc_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $doc_counts[$row['pc_id']] = (int)$row['cnt'];
        }
    }
}

if($calendar_view) {
    $check_history = $db->query("SELECT check_date, COUNT(*) as total_checks FROM pc_checks GROUP BY check_date ORDER BY check_date DESC")->fetchAll(PDO::FETCH_ASSOC);
    $total_pcs_all = $db->query("SELECT COUNT(*) FROM pc_inventory")->fetchColumn();
}

$edit_item = null;
if(isset($_GET['edit'])) {
    $stmt = $db->prepare("SELECT * FROM pc_inventory WHERE id = ?");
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
    <!-- ══════════════════════════════════════════════════════════
         CALENDAR / CHECK HISTORY VIEW
    ══════════════════════════════════════════════════════════ -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-8 pb-6 border-b-2 border-gray-200">
        <div>
            <h1 class="text-2xl font-bold text-gray-900 tracking-tight">PC Check History</h1>
            <p class="text-lg text-gray-600 mt-1 font-medium">Daily PC inspection records</p>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            <a href="pc_inventory.php"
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
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Total PCs Checked</th>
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
                            <td class="px-4 py-4 text-center">
                                <span class="text-base font-bold text-gray-400"><?php echo $i + 1; ?></span>
                            </td>
                            <td class="px-5 py-4">
                                <div class="flex items-center gap-3">
                                    <div class="w-10 h-10 bg-blue-100 rounded-full flex items-center justify-center border-2 border-blue-200 flex-shrink-0">
                                        <i class="fas fa-calendar-day text-blue-600"></i>
                                    </div>
                                    <span class="text-base font-bold text-gray-900"><?php echo date('F j, Y', strtotime($check['check_date'])); ?></span>
                                </div>
                            </td>
                            <td class="px-5 py-4">
                                <span class="px-3 py-1 bg-blue-100 text-blue-800 border border-blue-300 rounded-full text-base font-bold"><?php echo $check['total_checks']; ?> PCs</span>
                            </td>
                            <td class="px-5 py-4 text-right whitespace-nowrap">
                                <button onclick="openViewDetailsModal('<?php echo $check['check_date']; ?>')"
                                        class="px-3.5 py-2 bg-blue-500 hover:bg-blue-600 text-white rounded-lg text-base font-bold mr-1.5 transition-colors inline-flex items-center gap-1.5 border border-blue-600 shadow-sm">
                                    <i class="fas fa-eye"></i>View Details
                                </button>
                                <button onclick="openDeleteCheckModal('<?php echo $check['check_date']; ?>')"
                                        class="px-3.5 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-base font-bold transition-colors inline-flex items-center gap-1.5 border border-rose-700 shadow-sm">
                                    <i class="fas fa-trash"></i>Delete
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
    <!-- ══════════════════════════════════════════════════════════
         INVENTORY VIEW
    ══════════════════════════════════════════════════════════ -->

    <!-- HEADER -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-8 pb-6 border-b-2 border-gray-200">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">PC Inventory</h1>
            <p class="text-lg text-gray-600 mt-1 font-medium">Manage and track all desktop computers</p>
        </div>
        <div class="flex flex-wrap gap-3">
            <a href="pc_cpu_brands.php"
               class="px-6 py-3 bg-indigo-600 text-white rounded-xl text-base font-bold hover:bg-indigo-700 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-indigo-700">
                <i class="fas fa-microchip"></i> Manage CPU
            </a>
            <a href="pc_mobo_brands.php"
               class="px-6 py-3 bg-purple-600 text-white rounded-xl text-base font-bold hover:bg-purple-700 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-purple-700">
                <i class="fas fa-memory"></i> Manage Mobo
            </a>
            <button onclick="openDailyCheckModal()"
                    class="px-6 py-3 bg-blue-600 text-white rounded-xl text-base font-bold hover:bg-blue-700 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-blue-700">
                <i class="fas fa-clipboard-check"></i> Daily Check
            </button>
            <button onclick="openAddModal()"
                    class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-[#165c38]">
                <i class="fas fa-plus"></i> Add New PC
            </button>
        </div>
    </div>

    <!-- ALERTS -->
    <?php if(!empty($errors)): ?>
    <div class="mb-6 p-4 bg-red-50 border-2 border-red-300 text-red-800 rounded-xl text-base font-semibold flex items-start gap-3">
        <i class="fas fa-exclamation-circle text-red-500 text-xl mt-0.5"></i>
        <ul class="list-disc list-inside"><?php foreach($errors as $e) echo "<li>$e</li>"; ?></ul>
    </div>
    <?php endif; ?>
    <?php if($success): ?>
    <div class="mb-6 p-4 bg-emerald-50 border-2 border-emerald-300 text-emerald-800 rounded-xl text-base font-semibold flex items-center gap-3">
        <i class="fas fa-check-circle text-emerald-500 text-xl"></i><?php echo $success; ?>
    </div>
    <?php endif; ?>

    <!-- FILTERS -->
    <div class="flex flex-wrap items-end gap-4 mb-5">
        <!-- Search -->
        <div class="w-[320px]">
            <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Search</label>
            <div class="relative">
                <i class="fas fa-search absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                <input type="text" id="searchInput" placeholder="PC number, user, CPU, IP..."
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
                    <option value=""           <?php echo empty($office_filter)?'selected':''; ?>>All Offices</option>
                    <option value="Camerino"   <?php echo $office_filter==='Camerino'?'selected':''; ?>>Camerino</option>
                    <option value="Guevarra"   <?php echo $office_filter==='Guevarra'?'selected':''; ?>>Guevarra</option>
                    <option value="unassigned" <?php echo $office_filter==='unassigned'?'selected':''; ?>>Unassigned</option>
                </select>
                <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none"></i>
            </div>
        </div>
        <!-- Condition -->
        <div class="w-44">
            <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Condition</label>
            <div class="relative">
                <select id="conditionFilter" onchange="applyFilters()"
                        class="w-full px-4 py-2.5 pr-10 bg-white border-2 border-gray-300 rounded-xl text-base font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                    <option value="">All Conditions</option>
                    <option value="Used"      <?php echo $condition_filter==='Used'?'selected':''; ?>>Used</option>
                    <option value="Available" <?php echo $condition_filter==='Available'?'selected':''; ?>>Available</option>
                    <option value="Defective" <?php echo $condition_filter==='Defective'?'selected':''; ?>>Defective</option>
                </select>
                <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none"></i>
            </div>
        </div>
        <div class="w-44">
            <a href="?calendar=1" class="px-4 py-2.5 bg-white border-2 border-blue-300 text-blue-700 rounded-xl text-base font-bold hover:bg-blue-50 transition-colors inline-flex items-center gap-2">
                <i class="fas fa-history"></i> Check History
            </a>
        </div>

        <!-- ═══════════════════════════════════════════════════════
             SHOWING BADGE — dynamically reflects active filters:
             • No filter  → "42 PCs"
             • Filter on  → "12 PCs  of 42 total"
        ═══════════════════════════════════════════════════════ -->
        <div class="ml-auto flex items-end gap-3">
            <div class="flex items-center gap-3 bg-white border-2 border-gray-200 rounded-xl px-5 py-2.5 shadow-md">
                <div class="w-9 h-9 bg-[#1e7b4b]/10 rounded-lg flex items-center justify-center border border-[#1e7b4b]/20">
                    <i class="fas fa-desktop text-[#1e7b4b] text-base"></i>
                </div>
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-wider leading-none mb-0.5">SHOWING</p>
                    <p class="text-xl font-bold text-gray-900 leading-none">
                        <?php echo $total_items; ?>
                        <span class="text-base font-semibold text-gray-500 ml-1"><?php echo ($total_items == 1) ? 'PC' : 'PCs'; ?></span>
                        <?php if(!empty($office_filter) || !empty($condition_filter) || !empty($search)): ?>
                            <span class="text-sm font-medium text-gray-400 ml-1"></span>
                        <?php endif; ?>
                    </p>
                </div>
            </div>
        </div>
    </div>

    <!-- INVENTORY TABLE -->
    <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-lg">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr class="bg-gray-100 border-b-2 border-gray-300">
                        <th class="text-center px-4 py-4 text-base font-bold text-gray-600 uppercase tracking-wider w-12">#</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">PC User</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">PC #</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">CPU</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">RAM</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Motherboard</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Condition</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">IP Address</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">PDF Docs</th>
                        <th class="text-right px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(empty($inventory)): ?>
                    <tr>
                        <td colspan="10" class="px-6 py-16 text-center bg-gray-50">
                            <i class="fas fa-desktop text-5xl text-gray-300 mb-4 block"></i>
                            <p class="text-xl font-bold text-gray-700">No PCs found</p>
                            <p class="text-base text-gray-500 mt-1">Add a new PC to get started</p>
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php foreach($inventory as $row_num => $item):
                            $doc_count = $doc_counts[$item['id']] ?? 0;
                            $condition_colors = [
                                'Used'      => 'bg-blue-100 text-blue-800 border-blue-300',
                                'Available' => 'bg-emerald-100 text-emerald-800 border-emerald-300',
                                'Defective' => 'bg-rose-100 text-rose-800 border-rose-300'
                            ];
                            $cond_class = $condition_colors[$item['condition_status']] ?? 'bg-gray-100 text-gray-700 border-gray-300';
                        ?>
                        <tr class="border-b border-gray-200 hover:bg-blue-50/30 transition-colors">
                            <td class="px-4 py-4 text-center">
                                <span class="text-base font-bold text-gray-400"><?php echo ($offset + $row_num + 1); ?></span>
                            </td>
                            <td class="px-5 py-4">
                                <div class="font-bold text-gray-900 text-base leading-snug"><?php echo htmlspecialchars($item['user_name'] ?? '—'); ?></div>
                                <div class="text-base text-gray-400 mt-0.5"><?php echo $item['user_office'] ?? ''; ?></div>
                            </td>
                            <td class="px-5 py-4 font-mono font-bold text-base text-gray-800"><?php echo htmlspecialchars($item['pc_number']); ?></td>
                            <td class="px-5 py-4">
                                <span class="px-3 py-1 bg-indigo-100 text-indigo-800 border border-indigo-300 rounded-full text-base font-bold"><?php echo htmlspecialchars($item['pc_cpu']); ?></span>
                            </td>
                            <td class="px-5 py-4 text-base text-gray-700"><?php echo htmlspecialchars($item['pc_ram']); ?></td>
                            <td class="px-5 py-4 text-base text-gray-700"><?php echo htmlspecialchars($item['pc_mobo']); ?></td>
                            <td class="px-5 py-4">
                                <span class="px-3 py-1 <?php echo $cond_class; ?> rounded-full text-base font-bold border"><?php echo $item['condition_status']; ?></span>
                            </td>
                            <td class="px-5 py-4 font-mono text-base text-gray-700"><?php echo htmlspecialchars($item['ip_address'] ?? '—'); ?></td>
                            <td class="px-5 py-4">
                                <button onclick="openDocsModal(<?php echo $item['id']; ?>, '<?php echo htmlspecialchars('PC '.$item['pc_number'], ENT_QUOTES); ?>')"
                                        title="<?php echo $doc_count; ?> PDF(s) attached"
                                        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg text-base font-bold border transition-colors
                                               <?php echo $doc_count > 0 ? 'bg-rose-100 hover:bg-rose-200 text-rose-700 border-rose-300' : 'bg-gray-100 hover:bg-gray-200 text-gray-500 border-gray-300'; ?>">
                                    <i class="fas fa-file-pdf"></i><?php echo $doc_count; ?>/5
                                </button>
                            </td>
                            <td class="px-5 py-4 text-right whitespace-nowrap">
                                <button onclick='openEditModal(<?php echo json_encode($item); ?>)'
                                        class="px-3.5 py-2 bg-amber-400 hover:bg-amber-500 text-gray-900 rounded-lg text-base font-bold mr-1 transition-colors inline-flex items-center gap-1.5 border border-amber-500 shadow-sm">
                                    <i class="fas fa-edit"></i>EDIT
                                </button>
                                <button onclick="openDeleteModal(<?php echo $item['id']; ?>, '<?php echo htmlspecialchars($item['pc_number'], ENT_QUOTES); ?>')"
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

    <!-- PAGINATION -->
    <div class="flex flex-col items-center justify-center gap-4 mt-8">
        <div class="text-base font-semibold text-gray-700">Page <?php echo $page; ?> of <?php echo max(1,$total_pages); ?> (<?php echo $total_items; ?> items)</div>
        <?php if($total_pages > 1): ?>
        <div class="flex items-center gap-2">
            <?php if($page > 1): ?><a href="?page=<?php echo $page-1; ?>&office=<?php echo $office_filter; ?>&condition=<?php echo $condition_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">Prev</a><?php else: ?><span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-gray-400 bg-gray-50 cursor-not-allowed text-base font-bold">Prev</span><?php endif; ?>
            <?php $start=max(1,$page-2); $end=min($total_pages,$page+2);
            if($start>1){echo '<a href="?page=1&office='.$office_filter.'&condition='.$condition_filter.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">1</a>'; if($start>2) echo '<span class="px-4 py-2 text-gray-500 font-bold">...</span>';}
            for($i=$start;$i<=$end;$i++): ?><a href="?page=<?php echo $i; ?>&office=<?php echo $office_filter; ?>&condition=<?php echo $condition_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 rounded-lg text-base font-bold transition-all border-2 <?php echo $i==$page?'bg-[#1e7b4b] text-white border-[#1e7b4b]':'border-gray-300 text-gray-700 hover:bg-gray-100'; ?>"><?php echo $i; ?></a><?php endfor;
            if($end<$total_pages){if($end<$total_pages-1) echo '<span class="px-4 py-2 text-gray-500 font-bold">...</span>'; echo '<a href="?page='.$total_pages.'&office='.$office_filter.'&condition='.$condition_filter.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">'.$total_pages.'</a>';} ?>
            <?php if($page < $total_pages): ?><a href="?page=<?php echo $page+1; ?>&office=<?php echo $office_filter; ?>&condition=<?php echo $condition_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">Next</a><?php else: ?><span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-gray-400 bg-gray-50 cursor-not-allowed text-base font-bold">Next</span><?php endif; ?>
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
                    <p class="text-base text-gray-500 mt-0.5 font-medium" id="docsModalSubtitle">—</p>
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
                <i class="fas fa-file-pdf text-rose-500"></i>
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
            <button onclick="confirmDeleteDoc()" id="confirmDeleteDocBtn"
                    class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 border-2 border-rose-700 shadow-lg inline-flex items-center gap-2 transition-colors">
                <i class="fas fa-trash-alt"></i>Delete
            </button>
        </div>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     ADD PC MODAL
══════════════════════════════════════════════════════════ -->
<div id="addModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div id="addModalBox" class="bg-white rounded-2xl w-full max-w-3xl mx-4 max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200 transition-all duration-300">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-xl font-bold text-gray-900">Add New PC</h3>
                    <p class="text-base text-gray-500 mt-0.5 font-medium">Fill in all required details</p>
                </div>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="expandModal('addModalBox','addExpandIcon')" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors">
                        <i id="addExpandIcon" class="fas fa-expand-alt text-lg"></i>
                    </button>
                    <button onclick="closeAddModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
                </div>
            </div>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_pc">
            <div class="p-8">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">PC Number <span class="text-red-500">*</span></label>
                        <input type="text" name="pc_number" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all" placeholder="e.g., PC-001">
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Assign to User</label>
                        <select name="user_id" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                            <option value="">— Unassigned —</option>
                            <?php foreach($unassigned_users as $user): ?>
                                <option value="<?php echo $user['id']; ?>"><?php echo htmlspecialchars($user['last_name'].', '.$user['first_name'].' '.strtoupper(substr($user['middle_name']??'',0,1)).'. ('.$user['office'].')'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">CPU <span class="text-red-500">*</span></label>
                        <select name="pc_cpu" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                            <option value="">— Select CPU —</option>
                            <?php foreach($cpu_brands as $brand): ?><option value="<?php echo htmlspecialchars($brand['brand_name']); ?>"><?php echo htmlspecialchars($brand['brand_name']); ?></option><?php endforeach; ?>
                        </select>
                        <p class="text-base text-gray-400 mt-1.5"><a href="pc_cpu_brands.php" class="text-[#1e7b4b] hover:underline font-medium"><i class="fas fa-cog mr-1"></i>Manage CPU Brands</a></p>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">RAM <span class="text-red-500">*</span></label>
                        <input type="text" name="pc_ram" required placeholder="e.g., 16GB DDR4" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Motherboard <span class="text-red-500">*</span></label>
                        <select name="pc_mobo" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                            <option value="">— Select Motherboard —</option>
                            <?php foreach($mobo_brands as $brand): ?><option value="<?php echo htmlspecialchars($brand['brand_name']); ?>"><?php echo htmlspecialchars($brand['brand_name']); ?></option><?php endforeach; ?>
                        </select>
                        <p class="text-base text-gray-400 mt-1.5"><a href="pc_mobo_brands.php" class="text-[#1e7b4b] hover:underline font-medium"><i class="fas fa-cog mr-1"></i>Manage Mobo Brands</a></p>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Condition <span class="text-red-500">*</span></label>
                        <select name="condition_status" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                            <option value="">— Select condition —</option>
                            <option value="Used">Used</option>
                            <option value="Available">Available</option>
                            <option value="Defective">Defective</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">IP Address</label>
                        <input type="text" name="ip_address" placeholder="e.g., 192.168.1.100" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Date Received <span class="text-red-500">*</span></label>
                        <input type="date" name="date_received" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all" value="<?php echo date('Y-m-d'); ?>">
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-base font-bold text-gray-700 mb-2">Notes</label>
                        <textarea name="notes" rows="3" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all resize-none"></textarea>
                    </div>
                </div>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white sticky bottom-0">
                <button type="button" onclick="closeAddModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-[#165c38]">
                    <i class="fas fa-save"></i> Save PC
                </button>
            </div>
        </form>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     EDIT PC MODAL — Assigned User is READ-ONLY
══════════════════════════════════════════════════════════ -->
<div id="editModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div id="editModalBox" class="bg-white rounded-2xl w-full max-w-3xl mx-4 max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200 transition-all duration-300">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-xl font-bold text-gray-900">Edit PC</h3>
                    <p class="text-base text-gray-500 mt-0.5 font-medium">Update the PC information</p>
                </div>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="expandModal('editModalBox','editExpandIcon')" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors">
                        <i id="editExpandIcon" class="fas fa-expand-alt text-lg"></i>
                    </button>
                    <button onclick="closeEditModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
                </div>
            </div>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_pc">
            <input type="hidden" name="inventory_id" id="edit_inventory_id">
            <input type="hidden" name="user_id" id="edit_user_id">
            <div class="p-8">
                <div class="bg-gradient-to-br from-amber-500/5 to-amber-50 border-2 border-amber-400/25 rounded-2xl p-5 mb-5">
                    <div class="flex items-center gap-3 mb-4">
                        <div class="w-10 h-10 bg-amber-400 rounded-xl flex items-center justify-center shadow-md flex-shrink-0">
                            <i class="fas fa-user text-gray-900 text-base"></i>
                        </div>
                        <div>
                            <p class="text-base font-bold text-gray-800">Assigned User</p>
                            <p class="text-base text-gray-500">The agent currently assigned to this PC</p>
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
                    <p class="text-base text-gray-400 mt-2.5 flex items-center gap-1.5">
                        <i class="fas fa-lock text-amber-400/80"></i>
                        User assignment is view-only and cannot be changed here
                    </p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">PC Number <span class="text-red-500">*</span></label>
                        <input type="text" name="pc_number" id="edit_pc_number" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">CPU <span class="text-red-500">*</span></label>
                        <select name="pc_cpu" id="edit_pc_cpu" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                            <?php foreach($cpu_brands as $brand): ?><option value="<?php echo htmlspecialchars($brand['brand_name']); ?>"><?php echo htmlspecialchars($brand['brand_name']); ?></option><?php endforeach; ?>
                        </select>
                        <p class="text-base text-gray-400 mt-1.5"><a href="pc_cpu_brands.php" class="text-amber-600 hover:underline font-medium"><i class="fas fa-cog mr-1"></i>Manage CPU Brands</a></p>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">RAM <span class="text-red-500">*</span></label>
                        <input type="text" name="pc_ram" id="edit_pc_ram" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Motherboard <span class="text-red-500">*</span></label>
                        <select name="pc_mobo" id="edit_pc_mobo" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                            <?php foreach($mobo_brands as $brand): ?><option value="<?php echo htmlspecialchars($brand['brand_name']); ?>"><?php echo htmlspecialchars($brand['brand_name']); ?></option><?php endforeach; ?>
                        </select>
                        <p class="text-base text-gray-400 mt-1.5"><a href="pc_mobo_brands.php" class="text-amber-600 hover:underline font-medium"><i class="fas fa-cog mr-1"></i>Manage Mobo Brands</a></p>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Condition <span class="text-red-500">*</span></label>
                        <select name="condition_status" id="edit_condition" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                            <option value="Used">Used</option>
                            <option value="Available">Available</option>
                            <option value="Defective">Defective</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">IP Address</label>
                        <input type="text" name="ip_address" id="edit_ip_address" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                    </div>
                    <div>
                        <label class="block text-base font-bold text-gray-700 mb-2">Date Received <span class="text-red-500">*</span></label>
                        <input type="date" name="date_received" id="edit_date_received" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                    </div>
                    <div class="md:col-span-2">
                        <label class="block text-base font-bold text-gray-700 mb-2">Notes</label>
                        <textarea name="notes" id="edit_notes" rows="3" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all resize-none"></textarea>
                    </div>
                </div>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white sticky bottom-0">
                <button type="button" onclick="closeEditModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-amber-400 text-gray-900 rounded-xl text-base font-bold hover:bg-amber-500 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-amber-500">
                    <i class="fas fa-save"></i> Update PC
                </button>
            </div>
        </form>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     DAILY CHECK MODAL
══════════════════════════════════════════════════════════ -->
<div id="dailyCheckModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div id="dailyCheckModalContent" class="bg-white rounded-2xl w-full max-w-6xl mx-4 max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200 transition-all duration-300">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-blue-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-xl font-bold text-gray-900 flex items-center gap-2"><i class="fas fa-clipboard-check text-blue-600"></i> Daily PC Check</h3>
                    <p class="text-base text-gray-500 mt-0.5 font-medium">Record today's PC condition and status</p>
                </div>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="toggleFullscreen()" id="fullscreenBtn" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors" title="Toggle Fullscreen">
                        <i class="fas fa-expand text-lg"></i>
                    </button>
                    <button onclick="closeDailyCheckModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
                </div>
            </div>
        </div>
        <form method="POST" id="dailyCheckForm">
            <input type="hidden" name="action" value="save_checks">
            <div class="p-8">
                <div class="mb-6">
                    <label class="block text-base font-bold text-gray-700 mb-2">Check Date</label>
                    <input type="date" name="check_date" id="check_date" value="<?php echo date('Y-m-d'); ?>"
                           class="w-full md:w-64 px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-blue-600 focus:ring-4 focus:ring-blue-600/10 transition-all"
                           onchange="loadPCsForDate(this.value)">
                </div>
                <div class="flex items-center gap-1 mb-6 border-b-2 border-gray-200">
                    <?php foreach(['all' => 'All Offices', 'Camerino' => 'Camerino', 'Guevarra' => 'Guevarra'] as $val => $label): ?>
                    <button type="button" onclick="filterDailyCheck('<?php echo $val; ?>')"
                            class="daily-tab-btn px-5 py-3 text-base font-bold transition-all border-b-4 border-transparent hover:bg-gray-50 -mb-0.5 rounded-t-lg"
                            data-office="<?php echo $val; ?>"><?php echo $label; ?></button>
                    <?php endforeach; ?>
                </div>
                <div class="flex items-center mb-4 p-3 bg-gray-50 rounded-xl border-2 border-gray-200">
                    <input type="checkbox" id="selectAll" class="w-5 h-5 text-blue-600 border-2 border-gray-300 rounded focus:ring-blue-600/20">
                    <label for="selectAll" class="ml-3 text-base font-bold text-gray-700">Select All Visible PCs</label>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr class="bg-gray-100 border-b-2 border-gray-300">
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase tracking-wider w-10">✓</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">User</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">Office</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">PC #</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">CPU</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">Condition</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">IP Address</th>
                                <th class="text-left px-4 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">Remarks</th>
                            </tr>
                        </thead>
                        <tbody id="dailyCheckTableBody">
                            <tr><td colspan="8" class="px-4 py-8 text-center text-gray-500">Loading PCs...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-blue-50 to-white sticky bottom-0">
                <button type="button" onclick="closeDailyCheckModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-blue-600 text-white rounded-xl text-base font-bold hover:bg-blue-700 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-blue-700">
                    <i class="fas fa-save"></i> Save Daily Checks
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
                <div>
                    <h3 class="text-xl font-bold text-gray-900 flex items-center gap-2"><i class="fas fa-calendar-day text-blue-600"></i> Check Details</h3>
                    <p class="text-base text-blue-600 font-bold mt-0.5" id="detailsDate"></p>
                </div>
                <button onclick="closeViewDetailsModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
            </div>
        </div>
        <div class="p-8">
            <div class="flex items-center gap-1 mb-6 border-b-2 border-gray-200">
                <?php foreach(['all' => 'All Offices', 'Camerino' => 'Camerino', 'Guevarra' => 'Guevarra'] as $val => $label): ?>
                <button type="button" onclick="filterDetails('<?php echo $val; ?>')"
                        class="details-tab-btn px-5 py-3 text-base font-bold transition-all border-b-4 border-transparent hover:bg-gray-50 -mb-0.5 rounded-t-lg"
                        data-office="<?php echo $val; ?>"><?php echo $label; ?></button>
                <?php endforeach; ?>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr class="bg-gray-100 border-b-2 border-gray-300">
                            <th class="text-left px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">User</th>
                            <th class="text-left px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">Office</th>
                            <th class="text-left px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">PC #</th>
                            <th class="text-left px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">CPU</th>
                            <th class="text-left px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">Condition</th>
                            <th class="text-left px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">IP Address</th>
                            <th class="text-left px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">Remarks</th>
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
     DELETE PC MODAL
══════════════════════════════════════════════════════════ -->
<div id="deleteModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md mx-4 shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <h3 class="text-xl font-bold text-gray-900">Delete PC</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200"><i class="fas fa-trash text-xl text-rose-600"></i></div>
            <p class="text-xl font-bold text-gray-900 mb-2">Are you sure?</p>
            <p class="text-base text-gray-600 mb-3 font-medium">You are about to delete PC:</p>
            <p class="text-base font-extrabold text-gray-900 mb-4 bg-gray-50 p-3 rounded-xl border-2 border-gray-200 font-mono" id="delete_item_name"></p>
            <p class="text-base text-gray-600 bg-rose-50 p-3 rounded-xl border-2 border-rose-200 font-medium">
                <i class="fas fa-exclamation-triangle text-rose-600 mr-2"></i>This action cannot be undone. All attached PDFs will also be deleted.
            </p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button onclick="closeDeleteModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <form method="POST" class="inline">
                <input type="hidden" name="delete_id" id="delete_id">
                <button type="submit" class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 transition-colors border-2 border-rose-700 shadow-lg inline-flex items-center gap-2">
                    <i class="fas fa-trash"></i>Delete PC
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
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200"><i class="fas fa-calendar-times text-xl text-rose-600"></i></div>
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
                <button type="submit" class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 transition-colors border-2 border-rose-700 shadow-lg inline-flex items-center gap-2">
                    <i class="fas fa-trash"></i>Delete Record
                </button>
            </form>
        </div>
    </div>
</div>


<script>
// ── All users data for the edit modal assigned user display ──
const allUsersData = <?php echo json_encode($all_users); ?>;

// ── Expand state ───────────────────────────────────────────────
const expandState = { addModalBox: false, editModalBox: false };
function expandModal(boxId, iconId) {
    const box  = document.getElementById(boxId);
    const icon = document.getElementById(iconId);
    expandState[boxId] = !expandState[boxId];
    if (expandState[boxId]) {
        box.classList.remove('max-w-3xl'); box.classList.add('max-w-5xl');
        icon.classList.replace('fa-expand-alt','fa-compress-alt');
    } else {
        box.classList.remove('max-w-5xl'); box.classList.add('max-w-3xl');
        icon.classList.replace('fa-compress-alt','fa-expand-alt');
    }
}

// ── PDF DOCS ───────────────────────────────────────────────────
let currentPcId = null, pendingDeleteDocId = null;

function openDocsModal(pcId, label) {
    currentPcId = pcId;
    document.getElementById('docsModalSubtitle').textContent = label;
    document.getElementById('docsModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    loadPcDocs();
}
function closeDocsModal() { document.getElementById('docsModal').classList.add('hidden'); document.body.style.overflow = 'auto'; currentPcId = null; }

function loadPcDocs() {
    const list = document.getElementById('docsList'), count = document.getElementById('docsCountLabel');
    const label = document.getElementById('uploadLabel'), input = document.getElementById('docFileInput');
    list.innerHTML = `<div class="flex items-center justify-center gap-3 py-10 text-gray-400"><i class="fas fa-spinner fa-spin text-2xl"></i><span>Loading...</span></div>`;
    fetch(`pc_documents.php?pc_id=${currentPcId}`).then(r=>r.json()).then(data => {
        const n = data.count || 0;
        count.textContent = `${n} / 5 files`;
        if(n >= 5) { label.classList.add('opacity-40','pointer-events-none'); input.disabled = true; }
        else { label.classList.remove('opacity-40','pointer-events-none'); input.disabled = false; }
        if(!data.documents || n === 0) {
            list.innerHTML = `<div class="text-center py-12 bg-gray-50 rounded-xl border-2 border-dashed border-gray-300"><i class="fas fa-file-pdf text-5xl text-gray-200 mb-3 block"></i><p class="text-base font-semibold text-gray-400">No PDFs attached yet</p><p class="text-base text-gray-400 mt-1">Upload up to 5 PDF files for this PC</p></div>`;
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
                    <button onclick="viewPdf(${doc.id},'${doc.file_name.replace(/'/g,"\\'")}')" class="px-3.5 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-base font-bold border border-blue-700"><i class="fas fa-eye mr-1"></i>View</button>
                    <button onclick="openDeleteDocModal(${doc.id},'${doc.file_name.replace(/'/g,"\\'")}')" class="px-3.5 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-base font-bold border border-rose-700"><i class="fas fa-trash"></i></button>
                </div>
            </div>`).join('');
    }).catch(() => { list.innerHTML = `<div class="p-4 bg-red-50 border-2 border-red-200 text-red-700 rounded-xl font-semibold">Error loading documents.</div>`; });
}
function handleDocUpload() {
    const input = document.getElementById('docFileInput'), file = input.files[0];
    if(!file) return;
    const progress = document.getElementById('docUploadProgress'), result = document.getElementById('docUploadResult');
    progress.classList.remove('hidden'); result.classList.add('hidden');
    const fd = new FormData(); fd.append('action','upload'); fd.append('pc_id', currentPcId); fd.append('pdf_file', file);
    fetch('pc_documents.php', { method:'POST', body:fd }).then(r=>r.json()).then(data => {
        progress.classList.add('hidden'); input.value = '';
        if(data.success) {
            result.innerHTML = `<div class="p-3 bg-emerald-50 border-2 border-emerald-200 text-emerald-800 rounded-xl font-semibold flex items-center gap-2"><i class="fas fa-check-circle"></i>${data.message}</div>`;
            result.classList.remove('hidden'); loadPcDocs(); setTimeout(() => result.classList.add('hidden'), 4000);
        } else {
            result.innerHTML = `<div class="p-3 bg-red-50 border-2 border-red-200 text-red-800 rounded-xl font-semibold flex items-center gap-2"><i class="fas fa-exclamation-circle"></i>${data.message}</div>`;
            result.classList.remove('hidden');
        }
    }).catch(() => { progress.classList.add('hidden'); input.value = ''; result.innerHTML = `<div class="p-3 bg-red-50 border-2 border-red-200 text-red-800 rounded-xl font-semibold">Upload failed. Try again.</div>`; result.classList.remove('hidden'); });
}
function viewPdf(docId, fileName) {
    const url = `pc_documents.php?view=${docId}`;
    document.getElementById('pdfViewerTitle').textContent = fileName;
    document.getElementById('pdfViewerFrame').src = url;
    document.getElementById('pdfDownloadLink').href = url;
    document.getElementById('pdfDownloadLink').download = fileName;
    document.getElementById('pdfViewerModal').classList.remove('hidden');
}
function closePdfViewer() { document.getElementById('pdfViewerModal').classList.add('hidden'); document.getElementById('pdfViewerFrame').src = ''; }
function openDeleteDocModal(docId, fileName) { pendingDeleteDocId = docId; document.getElementById('deleteDocFileName').textContent = fileName; document.getElementById('deleteDocModal').classList.remove('hidden'); }
function closeDeleteDocModal() { document.getElementById('deleteDocModal').classList.add('hidden'); pendingDeleteDocId = null; }
function confirmDeleteDoc() {
    if(!pendingDeleteDocId) return;
    const btn = document.getElementById('confirmDeleteDocBtn');
    btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i>Deleting...'; btn.disabled = true;
    const fd = new FormData(); fd.append('action','delete'); fd.append('doc_id', pendingDeleteDocId);
    fetch('pc_documents.php', { method:'POST', body:fd }).then(r=>r.json()).then(data => {
        btn.innerHTML = '<i class="fas fa-trash-alt mr-2"></i>Delete'; btn.disabled = false;
        closeDeleteDocModal(); if(data.success) loadPcDocs();
    }).catch(() => { btn.innerHTML = '<i class="fas fa-trash-alt mr-2"></i>Delete'; btn.disabled = false; closeDeleteDocModal(); });
}

// ── Fullscreen (Daily Check) ───────────────────────────────────
let isFullscreen = false;
function toggleFullscreen() {
    const modal = document.getElementById('dailyCheckModalContent');
    const icon  = document.getElementById('fullscreenBtn').querySelector('i');
    isFullscreen = !isFullscreen;
    if(isFullscreen) {
        modal.classList.remove('max-w-6xl','mx-4','max-h-[92vh]','rounded-2xl');
        modal.classList.add('w-screen','h-screen','max-w-none','m-0');
        icon.classList.replace('fa-expand','fa-compress');
    } else {
        modal.classList.remove('w-screen','h-screen','max-w-none','m-0');
        modal.classList.add('max-w-6xl','mx-4','max-h-[92vh]','rounded-2xl');
        icon.classList.replace('fa-compress','fa-expand');
    }
}

// ── Add Modal ─────────────────────────────────────────────────
function openAddModal()  { document.getElementById('addModal').classList.remove('hidden'); document.body.style.overflow='hidden'; }
function closeAddModal() {
    if(expandState['addModalBox']) expandModal('addModalBox','addExpandIcon');
    document.getElementById('addModal').classList.add('hidden'); document.body.style.overflow='auto';
}

// ── Edit Modal — read-only user display ───────────────────────
function openEditModal(item) {
    document.getElementById('edit_inventory_id').value  = item.id;
    document.getElementById('edit_pc_number').value     = item.pc_number;
    document.getElementById('edit_pc_cpu').value        = item.pc_cpu;
    document.getElementById('edit_pc_ram').value        = item.pc_ram;
    document.getElementById('edit_pc_mobo').value       = item.pc_mobo;
    document.getElementById('edit_condition').value     = item.condition_status;
    document.getElementById('edit_ip_address').value    = item.ip_address || '';
    document.getElementById('edit_date_received').value = item.date_received;
    document.getElementById('edit_notes').value         = item.notes || '';
    document.getElementById('edit_user_id').value       = item.user_id || '';

    if (item.user_id) {
        const user = allUsersData.find(u => u.id == item.user_id);
        if (user) {
            const middleInit = user.middle_name ? ' ' + user.middle_name.charAt(0).toUpperCase() + '.' : '';
            document.getElementById('currentAssignedName').textContent = user.last_name + ', ' + user.first_name + middleInit;
            document.getElementById('currentAssignedOffice').textContent = user.office || '—';
            document.getElementById('currentAssignedBadge').textContent = 'Assigned';
            document.getElementById('currentAssignedBadge').className = 'px-2.5 py-1 bg-amber-100 text-amber-700 border border-amber-300 rounded-full text-base font-bold whitespace-nowrap';
        } else {
            document.getElementById('currentAssignedName').textContent = item.user_name || 'Unknown User';
            document.getElementById('currentAssignedOffice').textContent = item.user_office || '—';
            document.getElementById('currentAssignedBadge').textContent = 'Assigned';
            document.getElementById('currentAssignedBadge').className = 'px-2.5 py-1 bg-amber-100 text-amber-700 border border-amber-300 rounded-full text-base font-bold whitespace-nowrap';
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
    if(expandState['editModalBox']) expandModal('editModalBox','editExpandIcon');
    document.getElementById('editModal').classList.add('hidden'); document.body.style.overflow='auto';
}

// ── Delete Modal ──────────────────────────────────────────────
function openDeleteModal(id, pc_number) {
    document.getElementById('delete_item_name').innerText = pc_number;
    document.getElementById('delete_id').value = id;
    document.getElementById('deleteModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeDeleteModal() { document.getElementById('deleteModal').classList.add('hidden'); document.body.style.overflow='auto'; }

function openDeleteCheckModal(date) {
    document.getElementById('delete_check_date').innerText = date;
    document.getElementById('delete_check_date_input').value = date;
    document.getElementById('deleteCheckModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeDeleteCheckModal() { document.getElementById('deleteCheckModal').classList.add('hidden'); document.body.style.overflow='auto'; }

function closeDailyCheckModal() {
    document.getElementById('dailyCheckModal').classList.add('hidden');
    document.body.style.overflow='auto';
    if(isFullscreen) toggleFullscreen();
}
function closeViewDetailsModal() { document.getElementById('viewDetailsModal').classList.add('hidden'); document.body.style.overflow='auto'; }

// ── Filters ────────────────────────────────────────────────────
let searchTimeout;
const searchInput = document.getElementById('searchInput');
if(searchInput) {
    searchInput.addEventListener('input', function() {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(() => applyFilters(), 500);
    });
}
function applyFilters() {
    const url = new URL(window.location.href);
    url.searchParams.set('search', document.getElementById('searchInput')?.value || '');
    url.searchParams.set('condition', document.getElementById('conditionFilter')?.value || '');
    url.searchParams.set('page','1');
    window.location.href = url.toString();
}
function applyOfficeFilter(val) {
    const url = new URL(window.location.href);
    if(val) url.searchParams.set('office',val); else url.searchParams.delete('office');
    url.searchParams.set('page','1');
    window.location.href = url.toString();
}

// ── Daily Check ────────────────────────────────────────────────
let uncheckedPCs = [];

function loadPCsForDate(date) {
    const tableBody = document.getElementById('dailyCheckTableBody');
    tableBody.innerHTML = '<tr><td colspan="8" class="px-4 py-8 text-center text-gray-500">Loading PCs...</td></tr>';
    fetch(`get_unchecked_pcs.php?date=${date}`)
        .then(r => r.json())
        .then(data => { uncheckedPCs = data; renderDailyCheckTable('all'); })
        .catch(() => { tableBody.innerHTML = '<tr><td colspan="8" class="px-4 py-8 text-center text-red-500">Error loading PCs</td></tr>'; });
}

function officeTab(office) {
    return office === 'Camerino'
        ? '<span class="px-2 py-1 bg-indigo-100 text-indigo-800 border border-indigo-300 rounded-full text-base font-bold">Camerino</span>'
        : office === 'Guevarra'
        ? '<span class="px-2 py-1 bg-rose-100 text-rose-800 border border-rose-300 rounded-full text-base font-bold">Guevarra</span>'
        : '<span class="px-2 py-1 bg-gray-100 text-gray-700 border border-gray-300 rounded-full text-base font-bold">Unassigned</span>';
}

function renderDailyCheckTable(office) {
    const data = uncheckedPCs || [];
    const filtered = office === 'all' ? data : data.filter(i => i.user_office && i.user_office.toLowerCase() === office.toLowerCase());
    let html = '';
    if(filtered.length === 0) {
        html = `<tr><td colspan="8" class="px-4 py-8 text-center text-gray-500">No unchecked PCs found for this date and office</td></tr>`;
    } else {
        filtered.forEach(item => {
            html += `<tr class="border-b border-gray-200 hover:bg-blue-50/30 daily-check-row" data-office="${item.user_office || 'Unassigned'}">
                <td class="px-4 py-3"><input type="checkbox" name="pc_ids[]" value="${item.id}" class="pc-checkbox w-4 h-4 text-blue-600 border-2 border-gray-300 rounded"></td>
                <td class="px-4 py-3 text-base font-semibold">${item.user_name || 'Unassigned'}</td>
                <td class="px-4 py-3">${officeTab(item.user_office)}</td>
                <td class="px-4 py-3 font-mono text-base font-bold">${item.pc_number}</td>
                <td class="px-4 py-3"><span class="px-2 py-1 bg-indigo-100 text-indigo-800 border border-indigo-300 rounded-full text-base font-bold">${item.pc_cpu}</span></td>
                <td class="px-4 py-3"><select name="conditions[]" class="px-2 py-1 border-2 border-gray-200 rounded-lg text-base font-medium">
                    <option value="Used" ${item.condition_status==='Used'?'selected':''}>Used</option>
                    <option value="Available" ${item.condition_status==='Available'?'selected':''}>Available</option>
                    <option value="Defective" ${item.condition_status==='Defective'?'selected':''}>Defective</option>
                </select></td>
                <td class="px-4 py-3"><input type="text" name="ip_addresses[]" class="px-2 py-1 border-2 border-gray-200 rounded-lg text-base font-mono w-full" placeholder="IP" value="${item.ip_address || ''}"></td>
                <td class="px-4 py-3"><input type="text" name="remarks[]" class="px-2 py-1 border-2 border-gray-200 rounded-lg text-base w-full" placeholder="Optional" value="${item.notes || ''}"></td>
            </tr>`;
        });
    }
    document.getElementById('dailyCheckTableBody').innerHTML = html;
    document.getElementById('selectAll').checked = false;
    setActiveTab('.daily-tab-btn', office);
}

function setActiveTab(selector, office) {
    document.querySelectorAll(selector).forEach(tab => {
        tab.className = tab.className.replace(/bg-\S+|text-\S+-600|border-\S+-500/g, '');
        tab.classList.add('px-5','py-3','text-base','font-bold','transition-all','border-b-4','border-transparent','hover:bg-gray-50','-mb-0.5','rounded-t-lg','text-gray-700');
        if(tab.dataset.office === office) {
            const colors = { all:'border-blue-500 text-blue-600 bg-blue-50', Camerino:'border-indigo-500 text-indigo-600 bg-indigo-50', Guevarra:'border-rose-500 text-rose-600 bg-rose-50' };
            (colors[office] || 'border-blue-500 text-blue-600').split(' ').forEach(c => tab.classList.add(c));
        }
    });
}

function openDailyCheckModal() {
    document.getElementById('dailyCheckModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    loadPCsForDate(document.getElementById('check_date').value);
}

let detailsData = [];
function openViewDetailsModal(date) {
    const dateObj = new Date(date + 'T00:00:00');
    document.getElementById('detailsDate').innerText = dateObj.toLocaleDateString('en-US', {year:'numeric',month:'long',day:'numeric'});
    document.getElementById('viewDetailsModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    fetch(`get_pc_check_details.php?date=${date}`)
        .then(r => r.json())
        .then(data => { detailsData = data; renderDetailsTable('all'); })
        .catch(() => { document.getElementById('detailsTableBody').innerHTML = '<tr><td colspan="7" class="px-4 py-8 text-center text-red-500">Error loading data</td></tr>'; });
}

function renderDetailsTable(office) {
    const filtered = office === 'all' ? detailsData : detailsData.filter(i => i.user_office && i.user_office.toLowerCase() === office.toLowerCase());
    let html = '';
    if(filtered.length === 0) {
        html = `<tr><td colspan="7" class="px-5 py-8 text-center text-gray-500">No records for this office</td></tr>`;
    } else {
        const condColors = { Used:'bg-blue-100 text-blue-800 border-blue-300', Available:'bg-emerald-100 text-emerald-800 border-emerald-300', Defective:'bg-rose-100 text-rose-800 border-rose-300' };
        filtered.forEach(item => {
            const cc = condColors[item.condition_status] || 'bg-gray-100 text-gray-700 border-gray-300';
            html += `<tr class="border-b border-gray-200 hover:bg-blue-50/30">
                <td class="px-5 py-3 text-base font-semibold">${item.user_name || '—'}</td>
                <td class="px-5 py-3">${officeTab(item.user_office)}</td>
                <td class="px-5 py-3 font-mono text-base font-bold">${item.pc_number}</td>
                <td class="px-5 py-3"><span class="px-2 py-1 bg-indigo-100 text-indigo-800 border border-indigo-300 rounded-full text-base font-bold">${item.pc_cpu}</span></td>
                <td class="px-5 py-3"><span class="px-3 py-1 ${cc} rounded-full text-base font-bold border">${item.condition_status}</span></td>
                <td class="px-5 py-3 font-mono text-base">${item.ip_address || '—'}</td>
                <td class="px-5 py-3 text-base">${item.remarks || '—'}</td>
            </tr>`;
        });
    }
    document.getElementById('detailsTableBody').innerHTML = html;
    setActiveTab('.details-tab-btn', office);
}

function filterDailyCheck(office) { renderDailyCheckTable(office); }
function filterDetails(office)    { renderDetailsTable(office); }

document.getElementById('selectAll')?.addEventListener('change', function() {
    document.querySelectorAll('.daily-check-row .pc-checkbox').forEach(cb => cb.checked = this.checked);
});

// ── Keyboard / backdrop ────────────────────────────────────────
document.addEventListener('keydown', e => {
    if(e.key === 'Escape') {
        closePdfViewer(); closeDeleteDocModal(); closeDocsModal();
        closeAddModal(); closeEditModal(); closeDeleteModal();
        closeDailyCheckModal(); closeViewDetailsModal(); closeDeleteCheckModal();
    }
});
window.addEventListener('click', e => {
    if(e.target.classList.contains('fixed')) {
        closeDocsModal(); closePdfViewer(); closeDeleteDocModal();
        closeAddModal(); closeEditModal(); closeDeleteModal();
        closeDailyCheckModal(); closeViewDetailsModal(); closeDeleteCheckModal();
    }
});

<?php if($edit_item): ?>
window.addEventListener('load', () => openEditModal(<?php echo json_encode($edit_item); ?>));
<?php endif; ?>
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>