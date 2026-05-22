<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

$db = (new Database())->getConnection();
$current_user_id = $_SESSION['user_id'] ?? 0;

// ── Auto-create permission columns if missing ──────────────────
try { $db->exec("ALTER TABLE users ADD COLUMN `can_view_team_mgmt` tinyint(1) NOT NULL DEFAULT 0"); } catch(Exception $e) {}
try { $db->exec("ALTER TABLE users ADD COLUMN `can_edit_team_mgmt` tinyint(1) NOT NULL DEFAULT 0"); } catch(Exception $e) {}

// ── AJAX: get IT Support users + their team_mgmt permissions ──
if (isset($_GET['get_tm_perm_users'])) {
    header('Content-Type: application/json');
    $s = $db->query("SELECT id, first_name, last_name, email, can_view_team_mgmt, can_edit_team_mgmt FROM users WHERE role = 'IT Support' AND is_archived = 0 ORDER BY last_name, first_name");
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC));
    exit();
}

// ── AJAX: toggle a team_mgmt permission ───────────────────────
if (isset($_POST['toggle_tm_permission'])) {
    header('Content-Type: application/json');
    $uid  = (int)($_POST['user_id'] ?? 0);
    $col  = $_POST['column'] ?? '';
    $val  = (int)($_POST['value'] ?? 0);
    $allowed = ['can_view_team_mgmt', 'can_edit_team_mgmt'];
    if ($uid && in_array($col, $allowed)) {
        if ($col === 'can_view_team_mgmt' && $val === 0) {
            $db->prepare("UPDATE users SET can_view_team_mgmt=0, can_edit_team_mgmt=0 WHERE id=?")->execute([$uid]);
        } elseif ($col === 'can_edit_team_mgmt' && $val === 1) {
            $db->prepare("UPDATE users SET can_view_team_mgmt=1, can_edit_team_mgmt=1 WHERE id=?")->execute([$uid]);
        } else {
            $db->prepare("UPDATE users SET `$col`=? WHERE id=?")->execute([$val, $uid]);
        }
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false]);
    }
    exit();
}

// ── POST actions (IT Admin always has full access) ─────────────
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {

    if ($_POST['action'] == 'assign') {
        $va_id          = $_POST['va_id'];
        $team_leader_id = $_POST['team_leader_id'];

        $stmt_va = $db->prepare("SELECT office FROM users WHERE id = ? AND role = 'Virtual Assistant' AND is_archived = 0");
        $stmt_va->execute([$va_id]);
        $va_office = $stmt_va->fetchColumn();

        $stmt_tl = $db->prepare("SELECT office FROM users WHERE id = ? AND role = 'Team Leader' AND is_archived = 0");
        $stmt_tl->execute([$team_leader_id]);
        $tl_office = $stmt_tl->fetchColumn();

        if ($va_office !== $tl_office) {
            $_SESSION['error'] = "Cannot assign: VA is from <strong>{$va_office}</strong> but Team Leader is from <strong>{$tl_office}</strong>. They must be in the same office.";
        } else {
            $stmt = $db->prepare("UPDATE users SET team_leader_id = ? WHERE id = ? AND role = 'Virtual Assistant' AND is_archived = 0");
            $stmt->execute([$team_leader_id, $va_id]);
            $_SESSION['success'] = 'Team member assigned successfully';
        }

    } elseif ($_POST['action'] == 'remove') {
        $va_id = $_POST['va_id'];
        $stmt  = $db->prepare("UPDATE users SET team_leader_id = NULL WHERE id = ? AND is_archived = 0");
        $stmt->execute([$va_id]);
        $_SESSION['success'] = 'Team member removed from team';

    } elseif ($_POST['action'] == 'batch_assign') {
        $va_ids         = $_POST['va_ids'] ?? [];
        $team_leader_id = $_POST['team_leader_id'];

        if (!empty($va_ids)) {
            $stmt_tl = $db->prepare("SELECT office FROM users WHERE id = ? AND role = 'Team Leader' AND is_archived = 0");
            $stmt_tl->execute([$team_leader_id]);
            $tl_office = $stmt_tl->fetchColumn();

            $placeholders = str_repeat('?,', count($va_ids) - 1) . '?';
            $stmt_check   = $db->prepare("SELECT id, first_name, last_name, office FROM users WHERE id IN ($placeholders) AND role = 'Virtual Assistant' AND is_archived = 0");
            $stmt_check->execute($va_ids);
            $va_list = $stmt_check->fetchAll(PDO::FETCH_ASSOC);

            $invalid_vas = array_filter($va_list, fn($va) => $va['office'] !== $tl_office);

            if (!empty($invalid_vas)) {
                $names = implode(', ', array_map(fn($v) => $v['first_name'] . ' ' . $v['last_name'] . ' (' . $v['office'] . ')', $invalid_vas));
                $_SESSION['error'] = "Cannot assign: The following VA(s) are not in the <strong>{$tl_office}</strong> office: <strong>{$names}</strong>. Only VAs from the same office can be assigned.";
            } else {
                $stmt = $db->prepare("UPDATE users SET team_leader_id = ? WHERE id IN ($placeholders) AND role = 'Virtual Assistant' AND is_archived = 0");
                $stmt->execute(array_merge([$team_leader_id], $va_ids));
                $_SESSION['success'] = count($va_ids) . ' team members assigned successfully';
            }
        }
    }

    header("Location: team_management.php");
    exit();
}

$office_filter      = $_GET['office'] ?? '';
$team_leader_filter = $_GET['team_leader'] ?? '';
$status_filter      = $_GET['status'] ?? 'all';
$search_filter      = $_GET['search'] ?? '';

// Team leaders — exclude archived
$tl_where  = "WHERE role = 'Team Leader' AND is_archived = 0";
$tl_params = [];
if (!empty($office_filter)) { $tl_where .= " AND office = ?"; $tl_params[] = $office_filter; }
$stmt = $db->prepare("SELECT id, first_name, middle_name, last_name, email, office FROM users $tl_where ORDER BY last_name, first_name");
$stmt->execute($tl_params);
$team_leaders = $stmt->fetchAll(PDO::FETCH_ASSOC);

// All team leaders for JS modal filtering — exclude archived
$stmt_all_tl = $db->query("SELECT id, first_name, last_name, office FROM users WHERE role = 'Team Leader' AND is_archived = 0 ORDER BY last_name, first_name");
$all_team_leaders = $stmt_all_tl->fetchAll(PDO::FETCH_ASSOC);

// Virtual Assistants — exclude archived
$va_where  = "WHERE u.role = 'Virtual Assistant' AND u.is_archived = 0";
$va_params = [];
if (!empty($office_filter))             { $va_where .= " AND u.office = ?";         $va_params[] = $office_filter; }
if (!empty($team_leader_filter))        { $va_where .= " AND u.team_leader_id = ?"; $va_params[] = $team_leader_filter; }
if ($status_filter == 'assigned')       { $va_where .= " AND u.team_leader_id IS NOT NULL"; }
elseif ($status_filter == 'unassigned') { $va_where .= " AND u.team_leader_id IS NULL"; }
if (!empty($search_filter)) {
    $va_where .= " AND (u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ?)";
    $sp = "%$search_filter%";
    array_push($va_params, $sp, $sp, $sp);
}

$stmt = $db->prepare("
    SELECT u.*,
           tl.first_name  as tl_first_name,
           tl.middle_name as tl_middle_name,
           tl.last_name   as tl_last_name,
           tl.id          as tl_id
    FROM users u
    LEFT JOIN users tl ON u.team_leader_id = tl.id AND tl.is_archived = 0
    $va_where
    ORDER BY u.last_name, u.first_name
");
$stmt->execute($va_params);
$virtual_assistants = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Stats — exclude archived
$total_vas      = $db->query("SELECT COUNT(*) FROM users WHERE role = 'Virtual Assistant' AND is_archived = 0")->fetchColumn();
$assigned_vas   = $db->query("SELECT COUNT(*) FROM users WHERE role = 'Virtual Assistant' AND is_archived = 0 AND team_leader_id IS NOT NULL")->fetchColumn();
$unassigned_vas = $total_vas - $assigned_vas;

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error']   ?? '';
unset($_SESSION['success'], $_SESSION['error']);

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
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">Team Management</h1>
            <p class="text-lg text-gray-600 mt-1 font-medium">Assign Virtual Assistants to Team Leaders</p>
        </div>
        <div class="flex items-center gap-3 flex-wrap justify-end">
            <!-- Current user pill -->
            <div class="flex items-center gap-4 px-5 py-3 bg-white rounded-2xl border-2 border-gray-200 shadow-md">
                <?php if (!empty($current_user['profile_image']) && file_exists($root_path . '/' . $current_user['profile_image'])): ?>
                    <div class="w-12 h-12 rounded-full border-2 border-white shadow-md overflow-hidden flex-shrink-0">
                        <img src="<?php echo '../../' . $current_user['profile_image']; ?>" alt="Profile" class="w-full h-full object-cover">
                    </div>
                <?php else: ?>
                    <div class="w-12 h-12 rounded-full bg-gradient-to-br from-[#1e7b4b] to-[#2e8b57] flex items-center justify-center text-white font-bold text-xl shadow-md border-2 border-white flex-shrink-0">
                        <?php echo $first_letter; ?>
                    </div>
                <?php endif; ?>
                <div class="flex flex-col">
                    <div class="flex items-center gap-2">
                        <span class="font-bold text-gray-900 text-lg"><?php echo htmlspecialchars($user_name); ?></span>
                        <span class="px-3 py-1 bg-emerald-50 text-emerald-700 rounded-full text-base font-bold border-2 border-emerald-200">
                            <?php echo htmlspecialchars($role); ?>
                        </span>
                    </div>
                    <span class="text-base text-gray-500 mt-0.5"><?php echo htmlspecialchars($_SESSION['user_email'] ?? ''); ?></span>
                </div>
                <a href="settings.php" class="ml-2 p-2 text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-lg transition-colors">
                    <i class="fas fa-cog text-xl"></i>
                </a>
            </div>
        </div>
    </div>

    <!-- ══════════════════════ ALERTS ══════════════════════ -->
    <?php if ($success): ?>
    <div class="mb-6 p-4 bg-emerald-50 border-2 border-emerald-300 text-emerald-800 rounded-xl text-base font-semibold flex items-center gap-3">
        <i class="fas fa-check-circle text-emerald-500 text-xl"></i><?php echo $success; ?>
    </div>
    <?php endif; ?>
    <?php if ($error): ?>
    <div class="mb-6 p-4 bg-rose-50 border-2 border-rose-300 text-rose-800 rounded-xl text-base font-semibold flex items-start gap-3">
        <i class="fas fa-exclamation-circle text-rose-500 text-xl mt-0.5 flex-shrink-0"></i>
        <span><?php echo $error; ?></span>
    </div>
    <?php endif; ?>

    <!-- ══════════════════════ STATS ══════════════════════ -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-5 mb-8">
        <div class="bg-white p-6 rounded-xl border-2 border-blue-200 shadow-md">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest">Total VAs</p>
                    <p class="text-xl font-bold text-gray-900 mt-2"><?php echo $total_vas; ?></p>
                </div>
                <div class="w-14 h-14 bg-blue-100 rounded-full flex items-center justify-center border-2 border-blue-200">
                    <i class="fas fa-users text-xl text-blue-600"></i>
                </div>
            </div>
        </div>
        <div class="bg-white p-6 rounded-xl border-2 border-emerald-200 shadow-md">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest">Assigned</p>
                    <p class="text-xl font-bold text-emerald-600 mt-2"><?php echo $assigned_vas; ?></p>
                </div>
                <div class="w-14 h-14 bg-emerald-100 rounded-full flex items-center justify-center border-2 border-emerald-200">
                    <i class="fas fa-user-check text-xl text-emerald-600"></i>
                </div>
            </div>
        </div>
        <div class="bg-white p-6 rounded-xl border-2 border-amber-200 shadow-md">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest">Unassigned</p>
                    <p class="text-xl font-bold text-amber-600 mt-2"><?php echo $unassigned_vas; ?></p>
                </div>
                <div class="w-14 h-14 bg-amber-100 rounded-full flex items-center justify-center border-2 border-amber-200">
                    <i class="fas fa-user-minus text-xl text-amber-600"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- ══════════════════════ OFFICE RULE NOTICE ══════════════════════ -->
    <div class="mb-6 p-4 bg-blue-50 border-2 border-blue-200 rounded-xl flex items-start gap-3">
        <i class="fas fa-info-circle text-blue-500 text-xl mt-0.5 flex-shrink-0"></i>
        <div class="text-base text-blue-800 font-medium">
            <strong>Office Assignment Rule:</strong> Virtual Assistants can only be assigned to Team Leaders within the <strong>same office</strong>.
            Camerino VAs → Camerino TLs only &nbsp;|&nbsp; Guevarra VAs → Guevarra TLs only.
        </div>
    </div>

    <!-- ══════════════════════ TEAM LEADER TABS ══════════════════════ -->
    <?php if (!empty($team_leaders)): ?>
    <div class="mb-5">
        <label class="block text-base font-bold text-gray-700 mb-3 uppercase tracking-wider">Filter by Team Leader</label>
        <div class="flex flex-wrap gap-0 border-b-2 border-gray-200">
            <a href="?status=<?php echo $status_filter; ?>&office=<?php echo $office_filter; ?>&team_leader="
               class="px-5 py-3 text-base font-bold transition-all -mb-0.5 <?php echo empty($team_leader_filter) ? 'text-[#1e7b4b] border-b-4 border-[#1e7b4b]' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-50'; ?>">
                All Teams
            </a>
            <?php foreach ($team_leaders as $tl): ?>
            <a href="?status=<?php echo $status_filter; ?>&office=<?php echo $office_filter; ?>&team_leader=<?php echo $tl['id']; ?>"
               class="px-5 py-3 text-base font-bold transition-all -mb-0.5 <?php echo $team_leader_filter == $tl['id'] ? 'text-[#1e7b4b] border-b-4 border-[#1e7b4b]' : 'text-gray-600 hover:text-gray-900 hover:bg-gray-50'; ?>">
                <?php echo htmlspecialchars($tl['first_name'] . ' ' . $tl['last_name']); ?>
                <span class="ml-1 text-base opacity-60">(<?php echo $tl['office']; ?>)</span>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- ══════════════════════ FILTERS ══════════════════════ -->
    <div class="flex flex-wrap items-end gap-4 mb-5">
        <div class="w-64">
            <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Search</label>
            <div class="relative">
                <i class="fas fa-search absolute left-4 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                <input type="text" id="searchInput" placeholder="Search VA name..."
                       value="<?php echo htmlspecialchars($search_filter); ?>"
                       class="w-full pl-11 pr-4 py-3 bg-white border-2 border-gray-300 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all hover:border-gray-400">
            </div>
        </div>
        <div class="w-44">
            <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Status</label>
            <div class="relative">
                <select onchange="applyStatusFilter(this.value)"
                        class="w-full px-4 py-3 pr-10 bg-white border-2 border-gray-300 rounded-xl text-base font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                    <option value="all"        <?php echo $status_filter == 'all'        ? 'selected' : ''; ?>>All VAs</option>
                    <option value="assigned"   <?php echo $status_filter == 'assigned'   ? 'selected' : ''; ?>>Assigned</option>
                    <option value="unassigned" <?php echo $status_filter == 'unassigned' ? 'selected' : ''; ?>>Unassigned</option>
                </select>
                <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
            </div>
        </div>
        <div class="w-44">
            <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Office</label>
            <div class="relative">
                <select onchange="applyOfficeFilter(this.value)"
                        class="w-full px-4 py-3 pr-10 bg-white border-2 border-gray-300 rounded-xl text-base font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                    <option value=""          <?php echo empty($office_filter)        ? 'selected' : ''; ?>>All Offices</option>
                    <option value="Camerino"  <?php echo $office_filter == 'Camerino' ? 'selected' : ''; ?>>Camerino</option>
                    <option value="Guevarra"  <?php echo $office_filter == 'Guevarra' ? 'selected' : ''; ?>>Guevarra</option>
                </select>
                <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
            </div>
        </div>

        <!-- ── Action buttons pushed to the right, side by side ── -->
        <div class="ml-auto flex items-center gap-3">
            <button onclick="openPermissionManager()"
                    class="px-4 py-3 bg-purple-600 hover:bg-purple-700 text-white rounded-xl text-base font-bold transition-colors shadow-md flex items-center gap-2 border-2 border-purple-700">
                <i class="fas fa-shield-alt"></i> IT Support Permissions
            </button>
            <button onclick="openBatchAssignModal()"
                    class="px-6 py-3 bg-blue-500 text-white rounded-xl text-base font-bold hover:bg-blue-600 transition-colors shadow-md flex items-center gap-2 border-2 border-blue-600">
                <i class="fas fa-users-cog"></i> Batch Assign
            </button>
        </div>
    </div>

    <!-- ══════════════════════ TABLE ══════════════════════ -->
    <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-lg">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr class="bg-gray-100 border-b-2 border-gray-300">
                        <th class="text-center px-4 py-4 text-base font-bold text-gray-600 uppercase tracking-wider w-12">
                            <input type="checkbox" id="selectAll" class="w-5 h-5 text-[#1e7b4b] border-gray-300 rounded focus:ring-[#1e7b4b]">
                        </th>
                        <th class="text-center px-4 py-4 text-base font-bold text-gray-600 uppercase tracking-wider w-12">#</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Virtual Assistant</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Webmail</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Office</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Current Team Leader</th>
                        <th class="text-right px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($virtual_assistants)): ?>
                    <tr>
                        <td colspan="7" class="px-6 py-16 text-center bg-gray-50">
                            <i class="fas fa-users text-5xl text-gray-300 mb-4 block"></i>
                            <p class="text-xl font-bold text-gray-700">No virtual assistants found</p>
                            <p class="text-base text-gray-500 mt-1">Try adjusting your filters</p>
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php foreach ($virtual_assistants as $row_num => $va): ?>
                        <tr class="border-b border-gray-200 hover:bg-blue-50/30 transition-colors">
                            <td class="px-4 py-4 text-center">
                                <input type="checkbox"
                                       class="va-checkbox w-5 h-5 text-[#1e7b4b] border-gray-300 rounded focus:ring-[#1e7b4b] <?php echo !empty($va['tl_id']) ? 'opacity-40 cursor-not-allowed' : ''; ?>"
                                       data-va-id="<?php echo $va['id']; ?>"
                                       data-va-name="<?php echo htmlspecialchars($va['first_name'] . ' ' . (!empty($va['middle_name']) ? $va['middle_name'] . ' ' : '') . $va['last_name']); ?>"
                                       data-va-office="<?php echo htmlspecialchars($va['office'] ?? 'Camerino'); ?>"
                                       <?php echo !empty($va['tl_id']) ? 'disabled' : ''; ?>>
                            </td>
                            <td class="px-4 py-4 text-center">
                                <span class="text-base font-bold text-gray-400"><?php echo $row_num + 1; ?></span>
                            </td>
                            <td class="px-5 py-4">
                                <div class="flex items-center gap-4">
                                    <?php $vimg = !empty($va['profile_image']) && file_exists($root_path . '/' . $va['profile_image']) ? '../../' . $va['profile_image'] : null; ?>
                                    <?php if ($vimg): ?>
                                    <div class="w-11 h-11 rounded-full border-2 border-gray-200 shadow-sm overflow-hidden flex-shrink-0">
                                        <img src="<?php echo $vimg; ?>" alt="Profile" class="w-full h-full object-cover">
                                    </div>
                                    <?php else: ?>
                                    <div class="w-11 h-11 rounded-full bg-gradient-to-br from-[#1e7b4b] to-[#2e8b57] flex items-center justify-center text-white font-bold text-lg shadow-sm border-2 border-white flex-shrink-0">
                                        <?php echo strtoupper(substr($va['first_name'], 0, 1)); ?>
                                    </div>
                                    <?php endif; ?>
                                    <div class="font-bold text-gray-900 text-lg uppercase leading-snug">
                                        <?php
                                        echo htmlspecialchars(strtoupper($va['last_name']) . ', ' . $va['first_name']);
                                        if (!empty($va['middle_name'])) echo ' ' . strtoupper(substr($va['middle_name'], 0, 1)) . '.';
                                        ?>
                                    </div>
                                </div>
                            </td>
                            <td class="px-5 py-4 text-base text-gray-700"><?php echo htmlspecialchars($va['email']); ?></td>
                            <td class="px-5 py-4">
                                <?php
                                $office_colors = [
                                    'Camerino' => 'bg-indigo-100 text-indigo-800 border-indigo-300',
                                    'Guevarra' => 'bg-rose-100 text-rose-800 border-rose-300'
                                ];
                                $oc = $office_colors[$va['office']] ?? 'bg-gray-100 text-gray-800 border-gray-300';
                                ?>
                                <span class="px-3 py-1 <?php echo $oc; ?> rounded-full text-base font-bold border"><?php echo htmlspecialchars($va['office'] ?? 'Camerino'); ?></span>
                            </td>
                            <td class="px-5 py-4">
                                <?php if (!empty($va['tl_id'])): ?>
                                    <span class="px-3 py-1 bg-emerald-100 text-emerald-800 border-emerald-300 rounded-full text-base font-bold border">
                                        <?php echo htmlspecialchars($va['tl_first_name'] . ' ' . $va['tl_last_name']); ?>
                                    </span>
                                <?php else: ?>
                                    <span class="px-3 py-1 bg-amber-100 text-amber-800 border-amber-300 rounded-full text-base font-bold border">Not Assigned</span>
                                <?php endif; ?>
                            </td>
                            <td class="px-5 py-4 text-right whitespace-nowrap">
                                <?php if (!empty($va['tl_id'])): ?>
                                    <button onclick="openReassignModal(<?php echo $va['id']; ?>, '<?php echo addslashes($va['first_name'] . ' ' . $va['last_name']); ?>', <?php echo $va['tl_id']; ?>, '<?php echo addslashes($va['office'] ?? 'Camerino'); ?>')"
                                            class="px-3.5 py-2 bg-amber-400 hover:bg-amber-500 text-gray-900 rounded-lg text-base font-bold transition-colors mr-1.5 inline-flex items-center gap-1.5 border border-amber-500 shadow-sm">
                                        <i class="fas fa-exchange-alt"></i>REASSIGN
                                    </button>
                                    <button onclick="openRemoveModal(<?php echo $va['id']; ?>, '<?php echo addslashes($va['first_name'] . ' ' . $va['last_name']); ?>', '<?php echo addslashes($va['tl_first_name'] . ' ' . $va['tl_last_name']); ?>')"
                                            class="px-3.5 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-base font-bold transition-colors inline-flex items-center gap-1.5 border border-rose-700 shadow-sm">
                                        <i class="fas fa-user-times"></i>REMOVE
                                    </button>
                                <?php else: ?>
                                    <button onclick="openAssignModal(<?php echo $va['id']; ?>, '<?php echo addslashes($va['first_name'] . ' ' . $va['last_name']); ?>', '<?php echo addslashes($va['office'] ?? 'Camerino'); ?>')"
                                            class="px-3.5 py-2 bg-[#1e7b4b] hover:bg-[#0c4a2e] text-white rounded-lg text-base font-bold transition-colors inline-flex items-center gap-1.5 border-2 border-[#165c38] shadow-sm">
                                        <i class="fas fa-user-plus"></i>ASSIGN
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>


<!-- ════════════════ ASSIGN MODAL ════════════════ -->
<div id="assignModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-emerald-200 bg-gradient-to-r from-emerald-50 to-white">
            <h3 class="text-xl font-bold text-gray-900">Assign to Team</h3>
            <p id="assignSubtitle" class="text-base text-gray-500 mt-0.5 font-medium"></p>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="va_id" id="assign_va_id">
            <div class="p-8">
                <div class="mb-4 flex items-center gap-2 p-3 bg-blue-50 border-2 border-blue-200 rounded-xl">
                    <i class="fas fa-building text-blue-500"></i>
                    <span class="text-base font-bold text-blue-800">VA Office: <span id="assign_va_office_badge" class="text-blue-900"></span></span>
                    <span class="ml-auto text-sm text-blue-600 font-medium">Only matching-office TLs shown</span>
                </div>
                <label class="block text-base font-bold text-gray-700 mb-2">Select Team Leader</label>
                <select name="team_leader_id" id="assign_team_leader" required
                        class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                    <option value="">Choose a team leader...</option>
                </select>
                <p id="assign_no_tl_msg" class="hidden mt-2 text-sm text-rose-600 font-medium">
                    <i class="fas fa-exclamation-triangle mr-1"></i>No Team Leaders found for this office.
                </p>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white">
                <button type="button" onclick="closeAssignModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg border-2 border-[#165c38]">
                    <i class="fas fa-user-plus mr-2"></i>Assign to Team
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ════════════════ REASSIGN MODAL ════════════════ -->
<div id="reassignModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-amber-200 bg-gradient-to-r from-amber-50 to-white">
            <h3 class="text-xl font-bold text-gray-900">Reassign to Different Team</h3>
            <p id="reassignSubtitle" class="text-base text-gray-500 mt-0.5 font-medium"></p>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="va_id" id="reassign_va_id">
            <div class="p-8">
                <div class="mb-4 flex items-center gap-2 p-3 bg-amber-50 border-2 border-amber-200 rounded-xl">
                    <i class="fas fa-building text-amber-500"></i>
                    <span class="text-base font-bold text-amber-800">VA Office: <span id="reassign_va_office_badge" class="text-amber-900"></span></span>
                    <span class="ml-auto text-sm text-amber-600 font-medium">Only matching-office TLs shown</span>
                </div>
                <label class="block text-base font-bold text-gray-700 mb-2">Select New Team Leader</label>
                <select name="team_leader_id" id="reassign_team_leader" required
                        class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all">
                    <option value="">Choose a team leader...</option>
                </select>
                <p id="reassign_no_tl_msg" class="hidden mt-2 text-sm text-rose-600 font-medium">
                    <i class="fas fa-exclamation-triangle mr-1"></i>No Team Leaders found for this office.
                </p>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white">
                <button type="button" onclick="closeReassignModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-amber-400 text-gray-900 rounded-xl text-base font-bold hover:bg-amber-500 transition-colors shadow-lg border-2 border-amber-500">
                    <i class="fas fa-exchange-alt mr-2"></i>Reassign Team
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ════════════════ REMOVE MODAL ════════════════ -->
<div id="removeModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-rose-200 bg-gradient-to-r from-rose-50 to-white">
            <h3 class="text-xl font-bold text-gray-900">Remove from Team</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200">
                <i class="fas fa-user-times text-xl text-rose-600"></i>
            </div>
            <p class="text-xl font-bold text-gray-900 mb-2">Are you sure?</p>
            <p class="text-base text-gray-600 mb-2 font-medium">You are about to remove:</p>
            <p class="text-lg font-extrabold text-gray-900 mb-2 bg-gray-50 p-3 rounded-xl border-2 border-gray-200" id="remove_va_name"></p>
            <p class="text-base text-gray-600 font-medium mb-2">from the team of:</p>
            <p class="text-lg font-extrabold text-rose-700 mb-3 bg-rose-50 p-3 rounded-xl border-2 border-rose-200" id="remove_tl_name"></p>
            <p class="text-base text-gray-600 bg-amber-50 p-3 rounded-xl border-2 border-amber-200 font-medium">
                <i class="fas fa-exclamation-triangle text-amber-500 mr-2"></i>This VA will become unassigned.
            </p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button type="button" onclick="closeRemoveModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <form method="POST" class="inline">
                <input type="hidden" name="action" value="remove">
                <input type="hidden" name="va_id" id="remove_va_id">
                <button type="submit" class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 transition-colors shadow-lg border-2 border-rose-700">
                    <i class="fas fa-user-times mr-2"></i>Remove from Team
                </button>
            </form>
        </div>
    </div>
</div>

<!-- ════════════════ BATCH ASSIGN MODAL ════════════════ -->
<div id="batchAssignModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-blue-200 bg-gradient-to-r from-blue-50 to-white">
            <h3 class="text-xl font-bold text-gray-900">Batch Assign to Team</h3>
            <p class="text-base text-gray-500 mt-0.5 font-medium">Assign multiple VAs at once</p>
        </div>
        <form method="POST" id="batchAssignForm">
            <input type="hidden" name="action" value="batch_assign">
            <div class="p-8 space-y-5">
                <div class="flex items-center gap-2 pb-2 border-b-2 border-gray-200">
                    <span class="w-7 h-7 bg-blue-500 text-white rounded-full flex items-center justify-center text-base font-bold flex-shrink-0">1</span>
                    <p class="text-base font-bold text-gray-700 uppercase tracking-wider">Selected VAs</p>
                </div>
                <div id="selectedVAsList" class="p-4 bg-gray-50 border-2 border-gray-200 rounded-xl min-h-[80px] max-h-[180px] overflow-y-auto text-base text-gray-500 font-medium">
                    No VAs selected. Check the boxes next to unassigned VAs in the table.
                </div>
                <div id="batchOfficeWarning" class="hidden p-3 bg-rose-50 border-2 border-rose-300 rounded-xl text-sm text-rose-800 font-medium">
                    <i class="fas fa-exclamation-triangle text-rose-500 mr-2"></i>
                    <strong>Warning:</strong> Selected VAs are from different offices. Please select VAs from the same office only.
                </div>
                <div id="batchOfficeInfo" class="hidden p-3 bg-blue-50 border-2 border-blue-200 rounded-xl text-sm text-blue-800 font-medium">
                    <i class="fas fa-building text-blue-500 mr-2"></i>
                    Showing Team Leaders for: <strong id="batchDetectedOffice"></strong>
                </div>
                <div class="border-t-2 border-dashed border-gray-200 pt-5">
                    <div class="flex items-center gap-2 pb-2 border-b-2 border-gray-200 mb-4">
                        <span class="w-7 h-7 bg-blue-500 text-white rounded-full flex items-center justify-center text-base font-bold flex-shrink-0">2</span>
                        <p class="text-base font-bold text-gray-700 uppercase tracking-wider">Select Team Leader</p>
                    </div>
                    <select name="team_leader_id" id="batch_team_leader" required
                            class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-blue-400 focus:ring-4 focus:ring-blue-400/10 transition-all">
                        <option value="">Select VAs first to see available Team Leaders...</option>
                    </select>
                </div>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-blue-50 to-white">
                <button type="button" onclick="closeBatchAssignModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" id="batchSubmitBtn" class="px-6 py-3 bg-blue-500 text-white rounded-xl text-base font-bold hover:bg-blue-600 transition-colors shadow-lg border-2 border-blue-600">
                    <i class="fas fa-users-cog mr-2"></i>Assign All
                </button>
            </div>
        </form>
    </div>
</div>


<!-- ════════════════ IT SUPPORT PERMISSION MANAGER MODAL ════════════════ -->
<div id="permissionManagerModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 backdrop-blur-sm">
    <div class="bg-white w-full max-w-4xl mx-4 rounded-2xl shadow-2xl border-2 border-gray-200 max-h-[90vh] flex flex-col">
        <div class="px-8 py-5 border-b-2 border-purple-200 bg-gradient-to-r from-purple-50 to-white flex items-center justify-between flex-shrink-0">
            <div>
                <h3 class="text-xl font-bold text-gray-900 flex items-center gap-2">
                    <i class="fas fa-shield-alt text-purple-600"></i> IT Support Permissions
                </h3>
                <p class="text-lg text-gray-500 mt-0.5 font-medium">Manage Team Management access for IT Support users</p>
            </div>
            <button onclick="closePermissionManager()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors">
                <i class="fas fa-times text-xl"></i>
            </button>
        </div>
        <div class="px-8 py-3 bg-gray-50 border-b border-gray-200 flex-shrink-0">
            <div class="flex flex-wrap gap-4 text-base font-medium text-gray-600">
                <span class="flex items-center gap-1.5"><span class="w-4 h-4 rounded bg-blue-500 inline-block"></span> View — can see team data</span>
                <span class="flex items-center gap-1.5"><span class="w-4 h-4 rounded bg-purple-500 inline-block"></span> Edit — can assign/remove VAs</span>
                <span class="flex items-center gap-1.5 text-amber-700"><i class="fas fa-info-circle text-amber-500"></i> Granting Edit auto-grants View</span>
            </div>
        </div>
        <div class="flex-1 overflow-y-auto px-8 py-5">
            <div id="permUsersList">
                <div class="flex items-center justify-center py-12 text-gray-400">
                    <i class="fas fa-spinner fa-spin text-2xl mr-3"></i> Loading users…
                </div>
            </div>
        </div>
        <div class="px-8 py-4 border-t-2 border-gray-200 bg-gray-50 flex-shrink-0">
            <p class="text-base text-gray-500 font-medium"><i class="fas fa-info-circle text-gray-400 mr-1"></i> Changes take effect immediately on the IT Support user's next page load.</p>
        </div>
    </div>
</div>


<script>
const ALL_TEAM_LEADERS = <?php echo json_encode($all_team_leaders); ?>;

function buildTLOptions(selectEl, office, currentTlId = null) {
    const filtered = ALL_TEAM_LEADERS.filter(tl => tl.office === office);
    selectEl.innerHTML = '<option value="">Choose a team leader...</option>';
    filtered.forEach(tl => {
        const opt = document.createElement('option');
        opt.value = tl.id;
        opt.textContent = `${tl.first_name} ${tl.last_name} (${tl.office})`;
        if (currentTlId && tl.id == currentTlId) opt.selected = true;
        selectEl.appendChild(opt);
    });
    return filtered.length;
}

function openAssignModal(vaId, vaName, vaOffice) {
    document.getElementById('assign_va_id').value = vaId;
    document.getElementById('assignSubtitle').textContent = `Assign ${vaName} to a team`;
    document.getElementById('assign_va_office_badge').textContent = vaOffice;
    const sel = document.getElementById('assign_team_leader');
    const count = buildTLOptions(sel, vaOffice);
    document.getElementById('assign_no_tl_msg').classList.toggle('hidden', count > 0);
    document.getElementById('assignModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeAssignModal() {
    document.getElementById('assignModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

function openReassignModal(vaId, vaName, currentTlId, vaOffice) {
    document.getElementById('reassign_va_id').value = vaId;
    document.getElementById('reassignSubtitle').textContent = `Reassign ${vaName} to a different team`;
    document.getElementById('reassign_va_office_badge').textContent = vaOffice;
    const sel = document.getElementById('reassign_team_leader');
    const count = buildTLOptions(sel, vaOffice, currentTlId);
    document.getElementById('reassign_no_tl_msg').classList.toggle('hidden', count > 0);
    document.getElementById('reassignModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeReassignModal() {
    document.getElementById('reassignModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

function openRemoveModal(vaId, vaName, tlName) {
    document.getElementById('remove_va_id').value = vaId;
    document.getElementById('remove_va_name').textContent = vaName;
    document.getElementById('remove_tl_name').textContent = tlName;
    document.getElementById('removeModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeRemoveModal() {
    document.getElementById('removeModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

function openBatchAssignModal() {
    updateSelectedVAsList();
    document.getElementById('batchAssignModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeBatchAssignModal() {
    document.getElementById('batchAssignModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

function updateSelectedVAsList() {
    const checkboxes   = document.querySelectorAll('.va-checkbox:checked:not(:disabled)');
    const list         = document.getElementById('selectedVAsList');
    const form         = document.getElementById('batchAssignForm');
    const batchSel     = document.getElementById('batch_team_leader');
    const warningEl    = document.getElementById('batchOfficeWarning');
    const officeInfoEl = document.getElementById('batchOfficeInfo');
    const submitBtn    = document.getElementById('batchSubmitBtn');

    form.querySelectorAll('input[name="va_ids[]"]').forEach(i => i.remove());

    if (checkboxes.length === 0) {
        list.innerHTML = '<p class="text-base text-gray-500 font-medium">No VAs selected. Check the boxes next to unassigned VAs in the table.</p>';
        batchSel.innerHTML = '<option value="">Select VAs first to see available Team Leaders...</option>';
        warningEl.classList.add('hidden');
        officeInfoEl.classList.add('hidden');
        submitBtn.disabled = false;
        return;
    }

    const offices      = [...new Set([...checkboxes].map(cb => cb.dataset.vaOffice))];
    const mixedOffices = offices.length > 1;

    let html = '<div class="space-y-2">';
    checkboxes.forEach(cb => {
        const officeColor = cb.dataset.vaOffice === 'Camerino' ? 'text-indigo-600' : 'text-rose-600';
        html += `<div class="flex items-center gap-2 text-base font-semibold text-gray-700">
            <i class="fas fa-user ${officeColor}"></i>
            <span>${cb.dataset.vaName}</span>
            <span class="ml-auto text-sm font-bold ${officeColor}">${cb.dataset.vaOffice}</span>
        </div>`;
        const inp = document.createElement('input');
        inp.type = 'hidden'; inp.name = 'va_ids[]'; inp.value = cb.dataset.vaId;
        form.appendChild(inp);
    });
    html += `</div><div class="mt-3 pt-3 border-t-2 border-gray-200 text-base font-bold text-gray-900">${checkboxes.length} VA(s) selected</div>`;
    list.innerHTML = html;

    warningEl.classList.toggle('hidden', !mixedOffices);
    officeInfoEl.classList.toggle('hidden', mixedOffices);
    submitBtn.disabled = mixedOffices;

    if (!mixedOffices) {
        document.getElementById('batchDetectedOffice').textContent = offices[0];
        buildTLOptions(batchSel, offices[0]);
    } else {
        batchSel.innerHTML = '<option value="">Cannot assign — VAs are from different offices</option>';
    }
}

async function openPermissionManager() {
    document.getElementById('permissionManagerModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    await loadPermUsers();
}
function closePermissionManager() {
    document.getElementById('permissionManagerModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

async function loadPermUsers() {
    const container = document.getElementById('permUsersList');
    container.innerHTML = '<div class="flex items-center justify-center py-12 text-gray-400"><i class="fas fa-spinner fa-spin text-2xl mr-3"></i> Loading users…</div>';
    try {
        const r = await fetch('team_management.php?get_tm_perm_users=1');
        const users = await r.json();
        renderPermUsers(users);
    } catch {
        container.innerHTML = '<p class="text-center text-rose-500 font-bold py-8">Failed to load users.</p>';
    }
}

function renderPermUsers(users) {
    const container = document.getElementById('permUsersList');
    if (!users.length) {
        container.innerHTML = '<p class="text-center text-gray-400 font-medium py-8">No IT Support users found.</p>';
        return;
    }
    container.innerHTML = users.map(u => {
        const initial = (u.first_name || '?')[0].toUpperCase();
        const canView = parseInt(u.can_view_team_mgmt) === 1;
        const canEdit = parseInt(u.can_edit_team_mgmt) === 1;
        return `
        <div class="flex flex-col sm:flex-row sm:items-center gap-3 py-4 border-b border-gray-100 last:border-0" id="perm-row-${u.id}">
            <div class="flex items-center gap-3 flex-1 min-w-0">
                <div class="w-10 h-10 rounded-full bg-gradient-to-br from-purple-500 to-purple-700 flex items-center justify-center text-white font-bold text-base shadow-sm flex-shrink-0">
                    ${initial}
                </div>
                <div class="min-w-0">
                    <p class="font-bold text-gray-900 text-base truncate text-lg">${u.first_name} ${u.last_name}</p>
                    <p class="text-base text-gray-500 truncate">${u.email}</p>
                </div>
            </div>
            <div class="flex items-center gap-3 flex-shrink-0">
                <label class="flex items-center gap-2 cursor-pointer select-none">
                    <div class="relative">
                        <input type="checkbox" class="sr-only perm-toggle"
                               data-user-id="${u.id}" data-column="can_view_team_mgmt"
                               ${canView ? 'checked' : ''}
                               onchange="toggleTmPerm(this)">
                        <div class="perm-track w-11 h-6 rounded-full transition-colors ${canView ? 'bg-blue-500' : 'bg-gray-300'}"></div>
                        <div class="perm-thumb absolute top-0.5 left-0.5 w-5 h-5 bg-white rounded-full shadow transition-transform ${canView ? 'translate-x-5' : ''}"></div>
                    </div>
                    <span class="text-base font-bold text-blue-700">View</span>
                </label>
                <label class="flex items-center gap-2 cursor-pointer select-none">
                    <div class="relative">
                        <input type="checkbox" class="sr-only perm-toggle"
                               data-user-id="${u.id}" data-column="can_edit_team_mgmt"
                               ${canEdit ? 'checked' : ''}
                               onchange="toggleTmPerm(this)">
                        <div class="perm-track w-11 h-6 rounded-full transition-colors ${canEdit ? 'bg-purple-500' : 'bg-gray-300'}"></div>
                        <div class="perm-thumb absolute top-0.5 left-0.5 w-5 h-5 bg-white rounded-full shadow transition-transform ${canEdit ? 'translate-x-5' : ''}"></div>
                    </div>
                    <span class="text-base font-bold text-purple-700">Edit</span>
                </label>
                <span id="perm-badge-${u.id}" class="px-2 py-1 rounded-full text-sm font-bold border whitespace-nowrap
                    ${canEdit ? 'bg-purple-100 text-purple-700 border-purple-300' : canView ? 'bg-blue-100 text-blue-700 border-blue-300' : 'bg-gray-100 text-gray-500 border-gray-200'}">
                    ${canEdit ? 'Edit Access' : canView ? 'View Access' : 'No Access'}
                </span>
            </div>
        </div>`;
    }).join('');
}

async function toggleTmPerm(checkbox) {
    const userId = checkbox.dataset.userId;
    const column = checkbox.dataset.column;
    const value  = checkbox.checked ? 1 : 0;
    const label  = checkbox.closest('label');
    const track  = label.querySelector('.perm-track');
    const thumb  = label.querySelector('.perm-thumb');

    if (checkbox.checked) {
        track.classList.replace('bg-gray-300', column === 'can_edit_team_mgmt' ? 'bg-purple-500' : 'bg-blue-500');
        thumb.classList.add('translate-x-5');
    } else {
        track.classList.remove('bg-purple-500', 'bg-blue-500');
        track.classList.add('bg-gray-300');
        thumb.classList.remove('translate-x-5');
    }

    try {
        const fd = new FormData();
        fd.append('toggle_tm_permission', '1');
        fd.append('user_id', userId);
        fd.append('column', column);
        fd.append('value', value);
        const r    = await fetch('team_management.php', { method: 'POST', body: fd });
        const data = await r.json();

        if (data.success) {
            const row     = document.getElementById(`perm-row-${userId}`);
            const toggles = row.querySelectorAll('.perm-toggle');
            let viewChecked = false, editChecked = false;

            toggles.forEach(t => {
                if (t.dataset.column === 'can_view_team_mgmt') {
                    if (column === 'can_edit_team_mgmt' && value === 1) {
                        t.checked = true;
                        t.closest('label').querySelector('.perm-track').classList.replace('bg-gray-300', 'bg-blue-500');
                        t.closest('label').querySelector('.perm-thumb').classList.add('translate-x-5');
                    }
                    if (column === 'can_view_team_mgmt' && value === 0) { t.checked = false; }
                    viewChecked = t.checked;
                }
                if (t.dataset.column === 'can_edit_team_mgmt') {
                    if (column === 'can_view_team_mgmt' && value === 0) {
                        t.checked = false;
                        t.closest('label').querySelector('.perm-track').classList.remove('bg-purple-500');
                        t.closest('label').querySelector('.perm-track').classList.add('bg-gray-300');
                        t.closest('label').querySelector('.perm-thumb').classList.remove('translate-x-5');
                    }
                    editChecked = t.checked;
                }
            });

            const badge = document.getElementById(`perm-badge-${userId}`);
            if (editChecked) {
                badge.className = 'px-2 py-1 rounded-full text-xs font-bold border whitespace-nowrap bg-purple-100 text-purple-700 border-purple-300';
                badge.textContent = 'Edit Access';
            } else if (viewChecked) {
                badge.className = 'px-2 py-1 rounded-full text-xs font-bold border whitespace-nowrap bg-blue-100 text-blue-700 border-blue-300';
                badge.textContent = 'View Access';
            } else {
                badge.className = 'px-2 py-1 rounded-full text-xs font-bold border whitespace-nowrap bg-gray-100 text-gray-500 border-gray-200';
                badge.textContent = 'No Access';
            }
        } else {
            checkbox.checked = !checkbox.checked;
            alert('Failed to update permission. Please try again.');
        }
    } catch {
        checkbox.checked = !checkbox.checked;
        alert('Network error. Please try again.');
    }
}

function applyStatusFilter(status) {
    const url = new URL(window.location.href);
    url.searchParams.set('status', status);
    window.location.href = url.toString();
}
function applyOfficeFilter(office) {
    const url = new URL(window.location.href);
    url.searchParams.set('office', office);
    window.location.href = url.toString();
}

let searchTimeout;
document.getElementById('searchInput')?.addEventListener('input', function() {
    clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => {
        const url = new URL(window.location.href);
        if (this.value.trim()) url.searchParams.set('search', this.value.trim());
        else url.searchParams.delete('search');
        window.location.href = url.toString();
    }, 500);
});

document.getElementById('selectAll')?.addEventListener('change', function() {
    document.querySelectorAll('.va-checkbox:not(:disabled)').forEach(cb => cb.checked = this.checked);
});
document.querySelectorAll('.va-checkbox').forEach(cb => {
    cb.addEventListener('change', function() {
        const all     = document.querySelectorAll('.va-checkbox:not(:disabled)');
        const checked = document.querySelectorAll('.va-checkbox:checked:not(:disabled)');
        const sa = document.getElementById('selectAll');
        if (sa) sa.checked = all.length === checked.length && all.length > 0;
    });
});

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        closeAssignModal(); closeReassignModal(); closeRemoveModal();
        closeBatchAssignModal(); closePermissionManager();
    }
});
window.addEventListener('click', e => {
    if (e.target.id === 'permissionManagerModal') closePermissionManager();
});
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>