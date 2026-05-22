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
            $check_stmt = $db->prepare("SELECT id FROM headset_brands WHERE brand_name = ?");
            $check_stmt->execute([$brand_name]);
            
            if ($check_stmt->rowCount() == 0) {
                $stmt = $db->prepare("INSERT INTO headset_brands (brand_name) VALUES (?)");
                $stmt->execute([$brand_name]);
                $_SESSION['success'] = 'Headset brand added successfully';
            } else {
                $_SESSION['error'] = 'This headset brand already exists';
            }
        } else {
            $_SESSION['error'] = 'Brand name is required';
        }
        
        header("Location: headset_brands.php");
        exit();
    }
}

// Handle Delete Brand
if (isset($_POST['delete_id'])) {
    $id = $_POST['delete_id'];
    
    $check_stmt = $db->prepare("SELECT COUNT(*) as count FROM headset_inventory WHERE brand = (SELECT brand_name FROM headset_brands WHERE id = ?)");
    $check_stmt->execute([$id]);
    $usage = $check_stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($usage['count'] > 0) {
        $_SESSION['error'] = 'Cannot delete this brand. It is currently being used by ' . $usage['count'] . ' headset(s).';
    } else {
        $stmt = $db->prepare("DELETE FROM headset_brands WHERE id = ?");
        $stmt->execute([$id]);
        $_SESSION['success'] = 'Headset brand deleted successfully';
    }
    
    header("Location: headset_brands.php");
    exit();
}

// Get all headset brands
$brands_stmt = $db->query("SELECT * FROM headset_brands ORDER BY brand_name ASC");
$brands = $brands_stmt->fetchAll(PDO::FETCH_ASSOC);

// Get usage count for each brand
$usage_counts = [];
foreach ($brands as $brand) {
    $count_stmt = $db->prepare("SELECT COUNT(*) as count FROM headset_inventory WHERE brand = ?");
    $count_stmt->execute([$brand['brand_name']]);
    $usage_counts[$brand['id']] = $count_stmt->fetch(PDO::FETCH_ASSOC)['count'];
}

$total_in_use = array_sum($usage_counts);
$total_brands = count($brands);

$success = $_SESSION['success'] ?? '';
$error   = $_SESSION['error']   ?? '';
unset($_SESSION['success'], $_SESSION['error']);

require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebar.php';
?>

<!-- MAIN CONTENT -->
<div class="lg:ml-72 min-h-screen bg-gray-50 p-6 md:p-8 lg:p-10">

    <!-- ══════════════════════ HEADER ══════════════════════ -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-8 pb-6 border-b-2 border-gray-200">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">Headset Brands</h1>
            <p class="text-xl text-gray-600 mt-1 font-medium">Manage headset brand types in the system</p>

            <!-- Breadcrumb -->
            <nav class="flex items-center gap-2 mt-2 text-m font-medium text-gray-400">
                <a href="headset_inventory.php" class="hover:text-[#1e7b4b] transition-colors flex items-center gap-1.5">
                    <i class="fas fa-headphones text-m"></i>
                    Headset Inventory
                </a>
                <i class="fas fa-chevron-right text-m text-gray-300"></i>
                <span class="text-[#1e7b4b] font-semibold flex items-center gap-1.5">
                    <i class="fas fa-tags text-m"></i>
                    Brands
                </span>
            </nav>
        </div>
        <div class="flex flex-wrap gap-3">
            <button onclick="openAddModal()"
                    class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-[#165c38]">
                <i class="fas fa-plus"></i> Add New Brand
            </button>
            <a href="headset_inventory.php"
               class="px-6 py-3 bg-gray-600 text-white rounded-xl text-base font-bold hover:bg-gray-700 transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-gray-700">
                <i class="fas fa-arrow-left"></i> Back to Inventory
            </a>
        </div>
    </div>

    <!-- ══════════════════════ ALERTS ══════════════════════ -->
    <?php if($success): ?>
    <div class="mb-6 p-4 bg-emerald-50 border-2 border-emerald-300 text-emerald-800 rounded-xl text-base font-semibold flex items-center gap-3">
        <i class="fas fa-check-circle text-emerald-500 text-xl"></i><?php echo $success; ?>
    </div>
    <?php endif; ?>
    <?php if($error): ?>
    <div class="mb-6 p-4 bg-red-50 border-2 border-red-300 text-red-800 rounded-xl text-base font-semibold flex items-center gap-3">
        <i class="fas fa-exclamation-circle text-red-500 text-xl"></i><?php echo $error; ?>
    </div>
    <?php endif; ?>

    <!-- ══════════════════════ STATS ══════════════════════ -->
    <div class="grid grid-cols-1 md:grid-cols-3 gap-5 mb-8">
        <div class="bg-white p-6 rounded-xl border-2 border-gray-200 shadow-md">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest">Total Brands</p>
                    <p class="text-xl font-bold text-gray-900 mt-2"><?php echo $total_brands; ?></p>
                </div>
                <div class="w-14 h-14 bg-indigo-100 rounded-full flex items-center justify-center border-2 border-indigo-200">
                    <i class="fas fa-tags text-xl text-indigo-600"></i>
                </div>
            </div>
        </div>
        <div class="bg-white p-6 rounded-xl border-2 border-emerald-200 shadow-md">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest">Headsets Tracked</p>
                    <p class="text-xl font-bold text-emerald-600 mt-2"><?php echo $total_in_use; ?></p>
                </div>
                <div class="w-14 h-14 bg-emerald-100 rounded-full flex items-center justify-center border-2 border-emerald-200">
                    <i class="fas fa-headphones text-xl text-emerald-600"></i>
                </div>
            </div>
        </div>
        <div class="bg-white p-6 rounded-xl border-2 border-blue-200 shadow-md">
            <div class="flex items-center justify-between">
                <div>
                    <p class="text-base font-bold text-gray-500 uppercase tracking-widest">Brands In Use</p>
                    <p class="text-xl font-bold text-blue-600 mt-2"><?php echo count(array_filter($usage_counts, fn($c) => $c > 0)); ?></p>
                </div>
                <div class="w-14 h-14 bg-blue-100 rounded-full flex items-center justify-center border-2 border-blue-200">
                    <i class="fas fa-check-circle text-xl text-blue-600"></i>
                </div>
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
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Brand Name</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Headsets Using</th>
                        <th class="text-left px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Date Added</th>
                        <th class="text-right px-5 py-4 text-base font-bold text-gray-600 uppercase tracking-wider">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if(empty($brands)): ?>
                    <tr>
                        <td colspan="5" class="px-6 py-16 text-center bg-gray-50">
                            <i class="fas fa-tags text-5xl text-gray-300 mb-4 block"></i>
                            <p class="text-xl font-bold text-gray-700">No headset brands found</p>
                            <p class="text-base text-gray-500 mt-1">Add a new brand to get started</p>
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php foreach($brands as $index => $brand): ?>
                        <tr class="border-b border-gray-200 hover:bg-blue-50/30 transition-colors">
                            <td class="px-4 py-4 text-center">
                                <span class="text-base font-bold text-gray-400"><?php echo $index + 1; ?></span>
                            </td>
                            <td class="px-5 py-4">
                                <div class="font-bold text-gray-900 text-base"><?php echo htmlspecialchars($brand['brand_name']); ?></div>
                            </td>
                            <td class="px-5 py-4">
                                <?php $count = $usage_counts[$brand['id']]; ?>
                                <span class="px-3 py-1 <?php echo $count > 0 ? 'bg-blue-100 text-blue-800 border-blue-300' : 'bg-gray-100 text-gray-600 border-gray-300'; ?> border rounded-full text-base font-bold">
                                    <?php echo $count; ?> headset<?php echo $count !== 1 ? 's' : ''; ?>
                                </span>
                            </td>
                            <td class="px-5 py-4">
                                <div class="text-base font-semibold text-gray-800"><?php echo date('M d, Y', strtotime($brand['created_at'])); ?></div>
                                <div class="text-base text-gray-500"><?php echo date('g:i A', strtotime($brand['created_at'])); ?></div>
                            </td>
                            <td class="px-5 py-4 text-right">
                                <button onclick="openDeleteModal(<?php echo $brand['id']; ?>, '<?php echo htmlspecialchars($brand['brand_name'], ENT_QUOTES); ?>', <?php echo $usage_counts[$brand['id']]; ?>)"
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
     ADD BRAND MODAL
══════════════════════════════════════════════════════════ -->
<div id="addModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md mx-4 shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-xl font-bold text-gray-900">Add New Headset Brand</h3>
                    <p class="text-base text-gray-500 mt-0.5 font-medium">Enter the brand name below</p>
                </div>
                <button onclick="closeAddModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition-colors">
                    <i class="fas fa-times text-lg"></i>
                </button>
            </div>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="add_brand">
            <div class="p-8">
                <label class="block text-base font-bold text-gray-700 mb-2">Brand Name <span class="text-red-500">*</span></label>
                <input type="text" name="brand_name" required
                       class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all"
                       placeholder="e.g., Jabra, Logitech, Plantronics">
                <p class="text-base text-gray-400 mt-2 font-medium">Enter the headset brand name to add it to the system.</p>
            </div>
            <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white">
                <button type="button" onclick="closeAddModal()"
                        class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">
                    Cancel
                </button>
                <button type="submit"
                        class="px-6 py-3 bg-[#1e7b4b] text-white rounded-xl text-base font-bold hover:bg-[#0c4a2e] transition-colors shadow-lg inline-flex items-center gap-2 border-2 border-[#165c38]">
                    <i class="fas fa-save"></i> Add Brand
                </button>
            </div>
        </form>
    </div>
</div>


<!-- ══════════════════════════════════════════════════════════
     DELETE CONFIRMATION MODAL
══════════════════════════════════════════════════════════ -->
<div id="deleteModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md mx-4 shadow-2xl border-2 border-gray-200">
        <div class="px-8 py-5 border-b-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <h3 class="text-xl font-bold text-gray-900">Delete Headset Brand</h3>
        </div>
        <div class="p-8 text-center">
            <div class="w-20 h-20 bg-rose-100 rounded-full flex items-center justify-center mx-auto mb-5 border-4 border-rose-200">
                <i class="fas fa-trash text-xl text-rose-600"></i>
            </div>
            <p class="text-xl font-bold text-gray-900 mb-2">Are you sure?</p>
            <p class="text-base text-gray-600 mb-3 font-medium">You are about to delete this brand:</p>
            <p class="text-base font-extrabold text-gray-900 mb-4 bg-gray-50 p-3 rounded-xl border-2 border-gray-200" id="delete_brand_name"></p>
            <p class="text-base font-medium p-3 rounded-xl border-2" id="delete_warning"></p>
        </div>
        <div class="flex justify-end gap-3 px-8 py-5 border-t-2 border-gray-200 bg-gradient-to-r from-rose-50 to-white">
            <button onclick="closeDeleteModal()"
                    class="px-6 py-3 text-base font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition-colors">
                Cancel
            </button>
            <form method="POST" class="inline">
                <input type="hidden" name="delete_id" id="delete_id">
                <button type="submit" id="deleteButton"
                        class="px-6 py-3 bg-rose-600 text-white rounded-xl text-base font-bold hover:bg-rose-700 transition-colors border-2 border-rose-700 shadow-lg inline-flex items-center gap-2">
                    <i class="fas fa-trash"></i>Delete Brand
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

    const warningEl  = document.getElementById('delete_warning');
    const deleteBtn  = document.getElementById('deleteButton');

    if (usageCount > 0) {
        warningEl.innerHTML = '<i class="fas fa-exclamation-triangle mr-2"></i>Cannot delete — this brand is used by ' + usageCount + ' headset(s).';
        warningEl.className = 'text-base font-medium p-3 rounded-xl border-2 bg-red-50 text-red-800 border-red-200';
        deleteBtn.disabled = true;
        deleteBtn.classList.add('opacity-50', 'cursor-not-allowed');
    } else {
        warningEl.innerHTML = '<i class="fas fa-exclamation-triangle mr-2"></i>This action cannot be undone.';
        warningEl.className = 'text-base font-medium p-3 rounded-xl border-2 bg-rose-50 text-rose-700 border-rose-200';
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
    if (e.target.classList.contains('fixed')) { closeAddModal(); closeDeleteModal(); }
});
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') { closeAddModal(); closeDeleteModal(); }
});
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>