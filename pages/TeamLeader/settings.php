<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

$db = (new Database())->getConnection();
$user_id = $_SESSION['user_id'];

$section_to_open = $_SESSION['section_to_open'] ?? '';
unset($_SESSION['section_to_open']);

$errors  = [];
$success = '';

// PRESET COLOR THEMES
$color_themes = [
    'default' => [
        'name' => 'Classic Green', 'icon' => 'fa-leaf',
        'bg' => '#ffffff', 'text' => '#374151',
        'active_bg' => '#e8f5e9', 'active_text' => '#1e7b4b',
        'preview_bg' => 'bg-white', 'preview_accent' => 'bg-green-100'
    ],
    'ocean' => [
        'name' => 'Ocean Blue', 'icon' => 'fa-water',
        'bg' => '#ffffff', 'text' => '#1e3a8a',
        'active_bg' => '#dbeafe', 'active_text' => '#1e40af',
        'preview_bg' => 'bg-white', 'preview_accent' => 'bg-blue-100'
    ],
    'sunset' => [
        'name' => 'Sunset Orange', 'icon' => 'fa-sun',
        'bg' => '#ffffff', 'text' => '#7c2d12',
        'active_bg' => '#fed7aa', 'active_text' => '#c2410c',
        'preview_bg' => 'bg-white', 'preview_accent' => 'bg-orange-200'
    ],
    'midnight' => [
        'name' => 'Midnight Dark', 'icon' => 'fa-moon',
        'bg' => '#1f2937', 'text' => '#e5e7eb',
        'active_bg' => '#374151', 'active_text' => '#60a5fa',
        'preview_bg' => 'bg-gray-800', 'preview_accent' => 'bg-gray-700'
    ],
    'royal' => [
        'name' => 'Royal Purple', 'icon' => 'fa-crown',
        'bg' => '#ffffff', 'text' => '#581c87',
        'active_bg' => '#f3e8ff', 'active_text' => '#7c3aed',
        'preview_bg' => 'bg-white', 'preview_accent' => 'bg-purple-100'
    ],
    'rose' => [
        'name' => 'Rose Red', 'icon' => 'fa-heart',
        'bg' => '#ffffff', 'text' => '#881337',
        'active_bg' => '#fecdd3', 'active_text' => '#be123c',
        'preview_bg' => 'bg-white', 'preview_accent' => 'bg-rose-200'
    ]
];

// HANDLE THEME SELECTION
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['apply_theme'])) {
    $theme_key = $_POST['theme_key'] ?? 'default';
    if(isset($color_themes[$theme_key])) {
        $theme = $color_themes[$theme_key];
        try {
            $stmt = $db->prepare("UPDATE users SET sidebar_bg_color=?, sidebar_text_color=?, sidebar_active_bg=?, sidebar_active_text=? WHERE id=?");
            $stmt->execute([$theme['bg'], $theme['text'], $theme['active_bg'], $theme['active_text'], $user_id]);
            $_SESSION['sidebar_bg_color']    = $theme['bg'];
            $_SESSION['sidebar_text_color']  = $theme['text'];
            $_SESSION['sidebar_active_bg']   = $theme['active_bg'];
            $_SESSION['sidebar_active_text'] = $theme['active_text'];
            $_SESSION['success'] = 'Theme "' . $theme['name'] . '" applied successfully';
            $_SESSION['section_to_open'] = 'sidebar';
            header("Location: settings.php");
            exit();
        } catch(PDOException $e) { $errors[] = 'Database error: ' . $e->getMessage(); }
    }
}

// HANDLE CUSTOM COLOR UPDATE
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_sidebar_colors'])) {
    $sidebar_bg_color    = $_POST['sidebar_bg_color']    ?? '#ffffff';
    $sidebar_text_color  = $_POST['sidebar_text_color']  ?? '#374151';
    $sidebar_active_bg   = $_POST['sidebar_active_bg']   ?? '#e8f5e9';
    $sidebar_active_text = $_POST['sidebar_active_text'] ?? '#1e7b4b';
    try {
        $stmt = $db->prepare("UPDATE users SET sidebar_bg_color=?, sidebar_text_color=?, sidebar_active_bg=?, sidebar_active_text=? WHERE id=?");
        $stmt->execute([$sidebar_bg_color, $sidebar_text_color, $sidebar_active_bg, $sidebar_active_text, $user_id]);
        $_SESSION['sidebar_bg_color']    = $sidebar_bg_color;
        $_SESSION['sidebar_text_color']  = $sidebar_text_color;
        $_SESSION['sidebar_active_bg']   = $sidebar_active_bg;
        $_SESSION['sidebar_active_text'] = $sidebar_active_text;
        $_SESSION['success'] = 'Custom sidebar colors updated successfully';
        $_SESSION['section_to_open'] = 'sidebar';
        header("Location: settings.php");
        exit();
    } catch(PDOException $e) { $errors[] = 'Database error: ' . $e->getMessage(); }
}

// HANDLE PROFILE UPDATE WITH IMAGE UPLOAD
if($_SERVER['REQUEST_METHOD'] == 'POST' && !isset($_POST['modal_action']) && !isset($_POST['update_sidebar_colors']) && !isset($_POST['apply_theme'])) {
    $first_name  = trim($_POST['first_name']  ?? '');
    $middle_name = trim($_POST['middle_name'] ?? '');
    $last_name   = trim($_POST['last_name']   ?? '');
    $email       = trim($_POST['email']       ?? '');

    if(empty($first_name)) $errors[] = 'First name is required';
    if(empty($last_name))  $errors[] = 'Last name is required';
    if(empty($email))      $errors[] = 'Email is required';
    elseif(!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Invalid email format';
    elseif(!str_ends_with($email, '@archerscontactsolutions.com')) $errors[] = 'Email must be @archerscontactsolutions.com';

    if(empty($errors)) {
        $check_stmt = $db->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $check_stmt->execute([$email, $user_id]);
        if($check_stmt->rowCount() > 0) $errors[] = 'Email already exists';
    }

    $profile_image = null;
    if(empty($errors) && isset($_FILES['profile_image']) && $_FILES['profile_image']['error'] == 0) {
        $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        $ext = strtolower(pathinfo($_FILES['profile_image']['name'], PATHINFO_EXTENSION));
        if(in_array($ext, $allowed)) {
            if($_FILES['profile_image']['size'] < 5000000) {
                $upload_dir = $root_path . '/assets/uploads/profiles/';
                if(!file_exists($upload_dir)) mkdir($upload_dir, 0777, true);
                $new_filename = 'profile_' . $user_id . '_' . time() . '.' . $ext;
                if(move_uploaded_file($_FILES['profile_image']['tmp_name'], $upload_dir . $new_filename)) {
                    $profile_image = 'assets/uploads/profiles/' . $new_filename;
                    $stmt = $db->prepare("SELECT profile_image FROM users WHERE id = ?");
                    $stmt->execute([$user_id]);
                    $current_user = $stmt->fetch(PDO::FETCH_ASSOC);
                    if(!empty($current_user['profile_image'])) {
                        $old_file = $root_path . '/' . $current_user['profile_image'];
                        if(file_exists($old_file)) unlink($old_file);
                    }
                }
            } else { $errors[] = 'Image size must be less than 5MB'; }
        } else { $errors[] = 'Only JPG, JPEG, PNG, GIF, WEBP files are allowed'; }
    }

    if(empty($errors)) {
        try {
            if(!empty($_POST['password'])) {
                $password = password_hash($_POST['password'], PASSWORD_BCRYPT);
                if($profile_image) {
                    $stmt = $db->prepare("UPDATE users SET first_name=?, middle_name=?, last_name=?, email=?, password=?, profile_image=? WHERE id=?");
                    $stmt->execute([$first_name, $middle_name, $last_name, $email, $password, $profile_image, $user_id]);
                } else {
                    $stmt = $db->prepare("UPDATE users SET first_name=?, middle_name=?, last_name=?, email=?, password=? WHERE id=?");
                    $stmt->execute([$first_name, $middle_name, $last_name, $email, $password, $user_id]);
                }
                $_SESSION['success'] = 'Profile updated successfully with new password';
            } else {
                if($profile_image) {
                    $stmt = $db->prepare("UPDATE users SET first_name=?, middle_name=?, last_name=?, email=?, profile_image=? WHERE id=?");
                    $stmt->execute([$first_name, $middle_name, $last_name, $email, $profile_image, $user_id]);
                } else {
                    $stmt = $db->prepare("UPDATE users SET first_name=?, middle_name=?, last_name=?, email=? WHERE id=?");
                    $stmt->execute([$first_name, $middle_name, $last_name, $email, $user_id]);
                }
                $_SESSION['success'] = 'Profile updated successfully';
            }
            $_SESSION['user_name']  = $first_name . ' ' . $last_name;
            $_SESSION['user_email'] = $email;
            $_SESSION['section_to_open'] = 'profile';
            header("Location: settings.php");
            exit();
        } catch(PDOException $e) { $errors[] = 'Database error: ' . $e->getMessage(); }
    } else {
        $section_to_open = 'profile';
    }
}

// HANDLE REMOVE IMAGE
if(isset($_POST['modal_action']) && $_POST['modal_action'] == 'remove_image') {
    $stmt = $db->prepare("SELECT profile_image FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC);
    if(!empty($current['profile_image'])) {
        $old_file = $root_path . '/' . $current['profile_image'];
        if(file_exists($old_file)) unlink($old_file);
        $stmt = $db->prepare("UPDATE users SET profile_image = NULL WHERE id = ?");
        $stmt->execute([$user_id]);
        $_SESSION['success'] = 'Profile photo removed successfully';
        $_SESSION['section_to_open'] = 'profile';
    }
    header("Location: settings.php");
    exit();
}

// GET CURRENT USER DATA
$stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

// Detect current theme
$current_theme  = 'custom';
$current_colors = [
    'bg'          => $user['sidebar_bg_color']    ?? '#ffffff',
    'text'        => $user['sidebar_text_color']  ?? '#374151',
    'active_bg'   => $user['sidebar_active_bg']   ?? '#e8f5e9',
    'active_text' => $user['sidebar_active_text'] ?? '#1e7b4b'
];
foreach($color_themes as $key => $theme) {
    if($theme['bg'] == $current_colors['bg'] && $theme['text'] == $current_colors['text'] &&
       $theme['active_bg'] == $current_colors['active_bg'] && $theme['active_text'] == $current_colors['active_text']) {
        $current_theme = $key;
        break;
    }
}

if(isset($_SESSION['success'])) { $success = $_SESSION['success']; unset($_SESSION['success']); }

require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebars/sidebar_tl.php';
?>

<!-- MAIN CONTENT -->
<div class="lg:ml-72 min-h-screen bg-gray-50 p-6 md:p-8 lg:p-10">

    <!-- PAGE HEADER -->
    <div class="flex items-center justify-between mb-8 pb-6 border-b-2 border-gray-200">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">Account Settings</h1>
            <p class="text-lg text-gray-700 mt-1 font-medium">Manage your profile information and preferences</p>
        </div>
        <div class="px-5 py-3 bg-white border-2 border-gray-200 rounded-xl shadow-sm hidden sm:block">
            <span class="text-base font-bold text-gray-700 uppercase tracking-wider">Role:</span>
            <span class="ml-2 text-base font-bold text-[#1e7b4b]"><?php echo htmlspecialchars($user['role']); ?></span>
        </div>
    </div>

    <!-- SUCCESS MESSAGE -->
    <?php if($success): ?>
        <div class="mb-6 p-5 bg-emerald-50 border-2 border-emerald-300 text-emerald-800 rounded-xl text-base font-semibold flex items-center gap-3">
            <i class="fas fa-check-circle text-emerald-500 text-xl flex-shrink-0"></i>
            <?php echo $success; ?>
        </div>
    <?php endif; ?>

    <!-- ERROR MESSAGES -->
    <?php if(!empty($errors)): ?>
        <div class="mb-6 p-5 bg-red-50 border-2 border-red-200 text-red-800 rounded-xl">
            <h3 class="font-bold text-lg mb-3 flex items-center gap-2">
                <i class="fas fa-exclamation-circle"></i> Please fix the following errors:
            </h3>
            <ul class="list-disc list-inside space-y-1 text-base font-medium">
                <?php foreach($errors as $error): ?>
                    <li><?php echo $error; ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <!-- =========================================== -->
    <!-- SECTION 1: ACCOUNT INFORMATION              -->
    <!-- =========================================== -->
    <div class="bg-white border-2 border-gray-200 rounded-2xl shadow-md mb-5">
        <div class="px-8 py-5 border-b-2 border-gray-100 bg-gradient-to-r from-gray-50 to-white rounded-t-2xl">
            <h2 class="text-lg font-bold text-gray-900 flex items-center gap-3">
                <i class="fas fa-shield-alt text-[#1e7b4b] text-xl"></i>
                Account Information
            </h2>
            <p class="text-base text-gray-600 mt-1 font-medium">Your account details at a glance</p>
        </div>

        <div class="p-6">
            <div class="grid grid-cols-2 lg:grid-cols-5 gap-4">

                <!-- ROLE -->
                <div class="bg-gradient-to-br from-purple-50 to-white p-5 rounded-xl border-2 border-purple-200">
                    <div class="flex flex-col gap-3">
                        <div class="w-12 h-12 rounded-full bg-purple-100 flex items-center justify-center border-2 border-purple-300">
                            <i class="fas fa-user-tag text-purple-600 text-lg"></i>
                        </div>
                        <div>
                            <p class="text-base font-bold text-gray-500 uppercase tracking-widest mb-1">Role</p>
                            <p class="text-lg font-extrabold text-gray-900"><?php echo htmlspecialchars($user['role']); ?></p>
                        </div>
                    </div>
                </div>

                <!-- MEMBER SINCE -->
                <div class="bg-gradient-to-br from-blue-50 to-white p-5 rounded-xl border-2 border-blue-200">
                    <div class="flex flex-col gap-3">
                        <div class="w-12 h-12 rounded-full bg-blue-100 flex items-center justify-center border-2 border-blue-300">
                            <i class="fas fa-calendar-alt text-blue-600 text-lg"></i>
                        </div>
                        <div>
                            <p class="text-base font-bold text-gray-500 uppercase tracking-widest mb-1">Member Since</p>
                            <p class="text-lg font-extrabold text-gray-900"><?php echo date('M d, Y', strtotime($user['created_at'])); ?></p>
                        </div>
                    </div>
                </div>

                <!-- LAST UPDATED -->
                <div class="bg-gradient-to-br from-amber-50 to-white p-5 rounded-xl border-2 border-amber-200">
                    <div class="flex flex-col gap-3">
                        <div class="w-12 h-12 rounded-full bg-amber-100 flex items-center justify-center border-2 border-amber-300">
                            <i class="fas fa-clock text-amber-600 text-lg"></i>
                        </div>
                        <div>
                            <p class="text-base font-bold text-gray-500 uppercase tracking-widest mb-1">Last Updated</p>
                            <p class="text-lg font-extrabold text-gray-900"><?php echo date('M d, Y', strtotime($user['updated_at'])); ?></p>
                        </div>
                    </div>
                </div>

                <!-- USER ID -->
                <div class="bg-gradient-to-br from-emerald-50 to-white p-5 rounded-xl border-2 border-emerald-200">
                    <div class="flex flex-col gap-3">
                        <div class="w-12 h-12 rounded-full bg-emerald-100 flex items-center justify-center border-2 border-emerald-300">
                            <i class="fas fa-id-card text-emerald-600 text-lg"></i>
                        </div>
                        <div>
                            <p class="text-base font-bold text-gray-500 uppercase tracking-widest mb-1">User ID</p>
                            <p class="text-lg font-extrabold text-gray-900">#<?php echo str_pad($user['id'], 4, '0', STR_PAD_LEFT); ?></p>
                        </div>
                    </div>
                </div>

                <!-- EMAIL STATUS -->
                <div class="bg-gradient-to-br from-emerald-50 to-white p-5 rounded-xl border-2 border-emerald-200 col-span-2 lg:col-span-1">
                    <div class="flex flex-col gap-3">
                        <div class="flex items-center justify-between">
                            <div class="w-12 h-12 rounded-full bg-emerald-100 flex items-center justify-center border-2 border-emerald-300">
                                <i class="fas fa-envelope text-emerald-600 text-lg"></i>
                            </div>
                            <span class="px-3 py-1 bg-emerald-100 text-emerald-800 rounded-full text-base font-bold border-2 border-emerald-300">
                                Verified
                            </span>
                        </div>
                        <div class="min-w-0">
                            <p class="text-base font-bold text-gray-500 uppercase tracking-widest mb-1">Email</p>
                            <p class="text-base font-bold text-gray-900 truncate"><?php echo htmlspecialchars($user['email']); ?></p>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <!-- =========================================== -->
    <!-- SECTION 2: PROFILE INFORMATION — Collapsible -->
    <!-- =========================================== -->
    <div class="bg-white border-2 border-gray-200 rounded-2xl shadow-md mb-5 overflow-hidden">

        <button type="button"
                onclick="toggleSection('profileBody', 'profileChevron')"
                class="w-full px-8 py-5 bg-gradient-to-r from-gray-50 to-white flex items-center justify-between hover:from-gray-100 transition-all focus:outline-none group">
            <div class="flex items-center gap-4">
                <div class="w-12 h-12 rounded-xl bg-[#e8f5e9] flex items-center justify-center flex-shrink-0 border-2 border-[#c6e6cc]">
                    <i class="fas fa-user-circle text-[#1e7b4b] text-xl"></i>
                </div>
                <div class="text-left">
                    <h2 class="text-lg font-bold text-gray-900">Profile Information</h2>
                    <p class="text-base text-gray-600 font-medium">Update your personal details and profile photo</p>
                </div>
            </div>
            <div class="flex items-center gap-3 flex-shrink-0 ml-4">
                <span class="hidden md:inline-flex items-center gap-2 px-4 py-2 bg-gray-100 text-gray-700 rounded-xl text-base font-semibold border-2 border-gray-200 max-w-[200px] truncate">
                    <i class="fas fa-user text-[#1e7b4b] flex-shrink-0"></i>
                    <span class="truncate"><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></span>
                </span>
                <div class="w-9 h-9 rounded-full bg-gray-100 group-hover:bg-gray-200 flex items-center justify-center flex-shrink-0 transition-colors border-2 border-gray-200">
                    <i id="profileChevron" class="fas fa-chevron-down text-gray-500 transition-transform duration-300"></i>
                </div>
            </div>
        </button>

        <div id="profileBody" class="section-body <?php echo $section_to_open === 'profile' ? '' : 'hidden'; ?> border-t-2 border-gray-200">
            <form method="POST" enctype="multipart/form-data" class="p-8">
                <div class="grid grid-cols-1 lg:grid-cols-4 gap-8">

                    <!-- LEFT: AVATAR -->
                    <div class="flex flex-col items-center gap-5 lg:border-r-2 lg:border-gray-200 lg:pr-8">
                        <?php if(!empty($user['profile_image']) && file_exists($root_path . '/' . $user['profile_image'])): ?>
                            <div class="w-36 h-36 rounded-full border-4 border-white shadow-2xl overflow-hidden ring-4 ring-[#1e7b4b]/20">
                                <img src="<?php echo '../../' . $user['profile_image']; ?>" alt="Profile" class="w-full h-full object-cover">
                            </div>
                        <?php else: ?>
                            <div class="w-36 h-36 rounded-full bg-gradient-to-br from-[#1e7b4b] to-[#2e8b57] flex items-center justify-center text-white font-bold text-5xl shadow-2xl border-4 border-white ring-4 ring-[#1e7b4b]/20">
                                <?php echo strtoupper(substr($user['first_name'], 0, 1)); ?>
                            </div>
                        <?php endif; ?>

                        <div class="text-center">
                            <p class="font-bold text-gray-900 text-xl"><?php echo htmlspecialchars($user['first_name'] . ' ' . $user['last_name']); ?></p>
                            <p class="text-base text-gray-600 mt-1 font-medium"><?php echo htmlspecialchars($user['role']); ?></p>
                        </div>

                        <div class="flex flex-col w-full gap-2">
                            <button type="button" onclick="document.getElementById('profile_image').click()"
                                    class="w-full px-4 py-3 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-xl text-base font-bold border-2 border-dashed border-gray-300 transition-colors flex items-center justify-center gap-2">
                                <i class="fas fa-cloud-upload-alt text-[#1e7b4b]"></i>
                                Change Photo
                            </button>
                            <?php if(!empty($user['profile_image'])): ?>
                                <button type="button" onclick="openRemoveImageModal()"
                                        class="w-full px-4 py-3 bg-red-50 hover:bg-red-100 text-red-700 rounded-xl text-base font-bold border-2 border-red-200 transition-colors flex items-center justify-center gap-2">
                                    <i class="fas fa-trash-alt"></i>
                                    Remove Photo
                                </button>
                            <?php endif; ?>
                            <input type="file" name="profile_image" id="profile_image" accept="image/*" class="hidden" onchange="this.form.submit()">
                        </div>
                        <p class="text-base text-gray-500 text-center font-medium">JPG, PNG, GIF, WEBP · Max 5MB</p>
                    </div>

                    <!-- RIGHT: FORM FIELDS -->
                    <div class="lg:col-span-3 space-y-5">
                        <div class="flex items-center gap-2 pb-2 border-b-2 border-gray-200 mb-4">
                            <span class="w-7 h-7 bg-[#1e7b4b] text-white rounded-full flex items-center justify-center text-base font-bold flex-shrink-0">1</span>
                            <p class="text-base font-bold text-gray-700 uppercase tracking-wider">Personal Details</p>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-5">
                            <div>
                                <label class="block text-base font-bold text-gray-700 mb-2">First Name <span class="text-red-500">*</span></label>
                                <input type="text" name="first_name" value="<?php echo htmlspecialchars($user['first_name']); ?>"
                                       class="w-full px-5 py-3.5 bg-gray-50 border-2 border-gray-200 rounded-xl text-base focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 focus:bg-white transition-all font-medium text-gray-900">
                            </div>
                            <div>
                                <label class="block text-base font-bold text-gray-700 mb-2">Last Name <span class="text-red-500">*</span></label>
                                <input type="text" name="last_name" value="<?php echo htmlspecialchars($user['last_name']); ?>"
                                       class="w-full px-5 py-3.5 bg-gray-50 border-2 border-gray-200 rounded-xl text-base focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 focus:bg-white transition-all font-medium text-gray-900">
                            </div>
                            <div>
                                <label class="block text-base font-bold text-gray-700 mb-2">Middle Name <span class="text-gray-400 font-normal">(Optional)</span></label>
                                <input type="text" name="middle_name" value="<?php echo htmlspecialchars($user['middle_name'] ?? ''); ?>"
                                       class="w-full px-5 py-3.5 bg-gray-50 border-2 border-gray-200 rounded-xl text-base focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 focus:bg-white transition-all font-medium text-gray-900">
                            </div>
                            <div>
                                <label class="block text-base font-bold text-gray-700 mb-2">Email Address <span class="text-red-500">*</span></label>
                                <input type="email" name="email" value="<?php echo htmlspecialchars($user['email']); ?>"
                                       class="w-full px-5 py-3.5 bg-gray-50 border-2 border-gray-200 rounded-xl text-base focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 focus:bg-white transition-all font-medium text-gray-900"
                                       placeholder="user@archerscontactsolutions.com">
                            </div>
                        </div>

                        <!-- PASSWORD -->
                        <div class="border-t-2 border-dashed border-gray-200 pt-5">
                            <div class="flex items-center gap-2 pb-2 border-b-2 border-gray-200 mb-4">
                                <span class="w-7 h-7 bg-amber-400 text-gray-900 rounded-full flex items-center justify-center text-base font-bold flex-shrink-0">2</span>
                                <p class="text-base font-bold text-gray-700 uppercase tracking-wider">Change Password</p>
                            </div>
                            <div class="p-5 bg-amber-50/70 border-2 border-amber-200 rounded-xl">
                                <label class="block text-base font-bold text-amber-800 mb-2 flex items-center gap-2">
                                    <i class="fas fa-lock"></i> New Password
                                    <span class="text-amber-600 font-normal">(Leave blank to keep current)</span>
                                </label>
                                <input type="password" name="password" placeholder="Enter new password..."
                                       class="w-full px-5 py-3.5 bg-white border-2 border-amber-200 rounded-xl text-base focus:border-amber-500 focus:ring-4 focus:ring-amber-500/10 transition-all font-medium text-gray-900">
                            </div>
                        </div>

                        <!-- BUTTONS -->
                        <div class="flex items-center gap-3 pt-2">
                            <button type="submit"
                                    class="px-8 py-3.5 bg-gradient-to-r from-[#1e7b4b] to-[#2e8b57] text-white rounded-xl text-base font-bold hover:from-[#0c4a2e] hover:to-[#1e7b4b] transition-all shadow-lg shadow-[#1e7b4b]/30 flex items-center gap-2">
                                <i class="fas fa-save"></i> Save Changes
                            </button>
                            <a href="Dashboard.php"
                               class="px-8 py-3.5 bg-white text-gray-700 rounded-xl text-base font-bold hover:bg-gray-100 border-2 border-gray-300 transition-all">
                                Cancel
                            </a>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- =========================================== -->
    <!-- SECTION 3: SIDEBAR THEMES — Collapsible     -->
    <!-- =========================================== -->
    <div class="bg-white border-2 border-gray-200 rounded-2xl shadow-md mb-5 overflow-hidden">

        <button type="button"
                onclick="toggleSection('sidebarBody', 'sidebarChevron')"
                class="w-full px-8 py-5 bg-gradient-to-r from-indigo-50 to-white flex items-center justify-between hover:from-indigo-100 transition-all focus:outline-none group">
            <div class="flex items-center gap-4">
                <div class="w-12 h-12 rounded-xl bg-indigo-100 flex items-center justify-center flex-shrink-0 border-2 border-indigo-200">
                    <i class="fas fa-palette text-indigo-600 text-xl"></i>
                </div>
                <div class="text-left">
                    <h2 class="text-lg font-bold text-gray-900">Sidebar Themes</h2>
                    <p class="text-base text-gray-600 font-medium">Choose a color theme for your sidebar</p>
                </div>
            </div>
            <div class="flex items-center gap-3 flex-shrink-0 ml-4">
                <span class="hidden md:inline-flex items-center gap-2 px-4 py-2 bg-indigo-100 text-indigo-700 rounded-xl text-base font-semibold border-2 border-indigo-200 max-w-[200px]">
                    <i class="fas <?php echo $current_theme !== 'custom' ? $color_themes[$current_theme]['icon'] : 'fa-paint-brush'; ?> flex-shrink-0"></i>
                    <span class="truncate"><?php echo $current_theme !== 'custom' ? $color_themes[$current_theme]['name'] : 'Custom Colors'; ?></span>
                </span>
                <div class="w-9 h-9 rounded-full bg-indigo-100 group-hover:bg-indigo-200 flex items-center justify-center flex-shrink-0 transition-colors border-2 border-indigo-200">
                    <i id="sidebarChevron" class="fas fa-chevron-down text-indigo-500 transition-transform duration-300"></i>
                </div>
            </div>
        </button>

        <div id="sidebarBody" class="section-body <?php echo $section_to_open === 'sidebar' ? '' : 'hidden'; ?> border-t-2 border-gray-200">
            <div class="p-8">

                <!-- CURRENT THEME BANNER -->
                <div class="mb-6 p-5 bg-indigo-50 rounded-xl border-2 border-indigo-200 flex items-center gap-4">
                    <div class="w-14 h-14 rounded-xl flex items-center justify-center flex-shrink-0 shadow-sm border-2"
                         style="background-color: <?php echo htmlspecialchars($current_colors['active_bg']); ?>; border-color: <?php echo htmlspecialchars($current_colors['active_text']); ?>30;">
                        <i class="fas <?php echo $current_theme !== 'custom' ? $color_themes[$current_theme]['icon'] : 'fa-paint-brush'; ?> text-xl"
                           style="color: <?php echo htmlspecialchars($current_colors['active_text']); ?>"></i>
                    </div>
                    <div>
                        <p class="text-base font-bold text-indigo-600 uppercase tracking-widest">Currently Active Theme</p>
                        <p class="text-xl font-extrabold text-indigo-900 mt-0.5">
                            <?php echo $current_theme !== 'custom' ? $color_themes[$current_theme]['name'] : 'Custom Colors'; ?>
                        </p>
                    </div>
                </div>

                <!-- THEME GRID -->
                <div class="grid grid-cols-2 lg:grid-cols-3 gap-4 mb-5">
                    <?php foreach($color_themes as $key => $theme): ?>
                    <form method="POST">
                        <input type="hidden" name="apply_theme" value="1">
                        <input type="hidden" name="theme_key" value="<?php echo $key; ?>">
                        <button type="submit"
                                class="w-full p-5 rounded-xl border-2 transition-all hover:scale-[1.02] hover:shadow-lg text-left <?php echo $current_theme === $key ? 'border-indigo-500 bg-indigo-50 ring-4 ring-indigo-500/20' : 'border-gray-200 hover:border-indigo-300 bg-white'; ?>">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center gap-3">
                                    <div class="w-12 h-12 rounded-xl flex items-center justify-center flex-shrink-0 shadow-sm border-2"
                                         style="background-color: <?php echo $theme['active_bg']; ?>; border-color: <?php echo $theme['active_text']; ?>30;">
                                        <i class="fas <?php echo $theme['icon']; ?> text-xl"
                                           style="color: <?php echo $theme['active_text']; ?>"></i>
                                    </div>
                                    <div>
                                        <p class="font-bold text-gray-900 text-base"><?php echo $theme['name']; ?></p>
                                        <div class="flex items-center gap-1.5 mt-1.5">
                                            <div class="w-4 h-4 rounded-full border-2 border-gray-300 shadow-sm" style="background-color: <?php echo $theme['bg']; ?>"></div>
                                            <div class="w-4 h-4 rounded-full border-2 border-gray-300 shadow-sm" style="background-color: <?php echo $theme['text']; ?>"></div>
                                            <div class="w-4 h-4 rounded-full border-2 border-gray-300 shadow-sm" style="background-color: <?php echo $theme['active_bg']; ?>"></div>
                                            <div class="w-4 h-4 rounded-full border-2 border-gray-300 shadow-sm" style="background-color: <?php echo $theme['active_text']; ?>"></div>
                                        </div>
                                    </div>
                                </div>
                                <?php if($current_theme === $key): ?>
                                <i class="fas fa-check-circle text-xl text-indigo-600 flex-shrink-0"></i>
                                <?php endif; ?>
                            </div>
                        </button>
                    </form>
                    <?php endforeach; ?>
                </div>

                <!-- CUSTOM COLORS BUTTON -->
                <button type="button" onclick="openCustomColorsModal()"
                        class="w-full p-5 rounded-xl border-2 border-dashed border-gray-300 hover:border-indigo-400 hover:bg-indigo-50/40 transition-all flex items-center justify-center gap-4">
                    <div class="w-12 h-12 rounded-xl bg-indigo-100 flex items-center justify-center flex-shrink-0 border-2 border-indigo-200">
                        <i class="fas fa-paint-brush text-xl text-indigo-600"></i>
                    </div>
                    <div class="text-left">
                        <p class="font-bold text-gray-900 text-base">Custom Colors</p>
                        <p class="text-base text-gray-600 font-medium">Pick your own sidebar colors</p>
                    </div>
                </button>

            </div>
        </div>
    </div>

</div><!-- end main content -->


<!-- ======================== -->
<!-- REMOVE IMAGE MODAL       -->
<!-- ======================== -->
<div id="removeImageModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md mx-4 shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-amber-200 bg-gradient-to-r from-amber-50 to-white">
            <div class="flex items-center justify-between">
                <h3 class="text-xl font-bold text-gray-900 flex items-center gap-2">
                    <i class="fas fa-exclamation-triangle text-amber-600"></i>
                    Remove Profile Photo
                </h3>
                <button onclick="closeRemoveImageModal()" class="text-gray-500 hover:text-gray-700 hover:bg-gray-100 p-2 rounded-lg transition-colors">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-amber-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-amber-200">
                <i class="fas fa-trash-alt text-xl text-amber-600"></i>
            </div>
            <p class="text-xl font-bold text-gray-900 mb-2">Are you sure?</p>
            <p class="text-base text-gray-700 mb-1 font-medium">You are about to remove your profile photo.</p>
            <p class="text-base text-gray-500 font-medium">You can always upload a new one later.</p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-amber-50 to-white">
            <button onclick="closeRemoveImageModal()"
                    class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">
                Cancel
            </button>
            <form method="POST" class="inline">
                <input type="hidden" name="modal_action" value="remove_image">
                <button type="submit"
                        class="px-6 py-3 bg-amber-500 text-gray-900 rounded-xl text-base font-bold hover:bg-amber-600 transition-colors shadow-lg border-2 border-amber-600 flex items-center gap-2">
                    <i class="fas fa-trash-alt"></i> Remove Photo
                </button>
            </form>
        </div>
    </div>
</div>


<!-- ======================== -->
<!-- CUSTOM COLORS MODAL      -->
<!-- ======================== -->
<div id="customColorsModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-2xl mx-4 max-h-[90vh] overflow-y-auto shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-6 border-b-2 border-indigo-200 bg-gradient-to-r from-indigo-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <h3 class="text-xl font-bold text-gray-900 flex items-center gap-2">
                    <i class="fas fa-paint-brush text-indigo-600"></i>
                    Custom Sidebar Colors
                </h3>
                <button onclick="closeCustomColorsModal()" class="text-gray-500 hover:text-gray-700 hover:bg-gray-100 p-2 rounded-lg transition-colors">
                    <i class="fas fa-times text-xl"></i>
                </button>
            </div>
        </div>

        <form method="POST" class="p-8">
            <input type="hidden" name="update_sidebar_colors" value="1">

            <div class="flex items-center gap-2 pb-2 border-b-2 border-gray-200 mb-6">
                <span class="w-7 h-7 bg-indigo-500 text-white rounded-full flex items-center justify-center text-base font-bold flex-shrink-0">1</span>
                <p class="text-base font-bold text-gray-700 uppercase tracking-wider">Pick Your Colors</p>
            </div>

            <div class="space-y-5">
                <div>
                    <label class="block text-base font-bold text-gray-700 mb-2">Background Color</label>
                    <div class="flex items-center gap-3">
                        <input type="color" name="sidebar_bg_color" id="color_bg"
                               value="<?php echo htmlspecialchars($user['sidebar_bg_color'] ?? '#ffffff'); ?>"
                               class="w-16 h-12 rounded-lg border-2 border-gray-300 cursor-pointer">
                        <input type="text" id="color_bg_text" readonly
                               value="<?php echo htmlspecialchars($user['sidebar_bg_color'] ?? '#ffffff'); ?>"
                               class="flex-1 px-4 py-3 bg-gray-50 border-2 border-gray-200 rounded-xl text-base font-mono font-bold text-gray-700">
                    </div>
                </div>
                <div>
                    <label class="block text-base font-bold text-gray-700 mb-2">Text Color</label>
                    <div class="flex items-center gap-3">
                        <input type="color" name="sidebar_text_color" id="color_text"
                               value="<?php echo htmlspecialchars($user['sidebar_text_color'] ?? '#374151'); ?>"
                               class="w-16 h-12 rounded-lg border-2 border-gray-300 cursor-pointer">
                        <input type="text" id="color_text_text" readonly
                               value="<?php echo htmlspecialchars($user['sidebar_text_color'] ?? '#374151'); ?>"
                               class="flex-1 px-4 py-3 bg-gray-50 border-2 border-gray-200 rounded-xl text-base font-mono font-bold text-gray-700">
                    </div>
                </div>
                <div>
                    <label class="block text-base font-bold text-gray-700 mb-2">Active Item Background</label>
                    <div class="flex items-center gap-3">
                        <input type="color" name="sidebar_active_bg" id="color_active_bg"
                               value="<?php echo htmlspecialchars($user['sidebar_active_bg'] ?? '#e8f5e9'); ?>"
                               class="w-16 h-12 rounded-lg border-2 border-gray-300 cursor-pointer">
                        <input type="text" id="color_active_bg_text" readonly
                               value="<?php echo htmlspecialchars($user['sidebar_active_bg'] ?? '#e8f5e9'); ?>"
                               class="flex-1 px-4 py-3 bg-gray-50 border-2 border-gray-200 rounded-xl text-base font-mono font-bold text-gray-700">
                    </div>
                </div>
                <div>
                    <label class="block text-base font-bold text-gray-700 mb-2">Active Item Text</label>
                    <div class="flex items-center gap-3">
                        <input type="color" name="sidebar_active_text" id="color_active_text"
                               value="<?php echo htmlspecialchars($user['sidebar_active_text'] ?? '#1e7b4b'); ?>"
                               class="w-16 h-12 rounded-lg border-2 border-gray-300 cursor-pointer">
                        <input type="text" id="color_active_text_text" readonly
                               value="<?php echo htmlspecialchars($user['sidebar_active_text'] ?? '#1e7b4b'); ?>"
                               class="flex-1 px-4 py-3 bg-gray-50 border-2 border-gray-200 rounded-xl text-base font-mono font-bold text-gray-700">
                    </div>
                </div>

                <!-- LIVE PREVIEW -->
                <div class="border-t-2 border-dashed border-gray-200 pt-5">
                    <div class="flex items-center gap-2 pb-2 border-b-2 border-gray-200 mb-4">
                        <span class="w-7 h-7 bg-indigo-500 text-white rounded-full flex items-center justify-center text-base font-bold flex-shrink-0">2</span>
                        <p class="text-base font-bold text-gray-700 uppercase tracking-wider">Live Preview</p>
                    </div>
                    <div class="space-y-2 p-4 bg-gray-50 rounded-xl border-2 border-gray-200">
                        <div class="p-3 rounded-lg flex items-center gap-3 border-2" id="preview_active"
                             style="background-color: <?php echo htmlspecialchars($user['sidebar_active_bg'] ?? '#e8f5e9'); ?>; color: <?php echo htmlspecialchars($user['sidebar_active_text'] ?? '#1e7b4b'); ?>; border-color: <?php echo htmlspecialchars($user['sidebar_active_text'] ?? '#1e7b4b'); ?>30;">
                            <i class="fas fa-check-circle"></i>
                            <span class="font-bold text-base">Active Menu Item</span>
                        </div>
                        <div class="p-3 rounded-lg flex items-center gap-3 border-2 border-gray-200" id="preview_inactive"
                             style="background-color: <?php echo htmlspecialchars($user['sidebar_bg_color'] ?? '#ffffff'); ?>; color: <?php echo htmlspecialchars($user['sidebar_text_color'] ?? '#374151'); ?>;">
                            <i class="fas fa-circle"></i>
                            <span class="font-bold text-base">Inactive Menu Item</span>
                        </div>
                    </div>
                </div>
            </div>

            <div class="flex justify-end gap-3 pt-6 mt-2">
                <button type="button" onclick="closeCustomColorsModal()"
                        class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-200 rounded-xl border-2 border-gray-300 transition-colors">
                    Cancel
                </button>
                <button type="submit"
                        class="px-6 py-3 bg-indigo-600 text-white rounded-xl text-base font-bold hover:bg-indigo-700 transition-all shadow-lg border-2 border-indigo-700 flex items-center gap-2">
                    <i class="fas fa-save"></i> Apply Custom Colors
                </button>
            </div>
        </form>
    </div>
</div>


<script>
function toggleSection(bodyId, chevronId) {
    const body    = document.getElementById(bodyId);
    const chevron = document.getElementById(chevronId);
    const isHidden = body.classList.contains('hidden');

    if (isHidden) {
        body.classList.remove('hidden');
        body.style.maxHeight = '0px';
        body.style.overflow  = 'hidden';
        body.style.opacity   = '0';
        body.style.transition = 'max-height 0.35s ease, opacity 0.25s ease';
        body.offsetHeight;
        body.style.maxHeight = (body.scrollHeight + 200) + 'px';
        body.style.opacity   = '1';
        chevron.style.transform = 'rotate(180deg)';
        setTimeout(() => { body.style.maxHeight = ''; body.style.overflow = ''; }, 370);
    } else {
        body.style.maxHeight = body.scrollHeight + 'px';
        body.style.overflow  = 'hidden';
        body.style.transition = 'max-height 0.3s ease, opacity 0.2s ease';
        body.offsetHeight;
        body.style.maxHeight = '0px';
        body.style.opacity   = '0';
        chevron.style.transform = 'rotate(0deg)';
        setTimeout(() => {
            body.classList.add('hidden');
            body.style.maxHeight = '';
            body.style.opacity   = '';
            body.style.overflow  = '';
        }, 310);
    }
}

document.querySelectorAll('[id$="Chevron"]').forEach(el => {
    el.style.transition = 'transform 0.3s ease';
});

window.addEventListener('DOMContentLoaded', function() {
    <?php if($section_to_open): ?>
    const bodyId    = '<?php echo $section_to_open; ?>Body';
    const chevronId = '<?php echo $section_to_open; ?>Chevron';
    const body = document.getElementById(bodyId);
    if (body && body.classList.contains('hidden')) toggleSection(bodyId, chevronId);
    <?php endif; ?>
});

function openRemoveImageModal()  { document.getElementById('removeImageModal').classList.remove('hidden');  document.body.style.overflow = 'hidden'; }
function closeRemoveImageModal() { document.getElementById('removeImageModal').classList.add('hidden');     document.body.style.overflow = 'auto'; }
function openCustomColorsModal()  { document.getElementById('customColorsModal').classList.remove('hidden'); document.body.style.overflow = 'hidden'; }
function closeCustomColorsModal() { document.getElementById('customColorsModal').classList.add('hidden');    document.body.style.overflow = 'auto'; }

window.addEventListener('click', function(e) {
    if (e.target.id === 'removeImageModal')  closeRemoveImageModal();
    if (e.target.id === 'customColorsModal') closeCustomColorsModal();
});
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') { closeRemoveImageModal(); closeCustomColorsModal(); }
});

document.getElementById('color_bg')?.addEventListener('input',          function() { document.getElementById('color_bg_text').value          = this.value; updatePreview(); });
document.getElementById('color_text')?.addEventListener('input',        function() { document.getElementById('color_text_text').value        = this.value; updatePreview(); });
document.getElementById('color_active_bg')?.addEventListener('input',   function() { document.getElementById('color_active_bg_text').value   = this.value; updatePreview(); });
document.getElementById('color_active_text')?.addEventListener('input', function() { document.getElementById('color_active_text_text').value = this.value; updatePreview(); });

function updatePreview() {
    const bgColor    = document.getElementById('color_bg')?.value          || '#ffffff';
    const textColor  = document.getElementById('color_text')?.value        || '#374151';
    const activeBg   = document.getElementById('color_active_bg')?.value   || '#e8f5e9';
    const activeText = document.getElementById('color_active_text')?.value || '#1e7b4b';
    const pa = document.getElementById('preview_active');
    const pi = document.getElementById('preview_inactive');
    if (pa) { pa.style.backgroundColor = activeBg; pa.style.color = activeText; pa.style.borderColor = activeText + '30'; }
    if (pi) { pi.style.backgroundColor = bgColor;  pi.style.color = textColor; }
}
</script>

<?php
$upload_dir = $root_path . '/assets/uploads/profiles/';
if(!file_exists($upload_dir)) mkdir($upload_dir, 0777, true);
require_once $root_path . '/includes/footer.php';
?>