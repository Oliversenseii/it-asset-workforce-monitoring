<?php
ob_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebar.php';
require_once $root_path . '/config/database.php';

if(!in_array($_SESSION['user_role'], ['IT Admin', 'IT Support'])) {
    header('Location: Dashboard.php');
    exit();
}

$db = (new Database())->getConnection();
date_default_timezone_set('Asia/Manila');
$current_user_id = $_SESSION['user_id'];

$success_message = '';
$error_message = '';

if($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // CREATE ANNOUNCEMENT
    if(isset($_POST['action']) && $_POST['action'] === 'create') {
        try {
            $title = trim($_POST['title']);
            $content = trim($_POST['content']);
            $priority = $_POST['priority'];
            $category = $_POST['category'];
            $expires_at = !empty($_POST['expires_at']) ? $_POST['expires_at'] : null;
            $send_email = isset($_POST['send_email']) ? 1 : 0;
            $recipient_type = $_POST['recipient_type'];
            
            $stmt = $db->prepare("INSERT INTO announcements (title, content, priority, category, created_by, expires_at, send_email) 
                                  VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$title, $content, $priority, $category, $_SESSION['user_id'], $expires_at, $send_email]);
            $announcement_id = $db->lastInsertId();
            
            $recipients = [];
            if($recipient_type === 'all') {
                $users = $db->query("SELECT id FROM users WHERE id != {$_SESSION['user_id']}")->fetchAll(PDO::FETCH_COLUMN);
                $recipients = $users;
            } elseif($recipient_type === 'role') {
                $role = $_POST['role'];
                $users = $db->prepare("SELECT id FROM users WHERE role = ? AND id != ?");
                $users->execute([$role, $_SESSION['user_id']]);
                $recipients = $users->fetchAll(PDO::FETCH_COLUMN);
            } elseif($recipient_type === 'office') {
                $office = $_POST['office'];
                $users = $db->prepare("SELECT id FROM users WHERE office = ? AND id != ?");
                $users->execute([$office, $_SESSION['user_id']]);
                $recipients = $users->fetchAll(PDO::FETCH_COLUMN);
            } elseif($recipient_type === 'specific') {
                $recipients = $_POST['specific_users'] ?? [];
            }
            
            $stmt = $db->prepare("INSERT INTO announcement_recipients (announcement_id, user_id) VALUES (?, ?)");
            foreach($recipients as $user_id) {
                $stmt->execute([$announcement_id, $user_id]);
            }
            
            $_SESSION['success'] = 'Announcement created successfully and sent to ' . count($recipients) . ' user(s)!';
            header('Location: announcements.php');
            exit();
            
        } catch(Exception $e) {
            $error_message = 'Error creating announcement: ' . $e->getMessage();
        }
    }
    
    if(isset($_POST['action']) && $_POST['action'] === 'delete') {
        try {
            $id = $_POST['id'];
            $stmt = $db->prepare("DELETE FROM announcements WHERE id = ?");
            $stmt->execute([$id]);
            $_SESSION['success'] = 'Announcement deleted successfully!';
            header('Location: announcements.php');
            exit();
        } catch(Exception $e) {
            $error_message = 'Error deleting announcement: ' . $e->getMessage();
        }
    }
    
    if(isset($_POST['action']) && $_POST['action'] === 'toggle_active') {
        try {
            $id = $_POST['id'];
            $stmt = $db->prepare("UPDATE announcements SET is_active = NOT is_active WHERE id = ?");
            $stmt->execute([$id]);
            $_SESSION['success'] = 'Announcement status updated!';
            header('Location: announcements.php');
            exit();
        } catch(Exception $e) {
            $error_message = 'Error updating status: ' . $e->getMessage();
        }
    }
}

$filter = $_GET['filter'] ?? 'all';
$search = $_GET['search'] ?? '';

$sql = "SELECT a.*, 
        u.first_name, u.last_name,
        (SELECT COUNT(*) FROM announcement_recipients WHERE announcement_id = a.id) as total_recipients,
        (SELECT COUNT(*) FROM announcement_recipients WHERE announcement_id = a.id AND is_read = 1) as read_count
        FROM announcements a
        LEFT JOIN users u ON a.created_by = u.id
        WHERE 1=1";

if($filter === 'active') $sql .= " AND a.is_active = 1";
elseif($filter === 'inactive') $sql .= " AND a.is_active = 0";
elseif($filter === 'urgent') $sql .= " AND a.priority = 'Urgent'";

if(!empty($search)) $sql .= " AND (a.title LIKE '%$search%' OR a.content LIKE '%$search%')";

$sql .= " ORDER BY a.created_at DESC";
$announcements = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

$all_users = $db->query("SELECT id, first_name, last_name, email, role, office FROM users WHERE id != {$_SESSION['user_id']} ORDER BY first_name, last_name")->fetchAll(PDO::FETCH_ASSOC);

$stats = [
    'total' => $db->query("SELECT COUNT(*) FROM announcements")->fetchColumn(),
    'active' => $db->query("SELECT COUNT(*) FROM announcements WHERE is_active = 1")->fetchColumn(),
    'urgent' => $db->query("SELECT COUNT(*) FROM announcements WHERE priority = 'Urgent' AND is_active = 1")->fetchColumn(),
];

$success = $_SESSION['success'] ?? '';
unset($_SESSION['success']);
?>

<div class="lg:ml-72 min-h-screen bg-gray-50 p-6 md:p-8 lg:p-10">

    <!-- ══════════════════════ HEADER ══════════════════════ -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-8 pb-6 border-b-2 border-gray-200">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">Announcements</h1>
            <p class="text-lg text-gray-600 mt-1 font-medium">Create and manage system announcements</p>
        </div>
        <button onclick="openCreateModal()"
                class="self-start lg:self-auto px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-[#165c38]">
            <i class="fas fa-plus"></i> Create Announcement
        </button>
    </div>

    <!-- ══════════════════════ ALERTS ══════════════════════ -->
    <?php if($success): ?>
    <div class="mb-6 p-4 bg-emerald-50 border-2 border-emerald-300 text-emerald-800 rounded-xl text-base font-semibold flex items-center gap-3">
        <i class="fas fa-check-circle text-emerald-500 text-xl"></i><?php echo $success; ?>
    </div>
    <?php endif; ?>
    <?php if($error_message): ?>
    <div class="mb-6 p-4 bg-red-50 border-2 border-red-300 text-red-800 rounded-xl text-base font-semibold flex items-center gap-3">
        <i class="fas fa-exclamation-circle text-red-500 text-xl"></i><?php echo $error_message; ?>
    </div>
    <?php endif; ?>

    <!-- ══════════════════════ STATS ══════════════════════ -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-5 mb-8">
        <div class="bg-white p-6 rounded-xl border-2 border-gray-200 shadow-md">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest">Total Announcements</p>
                    <p class="text-xl font-bold text-gray-900 mt-2"><?php echo $stats['total']; ?></p>
                </div>
                <div class="w-14 h-14 bg-blue-100 rounded-full flex items-center justify-center border-2 border-blue-200">
                    <i class="fas fa-bullhorn text-xl text-blue-600"></i>
                </div>
            </div>
        </div>
        <div class="bg-white p-6 rounded-xl border-2 border-emerald-200 shadow-md">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest">Active</p>
                    <p class="text-xl font-bold text-emerald-600 mt-2"><?php echo $stats['active']; ?></p>
                </div>
                <div class="w-14 h-14 bg-emerald-100 rounded-full flex items-center justify-center border-2 border-emerald-200">
                    <i class="fas fa-check-circle text-xl text-emerald-600"></i>
                </div>
            </div>
        </div>
        <div class="bg-white p-6 rounded-xl border-2 border-red-200 shadow-md">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest">Urgent</p>
                    <p class="text-xl font-bold text-red-600 mt-2"><?php echo $stats['urgent']; ?></p>
                </div>
                <div class="w-14 h-14 bg-red-100 rounded-full flex items-center justify-center border-2 border-red-200">
                    <i class="fas fa-exclamation-triangle text-xl text-red-600"></i>
                </div>
            </div>
        </div>
    </div>

    <!-- ══════════════════════ FILTERS ══════════════════════ -->
    <div class="flex flex-wrap items-end gap-4 mb-5">
        <div class="w-[304px]">
            <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Search</label>
            <div class="relative">
                <i class="fas fa-search absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                <input type="text" id="searchInput" placeholder="Search announcements..."
                       value="<?php echo htmlspecialchars($search); ?>"
                       class="w-full pl-10 pr-4 py-2.5 bg-white border-2 border-gray-300 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all hover:border-gray-400">
            </div>
        </div>
        <div class="w-44">
            <label class="block text-base font-bold text-gray-600 mb-1.5 uppercase tracking-wider">Filter by Status</label>
            <div class="relative">
                <select onchange="applyFilter(this.value)"
                        class="w-full px-4 py-2.5 pr-10 bg-white border-2 border-gray-300 rounded-xl text-base font-bold focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all cursor-pointer appearance-none hover:border-gray-400">
                    <option value="all" <?php echo $filter === 'all' ? 'selected' : ''; ?>>All Status</option>
                    <option value="active" <?php echo $filter === 'active' ? 'selected' : ''; ?>>Active Only</option>
                    <option value="inactive" <?php echo $filter === 'inactive' ? 'selected' : ''; ?>>Inactive Only</option>
                    <option value="urgent" <?php echo $filter === 'urgent' ? 'selected' : ''; ?>>Urgent Only</option>
                </select>
                <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-500 text-base pointer-events-none"></i>
            </div>
        </div>
    </div>

    <!-- ══════════════════════ TABLE ══════════════════════ -->
    <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-lg">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr class="bg-gray-100 border-b-2 border-gray-300">
                        <th class="text-center px-4 py-4 text-base font-bold text-gray-600 uppercase tracking-wider w-12">#</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Title</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Priority</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Category</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Recipients</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Status</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Created</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Expires</th>
                        <th class="text-right px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(empty($announcements)): ?>
                    <tr>
                        <td colspan="9" class="px-6 py-16 text-center bg-gray-50">
                            <i class="fas fa-bullhorn text-5xl text-gray-300 mb-4 block"></i>
                            <p class="text-xl font-bold text-gray-700">No announcements found</p>
                            <p class="text-base text-gray-500 mt-1">Create your first announcement to get started!</p>
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php foreach($announcements as $row_num => $announcement): ?>
                        <?php
                        $priority_colors = [
                            'Low'    => 'bg-gray-100 text-gray-700 border-gray-300',
                            'Normal' => 'bg-blue-100 text-blue-800 border-blue-300',
                            'High'   => 'bg-orange-100 text-orange-800 border-orange-300',
                            'Urgent' => 'bg-red-100 text-red-800 border-red-300',
                        ];
                        $priority_color = $priority_colors[$announcement['priority']] ?? $priority_colors['Normal'];
                        $read_percentage = $announcement['total_recipients'] > 0
                            ? round(($announcement['read_count'] / $announcement['total_recipients']) * 100) : 0;
                        ?>
                        <tr class="border-b border-gray-200 hover:bg-blue-50/30 transition-colors">
                            <!-- # -->
                            <td class="px-4 py-4 text-center">
                                <span class="text-base font-bold text-gray-400"><?php echo $row_num + 1; ?></span>
                            </td>
                            <!-- Title -->
                            <td class="px-5 py-4">
                                <div class="font-bold text-gray-900 text-base leading-snug"><?php echo htmlspecialchars($announcement['title']); ?></div>
                                <p class="text-base text-gray-500 mt-0.5 leading-snug"><?php echo htmlspecialchars(substr($announcement['content'], 0, 75)) . (strlen($announcement['content']) > 75 ? '…' : ''); ?></p>
                                <p class="text-base text-gray-400 mt-1">By: <?php echo htmlspecialchars($announcement['first_name'] . ' ' . $announcement['last_name']); ?></p>
                            </td>
                            <!-- Priority -->
                            <td class="px-5 py-4">
                                <span class="px-3 py-1 <?php echo $priority_color; ?> rounded-full text-base font-bold border"><?php echo $announcement['priority']; ?></span>
                            </td>
                            <!-- Category -->
                            <td class="px-5 py-4">
                                <span class="px-3 py-1 bg-purple-100 text-purple-800 border border-purple-300 rounded-full text-base font-bold"><?php echo $announcement['category']; ?></span>
                            </td>
                            <!-- Recipients -->
                            <td class="px-5 py-4">
                                <div class="text-base font-bold text-gray-800"><?php echo $announcement['total_recipients']; ?> users</div>
                                <div class="text-base text-gray-500"><?php echo $announcement['read_count']; ?> read (<?php echo $read_percentage; ?>%)</div>
                            </td>
                            <!-- Status -->
                            <td class="px-5 py-4">
                                <?php if($announcement['is_active']): ?>
                                    <span class="px-3 py-1 bg-emerald-100 text-emerald-800 border border-emerald-300 rounded-full text-base font-bold">Active</span>
                                <?php else: ?>
                                    <span class="px-3 py-1 bg-gray-100 text-gray-600 border border-gray-300 rounded-full text-base font-bold">Inactive</span>
                                <?php endif; ?>
                            </td>
                            <!-- Created -->
                            <td class="px-5 py-4">
                                <div class="text-base font-semibold text-gray-800"><?php echo date('M d, Y', strtotime($announcement['created_at'])); ?></div>
                                <div class="text-base text-gray-500"><?php echo date('g:i A', strtotime($announcement['created_at'])); ?></div>
                            </td>
                            <!-- Expires -->
                            <td class="px-5 py-4">
                                <?php if($announcement['expires_at']): ?>
                                    <div class="text-base font-semibold text-orange-600"><?php echo date('M d, Y', strtotime($announcement['expires_at'])); ?></div>
                                    <div class="text-base text-gray-500"><?php echo date('g:i A', strtotime($announcement['expires_at'])); ?></div>
                                <?php else: ?>
                                    <span class="text-base text-gray-400 italic">No expiry</span>
                                <?php endif; ?>
                            </td>
                            <!-- Actions -->
                            <td class="px-5 py-4 text-right whitespace-nowrap">
                                <button onclick="viewAnnouncement(<?php echo $announcement['id']; ?>)"
                                        class="px-3.5 py-2 bg-blue-500 hover:bg-blue-600 text-white rounded-lg text-base font-bold transition-colors mr-1.5 inline-flex items-center gap-1.5 border border-blue-600 shadow-sm">
                                    <i class="fas fa-eye"></i>VIEW
                                </button>
                                <button onclick="openToggleModal(<?php echo $announcement['id']; ?>, <?php echo $announcement['is_active'] ? 1 : 0; ?>, '<?php echo addslashes(htmlspecialchars($announcement['title'])); ?>')"
                                        class="px-3.5 py-2 bg-amber-400 hover:bg-amber-500 text-gray-900 rounded-lg text-base font-bold transition-colors mr-1.5 inline-flex items-center gap-1.5 border border-amber-500 shadow-sm">
                                    <i class="fas fa-<?php echo $announcement['is_active'] ? 'toggle-on' : 'toggle-off'; ?>"></i><?php echo $announcement['is_active'] ? 'DEACTIVATE' : 'ACTIVATE'; ?>
                                </button>
                                <button onclick="openDeleteModal(<?php echo $announcement['id']; ?>, '<?php echo addslashes(htmlspecialchars($announcement['title'])); ?>')"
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
</div>


<!-- ══════════════════════════════════════════════════════════
     CREATE ANNOUNCEMENT MODAL
══════════════════════════════════════════════════════════ -->
<div id="createModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div id="createModalBox"
         class="bg-white rounded-2xl w-full max-w-2xl max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200 transition-all duration-300">

        <!-- Header -->
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-xl font-bold text-gray-900">Create New Announcement</h3>
                    <p class="text-base text-gray-500 mt-0.5 font-medium">Fill in the details and choose recipients</p>
                </div>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="expandModal('createModalBox')"
                            class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors" title="Expand">
                        <i id="createExpandIcon" class="fas fa-expand-alt text-lg"></i>
                    </button>
                    <button type="button" onclick="closeCreateModal()"
                            class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors" title="Close">
                        <i class="fas fa-times text-lg"></i>
                    </button>
                </div>
            </div>
        </div>

        <form method="POST">
            <input type="hidden" name="action" value="create">
            <div class="p-8 space-y-7">

                <!-- ── Section 1: Details ── -->
                <div>
                    <div class="flex items-center gap-2 mb-5 pb-2 border-b-2 border-gray-200">
                        <span class="w-7 h-7 bg-[#1e7b4b] text-white rounded-full flex items-center justify-center text-base font-bold flex-shrink-0">1</span>
                        <p class="text-base font-bold text-gray-700 uppercase tracking-wider">Announcement Details</p>
                    </div>
                    <div class="space-y-5">
                        <!-- Title -->
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Title <span class="text-red-500">*</span></label>
                            <input type="text" name="title" required maxlength="255"
                                   class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all"
                                   placeholder="e.g. Scheduled System Maintenance on March 1">
                        </div>
                        <!-- Content -->
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">Content <span class="text-red-500">*</span></label>
                            <textarea name="content" required rows="5"
                                      class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all resize-none"
                                      placeholder="Describe the announcement in detail..."></textarea>
                        </div>
                        <!-- Priority & Category -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
                            <div>
                                <label class="block text-base font-bold text-gray-700 mb-2">Priority</label>
                                <select name="priority" required
                                        class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                                    <option value="Normal">Normal</option>
                                    <option value="Low">Low</option>
                                    <option value="High">High</option>
                                    <option value="Urgent">Urgent</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-base font-bold text-gray-700 mb-2">Category</label>
                                <select name="category" required
                                        class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                                    <option value="General">General</option>
                                    <option value="Maintenance">Maintenance</option>
                                    <option value="Update">Update</option>
                                    <option value="Policy">Policy</option>
                                    <option value="Emergency">Emergency</option>
                                    <option value="Other">Other</option>
                                </select>
                            </div>
                        </div>
                        <!-- Expiry -->
                        <div>
                            <label class="block text-base font-bold text-gray-700 mb-2">
                                Expiry Date
                                <span class="text-gray-400 text-base font-normal ml-1">(Optional)</span>
                            </label>
                            <input type="datetime-local" name="expires_at"
                                   class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                        </div>
                    </div>
                </div>

                <div class="border-t-2 border-dashed border-gray-200"></div>

                <!-- ── Section 2: Recipients ── -->
                <div>
                    <div class="flex items-center gap-2 mb-5 pb-2 border-b-2 border-gray-200">
                        <span class="w-7 h-7 bg-[#1e7b4b] text-white rounded-full flex items-center justify-center text-base font-bold flex-shrink-0">2</span>
                        <p class="text-base font-bold text-gray-700 uppercase tracking-wider">Select Recipients <span class="text-red-500">*</span></p>
                    </div>

                    <!-- Recipient type cards -->
                    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-5">
                        <label class="recipient-card cursor-pointer" data-value="all">
                            <input type="radio" name="recipient_type" value="all" checked class="sr-only">
                            <div class="recipient-card-inner flex flex-col items-center gap-2 p-4 border-2 border-[#1e7b4b] bg-emerald-50 rounded-xl transition-all text-center">
                                <div class="w-11 h-11 rounded-full bg-blue-100 border-2 border-blue-200 flex items-center justify-center">
                                    <i class="fas fa-globe text-blue-600 text-lg"></i>
                                </div>
                                <div>
                                    <p class="text-base font-bold text-gray-800 uppercase tracking-wide">All Users</p>
                                    <p class="text-base text-gray-500 mt-0.5">Everyone</p>
                                </div>
                            </div>
                        </label>
                        <label class="recipient-card cursor-pointer" data-value="role">
                            <input type="radio" name="recipient_type" value="role" class="sr-only">
                            <div class="recipient-card-inner flex flex-col items-center gap-2 p-4 border-2 border-gray-200 bg-white rounded-xl transition-all text-center hover:border-[#1e7b4b] hover:bg-emerald-50">
                                <div class="w-11 h-11 rounded-full bg-purple-100 border-2 border-purple-200 flex items-center justify-center">
                                    <i class="fas fa-user-tag text-purple-600 text-lg"></i>
                                </div>
                                <div>
                                    <p class="text-base font-bold text-gray-800 uppercase tracking-wide">By Role</p>
                                    <p class="text-base text-gray-500 mt-0.5">Filter by role</p>
                                </div>
                            </div>
                        </label>
                        <label class="recipient-card cursor-pointer" data-value="office">
                            <input type="radio" name="recipient_type" value="office" class="sr-only">
                            <div class="recipient-card-inner flex flex-col items-center gap-2 p-4 border-2 border-gray-200 bg-white rounded-xl transition-all text-center hover:border-[#1e7b4b] hover:bg-emerald-50">
                                <div class="w-11 h-11 rounded-full bg-orange-100 border-2 border-orange-200 flex items-center justify-center">
                                    <i class="fas fa-building text-orange-600 text-lg"></i>
                                </div>
                                <div>
                                    <p class="text-base font-bold text-gray-800 uppercase tracking-wide">By Office</p>
                                    <p class="text-base text-gray-500 mt-0.5">Filter by office</p>
                                </div>
                            </div>
                        </label>
                        <label class="recipient-card cursor-pointer" data-value="specific">
                            <input type="radio" name="recipient_type" value="specific" class="sr-only">
                            <div class="recipient-card-inner flex flex-col items-center gap-2 p-4 border-2 border-gray-200 bg-white rounded-xl transition-all text-center hover:border-[#1e7b4b] hover:bg-emerald-50">
                                <div class="w-11 h-11 rounded-full bg-teal-100 border-2 border-teal-200 flex items-center justify-center">
                                    <i class="fas fa-user-check text-teal-600 text-lg"></i>
                                </div>
                                <div>
                                    <p class="text-base font-bold text-gray-800 uppercase tracking-wide">Specific</p>
                                    <p class="text-base text-gray-500 mt-0.5">Pick manually</p>
                                </div>
                            </div>
                        </label>
                    </div>

                    <!-- All Users panel -->
                    <div id="detailAll" class="rounded-xl border-2 border-blue-200 bg-blue-50 p-5">
                        <p class="text-base font-bold text-gray-800 mb-2 flex items-center gap-2">
                            <i class="fas fa-globe text-blue-500"></i>All Users
                        </p>
                        <p class="text-base text-blue-700 font-medium">
                            This announcement will be sent to <strong>all registered users</strong> in the system, excluding yourself.
                        </p>
                    </div>

                    <!-- By Role panel -->
                    <div id="detailRole" class="hidden rounded-xl border-2 border-purple-200 bg-purple-50 p-5">
                        <p class="text-base font-bold text-gray-800 mb-3 flex items-center gap-2">
                            <i class="fas fa-user-tag text-purple-500"></i>By Role
                        </p>
                        <select name="role"
                                class="w-full px-4 py-3 border-2 border-purple-200 bg-white rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                            <option value="IT Admin">IT Admin</option>
                            <option value="IT Support">IT Support</option>
                            <option value="Team Leader">Team Leader</option>
                            <option value="Virtual Assistant">Virtual Assistant</option>
                            <option value="Human Resources">Human Resources</option>
                            <option value="Payroll">Payroll</option>
                        </select>
                        <p class="text-base text-purple-600 mt-2 font-medium">
                            <i class="fas fa-info-circle mr-1"></i>Only users with the selected role will receive this.
                        </p>
                    </div>

                    <!-- By Office panel -->
                    <div id="detailOffice" class="hidden rounded-xl border-2 border-orange-200 bg-orange-50 p-5">
                        <p class="text-base font-bold text-gray-800 mb-3 flex items-center gap-2">
                            <i class="fas fa-building text-orange-500"></i>By Office
                        </p>
                        <select name="office"
                                class="w-full px-4 py-3 border-2 border-orange-200 bg-white rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                            <option value="Camerino">Camerino</option>
                            <option value="Guevarra">Guevarra</option>
                        </select>
                        <p class="text-base text-orange-600 mt-2 font-medium">
                            <i class="fas fa-info-circle mr-1"></i>Only users in the selected office will receive this.
                        </p>
                    </div>

                    <!-- Specific Users panel -->
                    <div id="detailSpecific" class="hidden rounded-xl border-2 border-teal-200 bg-teal-50 p-5">
                        <p class="text-base font-bold text-gray-800 mb-3 flex items-center gap-2">
                            <i class="fas fa-user-check text-teal-500"></i>Specific Users
                        </p>
                        <div class="relative mb-3">
                            <i class="fas fa-search absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                            <input type="text" id="userSearchInput" placeholder="Search by name..."
                                   oninput="filterUsers(this.value)"
                                   class="w-full pl-10 pr-4 py-3 border-2 border-teal-200 bg-white rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
                        </div>
                        <div id="userList" class="border-2 border-teal-200 bg-white rounded-xl max-h-52 overflow-y-auto divide-y divide-gray-100">
                            <?php foreach($all_users as $user): ?>
                            <label class="user-item flex items-center gap-3 px-4 py-3 hover:bg-emerald-50 cursor-pointer transition-colors"
                                   data-name="<?php echo strtolower(htmlspecialchars($user['first_name'] . ' ' . $user['last_name'])); ?>">
                                <input type="checkbox" name="specific_users[]" value="<?php echo $user['id']; ?>" class="w-5 h-5 accent-[#1e7b4b] flex-shrink-0">
                                <div class="flex-1 min-w-0">
                                    <p class="text-base font-semibold text-gray-800 truncate">
                                        <?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?>
                                    </p>
                                    <div class="flex items-center gap-1.5 mt-0.5 flex-wrap">
                                        <span class="text-base px-2 py-1 bg-purple-100 text-purple-700 rounded-full font-medium border border-purple-200"><?php echo htmlspecialchars($user['role']); ?></span>
                                        <span class="text-base px-2 py-1 bg-orange-100 text-orange-700 rounded-full font-medium border border-orange-200"><?php echo htmlspecialchars($user['office']); ?></span>
                                    </div>
                                </div>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <div class="flex items-center justify-between mt-2">
                            <p class="text-base text-teal-600 font-medium"><i class="fas fa-info-circle mr-1"></i>Check users who should receive this.</p>
                            <button type="button" onclick="selectAllUsers()" class="text-base font-bold text-[#1e7b4b] hover:underline">Select All</button>
                        </div>
                    </div>
                </div>

                <div class="border-t-2 border-dashed border-gray-200"></div>

                <!-- ── Section 3: Notifications ── -->
                <div>
                    <div class="flex items-center gap-2 mb-5 pb-2 border-b-2 border-gray-200">
                        <span class="w-7 h-7 bg-[#1e7b4b] text-white rounded-full flex items-center justify-center text-base font-bold flex-shrink-0">3</span>
                        <p class="text-base font-bold text-gray-700 uppercase tracking-wider">Notification Options</p>
                    </div>
                    <label class="flex items-start gap-3 p-4 border-2 border-gray-200 rounded-xl cursor-pointer hover:bg-emerald-50 hover:border-[#1e7b4b] transition-all group">
                        <input type="checkbox" name="send_email" value="1" class="w-5 h-5 accent-[#1e7b4b] mt-0.5 flex-shrink-0">
                        <div>
                            <p class="text-base font-bold text-gray-800 group-hover:text-[#1e7b4b] transition-colors">
                                <i class="fas fa-envelope text-[#1e7b4b] mr-2"></i>Send Email Notification
                            </p>
                            <p class="text-base text-gray-500 mt-1 font-medium">Recipients will also receive an email copy of this announcement.</p>
                        </div>
                    </label>
                </div>

            </div>

            <!-- Footer -->
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white sticky bottom-0">
                <button type="button" onclick="closeCreateModal()"
                        class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">
                    Cancel
                </button>
                <button type="submit"
                        class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-[#165c38]">
                    <i class="fas fa-paper-plane"></i> Create & Send
                </button>
            </div>
        </form>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     VIEW ANNOUNCEMENT MODAL
══════════════════════════════════════════════════════════ -->
<div id="viewModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div id="viewModalBox"
         class="bg-white rounded-2xl w-full max-w-2xl max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200 transition-all duration-300">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-blue-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <h3 class="text-xl font-bold text-gray-900">Announcement Details</h3>
                <div class="flex items-center gap-2">
                    <button onclick="expandModal('viewModalBox')" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors" title="Expand">
                        <i id="viewExpandIcon" class="fas fa-expand-alt text-lg"></i>
                    </button>
                    <button onclick="closeViewModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors" title="Close">
                        <i class="fas fa-times text-lg"></i>
                    </button>
                </div>
            </div>
        </div>
        <div id="viewModalContent" class="p-8"></div>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     TOGGLE ACTIVE MODAL
══════════════════════════════════════════════════════════ -->
<div id="toggleModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white">
            <h3 class="text-xl font-bold text-gray-900" id="toggleModalHeading">Deactivate Announcement</h3>
        </div>
        <div class="p-8 text-center">
            <div id="toggleModalIcon" class="w-20 h-20 bg-amber-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-amber-200">
                <i class="fas fa-toggle-off text-xl text-amber-600"></i>
            </div>
            <p class="text-base text-gray-600 mb-2 font-medium">You are about to change the status of:</p>
            <p class="text-lg font-extrabold text-gray-900 mb-4 bg-gray-50 p-3 rounded-xl border-2 border-gray-200" id="toggleAnnouncementTitle"></p>
            <p class="text-base text-gray-600 bg-amber-50 p-3 rounded-xl border-2 border-amber-200 font-medium" id="toggleModalNote"></p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white">
            <button type="button" onclick="closeToggleModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <form method="POST" class="inline">
                <input type="hidden" name="action" value="toggle_active">
                <input type="hidden" name="id" id="toggleAnnouncementId">
                <button type="submit" id="toggleConfirmBtn"
                        class="px-6 py-3 bg-amber-400 text-gray-900 rounded-xl text-base font-bold hover:bg-amber-500 transition-colors border-2 border-amber-500">
                    Confirm
                </button>
            </form>
        </div>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     DELETE MODAL
══════════════════════════════════════════════════════════ -->
<div id="deleteModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <h3 class="text-xl font-bold text-gray-900">Delete Announcement</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200">
                <i class="fas fa-trash text-xl text-rose-600"></i>
            </div>
            <p class="text-xl font-bold text-gray-900 mb-2">Are you sure?</p>
            <p class="text-base text-gray-600 mb-3 font-medium">You are about to permanently delete:</p>
            <p class="text-lg font-extrabold text-gray-900 mb-4 bg-gray-50 p-3 rounded-xl border-2 border-gray-200" id="deleteAnnouncementTitle"></p>
            <p class="text-base text-gray-600 bg-rose-50 p-3 rounded-xl border-2 border-rose-200 font-medium">
                <i class="fas fa-exclamation-triangle text-rose-600 mr-2"></i>
                This action cannot be undone. All recipients and read statuses will also be deleted.
            </p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button type="button" onclick="closeDeleteModal()" class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">Cancel</button>
            <form method="POST" class="inline">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" id="deleteAnnouncementId">
                <button type="submit" class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 transition-colors border-2 border-rose-700">
                    <i class="fas fa-trash mr-2"></i>Delete Permanently
                </button>
            </form>
        </div>
    </div>
</div>


<script>
// ── Expand state tracker ──────────────────────────────────────
const expandState = { createModalBox: false, viewModalBox: false };

function expandModal(boxId) {
    const box  = document.getElementById(boxId);
    const icon = document.getElementById(boxId === 'createModalBox' ? 'createExpandIcon' : 'viewExpandIcon');
    expandState[boxId] = !expandState[boxId];

    if (expandState[boxId]) {
        box.classList.remove('max-w-2xl');
        box.classList.add('max-w-4xl');
        icon.classList.replace('fa-expand-alt', 'fa-compress-alt');
    } else {
        box.classList.remove('max-w-4xl');
        box.classList.add('max-w-2xl');
        icon.classList.replace('fa-compress-alt', 'fa-expand-alt');
    }
}

// ── Modal open/close ──────────────────────────────────────────
function openCreateModal() {
    document.getElementById('createModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeCreateModal() {
    if (expandState['createModalBox']) {
        const box = document.getElementById('createModalBox');
        box.classList.remove('max-w-4xl');
        box.classList.add('max-w-2xl');
        document.getElementById('createExpandIcon').classList.replace('fa-compress-alt','fa-expand-alt');
        expandState['createModalBox'] = false;
    }
    document.getElementById('createModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

function viewAnnouncement(id) {
    fetch(`get_announcement_details.php?id=${id}`)
        .then(r => r.text())
        .then(html => {
            document.getElementById('viewModalContent').innerHTML = html;
            document.getElementById('viewModal').classList.remove('hidden');
            document.body.style.overflow = 'hidden';
        });
}
function closeViewModal() {
    if (expandState['viewModalBox']) {
        const box = document.getElementById('viewModalBox');
        box.classList.remove('max-w-4xl');
        box.classList.add('max-w-2xl');
        document.getElementById('viewExpandIcon').classList.replace('fa-compress-alt','fa-expand-alt');
        expandState['viewModalBox'] = false;
    }
    document.getElementById('viewModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

// ── Recipient card selection ──────────────────────────────────
function updateRecipientFields(type) {
    document.querySelectorAll('.recipient-card').forEach(card => {
        const inner = card.querySelector('.recipient-card-inner');
        inner.classList.remove('border-[#1e7b4b]', 'bg-emerald-50');
        inner.classList.add('border-gray-200', 'bg-white');
    });
    const active = document.querySelector(`.recipient-card[data-value="${type}"]`);
    if (active) {
        const inner = active.querySelector('.recipient-card-inner');
        inner.classList.add('border-[#1e7b4b]', 'bg-emerald-50');
        inner.classList.remove('border-gray-200', 'bg-white');
    }
    ['detailAll','detailRole','detailOffice','detailSpecific'].forEach(id =>
        document.getElementById(id).classList.add('hidden'));
    const map = { all:'detailAll', role:'detailRole', office:'detailOffice', specific:'detailSpecific' };
    if (map[type]) document.getElementById(map[type]).classList.remove('hidden');
}

document.addEventListener('DOMContentLoaded', function () {
    updateRecipientFields('all');
    document.querySelectorAll('.recipient-card').forEach(card => {
        card.addEventListener('click', function () {
            const radio = this.querySelector('input[type=radio]');
            radio.checked = true;
            updateRecipientFields(radio.value);
        });
    });
});

// ── User list search / select all ────────────────────────────
function filterUsers(query) {
    const q = query.toLowerCase();
    document.querySelectorAll('.user-item').forEach(item => {
        item.style.display = (item.dataset.name || '').includes(q) ? '' : 'none';
    });
}
function selectAllUsers() {
    document.querySelectorAll('#userList input[type=checkbox]').forEach(cb => cb.checked = true);
}

// ── Filter / Search ───────────────────────────────────────────
function applyFilter(filter) {
    const url = new URL(window.location.href);
    url.searchParams.set('filter', filter);
    window.location.href = url.toString();
}
let searchTimeout;
const searchInput = document.getElementById('searchInput');
if (searchInput) {
    searchInput.addEventListener('input', function () {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(() => {
            const url = new URL(window.location.href);
            if (this.value.trim()) url.searchParams.set('search', this.value.trim());
            else url.searchParams.delete('search');
            window.location.href = url.toString();
        }, 500);
    });
}

// ── Toggle modal ──────────────────────────────────────────────
function openToggleModal(id, isActive, title) {
    document.getElementById('toggleAnnouncementId').value = id;
    document.getElementById('toggleAnnouncementTitle').textContent = title;
    const heading    = document.getElementById('toggleModalHeading');
    const note       = document.getElementById('toggleModalNote');
    const iconBox    = document.getElementById('toggleModalIcon');
    const confirmBtn = document.getElementById('toggleConfirmBtn');
    if (isActive) {
        heading.textContent = 'Deactivate Announcement';
        note.innerHTML = '<i class="fas fa-eye-slash text-amber-600 mr-2"></i>This announcement will be hidden from all users.';
        iconBox.className = 'w-20 h-20 bg-amber-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-amber-200';
        iconBox.innerHTML = '<i class="fas fa-toggle-off text-xl text-amber-600"></i>';
        confirmBtn.textContent = 'Deactivate';
    } else {
        heading.textContent = 'Activate Announcement';
        note.innerHTML = '<i class="fas fa-eye text-emerald-600 mr-2"></i>This announcement will become visible to all recipients.';
        iconBox.className = 'w-20 h-20 bg-emerald-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-emerald-200';
        iconBox.innerHTML = '<i class="fas fa-toggle-on text-xl text-emerald-600"></i>';
        confirmBtn.textContent = 'Activate';
    }
    document.getElementById('toggleModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeToggleModal() {
    document.getElementById('toggleModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

// ── Delete modal ──────────────────────────────────────────────
function openDeleteModal(id, title) {
    document.getElementById('deleteAnnouncementId').value = id;
    document.getElementById('deleteAnnouncementTitle').textContent = title;
    document.getElementById('deleteModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeDeleteModal() {
    document.getElementById('deleteModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

// ── Keyboard / backdrop close ─────────────────────────────────
document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        closeCreateModal(); closeViewModal(); closeToggleModal(); closeDeleteModal();
    }
});
window.addEventListener('click', e => {
    if (e.target.classList.contains('fixed')) {
        closeCreateModal(); closeViewModal(); closeToggleModal(); closeDeleteModal();
    }
});
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>