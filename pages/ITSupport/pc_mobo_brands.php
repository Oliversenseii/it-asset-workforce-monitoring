<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

$db = (new Database())->getConnection();

// Handle Add Brand
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    if ($_POST['action'] == 'add_brand') {
        $brand_name = trim($_POST['brand_name'] ?? '');
        
        if (!empty($brand_name)) {
            // Check if brand already exists
            $check_stmt = $db->prepare("SELECT id FROM pc_mobo_brands WHERE brand_name = ?");
            $check_stmt->execute([$brand_name]);
            
            if ($check_stmt->rowCount() == 0) {
                $stmt = $db->prepare("INSERT INTO pc_mobo_brands (brand_name) VALUES (?)");
                $stmt->execute([$brand_name]);
                $_SESSION['success'] = 'Motherboard brand added successfully';
            } else {
                $_SESSION['error'] = 'This motherboard brand already exists';
            }
        } else {
            $_SESSION['error'] = 'Brand name is required';
        }
        
        header("Location: pc_mobo_brands.php");
        exit();
    }
}

// Handle Delete Brand
if (isset($_POST['delete_id'])) {
    $id = $_POST['delete_id'];
    
    // Check if brand is being used in pc_inventory
    $check_stmt = $db->prepare("SELECT COUNT(*) as count FROM pc_inventory WHERE pc_mobo = (SELECT brand_name FROM pc_mobo_brands WHERE id = ?)");
    $check_stmt->execute([$id]);
    $usage = $check_stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($usage['count'] > 0) {
        $_SESSION['error'] = 'Cannot delete this motherboard brand. It is currently being used by ' . $usage['count'] . ' PC(s).';
    } else {
        $stmt = $db->prepare("DELETE FROM pc_mobo_brands WHERE id = ?");
        $stmt->execute([$id]);
        $_SESSION['success'] = 'Motherboard brand deleted successfully';
    }
    
    header("Location: pc_mobo_brands.php");
    exit();
}

// Get all motherboard brands
$brands_stmt = $db->query("SELECT * FROM pc_mobo_brands ORDER BY brand_name ASC");
$brands = $brands_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get usage count for each brand
$usage_counts = [];
foreach ($brands as $brand) {
    $count_stmt = $db->prepare("SELECT COUNT(*) as count FROM pc_inventory WHERE pc_mobo = ?");
    $count_stmt->execute([$brand['brand_name']]);
    $usage_counts[$brand['id']] = $count_stmt->fetch(PDO::FETCH_ASSOC)['count'];
}

// Get messages
$success = $_SESSION['success'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['success'], $_SESSION['error']);

require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebar.php';
?>

<!-- MAIN CONTENT -->
<div class="lg:ml-72 min-h-screen bg-gray-50 p-8 md:p-10 lg:p-12">
    
    <!-- HEADER -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-5 mb-8">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">Motherboard Brands</h1>
            <!-- <p class="text-base lg:text-lg text-gray-600 mt-2 font-medium"><?php echo count($brands); ?> motherboard brands available</p> -->
        
            <p class="text-base lg:text-lg text-gray-600 mt-2 font-medium">Manage Motherboard types in the system</p>
            
            <!-- Breadcrumb -->
            <nav class="flex items-center gap-2 mt-2 text-m font-medium text-gray-400">
                <a href="pc_inventory.php" class="hover:text-[#1e7b4b] transition-colors flex items-center gap-1.5">
                    <i class="fas fa-desktop text-m"></i>
                    PC Inventory
                </a>
                <i class="fas fa-chevron-right text-m text-gray-300"></i>
                <span class="text-[#1e7b4b] font-semibold flex items-center gap-1.5">
                    <i class="fas fa-tags text-m"></i>
                    Brands
                </span>
            </nav>
        </div>
        
        <!-- BUTTONS -->
        <div class="grid grid-cols-2 sm:flex gap-2 sm:gap-3">
            <!-- Add New Brand -->
            <button onclick="openAddModal()" 
                    class="px-3 py-3 sm:px-6 sm:py-3 md:px-8 md:py-4 bg-[#1e7b4b] text-white rounded-xl text-xs sm:text-sm md:text-base font-semibold hover:bg-[#0c4a2e] transition-colors shadow-lg shadow-[#1e7b4b]/20 flex flex-col sm:flex-row items-center justify-center gap-1 sm:gap-2">
                <i class="fas fa-plus-circle text-lg sm:text-lg"></i>
                <span class="text-center">Add New Motherboard</span>
            </button>
            
            <!-- Back to Inventory -->
            <a href="pc_inventory.php" 
            class="px-3 py-3 sm:px-6 sm:py-3 md:px-8 md:py-4 bg-gray-600 text-white rounded-xl text-xs sm:text-sm md:text-base font-semibold hover:bg-gray-700 transition-colors shadow-lg flex flex-col sm:flex-row items-center justify-center gap-1 sm:gap-2">
                <i class="fas fa-arrow-left text-lg sm:text-lg"></i>
                <span class="text-center">Back to Inventory</span>
            </a>
        </div>
    </div>

    <!-- SUCCESS/ERROR MESSAGES -->
    <?php if($success): ?>
        <div class="mb-8 p-5 bg-emerald-50 border-2 border-emerald-200 text-emerald-800 rounded-xl text-base font-medium">
            <?php echo $success; ?>
        </div>
    <?php endif; ?>

    <?php if($error): ?>
        <div class="mb-8 p-5 bg-red-50 border-2 border-red-200 text-red-800 rounded-xl text-base font-medium">
            <?php echo $error; ?>
        </div>
    <?php endif; ?>

    <!-- BRANDS TABLE -->
    <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-lg">
        <div class="overflow-x-auto">
            <table class="w-full">
                <thead>
                    <tr class="bg-gradient-to-r from-gray-100 to-gray-50 border-b-2 border-gray-300">
                        <th class="text-left px-6 py-6 text-base font-bold text-gray-700 uppercase">#</th>
                        <th class="text-left px-6 py-6 text-base font-bold text-gray-700 uppercase">Motherboard Brand / Model</th>
                        <th class="text-center px-6 py-6 text-base font-bold text-gray-700 uppercase">PCs Using</th>
                        <th class="text-left px-6 py-6 text-base font-bold text-gray-700 uppercase">Date Added</th>
                        <th class="text-right px-6 py-6 text-base font-bold text-gray-700 uppercase">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(empty($brands)): ?>
                    <tr><td colspan="5" class="px-6 py-16 text-center bg-gray-50">
                        <i class="fas fa-memory text-5xl text-gray-300 mb-4"></i>
                        <p class="text-xl font-semibold text-gray-700">No motherboard brands found</p>
                        <p class="text-base text-gray-500 mt-2">Add a new motherboard brand to get started</p>
                    </td></tr>
                    <?php else: ?>
                        <?php foreach($brands as $index => $brand): ?>
                        <tr class="border-b border-gray-200 hover:bg-blue-50/30 transition-colors">
                            <td class="px-6 py-5 font-semibold text-base text-gray-900"><?php echo $index + 1; ?></td>
                            <td class="px-6 py-5">
                                <span class="px-3 py-1.5 bg-purple-100 text-purple-800 rounded-full text-base font-semibold">
                                    <?php echo htmlspecialchars($brand['brand_name']); ?>
                                </span>
                            </td>
                            <td class="px-6 py-5 text-center">
                                <span class="px-3 py-1.5 bg-blue-100 text-blue-800 rounded-full text-sm font-semibold">
                                    <?php echo $usage_counts[$brand['id']]; ?> PCs
                                </span>
                            </td>
                            <td class="px-6 py-5 text-base text-gray-700"><?php echo date('M d, Y', strtotime($brand['created_at'])); ?></td>
                            <td class="px-6 py-5 text-right">
                                <button onclick="openDeleteModal(<?php echo $brand['id']; ?>, '<?php echo htmlspecialchars($brand['brand_name'], ENT_QUOTES); ?>', <?php echo $usage_counts[$brand['id']]; ?>)" 
                                        class="px-4 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-sm font-bold">
                                    <i class="fas fa-trash-alt mr-1"></i>DELETE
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

<!-- ADD BRAND MODAL -->
<div id="addModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md mx-4 shadow-2xl border-2 border-gray-200">
        <div class="flex items-center justify-between px-8 py-6 border-b-2 border-gray-200 bg-gradient-to-r from-gray-50 to-white">
            <h3 class="text-2xl font-bold text-gray-900">Add New Motherboard Brand</h3>
            <button onclick="closeAddModal()" class="text-gray-500 hover:text-gray-700 hover:bg-gray-100 p-2 rounded-lg">
                <i class="fas fa-times text-xl"></i>
            </button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="add_brand">
            <div class="p-8">
                <label class="block text-sm font-bold text-gray-700 mb-2 uppercase tracking-wider">Motherboard Brand / Model</label>
                <input type="text" name="brand_name" required 
                       class="w-full px-5 py-4 border-2 border-gray-200 rounded-xl text-lg focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 bg-gray-50" 
                       placeholder="e.g., ASUS Prime B450M-A">
                <p class="text-xs text-gray-500 mt-2">Enter the complete motherboard brand and model</p>
            </div>
            <div class="flex justify-end gap-4 px-8 py-6 border-t-2 border-gray-200 bg-gray-50">
                <button type="button" onclick="closeAddModal()" 
                        class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-200 rounded-xl border-2 border-gray-300">
                    Cancel
                </button>
                <button type="submit" 
                        class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] shadow-lg shadow-[#1e7b4b]/30">
                    <i class="fas fa-save mr-2"></i>Add Motherboard
                </button>
            </div>
        </form>
    </div>
</div>

<!-- DELETE CONFIRMATION MODAL -->
<div id="deleteModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md mx-4 shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-6 border-b-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <h3 class="text-2xl font-bold text-gray-900">Delete Motherboard Brand</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200 shadow-lg">
                <i class="fas fa-trash-alt text-3xl text-rose-600"></i>
            </div>
            <p class="text-xl font-bold text-gray-900 mb-3">Are you sure?</p>
            <p class="text-base text-gray-700 mb-2 font-medium">You are about to delete:</p>
            <p class="text-lg font-extrabold text-rose-700 mb-2 bg-rose-50 p-3 rounded-xl border-2 border-rose-200" id="delete_brand_name"></p>
            <p class="text-sm text-gray-600 mt-4 font-medium bg-gray-100 p-3 rounded-xl" id="delete_warning">This action cannot be undone</p>
        </div>
        <div class="flex justify-end gap-4 px-8 py-6 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button onclick="closeDeleteModal()" 
                    class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-200 rounded-xl border-2 border-gray-300">
                Cancel
            </button>
            <form method="POST" class="inline">
                <input type="hidden" name="delete_id" id="delete_id">
                <button type="submit" id="deleteButton"
                        class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 shadow-lg shadow-rose-600/30 border-2 border-rose-500">
                    <i class="fas fa-trash-alt mr-2"></i>Delete Motherboard
                </button>
            </form>
        </div>
    </div>
</div>

<script>
function openAddModal() {
    document.getElementById('addModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}

function closeAddModal() {
    document.getElementById('addModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

function openDeleteModal(id, name, usageCount) {
    document.getElementById('delete_brand_name').innerText = name;
    document.getElementById('delete_id').value = id;
    
    const warningEl = document.getElementById('delete_warning');
    const deleteBtn = document.getElementById('deleteButton');
    
    if(usageCount > 0) {
        warningEl.innerHTML = '<i class="fas fa-exclamation-triangle mr-2"></i>Warning: This motherboard is used by ' + usageCount + ' PC(s). Cannot delete!';
        warningEl.classList.remove('bg-gray-100', 'text-gray-600');
        warningEl.classList.add('bg-red-100', 'text-red-800', 'border-2', 'border-red-200');
        deleteBtn.disabled = true;
        deleteBtn.classList.add('opacity-50', 'cursor-not-allowed');
    } else {
        warningEl.innerHTML = 'This action cannot be undone';
        warningEl.classList.remove('bg-red-100', 'text-red-800', 'border-2', 'border-red-200');
        warningEl.classList.add('bg-gray-100', 'text-gray-600');
        deleteBtn.disabled = false;
        deleteBtn.classList.remove('opacity-50', 'cursor-not-allowed');
    }
    
    document.getElementById('deleteModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}

function closeDeleteModal() {
    document.getElementById('deleteModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
}

window.addEventListener('click', function(e) {
    if(e.target.classList.contains('fixed')) {
        closeAddModal();
        closeDeleteModal();
    }
});

document.addEventListener('keydown', function(e) {
    if(e.key === 'Escape') {
        closeAddModal();
        closeDeleteModal();
    }
});
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>