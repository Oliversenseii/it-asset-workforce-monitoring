<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

if (!isset($_SESSION['user_id'])) {
    if (isset($_GET['view'])) { http_response_code(403); echo 'Unauthorized'; exit(); }
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

$db = (new Database())->getConnection();
$current_user_id = $_SESSION['user_id'];

// ── STREAM PDF INLINE ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['view'])) {
    $doc_id = intval($_GET['view']);
    $stmt   = $db->prepare("SELECT * FROM headset_documents WHERE id = ?");
    $stmt->execute([$doc_id]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doc) { http_response_code(404); echo 'Document not found'; exit(); }
    $full_path = $root_path . '/' . $doc['file_path'];
    if (!file_exists($full_path)) { http_response_code(404); echo 'File missing on server'; exit(); }

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . addslashes($doc['file_name']) . '"');
    header('Content-Length: ' . filesize($full_path));
    header('Cache-Control: private, max-age=3600');
    readfile($full_path);
    exit();
}

header('Content-Type: application/json');

// ── LIST DOCS FOR HEADSET ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['headset_id'])) {
    $headset_id = intval($_GET['headset_id']);
    $stmt = $db->prepare(
        "SELECT d.id, d.file_name, d.file_size, d.created_at,
                CONCAT(u.last_name, ', ', u.first_name) as uploaded_by_name
         FROM headset_documents d
         LEFT JOIN users u ON d.uploaded_by = u.id
         WHERE d.headset_id = ?
         ORDER BY d.created_at DESC"
    );
    $stmt->execute([$headset_id]);
    $docs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($docs as &$doc) {
        $doc['file_size_formatted']  = number_format($doc['file_size'] / 1024, 1) . ' KB';
        $doc['created_at_formatted'] = date('M j, Y g:i A', strtotime($doc['created_at']));
        $doc['file_name']            = htmlspecialchars($doc['file_name']);
    }

    echo json_encode(['success' => true, 'documents' => $docs, 'count' => count($docs)]);
    exit();
}

// ── UPLOAD ───────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload') {
    $headset_id = intval($_POST['headset_id'] ?? 0);
    if (!$headset_id) { echo json_encode(['success' => false, 'message' => 'Invalid headset ID']); exit(); }

    // Verify headset exists in headset_inventory
    $chk = $db->prepare("SELECT id, serial_number FROM headset_inventory WHERE id = ?");
    $chk->execute([$headset_id]);
    if (!$chk->fetch()) { echo json_encode(['success' => false, 'message' => 'Headset not found']); exit(); }

    // File error check
    if (empty($_FILES['pdf_file']) || $_FILES['pdf_file']['error'] !== UPLOAD_ERR_OK) {
        $err_map = [
            UPLOAD_ERR_INI_SIZE   => 'File exceeds server upload limit',
            UPLOAD_ERR_FORM_SIZE  => 'File exceeds form size limit',
            UPLOAD_ERR_PARTIAL    => 'File only partially uploaded',
            UPLOAD_ERR_NO_FILE    => 'No file was uploaded',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing temporary folder',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
        ];
        $code = $_FILES['pdf_file']['error'] ?? UPLOAD_ERR_NO_FILE;
        echo json_encode(['success' => false, 'message' => $err_map[$code] ?? 'Upload failed']);
        exit();
    }

    // MIME must be PDF
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    if ($finfo->file($_FILES['pdf_file']['tmp_name']) !== 'application/pdf') {
        echo json_encode(['success' => false, 'message' => 'Only PDF files are allowed']); exit();
    }

    // Max 10 MB
    if ($_FILES['pdf_file']['size'] > 10 * 1024 * 1024) {
        echo json_encode(['success' => false, 'message' => 'File must not exceed 10 MB']); exit();
    }

    // Max 5 per headset
    $cnt = $db->prepare("SELECT COUNT(*) FROM headset_documents WHERE headset_id = ?");
    $cnt->execute([$headset_id]);
    if ($cnt->fetchColumn() >= 5) {
        echo json_encode(['success' => false, 'message' => 'Maximum of 5 PDFs per headset reached. Delete one first.']);
        exit();
    }

    // Save file
    $upload_dir = $root_path . '/assets/uploads/headset_documents/' . $headset_id . '/';
    if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);

    $orig_name   = pathinfo($_FILES['pdf_file']['name'], PATHINFO_FILENAME);
    $orig_name   = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $orig_name);
    $stored_name = $orig_name . '_' . uniqid() . '.pdf';
    $file_path   = 'assets/uploads/headset_documents/' . $headset_id . '/' . $stored_name;
    $full_path   = $root_path . '/' . $file_path;

    if (!move_uploaded_file($_FILES['pdf_file']['tmp_name'], $full_path)) {
        echo json_encode(['success' => false, 'message' => 'Failed to save file on server']); exit();
    }

    $ins = $db->prepare(
        "INSERT INTO headset_documents (headset_id, file_name, stored_name, file_path, file_size, uploaded_by)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    $ins->execute([$headset_id, $_FILES['pdf_file']['name'], $stored_name, $file_path, $_FILES['pdf_file']['size'], $current_user_id]);

    echo json_encode(['success' => true, 'message' => 'PDF uploaded successfully', 'doc_id' => $db->lastInsertId()]);
    exit();
}

// ── DELETE ───────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    $doc_id = intval($_POST['doc_id'] ?? 0);
    $stmt   = $db->prepare("SELECT * FROM headset_documents WHERE id = ?");
    $stmt->execute([$doc_id]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doc) { echo json_encode(['success' => false, 'message' => 'Document not found']); exit(); }

    $full_path = $root_path . '/' . $doc['file_path'];
    if (file_exists($full_path)) unlink($full_path);

    $db->prepare("DELETE FROM headset_documents WHERE id = ?")->execute([$doc_id]);
    echo json_encode(['success' => true, 'message' => 'Document deleted']);
    exit();
}

echo json_encode(['success' => false, 'message' => 'Invalid request']);