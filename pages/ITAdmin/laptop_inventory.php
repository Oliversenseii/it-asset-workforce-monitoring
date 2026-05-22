<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

$db = (new Database())->getConnection();
$current_user_id = $_SESSION['user_id'];

// ── Ensure returned columns exist (MySQL 5.7+ compatible) ────────────────
$cols = array_column($db->query("SHOW COLUMNS FROM laptop_inventory")->fetchAll(PDO::FETCH_ASSOC), "Field");
if (!in_array('acceptor_name', $cols)) {
    $db->exec("ALTER TABLE laptop_inventory ADD COLUMN acceptor_name VARCHAR(100) NULL DEFAULT NULL");
}
if (!in_array('date_returned', $cols)) {
    $db->exec("ALTER TABLE laptop_inventory ADD COLUMN date_returned DATE NULL DEFAULT NULL");
}

$users_stmt = $db->query("SELECT u.id, u.first_name, u.last_name, u.middle_name, u.office 
                          FROM users u 
                          WHERE u.id NOT IN (
                              SELECT user_id FROM laptop_inventory WHERE status = 'Active'
                          )
                          ORDER BY u.last_name ASC");
$available_users = $users_stmt->fetchAll(PDO::FETCH_ASSOC);

$all_users_stmt = $db->query("SELECT id, first_name, last_name, middle_name, office FROM users ORDER BY last_name ASC");
$all_users = $all_users_stmt->fetchAll(PDO::FETCH_ASSOC);

$laptop_brands_stmt = $db->query("SELECT brand_name FROM laptop_brands ORDER BY brand_name ASC");
$laptop_brands = $laptop_brands_stmt->fetchAll(PDO::FETCH_ASSOC);

$laptop_names_stmt = $db->query("SELECT DISTINCT laptop_name FROM laptop_inventory ORDER BY laptop_name ASC");
$laptop_names = $laptop_names_stmt->fetchAll(PDO::FETCH_ASSOC);

$errors = [];
$success = '';

if(isset($_POST['delete_id'])) {
    $id = $_POST['delete_id'];
    $stmt = $db->prepare("DELETE FROM laptop_inventory WHERE id = ?");
    $stmt->execute([$id]);
    $_SESSION['success'] = 'Laptop deleted successfully';
    header("Location: laptop_inventory.php");
    exit();
}

if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if($_POST['action'] == 'save_laptop') {
        $user_id        = !empty($_POST['user_id']) ? $_POST['user_id'] : null;
        $laptop_name    = trim($_POST['laptop_name']    ?? '');
        $laptop_serial  = trim($_POST['laptop_serial']  ?? '');
        $laptop_number  = trim($_POST['laptop_number']  ?? '');
        $charger_serial = trim($_POST['charger_serial'] ?? '');
        $charger_number = trim($_POST['charger_number'] ?? '');
        $date_issued    = $_POST['date_issued']   ?? '';
        $status         = $_POST['status']        ?? 'Active';
        $notes          = $_POST['notes']         ?? '';
        $laptop_id      = $_POST['laptop_id']     ?? '';

        // Returned fields — only capture when status is Returned
        $acceptor_name = null;
        $date_returned = null;
        if ($status === 'Returned') {
            $acceptor_name = trim($_POST['acceptor_name'] ?? '');
            $date_returned = $_POST['date_returned'] ?? '';
            if (empty($acceptor_name)) $errors[] = 'Acceptor name is required when status is Returned';
            if (empty($date_returned)) $errors[] = 'Date returned is required when status is Returned';
        }

        if(empty($laptop_name))    $errors[] = 'Laptop brand/model is required';
        if(empty($laptop_serial))  $errors[] = 'Laptop serial number is required';
        if(empty($laptop_number))  $errors[] = 'Laptop number/asset tag is required';
        if(empty($charger_serial)) $errors[] = 'Charger serial number is required';
        if(empty($charger_number)) $errors[] = 'Charger number/asset tag is required';
        if(empty($date_issued))    $errors[] = 'Date issued is required';
        if(empty($notes))          $errors[] = 'Setup type is required';

        if(empty($errors)) {
            if(!empty($laptop_id)) {
                $check_stmt = $db->prepare("SELECT id FROM laptop_inventory WHERE laptop_serial = ? AND id != ?");
                $check_stmt->execute([$laptop_serial, $laptop_id]);
                $check_charger_stmt = $db->prepare("SELECT id FROM laptop_inventory WHERE charger_serial = ? AND id != ?");
                $check_charger_stmt->execute([$charger_serial, $laptop_id]);
            } else {
                $check_stmt = $db->prepare("SELECT id FROM laptop_inventory WHERE laptop_serial = ?");
                $check_stmt->execute([$laptop_serial]);
                $check_charger_stmt = $db->prepare("SELECT id FROM laptop_inventory WHERE charger_serial = ?");
                $check_charger_stmt->execute([$charger_serial]);
            }
            if($check_stmt->rowCount() > 0)         $errors[] = 'Laptop serial number already exists';
            if($check_charger_stmt->rowCount() > 0) $errors[] = 'Charger serial number already exists';
        }

        if(empty($errors)) {
            if(!empty($laptop_id)) {
                $stmt = $db->prepare("UPDATE laptop_inventory SET 
                    user_id=?, laptop_name=?, laptop_serial=?, laptop_number=?,
                    charger_serial=?, charger_number=?, date_issued=?, status=?, notes=?,
                    acceptor_name=?, date_returned=?
                    WHERE id=?");
                $stmt->execute([$user_id, $laptop_name, $laptop_serial, $laptop_number,
                                $charger_serial, $charger_number, $date_issued, $status, $notes,
                                $acceptor_name, $date_returned, $laptop_id]);
                $_SESSION['success'] = 'Laptop updated successfully';
            } else {
                $stmt = $db->prepare("INSERT INTO laptop_inventory 
                    (user_id, laptop_name, laptop_serial, laptop_number,
                     charger_serial, charger_number, date_issued, status, notes,
                     acceptor_name, date_returned) 
                    VALUES (?,?,?,?,?,?,?,?,?,?,?)");
                $stmt->execute([$user_id, $laptop_name, $laptop_serial, $laptop_number,
                                $charger_serial, $charger_number, $date_issued, $status, $notes,
                                $acceptor_name, $date_returned]);
                $new_id = $db->lastInsertId();
                $history_stmt = $db->prepare("INSERT INTO laptop_history (laptop_id,user_id,action,date,notes) VALUES (?,?,?,?,?)");
                $history_stmt->execute([$new_id, $user_id, 'Issued', $date_issued, 'Laptop issued']);
                $_SESSION['success'] = 'Laptop added successfully';
            }
            header("Location: laptop_inventory.php");
            exit();
        }
    }
}

$office_filter = $_GET['office'] ?? '';
$status_filter = $_GET['status'] ?? '';
$laptop_filter = $_GET['laptop'] ?? '';
$search        = $_GET['search'] ?? '';
$page          = isset($_GET['page']) ? max(1,(int)$_GET['page']) : 1;
$limit         = 10;
$offset        = ($page - 1) * $limit;

$where_clause = "WHERE 1=1";
$params = [];

if(!empty($office_filter)) { $where_clause .= " AND u.office = ?"; $params[] = $office_filter; }
if(!empty($status_filter)) { $where_clause .= " AND li.status = ?"; $params[] = $status_filter; }
if(!empty($laptop_filter)) { $where_clause .= " AND li.laptop_name = ?"; $params[] = $laptop_filter; }
if(!empty($search)) {
    $where_clause .= " AND (li.laptop_name LIKE ? OR li.laptop_serial LIKE ? OR li.laptop_number LIKE ? OR
                           li.charger_serial LIKE ? OR li.charger_number LIKE ? OR
                           u.first_name LIKE ? OR u.last_name LIKE ?)";
    $sp = "%$search%";
    for($i=0;$i<7;$i++) $params[] = $sp;
}

$count_stmt = $db->prepare("SELECT COUNT(*) as total FROM laptop_inventory li LEFT JOIN users u ON li.user_id = u.id $where_clause");
$count_stmt->execute($params);
$total_items = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
$total_pages = ceil($total_items / $limit);

$total_all      = $db->query("SELECT COUNT(*) FROM laptop_inventory")->fetchColumn();
$total_active   = $db->query("SELECT COUNT(*) FROM laptop_inventory WHERE status='Active'")->fetchColumn();
$total_maint    = $db->query("SELECT COUNT(*) FROM laptop_inventory WHERE status='Maintenance'")->fetchColumn();
$total_returned = $db->query("SELECT COUNT(*) FROM laptop_inventory WHERE status='Returned'")->fetchColumn();

$sql = "SELECT li.*, 
        CONCAT(UPPER(u.last_name), ', ', UPPER(u.first_name), ' ', UPPER(LEFT(u.middle_name,1)), '.') as user_name,
        u.office as user_office
        FROM laptop_inventory li 
        LEFT JOIN users u ON li.user_id = u.id 
        $where_clause 
        ORDER BY li.date_issued DESC, li.id DESC 
        LIMIT ? OFFSET ?";
$stmt = $db->prepare($sql);
$param_index = 1;
foreach($params as $param) { $stmt->bindValue($param_index, $param, PDO::PARAM_STR); $param_index++; }
$stmt->bindValue($param_index, $limit, PDO::PARAM_INT); $param_index++;
$stmt->bindValue($param_index, $offset, PDO::PARAM_INT);
$stmt->execute();
$inventory = $stmt->fetchAll(PDO::FETCH_ASSOC);

$doc_counts = [];
if(!empty($inventory)) {
    $ids = array_column($inventory,'id');
    $placeholders = implode(',', array_fill(0,count($ids),'?'));
    $dc_stmt = $db->prepare("SELECT laptop_id, COUNT(*) as cnt FROM laptop_documents WHERE laptop_id IN ($placeholders) GROUP BY laptop_id");
    $dc_stmt->execute($ids);
    foreach($dc_stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $doc_counts[$row['laptop_id']] = (int)$row['cnt'];
    }
}

$edit_item = null;
if(isset($_GET['edit'])) {
    $stmt = $db->prepare("SELECT * FROM laptop_inventory WHERE id = ?");
    $stmt->execute([$_GET['edit']]);
    $edit_item = $stmt->fetch(PDO::FETCH_ASSOC);
}

if(isset($_SESSION['success'])) { $success = $_SESSION['success']; unset($_SESSION['success']); }

// ── Acceptor options: dynamically pulled from users table by role ──────────
$acceptor_stmt = $db->query("
    SELECT id, first_name, middle_name, last_name, role 
    FROM users 
    WHERE role IN ('IT Admin', 'IT Support') 
    ORDER BY role ASC, last_name ASC
");
$acceptor_rows = $acceptor_stmt->fetchAll(PDO::FETCH_ASSOC);

$acceptor_options = [];
foreach ($acceptor_rows as $arow) {
    $full = strtoupper($arow['last_name']) . ', ' . $arow['first_name'];
    if (!empty($arow['middle_name'])) {
        $full .= ' ' . strtoupper(substr($arow['middle_name'], 0, 1)) . '.';
    }
    $acceptor_options[$arow['role']][] = $full;
}

require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebar.php';
?>
<!-- MAIN CONTENT -->
<div class="lg:ml-72 min-h-screen bg-gray-50 p-6 md:p-8 lg:p-10">

    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-8 pb-6 border-b-2 border-gray-200">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">Laptop Inventory</h1>
            <p class="text-lg text-gray-600 mt-1 font-medium">Manage and track all laptop equipment</p>
        </div>
        <div class="flex flex-wrap gap-3">
            <a href="laptop_brands.php" class="px-6 py-3 bg-indigo-600 text-white rounded-xl text-base font-bold hover:bg-indigo-700 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-indigo-700">
                <i class="fas fa-cog"></i> Manage Brands
            </a>
            <button onclick="openAddModal()" class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-[#165c38]">
                <i class="fas fa-plus"></i> Add New Laptop
            </button>
        </div>
    </div>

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

    <!-- FILTERS + TOTAL COUNT BADGE -->
    <div class="flex flex-wrap items-end justify-between gap-4 mb-5">
        <div class="flex flex-wrap items-end gap-4">
            <div class="w-[304px]">
                <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Search</label>
                <div class="relative">
                    <i class="fas fa-search absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                    <input type="text" id="searchInput" placeholder="Search name, serial, asset tag..." value="<?php echo htmlspecialchars($search); ?>"
                           class="w-full pl-10 pr-4 py-2.5 bg-white border-2 border-gray-300 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all hover:border-gray-400">
                </div>
            </div>
            <div class="w-44">
                <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Office</label>
                <div class="relative">
                    <select onchange="applyOfficeFilter(this.value)" class="w-full px-4 py-2.5 pr-10 bg-white border-2 border-gray-300 rounded-xl text-base font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                        <option value="" <?php echo empty($office_filter)?'selected':''; ?>>All Offices</option>
                        <option value="Camerino" <?php echo $office_filter==='Camerino'?'selected':''; ?>>Camerino</option>
                        <option value="Guevarra" <?php echo $office_filter==='Guevarra'?'selected':''; ?>>Guevarra</option>
                    </select>
                    <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none"></i>
                </div>
            </div>
            <div class="w-44">
                <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Status</label>
                <div class="relative">
                    <select id="statusFilter" onchange="applyFilters()" class="w-full px-4 py-2.5 pr-10 bg-white border-2 border-gray-300 rounded-xl text-base font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                        <option value="">All Status</option>
                        <option value="Active"      <?php echo $status_filter==='Active'?'selected':''; ?>>Active</option>
                        <option value="Maintenance" <?php echo $status_filter==='Maintenance'?'selected':''; ?>>Maintenance</option>
                        <option value="Returned"    <?php echo $status_filter==='Returned'?'selected':''; ?>>Returned</option>
                        <option value="Lost"        <?php echo $status_filter==='Lost'?'selected':''; ?>>Lost</option>
                    </select>
                    <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none"></i>
                </div>
            </div>
            <div class="w-52">
                <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Laptop Model</label>
                <div class="relative">
                    <select id="laptopFilter" onchange="applyFilters()" class="w-full px-4 py-2.5 pr-10 bg-white border-2 border-gray-300 rounded-xl text-base font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                        <option value="">All Laptops</option>
                        <?php foreach($laptop_names as $ln): ?>
                            <option value="<?php echo htmlspecialchars($ln['laptop_name']); ?>" <?php echo $laptop_filter===$ln['laptop_name']?'selected':''; ?>><?php echo htmlspecialchars($ln['laptop_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none"></i>
                </div>
            </div>
        </div>
        <!-- Total count badge -->
        <div class="flex items-end pb-0.5">
            <div class="flex items-center gap-3 bg-white border-2 border-gray-200 rounded-xl px-5 py-3 shadow-md">
                <div class="w-10 h-10 bg-[#1e7b4b]/10 rounded-lg flex items-center justify-center border border-[#1e7b4b]/20">
                    <i class="fas fa-laptop text-[#1e7b4b] text-lg"></i>
                </div>
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-wider leading-none mb-1">Showing</p>
                    <p class="text-xl font-bold text-gray-900 leading-none">
                        <?php echo $total_items; ?>
                        <span class="text-base font-semibold text-gray-500 ml-1"><?php echo ($total_items == 1) ? 'laptop' : 'laptops'; ?></span>
                    </p>
                </div>
            </div>
        </div>
    </div>

    <!-- TABLE -->
    <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-lg">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr class="bg-gray-100 border-b border-gray-300">
                        <th rowspan="2" class="text-center px-4 py-4 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300 w-10">#</th>
                        <th rowspan="2" class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300">User</th>
                        <th rowspan="2" class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300">Laptop</th>
                        <th colspan="2" class="text-center px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300">Laptop</th>
                        <th colspan="2" class="text-center px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300">Charger</th>
                        <th rowspan="2" class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300">Date Issued</th>
                        <th rowspan="2" class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300">Status</th>
                        <th rowspan="2" class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300">Setup</th>
                        <th rowspan="2" class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300">PDF Docs</th>
                        <th rowspan="2" class="text-right px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Actions</th>
                    </tr>
                    <tr class="bg-gray-100 border-b-2 border-gray-300">
                        <th class="text-center px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300">Number</th>
                        <th class="text-center px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300">S/N</th>
                        <th class="text-center px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300">Number</th>
                        <th class="text-center px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider border-r border-gray-300">S/N</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(empty($inventory)): ?>
                    <tr><td colspan="12" class="px-6 py-16 text-center bg-gray-50">
                        <i class="fas fa-laptop text-5xl text-gray-300 mb-4 block"></i>
                        <p class="text-xl font-bold text-gray-700">No laptops found</p>
                        <p class="text-base text-gray-500 mt-1">Add a new laptop to get started</p>
                    </td></tr>
                    <?php else: ?>
                        <?php foreach($inventory as $row_num => $item):
                            $doc_count   = $doc_counts[$item['id']] ?? 0;
                            $is_returned = $item['status'] === 'Returned';
                            $status_colors = [
                                'Active'      => 'bg-emerald-100 text-emerald-800 border-emerald-300',
                                'Maintenance' => 'bg-amber-100 text-amber-800 border-amber-300',
                                'Returned'    => 'bg-gray-100 text-gray-700 border-gray-300',
                                'Lost'        => 'bg-red-100 text-red-800 border-red-300',
                            ];
                            $status_class = $status_colors[$item['status']] ?? 'bg-gray-100 text-gray-700 border-gray-300';
                            $notes_colors = [
                                'Hybrid' => 'bg-purple-100 text-purple-800 border-purple-300',
                                'WFH'    => 'bg-blue-100 text-blue-800 border-blue-300',
                            ];
                            $notes_class = $notes_colors[$item['notes']] ?? 'bg-gray-100 text-gray-700 border-gray-300';
                        ?>
                        <tr class="border-b border-gray-200 hover:bg-blue-50/30 transition-colors <?php echo $is_returned ? 'bg-gray-50/60' : ''; ?>">
                            <td class="px-4 py-4 text-center border-r border-gray-200"><span class="text-base font-bold text-gray-400"><?php echo ($offset + $row_num + 1); ?></span></td>
                            <td class="px-5 py-4 border-r border-gray-200">
                                <div class="font-bold text-gray-900 text-base leading-snug"><?php echo htmlspecialchars($item['user_name'] ?? '—'); ?></div>
                                <div class="text-base text-gray-400 mt-0.5"><?php echo $item['user_office'] ?? ''; ?></div>
                            </td>
                            <td class="px-5 py-4 font-semibold text-base text-gray-800 border-r border-gray-200"><?php echo htmlspecialchars($item['laptop_name']); ?></td>
                            <td class="px-5 py-4 font-mono text-base text-center border-r border-gray-200"><?php echo htmlspecialchars($item['laptop_number']); ?></td>
                            <td class="px-5 py-4 font-mono text-base text-center border-r border-gray-200"><?php echo htmlspecialchars($item['laptop_serial']); ?></td>
                            <td class="px-5 py-4 font-mono text-base text-center border-r border-gray-200"><?php echo htmlspecialchars($item['charger_number']); ?></td>
                            <td class="px-5 py-4 font-mono text-base text-center border-r border-gray-200"><?php echo htmlspecialchars($item['charger_serial']); ?></td>
                            <td class="px-5 py-4 border-r border-gray-200"><div class="text-base font-semibold text-gray-800"><?php echo date('M d, Y', strtotime($item['date_issued'])); ?></div></td>
                            <!-- STATUS CELL: dynamic display for Returned status -->
                            <td class="px-5 py-4 border-r border-gray-200 min-w-[175px]">
                                <?php if($is_returned): ?>
                                    <div class="inline-flex flex-col gap-1.5">
                                        <!-- Returned badge -->
                                        <span class="px-3 py-1 <?php echo $status_class; ?> rounded-full text-base font-bold border inline-flex items-center gap-1.5 w-fit">
                                            <i class="fas fa-undo text-xs"></i>Returned
                                        </span>
                                        <!-- Acceptor name -->
                                        <?php if(!empty($item['acceptor_name'])): ?>
                                        <div class="flex items-center gap-1.5">
                                            <i class="fas fa-user-shield text-gray-400 text-xs flex-shrink-0"></i>
                                            <span class="text-xs font-bold text-gray-700"><?php echo htmlspecialchars($item['acceptor_name']); ?></span>
                                        </div>
                                        <?php endif; ?>
                                        <!-- Date returned -->
                                        <?php if(!empty($item['date_returned'])): ?>
                                        <div class="flex items-center gap-1.5">
                                            <i class="fas fa-calendar-check text-gray-400 text-xs flex-shrink-0"></i>
                                            <span class="text-xs font-semibold text-gray-500"><?php echo date('M d, Y', strtotime($item['date_returned'])); ?></span>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <span class="px-3 py-1 <?php echo $status_class; ?> rounded-full text-base font-bold border"><?php echo $item['status']; ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="px-5 py-4 border-r border-gray-200"><span class="px-3 py-1 <?php echo $notes_class; ?> rounded-full text-base font-bold border"><?php echo htmlspecialchars($item['notes'] ?: '—'); ?></span></td>
                            <td class="px-5 py-4 border-r border-gray-200">
                                <button onclick="openDocsModal(<?php echo $item['id']; ?>, '<?php echo htmlspecialchars($item['laptop_name'].' — '.$item['laptop_serial'], ENT_QUOTES); ?>')"
                                        title="<?php echo $doc_count; ?> PDF(s) attached"
                                        class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg text-base font-bold border transition-colors <?php echo $doc_count > 0 ? 'bg-rose-100 hover:bg-rose-200 text-rose-700 border-rose-300' : 'bg-gray-100 hover:bg-gray-200 text-gray-500 border-gray-300'; ?>">
                                    <i class="fas fa-file-pdf"></i> <?php echo $doc_count; ?>/5
                                </button>
                            </td>
                            <td class="px-5 py-4 text-right whitespace-nowrap">
                                <button onclick="openHistoryModal(<?php echo $item['id']; ?>)" class="px-3.5 py-2 bg-blue-500 hover:bg-blue-600 text-white rounded-lg text-base font-bold mr-1 transition-colors inline-flex items-center gap-1 border border-blue-600 shadow-sm" title="View History"><i class="fas fa-history"></i></button>
                                <button onclick='openEditModal(<?php echo json_encode($item); ?>)' class="px-3.5 py-2 bg-amber-400 hover:bg-amber-500 text-gray-900 rounded-lg text-base font-bold mr-1 transition-colors inline-flex items-center gap-1 border border-amber-500 shadow-sm" title="Edit"><i class="fas fa-edit"></i></button>
                                <button onclick="openDeleteModal(<?php echo $item['id']; ?>, '<?php echo htmlspecialchars($item['laptop_name'], ENT_QUOTES); ?>')" class="px-3.5 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-base font-bold transition-colors inline-flex items-center gap-1 border border-rose-700 shadow-sm" title="Delete"><i class="fas fa-trash"></i></button>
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
            <?php if($page > 1): ?><a href="?page=<?php echo $page-1; ?>&office=<?php echo $office_filter; ?>&status=<?php echo $status_filter; ?>&laptop=<?php echo urlencode($laptop_filter); ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">Prev</a><?php else: ?><span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-gray-400 bg-gray-50 cursor-not-allowed text-base font-bold">Prev</span><?php endif; ?>
            <?php
            $start = max(1,$page-2); $end = min($total_pages,$page+2);
            if($start>1){ echo '<a href="?page=1&office='.$office_filter.'&status='.$status_filter.'&laptop='.urlencode($laptop_filter).'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">1</a>'; if($start>2) echo '<span class="px-4 py-2 text-gray-500 font-bold">...</span>'; }
            for($i=$start;$i<=$end;$i++): ?>
                <a href="?page=<?php echo $i; ?>&office=<?php echo $office_filter; ?>&status=<?php echo $status_filter; ?>&laptop=<?php echo urlencode($laptop_filter); ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 rounded-lg text-base font-bold transition-all border-2 <?php echo $i==$page?'bg-[#1e7b4b] text-white border-[#1e7b4b]':'border-gray-300 text-gray-700 hover:bg-gray-100'; ?>"><?php echo $i; ?></a>
            <?php endfor;
            if($end<$total_pages){ if($end<$total_pages-1) echo '<span class="px-4 py-2 text-gray-500 font-bold">...</span>'; echo '<a href="?page='.$total_pages.'&office='.$office_filter.'&status='.$status_filter.'&laptop='.urlencode($laptop_filter).'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">'.$total_pages.'</a>'; } ?>
            <?php if($page < $total_pages): ?><a href="?page=<?php echo $page+1; ?>&office=<?php echo $office_filter; ?>&status=<?php echo $status_filter; ?>&laptop=<?php echo urlencode($laptop_filter); ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-gray-700 hover:bg-gray-100 text-base font-bold">Next</a><?php else: ?><span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-gray-400 bg-gray-50 cursor-not-allowed text-base font-bold">Next</span><?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>


<!-- PDF DOCUMENTS MODAL -->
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
            <div id="docsList" class="space-y-3"><div class="flex items-center justify-center gap-3 py-10 text-gray-400"><i class="fas fa-spinner fa-spin text-2xl"></i></div></div>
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
            <h3 class="text-xl font-bold text-gray-900 flex items-center gap-2"><i class="fas fa-file-pdf text-rose-500"></i><span id="pdfViewerTitle" class="truncate max-w-md text-base"></span></h3>
            <div class="flex items-center gap-2">
                <a id="pdfDownloadLink" href="#" class="px-5 py-2.5 bg-blue-600 text-white rounded-lg text-base font-bold hover:bg-blue-700 flex items-center gap-2 border border-blue-700"><i class="fas fa-download"></i> Download</a>
                <button onclick="closePdfViewer()" class="text-gray-400 hover:text-gray-700 hover:bg-gray-100 p-2 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
            </div>
        </div>
        <div class="flex-1 overflow-hidden rounded-b-2xl"><iframe id="pdfViewerFrame" src="" class="w-full h-full border-0" title="PDF Viewer"></iframe></div>
    </div>
</div>

<!-- DELETE DOC CONFIRM -->
<div id="deleteDocModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-[70] p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md mx-4 shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white"><h3 class="text-xl font-bold text-gray-900">Delete Document</h3></div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200"><i class="fas fa-file-pdf text-3xl text-rose-600"></i></div>
            <p class="text-xl font-bold text-gray-900 mb-3">Delete this document?</p>
            <p class="text-base font-semibold text-rose-700 bg-rose-50 p-3 rounded-xl border-2 border-rose-200 truncate" id="deleteDocFileName"></p>
            <p class="text-base text-gray-500 mt-3 bg-gray-100 p-3 rounded-xl font-medium">This action cannot be undone.</p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button onclick="closeDeleteDocModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <button onclick="confirmDeleteDoc()" id="confirmDeleteDocBtn" class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 border-2 border-rose-700 shadow-lg transition-colors inline-flex items-center gap-2"><i class="fas fa-trash-alt"></i>Delete</button>
        </div>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     ADD LAPTOP MODAL
══════════════════════════════════════════════════════════ -->
<div id="addModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div id="addModalBox" class="bg-white rounded-2xl w-full max-w-3xl mx-4 max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200 transition-all duration-300">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <div><h3 class="text-xl font-bold text-gray-900">Add New Laptop</h3><p class="text-base text-gray-500 mt-0.5 font-medium">Fill in all required details</p></div>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="expandModal('addModalBox','addExpandIcon')" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors" title="Expand"><i id="addExpandIcon" class="fas fa-expand-alt text-lg"></i></button>
                    <button onclick="closeAddModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
                </div>
            </div>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_laptop">
            <div class="p-8 space-y-6">
                <!-- Section 1 -->
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest mb-4 pb-2 border-b-2 border-gray-200 flex items-center gap-2">
                        <span class="w-6 h-6 bg-[#1e7b4b] text-white rounded-full flex items-center justify-center text-sm font-bold">1</span> Laptop Information
                    </p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Brand / Model <span class="text-red-500">*</span></label>
                            <select name="laptop_name" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                                <option value="">— Select Brand —</option>
                                <?php foreach($laptop_brands as $brand): ?>
                                    <option value="<?php echo htmlspecialchars($brand['brand_name']); ?>"><?php echo htmlspecialchars($brand['brand_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="text-base text-gray-400 mt-1.5"><a href="laptop_brands.php" class="text-[#1e7b4b] hover:underline font-medium"><i class="fas fa-cog mr-1"></i>Manage Brands</a></p>
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Serial Number <span class="text-red-500">*</span></label>
                            <input type="text" name="laptop_serial" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all" placeholder="e.g., DL5420-2024-001">
                        </div>
                        <div class="md:col-span-2">
                            <label class="block text-base font-bold text-gray-700 mb-2">Number / Asset Tag <span class="text-red-500">*</span></label>
                            <input type="text" name="laptop_number" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all" placeholder="e.g., LAP-001">
                        </div>
                    </div>
                </div>
                <!-- Section 2 -->
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest mb-4 pb-2 border-b-2 border-gray-200 flex items-center gap-2">
                        <span class="w-6 h-6 bg-[#1e7b4b] text-white rounded-full flex items-center justify-center text-sm font-bold">2</span> Charger Information
                    </p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Charger Serial Number <span class="text-red-500">*</span></label>
                            <input type="text" name="charger_serial" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all" placeholder="e.g., CH-DL-001">
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Charger Number / Asset Tag <span class="text-red-500">*</span></label>
                            <input type="text" name="charger_number" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all" placeholder="e.g., CH-001">
                        </div>
                    </div>
                </div>
                <!-- Section 3 -->
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest mb-4 pb-2 border-b-2 border-gray-200 flex items-center gap-2">
                        <span class="w-6 h-6 bg-[#1e7b4b] text-white rounded-full flex items-center justify-center text-sm font-bold">3</span> Assignment Details
                    </p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Assign to User</label>
                            <select name="user_id" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                                <option value="">— Unassigned —</option>
                                <?php foreach($available_users as $user):
                                    $uf = strtoupper($user['last_name'].', '.$user['first_name']);
                                    if(!empty($user['middle_name'])) $uf .= ' '.strtoupper(substr($user['middle_name'],0,1)).'.';
                                ?>
                                    <option value="<?php echo $user['id']; ?>"><?php echo htmlspecialchars($uf); ?> (<?php echo $user['office']; ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Date Issued <span class="text-red-500">*</span></label>
                            <input type="date" name="date_issued" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all" value="<?php echo date('Y-m-d'); ?>">
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Status <span class="text-red-500">*</span></label>
                            <select name="status" id="add_status" required onchange="toggleReturnedFields('add')"
                                    class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                                <option value="Active">Active</option>
                                <option value="Maintenance">Maintenance</option>
                                <option value="Returned">Returned</option>
                                <option value="Lost">Lost</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Setup Type <span class="text-red-500">*</span></label>
                            <select name="notes" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                                <option value="">— Select Setup Type —</option>
                                <option value="Hybrid">Hybrid</option>
                                <option value="WFH">WFH</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- ══ RETURNED FIELDS (Add) — shown only when status = Returned ══ -->
                <div id="add_returned_section" class="hidden">
                    <div class="bg-gradient-to-br from-gray-50 to-white border-2 border-gray-400 rounded-2xl p-5 space-y-4">
                        <div class="flex items-center gap-3 mb-1">
                            <div class="w-10 h-10 bg-gray-700 rounded-xl flex items-center justify-center shadow-md flex-shrink-0">
                                <i class="fas fa-undo text-white text-base"></i>
                            </div>
                            <div>
                                <p class="text-base font-bold text-gray-800">Return Information</p>
                                <p class="text-sm text-gray-500">Provide details about who accepted the returned laptop</p>
                            </div>
                        </div>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                            <div>
                                <label class="block text-base font-bold text-gray-700 mb-2">Accepted By <span class="text-red-500">*</span></label>
                                <div class="relative">
                                    <select name="acceptor_name" id="add_acceptor_name"
                                            class="w-full px-4 py-3 pr-10 border-2 border-gray-300 rounded-xl text-base font-medium focus:border-gray-600 focus:ring-4 focus:ring-gray-500/10 transition-all appearance-none bg-white">
                                        <option value="">— Select Acceptor —</option>
                                        <?php foreach($acceptor_options as $group_label => $members): ?>
                                            <optgroup label="<?php echo htmlspecialchars($group_label); ?>">
                                                <?php foreach($members as $member): ?>
                                                    <option value="<?php echo htmlspecialchars($member); ?>"><?php echo htmlspecialchars($member); ?></option>
                                                <?php endforeach; ?>
                                            </optgroup>
                                        <?php endforeach; ?>
                                    </select>
                                    <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
                                </div>
                            </div>
                            <div>
                                <label class="block text-base font-bold text-gray-700 mb-2">Date Returned <span class="text-red-500">*</span></label>
                                <input type="date" name="date_returned" id="add_date_returned"
                                       class="w-full px-4 py-3 border-2 border-gray-300 rounded-xl text-base font-medium focus:border-gray-600 focus:ring-4 focus:ring-gray-500/10 transition-all"
                                       value="<?php echo date('Y-m-d'); ?>">
                            </div>
                        </div>
                    </div>
                </div>

            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white sticky bottom-0">
                <button type="button" onclick="closeAddModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-[#165c38]"><i class="fas fa-save"></i> Save Laptop</button>
            </div>
        </form>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     EDIT LAPTOP MODAL (user is READ-ONLY)
══════════════════════════════════════════════════════════ -->
<div id="editModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div id="editModalBox" class="bg-white rounded-2xl w-full max-w-3xl mx-4 max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200 transition-all duration-300">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <div><h3 class="text-xl font-bold text-gray-900">Edit Laptop</h3><p class="text-base text-gray-500 mt-0.5 font-medium">Update the laptop information</p></div>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="expandModal('editModalBox','editExpandIcon')" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors" title="Expand"><i id="editExpandIcon" class="fas fa-expand-alt text-lg"></i></button>
                    <button onclick="closeEditModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
                </div>
            </div>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="save_laptop">
            <input type="hidden" name="laptop_id" id="edit_laptop_id">
            <div class="p-8 space-y-6">
                <!-- Section 1 -->
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest mb-4 pb-2 border-b-2 border-gray-200 flex items-center gap-2">
                        <span class="w-6 h-6 bg-amber-500 text-white rounded-full flex items-center justify-center text-sm font-bold">1</span> Laptop Information
                    </p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Brand / Model <span class="text-red-500">*</span></label>
                            <select name="laptop_name" id="edit_laptop_name" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                                <option value="">— Select Brand —</option>
                                <?php foreach($laptop_brands as $brand): ?>
                                    <option value="<?php echo htmlspecialchars($brand['brand_name']); ?>"><?php echo htmlspecialchars($brand['brand_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="text-base text-gray-400 mt-1.5"><a href="laptop_brands.php" class="text-amber-600 hover:underline font-medium"><i class="fas fa-cog mr-1"></i>Manage Brands</a></p>
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Serial Number <span class="text-red-500">*</span></label>
                            <input type="text" name="laptop_serial" id="edit_laptop_serial" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                        </div>
                        <div class="md:col-span-2">
                            <label class="block text-base font-bold text-gray-700 mb-2">Number / Asset Tag <span class="text-red-500">*</span></label>
                            <input type="text" name="laptop_number" id="edit_laptop_number" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                        </div>
                    </div>
                </div>
                <!-- Section 2 -->
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest mb-4 pb-2 border-b-2 border-gray-200 flex items-center gap-2">
                        <span class="w-6 h-6 bg-amber-500 text-white rounded-full flex items-center justify-center text-sm font-bold">2</span> Charger Information
                    </p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Charger Serial Number <span class="text-red-500">*</span></label>
                            <input type="text" name="charger_serial" id="edit_charger_serial" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Charger Number / Asset Tag <span class="text-red-500">*</span></label>
                            <input type="text" name="charger_number" id="edit_charger_number" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-mono focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                        </div>
                    </div>
                </div>
                <!-- Section 3 -->
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest mb-4 pb-2 border-b-2 border-gray-200 flex items-center gap-2">
                        <span class="w-6 h-6 bg-amber-500 text-white rounded-full flex items-center justify-center text-sm font-bold">3</span> Assignment Details
                    </p>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                        <!-- READ-ONLY user display -->
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Assigned User</label>
                            <div class="flex items-center gap-3 p-3 bg-amber-50 border-2 border-amber-200 rounded-xl">
                                <div class="w-9 h-9 bg-amber-100 rounded-lg flex items-center justify-center flex-shrink-0 border border-amber-300">
                                    <i class="fas fa-user-check text-amber-600 text-base"></i>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <p class="text-base font-bold text-gray-800 truncate" id="editAssignedName">—</p>
                                    <p class="text-base text-gray-500" id="editAssignedOffice">—</p>
                                </div>
                                <span id="editAssignedBadge" class="px-2 py-1 bg-amber-100 text-amber-700 border border-amber-300 rounded-full text-sm font-bold whitespace-nowrap">Assigned</span>
                            </div>
                            <p class="text-base text-gray-400 mt-1.5 flex items-center gap-1">
                                <i class="fas fa-lock text-amber-400/80 text-sm"></i>
                                View-only — cannot be changed here
                            </p>
                            <input type="hidden" name="user_id" id="edit_user_id">
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Date Issued <span class="text-red-500">*</span></label>
                            <input type="date" name="date_issued" id="edit_date_issued" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Status <span class="text-red-500">*</span></label>
                            <select name="status" id="edit_status" required onchange="toggleReturnedFields('edit')"
                                    class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                                <option value="Active">Active</option>
                                <option value="Maintenance">Maintenance</option>
                                <option value="Returned">Returned</option>
                                <option value="Lost">Lost</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Setup Type <span class="text-red-500">*</span></label>
                            <select name="notes" id="edit_notes" required class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all">
                                <option value="">— Select Setup Type —</option>
                                <option value="Hybrid">Hybrid</option>
                                <option value="WFH">WFH</option>
                            </select>
                        </div>
                    </div>
                </div>

                <!-- ══ RETURNED FIELDS (Edit) — shown only when status = Returned ══ -->
                <div id="edit_returned_section" class="hidden">
                    <div class="bg-gradient-to-br from-gray-50 to-white border-2 border-gray-400 rounded-2xl p-5 space-y-4">
                        <div class="flex items-center gap-3 mb-1">
                            <div class="w-10 h-10 bg-gray-700 rounded-xl flex items-center justify-center shadow-md flex-shrink-0">
                                <i class="fas fa-undo text-white text-base"></i>
                            </div>
                            <div>
                                <p class="text-base font-bold text-gray-800">Return Information</p>
                                <p class="text-sm text-gray-500">Provide details about who accepted the returned laptop</p>
                            </div>
                        </div>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                            <div>
                                <label class="block text-base font-bold text-gray-700 mb-2">Accepted By <span class="text-red-500">*</span></label>
                                <div class="relative">
                                    <select name="acceptor_name" id="edit_acceptor_name"
                                            class="w-full px-4 py-3 pr-10 border-2 border-gray-300 rounded-xl text-base font-medium focus:border-gray-600 focus:ring-4 focus:ring-gray-500/10 transition-all appearance-none bg-white">
                                        <option value="">— Select Acceptor —</option>
                                        <?php foreach($acceptor_options as $group_label => $members): ?>
                                            <optgroup label="<?php echo htmlspecialchars($group_label); ?>">
                                                <?php foreach($members as $member): ?>
                                                    <option value="<?php echo htmlspecialchars($member); ?>"><?php echo htmlspecialchars($member); ?></option>
                                                <?php endforeach; ?>
                                            </optgroup>
                                        <?php endforeach; ?>
                                    </select>
                                    <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
                                </div>
                            </div>
                            <div>
                                <label class="block text-base font-bold text-gray-700 mb-2">Date Returned <span class="text-red-500">*</span></label>
                                <input type="date" name="date_returned" id="edit_date_returned"
                                       class="w-full px-4 py-3 border-2 border-gray-300 rounded-xl text-base font-medium focus:border-gray-600 focus:ring-4 focus:ring-gray-500/10 transition-all">
                            </div>
                        </div>
                    </div>
                </div>

            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white sticky bottom-0">
                <button type="button" onclick="closeEditModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-amber-400 text-gray-900 rounded-xl text-base font-bold hover:bg-amber-500 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-amber-500"><i class="fas fa-save"></i> Update Laptop</button>
            </div>
        </form>
    </div>
</div>


<!-- HISTORY MODAL -->
<div id="historyModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-4xl mx-4 max-h-[90vh] overflow-y-auto shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-blue-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <div><h3 class="text-xl font-bold text-gray-900 flex items-center gap-3"><i class="fas fa-history text-blue-600"></i>Laptop History</h3><p class="text-base text-gray-500 mt-0.5 font-medium">Assignment and status change log</p></div>
                <button onclick="closeHistoryModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
            </div>
        </div>
        <div class="p-8">
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr class="bg-gray-100 border-b-2 border-gray-300">
                            <th class="text-left px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">Date</th>
                            <th class="text-left px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">Action</th>
                            <th class="text-left px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">User</th>
                            <th class="text-left px-5 py-3 text-base font-bold text-gray-600 uppercase tracking-wider">Notes</th>
                        </tr>
                    </thead>
                    <tbody id="historyTableBody"><tr><td colspan="4" class="px-5 py-8 text-center text-gray-500">Loading history...</td></tr></tbody>
                </table>
            </div>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-blue-50/30 sticky bottom-0">
            <button onclick="closeHistoryModal()" class="px-6 py-3 bg-blue-600 text-white rounded-xl text-base font-bold hover:bg-blue-700 transition-colors border-2 border-blue-700 shadow-lg">Close</button>
        </div>
    </div>
</div>


<!-- DELETE LAPTOP MODAL -->
<div id="deleteModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md mx-4 shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white"><h3 class="text-xl font-bold text-gray-900">Delete Laptop</h3></div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200"><i class="fas fa-trash text-xl text-rose-600"></i></div>
            <p class="text-xl font-bold text-gray-900 mb-2">Are you sure?</p>
            <p class="text-base text-gray-600 mb-3 font-medium">You are about to delete laptop:</p>
            <p class="text-base font-extrabold text-gray-900 mb-4 bg-gray-50 p-3 rounded-xl border-2 border-gray-200" id="delete_item_name"></p>
            <p class="text-base text-gray-600 bg-rose-50 p-3 rounded-xl border-2 border-rose-200 font-medium"><i class="fas fa-exclamation-triangle text-rose-600 mr-2"></i>This action cannot be undone. All attached PDFs will also be deleted.</p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button onclick="closeDeleteModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <form method="POST" class="inline">
                <input type="hidden" name="delete_id" id="delete_id">
                <button type="submit" class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 transition-colors border-2 border-rose-700 shadow-lg inline-flex items-center gap-2"><i class="fas fa-trash"></i>Delete Permanently</button>
            </form>
        </div>
    </div>
</div>


<script>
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

// ══════════════════════════════════════════════════════════════
// RETURNED SECTION TOGGLE — show/hide when status = Returned
// ══════════════════════════════════════════════════════════════
function toggleReturnedFields(prefix) {
    const statusEl = document.getElementById(prefix + '_status');
    const section  = document.getElementById(prefix + '_returned_section');
    const acceptor = document.getElementById(prefix + '_acceptor_name');
    const dateRet  = document.getElementById(prefix + '_date_returned');
    if (!statusEl || !section) return;

    if (statusEl.value === 'Returned') {
        section.classList.remove('hidden');
        if (acceptor) acceptor.required = true;
        if (dateRet)  dateRet.required  = true;
    } else {
        section.classList.add('hidden');
        if (acceptor) { acceptor.required = false; acceptor.value = ''; }
        if (dateRet)  { dateRet.required  = false; dateRet.value  = ''; }
    }
}

// ── PDF DOCS ──────────────────────────────────────────────────
let currentLaptopId    = null;
let pendingDeleteDocId = null;

function openDocsModal(laptopId, label) {
    currentLaptopId = laptopId;
    document.getElementById('docsModalSubtitle').textContent = label;
    document.getElementById('docsModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    loadLaptopDocs();
}
function closeDocsModal() { document.getElementById('docsModal').classList.add('hidden'); document.body.style.overflow = 'auto'; currentLaptopId = null; }

function loadLaptopDocs() {
    const list  = document.getElementById('docsList');
    const count = document.getElementById('docsCountLabel');
    const label = document.getElementById('uploadLabel');
    const input = document.getElementById('docFileInput');
    list.innerHTML = `<div class="flex items-center justify-center gap-3 py-10 text-gray-400"><i class="fas fa-spinner fa-spin text-2xl"></i><span>Loading...</span></div>`;
    fetch(`laptop_documents.php?laptop_id=${currentLaptopId}`)
        .then(r => r.json())
        .then(data => {
            const n = data.count || 0;
            count.textContent = `${n} / 5 files`;
            if (n >= 5) { label.classList.add('opacity-40','pointer-events-none'); input.disabled = true; }
            else { label.classList.remove('opacity-40','pointer-events-none'); input.disabled = false; }
            if (!data.documents || n === 0) {
                list.innerHTML = `<div class="text-center py-12 bg-gray-50 rounded-xl border-2 border-dashed border-gray-300"><i class="fas fa-file-pdf text-5xl text-gray-200 mb-3 block"></i><p class="text-base font-semibold text-gray-400">No PDFs attached yet</p></div>`;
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
    fd.append('action','upload'); fd.append('laptop_id', currentLaptopId); fd.append('pdf_file', file);
    fetch('laptop_documents.php', { method:'POST', body:fd })
        .then(r => r.json())
        .then(data => {
            progress.classList.add('hidden'); input.value = '';
            if (data.success) {
                result.innerHTML = `<div class="p-3 bg-emerald-50 border-2 border-emerald-200 text-emerald-800 rounded-xl font-semibold flex items-center gap-2"><i class="fas fa-check-circle"></i>${data.message}</div>`;
                result.classList.remove('hidden'); loadLaptopDocs();
                setTimeout(() => result.classList.add('hidden'), 4000);
            } else {
                result.innerHTML = `<div class="p-3 bg-red-50 border-2 border-red-200 text-red-800 rounded-xl font-semibold flex items-center gap-2"><i class="fas fa-exclamation-circle"></i>${data.message}</div>`;
                result.classList.remove('hidden');
            }
        })
        .catch(() => { progress.classList.add('hidden'); input.value = ''; result.innerHTML = `<div class="p-3 bg-red-50 border-2 border-red-200 text-red-800 rounded-xl font-semibold">Upload failed. Try again.</div>`; result.classList.remove('hidden'); });
}

function viewPdf(docId, fileName) {
    const url = `laptop_documents.php?view=${docId}`;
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
    if (!pendingDeleteDocId) return;
    const btn = document.getElementById('confirmDeleteDocBtn');
    btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i>Deleting...'; btn.disabled = true;
    const fd = new FormData(); fd.append('action','delete'); fd.append('doc_id', pendingDeleteDocId);
    fetch('laptop_documents.php', { method:'POST', body:fd }).then(r => r.json()).then(data => {
        btn.innerHTML = '<i class="fas fa-trash-alt mr-2"></i>Delete'; btn.disabled = false;
        closeDeleteDocModal(); if (data.success) loadLaptopDocs();
    }).catch(() => { btn.innerHTML = '<i class="fas fa-trash-alt mr-2"></i>Delete'; btn.disabled = false; closeDeleteDocModal(); });
}

// All users for read-only display
const allUsersData = <?php echo json_encode($all_users); ?>;

// Acceptor options for JS-side selection matching (grouped)
const acceptorOptions = <?php echo json_encode($acceptor_options); ?>;

function openAddModal()  { document.getElementById('addModal').classList.remove('hidden'); document.body.style.overflow = 'hidden'; }
function closeAddModal() {
    if (expandState['addModalBox']) expandModal('addModalBox','addExpandIcon');
    document.getElementById('addModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

function openEditModal(item) {
    document.getElementById('edit_laptop_id').value      = item.id;
    document.getElementById('edit_laptop_name').value    = item.laptop_name;
    document.getElementById('edit_laptop_serial').value  = item.laptop_serial;
    document.getElementById('edit_laptop_number').value  = item.laptop_number;
    document.getElementById('edit_charger_serial').value = item.charger_serial;
    document.getElementById('edit_charger_number').value = item.charger_number;
    document.getElementById('edit_date_issued').value    = item.date_issued;
    document.getElementById('edit_status').value         = item.status;
    document.getElementById('edit_notes').value          = item.notes || '';
    document.getElementById('edit_user_id').value        = item.user_id || '';

    // Populate returned fields
    if (item.status === 'Returned') {
        document.getElementById('edit_returned_section').classList.remove('hidden');
        document.getElementById('edit_acceptor_name').value    = item.acceptor_name  || '';
        document.getElementById('edit_date_returned').value    = item.date_returned  || '';
        document.getElementById('edit_acceptor_name').required = true;
        document.getElementById('edit_date_returned').required = true;
    } else {
        document.getElementById('edit_returned_section').classList.add('hidden');
        document.getElementById('edit_acceptor_name').value    = '';
        document.getElementById('edit_date_returned').value    = '';
        document.getElementById('edit_acceptor_name').required = false;
        document.getElementById('edit_date_returned').required = false;
    }

    // Read-only assigned user display
    if (item.user_id) {
        const user = allUsersData.find(u => u.id == item.user_id);
        if (user) {
            const nameStr = user.last_name.toUpperCase() + ', ' + user.first_name.toUpperCase() +
                            (user.middle_name ? ' ' + user.middle_name.charAt(0).toUpperCase() + '.' : '');
            document.getElementById('editAssignedName').textContent   = nameStr;
            document.getElementById('editAssignedOffice').textContent = user.office || '—';
            document.getElementById('editAssignedBadge').textContent  = 'Assigned';
            document.getElementById('editAssignedBadge').className    = 'px-2 py-1 bg-amber-100 text-amber-700 border border-amber-300 rounded-full text-sm font-bold whitespace-nowrap';
        } else {
            document.getElementById('editAssignedName').textContent   = 'Unknown User';
            document.getElementById('editAssignedOffice').textContent = '—';
            document.getElementById('editAssignedBadge').textContent  = 'Assigned';
        }
    } else {
        document.getElementById('editAssignedName').textContent   = 'No user assigned';
        document.getElementById('editAssignedOffice').textContent = '—';
        document.getElementById('editAssignedBadge').textContent  = 'Unassigned';
        document.getElementById('editAssignedBadge').className    = 'px-2 py-1 bg-gray-100 text-gray-600 border border-gray-300 rounded-full text-sm font-bold whitespace-nowrap';
    }

    document.getElementById('editModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeEditModal() {
    if (expandState['editModalBox']) expandModal('editModalBox','editExpandIcon');
    document.getElementById('editModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

function openDeleteModal(id, name) {
    document.getElementById('delete_item_name').innerText = name;
    document.getElementById('delete_id').value = id;
    document.getElementById('deleteModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeDeleteModal() { document.getElementById('deleteModal').classList.add('hidden'); document.body.style.overflow = 'auto'; }

function openHistoryModal(id) {
    document.getElementById('historyModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    fetch(`get_laptop_history.php?id=${id}`)
        .then(r => r.json())
        .then(data => {
            let html = '';
            if(data.length === 0) {
                html = '<tr><td colspan="4" class="px-5 py-8 text-center text-gray-500">No history found</td></tr>';
            } else {
                const actionColors = {'Issued':'bg-emerald-100 text-emerald-800 border-emerald-300','Returned':'bg-gray-100 text-gray-700 border-gray-300','Maintenance':'bg-amber-100 text-amber-800 border-amber-300','Transferred':'bg-blue-100 text-blue-800 border-blue-300'};
                data.forEach(item => {
                    const ac = actionColors[item.action] || 'bg-gray-100 text-gray-700 border-gray-300';
                    html += `<tr class="border-b border-gray-200 hover:bg-blue-50/30">
                        <td class="px-5 py-3 text-base font-semibold text-gray-800">${item.date}</td>
                        <td class="px-5 py-3"><span class="px-3 py-1 ${ac} rounded-full text-base font-bold border">${item.action}</span></td>
                        <td class="px-5 py-3 text-base">${item.user_name || '—'}</td>
                        <td class="px-5 py-3 text-base text-gray-600">${item.notes || '—'}</td>
                    </tr>`;
                });
            }
            document.getElementById('historyTableBody').innerHTML = html;
        })
        .catch(() => { document.getElementById('historyTableBody').innerHTML = '<tr><td colspan="4" class="px-5 py-8 text-center text-red-500">Error loading history</td></tr>'; });
}
function closeHistoryModal() { document.getElementById('historyModal').classList.add('hidden'); document.body.style.overflow = 'auto'; }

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
    url.searchParams.set('status', document.getElementById('statusFilter').value);
    url.searchParams.set('laptop', document.getElementById('laptopFilter').value);
    url.searchParams.set('page', '1');
    window.location.href = url.toString();
}

function applyOfficeFilter(val) {
    const url = new URL(window.location.href);
    if (val) url.searchParams.set('office', val); else url.searchParams.delete('office');
    url.searchParams.set('page', '1');
    window.location.href = url.toString();
}

document.addEventListener('keydown', function(e) {
    if(e.key === 'Escape') {
        closePdfViewer(); closeDeleteDocModal(); closeDocsModal();
        closeAddModal(); closeEditModal(); closeDeleteModal(); closeHistoryModal();
    }
});
window.addEventListener('click', function(e) {
    if(e.target.classList.contains('fixed')) {
        closeDocsModal(); closePdfViewer(); closeDeleteDocModal();
        closeAddModal(); closeEditModal(); closeDeleteModal(); closeHistoryModal();
    }
});

<?php if($edit_item): ?>
window.addEventListener('load', function() { openEditModal(<?php echo json_encode($edit_item); ?>); });
<?php endif; ?>
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>