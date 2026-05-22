<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

$db = (new Database())->getConnection();
$current_user_id = $_SESSION['user_id'] ?? 0;

// Auto-create table
$db->exec("CREATE TABLE IF NOT EXISTS `admin_webmail` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `full_name` varchar(255) NOT NULL,
    `email` varchar(255) NOT NULL,
    `password` varchar(500) NOT NULL,
    `notes` text DEFAULT NULL,
    `is_archived` tinyint(1) NOT NULL DEFAULT 0,
    `created_by` int(11) DEFAULT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ── Add permission columns if missing ─────────────────────────
try { $db->exec("ALTER TABLE users ADD COLUMN `can_view_webmail` tinyint(1) NOT NULL DEFAULT 0"); } catch(Exception $e) {}
try { $db->exec("ALTER TABLE users ADD COLUMN `can_edit_webmail` tinyint(1) NOT NULL DEFAULT 0"); } catch(Exception $e) {}

// ── Load current user ──────────────────────────────────────────
$cu = $db->prepare("SELECT id, profile_image, first_name, last_name, email, role, can_view_webmail, can_edit_webmail FROM users WHERE id = ?");
$cu->execute([$current_user_id]);
$current_user = $cu->fetch(PDO::FETCH_ASSOC);
$user_name    = ($current_user['first_name'] ?? '') . ' ' . ($current_user['last_name'] ?? '');
$first_letter = strtoupper(substr($current_user['first_name'] ?? 'U', 0, 1));
$role         = $current_user['role'] ?? '';

// ── Permission flags ───────────────────────────────────────────
$is_it_admin  = ($role === 'IT Admin');
$can_view     = $is_it_admin || !empty($current_user['can_view_webmail']);
$can_edit_wm  = $is_it_admin || !empty($current_user['can_edit_webmail']);

// ── Block access entirely if no view permission ────────────────
if (!$can_view) {
    $_SESSION['error'] = 'You do not have permission to access Admin Webmail.';
    header('Location: Dashboard.php'); exit();
}

// ── JSON password helpers ──────────────────────────────────────
$wm_password_file = $root_path . '/config/admin_webmail_passwords.json';

function wmReadPasswords($file) {
    if (!file_exists($file)) return [];
    return json_decode(file_get_contents($file), true) ?? [];
}
function wmWritePasswords($file, $data) {
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}
function wmAddPassword($file, $id, $email, $password, $fullName) {
    $data = wmReadPasswords($file);
    $data[$id] = ['wm_id'=>$id,'email'=>$email,'password'=>$password,'full_name'=>$fullName,'created_at'=>date('Y-m-d H:i:s'),'updated_at'=>date('Y-m-d H:i:s')];
    wmWritePasswords($file, $data);
}
function wmUpdatePassword($file, $id, $email, $password, $fullName) {
    $data = wmReadPasswords($file);
    if (isset($data[$id])) {
        $data[$id] = array_merge($data[$id], ['email'=>$email,'password'=>$password,'full_name'=>$fullName,'updated_at'=>date('Y-m-d H:i:s')]);
    } else { wmAddPassword($file,$id,$email,$password,$fullName); return; }
    wmWritePasswords($file, $data);
}
function wmDeletePassword($file, $id) {
    $data = wmReadPasswords($file); unset($data[$id]); wmWritePasswords($file, $data);
}
function wmRequireEdit($can_edit_wm) {
    if (!$can_edit_wm) { $_SESSION['wm_error']='You do not have edit permission for Admin Webmail.'; header('Location: admin_webmail.php'); exit(); }
}

// ── AJAX: get archived accounts ────────────────────────────────
if (isset($_GET['get_archived'])) {
    header('Content-Type: application/json');
    $s = $db->query("SELECT * FROM admin_webmail WHERE is_archived=1 ORDER BY full_name ASC");
    $rows = $s->fetchAll(PDO::FETCH_ASSOC);
    $pw_data = wmReadPasswords($wm_password_file);
    foreach ($rows as &$row) { $row['plain_password'] = $pw_data[$row['id']]['password'] ?? ''; }
    unset($row);
    echo json_encode($rows); exit();
}

// ── AJAX: get users for permission manager (IT Admin only) ─────
if (isset($_GET['get_wm_perm_users']) && $is_it_admin) {
    header('Content-Type: application/json');
    $ps = $db->query("SELECT id, first_name, last_name, role, office, can_view_webmail, can_edit_webmail FROM users WHERE is_archived=0 AND role IN ('IT Admin','IT Support') ORDER BY last_name ASC, first_name ASC");
    echo json_encode($ps->fetchAll(PDO::FETCH_ASSOC)); exit();
}

// ── AJAX: toggle webmail permission (IT Admin only) ────────────
if (isset($_POST['toggle_wm_permission']) && $is_it_admin) {
    header('Content-Type: application/json');
    $target_id  = (int)($_POST['user_id'] ?? 0);
    $perm_type  = $_POST['perm_type'] ?? ''; // 'view' or 'edit'
    $new_value  = (int)($_POST['new_value'] ?? 0);
    if ($target_id === $current_user_id) { echo json_encode(['success'=>false,'message'=>'Cannot change your own permission.']); exit(); }
    if (!in_array($perm_type, ['view','edit'])) { echo json_encode(['success'=>false,'message'=>'Invalid permission type.']); exit(); }
    $col = ($perm_type === 'view') ? 'can_view_webmail' : 'can_edit_webmail';
    // If granting edit, auto-grant view too
    if ($perm_type === 'edit' && $new_value) {
        $db->prepare("UPDATE users SET can_view_webmail=1, can_edit_webmail=1 WHERE id=?")->execute([$target_id]);
    }
    // If revoking view, auto-revoke edit too
    elseif ($perm_type === 'view' && !$new_value) {
        $db->prepare("UPDATE users SET can_view_webmail=0, can_edit_webmail=0 WHERE id=?")->execute([$target_id]);
    } else {
        $db->prepare("UPDATE users SET $col=? WHERE id=?")->execute([$new_value ? 1 : 0, $target_id]);
    }
    echo json_encode(['success'=>true]); exit();
}

// ── Archive ────────────────────────────────────────────────────
if (isset($_GET['archive'])) {
    wmRequireEdit($can_edit_wm);
    $db->prepare("UPDATE admin_webmail SET is_archived=1 WHERE id=?")->execute([(int)$_GET['archive']]);
    $_SESSION['wm_success']='Account archived successfully';
    header("Location: admin_webmail.php"); exit();
}

// ── Restore ────────────────────────────────────────────────────
if (isset($_GET['restore'])) {
    wmRequireEdit($can_edit_wm);
    $db->prepare("UPDATE admin_webmail SET is_archived=0 WHERE id=?")->execute([(int)$_GET['restore']]);
    $_SESSION['wm_success']='Account restored successfully';
    header("Location: admin_webmail.php"); exit();
}

// ── Permanent delete ───────────────────────────────────────────
if (isset($_GET['delete'])) {
    wmRequireEdit($can_edit_wm);
    $id = (int)$_GET['delete'];
    $db->prepare("DELETE FROM admin_webmail WHERE id=?")->execute([$id]);
    wmDeletePassword($wm_password_file, $id);
    $_SESSION['wm_success']='Account permanently deleted';
    header("Location: admin_webmail.php"); exit();
}

// ── Add / Edit ─────────────────────────────────────────────────
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['toggle_wm_permission'])) {
    wmRequireEdit($can_edit_wm);
    $wm_id    = trim($_POST['wm_id'] ?? '');
    $full_name= trim($_POST['full_name'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $password = trim($_POST['password'] ?? '');
    $notes    = trim($_POST['notes'] ?? '');

    if (!$full_name) $errors[]='Full name is required';
    if (!$email)     $errors[]='Email is required';
    elseif (!filter_var($email,FILTER_VALIDATE_EMAIL)) $errors[]='Invalid email format';
    if (!$wm_id && !$password) $errors[]='Password is required for new accounts';

    if (!$errors) {
        $q="SELECT id FROM admin_webmail WHERE email=?".($wm_id?" AND id<>$wm_id":'');
        $c=$db->prepare($q); $c->execute([$email]);
        if ($c->rowCount()) $errors[]='Email already exists';
    }

    if (!$errors) {
        if ($wm_id) {
            if ($password) {
                $hp=password_hash($password,PASSWORD_BCRYPT);
                $db->prepare("UPDATE admin_webmail SET full_name=?,email=?,password=?,notes=?,updated_at=NOW() WHERE id=?")->execute([$full_name,$email,$hp,$notes,$wm_id]);
                wmUpdatePassword($wm_password_file,$wm_id,$email,$password,$full_name);
            } else {
                $db->prepare("UPDATE admin_webmail SET full_name=?,email=?,notes=?,updated_at=NOW() WHERE id=?")->execute([$full_name,$email,$notes,$wm_id]);
                $data=wmReadPasswords($wm_password_file);
                if (isset($data[$wm_id])) { $data[$wm_id]=array_merge($data[$wm_id],['email'=>$email,'full_name'=>$full_name,'updated_at'=>date('Y-m-d H:i:s')]); wmWritePasswords($wm_password_file,$data); }
            }
            $_SESSION['wm_success']='Account updated successfully';
        } else {
            $hp=password_hash($password,PASSWORD_BCRYPT);
            $db->prepare("INSERT INTO admin_webmail (full_name,email,password,notes,created_by) VALUES (?,?,?,?,?)")->execute([$full_name,$email,$hp,$notes,$current_user_id]);
            $new_id=$db->lastInsertId();
            wmAddPassword($wm_password_file,$new_id,$email,$password,$full_name);
            $_SESSION['wm_success']='Account added successfully';
        }
        header("Location: admin_webmail.php"); exit();
    }
}

// ── Filters ────────────────────────────────────────────────────
$search  = $_GET['search'] ?? '';
$page    = max(1,(int)($_GET['page'] ?? 1));
$limit   = 15;
$offset  = ($page-1)*$limit;
$where   = "WHERE is_archived=0";
$params  = [];
if ($search) { $where.=" AND (full_name LIKE ? OR email LIKE ? OR notes LIKE ?)"; $sp="%$search%"; $params=[$sp,$sp,$sp]; }

$cnt=$db->prepare("SELECT COUNT(*) FROM admin_webmail $where"); $cnt->execute($params);
$total_accounts=(int)$cnt->fetchColumn();
$total_pages=max(1,ceil($total_accounts/$limit));

$st=$db->prepare("SELECT * FROM admin_webmail $where ORDER BY full_name ASC LIMIT ? OFFSET ?");
$pi=1; foreach($params as $p) $st->bindValue($pi++,$p,PDO::PARAM_STR);
$st->bindValue($pi++,$limit,PDO::PARAM_INT); $st->bindValue($pi,$offset,PDO::PARAM_INT); $st->execute();
$accounts=$st->fetchAll(PDO::FETCH_ASSOC);

$wm_passwords_data=wmReadPasswords($wm_password_file);
$archived_count=(int)$db->query("SELECT COUNT(*) FROM admin_webmail WHERE is_archived=1")->fetchColumn();
$success=$_SESSION['wm_success'] ?? ''; unset($_SESSION['wm_success']);
$wm_error=$_SESSION['wm_error'] ?? ''; unset($_SESSION['wm_error']);

require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebar.php';
?>

<div class="lg:ml-72 min-h-screen bg-gray-50 p-3 sm:p-6 md:p-8 lg:p-10">

    <!-- HEADER -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-6 md:mb-8 pb-4 md:pb-6 border-b-2 border-gray-200">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">Admin Webmail</h1>
            <p class="text-lg text-gray-600 mt-0.5 font-medium">
                <span class="font-bold text-gray-600"><?php echo $total_accounts; ?></span> active webmail accounts
                <?php if (!$can_edit_wm && $can_view): ?>
                <span class="ml-2 px-2 py-0.5 bg-gray-100 text-gray-500 rounded-full text-xs font-bold border border-gray-200">View Only</span>
                <?php endif; ?>
            </p>
        </div>
        <!-- Current user pill -->
        <div class="flex items-center gap-3 px-3 sm:px-5 py-3 bg-white rounded-2xl border-2 border-gray-200 shadow-md self-start lg:self-auto w-full sm:w-auto">
            <?php if (!empty($current_user['profile_image']) && file_exists($root_path.'/'.$current_user['profile_image'])): ?>
                <div class="w-10 h-10 sm:w-12 sm:h-12 rounded-full border-2 border-white shadow-md overflow-hidden flex-shrink-0">
                    <img src="<?php echo '../../'.$current_user['profile_image']; ?>" alt="Profile" class="w-full h-full object-cover">
                </div>
            <?php else: ?>
                <div class="w-10 h-10 sm:w-12 sm:h-12 rounded-full bg-gradient-to-br from-[#1e7b4b] to-[#2e8b57] flex items-center justify-center text-white font-bold text-xl shadow-md border-2 border-white flex-shrink-0">
                    <?php echo $first_letter; ?>
                </div>
            <?php endif; ?>
            <div class="flex flex-col min-w-0 flex-1">
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="font-bold text-gray-900 text-m sm:text-lg truncate"><?php echo htmlspecialchars($user_name); ?></span>
                    <span class="px-2 sm:px-3 py-1 bg-emerald-50 text-emerald-700 rounded-full text-m font-bold border-2 border-emerald-200 whitespace-nowrap"><?php echo htmlspecialchars($role); ?></span>
                    <?php if ($can_edit_wm && !$is_it_admin): ?>
                    <span class="px-2 py-0.5 bg-purple-100 text-purple-700 rounded-full text-xs font-bold border border-purple-200 whitespace-nowrap">
                        <i class="fas fa-shield-check mr-1"></i>Edit Access
                    </span>
                    <?php elseif ($can_view && !$can_edit_wm && !$is_it_admin): ?>
                    <span class="px-2 py-0.5 bg-blue-100 text-blue-700 rounded-full text-xs font-bold border border-blue-200 whitespace-nowrap">
                        <i class="fas fa-eye mr-1"></i>View Access
                    </span>
                    <?php endif; ?>
                </div>
                <span class="text-m text-gray-500 mt-0.5 truncate"><?php echo htmlspecialchars($_SESSION['user_email'] ?? ''); ?></span>
            </div>
            <a href="settings.php" class="ml-auto sm:ml-2 p-2 text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-lg transition-colors flex-shrink-0">
                <i class="fas fa-cog text-xl"></i>
            </a>
        </div>
    </div>

    <!-- ALERTS -->
    <?php if (!empty($errors)): ?>
    <div class="mb-6 p-4 bg-red-50 border-2 border-red-300 text-red-800 rounded-xl text-m font-semibold flex items-start gap-3">
        <i class="fas fa-exclamation-circle text-red-500 text-lg mt-0.5"></i>
        <ul class="list-disc list-inside space-y-1"><?php foreach($errors as $e) echo '<li>'.htmlspecialchars($e).'</li>'; ?></ul>
    </div>
    <?php endif; ?>
    <?php if ($wm_error): ?>
    <div class="mb-6 p-4 bg-red-50 border-2 border-red-300 text-red-800 rounded-xl text-m font-semibold flex items-center gap-3">
        <i class="fas fa-lock text-red-500 text-lg"></i><?php echo htmlspecialchars($wm_error); ?>
    </div>
    <?php endif; ?>
    <?php if ($success): ?>
    <div class="mb-6 p-4 bg-emerald-50 border-2 border-emerald-300 text-emerald-800 rounded-xl text-m font-semibold flex items-center gap-3">
        <i class="fas fa-check-circle text-emerald-500 text-lg"></i><?php echo htmlspecialchars($success); ?>
    </div>
    <?php endif; ?>

    <!-- VIEW-ONLY BANNER -->
    <?php if (!$can_edit_wm && !$is_it_admin): ?>
    <div class="mb-6 p-4 bg-amber-50 border-2 border-amber-300 text-amber-800 rounded-xl text-m font-semibold flex items-center gap-3">
        <i class="fas fa-info-circle text-amber-500 text-lg"></i>
        You have <strong>view-only</strong> access. Contact an IT Admin to request edit permissions.
    </div>
    <?php endif; ?>

    <!-- TAB BAR -->
    <div class="flex items-center border-b-2 border-gray-200 mb-5 md:mb-6 overflow-x-auto">
        <span class="px-3 sm:px-6 py-3 text-m font-bold text-[#1e7b4b] border-b-[3px] border-[#1e7b4b] -mb-[2px] whitespace-nowrap flex-shrink-0">
            All Accounts
        </span>
        <div class="ml-auto pb-2 flex items-center gap-2 flex-shrink-0 pl-2">
            <?php if ($is_it_admin): ?>
            <button onclick="openWmPermModal()"
                    class="px-2 sm:px-4 py-2 rounded-lg text-m font-bold border-2 border-purple-400 text-purple-700 hover:bg-purple-50 flex items-center gap-1 sm:gap-2 transition-colors whitespace-nowrap">
                <i class="fas fa-user-shield"></i>
                <span class="hidden sm:inline">Permissions</span>
            </button>
            <?php endif; ?>
            <button onclick="openArchivedModal()"
                    class="px-2 sm:px-4 py-2 rounded-lg text-m font-bold border-2 border-amber-400 text-amber-700 hover:bg-amber-50 flex items-center gap-1 sm:gap-2 transition-colors whitespace-nowrap">
                <i class="fas fa-user-slash"></i>
                <span class="hidden sm:inline">Resigned</span>
                <?php if ($archived_count > 0): ?>
                <span class="inline-flex items-center justify-center w-5 h-5 bg-amber-500 text-white rounded-full text-m font-bold"><?php echo $archived_count; ?></span>
                <?php endif; ?>
            </button>
        </div>
    </div>

    <!-- SEARCH + ADD -->
    <div class="flex flex-col sm:flex-row sm:flex-wrap items-stretch sm:items-end gap-3 mb-6">
        <div class="w-full sm:w-80">
            <label class="block text-m font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Search</label>
            <div class="relative">
                <i class="fas fa-search absolute left-4 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                <input type="text" id="searchInput" placeholder="Search name, email, notes…"
                       value="<?php echo htmlspecialchars($search); ?>"
                       class="w-full pl-11 pr-4 py-3 bg-white border-2 border-gray-300 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all hover:border-gray-400">
            </div>
        </div>
        <?php if ($can_edit_wm): ?>
        <div class="sm:ml-auto">
            <button onclick="openAddModal()"
                    class="w-full sm:w-auto px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-m font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg inline-flex items-center justify-center gap-2 border-2 border-[#165c38]">
                <i class="fas fa-plus"></i> Add Webmail Account
            </button>
        </div>
        <?php endif; ?>
    </div>

    <!-- TABLE -->
    <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-lg">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr class="bg-gray-100 border-b-2 border-gray-300">
                        <th class="text-center px-3 sm:px-4 py-4 text-m font-bold text-gray-600 uppercase tracking-wider w-10 sm:w-12">#</th>
                        <th class="text-left px-3 sm:px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Full Name</th>
                        <th class="text-left px-5 py-4 text-m font-bold text-blue-700 uppercase tracking-wider bg-blue-50 hidden md:table-cell">
                            Webmail <span class="ml-1 text-m font-normal text-blue-400 normal-case">(click to copy)</span>
                        </th>
                        <th class="text-left px-5 py-4 text-m font-bold text-amber-700 uppercase tracking-wider bg-amber-50 hidden lg:table-cell">
                            Password <span class="ml-1 text-m font-normal text-amber-400 normal-case">(click to copy)</span>
                        </th>
                        <th class="text-left px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider hidden xl:table-cell">Notes</th>
                        <th class="text-left px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider hidden lg:table-cell">Added</th>
                        <th class="text-right px-3 sm:px-5 py-4 text-m font-bold text-gray-600 uppercase tracking-wider">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($accounts)): ?>
                    <tr>
                        <td colspan="7" class="px-6 py-16 text-center bg-gray-50">
                            <i class="fas fa-envelope-open text-5xl text-gray-300 mb-4 block"></i>
                            <p class="text-lg font-bold text-gray-700">No webmail accounts found</p>
                            <p class="text-m text-gray-500 mt-1"><?php echo $can_edit_wm ? 'Click "Add Webmail Account" to get started' : 'No accounts have been added yet'; ?></p>
                        </td>
                    </tr>
                    <?php else: $counter=$offset+1; foreach($accounts as $acc):
                        $plain_pw   = $wm_passwords_data[$acc['id']]['password'] ?? '';
                        $safe_email = htmlspecialchars($acc['email'], ENT_QUOTES);
                        $safe_pw    = htmlspecialchars($plain_pw, ENT_QUOTES);
                    ?>
                    <tr class="border-b border-gray-200 hover:bg-blue-50/30 transition-colors">
                        <td class="px-3 sm:px-4 py-4 text-center"><span class="text-m font-bold text-gray-400"><?php echo $counter++; ?></span></td>
                        <td class="px-3 sm:px-5 py-4">
                            <div class="flex items-center gap-3">
                                <div class="w-9 h-9 sm:w-11 sm:h-11 rounded-full bg-gradient-to-br from-indigo-500 to-indigo-600 flex items-center justify-center text-white font-bold text-m sm:text-lg shadow-sm border-2 border-white flex-shrink-0">
                                    <?php echo strtoupper(substr($acc['full_name'],0,1)); ?>
                                </div>
                                <div class="min-w-0">
                                    <div class="font-bold text-gray-900 text-m sm:text-base leading-snug"><?php echo htmlspecialchars($acc['full_name']); ?></div>
                                    <div class="text-m text-gray-500 md:hidden truncate"><?php echo htmlspecialchars($acc['email']); ?></div>
                                </div>
                            </div>
                        </td>
                        <td class="px-3 py-4 bg-blue-50/40 hidden md:table-cell">
                            <button onclick="copyCell(this,'<?php echo $safe_email; ?>')"
                                    class="copy-cell-btn group w-full flex items-center gap-2 text-left hover:bg-blue-100/60 rounded-xl px-3 py-2.5 transition-colors border-2 border-transparent hover:border-blue-200"
                                    title="Click to copy email">
                                <span class="copy-value text-m font-medium text-gray-700 truncate flex-1"><?php echo htmlspecialchars($acc['email']); ?></span>
                                <i class="fas fa-copy text-blue-300 group-hover:text-blue-500 transition-colors flex-shrink-0"></i>
                            </button>
                        </td>
                        <td class="px-3 py-4 bg-amber-50/40 hidden lg:table-cell">
                            <div class="flex items-center gap-2">
                                <button onclick="copyCell(this,'<?php echo $safe_pw; ?>')"
                                        class="copy-cell-btn group flex items-center gap-2 text-left hover:bg-amber-100/60 rounded-xl px-3 py-2.5 transition-colors border-2 border-transparent hover:border-amber-200 flex-1 min-w-0"
                                        title="Click to copy password">
                                    <code class="pw-display font-mono text-m font-bold text-gray-700 tracking-widest select-none flex-1"
                                          data-pw="<?php echo $safe_pw; ?>" data-visible="0">••••••••</code>
                                    <i class="fas fa-copy text-amber-300 group-hover:text-amber-500 transition-colors flex-shrink-0"></i>
                                </button>
                                <button onclick="togglePwDisplay(this)"
                                        class="flex-shrink-0 w-8 h-8 flex items-center justify-center rounded-lg border-2 border-gray-200 bg-white text-gray-400 hover:text-gray-700 hover:bg-gray-50 hover:border-gray-300 transition-colors"
                                        title="Show / hide password"><i class="fas fa-eye"></i></button>
                            </div>
                        </td>
                        <td class="px-5 py-4 hidden xl:table-cell">
                            <span class="text-m text-gray-500 font-medium"><?php echo htmlspecialchars($acc['notes'] ?: '—'); ?></span>
                        </td>
                        <td class="px-5 py-4 hidden lg:table-cell">
                            <div class="text-m font-semibold text-gray-700"><?php echo date('M d, Y',strtotime($acc['created_at'])); ?></div>
                        </td>
                        <td class="px-3 sm:px-5 py-4 text-right whitespace-nowrap">
                            <?php if ($can_edit_wm): ?>
                            <button onclick='openEditModal(<?php echo json_encode(['id'=>$acc['id'],'full_name'=>$acc['full_name'],'email'=>$acc['email'],'password'=>$plain_pw,'notes'=>$acc['notes']]); ?>)'
                                    class="px-2 sm:px-3.5 py-2 bg-amber-400 hover:bg-amber-500 text-gray-900 rounded-lg text-m font-bold transition-colors mr-1 sm:mr-1.5 inline-flex items-center gap-1 sm:gap-1.5 border border-amber-500 shadow-sm">
                                <i class="fas fa-edit"></i><span class="hidden sm:inline">EDIT</span>
                            </button>
                            <button onclick="openArchiveConfirm(<?php echo $acc['id']; ?>,'<?php echo addslashes(htmlspecialchars($acc['full_name'],ENT_QUOTES)); ?>')"
                                    class="px-2 sm:px-3.5 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-m font-bold transition-colors inline-flex items-center gap-1 sm:gap-1.5 border border-rose-700 shadow-sm">
                                <i class="fas fa-user-slash"></i><span class="hidden sm:inline">ARCHIVE</span>
                            </button>
                            <?php else: ?>
                            <span class="px-2 sm:px-4 py-2 bg-gray-50 text-gray-400 rounded-lg text-m font-bold inline-flex items-center border-2 border-gray-100 cursor-not-allowed" title="View only">
                                <i class="fas fa-eye text-gray-300 sm:mr-1.5"></i>
                                <span class="hidden sm:inline">View Only</span>
                            </span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- PAGINATION -->
    <div class="flex flex-col items-center justify-center gap-3 mt-6">
        <p class="text-m font-semibold text-gray-600">Page <?php echo $page; ?> of <?php echo $total_pages; ?> (<?php echo $total_accounts; ?> accounts)</p>
        <?php if ($total_pages>1): ?>
        <div class="flex items-center gap-2 flex-wrap justify-center">
            <?php if($page>1): ?><a href="?page=<?php echo $page-1; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m text-gray-700 hover:bg-gray-100 font-bold">Prev</a><?php else: ?><span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-m text-gray-400 bg-gray-50 cursor-not-allowed font-bold">Prev</span><?php endif; ?>
            <?php
            $ps=max(1,$page-2); $pe=min($total_pages,$page+2);
            if($ps>1){echo '<a href="?page=1&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m font-bold text-gray-700 hover:bg-gray-100">1</a>'; if($ps>2)echo '<span class="text-gray-400 font-bold px-1">…</span>';}
            for($i=$ps;$i<=$pe;$i++) echo '<a href="?page='.$i.'&search='.urlencode($search).'" class="px-4 py-2 rounded-lg text-m font-bold border-2 '.($i==$page?'bg-[#1e7b4b] text-white border-[#1e7b4b]':'border-gray-300 text-gray-700 hover:bg-gray-100').'">'.$i.'</a>';
            if($pe<$total_pages){if($pe<$total_pages-1)echo '<span class="text-gray-400 font-bold px-1">…</span>'; echo '<a href="?page='.$total_pages.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m font-bold text-gray-700 hover:bg-gray-100">'.$total_pages.'</a>';}
            ?>
            <?php if($page<$total_pages): ?><a href="?page=<?php echo $page+1; ?>&search=<?php echo urlencode($search); ?>" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m text-gray-700 hover:bg-gray-100 font-bold">Next</a><?php else: ?><span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-m text-gray-400 bg-gray-50 cursor-not-allowed font-bold">Next</span><?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>


<!-- ════════════════════════════════════════════════════════════
     PERMISSION MANAGER MODAL (IT Admin only)
════════════════════════════════════════════════════════════ -->
<?php if ($is_it_admin): ?>
<div id="wmPermModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 backdrop-blur-sm p-4">
    <div class="bg-white rounded-2xl w-full max-w-4xl max-h-[90vh] flex flex-col shadow-2xl border-2 border-purple-200">
        <div class="px-6 md:px-8 py-5 border-b-2 border-purple-200 bg-gradient-to-r from-purple-50 to-white flex-shrink-0">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-lg font-bold text-gray-900 flex items-center gap-3">
                        <i class="fas fa-user-shield text-purple-600"></i> Webmail Access Permissions
                    </h3>
                    <p class="text-m text-gray-500 mt-0.5 font-medium">Manage who can view or edit Admin Webmail accounts</p>
                </div>
                <button onclick="closeWmPermModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors">
                    <i class="fas fa-times text-lg"></i>
                </button>
            </div>
        </div>
        <div class="px-6 md:px-8 pt-5 pb-3 flex-shrink-0">
            <div class="flex flex-col sm:flex-row gap-3">
                <div class="relative flex-1 max-w-sm">
                    <i class="fas fa-search absolute left-4 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                    <input type="text" id="wmPermSearch" placeholder="Search users..."
                           oninput="filterWmPermUsers()"
                           class="w-full pl-11 pr-4 py-2.5 bg-white border-2 border-gray-200 rounded-xl text-m font-medium focus:border-purple-400 focus:ring-4 focus:ring-purple-400/10 transition-all">
                </div>
                <div class="flex items-center gap-2 px-4 py-2.5 bg-purple-50 rounded-xl border-2 border-purple-200 text-m font-bold text-purple-700 whitespace-nowrap">
                    <i class="fas fa-eye"></i><span id="wmViewCount">0</span> can view
                </div>
                <div class="flex items-center gap-2 px-4 py-2.5 bg-indigo-50 rounded-xl border-2 border-indigo-200 text-m font-bold text-indigo-700 whitespace-nowrap">
                    <i class="fas fa-shield-check"></i><span id="wmEditCount">0</span> can edit
                </div>
            </div>
        </div>
        <div class="flex-1 overflow-y-auto px-6 md:px-8 pb-6">
            <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden">
                <table class="w-full">
                    <thead>
                        <tr class="border-b-2 border-gray-200 bg-gray-50">
                            <th class="text-left px-5 py-3 text-m font-bold text-gray-500 uppercase tracking-wider">User</th>
                            <th class="text-left px-5 py-3 text-m font-bold text-gray-500 uppercase tracking-wider hidden sm:table-cell">Role</th>
                            <th class="text-center px-5 py-3 text-m font-bold text-blue-700 uppercase tracking-wider">View Access</th>
                            <th class="text-center px-5 py-3 text-m font-bold text-purple-700 uppercase tracking-wider">Edit Access</th>
                        </tr>
                    </thead>
                    <tbody id="wmPermTableBody">
                        <tr><td colspan="4" class="px-6 py-10 text-center text-m text-gray-400">
                            <i class="fas fa-spinner fa-spin text-lg block mb-2"></i>Loading...
                        </td></tr>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="px-6 md:px-8 py-4 border-t-2 border-gray-200 bg-purple-50 flex-shrink-0">
            <p class="text-m text-purple-700 font-medium">
                <i class="fas fa-info-circle mr-1"></i>
                IT Admins always have full access. Granting Edit Access auto-grants View Access.
            </p>
        </div>
    </div>
</div>
<?php endif; ?>


<!-- ════════════════ ADD MODAL ════════════════ -->
<div id="addModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-xl max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200">
        <div class="flex items-center justify-between px-8 py-5 border-b-2 border-emerald-200 bg-gradient-to-r from-emerald-50 to-white sticky top-0 z-10">
            <div>
                <h3 class="text-lg font-bold text-gray-900">Add Webmail Account</h3>
                <p class="text-m text-gray-500 mt-0.5 font-medium">Fill in the account credentials</p>
            </div>
            <button onclick="closeAddModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
        </div>
        <form method="POST">
            <input type="hidden" name="wm_id" value="">
            <div class="p-8 space-y-5">
                <div>
                    <label class="block text-m font-bold text-gray-700 mb-2">Full Name <span class="text-red-500">*</span></label>
                    <input type="text" name="full_name" placeholder="e.g. Ame, Virginia"
                           class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                </div>
                <div>
                    <label class="block text-m font-bold text-gray-700 mb-2">Email Address <span class="text-red-500">*</span></label>
                    <input type="email" name="email" placeholder="e.g. Virginia@archerscontactsolutions.com"
                           class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                </div>
                <div>
                    <label class="block text-m font-bold text-gray-700 mb-2">Password <span class="text-red-500">*</span></label>
                    <input type="text" name="password" placeholder="Enter password"
                           class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all"
                           autocomplete="new-password">
                    <p class="text-m text-amber-600 mt-1.5 font-medium flex items-center gap-1.5"><i class="fas fa-info-circle"></i> Stored hashed in DB; plain text saved to admin reference file</p>
                </div>
                <div>
                    <label class="block text-m font-bold text-gray-700 mb-2">Notes <span class="text-gray-400 font-normal">(Optional)</span></label>
                    <textarea name="notes" rows="3" placeholder="Role, department, or extra info…"
                              class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all resize-none"></textarea>
                </div>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white sticky bottom-0">
                <button type="button" onclick="closeAddModal()" class="px-6 py-3 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-m font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg border-2 border-[#165c38]">Save Account</button>
            </div>
        </form>
    </div>
</div>


<!-- ════════════════ EDIT MODAL ════════════════ -->
<div id="editModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-xl max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200">
        <div class="flex items-center justify-between px-8 py-5 border-b-2 border-amber-200 bg-gradient-to-r from-amber-50 to-white sticky top-0 z-10">
            <div>
                <h3 class="text-lg font-bold text-gray-900">Edit Webmail Account</h3>
                <p id="editSubtitle" class="text-m text-gray-500 mt-0.5 font-medium"></p>
            </div>
            <button onclick="closeEditModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
        </div>
        <form method="POST">
            <input type="hidden" name="wm_id" id="editId">
            <div class="p-8 space-y-5">
                <div>
                    <label class="block text-m font-bold text-gray-700 mb-2">Full Name <span class="text-red-500">*</span></label>
                    <input type="text" name="full_name" id="editName" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all">
                </div>
                <div>
                    <label class="block text-m font-bold text-gray-700 mb-2">Email Address <span class="text-red-500">*</span></label>
                    <input type="email" name="email" id="editEmail" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all">
                </div>
                <div>
                    <label class="block text-m font-bold text-gray-700 mb-2">New Password <span class="text-gray-400 font-normal">(leave blank to keep current)</span></label>
                    <input type="text" name="password" id="editPw" placeholder="Enter new password or leave blank…"
                           class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all"
                           autocomplete="new-password">
                    <div id="curPwBox" class="mt-2 hidden px-4 py-3 bg-amber-50 border-2 border-amber-200 rounded-xl flex items-center justify-between gap-3">
                        <div class="min-w-0">
                            <p class="text-m text-amber-700 font-semibold mb-0.5">Current password:</p>
                            <code id="curPwVal" class="font-mono text-m font-bold text-amber-900 break-all"></code>
                        </div>
                        <button type="button" onclick="copyText(document.getElementById('curPwVal').textContent,'Current password copied!')"
                                class="flex-shrink-0 px-3 py-1.5 bg-amber-400 hover:bg-amber-500 text-gray-900 rounded-lg text-m font-bold border border-amber-500 transition-colors">
                            <i class="fas fa-copy mr-1"></i>Copy
                        </button>
                    </div>
                </div>
                <div>
                    <label class="block text-m font-bold text-gray-700 mb-2">Notes <span class="text-gray-400 font-normal">(Optional)</span></label>
                    <textarea name="notes" id="editNotes" rows="3" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all resize-none"></textarea>
                </div>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white sticky bottom-0">
                <button type="button" onclick="closeEditModal()" class="px-6 py-3 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-amber-400 text-gray-900 rounded-xl text-m font-bold hover:bg-amber-500 transition-colors shadow-lg border-2 border-amber-500">Update Account</button>
            </div>
        </form>
    </div>
</div>


<!-- ════════════════ ARCHIVE CONFIRM ════════════════ -->
<div id="archiveModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-rose-200 bg-gradient-to-r from-rose-50 to-white">
            <h3 class="text-lg font-bold text-gray-900">Archive Account</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200"><i class="fas fa-archive text-2xl text-rose-600"></i></div>
            <p class="text-lg font-bold text-gray-900 mb-2">Archive this account?</p>
            <p class="text-lg font-extrabold text-rose-700 mb-4 bg-rose-50 p-3 rounded-xl border-2 border-rose-200" id="archiveAccName"></p>
            <p class="text-m text-gray-600 bg-amber-50 p-3 rounded-xl border-2 border-amber-200 font-medium"><i class="fas fa-info-circle text-amber-500 mr-2"></i>You can restore it from the Archived list anytime.</p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button onclick="closeArchiveModal()" class="px-6 py-3 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <a href="#" id="archiveConfirmBtn" class="px-6 py-3 bg-rose-600 text-white rounded-xl text-m font-bold hover:bg-rose-700 transition-colors shadow-lg border-2 border-rose-700 flex items-center gap-2">
                <i class="fas fa-user-slash"></i>Archive
            </a>
        </div>
    </div>
</div>


<!-- ════════════════ ARCHIVED LIST MODAL (full-screen) ════════════════ -->
<div id="archivedModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 backdrop-blur-sm">
    <div class="bg-white w-full h-full flex flex-col shadow-2xl">
        <div class="px-4 md:px-8 py-4 md:py-5 border-b-2 border-amber-200 bg-gradient-to-r from-amber-50 to-white flex-shrink-0">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-lg font-bold text-gray-900 flex items-center gap-2"><i class="fas fa-archive text-amber-600"></i> Resigned / Archived Accounts</h3>
                    <p class="text-m text-gray-500 mt-0.5 font-medium hidden sm:block">Accounts that have been archived from the system</p>
                </div>
                <button onclick="closeArchivedModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors"><i class="fas fa-times text-lg"></i></button>
            </div>
        </div>
        <div class="px-4 md:px-8 pt-4 pb-0 flex-shrink-0">
            <div class="relative mb-4 w-full md:max-w-sm">
                <i class="fas fa-search absolute left-4 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                <input type="text" id="archivedSearch" placeholder="Search archived accounts…"
                       class="w-full pl-11 pr-4 py-2.5 bg-white border-2 border-gray-200 rounded-xl text-m font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all"
                       oninput="filterArchived()">
            </div>
        </div>
        <div class="flex-1 overflow-y-auto px-4 md:px-8 pb-6">
            <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[750px]">
                        <thead>
                            <tr class="bg-amber-50 border-b-2 border-amber-200">
                                <th class="text-center px-4 py-3 text-m font-bold text-gray-600 uppercase tracking-wider w-10">#</th>
                                <th class="text-left px-5 py-3 text-m font-bold text-gray-600 uppercase tracking-wider">Full Name</th>
                                <th class="text-left px-5 py-3 text-m font-bold text-blue-700 uppercase tracking-wider bg-blue-50">Webmail <span class="text-m font-normal text-blue-400 normal-case">(click)</span></th>
                                <th class="text-left px-5 py-3 text-m font-bold text-amber-700 uppercase tracking-wider bg-amber-50">Password <span class="text-m font-normal text-amber-400 normal-case">(click)</span></th>
                                <th class="text-left px-5 py-3 text-m font-bold text-gray-600 uppercase tracking-wider">Archived On</th>
                                <?php if ($can_edit_wm): ?><th class="text-right px-5 py-3 text-m font-bold text-gray-600 uppercase tracking-wider">Actions</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody id="archivedBody">
                            <tr><td colspan="<?php echo $can_edit_wm ? 6 : 5; ?>" class="px-6 py-10 text-center text-m text-gray-400"><i class="fas fa-spinner fa-spin text-lg block mb-2"></i>Loading…</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php if ($can_edit_wm): ?>
        <div class="px-4 md:px-8 py-4 border-t-2 border-gray-200 bg-gray-50 flex-shrink-0">
            <p class="text-m text-gray-500 font-medium">Restore to make active again. Permanent delete cannot be undone.</p>
        </div>
        <?php endif; ?>
    </div>
</div>


<!-- ════════════════ RESTORE CONFIRM ════════════════ -->
<div id="restoreModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-[60] p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-emerald-200 bg-gradient-to-r from-emerald-50 to-white">
            <h3 class="text-lg font-bold text-gray-900">Restore Account</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-emerald-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-emerald-200"><i class="fas fa-undo text-2xl text-emerald-600"></i></div>
            <p class="text-lg font-bold text-gray-900 mb-2">Restore this account?</p>
            <p class="text-lg font-extrabold text-emerald-700 mb-3 bg-emerald-50 p-3 rounded-xl border-2 border-emerald-200" id="restoreAccName"></p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white">
            <button onclick="closeRestoreModal()" class="px-6 py-3 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <a href="#" id="restoreBtn" class="px-6 py-3 bg-emerald-600 text-white rounded-xl text-m font-bold hover:bg-emerald-700 transition-colors shadow-lg border-2 border-emerald-700 flex items-center gap-2">
                <i class="fas fa-undo"></i>Restore
            </a>
        </div>
    </div>
</div>


<!-- ════════════════ PERMANENT DELETE CONFIRM ════════════════ -->
<div id="deleteModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-[60] p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-red-300 bg-gradient-to-r from-red-50 to-white">
            <h3 class="text-lg font-bold text-gray-900">Permanently Delete</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-red-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-red-200"><i class="fas fa-trash-alt text-2xl text-red-600"></i></div>
            <p class="text-lg font-bold text-gray-900 mb-2">Permanently delete this account?</p>
            <p class="text-lg font-extrabold text-red-700 mb-4 bg-red-50 p-3 rounded-xl border-2 border-red-200" id="deleteAccName"></p>
            <p class="text-m text-gray-600 bg-red-50 p-3 rounded-xl border-2 border-red-200 font-medium"><i class="fas fa-exclamation-triangle text-red-500 mr-2"></i>This action <strong>cannot be undone</strong>.</p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-red-50 to-white">
            <button onclick="closeDeleteModal()" class="px-6 py-3 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <a href="#" id="deleteBtn" class="px-6 py-3 bg-red-600 text-white rounded-xl text-m font-bold hover:bg-red-700 transition-colors shadow-lg border-2 border-red-700 flex items-center gap-2">
                <i class="fas fa-trash-alt"></i>Delete Permanently
            </a>
        </div>
    </div>
</div>


<script>
const CAN_EDIT_WM = <?php echo $can_edit_wm ? 'true' : 'false'; ?>;
const IS_IT_ADMIN = <?php echo $is_it_admin ? 'true' : 'false'; ?>;
let allArchived = [];
let allWmPermUsers = [];

// ── UTILS ─────────────────────────────────────────────────────
function copyText(text, msg) { navigator.clipboard.writeText(text).then(() => showNotif(msg||'Copied!')); }
function showNotif(msg) {
    const n = document.createElement('div');
    n.style.cssText = 'position:fixed;bottom:24px;right:24px;z-index:9999;padding:14px 22px;background:#fef3c7;color:#92400e;border:2px solid #f59e0b;border-radius:12px;box-shadow:0 4px 20px rgba(0,0,0,.15);font-weight:700;font-size:14px;';
    n.textContent = msg; document.body.appendChild(n);
    setTimeout(() => { n.style.transition='opacity .4s'; n.style.opacity='0'; setTimeout(()=>n.remove(),400); }, 2800);
}
function eh(s) {
    if (!s) return '';
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}
function copyCell(btn, text) {
    if (!text) { showNotif('Nothing to copy.'); return; }
    navigator.clipboard.writeText(text).then(() => {
        const icon = btn.querySelector('i.fa-copy,i.fa-check');
        if (icon) { const orig=icon.className; icon.className='fas fa-check text-emerald-500 flex-shrink-0'; btn.classList.add('border-emerald-300','bg-emerald-50/60'); setTimeout(()=>{ icon.className=orig; btn.classList.remove('border-emerald-300','bg-emerald-50/60'); },1800); }
        showNotif('Copied!');
    }).catch(()=>{ const ta=document.createElement('textarea'); ta.value=text; ta.style.cssText='position:fixed;opacity:0'; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); document.body.removeChild(ta); showNotif('Copied!'); });
}
function togglePwDisplay(eyeBtn) {
    const pw=eyeBtn.closest('div').querySelector('.pw-display'); const icon=eyeBtn.querySelector('i'); if(!pw)return;
    const v=pw.dataset.visible==='1';
    if(v){pw.textContent='••••••••';pw.dataset.visible='0';icon.classList.replace('fa-eye-slash','fa-eye');}
    else{pw.textContent=pw.dataset.pw||'—';pw.dataset.visible='1';icon.classList.replace('fa-eye','fa-eye-slash');}
}

// ── PERMISSION MANAGER ────────────────────────────────────────
async function openWmPermModal() {
    document.getElementById('wmPermModal').classList.remove('hidden');
    document.body.style.overflow='hidden';
    await loadWmPermUsers();
}
function closeWmPermModal() { document.getElementById('wmPermModal').classList.add('hidden'); document.body.style.overflow='auto'; }
async function loadWmPermUsers() {
    const tbody=document.getElementById('wmPermTableBody');
    tbody.innerHTML='<tr><td colspan="4" class="px-6 py-10 text-center text-m text-gray-400"><i class="fas fa-spinner fa-spin text-lg block mb-2"></i>Loading...</td></tr>';
    try {
        const r=await fetch('?get_wm_perm_users=1');
        allWmPermUsers=await r.json();
        renderWmPermTable(allWmPermUsers);
    } catch { tbody.innerHTML='<tr><td colspan="4" class="px-6 py-10 text-center text-rose-500 font-bold">Failed to load users.</td></tr>'; }
}
function filterWmPermUsers() {
    const q=(document.getElementById('wmPermSearch')?.value||'').toLowerCase();
    renderWmPermTable(allWmPermUsers.filter(u=>!q||u.first_name.toLowerCase().includes(q)||u.last_name.toLowerCase().includes(q)));
}
function renderWmPermTable(list) {
    const tbody=document.getElementById('wmPermTableBody');
    const rcMap={'IT Admin':'bg-purple-100 text-purple-800 border-purple-300','IT Support':'bg-blue-100 text-blue-800 border-blue-300'};
    if (!list.length) { tbody.innerHTML='<tr><td colspan="4" class="px-6 py-10 text-center bg-gray-50 text-m font-bold text-gray-500">No users found</td></tr>'; updateWmCounts(); return; }
    tbody.innerHTML=list.map((u,i)=>{
        const rc=rcMap[u.role]||'bg-gray-100 text-gray-800 border-gray-300';
        const initial=(u.first_name||'U')[0].toUpperCase();
        const isAdmin=u.role==='IT Admin';
        const hasView=isAdmin||!!parseInt(u.can_view_webmail);
        const hasEdit=isAdmin||!!parseInt(u.can_edit_webmail);
        // View toggle
        const vChecked=hasView?'checked':''; const vDis=isAdmin?'disabled':'';
        const vTrackCls=hasView?'bg-blue-500 border-blue-500':'bg-gray-300 border-gray-300';
        const vThumbPos=hasView?'left-6':'left-0.5';
        // Edit toggle
        const eChecked=hasEdit?'checked':''; const eDis=isAdmin?'disabled':'';
        const eTrackCls=hasEdit?'bg-purple-600 border-purple-600':'bg-gray-300 border-gray-300';
        const eThumbPos=hasEdit?'left-6':'left-0.5';
        return `<tr class="border-b border-gray-100 hover:bg-gray-50/60 transition-colors ${i%2===0?'':'bg-gray-50/30'}">
            <td class="px-5 py-3">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-full bg-gradient-to-br from-[#1e7b4b] to-[#2e8b57] flex items-center justify-center text-white font-bold text-m shadow-sm border-2 border-white flex-shrink-0">${initial}</div>
                    <div><div class="font-bold text-gray-900 text-m uppercase">${eh(u.last_name)}, ${eh(u.first_name)}</div><div class="text-xs text-gray-400">ID #${u.id}</div></div>
                </div>
            </td>
            <td class="px-5 py-3 hidden sm:table-cell"><span class="px-2.5 py-0.5 ${rc} rounded-full text-xs font-bold border">${eh(u.role)}</span></td>
            <td class="px-5 py-3 text-center">
                <label class="inline-flex items-center gap-2 cursor-pointer ${isAdmin?'opacity-70 cursor-not-allowed':''}">
                    <span class="text-m font-bold ${hasView?'text-blue-600':'text-gray-400'}" id="wm-vlabel-${u.id}">${isAdmin?'Always On':(hasView?'Granted':'No Access')}</span>
                    <div class="relative">
                        <input type="checkbox" id="wm-vcb-${u.id}" class="sr-only" ${vChecked} ${vDis} onchange="toggleWmPerm(${u.id},'view',this.checked,'${eh(u.first_name)} ${eh(u.last_name)}')">
                        <div id="wm-vtrack-${u.id}" class="w-12 h-6 rounded-full border-2 transition-all duration-200 ${vTrackCls}"></div>
                        <div id="wm-vthumb-${u.id}" class="absolute top-0.5 ${vThumbPos} w-5 h-5 rounded-full bg-white shadow transition-all duration-200"></div>
                    </div>
                </label>
            </td>
            <td class="px-5 py-3 text-center">
                <label class="inline-flex items-center gap-2 cursor-pointer ${isAdmin?'opacity-70 cursor-not-allowed':''}">
                    <span class="text-m font-bold ${hasEdit?'text-purple-700':'text-gray-400'}" id="wm-elabel-${u.id}">${isAdmin?'Always On':(hasEdit?'Granted':'No Access')}</span>
                    <div class="relative">
                        <input type="checkbox" id="wm-ecb-${u.id}" class="sr-only" ${eChecked} ${eDis} onchange="toggleWmPerm(${u.id},'edit',this.checked,'${eh(u.first_name)} ${eh(u.last_name)}')">
                        <div id="wm-etrack-${u.id}" class="w-12 h-6 rounded-full border-2 transition-all duration-200 ${eTrackCls}"></div>
                        <div id="wm-ethumb-${u.id}" class="absolute top-0.5 ${eThumbPos} w-5 h-5 rounded-full bg-white shadow transition-all duration-200"></div>
                    </div>
                </label>
            </td>
        </tr>`;
    }).join('');
    updateWmCounts();
}
function updateWmCounts() {
    const viewCount=allWmPermUsers.filter(u=>u.role==='IT Admin'||parseInt(u.can_view_webmail)).length;
    const editCount=allWmPermUsers.filter(u=>u.role==='IT Admin'||parseInt(u.can_edit_webmail)).length;
    const ve=document.getElementById('wmViewCount'); if(ve) ve.textContent=viewCount;
    const ee=document.getElementById('wmEditCount'); if(ee) ee.textContent=editCount;
}
async function toggleWmPerm(userId, permType, newValue, userName) {
    const isView=permType==='view';
    const track=document.getElementById(`wm-${isView?'v':'e'}track-${userId}`);
    const thumb=document.getElementById(`wm-${isView?'v':'e'}thumb-${userId}`);
    const label=document.getElementById(`wm-${isView?'v':'e'}label-${userId}`);

    // Optimistic UI
    const on=newValue;
    if(isView){
        track.className=`w-12 h-6 rounded-full border-2 transition-all duration-200 ${on?'bg-blue-500 border-blue-500':'bg-gray-300 border-gray-300'}`;
        thumb.className=`absolute top-0.5 ${on?'left-6':'left-0.5'} w-5 h-5 rounded-full bg-white shadow transition-all duration-200`;
        label.className=`text-m font-bold ${on?'text-blue-600':'text-gray-400'}`;
        label.textContent=on?'Granted':'No Access';
        // If revoking view, also update edit UI
        if(!on){
            const et=document.getElementById(`wm-etrack-${userId}`);const eth=document.getElementById(`wm-ethumb-${userId}`);const el=document.getElementById(`wm-elabel-${userId}`);
            if(et){et.className='w-12 h-6 rounded-full border-2 transition-all duration-200 bg-gray-300 border-gray-300';eth.className='absolute top-0.5 left-0.5 w-5 h-5 rounded-full bg-white shadow transition-all duration-200';el.className='text-m font-bold text-gray-400';el.textContent='No Access';}
            const ecb=document.getElementById(`wm-ecb-${userId}`);if(ecb)ecb.checked=false;
        }
    } else {
        track.className=`w-12 h-6 rounded-full border-2 transition-all duration-200 ${on?'bg-purple-600 border-purple-600':'bg-gray-300 border-gray-300'}`;
        thumb.className=`absolute top-0.5 ${on?'left-6':'left-0.5'} w-5 h-5 rounded-full bg-white shadow transition-all duration-200`;
        label.className=`text-m font-bold ${on?'text-purple-700':'text-gray-400'}`;
        label.textContent=on?'Granted':'No Access';
        // If granting edit, also update view UI
        if(on){
            const vt=document.getElementById(`wm-vtrack-${userId}`);const vth=document.getElementById(`wm-vthumb-${userId}`);const vl=document.getElementById(`wm-vlabel-${userId}`);
            if(vt){vt.className='w-12 h-6 rounded-full border-2 transition-all duration-200 bg-blue-500 border-blue-500';vth.className='absolute top-0.5 left-6 w-5 h-5 rounded-full bg-white shadow transition-all duration-200';vl.className='text-m font-bold text-blue-600';vl.textContent='Granted';}
            const vcb=document.getElementById(`wm-vcb-${userId}`);if(vcb)vcb.checked=true;
        }
    }

    try {
        const fd=new FormData();
        fd.append('toggle_wm_permission','1');
        fd.append('user_id',userId);
        fd.append('perm_type',permType);
        fd.append('new_value',newValue?'1':'0');
        const res=await fetch(window.location.pathname,{method:'POST',body:fd});
        const data=await res.json();
        if(data.success){
            const u=allWmPermUsers.find(x=>x.id==userId);
            if(u){
                if(permType==='view'&&!newValue){u.can_view_webmail=0;u.can_edit_webmail=0;}
                else if(permType==='edit'&&newValue){u.can_view_webmail=1;u.can_edit_webmail=1;}
                else{u[permType==='view'?'can_view_webmail':'can_edit_webmail']=newValue?1:0;}
            }
            updateWmCounts();
            const emoji=newValue?'✅':'🔒'; const typeLabel=isView?'View':'Edit';
            showNotif(`${emoji} Webmail ${typeLabel} ${newValue?'granted to':'revoked from'} ${userName}`);
        } else { showNotif('Error: '+(data.message||'Failed')); await loadWmPermUsers(); }
    } catch { showNotif('Failed to update permission.'); await loadWmPermUsers(); }
}

// ── ADD / EDIT MODAL ──────────────────────────────────────────
function openAddModal()  { document.getElementById('addModal').classList.remove('hidden'); document.body.style.overflow='hidden'; }
function closeAddModal() { document.getElementById('addModal').classList.add('hidden');    document.body.style.overflow='auto'; }
function openEditModal(acc) {
    document.getElementById('editId').value    = acc.id;
    document.getElementById('editName').value  = acc.full_name;
    document.getElementById('editEmail').value = acc.email;
    document.getElementById('editPw').value    = '';
    document.getElementById('editNotes').value = acc.notes||'';
    document.getElementById('editSubtitle').textContent = '— '+acc.full_name;
    const box=document.getElementById('curPwBox'); const val=document.getElementById('curPwVal');
    if(acc.password){val.textContent=acc.password;box.classList.remove('hidden');}else{box.classList.add('hidden');}
    document.getElementById('editModal').classList.remove('hidden');
    document.body.style.overflow='hidden';
}
function closeEditModal() { document.getElementById('editModal').classList.add('hidden'); document.body.style.overflow='auto'; }

// ── ARCHIVE CONFIRM ───────────────────────────────────────────
function openArchiveConfirm(id,name){
    document.getElementById('archiveAccName').textContent=name;
    document.getElementById('archiveConfirmBtn').href='admin_webmail.php?archive='+id;
    document.getElementById('archiveModal').classList.remove('hidden');
    document.body.style.overflow='hidden';
}
function closeArchiveModal(){document.getElementById('archiveModal').classList.add('hidden');document.body.style.overflow='auto';}

// ── ARCHIVED MODAL ────────────────────────────────────────────
async function openArchivedModal(){
    document.getElementById('archivedModal').classList.remove('hidden');
    document.body.style.overflow='hidden';
    await loadArchived();
}
function closeArchivedModal(){document.getElementById('archivedModal').classList.add('hidden');document.body.style.overflow='auto';}
async function loadArchived(){
    const colspan=CAN_EDIT_WM?6:5;
    const tbody=document.getElementById('archivedBody');
    tbody.innerHTML=`<tr><td colspan="${colspan}" class="px-6 py-10 text-center text-m text-gray-400"><i class="fas fa-spinner fa-spin text-lg block mb-2"></i>Loading…</td></tr>`;
    try{const r=await fetch('admin_webmail.php?get_archived=1');allArchived=await r.json();renderArchived(allArchived);}
    catch{tbody.innerHTML=`<tr><td colspan="${colspan}" class="px-6 py-10 text-center text-rose-500 font-bold">Failed to load</td></tr>`;}
}
function filterArchived(){
    const q=(document.getElementById('archivedSearch')?.value||'').toLowerCase();
    renderArchived(allArchived.filter(a=>a.full_name.toLowerCase().includes(q)||a.email.toLowerCase().includes(q)||(a.notes||'').toLowerCase().includes(q)));
}
function renderArchived(list){
    const tbody=document.getElementById('archivedBody');
    const colspan=CAN_EDIT_WM?6:5;
    if(!list.length){tbody.innerHTML=`<tr><td colspan="${colspan}" class="px-6 py-12 text-center bg-gray-50"><i class="fas fa-archive text-4xl text-gray-300 mb-3 block"></i><p class="text-m font-bold text-gray-500">No archived accounts</p></td></tr>`;return;}
    tbody.innerHTML=list.map((a,i)=>{
        const dt=a.updated_at?new Date(a.updated_at).toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'}):'—';
        const initial=(a.full_name||'?')[0].toUpperCase();
        const safePw=eh(a.plain_password||''); const safeEmail=eh(a.email||'');
        const webmailCell=`<button onclick="copyCell(this,'${safeEmail}')" class="group w-full flex items-center gap-2 text-left hover:bg-blue-100/60 rounded-xl px-3 py-2 transition-colors border-2 border-transparent hover:border-blue-200" title="Click to copy"><span class="text-m font-medium text-gray-700 truncate flex-1">${safeEmail}</span><i class="fas fa-copy text-blue-300 group-hover:text-blue-500 transition-colors flex-shrink-0"></i></button>`;
        const pwCell=a.plain_password
            ?`<div class="flex items-center gap-1.5"><button onclick="copyCell(this,'${safePw}')" class="group flex items-center gap-2 text-left hover:bg-amber-100/60 rounded-xl px-3 py-2 transition-colors border-2 border-transparent hover:border-amber-200 flex-1 min-w-0" title="Click to copy password"><code class="arch-pw-display font-mono text-m font-bold text-gray-700 tracking-widest select-none flex-1" data-pw="${safePw}" data-visible="0">••••••••</code><i class="fas fa-copy text-amber-300 group-hover:text-amber-500 transition-colors flex-shrink-0"></i></button><button type="button" onclick="toggleArchPwDisplay(this)" class="flex-shrink-0 w-8 h-8 flex items-center justify-center rounded-lg border-2 border-gray-200 bg-white text-gray-400 hover:text-gray-700 hover:bg-gray-50 transition-colors" title="Show / hide"><i class="fas fa-eye"></i></button></div>`
            :`<span class="px-2 py-1 bg-gray-100 rounded-lg font-mono text-m border border-gray-200 text-gray-400 italic">not found</span>`;
        const actionCell=CAN_EDIT_WM
            ?`<td class="px-5 py-3 text-right whitespace-nowrap"><button onclick="openRestoreModal(${a.id},'${eh(a.full_name)}')" class="px-3 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-m font-bold transition-colors mr-1.5 inline-flex items-center gap-1.5 border border-emerald-700 shadow-sm"><i class="fas fa-undo"></i>RESTORE</button><button onclick="openDeleteModal(${a.id},'${eh(a.full_name)}')" class="px-3 py-2 bg-red-600 hover:bg-red-700 text-white rounded-lg text-m font-bold transition-colors inline-flex items-center gap-1.5 border border-red-700 shadow-sm"><i class="fas fa-trash-alt"></i>DELETE</button></td>`:'';
        return `<tr class="border-b border-gray-200 hover:bg-amber-50/30 transition-colors">
            <td class="px-4 py-3 text-center"><span class="text-m font-bold text-gray-400">${i+1}</span></td>
            <td class="px-5 py-3"><div class="flex items-center gap-3"><div class="w-9 h-9 rounded-full bg-gradient-to-br from-gray-400 to-gray-500 flex items-center justify-center text-white font-bold text-m shadow-sm border-2 border-white flex-shrink-0">${eh(initial)}</div><span class="font-bold text-gray-700 text-m">${eh(a.full_name)}</span></div></td>
            <td class="px-3 py-2 bg-blue-50/40">${webmailCell}</td>
            <td class="px-3 py-2 bg-amber-50/40">${pwCell}</td>
            <td class="px-5 py-3 text-m text-gray-600 font-medium">${dt}</td>
            ${actionCell}
        </tr>`;
    }).join('');
}
function toggleArchPwDisplay(eyeBtn){
    const pw=eyeBtn.closest('div').querySelector('.arch-pw-display');const icon=eyeBtn.querySelector('i');if(!pw)return;
    const v=pw.dataset.visible==='1';
    if(v){pw.textContent='••••••••';pw.dataset.visible='0';icon.classList.replace('fa-eye-slash','fa-eye');}
    else{pw.textContent=pw.dataset.pw||'—';pw.dataset.visible='1';icon.classList.replace('fa-eye','fa-eye-slash');}
}

// ── RESTORE / DELETE MODALS ───────────────────────────────────
function openRestoreModal(id,name){document.getElementById('restoreAccName').textContent=name;document.getElementById('restoreBtn').href='admin_webmail.php?restore='+id;document.getElementById('restoreModal').classList.remove('hidden');}
function closeRestoreModal(){document.getElementById('restoreModal').classList.add('hidden');}
function openDeleteModal(id,name){document.getElementById('deleteAccName').textContent=name;document.getElementById('deleteBtn').href='admin_webmail.php?delete='+id;document.getElementById('deleteModal').classList.remove('hidden');}
function closeDeleteModal(){document.getElementById('deleteModal').classList.add('hidden');}

// ── SEARCH ────────────────────────────────────────────────────
let _st;
document.getElementById('searchInput')?.addEventListener('input',function(){
    clearTimeout(_st);_st=setTimeout(()=>{const u=new URL(window.location);u.searchParams.set('search',this.value);u.searchParams.set('page','1');window.location=u;},500);
});

// ── ESC ───────────────────────────────────────────────────────
document.addEventListener('keydown',e=>{
    if(e.key!=='Escape')return;
    closeAddModal();closeEditModal();closeArchiveModal();closeArchivedModal();closeRestoreModal();closeDeleteModal();
    if(IS_IT_ADMIN)closeWmPermModal();
});
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>