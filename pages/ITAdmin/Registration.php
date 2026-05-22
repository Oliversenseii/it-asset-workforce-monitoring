<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

$db = (new Database())->getConnection();
$current_user_id = $_SESSION['user_id'] ?? 0;

// ── Load current user + permission ────────────────────────────
$cu_stmt = $db->prepare("SELECT id, profile_image, first_name, last_name, email, role, can_edit_users FROM users WHERE id = ?");
$cu_stmt->execute([$current_user_id]);
$current_user = $cu_stmt->fetch(PDO::FETCH_ASSOC);

$user_name    = ($current_user['first_name'] ?? '') . ' ' . ($current_user['last_name'] ?? '');
$first_letter = strtoupper(substr($current_user['first_name'] ?? 'U', 0, 1));
$role         = $current_user['role'] ?? '';
$can_edit     = !empty($current_user['can_edit_users']);

$password_file = $root_path . '/config/user_passwords.json';

// ── Helper functions ──────────────────────────────────────────
function readPasswordsFromJson($file) {
    if (!file_exists($file)) return [];
    return json_decode(file_get_contents($file), true) ?? [];
}
function writePasswordsToJson($file, $data) {
    file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}
function addPasswordToJson($file, $userId, $email, $password, $firstName, $lastName) {
    $passwords = readPasswordsFromJson($file);
    $passwords[$userId] = [
        'user_id'    => $userId,   'email'      => $email,
        'password'   => $password, 'first_name' => $firstName,
        'last_name'  => $lastName, 'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s')
    ];
    writePasswordsToJson($file, $passwords);
}
function updatePasswordInJson($file, $userId, $email, $password, $firstName, $lastName) {
    $passwords = readPasswordsFromJson($file);
    if (isset($passwords[$userId])) {
        $passwords[$userId] = array_merge($passwords[$userId], [
            'password'   => $password,   'email'      => $email,
            'first_name' => $firstName,  'last_name'  => $lastName,
            'updated_at' => date('Y-m-d H:i:s')
        ]);
    } else {
        addPasswordToJson($file, $userId, $email, $password, $firstName, $lastName);
        return;
    }
    writePasswordsToJson($file, $passwords);
}
function deletePasswordFromJson($file, $userId) {
    $passwords = readPasswordsFromJson($file);
    unset($passwords[$userId]);
    writePasswordsToJson($file, $passwords);
}

// ── Generate unique employee number: YYYY + 3-digit sequence ──
function generateEmployeeNumber($db, $year = null) {
    $year = $year ?: date('Y');
    $year = (int)$year;
    do {
        $seq    = str_pad(mt_rand(1, 999), 3, '0', STR_PAD_LEFT);
        $number = $year . $seq;
        $chk    = $db->prepare("SELECT id FROM users WHERE employee_number = ?");
        $chk->execute([$number]);
    } while ($chk->rowCount() > 0);
    return $number;
}

// ── AJAX: Get resigned/archived users ─────────────────────────
if (isset($_GET['get_resigned'])) {
    header('Content-Type: application/json');
    $res_stmt = $db->query("SELECT id, employee_number, first_name, last_name, email, gmail, role, office, wave, updated_at as archived_at FROM users WHERE is_archived = 1 ORDER BY last_name ASC, first_name ASC");
    $rows = $res_stmt->fetchAll(PDO::FETCH_ASSOC);
    $pw_data = readPasswordsFromJson($password_file);
    foreach ($rows as &$row) {
        $row['plain_password'] = $pw_data[$row['id']]['password'] ?? '';
    }
    unset($row);
    echo json_encode($rows);
    exit();
}

// ── AJAX: Get all users list for permission manager ────────────
if (isset($_GET['get_users_for_perm']) && $role === 'IT Admin') {
    header('Content-Type: application/json');
    $perm_stmt = $db->query("SELECT id, first_name, last_name, role, office, can_edit_users FROM users WHERE is_archived = 0 AND role IN ('IT Admin', 'IT Support') ORDER BY last_name ASC, first_name ASC");
    echo json_encode($perm_stmt->fetchAll(PDO::FETCH_ASSOC));
    exit();
}

// ── AJAX: Toggle permission (IT Admin only) ────────────────────
if (isset($_POST['toggle_permission']) && $role === 'IT Admin') {
    header('Content-Type: application/json');
    $target_id  = (int)($_POST['user_id'] ?? 0);
    $new_value  = (int)($_POST['can_edit'] ?? 0);
    if ($target_id === $current_user_id) {
        echo json_encode(['success' => false, 'message' => 'Cannot change your own permission.']);
        exit();
    }
    $upd = $db->prepare("UPDATE users SET can_edit_users = ? WHERE id = ?");
    $upd->execute([$new_value ? 1 : 0, $target_id]);
    echo json_encode(['success' => true, 'message' => $new_value ? 'Access granted.' : 'Access revoked.']);
    exit();
}

// ── Permission helpers ────────────────────────────────────────
function requireEditAccess($can_edit) {
    if (!$can_edit) {
        $_SESSION['error'] = 'You do not have permission to perform this action.';
        header('Location: Registration.php');
        exit();
    }
}
function canActOnUser($db, $target_id, $current_role) {
    if ($current_role === 'IT Admin') return true;
    $chk = $db->prepare("SELECT role FROM users WHERE id = ?");
    $chk->execute([$target_id]);
    $target = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$target) return false;
    return $target['role'] !== 'IT Admin';
}
function denyItAdminAction() {
    $_SESSION['error'] = 'You cannot modify IT Admin accounts. Only IT Admins can do that.';
    header('Location: Registration.php');
    exit();
}

// ── HANDLE ARCHIVE ────────────────────────────────────────────
if (isset($_GET['archive'])) {
    requireEditAccess($can_edit);
    $id = (int)$_GET['archive'];
    if ($id != $current_user_id) {
        if (!canActOnUser($db, $id, $role)) denyItAdminAction();
        $db->prepare("UPDATE users SET is_archived = 1 WHERE id = ?")->execute([$id]);
        $_SESSION['success'] = 'User archived (resigned) successfully.';
    }
    header("Location: Registration.php");
    exit();
}

// ── HANDLE RESTORE ────────────────────────────────────────────
if (isset($_GET['restore'])) {
    requireEditAccess($can_edit);
    $id = (int)$_GET['restore'];
    if (!canActOnUser($db, $id, $role)) denyItAdminAction();
    $db->prepare("UPDATE users SET is_archived = 0 WHERE id = ?")->execute([$id]);
    $_SESSION['success'] = 'User restored successfully.';
    header("Location: Registration.php");
    exit();
}

// ── HANDLE PERMANENT DELETE ───────────────────────────────────
if (isset($_GET['delete_user'])) {
    requireEditAccess($can_edit);
    $id = (int)$_GET['delete_user'];
    if (!canActOnUser($db, $id, $role)) denyItAdminAction();
    $chk = $db->prepare("SELECT id FROM users WHERE id = ? AND is_archived = 1");
    $chk->execute([$id]);
    if ($chk->rowCount()) {
        $db->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
        deletePasswordFromJson($password_file, $id);
        $_SESSION['success'] = 'User permanently deleted.';
    }
    header("Location: Registration.php");
    exit();
}

// ── HANDLE ADD / EDIT ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['toggle_permission'])) {
    requireEditAccess($can_edit);

    $users_to_add = [];
    if (isset($_POST['users']) && is_array($_POST['users'])) {
        $users_to_add = $_POST['users'];
    } else {
        $users_to_add[] = [
            'first_name'      => trim($_POST['first_name'] ?? ''),
            'middle_name'     => trim($_POST['middle_name'] ?? ''),
            'last_name'       => trim($_POST['last_name'] ?? ''),
            'email'           => trim($_POST['email'] ?? ''),
            'gmail'           => trim($_POST['gmail'] ?? ''),
            'role'            => $_POST['role'] ?? '',
            'office'          => $_POST['office'] ?? 'Camerino',
            'wave'            => $_POST['wave'] ?? '',
            'password'        => $_POST['password'] ?? '',
            'employee_number' => trim($_POST['employee_number'] ?? ''),
            'emp_year'        => trim($_POST['emp_year'] ?? ''),
            'emp_seq'         => trim($_POST['emp_seq'] ?? ''),
            'id'              => $_POST['user_id'] ?? ''
        ];
    }

    $all_errors = []; $success_count = 0;

    foreach ($users_to_add as $index => $user_data) {
        $errors          = [];
        $first_name      = trim($user_data['first_name'] ?? '');
        $middle_name     = trim($user_data['middle_name'] ?? '');
        $last_name       = trim($user_data['last_name'] ?? '');
        $email           = trim($user_data['email'] ?? '');
        $gmail           = trim($user_data['gmail'] ?? '');
        $role_new        = $user_data['role'] ?? '';
        $office          = $user_data['office'] ?? '';
        $wave            = ($role_new === 'Virtual Assistant' && !empty($user_data['wave'])) ? (int)$user_data['wave'] : null;
        $user_id         = $user_data['id'] ?? '';
        $password        = $user_data['password'] ?? '';
        $employee_number = trim($user_data['employee_number'] ?? '');
        $emp_year        = trim($user_data['emp_year'] ?? '');
        $emp_seq         = trim($user_data['emp_seq'] ?? '');
        $n               = $index + 1;

        if (!empty($emp_year) && !empty($emp_seq)) {
            $employee_number = $emp_year . str_pad(ltrim($emp_seq, '0') ?: '0', 3, '0', STR_PAD_LEFT);
        } elseif (!empty($emp_year) && empty($emp_seq) && empty($employee_number)) {
            $employee_number = '__AUTO__' . $emp_year;
        }

        if ($role !== 'IT Admin' && $role_new === 'IT Admin') {
            $all_errors[] = "User $n: You don't have permission to create or assign IT Admin role.";
            continue;
        }
        if ($role !== 'IT Admin' && !empty($user_id) && !canActOnUser($db, $user_id, $role)) {
            $all_errors[] = "User $n: You cannot modify IT Admin accounts.";
            continue;
        }

        if (empty($first_name)) $errors[] = "User $n: First name is required";
        if (empty($last_name))  $errors[] = "User $n: Last name is required";
        if (empty($email))      $errors[] = "User $n: Email is required";
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = "User $n: Invalid email format";
        elseif (!str_ends_with($email, '@archerscontactsolutions.com')) $errors[] = "User $n: Email must be @archerscontactsolutions.com";
        if (!empty($gmail) && !filter_var($gmail, FILTER_VALIDATE_EMAIL)) $errors[] = "User $n: Invalid personal email format";
        if (empty($role_new))   $errors[] = "User $n: Role is required";
        if (empty($office))     $errors[] = "User $n: Office is required";
        if (empty($user_id) && empty($password)) $errors[] = "User $n: Password is required for new users";

        $emp_to_validate = (strpos($employee_number, '__AUTO__') === 0) ? '' : $employee_number;
        if (!empty($emp_to_validate) && !preg_match('/^\d{4}\d{3}$/', $emp_to_validate)) {
            $errors[] = "User $n: Employee number must be a 4-digit year + 3-digit sequence (e.g. 2026001)";
        }

        if (empty($errors)) {
            if (!empty($user_id)) {
                $check = $db->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
                $check->execute([$email, $user_id]);
            } else {
                $check = $db->prepare("SELECT id FROM users WHERE email = ?");
                $check->execute([$email]);
            }
            if ($check->rowCount() > 0) $errors[] = "User $n: Email already exists";

            $emp_to_validate = (strpos($employee_number, '__AUTO__') === 0) ? '' : $employee_number;
            if (!empty($emp_to_validate)) {
                if (!empty($user_id)) {
                    $enChk = $db->prepare("SELECT id FROM users WHERE employee_number = ? AND id != ?");
                    $enChk->execute([$employee_number, $user_id]);
                } else {
                    $enChk = $db->prepare("SELECT id FROM users WHERE employee_number = ?");
                    $enChk->execute([$employee_number]);
                }
                if ($enChk->rowCount() > 0) $errors[] = "User $n: Employee number already in use";
            }
        }

        if (!empty($errors)) { $all_errors = array_merge($all_errors, $errors); continue; }

        if (strpos($employee_number, '__AUTO__') === 0) {
            $auto_year       = substr($employee_number, 8);
            $employee_number = generateEmployeeNumber($db, $auto_year);
        } elseif (empty($employee_number) && empty($user_id)) {
            $employee_number = generateEmployeeNumber($db, date('Y'));
        }

        if (!empty($user_id)) {
            if (!empty($password)) {
                $hp = password_hash($password, PASSWORD_BCRYPT);
                $db->prepare("UPDATE users SET first_name=?,middle_name=?,last_name=?,email=?,gmail=?,password=?,role=?,office=?,wave=?,employee_number=? WHERE id=?")
                   ->execute([$first_name,$middle_name,$last_name,$email,$gmail,$hp,$role_new,$office,$wave,$employee_number ?: null,$user_id]);
                updatePasswordInJson($password_file, $user_id, $email, $password, $first_name, $last_name);
            } else {
                $db->prepare("UPDATE users SET first_name=?,middle_name=?,last_name=?,email=?,gmail=?,role=?,office=?,wave=?,employee_number=? WHERE id=?")
                   ->execute([$first_name,$middle_name,$last_name,$email,$gmail,$role_new,$office,$wave,$employee_number ?: null,$user_id]);
                $pw = readPasswordsFromJson($password_file);
                if (isset($pw[$user_id])) {
                    $pw[$user_id] = array_merge($pw[$user_id], [
                        'email'      => $email, 'first_name' => $first_name,
                        'last_name'  => $last_name, 'updated_at' => date('Y-m-d H:i:s')
                    ]);
                    writePasswordsToJson($password_file, $pw);
                }
            }
            $success_count++;
        } else {
            $hp = password_hash($password, PASSWORD_BCRYPT);
            $db->prepare("INSERT INTO users (first_name,middle_name,last_name,email,gmail,password,role,office,wave,employee_number) VALUES (?,?,?,?,?,?,?,?,?,?)")
               ->execute([$first_name,$middle_name,$last_name,$email,$gmail,$hp,$role_new,$office,$wave,$employee_number]);
            $new_id = $db->lastInsertId();
            addPasswordToJson($password_file, $new_id, $email, $password, $first_name, $last_name);
            $success_count++;
        }
    }

    if ($success_count > 0) {
        $_SESSION['success'] = isset($_POST['user_id']) && !empty($_POST['user_id'])
            ? 'User updated successfully.'
            : ($success_count > 1 ? "$success_count users created successfully." : 'User created successfully.');
    }
    if (!empty($all_errors)) {
        $errors = $all_errors;
    } else {
        header("Location: Registration.php");
        exit();
    }
}

// ── FILTERS ───────────────────────────────────────────────────
$filter        = $_GET['filter'] ?? 'all';
$search        = $_GET['search'] ?? '';
$office_filter = $_GET['office'] ?? '';
$wave_filter   = $_GET['wave'] ?? '';
$page          = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit         = 10;
$offset        = ($page - 1) * $limit;

$where_clause = "WHERE is_archived = 0";
$params = [];

if ($filter == 'it_admin')        $where_clause .= " AND role = 'IT Admin'";
elseif ($filter == 'it_support')  $where_clause .= " AND role = 'IT Support'";
elseif ($filter == 'team_leader') $where_clause .= " AND role = 'Team Leader'";
elseif ($filter == 'va')          $where_clause .= " AND role = 'Virtual Assistant'";
elseif ($filter == 'hr')          $where_clause .= " AND role = 'Human Resources'";
elseif ($filter == 'payroll')     $where_clause .= " AND role = 'Payroll'";

if (!empty($office_filter)) { $where_clause .= " AND office = ?"; $params[] = $office_filter; }
if (!empty($wave_filter) && $filter === 'va') { $where_clause .= " AND wave = ?"; $params[] = (int)$wave_filter; }

if (!empty($search)) {
    $where_clause .= " AND (first_name LIKE ? OR last_name LIKE ? OR middle_name LIKE ? OR email LIKE ? OR role LIKE ? OR office LIKE ? OR employee_number LIKE ?)";
    $sp = "%$search%"; array_push($params, $sp, $sp, $sp, $sp, $sp, $sp, $sp);
}

$count_stmt = $db->prepare("SELECT COUNT(*) as total FROM users $where_clause");
$count_stmt->execute($params);
$total_users = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
$total_pages = ceil($total_users / $limit);

$stmt = $db->prepare("SELECT * FROM users $where_clause ORDER BY last_name ASC, first_name ASC LIMIT ? OFFSET ?");
$pi = 1;
foreach ($params as $p) $stmt->bindValue($pi++, $p, PDO::PARAM_STR);
$stmt->bindValue($pi++, $limit, PDO::PARAM_INT);
$stmt->bindValue($pi,   $offset, PDO::PARAM_INT);
$stmt->execute();
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

$all_plain_passwords = readPasswordsFromJson($password_file);
$archived_count      = $db->query("SELECT COUNT(*) FROM users WHERE is_archived = 1")->fetchColumn();

$waves_result    = $db->query("SELECT DISTINCT wave FROM users WHERE role = 'Virtual Assistant' AND is_archived = 0 AND wave IS NOT NULL ORDER BY wave ASC");
$available_waves = $waves_result->fetchAll(PDO::FETCH_COLUMN);

$edit_user = null;
if (isset($_GET['edit']) && $can_edit) {
    $es = $db->prepare("SELECT * FROM users WHERE id = ?");
    $es->execute([$_GET['edit']]);
    $edit_user = $es->fetch(PDO::FETCH_ASSOC);
}

$success = $_SESSION['success'] ?? ''; unset($_SESSION['success']);
$error_msg = $_SESSION['error'] ?? '';   unset($_SESSION['error']);

require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebar.php';
?>

<div class="lg:ml-72 min-h-screen bg-gray-50 p-3 sm:p-6 md:p-8 lg:p-10">

    <!-- ══════════ HEADER ══════════ -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-6 md:mb-8 pb-4 md:pb-6 border-b-2 border-gray-200">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">User Management</h1>
            <p class="text-base text-gray-600 mt-1 font-medium"><?php echo $total_users; ?> active registered users
                <?php if (!$can_edit): ?>
                <span class="ml-2 px-2 py-0.5 bg-gray-100 text-gray-500 rounded-full text-sm font-bold border border-gray-200">View Only</span>
                <?php endif; ?>
            </p>
        </div>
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
                    <span class="font-bold text-gray-900 text-base truncate"><?php echo htmlspecialchars($user_name); ?></span>
                    <span class="px-2 sm:px-3 py-1 bg-emerald-50 text-emerald-700 rounded-full text-sm font-bold border-2 border-emerald-200 whitespace-nowrap"><?php echo htmlspecialchars($role); ?></span>
                </div>
                <span class="text-sm text-gray-500 mt-0.5 truncate"><?php echo htmlspecialchars($_SESSION['user_email'] ?? ''); ?></span>
            </div>
            <a href="settings.php" class="ml-auto sm:ml-2 p-2 text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-lg transition-colors flex-shrink-0">
                <i class="fas fa-cog text-xl"></i>
            </a>
        </div>
    </div>

    <!-- ══════════ ALERTS ══════════ -->
    <?php if (!empty($errors)): ?>
    <div class="mb-6 p-4 bg-red-50 border-2 border-red-300 text-red-800 rounded-xl text-sm font-semibold flex items-start gap-3">
        <i class="fas fa-exclamation-circle text-red-500 text-lg mt-0.5"></i>
        <ul class="list-disc list-inside space-y-1"><?php foreach ($errors as $e) echo "<li>" . htmlspecialchars($e) . "</li>"; ?></ul>
    </div>
    <?php endif; ?>
    <?php if (!empty($error_msg)): ?>
    <div class="mb-6 p-4 bg-red-50 border-2 border-red-300 text-red-800 rounded-xl text-sm font-semibold flex items-center gap-3">
        <i class="fas fa-lock text-red-500 text-lg"></i><?php echo htmlspecialchars($error_msg); ?>
    </div>
    <?php endif; ?>
    <?php if ($success): ?>
    <div class="mb-6 p-4 bg-emerald-50 border-2 border-emerald-300 text-emerald-800 rounded-xl text-sm font-semibold flex items-center gap-3">
        <i class="fas fa-check-circle text-emerald-500 text-lg"></i><?php echo htmlspecialchars($success); ?>
    </div>
    <?php endif; ?>

    <?php if (!$can_edit): ?>
    <div class="mb-6 p-4 bg-amber-50 border-2 border-amber-300 text-amber-800 rounded-xl text-sm font-semibold flex items-center gap-3">
        <i class="fas fa-info-circle text-amber-500 text-lg"></i>
        You have <strong>view-only</strong> access. Contact an IT Admin to request edit permissions.
    </div>
    <?php endif; ?>

    <!-- ══════════ OFFICE TABS ══════════ -->
    <div class="flex items-center border-b-2 border-gray-200 mb-5 md:mb-6 gap-0 overflow-x-auto">
        <?php
        $offices = ['' => 'All Offices', 'Camerino' => 'Camerino', 'Guevarra' => 'Guevarra'];
        foreach ($offices as $val => $label):
            $is_active = $office_filter === $val;
        ?>
        <a href="?office=<?php echo $val; ?>&filter=<?php echo $filter; ?>&search=<?php echo urlencode($search); ?>"
           class="px-3 sm:px-6 py-3 text-base font-bold transition-all relative whitespace-nowrap flex-shrink-0
                  <?php echo $is_active ? 'text-[#1e7b4b] border-b-[3px] border-[#1e7b4b] -mb-[2px]' : 'text-gray-500 hover:text-gray-800 border-b-[3px] border-transparent -mb-[2px]'; ?>">
            <?php echo $label; ?>
        </a>
        <?php endforeach; ?>
        <div class="ml-auto pb-2 flex items-center gap-2 flex-shrink-0 pl-2">
            <?php if ($role === 'IT Admin'): ?>
            <button onclick="openPermissionModal()"
                    class="px-2 sm:px-4 py-2 rounded-lg text-sm font-bold border-2 border-purple-400 text-purple-700 hover:bg-purple-50 flex items-center gap-1 sm:gap-2 transition-colors whitespace-nowrap">
                <i class="fas fa-user-shield"></i>
                <span class="hidden sm:inline">Permissions</span>
            </button>
            <?php endif; ?>
            <button onclick="openResignedModal()"
                    class="px-2 sm:px-4 py-2 rounded-lg text-sm font-bold border-2 border-amber-400 text-amber-700 hover:bg-amber-50 flex items-center gap-1 sm:gap-2 transition-colors whitespace-nowrap">
                <i class="fas fa-user-slash"></i>
                <span class="hidden sm:inline">Resigned</span>
                <?php if ($archived_count > 0): ?>
                <span class="inline-flex items-center justify-center w-5 h-5 bg-amber-500 text-white rounded-full text-xs font-bold"><?php echo $archived_count; ?></span>
                <?php endif; ?>
            </button>
        </div>
    </div>

    <!-- ══════════ SEARCH + FILTER + ADD ══════════ -->
    <div class="flex flex-col sm:flex-row sm:flex-wrap items-stretch sm:items-end gap-3 mb-6">
        <div class="w-full sm:w-72">
            <label class="block text-sm font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Search</label>
            <div class="relative">
                <i class="fas fa-search absolute left-4 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                <input type="text" id="searchInput" placeholder="Search users or employee #..."
                       value="<?php echo htmlspecialchars($search); ?>"
                       class="w-full pl-11 pr-4 py-3 bg-white border-2 border-gray-300 rounded-xl text-sm font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all hover:border-gray-400">
            </div>
        </div>
        <div class="w-full sm:w-52">
            <label class="block text-sm font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Filter by Role</label>
            <div class="relative">
                <select id="filterDropdown" onchange="onRoleFilterChange(this.value)"
                        class="w-full px-4 py-3 pr-10 bg-white border-2 border-gray-300 rounded-xl text-sm font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                    <option value="all"         <?php echo $filter=='all'         ? 'selected' : ''; ?>>All Roles</option>
                    <option value="it_admin"    <?php echo $filter=='it_admin'    ? 'selected' : ''; ?>>IT Admin</option>
                    <option value="it_support"  <?php echo $filter=='it_support'  ? 'selected' : ''; ?>>IT Support</option>
                    <option value="team_leader" <?php echo $filter=='team_leader' ? 'selected' : ''; ?>>Team Leader</option>
                    <option value="va"          <?php echo $filter=='va'          ? 'selected' : ''; ?>>Virtual Assistant</option>
                    <option value="hr"          <?php echo $filter=='hr'          ? 'selected' : ''; ?>>Human Resources</option>
                    <option value="payroll"     <?php echo $filter=='payroll'     ? 'selected' : ''; ?>>Payroll</option>
                </select>
                <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 pointer-events-none"></i>
            </div>
        </div>
        <div class="w-full sm:w-44 <?php echo $filter === 'va' ? '' : 'hidden'; ?>" id="waveFilterWrap">
            <label class="block text-sm font-bold text-emerald-700 mb-1.5 uppercase tracking-wider flex items-center gap-1.5">
                <i class="fas fa-wave-square text-emerald-600"></i> Wave
            </label>
            <div class="relative">
                <select id="waveFilterDropdown" onchange="onWaveFilterChange(this.value)"
                        class="w-full px-4 py-3 pr-10 bg-emerald-50 border-2 border-emerald-300 rounded-xl text-sm font-bold focus:border-emerald-500 focus:ring-4 focus:ring-emerald-400/10 transition-all cursor-pointer appearance-none hover:border-emerald-400 text-emerald-800">
                    <option value="">All Waves</option>
                    <?php for ($w = 1; $w <= 25; $w++): ?>
                    <option value="<?php echo $w; ?>" <?php echo $wave_filter == $w ? 'selected' : ''; ?>>Wave <?php echo $w; ?></option>
                    <?php endfor; ?>
                </select>
                <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-emerald-500 pointer-events-none"></i>
            </div>
        </div>
        <?php if ($can_edit): ?>
        <div class="sm:ml-auto">
            <button onclick="openAddModal()"
                    class="w-full sm:w-auto px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-sm font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg inline-flex items-center justify-center gap-2 border-2 border-[#165c38]">
                <i class="fas fa-plus"></i> Add New User
            </button>
        </div>
        <?php endif; ?>
    </div>

    <!-- ══════════ TABLE ══════════ -->
    <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-lg">
        <div class="overflow-x-auto">
            <table class="w-full border-collapse" style="min-width:900px;">
                <thead>
                    <tr>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="width:44px;">#</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-4 py-3 border border-blue-900 text-left" style="min-width:200px;">Full Name</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-4 py-3 border border-blue-900 text-left" style="min-width:100px;">Emp. #</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-4 py-3 border border-blue-900 text-left" style="min-width:160px;">
                            Webmail <span class="text-blue-300 text-sm font-semibold normal-case">(click to copy)</span>
                        </th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-4 py-3 border border-blue-900 text-left" style="min-width:140px;">
                            Gmail <span class="text-blue-300 text-sm font-semibold normal-case">(click to copy)</span>
                        </th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-4 py-3 border border-blue-900 text-left" style="min-width:140px;">Password</th>
                        <?php if ($filter === 'va'): ?>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-4 py-3 border border-blue-900 text-left hidden md:table-cell" style="min-width:80px;">Wave</th>
                        <?php endif; ?>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-4 py-3 border border-blue-900 text-left hidden lg:table-cell" style="min-width:100px;">Office</th>
                        <th class="bg-[#0f172a] text-white font-black text-base uppercase tracking-wide px-4 py-3 border border-gray-800 text-center" style="min-width:80px;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($users)): ?>
                    <tr>
                        <td colspan="<?php echo ($filter === 'va' ? 9 : 8); ?>"
                            class="px-6 py-16 text-center border border-blue-100 bg-blue-50">
                            <i class="fas fa-users text-5xl text-gray-300 mb-4 block"></i>
                            <p class="text-lg font-bold text-gray-700">No users found</p>
                            <p class="text-sm text-gray-500 mt-1">Try adjusting your search or filter</p>
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php
                    $counter = $offset + 1;
                    $row_idx = 0;

                    $wave_colors = [
                        1=>'bg-blue-100 text-blue-800 border-blue-300',    2=>'bg-purple-100 text-purple-800 border-purple-300',
                        3=>'bg-rose-100 text-rose-800 border-rose-300',    4=>'bg-amber-100 text-amber-800 border-amber-300',
                        5=>'bg-teal-100 text-teal-800 border-teal-300',    6=>'bg-indigo-100 text-indigo-800 border-indigo-300',
                        7=>'bg-orange-100 text-orange-800 border-orange-300',8=>'bg-pink-100 text-pink-800 border-pink-300',
                        9=>'bg-cyan-100 text-cyan-800 border-cyan-300',   10=>'bg-lime-100 text-lime-800 border-lime-300',
                        11=>'bg-sky-100 text-sky-800 border-sky-300',     12=>'bg-violet-100 text-violet-800 border-violet-300',
                        13=>'bg-fuchsia-100 text-fuchsia-800 border-fuchsia-300',14=>'bg-emerald-100 text-emerald-800 border-emerald-300',
                        15=>'bg-yellow-100 text-yellow-800 border-yellow-300',16=>'bg-red-100 text-red-800 border-red-300',
                        17=>'bg-green-100 text-green-800 border-green-300',18=>'bg-blue-200 text-blue-900 border-blue-400',
                        19=>'bg-purple-200 text-purple-900 border-purple-400',20=>'bg-rose-200 text-rose-900 border-rose-400',
                        21=>'bg-amber-200 text-amber-900 border-amber-400',22=>'bg-teal-200 text-teal-900 border-teal-400',
                        23=>'bg-indigo-200 text-indigo-900 border-indigo-400',24=>'bg-orange-200 text-orange-900 border-orange-400',
                        25=>'bg-pink-200 text-pink-900 border-pink-400',
                    ];
                    $rc_map = [
                        'IT Admin'          => 'bg-purple-100 text-purple-800 border-purple-300',
                        'IT Support'        => 'bg-blue-100 text-blue-800 border-blue-300',
                        'Team Leader'       => 'bg-amber-100 text-amber-800 border-amber-300',
                        'Virtual Assistant' => 'bg-emerald-100 text-emerald-800 border-emerald-300',
                        'Human Resources'   => 'bg-pink-100 text-pink-800 border-pink-300',
                        'Payroll'           => 'bg-cyan-100 text-cyan-800 border-cyan-300',
                    ];
                    $oc_map = [
                        'Camerino' => 'bg-indigo-100 text-indigo-800 border-indigo-300',
                        'Guevarra' => 'bg-rose-100 text-rose-800 border-rose-300'
                    ];

                    foreach ($users as $user):
                        $plain_pw   = $all_plain_passwords[$user['id']]['password'] ?? '';
                        $safe_email = htmlspecialchars($user['email'], ENT_QUOTES);
                        $safe_gmail = htmlspecialchars($user['gmail'] ?? '', ENT_QUOTES);
                        $safe_pw    = htmlspecialchars($plain_pw, ENT_QUOTES);
                        $rc  = $rc_map[$user['role']] ?? 'bg-gray-100 text-gray-800 border-gray-300';
                        $oc  = $oc_map[$user['office']] ?? 'bg-gray-100 text-gray-800 border-gray-300';
                        $wc  = $wave_colors[$user['wave'] ?? 0] ?? 'bg-gray-100 text-gray-800 border-gray-300';
                        $email_username = strpos($user['email'], '@') !== false ? explode('@', $user['email'])[0] : $user['email'];
                        $gmail_username = (!empty($user['gmail']) && strpos($user['gmail'], '@') !== false) ? explode('@', $user['gmail'])[0] : ($user['gmail'] ?? '');
                        $emp_num = htmlspecialchars($user['employee_number'] ?? '', ENT_QUOTES);
                        $row_bg  = ($row_idx % 2 === 0) ? '#eff6ff' : '#dbeafe';
                        if ($user['id'] == $current_user_id) $row_bg = '#fefce8';
                        $row_idx++;
                        $row_is_it_admin     = ($user['role'] === 'IT Admin');
                        $current_is_it_admin = ($role === 'IT Admin');
                        $can_act_on_row      = $can_edit && ($current_is_it_admin || !$row_is_it_admin);
                        $is_current          = ($user['id'] == $current_user_id);
                    ?>
                    <tr style="background:<?php echo $row_bg; ?>;" class="hover-row transition-colors">

                        <!-- # -->
                        <td class="border border-blue-200 px-3 py-3 text-center">
                            <span class="font-bold text-gray-600 text-base"><?php echo $counter++; ?></span>
                        </td>

                        <!-- FULL NAME + ROLE -->
                        <td class="border border-blue-200 px-4 py-3">
                            <div class="flex items-center gap-3">
                                <?php $uimg = !empty($user['profile_image']) && file_exists($root_path.'/'.$user['profile_image']) ? '../../'.$user['profile_image'] : null; ?>
                                <?php if ($uimg): ?>
                                <div class="w-9 h-9 rounded-full border-2 border-blue-200 shadow-sm overflow-hidden flex-shrink-0">
                                    <img src="<?php echo $uimg; ?>" alt="Profile" class="w-full h-full object-cover">
                                </div>
                                <?php else: ?>
                                <div class="w-9 h-9 rounded-full bg-gradient-to-br from-[#1e3a5f] to-[#2a4a7f] flex items-center justify-center text-white font-bold text-base shadow-sm border-2 border-blue-200 flex-shrink-0">
                                    <?php echo strtoupper(substr($user['first_name'],0,1)); ?>
                                </div>
                                <?php endif; ?>
                                <div class="min-w-0">
                                    <div class="font-black text-gray-900 text-base uppercase leading-snug">
                                        <?php
                                        echo htmlspecialchars(strtoupper($user['last_name']).', '.$user['first_name']);
                                        if (!empty($user['middle_name'])) echo ' '.strtoupper(substr($user['middle_name'],0,1)).'.';
                                        ?>
                                    </div>
                                    <div class="mt-1 flex items-center gap-1.5 flex-wrap">
                                        <span class="inline-flex items-center px-2 py-0.5 <?php echo $rc; ?> rounded-full text-xs font-bold border">
                                            <?php echo htmlspecialchars($user['role']); ?>
                                        </span>
                                        <?php if ($user['role'] === 'Virtual Assistant' && !empty($user['wave']) && $filter !== 'va'): ?>
                                        <span class="inline-flex items-center px-2 py-0.5 <?php echo $wc; ?> rounded-full text-xs font-bold border">
                                            <i class="fas fa-wave-square mr-1 text-xs"></i>W<?php echo $user['wave']; ?>
                                        </span>
                                        <?php endif; ?>
                                        <?php if (!empty($user['can_edit_users']) && $user['role'] !== 'IT Admin'): ?>
                                        <span class="inline-flex items-center px-2 py-0.5 bg-purple-100 text-purple-700 rounded-full text-xs font-bold border border-purple-300">
                                            <i class="fas fa-pen text-xs mr-1"></i>Edit Access
                                        </span>
                                        <?php endif; ?>
                                        <?php if ($is_current): ?>
                                        <span class="inline-flex items-center px-2 py-0.5 bg-amber-100 text-amber-800 rounded-full text-xs font-bold border border-amber-200">You</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </td>

                        <!-- EMPLOYEE NUMBER -->
                        <td class="border border-blue-200 px-3 py-3">
                            <?php if (!empty($emp_num)): ?>
                            <button onclick="copyCell(this, '<?php echo $emp_num; ?>')"
                                    class="copy-cell-btn group/btn w-full flex items-center gap-2 text-left hover:bg-blue-100 rounded-lg px-2 py-1.5 transition-colors border border-transparent hover:border-blue-300"
                                    title="Click to copy: <?php echo $emp_num; ?>">
                                <span class="font-mono text-base font-black text-gray-800 tracking-widest flex-1"><?php echo $emp_num; ?></span>
                                <i class="fas fa-copy text-gray-400 group-hover/btn:text-blue-600 transition-colors flex-shrink-0 text-xs"></i>
                            </button>
                            <?php else: ?>
                            <span class="text-sm text-gray-400 font-medium italic px-2 block">—</span>
                            <?php endif; ?>
                        </td>

                        <!-- WEBMAIL -->
                        <td class="border border-blue-200 px-3 py-3">
                            <button onclick="copyCell(this, '<?php echo $safe_email; ?>')"
                                    class="copy-cell-btn group/btn w-full flex items-center gap-2 text-left hover:bg-blue-100 rounded-lg px-2 py-1.5 transition-colors border border-transparent hover:border-blue-300"
                                    title="Copy: <?php echo $safe_email; ?>">
                                <span class="text-base font-bold text-gray-800 truncate flex-1"><?php echo htmlspecialchars($email_username); ?></span>
                                <i class="fas fa-copy text-gray-400 group-hover/btn:text-blue-600 transition-colors flex-shrink-0 text-xs"></i>
                            </button>
                        </td>

                        <!-- GMAIL -->
                        <td class="border border-blue-200 px-3 py-3">
                            <?php if (!empty($user['gmail'])): ?>
                            <button onclick="copyCell(this, '<?php echo $safe_gmail; ?>')"
                                    class="copy-cell-btn group/btn w-full flex items-center gap-2 text-left hover:bg-blue-100 rounded-lg px-2 py-1.5 transition-colors border border-transparent hover:border-blue-300"
                                    title="Copy: <?php echo $safe_gmail; ?>">
                                <span class="text-base font-bold text-gray-800 truncate flex-1"><?php echo htmlspecialchars($gmail_username); ?></span>
                                <i class="fas fa-copy text-gray-400 group-hover/btn:text-blue-600 transition-colors flex-shrink-0 text-xs"></i>
                            </button>
                            <?php else: ?>
                            <span class="text-sm text-gray-400 font-medium italic px-2 block">—</span>
                            <?php endif; ?>
                        </td>

                        <!-- PASSWORD -->
                        <td class="border border-blue-200 px-3 py-3">
                            <?php if ($user['role'] === 'IT Admin' && $role !== 'IT Admin'): ?>
                            <span class="inline-flex items-center gap-2 px-3 py-1.5 bg-gray-100 text-gray-600 border border-gray-300 rounded-lg text-sm font-bold">
                                <i class="fas fa-lock text-gray-400"></i> Restricted
                            </span>
                            <?php else: ?>
                            <div class="flex items-center gap-1.5">
                                <button onclick="copyCell(this, '<?php echo $safe_pw; ?>')"
                                        class="copy-cell-btn group/btn flex items-center gap-2 text-left hover:bg-blue-100 rounded-lg px-2 py-1.5 transition-colors border border-transparent hover:border-blue-300 flex-1 min-w-0"
                                        title="Click to copy password">
                                    <code class="pw-display font-mono text-base font-black text-gray-800 tracking-widest select-none flex-1"
                                          data-pw="<?php echo $safe_pw; ?>" data-visible="0">••••••••</code>
                                    <i class="fas fa-copy text-gray-400 group-hover/btn:text-blue-600 transition-colors flex-shrink-0 text-xs"></i>
                                </button>
                                <button onclick="togglePwDisplay(this)"
                                        class="flex-shrink-0 w-7 h-7 flex items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-400 hover:text-gray-700 hover:bg-gray-50 transition-colors"
                                        title="Show / hide password">
                                    <i class="fas fa-eye text-xs"></i>
                                </button>
                            </div>
                            <?php endif; ?>
                        </td>

                        <!-- WAVE (VA only) -->
                        <?php if ($filter === 'va'): ?>
                        <td class="border border-blue-200 px-4 py-3 hidden md:table-cell">
                            <?php if (!empty($user['wave'])): ?>
                            <span class="px-2 py-1 <?php echo $wc; ?> rounded-full text-xs font-bold border inline-flex items-center gap-1">
                                <i class="fas fa-wave-square text-xs"></i>W<?php echo $user['wave']; ?>
                            </span>
                            <?php else: ?>
                            <span class="text-sm text-gray-400 font-medium italic">—</span>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>

                        <!-- OFFICE -->
                        <td class="border border-blue-200 px-4 py-3 hidden lg:table-cell">
                            <span class="px-2 py-1 <?php echo $oc; ?> rounded-full text-xs font-bold border"><?php echo htmlspecialchars($user['office'] ?? 'Camerino'); ?></span>
                        </td>

                        <!-- ACTIONS -->
                        <td class="no-hover border border-gray-700 bg-[#0f172a] px-3 py-3 text-center whitespace-nowrap">
                            <?php if ($is_current): ?>
                            <span class="w-8 h-8 bg-gray-700 text-gray-400 rounded-lg text-xs font-bold inline-flex items-center justify-center border border-gray-600" title="Your Account">
                                <i class="fas fa-user text-gray-400 text-xs"></i>
                            </span>
                            <?php elseif ($can_act_on_row): ?>
                            <button onclick='openEditModal(<?php echo json_encode($user); ?>)'
                                    class="w-8 h-8 bg-amber-400 hover:bg-amber-500 text-gray-900 rounded-lg text-xs font-bold transition-colors mr-1 inline-flex items-center justify-center border border-amber-500 shadow-sm"
                                    title="Edit User">
                                <i class="fas fa-edit text-xs"></i>
                            </button>
                            <button onclick="openArchiveModal(<?php echo $user['id']; ?>, '<?php echo addslashes($user['first_name'].' '.$user['last_name']); ?>')"
                                    class="w-8 h-8 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-xs font-bold transition-colors inline-flex items-center justify-center border border-rose-700 shadow-sm"
                                    title="Archive User">
                                <i class="fas fa-user-slash text-xs"></i>
                            </button>
                            <?php elseif ($can_edit && $row_is_it_admin): ?>
                            <span class="w-8 h-8 bg-purple-900/40 text-purple-400 rounded-lg text-xs font-bold inline-flex items-center justify-center border border-purple-700/40 cursor-not-allowed"
                                  title="IT Admin accounts are protected">
                                <i class="fas fa-shield-alt text-purple-400 text-xs"></i>
                            </span>
                            <?php else: ?>
                            <span class="w-8 h-8 bg-gray-700 text-gray-500 rounded-lg text-xs font-bold inline-flex items-center justify-center border border-gray-600 cursor-not-allowed" title="No edit permission">
                                <i class="fas fa-lock text-gray-500 text-xs"></i>
                            </span>
                            <?php endif; ?>
                        </td>

                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- ══════════ PAGINATION ══════════ -->
    <div class="flex flex-col items-center justify-center gap-3 mt-6">
        <p class="text-sm font-semibold text-gray-600">Page <?php echo $page; ?> of <?php echo max(1,$total_pages); ?> (<?php echo $total_users; ?> users)</p>
        <?php if ($total_pages > 1): ?>
        <div class="flex items-center gap-2 flex-wrap justify-center">
            <?php if ($page > 1): ?>
            <a href="?page=<?php echo $page-1; ?>&office=<?php echo $office_filter; ?>&filter=<?php echo $filter; ?>&wave=<?php echo $wave_filter; ?>&search=<?php echo urlencode($search); ?>"
               class="px-4 py-2 border-2 border-gray-300 rounded-lg text-sm text-gray-700 hover:bg-gray-100 font-bold">Prev</a>
            <?php else: ?>
            <span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-sm text-gray-400 bg-gray-50 cursor-not-allowed font-bold">Prev</span>
            <?php endif; ?>
            <?php
            $start = max(1,$page-2); $end = min($total_pages,$page+2);
            if ($start>1) {
                echo '<a href="?page=1&office='.$office_filter.'&filter='.$filter.'&wave='.$wave_filter.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-sm text-gray-700 hover:bg-gray-100 font-bold">1</a>';
                if ($start>2) echo '<span class="text-gray-400 font-bold px-1">…</span>';
            }
            for ($i=$start;$i<=$end;$i++):
            ?>
            <a href="?page=<?php echo $i; ?>&office=<?php echo $office_filter; ?>&filter=<?php echo $filter; ?>&wave=<?php echo $wave_filter; ?>&search=<?php echo urlencode($search); ?>"
               class="px-4 py-2 rounded-lg text-sm font-bold transition-all border-2 <?php echo $i==$page ? 'bg-[#1e7b4b] text-white border-[#1e7b4b]' : 'border-gray-300 text-gray-700 hover:bg-gray-100'; ?>"><?php echo $i; ?></a>
            <?php endfor;
            if ($end<$total_pages) {
                if ($end<$total_pages-1) echo '<span class="text-gray-400 font-bold px-1">…</span>';
                echo '<a href="?page='.$total_pages.'&office='.$office_filter.'&filter='.$filter.'&wave='.$wave_filter.'&search='.urlencode($search).'" class="px-4 py-2 border-2 border-gray-300 rounded-lg text-sm text-gray-700 hover:bg-gray-100 font-bold">'.$total_pages.'</a>';
            }
            ?>
            <?php if ($page<$total_pages): ?>
            <a href="?page=<?php echo $page+1; ?>&office=<?php echo $office_filter; ?>&filter=<?php echo $filter; ?>&wave=<?php echo $wave_filter; ?>&search=<?php echo urlencode($search); ?>"
               class="px-4 py-2 border-2 border-gray-300 rounded-lg text-sm text-gray-700 hover:bg-gray-100 font-bold">Next</a>
            <?php else: ?>
            <span class="px-4 py-2 border-2 border-gray-200 rounded-lg text-sm text-gray-400 bg-gray-50 cursor-not-allowed font-bold">Next</span>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

</div><!-- end main wrapper -->


<!-- ══════════════════════════════════════════════════════════
     PERMISSION MANAGER MODAL (IT Admin only)
══════════════════════════════════════════════════════════ -->
<?php if ($role === 'IT Admin'): ?>
<div id="permissionModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 backdrop-blur-sm p-4">
    <div class="bg-white rounded-2xl w-full max-w-4xl max-h-[90vh] flex flex-col shadow-2xl border-2 border-purple-200">
        <div class="px-6 md:px-8 py-5 border-b-2 border-purple-200 bg-gradient-to-r from-purple-50 to-white flex-shrink-0">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-lg font-bold text-gray-900 flex items-center gap-3">
                        <i class="fas fa-user-shield text-purple-600"></i> User Edit Permissions
                    </h3>
                    <p class="text-sm text-gray-500 mt-0.5 font-medium">Grant or revoke edit access for individual users</p>
                </div>
                <button onclick="closePermissionModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors">
                    <i class="fas fa-times text-lg"></i>
                </button>
            </div>
        </div>
        <div class="px-6 md:px-8 pt-5 pb-3 flex-shrink-0">
            <div class="flex flex-col sm:flex-row gap-3">
                <div class="relative flex-1 max-w-sm">
                    <i class="fas fa-search absolute left-4 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                    <input type="text" id="permSearch" placeholder="Search users..."
                           oninput="filterPermUsers()"
                           class="w-full pl-11 pr-4 py-2.5 bg-white border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-purple-400 focus:ring-4 focus:ring-purple-400/10 transition-all">
                </div>
                <div class="relative w-full sm:w-44">
                    <select id="permRoleFilter" onchange="filterPermUsers()"
                            class="w-full px-4 py-2.5 pr-10 bg-white border-2 border-gray-200 rounded-xl text-sm font-bold appearance-none cursor-pointer focus:border-purple-400 focus:outline-none text-gray-700">
                        <option value="">All Roles</option>
                        <option value="IT Admin">IT Admin</option>
                        <option value="IT Support">IT Support</option>
                    </select>
                    <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none text-xs"></i>
                </div>
                <div class="flex items-center gap-2 px-4 py-2.5 bg-purple-50 rounded-xl border-2 border-purple-200 text-sm font-bold text-purple-700 whitespace-nowrap">
                    <i class="fas fa-shield-check"></i>
                    <span id="permGrantedCount">0</span> with access
                </div>
            </div>
        </div>
        <div class="flex-1 overflow-y-auto px-6 md:px-8 pb-6">
            <div class="bg-white border-2 border-blue-200 rounded-xl overflow-hidden">
                <table class="w-full border-collapse">
                    <thead>
                        <tr>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-5 py-3 border border-blue-900 text-left">User</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-5 py-3 border border-blue-900 text-left hidden sm:table-cell">Role</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-5 py-3 border border-blue-900 text-left hidden md:table-cell">Office</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-5 py-3 border border-blue-900 text-center">Edit Access</th>
                        </tr>
                    </thead>
                    <tbody id="permTableBody">
                        <tr>
                            <td colspan="4" class="px-6 py-10 text-center text-sm text-gray-400 bg-blue-50 border border-blue-200">
                                <i class="fas fa-spinner fa-spin text-lg block mb-2"></i>Loading...
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="px-6 md:px-8 py-4 border-t-2 border-gray-200 bg-purple-50 flex-shrink-0">
            <p class="text-sm text-purple-700 font-medium">
                <i class="fas fa-info-circle mr-1"></i>
                IT Admins always have edit access. Toggling their switch has no effect.
            </p>
        </div>
    </div>
</div>
<?php endif; ?>


<!-- ══════════════════════════════════════════════════════════
     RESIGNED / ARCHIVED USERS MODAL
══════════════════════════════════════════════════════════ -->
<div id="resignedModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 backdrop-blur-sm">
    <div class="bg-white w-full h-full flex flex-col shadow-2xl border-2 border-gray-200">
        <div class="px-4 md:px-8 py-4 md:py-5 border-b-2 border-amber-200 bg-gradient-to-r from-amber-50 to-white flex-shrink-0">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-lg font-bold text-gray-900 flex items-center gap-2 md:gap-3">
                        <i class="fas fa-user-slash text-amber-600"></i> Resigned / Archived Users
                    </h3>
                    <p class="text-sm text-gray-500 mt-0.5 font-medium hidden sm:block">Users who have been archived from the system</p>
                </div>
                <button onclick="closeResignedModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors">
                    <i class="fas fa-times text-lg"></i>
                </button>
            </div>
        </div>
        <div class="px-4 md:px-8 pt-4 md:pt-5 pb-0 flex-shrink-0">
            <div class="flex items-center border-b-2 border-gray-200 gap-0 mb-4 md:mb-5 overflow-x-auto">
                <?php
                $resigned_roles = [
                    'all'         => 'All Roles',
                    'it_admin'    => 'IT Admin',
                    'it_support'  => 'IT Support',
                    'team_leader' => 'Team Leader',
                    'va'          => 'Virtual Assistant',
                    'hr'          => 'Human Resources',
                    'payroll'     => 'Payroll',
                ];
                foreach ($resigned_roles as $rv => $rl):
                ?>
                <button data-resigned-role="<?php echo $rv; ?>" onclick="filterResigned('<?php echo $rv; ?>')"
                        class="resigned-role-tab px-3 md:px-5 py-2.5 text-sm font-bold transition-all relative whitespace-nowrap border-b-[3px] border-transparent -mb-[2px] text-gray-500 hover:text-gray-800">
                    <?php echo $rl; ?>
                </button>
                <?php endforeach; ?>
                <div class="ml-auto pb-1 relative flex-shrink-0">
                    <select id="resignedOfficeFilter" onchange="filterResigned(currentResignedRole)"
                            class="pl-3 pr-8 py-2 border-2 border-gray-200 rounded-lg text-sm font-bold appearance-none cursor-pointer focus:border-amber-400 focus:outline-none bg-white text-gray-700">
                        <option value="">All Offices</option>
                        <option value="Camerino">Camerino</option>
                        <option value="Guevarra">Guevarra</option>
                    </select>
                    <i class="fas fa-chevron-down absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none" style="font-size:10px"></i>
                </div>
            </div>
            <div class="relative mb-4 w-full md:max-w-sm">
                <i class="fas fa-search absolute left-4 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                <input type="text" id="resignedSearch" placeholder="Search resigned users..."
                       class="w-full pl-11 pr-4 py-2.5 bg-white border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all"
                       oninput="filterResigned(currentResignedRole)">
            </div>
        </div>
        <div class="flex-1 overflow-y-auto px-4 md:px-8 pb-6">
            <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden">
                <div class="overflow-x-auto">
                <table class="w-full border-collapse" style="min-width:1100px;">
                    <thead>
                        <tr>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="width:40px;">#</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-4 py-3 border border-blue-900 text-left">Full Name</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-4 py-3 border border-blue-900 text-left">Emp. #</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-4 py-3 border border-blue-900 text-left">Role</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-4 py-3 border border-blue-900 text-left">Office</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-4 py-3 border border-blue-900 text-left">Webmail <span class="text-blue-300 text-xs font-normal normal-case">(click)</span></th>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-4 py-3 border border-blue-900 text-left">Gmail <span class="text-blue-300 text-xs font-normal normal-case">(click)</span></th>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-4 py-3 border border-blue-900 text-left">Password</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-sm uppercase tracking-wide px-4 py-3 border border-blue-900 text-left">Archived On</th>
                            <?php if ($can_edit): ?>
                            <th class="bg-[#0f172a] text-white font-black text-sm uppercase tracking-wide px-4 py-3 border border-gray-800 text-center">Actions</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody id="resignedTableBody">
                        <tr><td colspan="<?php echo $can_edit ? 10 : 9; ?>" class="px-6 py-10 text-center text-sm text-gray-400 bg-blue-50 border border-blue-100">
                            <i class="fas fa-spinner fa-spin text-lg block mb-2"></i>Loading...
                        </td></tr>
                    </tbody>
                </table>
                </div>
            </div>
        </div>
        <?php if ($can_edit): ?>
        <div class="px-4 md:px-8 py-4 border-t-2 border-gray-200 bg-gray-50 flex-shrink-0">
            <p class="text-sm text-gray-500 font-medium">Restore a user to reactivate their account. Permanent delete cannot be undone.</p>
        </div>
        <?php endif; ?>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     RESTORE / DELETE / ARCHIVE CONFIRM MODALS
══════════════════════════════════════════════════════════ -->
<div id="restoreModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-[60] p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-emerald-200 bg-gradient-to-r from-emerald-50 to-white">
            <h3 class="text-lg font-bold text-gray-900">Restore User</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-emerald-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-emerald-200"><i class="fas fa-undo text-xl text-emerald-600"></i></div>
            <p class="text-lg font-bold text-gray-900 mb-2">Restore this user?</p>
            <p class="text-lg font-extrabold text-emerald-700 mb-3 bg-emerald-50 p-3 rounded-xl border-2 border-emerald-200" id="restore_user_name"></p>
            <p class="text-sm text-gray-600 bg-blue-50 p-3 rounded-xl border-2 border-blue-200 font-medium"><i class="fas fa-info-circle text-blue-500 mr-2"></i>The user will be able to log in again immediately.</p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white">
            <button onclick="closeRestoreModal()" class="px-6 py-3 text-sm font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <a href="#" id="restore_confirm_btn" class="px-6 py-3 bg-emerald-600 text-white rounded-xl text-sm font-bold hover:bg-emerald-700 transition-colors shadow-lg border-2 border-emerald-700 flex items-center gap-2">
                <i class="fas fa-undo"></i>Restore User
            </a>
        </div>
    </div>
</div>

<div id="deleteUserModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-[60] p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-red-300 bg-gradient-to-r from-red-50 to-white">
            <h3 class="text-lg font-bold text-gray-900">Permanently Delete User</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-red-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-red-200"><i class="fas fa-trash-alt text-xl text-red-600"></i></div>
            <p class="text-lg font-bold text-gray-900 mb-2">Permanently delete this user?</p>
            <p class="text-lg font-extrabold text-red-700 mb-4 bg-red-50 p-3 rounded-xl border-2 border-red-200" id="delete_user_name"></p>
            <p class="text-sm text-gray-600 bg-red-50 p-3 rounded-xl border-2 border-red-200 font-medium"><i class="fas fa-exclamation-triangle text-red-500 mr-2"></i>This action <strong>cannot be undone</strong>. All data will be removed.</p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-red-50 to-white">
            <button onclick="closeDeleteUserModal()" class="px-6 py-3 text-sm font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <a href="#" id="delete_user_confirm_btn" class="px-6 py-3 bg-red-600 text-white rounded-xl text-sm font-bold hover:bg-red-700 transition-colors shadow-lg border-2 border-red-700 flex items-center gap-2">
                <i class="fas fa-trash-alt"></i>Delete Permanently
            </a>
        </div>
    </div>
</div>

<div id="archiveModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-rose-200 bg-gradient-to-r from-rose-50 to-white">
            <h3 class="text-lg font-bold text-gray-900">Archive User</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200"><i class="fas fa-user-slash text-xl text-rose-600"></i></div>
            <p class="text-lg font-bold text-gray-900 mb-2">Archive this user?</p>
            <p class="text-sm text-gray-600 mb-3 font-medium">This will mark the user as resigned:</p>
            <p class="text-lg font-extrabold text-rose-700 mb-3 bg-rose-50 p-3 rounded-xl border-2 border-rose-200" id="archive_user_name"></p>
            <p class="text-sm text-gray-600 bg-amber-50 p-3 rounded-xl border-2 border-amber-200 font-medium"><i class="fas fa-info-circle text-amber-500 mr-2"></i>The user can be restored from the Resigned list anytime.</p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button onclick="closeArchiveModal()" class="px-6 py-3 text-sm font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <a href="#" id="archive_confirm_btn" class="px-6 py-3 bg-rose-600 text-white rounded-xl text-sm font-bold hover:bg-rose-700 transition-colors shadow-lg border-2 border-rose-700 flex items-center gap-2">
                <i class="fas fa-user-slash"></i>Archive User
            </a>
        </div>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     ADD USER MODAL (Tabbed)
══════════════════════════════════════════════════════════ -->
<div id="addModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-3xl max-h-[92vh] flex flex-col shadow-2xl border-2 border-gray-200">
        <div class="flex items-center justify-between px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white flex-shrink-0">
            <div>
                <h3 class="text-lg font-bold text-gray-900">Add New Users</h3>
                <p class="text-sm text-gray-500 mt-0.5 font-medium">Fill in user details below</p>
            </div>
            <button onclick="closeAddModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors">
                <i class="fas fa-times text-lg"></i>
            </button>
        </div>
        <div id="tabsNav" class="flex items-center gap-2 px-8 py-3 bg-gray-50 border-b-2 border-gray-200 overflow-x-auto flex-shrink-0"></div>
        <form method="POST" id="addUserForm" class="flex-1 flex flex-col overflow-hidden">
            <div id="tabsContent" class="flex-1 overflow-y-auto p-8"></div>
            <div class="flex justify-between items-center gap-4 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white flex-shrink-0">
                <button type="button" onclick="addAnotherUser()"
                        class="px-5 py-3 bg-blue-500 text-white rounded-xl text-sm font-bold hover:bg-blue-600 transition-colors shadow-md border border-blue-600 flex items-center gap-2">
                    <i class="fas fa-plus"></i> Add Another User
                </button>
                <div class="flex gap-3">
                    <button type="button" onclick="closeAddModal()" class="px-5 py-3 text-sm font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                    <button type="submit" class="px-5 py-3 bg-[#1e7b4b] text-white rounded-xl text-sm font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg border-2 border-[#165c38]">Save All Users</button>
                </div>
            </div>
        </form>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     EDIT USER MODAL
══════════════════════════════════════════════════════════ -->
<div id="editModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-2xl max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200">
        <div class="flex items-center justify-between px-8 py-5 border-b-2 border-amber-200 bg-gradient-to-r from-amber-50 to-white sticky top-0 z-10">
            <div>
                <h3 class="text-lg font-bold text-gray-900">Edit User</h3>
                <p id="editUserSubtitle" class="text-sm text-gray-500 mt-0.5 font-medium"></p>
            </div>
            <button onclick="closeEditModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors">
                <i class="fas fa-times text-lg"></i>
            </button>
        </div>
        <form method="POST">
            <input type="hidden" name="user_id" id="edit_user_id">
            <div class="p-8 space-y-5">
                <div class="flex items-center gap-2 mb-5 pb-2 border-b-2 border-gray-200">
                    <span class="w-7 h-7 bg-amber-400 text-gray-900 rounded-full flex items-center justify-center text-sm font-bold flex-shrink-0">1</span>
                    <p class="text-sm font-bold text-gray-700 uppercase tracking-wider">Personal Information</p>
                </div>
                <div class="grid grid-cols-2 gap-5">
                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-2">First Name</label>
                        <input type="text" name="first_name" id="edit_first_name" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all">
                    </div>
                    <div>
                        <label class="block text-sm font-bold text-gray-700 mb-2">Last Name</label>
                        <input type="text" name="last_name" id="edit_last_name" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all">
                    </div>
                </div>
                <div>
                    <label class="block text-sm font-bold text-gray-700 mb-2">Middle Name <span class="text-gray-400 font-normal">(Optional)</span></label>
                    <input type="text" name="middle_name" id="edit_middle_name" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all">
                </div>
                <div>
                    <label class="block text-sm font-bold text-violet-700 mb-2 flex items-center gap-2">
                        <i class="fas fa-id-badge text-violet-500"></i> Employee Number
                        <span class="text-gray-400 font-normal text-sm">(leave blank to keep current)</span>
                    </label>
                    <div class="flex items-center gap-2">
                        <div class="relative w-36 flex-shrink-0">
                            <select name="emp_year" id="edit_emp_year"
                                    onchange="updateEditEmpPreview()"
                                    class="w-full px-3 py-3 pr-8 border-2 border-violet-200 bg-violet-50/30 rounded-xl text-sm font-mono font-bold tracking-wider focus:border-violet-400 focus:ring-4 focus:ring-violet-400/10 transition-all text-violet-800 appearance-none cursor-pointer">
                                <option value="">-- Year --</option>
                                <?php for ($y = 2023; $y <= 2027; $y++): ?>
                                <option value="<?php echo $y; ?>"><?php echo $y; ?></option>
                                <?php endfor; ?>
                            </select>
                            <i class="fas fa-chevron-down absolute right-2.5 top-1/2 -translate-y-1/2 text-violet-400 pointer-events-none text-xs"></i>
                        </div>
                        <span class="text-violet-400 font-bold text-lg flex-shrink-0">—</span>
                        <input type="text" name="emp_seq" id="edit_emp_seq"
                               maxlength="3" placeholder="001"
                               oninput="this.value=this.value.replace(/\D/g,'').slice(0,3); updateEditEmpPreview()"
                               class="w-24 px-3 py-3 border-2 border-violet-200 bg-violet-50/30 rounded-xl text-sm font-mono font-bold tracking-widest focus:border-violet-400 focus:ring-4 focus:ring-violet-400/10 transition-all text-violet-800 text-center">
                        <span class="text-sm text-gray-400 font-medium">=</span>
                        <span id="edit_emp_preview" class="font-mono font-bold text-violet-700 text-sm bg-violet-100 border-2 border-violet-200 px-3 py-2 rounded-xl min-w-[90px] text-center">—</span>
                    </div>
                    <p class="text-xs text-gray-400 mt-1.5 font-medium">e.g. Year <strong>2026</strong> + Seq <strong>001</strong> = <strong class="text-violet-700">2026001</strong></p>
                </div>
                <div>
                    <label class="block text-sm font-bold text-gray-700 mb-2">Email Address (Webmail)</label>
                    <input type="email" name="email" id="edit_email" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all">
                </div>
                <div>
                    <label class="block text-sm font-bold text-gray-700 mb-2">Gmail Address <span class="text-gray-400 font-normal">(Optional)</span></label>
                    <div class="relative">
                        <i class="fab fa-google absolute left-4 top-1/2 -translate-y-1/2 text-rose-400 pointer-events-none"></i>
                        <input type="email" name="gmail" id="edit_gmail" placeholder="user@gmail.com / user@yahoo.com / etc." class="w-full pl-11 pr-4 py-3 border-2 border-rose-200 rounded-xl text-sm font-medium focus:border-rose-400 focus:ring-4 focus:ring-rose-400/10 transition-all bg-rose-50/30">
                    </div>
                </div>
                <div class="border-t-2 border-dashed border-gray-200 pt-5">
                    <div class="flex items-center gap-2 mb-5 pb-2 border-b-2 border-gray-200">
                        <span class="w-7 h-7 bg-amber-400 text-gray-900 rounded-full flex items-center justify-center text-sm font-bold flex-shrink-0">2</span>
                        <p class="text-sm font-bold text-gray-700 uppercase tracking-wider">Account Settings</p>
                    </div>
                    <div class="mb-5">
                        <label class="block text-sm font-bold text-gray-700 mb-2">New Password <span class="text-gray-400 font-normal">(Leave blank to keep current)</span></label>
                        <input type="password" name="password" placeholder="Enter new password..." class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all">
                    </div>
                    <div class="grid grid-cols-2 gap-5">
                        <div>
                            <label class="block text-sm font-bold text-gray-700 mb-2">Role</label>
                            <select name="role" id="edit_role" onchange="toggleEditWaveField(this.value)"
                                    class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all">
                                <option value="IT Admin">IT Admin</option>
                                <option value="IT Support">IT Support</option>
                                <option value="Team Leader">Team Leader</option>
                                <option value="Virtual Assistant">Virtual Assistant</option>
                                <option value="Human Resources">Human Resources</option>
                                <option value="Payroll">Payroll</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-bold text-gray-700 mb-2">Office</label>
                            <select name="office" id="edit_office" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-amber-400 focus:ring-4 focus:ring-amber-400/10 transition-all">
                                <option value="Camerino">Camerino</option>
                                <option value="Guevarra">Guevarra</option>
                            </select>
                        </div>
                    </div>
                    <div id="editWaveField" class="mt-5 hidden">
                        <label class="block text-sm font-bold text-emerald-700 mb-2 flex items-center gap-1.5">
                            <i class="fas fa-wave-square text-emerald-600"></i> Wave <span class="text-gray-400 font-normal text-sm">(VA Only)</span>
                        </label>
                        <select name="wave" id="edit_wave"
                                class="w-full px-4 py-3 border-2 border-emerald-200 bg-emerald-50 rounded-xl text-sm font-medium focus:border-emerald-500 focus:ring-4 focus:ring-emerald-400/10 transition-all text-emerald-800">
                            <option value="">No Wave Assigned</option>
                            <?php for ($w = 1; $w <= 25; $w++): ?>
                            <option value="<?php echo $w; ?>">Wave <?php echo $w; ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                </div>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white sticky bottom-0">
                <button type="button" onclick="closeEditModal()" class="px-6 py-3 text-sm font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
                <button type="submit" class="px-6 py-3 bg-amber-400 text-gray-900 rounded-xl text-sm font-bold hover:bg-amber-500 transition-colors shadow-lg border-2 border-amber-500">Update User</button>
            </div>
        </form>
    </div>
</div>


<style>
.hover-row:hover td:not(.no-hover) {
    background: #bfdbfe !important;
}
select {
    -webkit-appearance: none;
    appearance: none;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%236b7280' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E");
    background-repeat: no-repeat;
    background-position: right 10px center;
    padding-right: 34px !important;
}
</style>

<script>
const CAN_EDIT    = <?php echo $can_edit ? 'true' : 'false'; ?>;
const IS_IT_ADMIN = <?php echo ($role === 'IT Admin') ? 'true' : 'false'; ?>;

let userFormCount       = 0;
let activeTabIndex      = 0;
let allResigned         = [];
let currentResignedRole = 'all';
let allPermUsers        = [];

// ── ROLE / WAVE FILTER ────────────────────────────────────────
function onRoleFilterChange(value) {
    const url = new URL(window.location);
    url.searchParams.set('filter', value);
    url.searchParams.set('page', '1');
    if (value !== 'va') url.searchParams.delete('wave');
    window.location = url;
}
function onWaveFilterChange(value) {
    const url = new URL(window.location);
    url.searchParams.set('wave', value);
    url.searchParams.set('page', '1');
    window.location = url;
}

// ── COPY CELL ─────────────────────────────────────────────────
function copyCell(btn, text) {
    if (!text) { showNotification('Nothing to copy.'); return; }
    navigator.clipboard.writeText(text).then(() => {
        const icon = btn.querySelector('i.fa-copy, i.fa-check');
        if (icon) {
            const orig = icon.className;
            icon.className = 'fas fa-check text-emerald-500 flex-shrink-0 text-xs';
            setTimeout(() => { icon.className = orig; }, 1800);
        }
        showNotification('Copied!');
    }).catch(() => {
        const ta = document.createElement('textarea');
        ta.value = text; ta.style.cssText = 'position:fixed;opacity:0';
        document.body.appendChild(ta); ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
        showNotification('Copied!');
    });
}

// ── TOGGLE PASSWORD DISPLAY ───────────────────────────────────
function togglePwDisplay(eyeBtn) {
    const pw   = eyeBtn.closest('div').querySelector('.pw-display');
    const icon = eyeBtn.querySelector('i');
    if (!pw) return;
    const visible = pw.dataset.visible === '1';
    if (visible) { pw.textContent = '••••••••'; pw.dataset.visible = '0'; icon.classList.replace('fa-eye-slash','fa-eye'); }
    else          { pw.textContent = pw.dataset.pw || '—'; pw.dataset.visible = '1'; icon.classList.replace('fa-eye','fa-eye-slash'); }
}

// ── EDIT MODAL WAVE TOGGLE ────────────────────────────────────
function toggleEditWaveField(role) {
    const wf = document.getElementById('editWaveField');
    if (role === 'Virtual Assistant') wf.classList.remove('hidden');
    else { wf.classList.add('hidden'); document.getElementById('edit_wave').value = ''; }
}

// ── EMPLOYEE NUMBER PREVIEW ───────────────────────────────────
function updateEditEmpPreview() {
    const year = document.getElementById('edit_emp_year')?.value || '';
    const seq  = document.getElementById('edit_emp_seq')?.value  || '';
    const prev = document.getElementById('edit_emp_preview');
    if (!prev) return;
    if (year && seq.length === 3)   prev.textContent = year + seq;
    else if (year && seq)           prev.textContent = year + seq.padStart(3,'0');
    else if (year)                  prev.textContent = year + '???';
    else                            prev.textContent = '—';
}
function updateAddEmpPreview(index) {
    const year = document.getElementById(`add_emp_year_${index}`)?.value || '';
    const seq  = document.getElementById(`add_emp_seq_${index}`)?.value  || '';
    const prev = document.getElementById(`add_emp_preview_${index}`);
    if (!prev) return;
    if (year && seq.length === 3)   prev.textContent = year + seq;
    else if (year && seq)           prev.textContent = year + seq.padStart(3,'0');
    else if (year)                  prev.textContent = year + '???';
    else                            prev.textContent = 'auto';
}

// ── PERMISSION MANAGER ───────────────────────────────────────
async function openPermissionModal() {
    document.getElementById('permissionModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    await loadPermUsers();
}
function closePermissionModal() {
    document.getElementById('permissionModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}
async function loadPermUsers() {
    const tbody = document.getElementById('permTableBody');
    tbody.innerHTML = '<tr><td colspan="4" class="px-6 py-10 text-center text-sm text-gray-400 bg-blue-50 border border-blue-200"><i class="fas fa-spinner fa-spin text-lg block mb-2"></i>Loading...</td></tr>';
    try {
        const res = await fetch('?get_users_for_perm=1');
        allPermUsers = await res.json();
        renderPermTable(allPermUsers);
    } catch {
        tbody.innerHTML = '<tr><td colspan="4" class="px-6 py-10 text-center text-sm text-rose-500 font-bold border border-blue-100 bg-blue-50">Failed to load users.</td></tr>';
    }
}
function filterPermUsers() {
    const q    = (document.getElementById('permSearch')?.value || '').toLowerCase();
    const role = document.getElementById('permRoleFilter')?.value || '';
    renderPermTable(allPermUsers.filter(u =>
        (!q || u.first_name.toLowerCase().includes(q) || u.last_name.toLowerCase().includes(q)) &&
        (!role || u.role === role)
    ));
}
function renderPermTable(list) {
    const tbody = document.getElementById('permTableBody');
    if (!list.length) {
        tbody.innerHTML = '<tr><td colspan="4" class="px-6 py-10 text-center bg-blue-50 border border-blue-200 text-sm font-bold text-gray-500">No users found</td></tr>';
        updateGrantedCount();
        return;
    }
    tbody.innerHTML = list.map((u, i) => {
        const initial   = (u.first_name||'U')[0].toUpperCase();
        const isAdmin   = u.role === 'IT Admin';
        const hasAccess = !!parseInt(u.can_edit_users);
        const checked   = (isAdmin || hasAccess) ? 'checked' : '';
        const disabled  = isAdmin ? 'disabled title="IT Admins always have access"' : '';
        const toggleCls = (isAdmin || hasAccess) ? 'bg-purple-600 border-purple-600' : 'bg-gray-300 border-gray-300';
        const thumbPos  = (isAdmin || hasAccess) ? 'left-6' : 'left-0.5';
        const labelCls  = (isAdmin || hasAccess) ? 'text-purple-700' : 'text-gray-400';
        const labelTxt  = isAdmin ? 'Always On' : (hasAccess ? 'Granted' : 'No Access');
        const rowBg     = i % 2 === 0 ? '#eff6ff' : '#dbeafe';
        return `
        <tr style="background:${rowBg};" class="transition-colors hover:bg-blue-200">
            <td class="border border-blue-200 px-5 py-3">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-full bg-gradient-to-br from-[#1e3a5f] to-[#2a4a7f] flex items-center justify-center text-white font-bold text-sm shadow-sm border-2 border-blue-300 flex-shrink-0">${initial}</div>
                    <div>
                        <div class="font-black text-gray-900 text-sm uppercase">${escHtml(u.last_name)}, ${escHtml(u.first_name)}</div>
                        <div class="text-xs text-gray-500 font-medium">ID #${u.id}</div>
                    </div>
                </div>
            </td>
            <td class="border border-blue-200 px-5 py-3 hidden sm:table-cell">
                <span class="text-sm font-semibold text-gray-800">${escHtml(u.role)}</span>
            </td>
            <td class="border border-blue-200 px-5 py-3 hidden md:table-cell">
                <span class="text-sm font-semibold text-gray-800">${escHtml(u.office||'—')}</span>
            </td>
            <td class="border border-blue-200 px-5 py-3 text-center">
                <label class="inline-flex items-center gap-3 cursor-pointer ${isAdmin?'opacity-70 cursor-not-allowed':''}">
                    <span class="text-sm font-bold ${labelCls}" id="perm-label-${u.id}">${labelTxt}</span>
                    <div class="relative">
                        <input type="checkbox" id="perm-cb-${u.id}" class="sr-only" ${checked} ${disabled}
                               onchange="toggleUserPermission(${u.id}, this.checked, '${escHtml(u.first_name)} ${escHtml(u.last_name)}')">
                        <div id="perm-track-${u.id}" class="w-12 h-6 rounded-full border-2 transition-all duration-200 ${toggleCls}"></div>
                        <div id="perm-thumb-${u.id}" class="absolute top-0.5 ${thumbPos} w-5 h-5 rounded-full bg-white shadow transition-all duration-200"></div>
                    </div>
                </label>
            </td>
        </tr>`;
    }).join('');
    updateGrantedCount();
}
function updateGrantedCount() {
    const count = allPermUsers.filter(u => u.role === 'IT Admin' || parseInt(u.can_edit_users)).length;
    const el = document.getElementById('permGrantedCount');
    if (el) el.textContent = count;
}
async function toggleUserPermission(userId, newValue, userName) {
    const track = document.getElementById(`perm-track-${userId}`);
    const thumb = document.getElementById(`perm-thumb-${userId}`);
    const label = document.getElementById(`perm-label-${userId}`);
    if (newValue) {
        track.className = 'w-12 h-6 rounded-full border-2 transition-all duration-200 bg-purple-600 border-purple-600';
        thumb.className = 'absolute top-0.5 left-6 w-5 h-5 rounded-full bg-white shadow transition-all duration-200';
        label.className = 'text-sm font-bold text-purple-700'; label.textContent = 'Granted';
    } else {
        track.className = 'w-12 h-6 rounded-full border-2 transition-all duration-200 bg-gray-300 border-gray-300';
        thumb.className = 'absolute top-0.5 left-0.5 w-5 h-5 rounded-full bg-white shadow transition-all duration-200';
        label.className = 'text-sm font-bold text-gray-400'; label.textContent = 'No Access';
    }
    try {
        const fd = new FormData();
        fd.append('toggle_permission','1'); fd.append('user_id', userId); fd.append('can_edit', newValue ? '1' : '0');
        const res  = await fetch(window.location.pathname, { method:'POST', body:fd });
        const data = await res.json();
        if (data.success) {
            const u = allPermUsers.find(x => x.id == userId);
            if (u) u.can_edit_users = newValue ? 1 : 0;
            updateGrantedCount();
            showNotification(newValue ? `✅ Edit access granted to ${userName}` : `🔒 Access revoked from ${userName}`);
        } else {
            showNotification('Error: ' + data.message);
            await loadPermUsers();
        }
    } catch {
        showNotification('Failed to update permission.');
        await loadPermUsers();
    }
}

// ── RESIGNED MODAL ────────────────────────────────────────────
async function openResignedModal() {
    document.getElementById('resignedModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    setResignedRoleTab('all');
    await loadResigned();
}
function closeResignedModal() {
    document.getElementById('resignedModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}
async function loadResigned() {
    const colspan = CAN_EDIT ? 10 : 9;
    const tbody = document.getElementById('resignedTableBody');
    tbody.innerHTML = `<tr><td colspan="${colspan}" class="px-6 py-10 text-center text-sm text-gray-400 bg-blue-50 border border-blue-100"><i class="fas fa-spinner fa-spin text-lg block mb-2"></i>Loading...</td></tr>`;
    try {
        const res = await fetch('?get_resigned=1', { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        allResigned = await res.json();
        renderResigned(allResigned);
    } catch {
        tbody.innerHTML = `<tr><td colspan="${colspan}" class="px-6 py-10 text-center text-sm text-rose-500 font-bold bg-blue-50 border border-blue-100">Failed to load resigned users.</td></tr>`;
    }
}
function setResignedRoleTab(role) {
    currentResignedRole = role;
    document.querySelectorAll('.resigned-role-tab').forEach(btn => {
        const isActive = btn.dataset.resignedRole === role;
        btn.className = 'resigned-role-tab px-5 py-2.5 text-sm font-bold transition-all relative whitespace-nowrap border-b-[3px] -mb-[2px] '
            + (isActive ? 'text-[#1e7b4b] border-[#1e7b4b]' : 'text-gray-500 hover:text-gray-800 border-transparent');
    });
}
function filterResigned(role) {
    setResignedRoleTab(role);
    const search = (document.getElementById('resignedSearch')?.value || '').toLowerCase();
    const office = document.getElementById('resignedOfficeFilter')?.value || '';
    renderResigned(allResigned.filter(u => {
        const matchRole = role === 'all' || (
            (role==='it_admin'    && u.role==='IT Admin')    ||
            (role==='it_support'  && u.role==='IT Support')  ||
            (role==='team_leader' && u.role==='Team Leader') ||
            (role==='va'          && u.role==='Virtual Assistant') ||
            (role==='hr'          && u.role==='Human Resources') ||
            (role==='payroll'     && u.role==='Payroll')
        );
        const matchOffice = !office || u.office === office;
        const matchSearch = !search || u.first_name.toLowerCase().includes(search)
            || u.last_name.toLowerCase().includes(search) || u.email.toLowerCase().includes(search)
            || (u.employee_number||'').includes(search);
        return matchRole && matchOffice && matchSearch;
    }));
}
function renderResigned(list) {
    const tbody   = document.getElementById('resignedTableBody');
    const colspan = CAN_EDIT ? 10 : 9;
    if (!list.length) {
        tbody.innerHTML = `<tr><td colspan="${colspan}" class="px-6 py-12 text-center bg-blue-50 border border-blue-100">
            <i class="fas fa-user-slash text-5xl text-gray-300 mb-3 block"></i>
            <p class="text-sm font-bold text-gray-500">No resigned users found</p>
        </td></tr>`;
        return;
    }
    const rcMap = {
        'IT Admin':'bg-purple-100 text-purple-800 border-purple-300',
        'IT Support':'bg-blue-100 text-blue-800 border-blue-300',
        'Team Leader':'bg-amber-100 text-amber-800 border-amber-300',
        'Virtual Assistant':'bg-emerald-100 text-emerald-800 border-emerald-300',
        'Human Resources':'bg-pink-100 text-pink-800 border-pink-300',
        'Payroll':'bg-cyan-100 text-cyan-800 border-cyan-300',
    };
    const ocMap = { 'Camerino':'bg-indigo-100 text-indigo-800 border-indigo-300','Guevarra':'bg-rose-100 text-rose-800 border-rose-300' };

    tbody.innerHTML = list.map((u, i) => {
        const rc  = rcMap[u.role]  || 'bg-gray-100 text-gray-800 border-gray-300';
        const oc  = ocMap[u.office]|| 'bg-gray-100 text-gray-800 border-gray-300';
        const initial      = (u.first_name||'U')[0].toUpperCase();
        const archivedDate = u.archived_at ? new Date(u.archived_at).toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'}) : '—';
        const safeEmail    = escHtml(u.email||'');
        const safeGmail    = escHtml(u.gmail||'');
        const safePw       = escHtml(u.plain_password||'');
        const rowBg        = i % 2 === 0 ? '#eff6ff' : '#dbeafe';
        const emailUsername= (u.email||'').split('@')[0] || u.email;
        const gmailUsername= u.gmail ? u.gmail.split('@')[0] : '';
        const empNum       = u.employee_number || '';

        const empNumCell = empNum
            ? `<button onclick="copyCell(this,'${escHtml(empNum)}')" class="group/btn w-full flex items-center gap-2 text-left hover:bg-blue-100 rounded-lg px-2 py-1.5 transition-colors border border-transparent hover:border-blue-300"><span class="font-mono text-sm font-black text-gray-800 tracking-widest flex-1">${escHtml(empNum)}</span><i class="fas fa-copy text-gray-400 group-hover/btn:text-blue-600 transition-colors flex-shrink-0 text-xs"></i></button>`
            : `<span class="text-sm text-gray-400 italic font-medium px-2 block">—</span>`;

        const webmailCell = `<button onclick="copyCell(this,'${safeEmail}')" class="group/btn w-full flex items-center gap-2 text-left hover:bg-blue-100 rounded-lg px-2 py-1.5 transition-colors border border-transparent hover:border-blue-300"><span class="text-sm font-bold text-gray-800 truncate flex-1">${escHtml(emailUsername)}</span><i class="fas fa-copy text-gray-400 group-hover/btn:text-blue-600 transition-colors flex-shrink-0 text-xs"></i></button>`;

        const gmailCell = u.gmail
            ? `<button onclick="copyCell(this,'${safeGmail}')" class="group/btn w-full flex items-center gap-2 text-left hover:bg-blue-100 rounded-lg px-2 py-1.5 transition-colors border border-transparent hover:border-blue-300"><span class="text-sm font-bold text-gray-800 truncate flex-1">${escHtml(gmailUsername)}</span><i class="fas fa-copy text-gray-400 group-hover/btn:text-blue-600 transition-colors flex-shrink-0 text-xs"></i></button>`
            : `<span class="text-sm text-gray-400 italic font-medium px-2 block">—</span>`;

        const pwCell = u.role === 'IT Admin' && !IS_IT_ADMIN
            ? `<span class="inline-flex items-center gap-2 px-3 py-1.5 bg-gray-100 text-gray-600 border border-gray-300 rounded-lg text-sm font-bold"><i class="fas fa-lock text-gray-400"></i> Restricted</span>`
            : (u.plain_password
                ? `<div class="flex items-center gap-1.5"><button onclick="copyCell(this,'${safePw}')" class="group/btn flex items-center gap-2 text-left hover:bg-blue-100 rounded-lg px-2 py-1.5 transition-colors border border-transparent hover:border-blue-300 flex-1 min-w-0"><code class="res-pw-display font-mono text-sm font-black text-gray-800 tracking-widest select-none flex-1" data-pw="${safePw}" data-visible="0">••••••••</code><i class="fas fa-copy text-gray-400 group-hover/btn:text-blue-600 transition-colors flex-shrink-0 text-xs"></i></button><button onclick="toggleResPwDisplay(this)" class="flex-shrink-0 w-7 h-7 flex items-center justify-center rounded-lg border border-gray-300 bg-white text-gray-400 hover:text-gray-700 hover:bg-gray-50 transition-colors"><i class="fas fa-eye text-xs"></i></button></div>`
                : `<span class="text-sm text-gray-400 italic font-medium">not stored</span>`);

        const rowIsAdmin      = u.role === 'IT Admin';
        const canActOnResigned = CAN_EDIT && (IS_IT_ADMIN || !rowIsAdmin);
        const actionCell = CAN_EDIT
            ? `<td style="background:#0f172a;border:1px solid #1e293b;" class="no-hover px-3 py-3 text-center whitespace-nowrap">
                ${canActOnResigned
                    ? `<button onclick="openRestoreModal(${u.id},'${escHtml(u.first_name)}','${escHtml(u.last_name)}')" class="w-8 h-8 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg inline-flex items-center justify-center border border-emerald-700 shadow-sm mr-1 transition-colors" title="Restore User"><i class="fas fa-undo text-xs"></i></button>
                       <button onclick="openDeleteUserModal(${u.id},'${escHtml(u.first_name)} ${escHtml(u.last_name)}')" class="w-8 h-8 bg-red-600 hover:bg-red-700 text-white rounded-lg inline-flex items-center justify-center border border-red-700 shadow-sm transition-colors" title="Delete Permanently"><i class="fas fa-trash-alt text-xs"></i></button>`
                    : `<span class="w-8 h-8 bg-purple-900/40 text-purple-400 rounded-lg inline-flex items-center justify-center border border-purple-700/40 cursor-not-allowed" title="IT Admin — protected"><i class="fas fa-shield-alt text-purple-400 text-xs"></i></span>`
                }
               </td>` : '';

        return `<tr style="background:${rowBg};" class="hover-row transition-colors">
            <td class="border border-blue-200 px-3 py-3 text-center"><span class="text-sm font-bold text-gray-600">${i+1}</span></td>
            <td class="border border-blue-200 px-4 py-3">
                <div class="flex items-center gap-3">
                    <div class="w-8 h-8 rounded-full bg-gradient-to-br from-[#1e3a5f] to-[#2a4a7f] flex items-center justify-center text-white font-bold text-sm border-2 border-blue-200 flex-shrink-0">${initial}</div>
                    <div class="font-black text-gray-900 text-sm uppercase">${escHtml(u.last_name)}, ${escHtml(u.first_name)}</div>
                </div>
            </td>
            <td class="border border-blue-200 px-3 py-3">${empNumCell}</td>
            <td class="border border-blue-200 px-4 py-3"><span class="inline-block px-2 py-0.5 rounded-full border text-xs font-bold ${rc}">${escHtml(u.role)}</span></td>
            <td class="border border-blue-200 px-4 py-3"><span class="inline-block px-2 py-0.5 rounded-full border text-xs font-bold ${oc}">${escHtml(u.office||'—')}</span></td>
            <td class="border border-blue-200 px-3 py-3">${webmailCell}</td>
            <td class="border border-blue-200 px-3 py-3">${gmailCell}</td>
            <td class="border border-blue-200 px-3 py-3">${pwCell}</td>
            <td class="border border-blue-200 px-4 py-3"><span class="text-sm text-gray-700 font-semibold">${archivedDate}</span></td>
            ${actionCell}
        </tr>`;
    }).join('');
}
function toggleResPwDisplay(eyeBtn) {
    const pw   = eyeBtn.closest('div').querySelector('.res-pw-display');
    const icon = eyeBtn.querySelector('i');
    if (!pw) return;
    const visible = pw.dataset.visible === '1';
    if (visible) { pw.textContent = '••••••••'; pw.dataset.visible = '0'; icon.classList.replace('fa-eye-slash','fa-eye'); }
    else          { pw.textContent = pw.dataset.pw||'—'; pw.dataset.visible = '1'; icon.classList.replace('fa-eye','fa-eye-slash'); }
}
document.getElementById('resignedSearch')?.addEventListener('input', () => filterResigned(currentResignedRole));

// ── ARCHIVE / RESTORE / DELETE MODALS ────────────────────────
function openArchiveModal(userId, userName) {
    document.getElementById('archive_user_name').textContent = userName;
    document.getElementById('archive_confirm_btn').href = `Registration.php?archive=${userId}`;
    document.getElementById('archiveModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeArchiveModal() { document.getElementById('archiveModal').classList.add('hidden'); document.body.style.overflow = 'auto'; }
function openRestoreModal(userId, firstName, lastName) {
    document.getElementById('restore_user_name').textContent = firstName + ' ' + lastName;
    document.getElementById('restore_confirm_btn').href = `Registration.php?restore=${userId}`;
    document.getElementById('restoreModal').classList.remove('hidden');
}
function closeRestoreModal() { document.getElementById('restoreModal').classList.add('hidden'); }
function openDeleteUserModal(userId, userName) {
    document.getElementById('delete_user_name').textContent = userName;
    document.getElementById('delete_user_confirm_btn').href = `Registration.php?delete_user=${userId}`;
    document.getElementById('deleteUserModal').classList.remove('hidden');
}
function closeDeleteUserModal() { document.getElementById('deleteUserModal').classList.add('hidden'); }

// ── ADD USER TABS ─────────────────────────────────────────────
function createUserFormContent(index) {
    const waveOptions = Array.from({length:25},(_,i)=>`<option value="${i+1}">Wave ${i+1}</option>`).join('');
    return `
        <div class="flex items-center gap-2 mb-6 pb-2 border-b-2 border-gray-200">
            <span class="w-7 h-7 bg-[#1e7b4b] text-white rounded-full flex items-center justify-center text-sm font-bold flex-shrink-0">${index+1}</span>
            <p class="text-sm font-bold text-gray-700 uppercase tracking-wider">User ${index+1} Details</p>
        </div>
        <div class="space-y-5">
            <div class="grid grid-cols-2 gap-5">
                <div><label class="block text-sm font-bold text-gray-700 mb-2">First Name <span class="text-red-500">*</span></label><input type="text" name="users[${index}][first_name]" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all"></div>
                <div><label class="block text-sm font-bold text-gray-700 mb-2">Last Name <span class="text-red-500">*</span></label><input type="text" name="users[${index}][last_name]" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all"></div>
            </div>
            <div><label class="block text-sm font-bold text-gray-700 mb-2">Middle Name <span class="text-gray-400 font-normal">(Optional)</span></label><input type="text" name="users[${index}][middle_name]" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all"></div>
            <div>
                <label class="block text-sm font-bold text-violet-700 mb-2 flex items-center gap-2">
                    <i class="fas fa-id-badge text-violet-500"></i> Employee Number
                    <span class="text-gray-400 font-normal text-xs">(auto-generated if blank)</span>
                </label>
                <div class="flex items-center gap-2">
                    <div class="relative w-36 flex-shrink-0">
                        <select name="users[${index}][emp_year]" id="add_emp_year_${index}"
                                onchange="updateAddEmpPreview(${index})"
                                class="w-full px-3 py-3 pr-8 border-2 border-violet-200 bg-violet-50/30 rounded-xl text-sm font-mono font-bold tracking-wider focus:border-violet-400 text-violet-800 appearance-none cursor-pointer">
                            <option value="">-- Year --</option>
                            <option value="2023">2023</option><option value="2024">2024</option>
                            <option value="2025">2025</option><option value="2026" selected>2026</option>
                            <option value="2027">2027</option>
                        </select>
                        <i class="fas fa-chevron-down absolute right-2.5 top-1/2 -translate-y-1/2 text-violet-400 pointer-events-none" style="font-size:10px"></i>
                    </div>
                    <span class="text-violet-400 font-bold text-lg flex-shrink-0">—</span>
                    <input type="text" name="users[${index}][emp_seq]" id="add_emp_seq_${index}"
                           maxlength="3" placeholder="001"
                           oninput="this.value=this.value.replace(/\\D/g,'').slice(0,3); updateAddEmpPreview(${index})"
                           class="w-24 px-3 py-3 border-2 border-violet-200 bg-violet-50/30 rounded-xl text-sm font-mono font-bold tracking-widest focus:border-violet-400 text-violet-800 text-center">
                    <span class="text-sm text-gray-400 font-medium">=</span>
                    <span id="add_emp_preview_${index}" class="font-mono font-bold text-violet-700 text-sm bg-violet-100 border-2 border-violet-200 px-3 py-2 rounded-xl min-w-[90px] text-center">auto</span>
                </div>
                <p class="text-xs text-gray-400 mt-1.5 font-medium">e.g. Year <strong>2026</strong> + Seq <strong>001</strong> = <strong class="text-violet-700">2026001</strong></p>
            </div>
            <div><label class="block text-sm font-bold text-gray-700 mb-2">Email Address (Webmail) <span class="text-red-500">*</span></label><input type="email" name="users[${index}][email]" placeholder="user@archerscontactsolutions.com" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all"></div>
            <div><label class="block text-sm font-bold text-gray-700 mb-2">Gmail Address <span class="text-gray-400 font-normal">(Optional)</span></label><div class="relative"><i class="fab fa-google absolute left-4 top-1/2 -translate-y-1/2 text-rose-400 pointer-events-none"></i><input type="email" name="users[${index}][gmail]" placeholder="user@gmail.com / user@yahoo.com / etc." class="w-full pl-11 pr-4 py-3 border-2 border-rose-200 rounded-xl text-sm font-medium focus:border-rose-400 transition-all bg-rose-50/30"></div></div>
            <div><label class="block text-sm font-bold text-gray-700 mb-2">Password <span class="text-red-500">*</span></label><input type="password" name="users[${index}][password]" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all"></div>
            <div class="grid grid-cols-2 gap-5">
                <div><label class="block text-sm font-bold text-gray-700 mb-2">Role <span class="text-red-500">*</span></label><select name="users[${index}][role]" onchange="toggleAddWaveField(this,${index})" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-[#1e7b4b] transition-all"><option value="">Select role</option>${IS_IT_ADMIN ? '<option value="IT Admin">IT Admin</option>' : ''}<option value="IT Support">IT Support</option><option value="Team Leader">Team Leader</option><option value="Virtual Assistant">Virtual Assistant</option><option value="Human Resources">Human Resources</option><option value="Payroll">Payroll</option></select></div>
                <div><label class="block text-sm font-bold text-gray-700 mb-2">Office <span class="text-red-500">*</span></label><select name="users[${index}][office]" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-sm font-medium focus:border-[#1e7b4b] transition-all"><option value="Camerino">Camerino</option><option value="Guevarra">Guevarra</option></select></div>
            </div>
            <div id="addWaveField_${index}" class="hidden">
                <label class="flex items-center gap-1.5 text-sm font-bold text-emerald-700 mb-2"><i class="fas fa-wave-square text-emerald-600"></i> Wave <span class="text-gray-400 font-normal text-sm">(VA Only)</span></label>
                <select name="users[${index}][wave]" class="w-full px-4 py-3 border-2 border-emerald-200 bg-emerald-50 rounded-xl text-sm font-medium focus:border-emerald-500 transition-all text-emerald-800"><option value="">No Wave Assigned</option>${waveOptions}</select>
            </div>
        </div>`;
}
function toggleAddWaveField(select, index) {
    const wf = document.getElementById(`addWaveField_${index}`);
    if (!wf) return;
    if (select.value === 'Virtual Assistant') wf.classList.remove('hidden');
    else { wf.classList.add('hidden'); wf.querySelector('select').value = ''; }
}
function updateTabStyles() {
    document.querySelectorAll('#tabsNav button').forEach(tab => {
        const i = parseInt(tab.dataset.tabIndex);
        tab.className = i === activeTabIndex
            ? 'flex items-center gap-1 px-4 py-2 rounded-lg text-sm font-bold bg-[#1e7b4b] text-white shadow-md border-2 border-[#165c38]'
            : 'flex items-center gap-1 px-4 py-2 rounded-lg text-sm font-bold bg-white text-gray-700 hover:bg-gray-100 border-2 border-gray-200';
    });
}
function switchTab(index) {
    activeTabIndex = index;
    document.querySelectorAll('.user-tab-content').forEach(c => c.classList.add('hidden'));
    document.querySelector(`.user-tab-content[data-tab-index="${index}"]`)?.classList.remove('hidden');
    updateTabStyles();
}
function addAnotherUser() {
    const nav     = document.getElementById('tabsNav');
    const content = document.getElementById('tabsContent');
    const tab     = document.createElement('button');
    tab.type = 'button'; tab.dataset.tabIndex = userFormCount;
    tab.innerHTML = `<span>User ${userFormCount+1}</span>${userFormCount>0?`<i class="fas fa-times text-xs hover:text-red-600 ml-1" onclick="event.stopPropagation();removeUserTab(${userFormCount})"></i>`:''}`;
    tab.onclick = () => switchTab(parseInt(tab.dataset.tabIndex));
    nav.appendChild(tab);
    const div = document.createElement('div');
    div.className = 'user-tab-content hidden'; div.dataset.tabIndex = userFormCount;
    div.innerHTML = createUserFormContent(userFormCount);
    content.appendChild(div);
    userFormCount++;
    switchTab(userFormCount - 1);
}
function removeUserTab(index) {
    document.querySelector(`#tabsNav button[data-tab-index="${index}"]`)?.remove();
    document.querySelector(`#tabsContent .user-tab-content[data-tab-index="${index}"]`)?.remove();
    const rem = document.querySelectorAll('#tabsNav button');
    if (rem.length) switchTab(parseInt(rem[0].dataset.tabIndex));
}
function openAddModal() {
    if (!CAN_EDIT) { showNotification('You do not have permission to add users.'); return; }
    document.getElementById('tabsNav').innerHTML = '';
    document.getElementById('tabsContent').innerHTML = '';
    userFormCount = 0; activeTabIndex = 0;
    addAnotherUser();
    document.getElementById('addModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeAddModal() { document.getElementById('addModal').classList.add('hidden'); document.body.style.overflow = 'auto'; }

// ── EDIT MODAL ────────────────────────────────────────────────
function openEditModal(user) {
    if (!CAN_EDIT) { showNotification('You do not have permission to edit users.'); return; }
    if (!IS_IT_ADMIN && user.role === 'IT Admin') {
        showNotification('IT Admin accounts are protected. Only IT Admins can edit them.');
        return;
    }
    document.getElementById('edit_user_id').value         = user.id;
    document.getElementById('edit_first_name').value      = user.first_name;
    document.getElementById('edit_last_name').value       = user.last_name;
    document.getElementById('edit_middle_name').value     = user.middle_name || '';
    document.getElementById('edit_email').value           = user.email;
    document.getElementById('edit_gmail').value           = user.gmail || '';
    const empNum = user.employee_number || '';
    if (empNum.length === 7) {
        document.getElementById('edit_emp_year').value = empNum.substring(0, 4);
        document.getElementById('edit_emp_seq').value  = empNum.substring(4);
    } else {
        document.getElementById('edit_emp_year').value = '';
        document.getElementById('edit_emp_seq').value  = '';
    }
    updateEditEmpPreview();
    const roleSelect  = document.getElementById('edit_role');
    const itAdminOpt  = roleSelect.querySelector('option[value="IT Admin"]');
    if (itAdminOpt) itAdminOpt.disabled = !IS_IT_ADMIN;
    roleSelect.value = user.role;
    document.getElementById('edit_office').value = user.office || 'Camerino';
    toggleEditWaveField(user.role);
    if (user.role === 'Virtual Assistant') document.getElementById('edit_wave').value = user.wave || '';
    const name = `${user.first_name} ${user.last_name}`;
    document.getElementById('editUserSubtitle').textContent = name ? `— ${name}` : '';
    document.getElementById('editModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeEditModal() { document.getElementById('editModal').classList.add('hidden'); document.body.style.overflow = 'auto'; }

// ── NOTIFICATION TOAST ────────────────────────────────────────
function showNotification(message) {
    const n = document.createElement('div');
    n.style.cssText = 'position:fixed;bottom:20px;right:20px;z-index:9999;padding:14px 22px;background:#fef3c7;color:#92400e;border:2px solid #f59e0b;border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,.15);max-width:320px;font-weight:700;font-size:14px;';
    n.textContent = message;
    document.body.appendChild(n);
    setTimeout(() => n.remove(), 2500);
}

// ── UTILITY ───────────────────────────────────────────────────
function escHtml(str) {
    if (!str) return '';
    return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}

// ── SEARCH ────────────────────────────────────────────────────
let searchTimeout;
document.getElementById('searchInput')?.addEventListener('input', function() {
    clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => {
        const url = new URL(window.location);
        url.searchParams.set('search', this.value);
        url.searchParams.set('page', '1');
        window.location = url;
    }, 500);
});

// ── INIT ──────────────────────────────────────────────────────
document.addEventListener('DOMContentLoaded', function() {
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') {
            closeAddModal(); closeEditModal(); closeArchiveModal();
            closeRestoreModal(); closeDeleteUserModal(); closeResignedModal(); closePermissionModal();
        }
    });
    <?php if ($edit_user && $can_edit): ?>
    openEditModal(<?php echo json_encode($edit_user); ?>);
    <?php endif; ?>
});
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>