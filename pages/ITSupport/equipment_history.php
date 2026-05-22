<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

$db = (new Database())->getConnection();

// Current user
$current_user_id = $_SESSION['user_id'] ?? 0;
$stmt = $db->prepare("SELECT profile_image, first_name, last_name, email, role FROM users WHERE id = ?");
$stmt->execute([$current_user_id]);
$current_user = $stmt->fetch(PDO::FETCH_ASSOC);
$user_name    = ($current_user['first_name'] ?? '') . ' ' . ($current_user['last_name'] ?? '');
$first_letter = strtoupper(substr($current_user['first_name'] ?? 'U', 0, 1));
$role         = $current_user['role'] ?? '';

// FILTERS
$office_filter = $_GET['office'] ?? '';
$action_filter = $_GET['action'] ?? '';
$search        = $_GET['search'] ?? '';
$page          = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit         = 10;
$offset        = ($page - 1) * $limit;

// BUILD QUERY
$where_clause = "WHERE 1=1";
$params = [];

if(!empty($office_filter)) {
    $where_clause .= " AND ei.office = ?";
    $params[] = $office_filter;
}
if(!empty($action_filter)) {
    $where_clause .= " AND eh.action = ?";
    $params[] = $action_filter;
}
if(!empty($search)) {
    $where_clause .= " AND (eh.equipment_name LIKE ? OR eh.notes LIKE ?)";
    $sp = "%$search%";
    $params[] = $sp;
    $params[] = $sp;
}

// COUNT
$count_stmt = $db->prepare("SELECT COUNT(*) as total FROM equipment_history eh LEFT JOIN equipment_inventory ei ON eh.equipment_id = ei.id $where_clause");
$count_stmt->execute($params);
$total_items = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
$total_pages = ceil($total_items / $limit);

// GET HISTORY
$sql = "SELECT eh.*, CONCAT(u.last_name, ', ', u.first_name) as changed_by_name, ei.office as equipment_office
        FROM equipment_history eh
        LEFT JOIN users u ON eh.changed_by = u.id
        LEFT JOIN equipment_inventory ei ON eh.equipment_id = ei.id
        $where_clause
        ORDER BY eh.changed_at DESC
        LIMIT ? OFFSET ?";
$stmt = $db->prepare($sql);
$pi = 1;
foreach($params as $p) { $stmt->bindValue($pi, $p, PDO::PARAM_STR); $pi++; }
$stmt->bindValue($pi, $limit, PDO::PARAM_INT); $pi++;
$stmt->bindValue($pi, $offset, PDO::PARAM_INT);
$stmt->execute();
$history = $stmt->fetchAll(PDO::FETCH_ASSOC);

require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebar.php';
?>

<div class="lg:ml-72 min-h-screen bg-gray-50 p-6 md:p-8 lg:p-10">

    <!-- ══════════════════════ HEADER ══════════════════════ -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-8 pb-6 border-b-2 border-gray-200">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">Equipment History</h1>
            <p class="text-lg text-gray-600 mt-1 font-medium">Track all changes and updates to equipment inventory</p>

            <!-- Breadcrumb -->
            <nav class="flex items-center gap-2 mt-2 text-m font-medium text-gray-400">
                <a href="equipments.php" class="hover:text-[#1e7b4b] transition-colors flex items-center gap-1.5">
                    <i class="fas fa-boxes  text-m"></i>
                    Equipment Inventory
                </a>
                <i class="fas fa-chevron-right text-m text-gray-300"></i>
                <span class="text-[#1e7b4b] font-semibold flex items-center gap-1.5">
                    <i class="fas fa-history text-m"></i>
                    History
                </span>
            </nav>
        </div>
         <!-- Back button pushed right -->
        <div class="ml-auto flex items-end">
            <a href="equipments.php"
               class="px-5 py-3 bg-gray-700 text-white rounded-xl text-m font-bold hover:bg-gray-800 transition-colors shadow-md flex items-center gap-2 border-2 border-gray-800">
                <i class="fas fa-arrow-left"></i> Back to Inventory
            </a>
        </div>
    </div>

    <!-- ══════════════════════ FILTERS ══════════════════════ -->
    <div class="flex flex-wrap items-end gap-4 mb-5">
        <!-- Search -->
        <div class="w-72">
            <label class="block text-m font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Search</label>
            <div class="relative">
                <i class="fas fa-search absolute left-4 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                <input type="text" id="searchInput" placeholder="Search equipment name..."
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
        <!-- Action -->
        <div class="w-44">
            <label class="block text-m font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Action</label>
            <div class="relative">
                <select id="actionFilter" onchange="applyFilters()"
                        class="w-full px-4 py-3 pr-10 bg-white border-2 border-gray-300 rounded-xl text-m font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                    <option value="">All Actions</option>
                    <option value="CREATED" <?php echo $action_filter=='CREATED' ? 'selected' : ''; ?>>Created</option>
                    <option value="UPDATED" <?php echo $action_filter=='UPDATED' ? 'selected' : ''; ?>>Updated</option>
                    <option value="DELETED" <?php echo $action_filter=='DELETED' ? 'selected' : ''; ?>>Deleted</option>
                </select>
                <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
            </div>
        </div>
    </div>

    <!-- ══════════════════════ TABLE ══════════════════════ -->
    <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-lg">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr class="bg-gray-100 border-b-2 border-gray-300">
                        <th class="text-left px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Date & Time</th>
                        <th class="text-left px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Equipment</th>
                        <th class="text-left px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Office</th>
                        <th class="text-left px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Action</th>
                        <th class="text-center px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Qty Before</th>
                        <th class="text-center px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Qty After</th>
                        <th class="text-left px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Changed By</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(empty($history)): ?>
                    <tr>
                        <td colspan="7" class="px-6 py-16 text-center bg-gray-50">
                            <i class="fas fa-history text-xl text-gray-300 mb-4 block"></i>
                            <p class="text-lg font-bold text-gray-700">No history records found</p>
                            <p class="text-m text-gray-500 mt-1">Try adjusting your filters</p>
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php foreach($history as $item): ?>
                        <tr class="border-b border-gray-200 hover:bg-blue-50/30 transition-colors">
                            <!-- Date & Time -->
                            <td class="px-5 py-4">
                                <div class="text-m font-bold text-gray-900"><?php echo date('M j, Y', strtotime($item['changed_at'])); ?></div>
                                <div class="text-m text-gray-500 mt-0.5"><?php echo date('h:i A', strtotime($item['changed_at'])); ?></div>
                            </td>
                            <!-- Equipment -->
                            <td class="px-5 py-4">
                                <span class="font-bold text-gray-900 text-m"><?php echo htmlspecialchars($item['equipment_name']); ?></span>
                            </td>
                            <!-- Office -->
                            <td class="px-5 py-4">
                                <?php if($item['equipment_office']): ?>
                                    <?php $oc = $item['equipment_office']=='Camerino' ? 'bg-indigo-100 text-indigo-800 border-indigo-300' : 'bg-rose-100 text-rose-800 border-rose-300'; ?>
                                    <span class="px-3 py-1 <?php echo $oc; ?> rounded-full text-m font-bold border"><?php echo htmlspecialchars($item['equipment_office']); ?></span>
                                <?php else: ?>
                                    <span class="text-m text-gray-400 italic">—</span>
                                <?php endif; ?>
                            </td>
                            <!-- Action -->
                            <td class="px-5 py-4">
                                <?php
                                $ac = [
                                    'CREATED' => 'bg-emerald-100 text-emerald-800 border-emerald-300',
                                    'UPDATED' => 'bg-sky-100 text-sky-800 border-sky-300',
                                    'DELETED' => 'bg-rose-100 text-rose-800 border-rose-300',
                                ];
                                $action_class = $ac[$item['action']] ?? 'bg-gray-100 text-gray-800 border-gray-300';
                                ?>
                                <span class="px-3 py-1 <?php echo $action_class; ?> rounded-full text-m font-bold border"><?php echo $item['action']; ?></span>
                            </td>
                            <!-- Qty Before -->
                            <td class="px-5 py-4 text-center">
                                <span class="text-m font-bold text-gray-700"><?php echo $item['quantity_before']; ?></span>
                            </td>
                            <!-- Qty After -->
                            <td class="px-5 py-4 text-center">
                                <?php
                                $after  = $item['quantity_after'];
                                $before = $item['quantity_before'];
                                $color  = $after > $before ? 'text-emerald-600' : ($after < $before ? 'text-rose-600' : 'text-gray-700');
                                $icon   = $after > $before ? 'fa-arrow-up' : ($after < $before ? 'fa-arrow-down' : '');
                                ?>
                                <span class="text-m font-bold <?php echo $color; ?>">
                                    <?php echo $after; ?>
                                    <?php if($icon): ?><i class="fas <?php echo $icon; ?> text-m ml-1"></i><?php endif; ?>
                                </span>
                            </td>
                            <!-- Changed By -->
                            <td class="px-5 py-4">
                                <span class="text-m text-gray-700 font-medium"><?php echo htmlspecialchars($item['changed_by_name'] ?? '—'); ?></span>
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
        <p class="text-m font-semibold text-gray-600">Page <?php echo $page; ?> of <?php echo $total_pages; ?> (<?php echo $total_items; ?> records)</p>
        <div class="flex items-center gap-2">
            <?php if($page > 1): ?>
                <a href="?page=<?php echo $page-1; ?>&office=<?php echo $office_filter; ?>&action=<?php echo $action_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m text-gray-700 hover:bg-gray-100 font-bold">Prev</a>
            <?php else: ?>
                <span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-m text-gray-400 bg-gray-50 cursor-not-allowed font-bold">Prev</span>
            <?php endif; ?>
            <?php
            $start = max(1, $page - 2); $end = min($total_pages, $page + 2);
            if($start > 1) {
                echo '<a href="?page=1&office='.$office_filter.'&action='.$action_filter.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m text-gray-700 hover:bg-gray-100 font-bold">1</a>';
                if($start > 2) echo '<span class="text-gray-400 font-bold px-1">...</span>';
            }
            for($i=$start; $i<=$end; $i++): ?>
                <a href="?page=<?php echo $i; ?>&office=<?php echo $office_filter; ?>&action=<?php echo $action_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 rounded-lg text-m font-bold transition-all border-2 <?php echo $i==$page ? 'bg-[#1e7b4b] text-white border-[#1e7b4b]' : 'border-gray-300 text-gray-700 hover:bg-gray-100'; ?>"><?php echo $i; ?></a>
            <?php endfor;
            if($end < $total_pages) {
                if($end < $total_pages-1) echo '<span class="text-gray-400 font-bold px-1">...</span>';
                echo '<a href="?page='.$total_pages.'&office='.$office_filter.'&action='.$action_filter.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m text-gray-700 hover:bg-gray-100 font-bold">'.$total_pages.'</a>';
            } ?>
            <?php if($page < $total_pages): ?>
                <a href="?page=<?php echo $page+1; ?>&office=<?php echo $office_filter; ?>&action=<?php echo $action_filter; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m text-gray-700 hover:bg-gray-100 font-bold">Next</a>
            <?php else: ?>
                <span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-m text-gray-400 bg-gray-50 cursor-not-allowed font-bold">Next</span>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

</div>

<script>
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
    url.searchParams.set('search', document.getElementById('searchInput').value);
    url.searchParams.set('office', document.getElementById('officeFilter').value);
    url.searchParams.set('action', document.getElementById('actionFilter').value);
    url.searchParams.set('page', '1');
    window.location.href = url.toString();
}
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>