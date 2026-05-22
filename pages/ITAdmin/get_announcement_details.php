<?php
require_once __DIR__ . '/../../config/database.php';
session_start();

$db = (new Database())->getConnection();
$id = $_GET['id'] ?? 0;

$stmt = $db->prepare("
    SELECT a.*, 
    u.first_name, u.last_name,
    (SELECT COUNT(*) FROM announcement_recipients WHERE announcement_id = a.id) as total_recipients,
    (SELECT COUNT(*) FROM announcement_recipients WHERE announcement_id = a.id AND is_read = 1) as read_count
    FROM announcements a
    LEFT JOIN users u ON a.created_by = u.id
    WHERE a.id = ?
");
$stmt->execute([$id]);
$announcement = $stmt->fetch(PDO::FETCH_ASSOC);

if(!$announcement) {
    echo '<p class="text-red-600">Announcement not found.</p>';
    exit;
}

// Get recipients
$stmt = $db->prepare("
    SELECT u.first_name, u.last_name, u.email, u.role, u.office, ar.is_read, ar.read_at
    FROM announcement_recipients ar
    JOIN users u ON ar.user_id = u.id
    WHERE ar.announcement_id = ?
    ORDER BY u.first_name, u.last_name
");
$stmt->execute([$id]);
$recipients = $stmt->fetchAll(PDO::FETCH_ASSOC);

$priority_colors = [
    'Low' => ['bg' => 'bg-gray-50', 'text' => 'text-gray-600', 'border' => 'border-gray-300'],
    'Normal' => ['bg' => 'bg-blue-50', 'text' => 'text-blue-600', 'border' => 'border-blue-300'],
    'High' => ['bg' => 'bg-orange-50', 'text' => 'text-orange-600', 'border' => 'border-orange-300'],
    'Urgent' => ['bg' => 'bg-red-50', 'text' => 'text-red-600', 'border' => 'border-red-300'],
];
$colors = $priority_colors[$announcement['priority']];
$read_percentage = $announcement['total_recipients'] > 0 ? round(($announcement['read_count'] / $announcement['total_recipients']) * 100) : 0;
?>

<div class="space-y-6">
    <!-- Header Info -->
    <div>
        <div class="flex items-center gap-3 mb-3">
            <h3 class="text-2xl font-bold text-gray-900"><?php echo htmlspecialchars($announcement['title']); ?></h3>
            <span class="px-3 py-1 <?php echo $colors['bg']; ?> <?php echo $colors['text']; ?> rounded-full text-sm font-bold border <?php echo $colors['border']; ?>">
                <?php echo $announcement['priority']; ?>
            </span>
            <span class="px-3 py-1 bg-purple-50 text-purple-600 rounded-full text-sm font-bold border border-purple-300">
                <?php echo $announcement['category']; ?>
            </span>
        </div>
        <p class="text-gray-600 text-sm">
            Created by <strong><?php echo htmlspecialchars($announcement['first_name'] . ' ' . $announcement['last_name']); ?></strong> on 
            <?php echo date('F d, Y \a\t g:i A', strtotime($announcement['created_at'])); ?>
        </p>
        <?php if($announcement['expires_at']): ?>
        <p class="text-gray-600 text-sm mt-1">
            <i class="fas fa-clock mr-2"></i>
            Expires on <?php echo date('F d, Y \a\t g:i A', strtotime($announcement['expires_at'])); ?>
        </p>
        <?php endif; ?>
    </div>

    <!-- Content -->
    <div class="bg-gray-50 rounded-lg p-5 border-2 border-gray-200">
        <p class="text-gray-800 whitespace-pre-line"><?php echo htmlspecialchars($announcement['content']); ?></p>
    </div>

    <!-- Stats -->
    <div class="grid grid-cols-2 gap-4">
        <div class="bg-blue-50 rounded-lg p-4 border-2 border-blue-200">
            <p class="text-sm text-blue-600 font-semibold mb-1">Total Recipients</p>
            <p class="text-3xl font-bold text-blue-700"><?php echo $announcement['total_recipients']; ?></p>
        </div>
        <div class="bg-green-50 rounded-lg p-4 border-2 border-green-200">
            <p class="text-sm text-green-600 font-semibold mb-1">Read</p>
            <p class="text-3xl font-bold text-green-700"><?php echo $announcement['read_count']; ?> (<?php echo $read_percentage; ?>%)</p>
        </div>
    </div>

    <!-- Read Progress -->
    <div>
        <p class="text-sm font-bold text-gray-700 mb-2">Read Progress</p>
        <div class="w-full h-3 bg-gray-200 rounded-full overflow-hidden">
            <div class="h-full bg-green-500 transition-all" style="width: <?php echo $read_percentage; ?>%"></div>
        </div>
    </div>

    <!-- Recipients List -->
    <div>
        <p class="text-sm font-bold text-gray-700 mb-3">Recipients (<?php echo count($recipients); ?>)</p>
        <div class="border-2 border-gray-200 rounded-lg max-h-80 overflow-y-auto">
            <table class="w-full">
                <thead class="bg-gray-50 sticky top-0">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-bold text-gray-600 uppercase">Name</th>
                        <th class="px-4 py-3 text-left text-xs font-bold text-gray-600 uppercase">Role</th>
                        <th class="px-4 py-3 text-left text-xs font-bold text-gray-600 uppercase">Office</th>
                        <th class="px-4 py-3 text-center text-xs font-bold text-gray-600 uppercase">Status</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200">
                    <?php foreach($recipients as $recipient): ?>
                    <tr class="hover:bg-gray-50">
                        <td class="px-4 py-3">
                            <p class="font-semibold text-gray-900"><?php echo htmlspecialchars($recipient['first_name'] . ' ' . $recipient['last_name']); ?></p>
                            <p class="text-xs text-gray-500"><?php echo htmlspecialchars($recipient['email']); ?></p>
                        </td>
                        <td class="px-4 py-3 text-sm text-gray-700"><?php echo $recipient['role']; ?></td>
                        <td class="px-4 py-3 text-sm text-gray-700"><?php echo $recipient['office']; ?></td>
                        <td class="px-4 py-3 text-center">
                            <?php if($recipient['is_read']): ?>
                                <span class="inline-flex items-center gap-1 px-3 py-1 bg-green-50 text-green-700 rounded-full text-xs font-bold border border-green-300">
                                    <i class="fas fa-check-circle"></i> Read
                                </span>
                                <p class="text-xs text-gray-500 mt-1"><?php echo date('M d, g:i A', strtotime($recipient['read_at'])); ?></p>
                            <?php else: ?>
                                <span class="inline-flex items-center gap-1 px-3 py-1 bg-gray-100 text-gray-600 rounded-full text-xs font-bold border border-gray-300">
                                    <i class="fas fa-clock"></i> Unread
                                </span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>