<?php

$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

session_start();

$db      = (new Database())->getConnection();
date_default_timezone_set('Asia/Manila');
$user_id = $_SESSION['user_id'] ?? 0;
$self    = basename(__FILE__);

// ── Bulk mark read ────────────────────────────────────────────────────────────
if (isset($_POST['bulk_mark_read']) && !empty($_POST['selected_announcements'])) {
    $announcement_ids = array_map('intval', $_POST['selected_announcements']);
    $placeholders     = str_repeat('?,', count($announcement_ids) - 1) . '?';

    $stmt = $db->prepare("
        UPDATE announcement_recipients
        SET is_read = 1, read_at = NOW()
        WHERE announcement_id IN ($placeholders) AND user_id = ? AND is_read = 0
    ");
    $stmt->execute([...$announcement_ids, $user_id]);

    $back_filter = isset($_GET['filter']) ? '?filter=' . htmlspecialchars($_GET['filter']) : '';
    header('Location: ' . $self . $back_filter);
    exit();
}

// ── Single mark read (GET) ────────────────────────────────────────────────────
if (isset($_GET['mark_read']) && is_numeric($_GET['mark_read'])) {
    $stmt = $db->prepare("
        UPDATE announcement_recipients
        SET is_read = 1, read_at = NOW()
        WHERE announcement_id = ? AND user_id = ? AND is_read = 0
    ");
    $stmt->execute([(int)$_GET['mark_read'], $user_id]);

    $back_filter = isset($_GET['filter']) ? '?filter=' . htmlspecialchars($_GET['filter']) : '';
    header('Location: ' . $self . $back_filter);
    exit();
}

// ── Mark all read ─────────────────────────────────────────────────────────────
if (isset($_POST['mark_all_read'])) {
    $db->prepare("
        UPDATE announcement_recipients ar
        JOIN announcements a ON ar.announcement_id = a.id
        SET ar.is_read = 1, ar.read_at = NOW()
        WHERE ar.user_id = ? AND ar.is_read = 0 AND a.is_active = 1
    ")->execute([$user_id]);
    header('Location: ' . $self);
    exit();
}

// ══════════════════════════════════════════════════════════════════════════════
require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebars/sidebar_itsupport.php';

// ── Fetch data ────────────────────────────────────────────────────────────────
$filter = $_GET['filter'] ?? 'all';
if (!in_array($filter, ['all', 'unread', 'read', 'urgent'])) $filter = 'all';

$sql = "
    SELECT
        a.id, a.title, a.content, a.priority, a.category,
        a.created_at, a.expires_at,
        u.first_name, u.last_name,
        ar.is_read, ar.read_at
    FROM announcement_recipients ar
    JOIN announcements a  ON ar.announcement_id = a.id
    LEFT JOIN users u     ON a.created_by = u.id
    WHERE ar.user_id = :uid AND a.is_active = 1
";
if ($filter === 'unread') $sql .= " AND ar.is_read = 0";
if ($filter === 'read')   $sql .= " AND ar.is_read = 1";
if ($filter === 'urgent') $sql .= " AND a.priority = 'Urgent' AND ar.is_read = 0";
$sql .= " ORDER BY ar.is_read ASC, a.created_at DESC";

$stmt = $db->prepare($sql);
$stmt->execute([':uid' => $user_id]);
$announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);

$cnt = function (string $extra) use ($db, $user_id): int {
    $s = $db->prepare("
        SELECT COUNT(*)
        FROM announcement_recipients ar
        JOIN announcements a ON ar.announcement_id = a.id
        WHERE ar.user_id = ? AND a.is_active = 1 $extra
    ");
    $s->execute([$user_id]);
    return (int)$s->fetchColumn();
};
$total_count  = $cnt('');
$unread_count = $cnt('AND ar.is_read = 0');
$read_count   = $cnt('AND ar.is_read = 1');
$urgent_count = $cnt("AND a.priority = 'Urgent' AND ar.is_read = 0");

$priority_cfg = [
    'Low'    => ['badge' => 'bg-slate-100 text-slate-600 border border-slate-200',   'dot' => 'bg-slate-400',  'left_color' => '#94a3b8', 'icon' => 'fa-info-circle'],
    'Normal' => ['badge' => 'bg-blue-50 text-blue-700 border border-blue-200',       'dot' => 'bg-blue-500',   'left_color' => '#3b82f6', 'icon' => 'fa-info-circle'],
    'High'   => ['badge' => 'bg-orange-50 text-orange-700 border border-orange-200', 'dot' => 'bg-orange-500', 'left_color' => '#f97316', 'icon' => 'fa-exclamation-circle'],
    'Urgent' => ['badge' => 'bg-red-50 text-red-700 border border-red-200',          'dot' => 'bg-red-500',    'left_color' => '#ef4444', 'icon' => 'fa-exclamation-triangle'],
];
$cat_icons = [
    'General' => 'fa-bullhorn', 'Maintenance' => 'fa-tools',  'Update'  => 'fa-sync-alt',
    'Policy'  => 'fa-file-alt', 'Emergency'   => 'fa-bolt',   'Other'   => 'fa-tag',
];
?>

<style>
@keyframes dot-pulse {
    0%,100% { opacity:1; transform:scale(1); }
    50%      { opacity:.5; transform:scale(1.5); }
}
.dot-urgent { animation: dot-pulse 1.4s ease-in-out infinite; }

.ann-cb {
    appearance: none;
    width: 20px; height: 20px;
    border: 2px solid #d1d5db;
    border-radius: 5px; cursor: pointer;
    position: relative; flex-shrink: 0;
    transition: all .15s; display: block;
}
.ann-cb:hover:not(:disabled) { border-color: #1e7b4b; background: #f0fdf4; }
.ann-cb:checked               { background: #1e7b4b; border-color: #1e7b4b; }
.ann-cb:checked::after {
    content: '';
    position: absolute;
    left: 4px; top: 1px;
    width: 7px; height: 11px;
    border: 2.5px solid #fff;
    border-top: none; border-left: none;
    transform: rotate(43deg);
}
.ann-cb:disabled { opacity: .35; cursor: not-allowed; }
.ann-cb:indeterminate { background: #1e7b4b; border-color: #1e7b4b; }
.ann-cb:indeterminate::after {
    content: '';
    position: absolute;
    left: 3px; top: 7px;
    width: 10px; height: 2px;
    background: #fff; border-radius: 2px;
}

.expand-row        { display: none; }
.expand-row.open   { display: table-row; }

tr.main-row        { cursor: pointer; transition: background .1s; }
tr.main-row:hover td { background-color: #f8fafc; }
tr.main-row.row-open td { background-color: #f0fdf4 !important; }

.chevron           { transition: transform .2s; }
.row-open .chevron { transform: rotate(180deg); }
</style>

<div class="lg:ml-72 min-h-screen bg-gray-50/70 p-6 md:p-8 lg:p-10">

    <!-- ── Page Header ── -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-8">
        <div>
            <h1 class="text-4xl font-extrabold text-gray-900 tracking-tight">Announcements</h1>
            <p class="text-lg text-gray-400 font-medium mt-1"><?php echo date('l, F d, Y'); ?></p>
        </div>
        <?php if ($unread_count > 0): ?>
        <form method="POST" onsubmit="return confirm('Mark all announcements as read?');">
            <button type="submit" name="mark_all_read"
                    class="inline-flex items-center gap-2 px-6 py-3 bg-[#1e7b4b] hover:bg-[#166239] text-white text-base font-semibold rounded-lg shadow-sm transition-colors whitespace-nowrap">
                <i class="fas fa-check-double"></i>
                Mark All as Read
                <span class="bg-white/20 text-base font-bold px-2.5 py-0.5 rounded-full"><?php echo $unread_count; ?></span>
            </button>
        </form>
        <?php endif; ?>
    </div>

    <!-- ── Stat Cards ── -->
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-8">
        <?php
        $stat_cards = [
            ['label' => 'Total',         'count' => $total_count,  'icon' => 'fa-layer-group',         'iclr' => 'text-blue-500',   'ibg' => 'bg-blue-50'],
            ['label' => 'Unread',        'count' => $unread_count, 'icon' => 'fa-envelope',             'iclr' => 'text-orange-500', 'ibg' => 'bg-orange-50'],
            ['label' => 'Read',          'count' => $read_count,   'icon' => 'fa-envelope-open-text',   'iclr' => 'text-green-500',  'ibg' => 'bg-green-50'],
            ['label' => 'Urgent Unread', 'count' => $urgent_count, 'icon' => 'fa-exclamation-triangle', 'iclr' => 'text-red-500',    'ibg' => 'bg-red-50'],
        ];
        foreach ($stat_cards as $sc):
        ?>
        <div class="bg-white border border-gray-200 rounded-xl p-5 flex items-center gap-4 shadow-sm hover:shadow-md hover:border-gray-300 transition-all">
            <div class="w-14 h-14 rounded-xl <?php echo $sc['ibg']; ?> flex items-center justify-center flex-shrink-0">
                <i class="fas <?php echo $sc['icon']; ?> text-2xl <?php echo $sc['iclr']; ?>"></i>
            </div>
            <div>
                <p class="text-base font-bold uppercase tracking-wide text-gray-400 mb-1"><?php echo $sc['label']; ?></p>
                <p class="text-4xl font-extrabold text-gray-900 leading-none"><?php echo $sc['count']; ?></p>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- ── Filter Tabs ── -->
    <div class="bg-white border border-gray-200 rounded-xl shadow-sm mb-5 overflow-hidden">
        <div class="flex overflow-x-auto border-b border-gray-200">
            <?php
            $tabs = [
                ['key' => 'all',    'label' => 'All',    'count' => $total_count,  'icon' => 'fa-layer-group'],
                ['key' => 'unread', 'label' => 'Unread', 'count' => $unread_count, 'icon' => 'fa-envelope'],
                ['key' => 'read',   'label' => 'Read',   'count' => $read_count,   'icon' => 'fa-envelope-open-text'],
                ['key' => 'urgent', 'label' => 'Urgent', 'count' => $urgent_count, 'icon' => 'fa-exclamation-triangle'],
            ];
            foreach ($tabs as $tab):
                $active = ($filter === $tab['key']);
            ?>
            <a href="<?php echo $self; ?>?filter=<?php echo $tab['key']; ?>"
               class="inline-flex items-center gap-2 px-6 py-4 text-base font-semibold whitespace-nowrap border-b-2 -mb-px transition-colors
                      <?php echo $active ? 'border-[#1e7b4b] text-[#1e7b4b]' : 'border-transparent text-gray-500 hover:text-gray-800 hover:border-gray-300'; ?>">
                <i class="fas <?php echo $tab['icon']; ?>"></i>
                <?php echo $tab['label']; ?>
                <?php if ($tab['count'] > 0): ?>
                <span class="text-base font-bold px-2.5 py-0.5 rounded-full <?php echo $active ? 'bg-[#1e7b4b] text-white' : 'bg-gray-100 text-gray-500'; ?>">
                    <?php echo $tab['count']; ?>
                </span>
                <?php endif; ?>
            </a>
            <?php endforeach; ?>
        </div>
    </div>

    <form method="POST" id="bulkActionForm">

        <!-- ── Bulk Action Bar ── -->
        <div id="bulkActionBar" class="hidden bg-[#1e7b4b] text-white rounded-xl px-6 py-4 mb-4 shadow-lg sticky top-4 z-20">
            <div class="flex items-center justify-between flex-wrap gap-3">
                <div class="flex items-center gap-3 font-bold text-lg">
                    <i class="fas fa-check-circle text-xl"></i>
                    <span><span id="selectedCount">0</span> selected</span>
                </div>
                <div class="flex items-center gap-2">
                    <button type="submit" name="bulk_mark_read"
                            class="inline-flex items-center gap-2 px-5 py-2.5 bg-white text-[#1e7b4b] text-base font-semibold rounded-lg hover:bg-green-50 transition-colors">
                        <i class="fas fa-check-double"></i> Mark as Read
                    </button>
                    <button type="button" onclick="clearSelection()"
                            class="inline-flex items-center gap-2 px-5 py-2.5 bg-white/15 text-white text-base font-semibold rounded-lg hover:bg-white/25 transition-colors">
                        <i class="fas fa-times"></i> Clear
                    </button>
                </div>
            </div>
        </div>

        <?php if (empty($announcements)): ?>
        <div class="bg-white border border-gray-200 rounded-2xl p-16 text-center shadow-sm">
            <div class="w-24 h-24 rounded-full bg-gray-100 flex items-center justify-center mx-auto mb-6">
                <i class="fas fa-inbox text-5xl text-gray-300"></i>
            </div>
            <h3 class="text-2xl font-bold text-gray-700 mb-2">Nothing here</h3>
            <p class="text-lg text-gray-400">
                <?php echo $filter !== 'all' ? 'Try a different filter.' : "You haven't received any announcements yet."; ?>
            </p>
        </div>

        <?php else: ?>

        <!-- ── Table ── -->
        <div class="bg-white border border-gray-200 rounded-xl shadow-sm overflow-hidden">

            <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between bg-gray-50/60">
                <p class="text-base text-gray-500 font-medium">
                    <i class="fas fa-hand-pointer mr-1.5 text-gray-400"></i>
                    Click any row to read the full message
                </p>
                <p class="text-base font-semibold text-gray-500">
                    <?php echo count($announcements); ?> announcement<?php echo count($announcements) !== 1 ? 's' : ''; ?>
                </p>
            </div>

            <div class="overflow-x-auto">
            <table class="w-full border-collapse" style="min-width:900px">
                <thead>
                    <tr class="bg-gray-50 border-b-2 border-gray-200">
                        <th class="w-14 px-6 py-4 text-left">
                            <input type="checkbox" id="selectAll" class="ann-cb">
                        </th>
                        <th class="px-6 py-4 text-left text-base font-bold text-gray-500 uppercase tracking-wide">
                            Title &amp; Sender
                        </th>
                        <th class="px-6 py-4 text-left text-base font-bold text-gray-500 uppercase tracking-wide w-36">
                            Priority
                        </th>
                        <th class="px-6 py-4 text-left text-base font-bold text-gray-500 uppercase tracking-wide w-36">
                            Category
                        </th>
                        <th class="px-6 py-4 text-left text-base font-bold text-gray-500 uppercase tracking-wide w-48">
                            Expiry
                        </th>
                        <th class="px-6 py-4 text-left text-base font-bold text-gray-500 uppercase tracking-wide w-40">
                            Posted
                        </th>
                        <th class="px-6 py-4 text-left text-base font-bold text-gray-500 uppercase tracking-wide w-32">
                            Status
                        </th>
                        <th class="px-6 py-4 text-right text-base font-bold text-gray-500 uppercase tracking-wide w-36">
                            Action
                        </th>
                        <th class="w-10 px-4"></th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-gray-100">
                <?php foreach ($announcements as $ann):
                    $cfg       = $priority_cfg[$ann['priority']] ?? $priority_cfg['Normal'];
                    $is_unread = !(bool)$ann['is_read'];

                    $now_ts     = time();
                    $expires_ts = $ann['expires_at'] ? strtotime($ann['expires_at']) : null;
                    $expired    = $expires_ts && $expires_ts < $now_ts;
                    $expiring   = $expires_ts && !$expired && ($expires_ts - $now_ts) < 7 * 86400;
                    $days_left  = $expires_ts ? max(0, (int)ceil(($expires_ts - $now_ts) / 86400)) : null;

                    $diff = $now_ts - strtotime($ann['created_at']);
                    if      ($diff < 60)     $ago = 'Just now';
                    elseif  ($diff < 3600)   $ago = floor($diff/60)    . 'm ago';
                    elseif  ($diff < 86400)  $ago = floor($diff/3600)  . 'h ago';
                    elseif  ($diff < 604800) $ago = floor($diff/86400) . 'd ago';
                    else                     $ago = date('M d, Y', strtotime($ann['created_at']));

                    if (!$is_unread)
                        $dot = 'w-3 h-3 rounded-full bg-gray-300 inline-block flex-shrink-0';
                    elseif ($ann['priority'] === 'Urgent')
                        $dot = 'w-3 h-3 rounded-full bg-red-500 inline-block flex-shrink-0 dot-urgent';
                    else
                        $dot = 'w-3 h-3 rounded-full inline-block flex-shrink-0 ' . $cfg['dot'];
                ?>

                <!-- Main Row -->
                <tr class="main-row <?php echo $is_unread ? 'bg-white' : 'bg-gray-50/40'; ?>"
                    id="row-<?php echo $ann['id']; ?>"
                    onclick="toggleExpand(<?php echo $ann['id']; ?>, event)">

                    <!-- Checkbox -->
                    <td class="px-6 py-5"
                        style="<?php echo $is_unread ? 'border-left:4px solid ' . $cfg['left_color'] . ';' : 'border-left:4px solid transparent;'; ?>"
                        onclick="event.stopPropagation()">
                        <input type="checkbox"
                               name="selected_announcements[]"
                               value="<?php echo $ann['id']; ?>"
                               class="ann-cb announcement-item-checkbox"
                               <?php echo $ann['is_read'] ? 'disabled' : ''; ?>>
                    </td>

                    <!-- Title & Sender -->
                    <td class="px-6 py-5">
                        <div class="flex items-center gap-3 min-w-0">
                            <span class="<?php echo $dot; ?> flex-shrink-0"></span>
                            <div class="min-w-0">
                                <p class="text-lg font-semibold truncate max-w-sm <?php echo $is_unread ? 'text-gray-900' : 'text-gray-400'; ?>"
                                   title="<?php echo htmlspecialchars($ann['title']); ?>">
                                    <?php echo htmlspecialchars($ann['title']); ?>
                                </p>
                                <p class="text-base text-gray-400 mt-0.5 flex items-center gap-1.5">
                                    <i class="fas fa-user-circle"></i>
                                    <?php echo htmlspecialchars($ann['first_name'] . ' ' . $ann['last_name']); ?>
                                </p>
                            </div>
                        </div>
                    </td>

                    <!-- Priority -->
                    <td class="px-6 py-5">
                        <span class="inline-flex items-center gap-2 px-3 py-2 rounded-full text-base font-semibold <?php echo $cfg['badge']; ?>">
                            <i class="fas <?php echo $cfg['icon']; ?>"></i>
                            <?php echo $ann['priority']; ?>
                        </span>
                    </td>

                    <!-- Category -->
                    <td class="px-6 py-5">
                        <span class="inline-flex items-center gap-2 px-3 py-2 rounded-full text-base font-semibold bg-violet-50 text-violet-700 border border-violet-200">
                            <i class="fas <?php echo $cat_icons[$ann['category']] ?? 'fa-tag'; ?>"></i>
                            <?php echo $ann['category']; ?>
                        </span>
                    </td>

                    <!-- Expiry -->
                    <td class="px-6 py-5">
                        <?php if (!$ann['expires_at']): ?>
                            <span class="text-base text-gray-300 font-medium">No expiry</span>
                        <?php elseif ($expired): ?>
                            <span class="inline-flex items-center gap-2 text-base text-gray-400 italic">
                                <i class="fas fa-ban text-gray-300"></i> Expired
                            </span>
                        <?php elseif ($expiring): ?>
                            <span class="inline-flex items-center gap-2 px-3 py-2 bg-amber-50 border border-amber-200 rounded-lg text-base text-amber-700 font-semibold">
                                <i class="fas fa-hourglass-half"></i>
                                <?php echo $days_left; ?> day<?php echo $days_left !== 1 ? 's' : ''; ?> left
                            </span>
                        <?php else: ?>
                            <span class="inline-flex items-center gap-2 text-base text-green-600 font-medium">
                                <i class="fas fa-calendar-check"></i>
                                <?php echo date('M d, Y', $expires_ts); ?>
                            </span>
                        <?php endif; ?>
                    </td>

                    <!-- Posted -->
                    <td class="px-6 py-5">
                        <p class="text-base font-semibold text-gray-700"><?php echo date('M d, Y', strtotime($ann['created_at'])); ?></p>
                        <p class="text-base text-gray-400 mt-0.5"><?php echo $ago; ?></p>
                    </td>

                    <!-- Status -->
                    <td class="px-6 py-5">
                        <?php if ($is_unread): ?>
                        <span class="inline-flex items-center gap-2 px-3 py-2 rounded-full text-base font-bold bg-orange-50 text-orange-600 border border-orange-200">
                            <span class="w-2.5 h-2.5 rounded-full bg-orange-400 flex-shrink-0"></span>
                            Unread
                        </span>
                        <?php else: ?>
                        <span class="inline-flex items-center gap-2 px-3 py-2 rounded-full text-base font-bold bg-green-50 text-green-700 border border-green-200">
                            <i class="fas fa-check-double"></i>
                            Read
                        </span>
                        <?php endif; ?>
                    </td>

                    <!-- Action -->
                    <td class="px-6 py-5 text-right" onclick="event.stopPropagation()">
                        <?php if ($is_unread): ?>
                        <a href="<?php echo $self; ?>?mark_read=<?php echo $ann['id']; ?>&filter=<?php echo $filter; ?>"
                           class="inline-flex items-center gap-2 px-4 py-2.5 bg-[#1e7b4b] hover:bg-[#166239] text-white text-base font-semibold rounded-lg transition-colors shadow-sm whitespace-nowrap">
                            <i class="fas fa-check"></i> Mark Read
                        </a>
                        <?php else: ?>
                        <span class="text-base text-gray-300">—</span>
                        <?php endif; ?>
                    </td>

                    <!-- Chevron -->
                    <td class="px-4 py-5 text-gray-400">
                        <i class="fas fa-chevron-down text-base chevron"></i>
                    </td>
                </tr>

                <!-- Expand Row -->
                <tr class="expand-row" id="expand-<?php echo $ann['id']; ?>">
                    <td colspan="9" class="px-0 py-0">
                        <div class="bg-slate-50 border-t border-b border-gray-100 px-20 py-6 space-y-4">

                            <!-- Full message -->
                            <div class="bg-white border border-gray-200 rounded-xl px-6 py-5 shadow-sm">
                                <p class="text-base font-bold text-gray-400 uppercase tracking-wider mb-3">
                                    <i class="fas fa-align-left mr-1.5"></i>Full Message
                                </p>
                                <p class="text-lg text-gray-700 leading-relaxed whitespace-pre-line">
                                    <?php echo htmlspecialchars($ann['content']); ?>
                                </p>
                            </div>

                            <!-- Meta pills -->
                            <div class="flex flex-wrap gap-3">

                                <?php if ($ann['expires_at']): ?>
                                    <?php if ($expired): ?>
                                    <span class="inline-flex items-center gap-2 px-4 py-2.5 bg-gray-100 border border-gray-200 rounded-lg text-base text-gray-500 italic">
                                        <i class="fas fa-ban"></i>
                                        Expired on <?php echo date('M d, Y \a\t g:i A', strtotime($ann['expires_at'])); ?>
                                    </span>
                                    <?php elseif ($expiring): ?>
                                    <span class="inline-flex items-center gap-2 px-4 py-2.5 bg-amber-50 border border-amber-200 rounded-lg text-base text-amber-700 font-semibold">
                                        <i class="fas fa-hourglass-half"></i>
                                        Expires in <strong class="mx-1"><?php echo $days_left; ?> day<?php echo $days_left !== 1 ? 's' : ''; ?></strong>
                                        &mdash; <?php echo date('M d, Y \a\t g:i A', $expires_ts); ?>
                                    </span>
                                    <?php else: ?>
                                    <span class="inline-flex items-center gap-2 px-4 py-2.5 bg-green-50 border border-green-200 rounded-lg text-base text-green-700 font-semibold">
                                        <i class="fas fa-calendar-check"></i>
                                        Expires on <?php echo date('M d, Y \a\t g:i A', $expires_ts); ?>
                                    </span>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <?php if ($ann['is_read'] && $ann['read_at']): ?>
                                <span class="inline-flex items-center gap-2 px-4 py-2.5 bg-green-50 border border-green-200 rounded-lg text-base text-green-700 font-semibold">
                                    <i class="fas fa-check-double"></i>
                                    Read on <?php echo date('M d, Y \a\t g:i A', strtotime($ann['read_at'])); ?>
                                </span>
                                <?php endif; ?>

                                <span class="inline-flex items-center gap-2 px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-lg text-base text-gray-600 font-medium">
                                    <i class="far fa-calendar-alt"></i>
                                    Posted <?php echo date('F d, Y \a\t g:i A', strtotime($ann['created_at'])); ?>
                                </span>

                            </div>
                        </div>
                    </td>
                </tr>

                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>

        <?php endif; ?>

    </form>

</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const selectAllCheckbox = document.getElementById('selectAll');
    const itemCheckboxes    = document.querySelectorAll('.announcement-item-checkbox:not([disabled])');
    const bulkActionBar     = document.getElementById('bulkActionBar');
    const selectedCountSpan = document.getElementById('selectedCount');
    const bulkActionForm    = document.getElementById('bulkActionForm');

    if (selectAllCheckbox) {
        selectAllCheckbox.addEventListener('change', function () {
            itemCheckboxes.forEach(cb => { cb.checked = this.checked; });
            updateBulkActionBar();
        });
    }

    itemCheckboxes.forEach(cb => {
        cb.addEventListener('change', function () {
            updateBulkActionBar();
            updateSelectAllCheckbox();
        });
    });

    function updateBulkActionBar() {
        const n = document.querySelectorAll('.announcement-item-checkbox:checked').length;
        selectedCountSpan.textContent = n;
        bulkActionBar.classList.toggle('hidden', n === 0);
    }

    function updateSelectAllCheckbox() {
        if (!selectAllCheckbox) return;
        const checked = document.querySelectorAll('.announcement-item-checkbox:checked').length;
        const total   = itemCheckboxes.length;
        selectAllCheckbox.checked       = checked === total && total > 0;
        selectAllCheckbox.indeterminate = checked > 0 && checked < total;
    }

    window.clearSelection = function () {
        itemCheckboxes.forEach(cb => { cb.checked = false; });
        if (selectAllCheckbox) {
            selectAllCheckbox.checked       = false;
            selectAllCheckbox.indeterminate = false;
        }
        updateBulkActionBar();
    };

    if (bulkActionForm) {
        bulkActionForm.addEventListener('submit', function (e) {
            const n = document.querySelectorAll('.announcement-item-checkbox:checked').length;
            if (n === 0) {
                e.preventDefault();
                alert('Please select at least one announcement');
                return false;
            }
            return confirm(`Mark ${n} announcement(s) as read?`);
        });
    }
});

function toggleExpand(id, event) {
    const expand  = document.getElementById('expand-' + id);
    const mainRow = document.getElementById('row-' + id);
    if (!expand) return;
    const isOpen = expand.classList.contains('open');
    document.querySelectorAll('.expand-row.open').forEach(r => r.classList.remove('open'));
    document.querySelectorAll('tr.main-row.row-open').forEach(r => r.classList.remove('row-open'));
    if (!isOpen) {
        expand.classList.add('open');
        mainRow.classList.add('row-open');
    }
}
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>