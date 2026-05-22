<?php
// Notification Bell Component
// Include this in pages where you want to show the notification bell

if(!isset($db)) {
    require_once __DIR__ . '/../config/database.php';
    $db = (new Database())->getConnection();
}

// Get unread announcement count for current user
$stmt = $db->prepare("
    SELECT COUNT(*) 
    FROM announcement_recipients ar 
    JOIN announcements a ON ar.announcement_id = a.id 
    WHERE ar.user_id = ? AND ar.is_read = 0 AND a.is_active = 1
");
$stmt->execute([$_SESSION['user_id']]);
$unread_count = $stmt->fetchColumn();

// Get recent unread announcements (for dropdown preview)
$stmt = $db->prepare("
    SELECT a.id, a.title, a.priority, a.created_at,
           u.first_name, u.last_name
    FROM announcement_recipients ar
    JOIN announcements a ON ar.announcement_id = a.id
    LEFT JOIN users u ON a.created_by = u.id
    WHERE ar.user_id = ? AND ar.is_read = 0 AND a.is_active = 1
    ORDER BY a.created_at DESC
    LIMIT 5
");
$stmt->execute([$_SESSION['user_id']]);
$recent_announcements = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<!-- Notification Bell Component -->
<div class="relative" id="notificationBell">
    <button onclick="toggleNotificationDropdown()" 
            class="relative p-3 rounded-xl hover:bg-gray-100 transition-colors <?php echo $unread_count > 0 ? 'text-red-600' : 'text-gray-600'; ?>">
        <i class="fas fa-bell text-2xl <?php echo $unread_count > 0 ? 'animate-wiggle' : ''; ?>"></i>
        <?php if($unread_count > 0): ?>
        <span class="absolute -top-1 -right-1 w-6 h-6 bg-red-500 text-white text-xs font-bold rounded-full flex items-center justify-center border-2 border-white animate-pulse">
            <?php echo $unread_count > 99 ? '99+' : $unread_count; ?>
        </span>
        <?php endif; ?>
    </button>

    <!-- Dropdown -->
    <div id="notificationDropdown" class="hidden absolute right-0 mt-2 w-96 bg-white rounded-xl shadow-2xl border-2 border-gray-200 z-50 max-h-[600px] overflow-hidden">
        <div class="p-4 border-b-2 border-gray-200 bg-gray-50 rounded-t-xl">
            <div class="flex items-center justify-between">
                <h3 class="text-lg font-bold text-gray-900">
                    <i class="fas fa-bell mr-2 text-[#1e7b4b]"></i>
                    Announcements
                </h3>
                <?php if($unread_count > 0): ?>
                <span class="px-3 py-1 bg-red-500 text-white rounded-full text-xs font-bold">
                    <?php echo $unread_count; ?> New
                </span>
                <?php endif; ?>
            </div>
        </div>

        <div class="overflow-y-auto max-h-[400px]">
            <?php if(empty($recent_announcements)): ?>
            <div class="p-8 text-center">
                <i class="fas fa-inbox text-4xl text-gray-300 mb-3"></i>
                <p class="text-gray-500 font-medium">No new announcements</p>
            </div>
            <?php else: ?>
                <?php foreach($recent_announcements as $announcement): ?>
                <?php
                $priority_colors = [
                    'Low' => 'text-gray-600',
                    'Normal' => 'text-blue-600',
                    'High' => 'text-orange-600',
                    'Urgent' => 'text-red-600',
                ];
                $color = $priority_colors[$announcement['priority']];
                ?>
                <a href="my_announcements.php?mark_read=<?php echo $announcement['id']; ?>" 
                   class="block p-4 hover:bg-gray-50 border-b border-gray-100 transition-colors">
                    <div class="flex items-start gap-3">
                        <div class="w-10 h-10 bg-red-50 rounded-full flex items-center justify-center flex-shrink-0">
                            <i class="fas fa-circle text-red-500 text-xs"></i>
                        </div>
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center gap-2 mb-1">
                                <p class="font-bold text-gray-900 truncate"><?php echo htmlspecialchars($announcement['title']); ?></p>
                                <span class="px-2 py-0.5 bg-gray-100 <?php echo $color; ?> rounded text-xs font-bold flex-shrink-0">
                                    <?php echo $announcement['priority']; ?>
                                </span>
                            </div>
                            <p class="text-xs text-gray-500">
                                From <?php echo htmlspecialchars($announcement['first_name'] . ' ' . $announcement['last_name']); ?>
                            </p>
                            <p class="text-xs text-gray-400 mt-1">
                                <i class="fas fa-clock mr-1"></i>
                                <?php
                                $time_ago = time() - strtotime($announcement['created_at']);
                                if($time_ago < 60) echo 'Just now';
                                elseif($time_ago < 3600) echo floor($time_ago / 60) . ' minutes ago';
                                elseif($time_ago < 86400) echo floor($time_ago / 3600) . ' hours ago';
                                else echo floor($time_ago / 86400) . ' days ago';
                                ?>
                            </p>
                        </div>
                    </div>
                </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="p-4 border-t-2 border-gray-200 bg-gray-50 rounded-b-xl">
            <a href="my_announcements.php" 
               class="block text-center py-2 bg-[#1e7b4b] text-white rounded-lg hover:bg-[#166239] transition-colors font-bold">
                View All Announcements
                <?php if($unread_count > 0): ?>
                <span class="ml-2 px-2 py-0.5 bg-white text-[#1e7b4b] rounded-full text-xs">
                    <?php echo $unread_count; ?>
                </span>
                <?php endif; ?>
            </a>
        </div>
    </div>
</div>

<style>
@keyframes wiggle {
    0%, 100% { transform: rotate(0deg); }
    25% { transform: rotate(-15deg); }
    75% { transform: rotate(15deg); }
}

.animate-wiggle {
    animation: wiggle 1s ease-in-out infinite;
}
</style>

<script>
function toggleNotificationDropdown() {
    const dropdown = document.getElementById('notificationDropdown');
    dropdown.classList.toggle('hidden');
}

// Close dropdown when clicking outside
document.addEventListener('click', function(event) {
    const bell = document.getElementById('notificationBell');
    const dropdown = document.getElementById('notificationDropdown');
    
    if(bell && !bell.contains(event.target)) {
        dropdown.classList.add('hidden');
    }
});
</script>