<?php
session_start();

if (empty($_SESSION['user_id'])) {
    header('Location: ../../index.php');
    exit();
}

$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

$db = (new Database())->getConnection();
$current_user_id = (int)$_SESSION['user_id'];

$cu_stmt = $db->prepare("SELECT id, profile_image, first_name, last_name, email, role FROM users WHERE id = ?");
$cu_stmt->execute([$current_user_id]);
$current_user = $cu_stmt->fetch(PDO::FETCH_ASSOC);

if (!$current_user) { session_destroy(); header('Location: ../../index.php'); exit(); }

$user_name    = trim(($current_user['first_name'] ?? '') . ' ' . ($current_user['last_name'] ?? ''));
$first_letter = strtoupper(substr($current_user['first_name'] ?? 'U', 0, 1));
$role         = $current_user['role'] ?? '';

$allowed_roles = ['Human Resources', 'IT Admin', 'IT Support'];
if (!in_array($role, $allowed_roles)) { header('Location: ../../index.php'); exit(); }

// ── ATTENDANCE & PTO TABLE SETUP ──────────────────────────────
date_default_timezone_set('Asia/Manila');
$today    = date('Y-m-d');
$now      = date('Y-m-d H:i:s');
$cur_year = date('Y');

$db->exec("CREATE TABLE IF NOT EXISTS `attendance_records` (
  `id` int(11) NOT NULL AUTO_INCREMENT, `user_id` int(11) NOT NULL,
  `work_date` date NOT NULL, `clock_in` datetime DEFAULT NULL, `clock_out` datetime DEFAULT NULL,
  `break1_start` datetime DEFAULT NULL, `break1_end` datetime DEFAULT NULL,
  `lunch_start` datetime DEFAULT NULL, `lunch_end` datetime DEFAULT NULL,
  `break2_start` datetime DEFAULT NULL, `break2_end` datetime DEFAULT NULL,
  `meeting_start` datetime DEFAULT NULL, `meeting_end` datetime DEFAULT NULL,
  `coaching_start` datetime DEFAULT NULL, `coaching_end` datetime DEFAULT NULL,
  `work_mode` enum('Onsite','WFH') NOT NULL DEFAULT 'Onsite',
  `special_events` text DEFAULT NULL, `total_hours` decimal(5,2) DEFAULT NULL,
  `status` enum('Present','Absent','Late','Half Day','Leave') NOT NULL DEFAULT 'Present',
  `notes` text DEFAULT NULL, `edited_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`), UNIQUE KEY `unique_user_date` (`user_id`, `work_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
foreach (['meeting_start','meeting_end','coaching_start','coaching_end'] as $col) {
    try { $db->exec("ALTER TABLE attendance_records ADD COLUMN `$col` datetime DEFAULT NULL"); } catch(Exception $e) {}
}

$db->exec("CREATE TABLE IF NOT EXISTS `pto_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `leave_type` enum('Vacation Leave','Birthday Leave','Sick Leave','Emergency Leave') NOT NULL DEFAULT 'Vacation Leave',
  `start_date` date NOT NULL, `end_date` date NOT NULL, `days_count` int(11) NOT NULL DEFAULT 1,
  `reason` text DEFAULT NULL, `med_cert` tinyint(1) NOT NULL DEFAULT 0,
  `med_cert_path` varchar(500) DEFAULT NULL,
  `status` enum('Pending','Approved','Declined','Cancelled') NOT NULL DEFAULT 'Pending',
  `admin_note` text DEFAULT NULL, `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
try { $db->exec("ALTER TABLE pto_requests ADD COLUMN `med_cert_path` varchar(500) DEFAULT NULL AFTER `med_cert`"); } catch(Exception $e) {}

$db->exec("CREATE TABLE IF NOT EXISTS `pto_balance` (
  `id` int(11) NOT NULL AUTO_INCREMENT, `user_id` int(11) NOT NULL, `year` int(4) NOT NULL,
  `total_days` int(11) NOT NULL DEFAULT 19, `used_days` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`), UNIQUE KEY `unique_user_year` (`user_id`,`year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

define('BREAK_LIMIT',  15);
define('LUNCH_LIMIT',  60);
define('COFFEE_LIMIT', 15);
define('PTO_TOTAL',    19);
define('PTO_MAX_PER_DAY', 3);

define('MED_CERT_DIR', $root_path . '/uploads/med_certs/');
if (!is_dir(MED_CERT_DIR)) { mkdir(MED_CERT_DIR, 0755, true); }

$db->prepare("INSERT IGNORE INTO pto_balance (user_id,year,total_days,used_days) VALUES (?,?,19,0)")->execute([$current_user_id,$cur_year]);

function countWorkingDays($start, $end) {
    $s = new DateTime($start); $e = new DateTime($end); $count = 0;
    while ($s <= $e) { if (!in_array($s->format('N'),[6,7])) $count++; $s->modify('+1 day'); }
    return max(1, $count);
}

function uploadMedCert($file) {
    $allowed = ['application/pdf','image/jpeg','image/jpg','image/png'];
    $allowedExt = ['pdf','jpg','jpeg','png'];
    if (!isset($file['tmp_name']) || empty($file['tmp_name'])) return ['success'=>false,'message'=>'No file uploaded.'];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $mime = mime_content_type($file['tmp_name']);
    if (!in_array($mime,$allowed)||!in_array($ext,$allowedExt)) return ['success'=>false,'message'=>'Only PDF, JPG, PNG files allowed.'];
    if ($file['size'] > 5*1024*1024) return ['success'=>false,'message'=>'File must be under 5MB.'];
    $filename = 'medcert_'.uniqid().'_'.time().'.'.$ext;
    $dest = MED_CERT_DIR . $filename;
    if (!move_uploaded_file($file['tmp_name'], $dest)) return ['success'=>false,'message'=>'Failed to save file.'];
    return ['success'=>true,'path'=>'uploads/med_certs/'.$filename];
}

// ── Create VA documents tables ────────────────────────────────
$db->exec("CREATE TABLE IF NOT EXISTS va_documents (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    va_user_id    INT NOT NULL,
    uploaded_by   INT NOT NULL,
    doc_type      VARCHAR(100) NOT NULL DEFAULT 'General',
    file_name     VARCHAR(255) NOT NULL,
    file_path     VARCHAR(500) NOT NULL,
    file_size     INT NOT NULL DEFAULT 0,
    file_mime     VARCHAR(100) NOT NULL DEFAULT 'application/octet-stream',
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_va (va_user_id),
    INDEX idx_uploader (uploaded_by)
)");

$db->exec("CREATE TABLE IF NOT EXISTS va_doc_types (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    type_name  VARCHAR(100) NOT NULL UNIQUE,
    sort_order INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
)");

$seed_check = (int)$db->query("SELECT COUNT(*) FROM va_doc_types")->fetchColumn();
if ($seed_check === 0) {
    $defaults = ['Resume / CV', 'NBI Clearance'];
    $ins_seed = $db->prepare("INSERT IGNORE INTO va_doc_types (type_name, sort_order) VALUES (?,?)");
    foreach ($defaults as $i => $d) $ins_seed->execute([$d, $i + 1]);
}

$upload_dir = $root_path . '/assets/uploads/va_documents/';
if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);

// ══════════════════════════════════════════════════════════════
// POST HANDLERS
// ══════════════════════════════════════════════════════════════

// ── ATTENDANCE ACTIONS ────────────────────────────────────────
$time_actions = ['clock_in','clock_out','break1_start','break1_end','lunch_start','lunch_end',
                 'break2_start','break2_end','meeting_start','meeting_end','coaching_start','coaching_end'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    if (in_array($action, $time_actions)) {
        header('Content-Type: application/json');
        $work_date = $_POST['work_date'] ?? $today;
        $work_mode = $_POST['work_mode'] ?? 'Onsite';
        $rec = $db->prepare("SELECT * FROM attendance_records WHERE user_id=? AND work_date=?");
        $rec->execute([$current_user_id, $work_date]);
        $record = $rec->fetch(PDO::FETCH_ASSOC);
        if (!$record) {
            if ($action !== 'clock_in') { echo json_encode(['success'=>false,'message'=>'Clock in first.']); exit(); }
            $db->prepare("INSERT INTO attendance_records (user_id,work_date,work_mode,status) VALUES (?,?,?,'Present')")->execute([$current_user_id,$work_date,$work_mode]);
            $r2 = $db->prepare("SELECT * FROM attendance_records WHERE id=?"); $r2->execute([$db->lastInsertId()]);
            $record = $r2->fetch(PDO::FETCH_ASSOC);
        }
        $err = null;
        switch ($action) {
            case 'clock_in':      if ($record['clock_in'])  $err='Already clocked in.'; break;
            case 'break1_start':  if (!$record['clock_in']) $err='Clock in first.'; elseif ($record['clock_out']) $err='Already clocked out.'; elseif ($record['break1_start']) $err='Break already started.'; break;
            case 'break1_end':    if (!$record['break1_start']) $err='Start break first.'; elseif ($record['break1_end']) $err='Break already ended.'; break;
            case 'lunch_start':   if (!$record['break1_end']) $err='End break first.'; elseif ($record['clock_out']) $err='Already clocked out.'; elseif ($record['lunch_start']) $err='Lunch already started.'; break;
            case 'lunch_end':     if (!$record['lunch_start']) $err='Start lunch first.'; elseif ($record['lunch_end']) $err='Lunch already ended.'; break;
            case 'break2_start':  if (!$record['lunch_end']) $err='End lunch first.'; elseif ($record['clock_out']) $err='Already clocked out.'; elseif ($record['break2_start']) $err='Coffee already started.'; break;
            case 'break2_end':    if (!$record['break2_start']) $err='Start coffee first.'; elseif ($record['break2_end']) $err='Coffee already ended.'; break;
            case 'meeting_start': if (!$record['clock_in']) $err='Clock in first.'; elseif ($record['clock_out']) $err='Already clocked out.'; elseif ($record['meeting_start']) $err='Meeting already started.'; break;
            case 'meeting_end':   if (!$record['meeting_start']) $err='Start meeting first.'; elseif ($record['meeting_end']) $err='Meeting already ended.'; break;
            case 'coaching_start':if (!$record['clock_in']) $err='Clock in first.'; elseif ($record['clock_out']) $err='Already clocked out.'; elseif ($record['coaching_start']) $err='Coaching already started.'; break;
            case 'coaching_end':  if (!$record['coaching_start']) $err='Start coaching first.'; elseif ($record['coaching_end']) $err='Coaching already ended.'; break;
            case 'clock_out':     if (!$record['clock_in']) $err='Clock in first.'; elseif ($record['clock_out']) $err='Already clocked out.'; break;
        }
        if ($err) { echo json_encode(['success'=>false,'message'=>$err]); exit(); }
        $db->prepare("UPDATE attendance_records SET `{$action}`=?,work_mode=?,updated_at=NOW() WHERE id=?")->execute([$now,$work_mode,$record['id']]);
        if ($action==='clock_out' && $record['clock_in']) {
            $ci=new DateTime($record['clock_in']); $co=new DateTime($now); $df=$co->diff($ci);
            $db->prepare("UPDATE attendance_records SET total_hours=? WHERE id=?")->execute([$df->h+($df->i/60)+($df->days*24),$record['id']]);
        }
        $upd=$db->prepare("SELECT * FROM attendance_records WHERE id=?"); $upd->execute([$record['id']]);
        echo json_encode(['success'=>true,'record'=>$upd->fetch(PDO::FETCH_ASSOC),'message'=>ucwords(str_replace('_',' ',$action)).' recorded!']); exit();
    }

    // ── PTO SUBMIT ────────────────────────────────────────────
    if ($action === 'pto_submit') {
        header('Content-Type: application/json');
        $leave_type = $_POST['leave_type'] ?? 'Vacation Leave';
        $start_date = $_POST['start_date'] ?? '';
        $end_date   = $_POST['end_date']   ?? $start_date;
        $reason     = trim($_POST['reason'] ?? '');
        $med_cert   = isset($_POST['med_cert']) ? 1 : 0;
        $med_cert_path = null;
        if (!$start_date) { echo json_encode(['success'=>false,'message'=>'Start date required.']); exit(); }
        if ($start_date > $end_date) { echo json_encode(['success'=>false,'message'=>'End date must be >= start date.']); exit(); }
        if ($leave_type === 'Sick Leave' && isset($_FILES['med_cert_file']) && !empty($_FILES['med_cert_file']['tmp_name'])) {
            $upload = uploadMedCert($_FILES['med_cert_file']);
            if (!$upload['success']) { echo json_encode(['success'=>false,'message'=>$upload['message']]); exit(); }
            $med_cert_path = $upload['path']; $med_cert = 1;
        }
        $days = countWorkingDays($start_date, $end_date);
        $bal_row = $db->prepare("SELECT * FROM pto_balance WHERE user_id=? AND year=?");
        $bal_row->execute([$current_user_id, date('Y', strtotime($start_date))]);
        $bal = $bal_row->fetch(PDO::FETCH_ASSOC);
        $remaining = $bal ? ($bal['total_days'] - $bal['used_days']) : PTO_TOTAL;
        if ($days > $remaining) { echo json_encode(['success'=>false,'message'=>"Not enough PTO balance. You have {$remaining} day(s) left but requested {$days}."]); exit(); }
        $ovlp = $db->prepare("SELECT id FROM pto_requests WHERE user_id=? AND status IN ('Pending','Approved') AND start_date<=? AND end_date>=?");
        $ovlp->execute([$current_user_id, $end_date, $start_date]);
        if ($ovlp->fetch()) { echo json_encode(['success'=>false,'message'=>'You already have an overlapping PTO request.']); exit(); }
        $db->prepare("INSERT INTO pto_requests (user_id,leave_type,start_date,end_date,days_count,reason,med_cert,med_cert_path,status) VALUES (?,?,?,?,?,?,?,?,'Pending')")
           ->execute([$current_user_id,$leave_type,$start_date,$end_date,$days,$reason,$med_cert,$med_cert_path]);
        echo json_encode(['success'=>true,'message'=>'PTO request submitted! Waiting for approval.','days'=>$days]); exit();
    }

    // ── PTO CANCEL ────────────────────────────────────────────
    if ($action === 'pto_cancel') {
        header('Content-Type: application/json');
        $pto_id = (int)($_POST['pto_id'] ?? 0);
        $row = $db->prepare("SELECT * FROM pto_requests WHERE id=? AND user_id=?");
        $row->execute([$pto_id, $current_user_id]);
        $pto = $row->fetch(PDO::FETCH_ASSOC);
        if (!$pto) { echo json_encode(['success'=>false,'message'=>'Request not found.']); exit(); }
        if (!in_array($pto['status'],['Pending','Approved'])) { echo json_encode(['success'=>false,'message'=>'Cannot cancel.']); exit(); }
        $db->prepare("UPDATE pto_requests SET status='Cancelled',updated_at=NOW() WHERE id=?")->execute([$pto_id]);
        if ($pto['status']==='Approved') {
            $yr = date('Y', strtotime($pto['start_date']));
            $db->prepare("UPDATE pto_balance SET used_days=GREATEST(0,used_days-?) WHERE user_id=? AND year=?")->execute([$pto['days_count'],$current_user_id,$yr]);
        }
        echo json_encode(['success'=>true,'message'=>'PTO request cancelled.']); exit();
    }

    // ── VA DOC AJAX: add doc type ─────────────────────────────
    if ($action === 'add_doc_type') {
        header('Content-Type: application/json');
        $name = trim($_POST['type_name'] ?? '');
        if (empty($name)) { echo json_encode(['success' => false, 'message' => 'Name required.']); exit(); }
        try {
            $max_order = $db->query("SELECT COALESCE(MAX(sort_order),0)+1 FROM va_doc_types")->fetchColumn();
            $db->prepare("INSERT INTO va_doc_types (type_name, sort_order) VALUES (?,?)")->execute([$name, $max_order]);
            echo json_encode(['success' => true, 'message' => 'Document type added.']);
        } catch (Exception $e) {
            echo json_encode(['success' => false, 'message' => 'Already exists.']);
        }
        exit();
    }

    // ── VA DOC AJAX: delete doc type ─────────────────────────
    if ($action === 'delete_doc_type') {
        header('Content-Type: application/json');
        $id = (int)($_POST['type_id'] ?? 0);
        $tn = $db->prepare("SELECT type_name FROM va_doc_types WHERE id=?");
        $tn->execute([$id]);
        $row = $tn->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['success' => false, 'message' => 'Type not found.']); exit(); }
        $uc = $db->prepare("SELECT COUNT(*) FROM va_documents WHERE doc_type = ?");
        $uc->execute([$row['type_name']]);
        if ((int)$uc->fetchColumn() > 0) {
            echo json_encode(['success' => false, 'message' => 'Cannot delete — files exist using this type. Remove those files first.']);
            exit();
        }
        $db->prepare("DELETE FROM va_doc_types WHERE id=?")->execute([$id]);
        echo json_encode(['success' => true]);
        exit();
    }

    // ── VA DOC AJAX: upload ───────────────────────────────────
    if ($action === 'upload_doc') {
        header('Content-Type: application/json');
        $va_id      = (int)($_POST['va_id']      ?? 0);
        $doc_type   = trim($_POST['doc_type']    ?? 'Other');
        $replace_id = (int)($_POST['replace_id'] ?? 0);
        if (!$va_id) { echo json_encode(['success' => false, 'message' => 'Invalid VA.']); exit(); }
        if (empty($_FILES['doc_file']['name'])) { echo json_encode(['success' => false, 'message' => 'No file selected.']); exit(); }
        $allowed_mime = ['application/pdf', 'image/jpeg', 'image/jpg', 'image/png'];
        $allowed_ext  = ['pdf', 'jpg', 'jpeg', 'png'];
        $file  = $_FILES['doc_file'];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($mime, $allowed_mime) || !in_array($ext, $allowed_ext))
            { echo json_encode(['success' => false, 'message' => 'Only PDF, JPG, PNG allowed.']); exit(); }
        if ($file['size'] > 10 * 1024 * 1024)
            { echo json_encode(['success' => false, 'message' => 'Max 10MB.']); exit(); }
        if (!$replace_id) {
            $type_check = $db->prepare("SELECT id FROM va_documents WHERE va_user_id=? AND doc_type=? LIMIT 1");
            $type_check->execute([$va_id, $doc_type]);
            if ($type_check->fetch()) {
                echo json_encode(['success' => false, 'message' => 'A file for "' . $doc_type . '" already exists. Use the Replace button instead.']);
                exit();
            }
            $cnt = $db->prepare("SELECT COUNT(*) FROM va_documents WHERE va_user_id = ?");
            $cnt->execute([$va_id]);
            if ((int)$cnt->fetchColumn() >= 30)
                { echo json_encode(['success' => false, 'message' => 'Max 30 files per VA.']); exit(); }
        }
        $safe  = preg_replace('/[^a-zA-Z0-9._-]/', '_', $file['name']);
        $uname = $va_id . '_' . time() . '_' . $safe;
        $dest  = $upload_dir . $uname;
        if (!move_uploaded_file($file['tmp_name'], $dest))
            { echo json_encode(['success' => false, 'message' => 'Upload failed.']); exit(); }
        if ($replace_id) {
            $old = $db->prepare("SELECT file_path FROM va_documents WHERE id=? AND va_user_id=?");
            $old->execute([$replace_id, $va_id]);
            $old_row = $old->fetch(PDO::FETCH_ASSOC);
            if ($old_row) {
                $old_fp = $root_path . '/' . $old_row['file_path'];
                if (file_exists($old_fp)) @unlink($old_fp);
            }
            $upd = $db->prepare("UPDATE va_documents SET file_name=?, file_path=?, file_size=?, file_mime=?, uploaded_by=?, created_at=NOW() WHERE id=? AND va_user_id=?");
            $upd->execute([$file['name'], 'assets/uploads/va_documents/' . $uname, $file['size'], $mime, $current_user_id, $replace_id, $va_id]);
            echo json_encode(['success' => true, 'message' => 'File replaced successfully.']);
        } else {
            $ins = $db->prepare("INSERT INTO va_documents (va_user_id, uploaded_by, doc_type, file_name, file_path, file_size, file_mime) VALUES (?,?,?,?,?,?,?)");
            $ins->execute([$va_id, $current_user_id, $doc_type, $file['name'], 'assets/uploads/va_documents/' . $uname, $file['size'], $mime]);
            echo json_encode(['success' => true, 'message' => 'Uploaded successfully.']);
        }
        exit();
    }

    // ── VA DOC AJAX: delete doc ───────────────────────────────
    if ($action === 'delete_doc') {
        header('Content-Type: application/json');
        $doc_id = (int)($_POST['doc_id'] ?? 0);
        $d = $db->prepare("SELECT * FROM va_documents WHERE id = ?");
        $d->execute([$doc_id]);
        $row = $d->fetch(PDO::FETCH_ASSOC);
        if (!$row) { echo json_encode(['success' => false, 'message' => 'Not found.']); exit(); }
        $fp = $root_path . '/' . $row['file_path'];
        if (file_exists($fp)) @unlink($fp);
        $db->prepare("DELETE FROM va_documents WHERE id = ?")->execute([$doc_id]);
        echo json_encode(['success' => true]);
        exit();
    }
}

// ══════════════════════════════════════════════════════════════
// GET / AJAX HANDLERS
// ══════════════════════════════════════════════════════════════

// ── Attendance calendar ───────────────────────────────────────
if (isset($_GET['get_calendar'])) {
    header('Content-Type: application/json');
    $month=$_GET['month']??date('Y-m');
    $start=$month.'-01'; $end=date('Y-m-t',strtotime($start));
    $s=$db->prepare("SELECT * FROM attendance_records WHERE user_id=? AND work_date BETWEEN ? AND ?");
    $s->execute([$current_user_id,$start,$end]);
    $rows=$s->fetchAll(PDO::FETCH_ASSOC); $idx=[]; foreach($rows as $r) $idx[$r['work_date']]=$r;
    echo json_encode($idx); exit();
}

// ── PTO calendar ─────────────────────────────────────────────
if (isset($_GET['get_pto_calendar'])) {
    header('Content-Type: application/json');
    $month=$_GET['month']??date('Y-m');
    $start=$month.'-01'; $end=date('Y-m-t',strtotime($start));
    $s=$db->prepare("SELECT pr.id,pr.user_id,pr.leave_type,pr.start_date,pr.end_date,pr.days_count,pr.status,u.first_name,u.last_name
        FROM pto_requests pr JOIN users u ON pr.user_id=u.id
        WHERE pr.status IN ('Approved','Pending') AND pr.start_date<=? AND pr.end_date>=?
        ORDER BY pr.start_date");
    $s->execute([$end,$start]);
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); exit();
}

// ── PTO balance ───────────────────────────────────────────────
if (isset($_GET['get_pto_balance'])) {
    header('Content-Type: application/json');
    $yr=$_GET['year']??$cur_year;
    $db->prepare("INSERT IGNORE INTO pto_balance (user_id,year,total_days,used_days) VALUES (?,?,19,0)")->execute([$current_user_id,$yr]);
    $row=$db->prepare("SELECT * FROM pto_balance WHERE user_id=? AND year=?");
    $row->execute([$current_user_id,$yr]);
    echo json_encode($row->fetch(PDO::FETCH_ASSOC)); exit();
}

// ── PTO history ───────────────────────────────────────────────
if (isset($_GET['get_pto_history'])) {
    header('Content-Type: application/json');
    $yr=$_GET['year']??$cur_year;
    $s=$db->prepare("SELECT pr.*, u.first_name, u.last_name,
        ru.first_name AS rev_first, ru.last_name AS rev_last
        FROM pto_requests pr JOIN users u ON pr.user_id=u.id
        LEFT JOIN users ru ON pr.reviewed_by=ru.id
        WHERE pr.user_id=? AND YEAR(pr.start_date)=?
        ORDER BY pr.created_at DESC");
    $s->execute([$current_user_id,$yr]);
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); exit();
}

// ── Med cert viewer ───────────────────────────────────────────
if (isset($_GET['view_med_cert'])) {
    $pto_id=(int)($_GET['view_med_cert']??0);
    $row=$db->prepare("SELECT * FROM pto_requests WHERE id=? AND user_id=?");
    $row->execute([$pto_id,$current_user_id]);
    $pto=$row->fetch(PDO::FETCH_ASSOC);
    if (!$pto||empty($pto['med_cert_path'])) { http_response_code(404); exit('Not found'); }
    $full=$root_path.'/'.$pto['med_cert_path'];
    if (!file_exists($full)) { http_response_code(404); exit('File missing'); }
    header('Content-Type: '.mime_content_type($full));
    header('Content-Disposition: inline; filename="'.basename($full).'"');
    readfile($full); exit();
}

// ── VA doc types ──────────────────────────────────────────────
if (isset($_GET['get_doc_types'])) {
    header('Content-Type: application/json');
    $types = $db->query("SELECT * FROM va_doc_types ORDER BY sort_order ASC, type_name ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($types as &$t) {
        $uc = $db->prepare("SELECT COUNT(*) FROM va_documents WHERE doc_type = ?");
        $uc->execute([$t['type_name']]);
        $t['usage_count'] = (int)$uc->fetchColumn();
    }
    unset($t);
    echo json_encode($types);
    exit();
}

// ── VA doc types for specific VA ─────────────────────────────
if (isset($_GET['get_doc_types_for_va'])) {
    header('Content-Type: application/json');
    $va_id = (int)$_GET['get_doc_types_for_va'];
    $all_types = $db->query("SELECT type_name FROM va_doc_types ORDER BY sort_order ASC, type_name ASC")->fetchAll(PDO::FETCH_COLUMN);
    $taken_stmt = $db->prepare("SELECT doc_type, id, file_name FROM va_documents WHERE va_user_id = ?");
    $taken_stmt->execute([$va_id]);
    $taken_rows = $taken_stmt->fetchAll(PDO::FETCH_ASSOC);
    $taken_map = [];
    foreach ($taken_rows as $tr) {
        $taken_map[$tr['doc_type']] = ['id' => $tr['id'], 'file_name' => $tr['file_name']];
    }
    $result = [];
    foreach ($all_types as $t) {
        $result[] = [
            'type_name' => $t,
            'taken'     => isset($taken_map[$t]),
            'doc_id'    => $taken_map[$t]['id'] ?? null,
            'file_name' => $taken_map[$t]['file_name'] ?? null,
        ];
    }
    echo json_encode($result);
    exit();
}

// ── VA docs list ──────────────────────────────────────────────
if (isset($_GET['get_docs'])) {
    header('Content-Type: application/json');
    $va_id = (int)$_GET['get_docs'];
    $total_types = (int)$db->query("SELECT COUNT(*) FROM va_doc_types")->fetchColumn();
    $stmt = $db->prepare("SELECT d.*, u.first_name as uploader_first, u.last_name as uploader_last
        FROM va_documents d LEFT JOIN users u ON d.uploaded_by = u.id
        WHERE d.va_user_id = ? ORDER BY d.doc_type ASC, d.created_at DESC");
    $stmt->execute([$va_id]);
    $docs = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($docs as &$doc) {
        $doc['file_size_formatted']  = formatBytes($doc['file_size']);
        $doc['created_at_formatted'] = date('M d, Y', strtotime($doc['created_at']));
        $doc['uploader_name']        = trim($doc['uploader_first'] . ' ' . $doc['uploader_last']);
        $doc['ext']                  = strtolower(pathinfo($doc['file_name'], PATHINFO_EXTENSION));
    }
    unset($doc);
    $filled_types = count(array_unique(array_column($docs, 'doc_type')));
    echo json_encode([
        'success'      => true,
        'documents'    => $docs,
        'count'        => count($docs),
        'total_types'  => $total_types,
        'filled_types' => $filled_types,
    ]);
    exit();
}

// ── Serve VA doc file ─────────────────────────────────────────
if (isset($_GET['view_doc'])) {
    $doc_id = (int)$_GET['view_doc'];
    $d = $db->prepare("SELECT * FROM va_documents WHERE id = ?");
    $d->execute([$doc_id]);
    $row = $d->fetch(PDO::FETCH_ASSOC);
    if (!$row) { http_response_code(404); exit(); }
    $fp = $root_path . '/' . $row['file_path'];
    if (!file_exists($fp)) { http_response_code(404); exit(); }
    header('Content-Type: ' . $row['file_mime']);
    header('Content-Disposition: inline; filename="' . $row['file_name'] . '"');
    header('Content-Length: ' . filesize($fp));
    readfile($fp);
    exit();
}

function formatBytes($b) {
    if ($b >= 1048576) return round($b / 1048576, 1) . ' MB';
    if ($b >= 1024)    return round($b / 1024, 0) . ' KB';
    return $b . ' B';
}

// ══════════════════════════════════════════════════════════════
// PAGE DATA
// ══════════════════════════════════════════════════════════════

// ── Today's attendance ────────────────────────────────────────
$today_stmt=$db->prepare("SELECT * FROM attendance_records WHERE user_id=? AND work_date=?");
$today_stmt->execute([$current_user_id,$today]);
$today_record=$today_stmt->fetch(PDO::FETCH_ASSOC);

// ── PTO balance ───────────────────────────────────────────────
$bal_stmt=$db->prepare("SELECT * FROM pto_balance WHERE user_id=? AND year=?");
$bal_stmt->execute([$current_user_id,$cur_year]);
$my_balance=$bal_stmt->fetch(PDO::FETCH_ASSOC)?:['total_days'=>19,'used_days'=>0];
$my_remaining=$my_balance['total_days']-$my_balance['used_days'];

// ── VA document tab filters ───────────────────────────────────
$total_vas   = $db->query("SELECT COUNT(*) FROM users WHERE role='Virtual Assistant' AND is_archived=0")->fetchColumn();
$total_types = (int)$db->query("SELECT COUNT(*) FROM va_doc_types")->fetchColumn();

$search   = trim($_GET['search']  ?? '');
$office_f = $_GET['office'] ?? '';
$wave_f   = $_GET['wave']   ?? '';
$page     = max(1, (int)($_GET['page'] ?? 1));
$limit    = 15;
$offset   = ($page - 1) * $limit;

$where  = "WHERE u.role='Virtual Assistant' AND u.is_archived=0";
$params = [];
if (!empty($office_f)) { $where .= " AND u.office=?";  $params[] = $office_f; }
if (!empty($wave_f))   { $where .= " AND u.wave=?";    $params[] = (int)$wave_f; }
if (!empty($search)) {
    $where .= " AND (u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ?)";
    $sp = "%$search%"; array_push($params, $sp, $sp, $sp);
}

$cnt_stmt = $db->prepare("SELECT COUNT(*) as total FROM users u $where");
$cnt_stmt->execute($params);
$total_filtered = (int)$cnt_stmt->fetch(PDO::FETCH_ASSOC)['total'];
$total_pages    = max(1, ceil($total_filtered / $limit));

$va_stmt = $db->prepare("
    SELECT u.*,
        (SELECT COUNT(*) FROM va_documents d WHERE d.va_user_id=u.id) AS total_docs,
        (SELECT COUNT(DISTINCT d2.doc_type) FROM va_documents d2 WHERE d2.va_user_id=u.id) AS filled_types
    FROM users u $where
    ORDER BY u.last_name ASC, u.first_name ASC
    LIMIT ? OFFSET ?
");
$pi = 1;
foreach ($params as $p) $va_stmt->bindValue($pi++, $p, PDO::PARAM_STR);
$va_stmt->bindValue($pi++, $limit,  PDO::PARAM_INT);
$va_stmt->bindValue($pi,   $offset, PDO::PARAM_INT);
$va_stmt->execute();
$vas = $va_stmt->fetchAll(PDO::FETCH_ASSOC);

$doc_types = $db->query("SELECT type_name FROM va_doc_types ORDER BY sort_order ASC, type_name ASC")->fetchAll(PDO::FETCH_COLUMN);
if (empty($doc_types)) $doc_types = ['Other'];

// ── Team assignment tab data ──────────────────────────────────
$team_search   = trim($_GET['team_search'] ?? '');
$team_office   = $_GET['team_office'] ?? '';
$team_status   = $_GET['team_status'] ?? 'all';
$team_tl       = $_GET['team_tl'] ?? '';

$ta_where  = "WHERE u.role='Virtual Assistant' AND u.is_archived=0";
$ta_params = [];
if (!empty($team_office)) { $ta_where .= " AND u.office=?"; $ta_params[] = $team_office; }
if (!empty($team_tl))     { $ta_where .= " AND u.team_leader_id=?"; $ta_params[] = (int)$team_tl; }
if ($team_status === 'assigned')   { $ta_where .= " AND u.team_leader_id IS NOT NULL"; }
if ($team_status === 'unassigned') { $ta_where .= " AND u.team_leader_id IS NULL"; }
if (!empty($team_search)) {
    $ta_where .= " AND (u.first_name LIKE ? OR u.last_name LIKE ? OR u.email LIKE ?)";
    $ts = "%$team_search%"; array_push($ta_params, $ts, $ts, $ts);
}

$ta_stmt = $db->prepare("
    SELECT u.id, u.first_name, u.middle_name, u.last_name, u.email, u.office, u.profile_image, u.wave,
           tl.first_name AS tl_first, tl.last_name AS tl_last, tl.id AS tl_id, tl.office AS tl_office
    FROM users u
    LEFT JOIN users tl ON u.team_leader_id = tl.id AND tl.is_archived = 0
    $ta_where
    ORDER BY u.last_name ASC, u.first_name ASC
");
$ta_stmt->execute($ta_params);
$team_vas = $ta_stmt->fetchAll(PDO::FETCH_ASSOC);

$all_tls = $db->query("SELECT id, first_name, last_name, office FROM users WHERE role='Team Leader' AND is_archived=0 ORDER BY last_name, first_name")->fetchAll(PDO::FETCH_ASSOC);

$wave_colors = [
    1  => 'bg-blue-100 text-blue-800 border-blue-300',
    2  => 'bg-purple-100 text-purple-800 border-purple-300',
    3  => 'bg-rose-100 text-rose-800 border-rose-300',
    4  => 'bg-amber-100 text-amber-800 border-amber-300',
    5  => 'bg-teal-100 text-teal-800 border-teal-300',
    6  => 'bg-indigo-100 text-indigo-800 border-indigo-300',
    7  => 'bg-orange-100 text-orange-800 border-orange-300',
    8  => 'bg-pink-100 text-pink-800 border-pink-300',
    9  => 'bg-cyan-100 text-cyan-800 border-cyan-300',
    10 => 'bg-lime-100 text-lime-800 border-lime-300',
];

// ── Active tabs ───────────────────────────────────────────────
$allowed_main_tabs = ['attendance','documents','teams'];
$main_tab = in_array($_GET['tab'] ?? 'attendance', $allowed_main_tabs) ? ($_GET['tab'] ?? 'attendance') : 'attendance';

$allowed_att = ['my','history','pto'];
$view_mode = in_array($_GET['view'] ?? 'my', $allowed_att) ? ($_GET['view'] ?? 'my') : 'my';

$tr          = $today_record;
$clocked_out = $tr && $tr['clock_out'];
$working     = $tr && $tr['clock_in'] && !$clocked_out;
$SC=['Present'=>'bg-emerald-100 text-emerald-800 border-emerald-300','Late'=>'bg-amber-100 text-amber-800 border-amber-300','Absent'=>'bg-red-100 text-red-800 border-red-300','Half Day'=>'bg-blue-100 text-blue-800 border-blue-300','Leave'=>'bg-rose-100 text-rose-800 border-rose-300'];
$cur_status  = $tr ? $tr['status'] : '—';
$sc_cls      = $SC[$cur_status]??'bg-gray-100 text-gray-600 border-gray-300';

// ── HR user's assigned equipment ──────────────────────────────
$hr_laptop = $hr_pc = $hr_headset = null;

$stmt = $db->prepare("SELECT laptop_name, laptop_serial, laptop_number, charger_serial, charger_number FROM laptop_inventory WHERE user_id = ? AND status = 'Active' LIMIT 1");
$stmt->execute([$current_user_id]);
$hr_laptop = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

$stmt = $db->prepare("SELECT pc_number, pc_cpu, pc_ram, pc_mobo, ip_address FROM pc_inventory WHERE user_id = ? AND condition_status = 'Used' LIMIT 1");
$stmt->execute([$current_user_id]);
$hr_pc = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

$stmt = $db->prepare("SELECT serial_number, brand FROM headset_inventory WHERE user_id = ? AND status = 'Used' LIMIT 1");
$stmt->execute([$current_user_id]);
$hr_headset = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

require_once $root_path . '/includes/header.php';
require_once $root_path . '/includes/sidebar.php';
?>

<div class="lg:ml-72 min-h-screen bg-gray-50 p-4 sm:p-6 lg:p-8">

    <!-- PAGE HEADER -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-6 pb-5 border-b-2 border-gray-200">
        <div>
            <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">HR Dashboard</h1>
            <p id="live-date-sub" class="text-m text-gray-600 mt-1"><?php echo date('l, F j, Y'); ?> - Philippines Standard Time</p>
        </div>
        <div class="flex items-center gap-3 flex-wrap">
            <!-- Timer Bar -->
            <div id="timer-bar" class="flex items-center justify-between gap-3 border-2 border-gray-200 rounded-xl px-4 py-2 bg-white min-w-[180px]">
                <div>
                    <div id="tb-label" class="text-base font-black uppercase tracking-widest text-gray-400">No Active Session</div>
                    <div id="tb-hint"  class="text-base font-bold text-gray-400 mt-0.5"></div>
                </div>
                <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 animate-pulse flex-shrink-0"></span>
                <div id="tb-val" class="font-mono text-lg font-black text-gray-800">—</div>
            </div>
            <!-- Profile Card -->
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
                        <span class="px-2 sm:px-3 py-1 bg-emerald-50 text-emerald-700 rounded-full text-base font-bold border-2 border-emerald-200 whitespace-nowrap"><?php echo htmlspecialchars($role); ?></span>
                    </div>
                    <span class="text-m text-gray-500 mt-0.5 truncate"><?php echo htmlspecialchars($_SESSION['user_email'] ?? ''); ?></span>
                </div>
                <a href="settings.php" class="ml-auto sm:ml-2 p-2 text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-lg transition-colors flex-shrink-0">
                    <i class="fas fa-cog text-xl"></i>
                </a>
            </div>
        </div>
    </div>

    <!-- MAIN TABS -->
    <div class="flex items-end border-b-2 border-gray-200 mb-6 gap-1 overflow-x-auto">
        <button onclick="setMainTab('attendance')" id="maintab-attendance"
            class="px-6 py-3 text-base font-bold rounded-t-xl border-2 border-b-0 transition-all -mb-0.5 whitespace-nowrap
                   <?php echo $main_tab==='attendance' ? 'bg-emerald-600 text-white border-emerald-600' : 'bg-white text-gray-500 border-gray-200 hover:bg-gray-50'; ?>">
            <i class="fas fa-clock mr-2"></i>Attendance
        </button>
        <button onclick="setMainTab('documents')" id="maintab-documents"
            class="px-6 py-3 text-base font-bold rounded-t-xl border-2 border-b-0 transition-all -mb-0.5 whitespace-nowrap
                   <?php echo $main_tab==='documents' ? 'bg-emerald-600 text-white border-emerald-600' : 'bg-white text-gray-500 border-gray-200 hover:bg-gray-50'; ?>">
            <i class="fas fa-folder-open mr-2"></i>Documents
        </button>
        <button onclick="setMainTab('teams')" id="maintab-teams"
            class="px-6 py-3 text-base font-bold rounded-t-xl border-2 border-b-0 transition-all -mb-0.5 whitespace-nowrap
                   <?php echo $main_tab==='teams' ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-gray-500 border-gray-200 hover:bg-gray-50'; ?>">
            <i class="fas fa-users-cog mr-2"></i>Team Assignments
        </button>
        <button onclick="setMainTab('equipment')" id="maintab-equipment"
            class="px-6 py-3 text-base font-bold rounded-t-xl border-2 border-b-0 transition-all -mb-0.5 whitespace-nowrap
                   <?php echo $main_tab==='equipment' ? 'bg-orange-500 text-white border-orange-500' : 'bg-white text-gray-500 border-gray-200 hover:bg-gray-50'; ?>">
            <i class="fas fa-laptop mr-2"></i>My Equipment
        </button>
    </div>


    <!-- ══════════════════════════════════════════════════════
         ATTENDANCE TAB
    ══════════════════════════════════════════════════════ -->
    <div id="maintab-content-attendance" style="display:<?php echo $main_tab==='attendance'?'block':'none';?>;">

        <!-- Attendance sub-tabs -->
        <div class="flex items-center border-b-2 border-gray-100 mb-5 overflow-x-auto gap-1">
            <?php
            $att_tabs=['my'=>'My Log','history'=>'My History','pto'=>'Paid Time Off'];
            foreach($att_tabs as $tv=>$tl_label):
                $isA=$view_mode===$tv;
            ?>
            <button onclick="setView('<?php echo $tv;?>')" id="tab-<?php echo $tv;?>"
                class="px-4 py-2 text-base font-black whitespace-nowrap flex-shrink-0 border-b-4 -mb-0.5 transition-all
                       <?php echo $isA?'text-emerald-700 border-emerald-600':'text-gray-500 hover:text-gray-700 border-transparent';?>">
                <?php echo $tl_label;?>
            </button>
            <?php endforeach;?>
        </div>

        <!-- ════ MY LOG ════ -->
        <div id="view-my" style="display:<?php echo $view_mode==='my'?'block':'none';?>;">
        <div class="grid grid-cols-1 lg:grid-cols-[1fr_300px] border-2 border-gray-200 rounded-2xl overflow-hidden bg-white">

            <!-- LEFT PANEL -->
            <div class="border-b-2 lg:border-b-0 lg:border-r-2 border-gray-200 p-6 flex flex-col gap-5">
                <div class="flex items-center justify-between flex-wrap gap-3">
                    <div class="flex items-center gap-3 flex-wrap">
                        <div id="clock-status" class="flex items-center gap-2 px-3 py-1.5 rounded-xl border-2 text-base font-black
                            <?php echo $working?'border-emerald-300 text-emerald-700':'border-gray-200 text-gray-400';?>">
                            <span class="w-2 h-2 rounded-full <?php echo $working?'bg-emerald-500 animate-pulse':'bg-gray-300';?>"></span>
                            <?php echo $working?'Working':($clocked_out?'Shift Ended':'Not Clocked In');?>
                        </div>
                        <div id="my-status-cell">
                            <?php if($tr): ?>
                            <span class="inline-block px-3 py-1 rounded-lg border-2 text-base font-black <?php echo $sc_cls;?>"><?php echo htmlspecialchars($cur_status);?></span>
                            <?php endif;?>
                        </div>
                    </div>
                    <select id="work-mode-select"
                        class="border-2 border-gray-200 rounded-xl px-3 py-2 text-base font-bold text-gray-700 bg-white cursor-pointer outline-none focus:border-emerald-400
                        <?php echo($tr&&$tr['clock_in'])?'opacity-50 pointer-events-none':'';?>">
                        <option value="Onsite" <?php echo(!$tr||$tr['work_mode']==='Onsite')?'selected':'';?>>🏢 Onsite</option>
                        <option value="WFH"    <?php echo($tr&&$tr['work_mode']==='WFH')?'selected':'';?>>🏠 WFH</option>
                    </select>
                </div>
                <div>
                    <p class="text-base font-black text-gray-400 uppercase tracking-widest mb-3">Log Your Activity</p>
                    <div class="grid grid-cols-2 gap-3" id="btn-grid"></div>
                </div>
                <div>
                    <p class="text-base font-black text-gray-400 uppercase tracking-widest mb-2">Logged Today</p>
                    <div class="overflow-x-auto">
                        <table class="w-full border-collapse">
                            <thead>
                                <tr>
                                    <th class="bg-[#1e3a5f] text-white text-left font-black text-base uppercase tracking-wide px-3 py-2.5 border border-blue-900">Activity</th>
                                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-2.5 border border-blue-900 text-center">Start</th>
                                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-2.5 border border-blue-900 text-center">End</th>
                                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-2.5 border border-blue-900 text-center">Duration</th>
                                </tr>
                            </thead>
                            <tbody id="logged-body">
                                <tr><td colspan="4" class="px-3 py-4 text-center text-gray-400 italic text-base border border-blue-100 bg-blue-50">No entries yet.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- RIGHT PANEL -->
            <div class="p-5 flex flex-col gap-3 bg-white">
                <div class="text-base font-black uppercase tracking-widest text-[#1e3a5f] pb-2.5 border-b-2 border-gray-200 mb-1">Today's Summary</div>
                <div id="sr-working" class="border-2 border-gray-200 rounded-xl px-3.5 py-3 flex flex-col gap-1">
                    <div class="text-base font-black uppercase tracking-widest text-gray-400">Total Working Hours</div>
                    <div id="sv-working" class="font-mono text-xl font-black text-gray-900">—</div>
                    <div class="text-base font-semibold text-gray-400">Log In → Log Out</div>
                </div>
                <div id="sr-break" class="border-2 border-gray-200 rounded-xl px-3.5 py-3 flex flex-col gap-1">
                    <div class="text-base font-black uppercase tracking-widest text-gray-400">First Break</div>
                    <div id="sv-break" class="font-mono text-xl font-black text-gray-900">—</div>
                    <div class="text-base font-semibold text-gray-400">limit <?php echo BREAK_LIMIT;?>m</div>
                </div>
                <div id="sr-lunch" class="border-2 border-gray-200 rounded-xl px-3.5 py-3 flex flex-col gap-1">
                    <div class="text-base font-black uppercase tracking-widest text-gray-400">Lunch Break</div>
                    <div id="sv-lunch" class="font-mono text-xl font-black text-gray-900">—</div>
                    <div class="text-base font-semibold text-gray-400">limit <?php echo LUNCH_LIMIT;?>m</div>
                </div>
                <div id="sr-coffee" class="border-2 border-gray-200 rounded-xl px-3.5 py-3 flex flex-col gap-1">
                    <div class="text-base font-black uppercase tracking-widest text-gray-400">Coffee Break</div>
                    <div id="sv-coffee" class="font-mono text-xl font-black text-gray-900">—</div>
                    <div class="text-base font-semibold text-gray-400">limit <?php echo COFFEE_LIMIT;?>m</div>
                </div>
                <div id="sr-meeting" class="border-2 border-gray-200 rounded-xl px-3.5 py-3 flex flex-col gap-1">
                    <div class="text-base font-black uppercase tracking-widest text-gray-400">Meeting</div>
                    <div id="sv-meeting" class="font-mono text-xl font-black text-gray-900">—</div>
                </div>
                <div id="sr-coaching" class="border-2 border-gray-200 rounded-xl px-3.5 py-3 flex flex-col gap-1">
                    <div class="text-base font-black uppercase tracking-widest text-gray-400">Coaching</div>
                    <div id="sv-coaching" class="font-mono text-xl font-black text-gray-900">—</div>
                </div>
            </div>
        </div>
        </div><!-- /view-my -->

        <!-- ════ MY HISTORY ════ -->
        <div id="view-history" style="display:<?php echo $view_mode==='history'?'block':'none';?>;">
        <div class="bg-white border-2 border-gray-200 rounded-2xl overflow-hidden">
            <div class="px-5 py-4 border-b-2 border-gray-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <h3 class="text-xl font-black text-gray-800 flex items-center gap-2"><i class="fas fa-calendar-alt text-emerald-600"></i> My Attendance History</h3>
                <input type="month" id="hist-month" value="<?php echo date('Y-m');?>" max="<?php echo date('Y-m');?>"
                    class="px-3 py-2 border-2 border-gray-200 rounded-xl text-base font-bold focus:border-emerald-400 outline-none" onchange="loadHistory()">
            </div>
            <div class="overflow-x-auto p-4">
                <table class="w-full border-collapse" style="min-width:700px;">
                    <thead>
                        <tr>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-left">Date</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Status</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Total Hours</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Break</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Lunch</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Coffee</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Coaching</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Meeting</th>
                        </tr>
                    </thead>
                    <tbody id="hist-body">
                        <tr><td colspan="8" class="text-center py-10 text-gray-400 bg-blue-50 text-base border border-blue-100"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
        </div><!-- /view-history -->

        <!-- ════ PTO ════ -->
        <div id="view-pto" style="display:<?php echo $view_mode==='pto'?'block':'none';?>;">

            <!-- PTO sub-tab buttons -->
            <div class="flex flex-wrap gap-2 mb-5">
                <button id="ptotab-calendar" onclick="setPtoTab('calendar')"
                    class="px-4 py-2 rounded-xl border-2 text-base font-black transition-all border-emerald-600 bg-emerald-600 text-white">
                    <i class="fas fa-calendar-alt mr-1"></i> Calendar
                </button>
                <button id="ptotab-request" onclick="setPtoTab('request')"
                    class="px-4 py-2 rounded-xl border-2 text-base font-black transition-all border-gray-200 text-gray-600 hover:border-emerald-400">
                    <i class="fas fa-paper-plane mr-1"></i> File Leave
                </button>
                <button id="ptotab-myhistory" onclick="setPtoTab('myhistory')"
                    class="px-4 py-2 rounded-xl border-2 text-base font-black transition-all border-gray-200 text-gray-600 hover:border-emerald-400">
                    <i class="fas fa-history mr-1"></i> My History
                </button>
            </div>

            <!-- CALENDAR PANEL -->
            <div id="ptopanel-calendar">
                <div class="grid grid-cols-1 lg:grid-cols-[1fr_260px] gap-5">
                    <div class="bg-white border-2 border-gray-200 rounded-2xl overflow-hidden">
                        <div class="bg-[#1e3a5f] px-5 py-4 flex items-center justify-between">
                            <button onclick="ptoCalPrev()" class="w-9 h-9 rounded-xl bg-white/10 hover:bg-white/20 text-white flex items-center justify-center font-black text-xl transition-all">‹</button>
                            <div class="text-center">
                                <div id="pto-cal-title" class="text-xl font-black text-white"></div>
                                <div class="text-base text-blue-200 font-semibold">PTO Schedule — Max <?php echo PTO_MAX_PER_DAY;?>/day</div>
                            </div>
                            <button onclick="ptoCalNext()" class="w-9 h-9 rounded-xl bg-white/10 hover:bg-white/20 text-white flex items-center justify-center font-black text-xl transition-all">›</button>
                        </div>
                        <div class="grid grid-cols-7 bg-[#2a4a7f]">
                            <?php foreach(['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $dh): ?>
                            <div class="text-center text-base font-black text-blue-200 py-2"><?php echo $dh;?></div>
                            <?php endforeach;?>
                        </div>
                        <div id="pto-cal-grid" class="grid grid-cols-7 border-t border-gray-100"></div>
                        <div class="px-5 py-3 border-t border-gray-100 flex flex-wrap gap-4">
                            <div class="flex items-center gap-2 text-base font-bold text-gray-600"><span class="w-3 h-3 rounded bg-emerald-200 border border-emerald-400"></span>Approved</div>
                            <div class="flex items-center gap-2 text-base font-bold text-gray-600"><span class="w-3 h-3 rounded bg-amber-200 border border-amber-400"></span>Pending</div>
                            <div class="flex items-center gap-2 text-base font-bold text-gray-600"><span class="w-3 h-3 rounded bg-blue-200 border border-blue-400 ring-2 ring-blue-500"></span>You</div>
                            <div class="flex items-center gap-2 text-base font-bold text-gray-600"><span class="w-3 h-3 rounded bg-red-200 border border-red-400"></span>Full (<?php echo PTO_MAX_PER_DAY;?>/<?php echo PTO_MAX_PER_DAY;?>)</div>
                        </div>
                    </div>
                    <div class="flex flex-col gap-4">
                        <div class="bg-white border-2 border-gray-200 rounded-2xl p-5 text-center">
                            <div class="text-base font-black uppercase tracking-widest text-gray-400 mb-3">My Balance <?php echo $cur_year;?></div>
                            <div class="relative w-36 h-36 mx-auto mb-3">
                                <svg class="w-36 h-36 -rotate-90" viewBox="0 0 120 120">
                                    <circle cx="60" cy="60" r="50" fill="none" stroke="#e2e8f0" stroke-width="12"/>
                                    <circle cx="60" cy="60" r="50" fill="none" stroke="#10b981" stroke-width="12"
                                        stroke-dasharray="314" id="pto-ring"
                                        stroke-dashoffset="<?php echo 314-(314*($my_remaining/max(1,$my_balance['total_days'])));?>"
                                        stroke-linecap="round" style="transition:stroke-dashoffset .6s ease;"/>
                                </svg>
                                <div class="absolute inset-0 flex flex-col items-center justify-center">
                                    <span id="pto-bal-num" class="text-3xl font-black text-gray-900"><?php echo $my_remaining;?>/<?php echo $my_balance['total_days'];?></span>
                                    <span class="text-base font-bold text-gray-400">days left</span>
                                </div>
                            </div>
                            <div class="grid grid-cols-2 gap-2 text-base">
                                <div class="bg-emerald-50 rounded-xl p-2">
                                    <div class="font-black text-emerald-700" id="pto-bal-remain"><?php echo $my_remaining;?></div>
                                    <div class="text-gray-500 font-semibold">Remaining</div>
                                </div>
                                <div class="bg-red-50 rounded-xl p-2">
                                    <div class="font-black text-red-600" id="pto-bal-used"><?php echo $my_balance['used_days'];?></div>
                                    <div class="text-gray-500 font-semibold">Used</div>
                                </div>
                            </div>
                        </div>
                        <div class="bg-white border-2 border-gray-200 rounded-2xl p-4">
                            <div class="text-base font-black uppercase tracking-widest text-gray-400 mb-3">Leave Types</div>
                            <div class="space-y-2 text-base">
                                <div class="flex items-center gap-3"><span class="w-3 h-3 rounded-full bg-blue-500 flex-shrink-0"></span><span class="font-semibold text-gray-700">Vacation Leave</span></div>
                                <div class="flex items-center gap-3"><span class="w-3 h-3 rounded-full bg-pink-500 flex-shrink-0"></span><span class="font-semibold text-gray-700">Birthday Leave</span></div>
                                <div class="flex items-center gap-3"><span class="w-3 h-3 rounded-full bg-amber-500 flex-shrink-0"></span><span class="font-semibold text-gray-700">Sick Leave</span></div>
                                <div class="flex items-center gap-3"><span class="w-3 h-3 rounded-full bg-red-600 flex-shrink-0"></span><span class="font-semibold text-gray-700">Emergency Leave</span></div>
                            </div>
                        </div>
                        <button onclick="setPtoTab('request')" class="w-full py-3 bg-emerald-600 text-white rounded-2xl font-black text-base hover:bg-emerald-700 transition-all flex items-center justify-center gap-2 border-2 border-emerald-700">
                            <i class="fas fa-paper-plane"></i> File a Leave
                        </button>
                    </div>
                </div>
            </div>

            <!-- FILE LEAVE PANEL -->
            <div id="ptopanel-request" style="display:none;">
                <div class="grid grid-cols-1 lg:grid-cols-[1fr_260px] gap-5">
                    <div class="bg-white border-2 border-gray-200 rounded-2xl p-6">
                        <h3 class="text-xl font-black text-gray-800 mb-5 flex items-center gap-2">
                            <span class="w-8 h-8 rounded-lg bg-emerald-100 flex items-center justify-center text-emerald-700"><i class="fas fa-paper-plane"></i></span>
                            File a Leave Request
                        </h3>
                        <div class="space-y-4">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div><label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">Leave Type *</label>
                                    <select id="pf-type" onchange="ptoTypeChanged()" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-bold focus:border-emerald-500 focus:outline-none">
                                        <option>Vacation Leave</option><option>Birthday Leave</option><option>Sick Leave</option><option>Emergency Leave</option>
                                    </select></div>
                                <div><label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">Start Date *</label>
                                    <input type="date" id="pf-start" min="<?php echo $today;?>" onchange="ptoUpdatePreview()"
                                        class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-bold focus:border-emerald-500 focus:outline-none"></div>
                            </div>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div><label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">End Date *</label>
                                    <input type="date" id="pf-end" min="<?php echo $today;?>" onchange="ptoUpdatePreview()"
                                        class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-bold focus:border-emerald-500 focus:outline-none"></div>
                                <div id="pf-days-preview" class="flex flex-col justify-center px-4 py-3 bg-emerald-50 border-2 border-emerald-200 rounded-xl">
                                    <div class="text-base font-black uppercase tracking-wide text-emerald-600">Working Days</div>
                                    <div id="pf-days-val" class="text-xl font-black text-emerald-700">—</div>
                                </div>
                            </div>
                            <div><label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">Reason</label>
                                <textarea id="pf-reason" rows="3" placeholder="Brief reason..."
                                    class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base focus:border-emerald-500 focus:outline-none resize-none"></textarea></div>
                            <!-- Med cert upload -->
                            <div id="med-cert-section" style="display:none;">
                                <div class="bg-emerald-50 border-2 border-emerald-200 rounded-2xl p-4">
                                    <div class="flex items-center gap-2 mb-3">
                                        <i class="fas fa-file-medical text-emerald-600 text-xl"></i>
                                        <span class="text-base font-black text-emerald-800 uppercase tracking-wide">Medical Certificate</span>
                                    </div>
                                    <div id="med-drop-zone" class="border-2 border-dashed border-emerald-300 rounded-xl p-6 text-center cursor-pointer hover:border-emerald-500 hover:bg-emerald-100 transition-all"
                                        onclick="document.getElementById('med-cert-file-input').click()"
                                        ondragover="event.preventDefault();this.classList.add('border-emerald-500','bg-emerald-100')"
                                        ondragleave="this.classList.remove('border-emerald-500','bg-emerald-100')"
                                        ondrop="handleMedDrop(event)">
                                        <i class="fas fa-cloud-upload-alt text-emerald-400 text-3xl mb-2"></i>
                                        <div class="text-base font-bold text-emerald-700">Click or drag & drop</div>
                                        <div class="text-base font-semibold text-emerald-500 mt-1">PDF, JPG, PNG — max 5MB</div>
                                    </div>
                                    <input type="file" id="med-cert-file-input" accept=".pdf,.jpg,.jpeg,.png" class="hidden" onchange="handleMedFile(this.files[0])">
                                    <div id="med-cert-preview" class="mt-3 hidden">
                                        <div class="flex items-center gap-3 p-3 bg-white border-2 border-emerald-200 rounded-xl">
                                            <i id="med-file-icon" class="fas fa-file-pdf text-red-500 text-xl"></i>
                                            <div class="flex-1 min-w-0">
                                                <div id="med-file-name" class="font-bold text-gray-800 text-base truncate"></div>
                                                <div id="med-file-size" class="text-base text-gray-500"></div>
                                            </div>
                                            <button onclick="clearMedCert()" class="w-8 h-8 flex items-center justify-center text-red-400 hover:text-red-600 hover:bg-red-50 rounded-lg"><i class="fas fa-times"></i></button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="flex items-center gap-3" id="medcert-checkbox-row">
                                <input type="checkbox" id="pf-medcert" class="w-5 h-5 rounded border-gray-300 text-emerald-600 cursor-pointer">
                                <label for="pf-medcert" class="text-base font-bold text-gray-700 cursor-pointer">I will attach a Medical Certificate (for Sick Leave)</label>
                            </div>
                            <div id="pf-warn" class="hidden px-4 py-3 bg-red-50 border-2 border-red-200 rounded-xl text-base font-bold text-red-700"></div>
                            <button onclick="submitPtoRequest()" class="w-full py-3.5 bg-emerald-600 hover:bg-emerald-700 text-white font-black text-base rounded-xl border-2 border-emerald-700 transition-all flex items-center justify-center gap-2">
                                <i class="fas fa-paper-plane"></i> Submit Leave Request
                            </button>
                        </div>
                    </div>
                    <div class="flex flex-col gap-4">
                        <div class="bg-white border-2 border-gray-200 rounded-2xl p-5">
                            <div class="text-base font-black uppercase tracking-widest text-gray-400 mb-2">Your Balance</div>
                            <div class="text-4xl font-black text-gray-900 mb-1" id="pf-bal-display"><?php echo $my_remaining;?><span class="text-base font-bold text-gray-400">/<span id="pf-bal-total"><?php echo $my_balance['total_days'];?></span></span></div>
                            <div class="text-base text-gray-500 font-semibold">days remaining in <?php echo $cur_year;?></div>
                        </div>
                        <div class="bg-emerald-50 border-2 border-emerald-200 rounded-2xl p-4 text-base font-semibold text-emerald-800 space-y-1.5">
                            <div class="font-black text-emerald-900 text-base">📌 Reminders</div>
                            <div>• Max <?php echo PTO_MAX_PER_DAY;?> people on leave per day</div>
                            <div>• Balance deducted only upon approval</div>
                            <div>• You can cancel Pending requests</div>
                            <div>• Weekends are not counted</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- MY PTO HISTORY PANEL -->
            <div id="ptopanel-myhistory" style="display:none;">
                <div class="bg-white border-2 border-gray-200 rounded-2xl overflow-hidden">
                    <div class="px-5 py-4 border-b-2 border-gray-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                        <h3 class="text-xl font-black text-gray-800 flex items-center gap-2"><i class="fas fa-calendar-check text-emerald-600"></i> My PTO History</h3>
                        <select id="pto-hist-year" class="px-3 py-2 bg-white border-2 border-gray-200 rounded-xl text-base font-bold focus:border-emerald-400 outline-none" onchange="loadMyPtoHistory()">
                            <?php for($y=$cur_year;$y>=$cur_year-3;$y--): ?>
                            <option value="<?php echo $y;?>" <?php echo $y==$cur_year?'selected':'';?>><?php echo $y;?></option>
                            <?php endfor;?>
                        </select>
                    </div>
                    <div class="overflow-x-auto p-4">
                        <table class="w-full border-collapse" style="min-width:750px;">
                            <thead><tr>
                                <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Leave Type</th>
                                <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Days</th>
                                <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Start</th>
                                <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">End</th>
                                <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-left">Reason</th>
                                <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Med Cert</th>
                                <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Status</th>
                                <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-3 border border-blue-900 text-center">Action</th>
                            </tr></thead>
                            <tbody id="pto-hist-body">
                                <tr><td colspan="8" class="text-center py-10 text-gray-400 bg-blue-50 border border-blue-200"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

        </div><!-- /view-pto -->

    </div><!-- /maintab-content-attendance -->


    <!-- ══════════════════════════════════════════════════════
         DOCUMENTS TAB
    ══════════════════════════════════════════════════════ -->
    <div id="maintab-content-documents" style="display:<?php echo $main_tab==='documents'?'block':'none';?>;">

        <!-- OFFICE TABS + controls row -->
        <div class="flex items-center border-b-2 border-gray-200 mb-5 gap-0 overflow-x-auto">
            <?php foreach (['' => 'All Offices', 'Camerino' => 'Camerino', 'Guevarra' => 'Guevarra'] as $val => $label): ?>
            <a href="?tab=documents&office=<?php echo $val; ?>&wave=<?php echo urlencode($wave_f); ?>&search=<?php echo urlencode($search); ?>"
               class="px-6 py-3 text-m font-bold transition-all relative whitespace-nowrap flex-shrink-0
                      <?php echo $office_f === $val ? 'text-[#1e7b4b] border-b-[3px] border-[#1e7b4b] -mb-[2px]' : 'text-gray-500 hover:text-gray-800 border-b-[3px] border-transparent -mb-[2px]'; ?>">
                <?php echo $label; ?>
            </a>
            <?php endforeach; ?>
            <div class="ml-auto pb-2 flex items-center gap-2 pl-2 flex-shrink-0">
                <div class="relative">
                    <select onchange="applyFilter('wave',this.value)"
                            class="pl-3 pr-8 py-2 border-2 border-gray-200 rounded-lg text-m font-semibold appearance-none cursor-pointer focus:border-[#1e7b4b] focus:outline-none bg-white text-gray-700">
                        <option value="">All Waves</option>
                        <?php for ($w = 1; $w <= 25; $w++): ?>
                        <option value="<?php echo $w; ?>" <?php echo $wave_f == $w ? 'selected' : ''; ?>>Wave <?php echo $w; ?></option>
                        <?php endfor; ?>
                    </select>
                    <i class="fas fa-chevron-down absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none text-m"></i>
                </div>
                <button onclick="openDocTypesModal()"
                        class="px-3.5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-m font-bold border border-indigo-700 transition inline-flex items-center gap-1.5 shadow-sm whitespace-nowrap">
                    <i class="fas fa-list-ul"></i> Doc Types
                </button>
            </div>
        </div>

        <!-- SEARCH -->
        <div class="flex flex-col sm:flex-row gap-3 mb-5">
            <div class="w-full sm:w-72 relative">
                <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-m pointer-events-none"></i>
                <input type="text" id="searchInput" placeholder="Search name or email..."
                       value="<?php echo htmlspecialchars($search); ?>"
                       class="w-full pl-10 pr-4 py-2.5 bg-white border-2 border-gray-300 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:ring-4 focus:ring-[#1e7b4b]/10 transition-all">
            </div>
            <div class="flex items-center ml-auto">
                <span class="text-m text-gray-500 font-semibold"><?php echo $total_filtered; ?> VA<?php echo $total_filtered != 1 ? 's' : ''; ?> found</span>
            </div>
        </div>

        <!-- DOCUMENTS TABLE -->
        <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-md">
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr class="border-b-2 border-gray-200 bg-gray-50">
                            <th class="text-center px-4 py-3 text-m font-bold text-gray-500 uppercase tracking-wider w-10">#</th>
                            <th class="text-left px-5 py-3 text-m font-bold text-gray-500 uppercase tracking-wider">Full Name</th>
                            <th class="text-left px-5 py-3 text-m font-bold text-gray-500 uppercase tracking-wider">Webmail</th>
                            <th class="text-center px-4 py-3 text-m font-bold text-gray-500 uppercase tracking-wider">Wave</th>
                            <th class="text-center px-4 py-3 text-m font-bold text-gray-500 uppercase tracking-wider">Office</th>
                            <th class="text-center px-4 py-3 text-m font-bold text-emerald-700 uppercase tracking-wider bg-emerald-50">
                                <i class="fas fa-folder-open mr-1"></i>Docs
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($vas)): ?>
                        <tr><td colspan="6" class="px-6 py-16 text-center bg-gray-50">
                            <i class="fas fa-users text-5xl text-gray-300 mb-4 block"></i>
                            <p class="text-lg font-bold text-gray-700">No Virtual Assistants found</p>
                            <p class="text-m text-gray-500 mt-1">Try adjusting your search or filters</p>
                        </td></tr>
                    <?php else: ?>
                    <?php $counter = $offset + 1; $ri = 0; foreach ($vas as $va):
                        $full_name   = strtoupper($va['last_name']) . ', ' . strtoupper($va['first_name']);
                        if (!empty($va['middle_name'])) $full_name .= ' ' . strtoupper(substr($va['middle_name'], 0, 1)) . '.';
                        $initial     = strtoupper(substr($va['first_name'], 0, 1));
                        $email_user  = strpos($va['email'], '@') !== false ? explode('@', $va['email'])[0] : $va['email'];
                        $has_img     = !empty($va['profile_image']) && file_exists($root_path . '/' . $va['profile_image']);
                        $wc          = $wave_colors[$va['wave'] ?? 0] ?? 'bg-gray-100 text-gray-600 border-gray-200';
                        $oc          = $va['office'] === 'Camerino' ? 'bg-indigo-100 text-indigo-800 border-indigo-300' : 'bg-rose-100 text-rose-800 border-rose-300';
                        $filled      = (int)$va['filled_types'];
                        $is_complete = $total_types > 0 && $filled >= $total_types;
                        $row_bg      = $ri % 2 === 0 ? 'bg-white' : 'bg-slate-50/50';
                        $ri++;
                        if ($is_complete)    $docs_cls = 'bg-emerald-100 hover:bg-emerald-200 text-emerald-700 border-emerald-300';
                        elseif ($filled > 0) $docs_cls = 'bg-amber-100 hover:bg-amber-200 text-amber-700 border-amber-300';
                        else                 $docs_cls = 'bg-gray-100 hover:bg-gray-200 text-gray-500 border-gray-300';
                    ?>
                    <tr class="border-b border-gray-100 hover:bg-emerald-50/30 transition-colors <?php echo $row_bg; ?>">
                        <td class="px-4 py-3 text-center"><span class="text-m font-bold text-gray-400"><?php echo $counter++; ?></span></td>
                        <td class="px-5 py-3">
                            <div class="flex items-center gap-3">
                                <?php if ($has_img): ?>
                                <img src="../../<?php echo $va['profile_image']; ?>" class="w-10 h-10 rounded-full object-cover border-2 border-gray-200 flex-shrink-0">
                                <?php else: ?>
                                <div class="w-10 h-10 rounded-full bg-gradient-to-br from-[#1e7b4b] to-[#2e8b57] flex items-center justify-center text-white font-bold text-lg shadow flex-shrink-0">
                                    <?php echo $initial; ?>
                                </div>
                                <?php endif; ?>
                                <div class="font-bold text-gray-900 text-m"><?php echo htmlspecialchars($full_name); ?></div>
                            </div>
                        </td>
                        <td class="px-5 py-3">
                            <button onclick="copyCell(this,'<?php echo htmlspecialchars($va['email'], ENT_QUOTES); ?>')"
                                    class="flex items-center gap-2 text-m font-semibold text-blue-700 hover:bg-blue-50 rounded-lg px-3 py-1.5 transition border-2 border-transparent hover:border-blue-200"
                                    title="Click to copy">
                                <span class="truncate max-w-[160px]"><?php echo htmlspecialchars($email_user); ?></span>
                                <i class="fas fa-copy text-blue-300 text-m flex-shrink-0"></i>
                            </button>
                        </td>
                        <td class="px-4 py-3 text-center">
                            <?php if (!empty($va['wave'])): ?>
                            <span class="inline-block px-2.5 py-1 <?php echo $wc; ?> rounded-full text-m font-bold border whitespace-nowrap">Wave <?php echo $va['wave']; ?></span>
                            <?php else: ?><span class="text-gray-300 text-m">—</span><?php endif; ?>
                        </td>
                        <td class="px-4 py-3 text-center">
                            <?php if (!empty($va['office'])): ?>
                            <span class="inline-block px-2.5 py-1 <?php echo $oc; ?> rounded-full text-m font-bold border"><?php echo htmlspecialchars($va['office']); ?></span>
                            <?php else: ?><span class="text-gray-300 text-m">—</span><?php endif; ?>
                        </td>
                        <td class="px-4 py-3 text-center bg-emerald-50/30">
                            <button onclick="openFilesModal(<?php echo $va['id']; ?>, '<?php echo htmlspecialchars(addslashes($full_name), ENT_QUOTES); ?>')"
                                    title="<?php echo $filled; ?>/<?php echo $total_types; ?> doc types filled"
                                    class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-lg text-m font-bold border transition-colors <?php echo $docs_cls; ?>">
                                <i class="fas fa-folder<?php echo $filled > 0 ? '-open' : ''; ?>"></i>
                                <span><?php echo $filled; ?>/<?php echo $total_types; ?></span>
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- PAGINATION -->
        <?php if ($total_pages > 1): ?>
        <div class="flex items-center justify-center gap-2 flex-wrap mt-5">
            <?php if ($page > 1): ?>
            <a href="?tab=documents&page=<?php echo $page - 1; ?>&office=<?php echo $office_f; ?>&wave=<?php echo $wave_f; ?>&search=<?php echo urlencode($search); ?>"
               class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m font-bold text-gray-700 hover:bg-gray-100 transition">Prev</a>
            <?php endif; ?>
            <?php for ($i = max(1, $page - 2); $i <= min($total_pages, $page + 2); $i++): ?>
            <a href="?tab=documents&page=<?php echo $i; ?>&office=<?php echo $office_f; ?>&wave=<?php echo $wave_f; ?>&search=<?php echo urlencode($search); ?>"
               class="px-4 py-2 rounded-lg text-m font-bold border-2 transition <?php echo $i == $page ? 'bg-[#1e7b4b] text-white border-[#1e7b4b]' : 'border-gray-300 text-gray-700 hover:bg-gray-100'; ?>">
               <?php echo $i; ?>
            </a>
            <?php endfor; ?>
            <?php if ($page < $total_pages): ?>
            <a href="?tab=documents&page=<?php echo $page + 1; ?>&office=<?php echo $office_f; ?>&wave=<?php echo $wave_f; ?>&search=<?php echo urlencode($search); ?>"
               class="px-4 py-2 border-2 border-gray-300 rounded-lg text-m font-bold text-gray-700 hover:bg-gray-100 transition">Next</a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

    </div><!-- /maintab-content-documents -->


    <!-- ══════════════════════════════════════════════════════
         TEAM ASSIGNMENTS TAB (read-only)
    ══════════════════════════════════════════════════════ -->
    <div id="maintab-content-teams" style="display:<?php echo $main_tab==='teams'?'block':'none';?>;">

        <div class="mb-5 p-4 bg-indigo-50 border-2 border-indigo-200 rounded-xl flex items-start gap-3">
            <i class="fas fa-info-circle text-indigo-500 text-xl mt-0.5 flex-shrink-0"></i>
            <div class="text-m text-indigo-800 font-medium">
                <strong>View Only.</strong> Team assignments are managed by IT Admin. You can see who is assigned to which Team Leader here.
            </div>
        </div>

        <!-- Team assignment filters -->
        <div class="flex flex-wrap gap-3 mb-5">
            <div class="relative w-64">
                <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none text-m"></i>
                <input type="text" id="teamSearchInput" placeholder="Search VA name or email..."
                       value="<?php echo htmlspecialchars($team_search); ?>"
                       class="w-full pl-10 pr-4 py-2.5 bg-white border-2 border-gray-300 rounded-xl text-m font-medium focus:border-indigo-400 focus:outline-none transition">
            </div>
            <div class="relative">
                <select onchange="applyTeamFilter('team_status', this.value)"
                        class="pl-3 pr-8 py-2.5 border-2 border-gray-200 rounded-xl text-m font-semibold appearance-none cursor-pointer focus:border-indigo-400 focus:outline-none bg-white text-gray-700">
                    <option value="all"        <?php echo $team_status === 'all'        ? 'selected' : ''; ?>>All VAs</option>
                    <option value="assigned"   <?php echo $team_status === 'assigned'   ? 'selected' : ''; ?>>Assigned</option>
                    <option value="unassigned" <?php echo $team_status === 'unassigned' ? 'selected' : ''; ?>>Unassigned</option>
                </select>
                <i class="fas fa-chevron-down absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none text-m"></i>
            </div>
            <div class="relative">
                <select onchange="applyTeamFilter('team_tl', this.value)"
                        class="pl-3 pr-8 py-2.5 border-2 border-gray-200 rounded-xl text-m font-semibold appearance-none cursor-pointer focus:border-indigo-400 focus:outline-none bg-white text-gray-700">
                    <option value="">All Team Leaders</option>
                    <?php foreach ($all_tls as $tl): ?>
                    <option value="<?php echo $tl['id']; ?>" <?php echo $team_tl == $tl['id'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($tl['first_name'] . ' ' . $tl['last_name']); ?> (<?php echo $tl['office']; ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
                <i class="fas fa-chevron-down absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none text-m"></i>
            </div>
            <div class="ml-auto flex items-center">
                <span class="text-m text-gray-500 font-semibold"><?php echo count($team_vas); ?> VA<?php echo count($team_vas) != 1 ? 's' : ''; ?> found</span>
            </div>
        </div>

        <!-- TEAM TABLE -->
        <div class="bg-white border-2 border-gray-200 rounded-xl overflow-hidden shadow-md">
            <div class="overflow-x-auto">
                <table class="w-full">
                    <thead>
                        <tr class="border-b-2 border-gray-200 bg-gray-50">
                            <th class="text-center px-4 py-3 text-m font-bold text-gray-500 uppercase tracking-wider w-10">#</th>
                            <th class="text-left px-5 py-3 text-m font-bold text-gray-500 uppercase tracking-wider">Virtual Assistant</th>
                            <th class="text-left px-5 py-3 text-m font-bold text-gray-500 uppercase tracking-wider">Webmail</th>
                            <th class="text-center px-4 py-3 text-m font-bold text-gray-500 uppercase tracking-wider">Office</th>
                            <th class="text-center px-4 py-3 text-m font-bold text-indigo-700 uppercase tracking-wider bg-indigo-50">Team Leader</th>
                            <th class="text-center px-4 py-3 text-m font-bold text-gray-500 uppercase tracking-wider">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (empty($team_vas)): ?>
                        <tr><td colspan="6" class="px-6 py-16 text-center bg-gray-50">
                            <i class="fas fa-users text-5xl text-gray-300 mb-4 block"></i>
                            <p class="text-lg font-bold text-gray-700">No results found</p>
                            <p class="text-m text-gray-500 mt-1">Try adjusting your filters</p>
                        </td></tr>
                    <?php else: $ctr = 1; foreach ($team_vas as $va):
                        $full_name = strtoupper($va['last_name']) . ', ' . strtoupper($va['first_name']);
                        if (!empty($va['middle_name'])) $full_name .= ' ' . strtoupper(substr($va['middle_name'], 0, 1)) . '.';
                        $initial   = strtoupper(substr($va['first_name'], 0, 1));
                        $has_img   = !empty($va['profile_image']) && file_exists($root_path . '/' . $va['profile_image']);
                        $oc        = $va['office'] === 'Camerino' ? 'bg-indigo-100 text-indigo-800 border-indigo-300' : 'bg-rose-100 text-rose-800 border-rose-300';
                        $is_assigned = !empty($va['tl_id']);
                    ?>
                    <tr class="border-b border-gray-100 hover:bg-indigo-50/20 transition-colors">
                        <td class="px-4 py-3 text-center"><span class="text-m font-bold text-gray-400"><?php echo $ctr++; ?></span></td>
                        <td class="px-5 py-3">
                            <div class="flex items-center gap-3">
                                <?php if ($has_img): ?>
                                <img src="../../<?php echo $va['profile_image']; ?>" class="w-10 h-10 rounded-full object-cover border-2 border-gray-200 flex-shrink-0">
                                <?php else: ?>
                                <div class="w-10 h-10 rounded-full bg-gradient-to-br from-[#1e7b4b] to-[#2e8b57] flex items-center justify-center text-white font-bold text-lg shadow flex-shrink-0">
                                    <?php echo $initial; ?>
                                </div>
                                <?php endif; ?>
                                <div class="font-bold text-gray-900 text-m"><?php echo htmlspecialchars($full_name); ?></div>
                            </div>
                        </td>
                        <td class="px-5 py-3">
                            <button onclick="copyCell(this,'<?php echo htmlspecialchars($va['email'], ENT_QUOTES); ?>')"
                                    class="flex items-center gap-2 text-m font-semibold text-blue-700 hover:bg-blue-50 rounded-lg px-3 py-1.5 transition border-2 border-transparent hover:border-blue-200"
                                    title="Click to copy">
                                <span class="truncate max-w-[160px]"><?php echo htmlspecialchars(explode('@', $va['email'])[0]); ?></span>
                                <i class="fas fa-copy text-blue-300 text-m flex-shrink-0"></i>
                            </button>
                        </td>
                        <td class="px-4 py-3 text-center">
                            <span class="inline-block px-2.5 py-1 <?php echo $oc; ?> rounded-full text-m font-bold border"><?php echo htmlspecialchars($va['office']); ?></span>
                        </td>
                        <td class="px-4 py-3 text-center bg-indigo-50/30">
                            <?php if ($is_assigned): ?>
                            <div class="flex flex-col items-center gap-1">
                                <span class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-emerald-100 text-emerald-800 border border-emerald-300 rounded-full text-m font-bold">
                                    <i class="fas fa-crown text-amber-500 text-base"></i>
                                    <?php echo htmlspecialchars($va['tl_first'] . ' ' . $va['tl_last']); ?>
                                </span>
                                <span class="text-base text-gray-400 font-medium"><?php echo htmlspecialchars($va['tl_office'] ?? ''); ?></span>
                            </div>
                            <?php else: ?>
                            <span class="inline-flex items-center gap-1.5 px-3 py-1.5 bg-gray-100 text-gray-500 border border-gray-300 rounded-full text-m font-bold">
                                <i class="fas fa-minus text-base"></i> Not Assigned
                            </span>
                            <?php endif; ?>
                        </td>
                        <td class="px-4 py-3 text-center">
                            <?php if ($is_assigned): ?>
                            <span class="inline-flex items-center gap-1 px-2.5 py-1 bg-emerald-100 text-emerald-700 border border-emerald-300 rounded-full text-m font-bold">
                                <i class="fas fa-check-circle text-base"></i> Assigned
                            </span>
                            <?php else: ?>
                            <span class="inline-flex items-center gap-1 px-2.5 py-1 bg-amber-100 text-amber-700 border border-amber-300 rounded-full text-m font-bold">
                                <i class="fas fa-clock text-base"></i> Pending
                            </span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div><!-- /maintab-content-teams -->


    <!-- ══════════════════════════════════════════════════════
         MY EQUIPMENT TAB
    ══════════════════════════════════════════════════════ -->
    <div id="maintab-content-equipment" style="display:<?php echo $main_tab==='equipment'?'block':'none';?>;">

        <div class="mb-5 p-4 bg-orange-50 border-2 border-orange-200 rounded-xl flex items-start gap-3">
            <i class="fas fa-info-circle text-orange-500 text-xl mt-0.5 flex-shrink-0"></i>
            <div class="text-base text-orange-800 font-medium">
                This shows the equipment currently assigned to your account. Contact IT Admin for any concerns.
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-5">

            <!-- LAPTOP CARD -->
            <div class="bg-white border-2 <?php echo $hr_laptop ? 'border-orange-300' : 'border-gray-200'; ?> rounded-2xl overflow-hidden shadow-sm">
                <div class="bg-gradient-to-r <?php echo $hr_laptop ? 'from-orange-500 to-amber-500' : 'from-gray-400 to-gray-500'; ?> px-5 py-4 flex items-center gap-3">
                    <div class="w-10 h-10 bg-white/20 rounded-xl flex items-center justify-center">
                        <i class="fas fa-laptop text-white text-xl"></i>
                    </div>
                    <div>
                        <div class="text-white font-black text-lg leading-tight">Laptop</div>
                        <div class="text-white/80 text-base font-semibold"><?php echo $hr_laptop ? 'Assigned' : 'Not Assigned'; ?></div>
                    </div>
                    <?php if ($hr_laptop): ?>
                    <span class="ml-auto px-2.5 py-1 bg-white/20 text-white text-base font-black rounded-full border border-white/30">Active</span>
                    <?php endif; ?>
                </div>
                <div class="p-5">
                    <?php if ($hr_laptop): ?>
                    <div class="space-y-3">
                        <?php
                        $laptop_fields = [
                            ['icon'=>'fa-tag',       'label'=>'Device Name',   'val'=>$hr_laptop['laptop_name']    ?? null],
                            ['icon'=>'fa-barcode',   'label'=>'Serial No.',    'val'=>$hr_laptop['laptop_serial']  ?? null],
                            ['icon'=>'fa-hashtag',   'label'=>'Laptop No.',    'val'=>$hr_laptop['laptop_number']  ?? null],
                            ['icon'=>'fa-plug',      'label'=>'Charger Serial','val'=>$hr_laptop['charger_serial'] ?? null],
                            ['icon'=>'fa-plug',      'label'=>'Charger No.',   'val'=>$hr_laptop['charger_number'] ?? null],
                        ];
                        foreach ($laptop_fields as $f): if (empty($f['val'])) continue; ?>
                        <div class="flex items-start gap-3">
                            <div class="w-7 h-7 rounded-lg bg-orange-100 flex items-center justify-center flex-shrink-0 mt-0.5">
                                <i class="fas <?php echo $f['icon']; ?> text-orange-600 text-base"></i>
                            </div>
                            <div class="min-w-0">
                                <div class="text-base font-black text-gray-400 uppercase tracking-wide"><?php echo $f['label']; ?></div>
                                <div class="font-bold text-gray-800 text-base break-all"><?php echo htmlspecialchars($f['val']); ?></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <div class="flex flex-col items-center justify-center py-8 text-center">
                        <i class="fas fa-laptop text-4xl text-gray-200 mb-3"></i>
                        <p class="text-base font-bold text-gray-400">No laptop assigned</p>
                        <p class="text-base text-gray-300 mt-1">Contact IT Admin</p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- PC CARD -->
            <div class="bg-white border-2 <?php echo $hr_pc ? 'border-blue-300' : 'border-gray-200'; ?> rounded-2xl overflow-hidden shadow-sm">
                <div class="bg-gradient-to-r <?php echo $hr_pc ? 'from-blue-600 to-indigo-600' : 'from-gray-400 to-gray-500'; ?> px-5 py-4 flex items-center gap-3">
                    <div class="w-10 h-10 bg-white/20 rounded-xl flex items-center justify-center">
                        <i class="fas fa-desktop text-white text-xl"></i>
                    </div>
                    <div>
                        <div class="text-white font-black text-lg leading-tight">Desktop PC</div>
                        <div class="text-white/80 text-base font-semibold"><?php echo $hr_pc ? 'Assigned' : 'Not Assigned'; ?></div>
                    </div>
                    <?php if ($hr_pc): ?>
                    <span class="ml-auto px-2.5 py-1 bg-white/20 text-white text-base font-black rounded-full border border-white/30">In Use</span>
                    <?php endif; ?>
                </div>
                <div class="p-5">
                    <?php if ($hr_pc): ?>
                    <div class="space-y-3">
                        <?php
                        $pc_fields = [
                            ['icon'=>'fa-hashtag',       'label'=>'PC Number',   'val'=>$hr_pc['pc_number']  ?? null],
                            ['icon'=>'fa-microchip',     'label'=>'CPU',         'val'=>$hr_pc['pc_cpu']     ?? null],
                            ['icon'=>'fa-memory',        'label'=>'RAM',         'val'=>$hr_pc['pc_ram']     ?? null],
                            ['icon'=>'fa-server',        'label'=>'Motherboard', 'val'=>$hr_pc['pc_mobo']    ?? null],
                            ['icon'=>'fa-network-wired', 'label'=>'IP Address',  'val'=>$hr_pc['ip_address'] ?? null],
                        ];
                        foreach ($pc_fields as $f): if (empty($f['val'])) continue; ?>
                        <div class="flex items-start gap-3">
                            <div class="w-7 h-7 rounded-lg bg-blue-100 flex items-center justify-center flex-shrink-0 mt-0.5">
                                <i class="fas <?php echo $f['icon']; ?> text-blue-600 text-base"></i>
                            </div>
                            <div class="min-w-0">
                                <div class="text-base font-black text-gray-400 uppercase tracking-wide"><?php echo $f['label']; ?></div>
                                <div class="font-bold text-gray-800 text-base break-all"><?php echo htmlspecialchars($f['val']); ?></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <div class="flex flex-col items-center justify-center py-8 text-center">
                        <i class="fas fa-desktop text-4xl text-gray-200 mb-3"></i>
                        <p class="text-base font-bold text-gray-400">No PC assigned</p>
                        <p class="text-base text-gray-300 mt-1">Contact IT Admin</p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- HEADSET CARD -->
            <div class="bg-white border-2 <?php echo $hr_headset ? 'border-purple-300' : 'border-gray-200'; ?> rounded-2xl overflow-hidden shadow-sm">
                <div class="bg-gradient-to-r <?php echo $hr_headset ? 'from-purple-600 to-violet-600' : 'from-gray-400 to-gray-500'; ?> px-5 py-4 flex items-center gap-3">
                    <div class="w-10 h-10 bg-white/20 rounded-xl flex items-center justify-center">
                        <i class="fas fa-headset text-white text-xl"></i>
                    </div>
                    <div>
                        <div class="text-white font-black text-lg leading-tight">Headset</div>
                        <div class="text-white/80 text-base font-semibold"><?php echo $hr_headset ? 'Assigned' : 'Not Assigned'; ?></div>
                    </div>
                    <?php if ($hr_headset): ?>
                    <span class="ml-auto px-2.5 py-1 bg-white/20 text-white text-base font-black rounded-full border border-white/30">In Use</span>
                    <?php endif; ?>
                </div>
                <div class="p-5">
                    <?php if ($hr_headset): ?>
                    <div class="space-y-3">
                        <?php
                        $hs_fields = [
                            ['icon'=>'fa-barcode', 'label'=>'Serial No.', 'val'=>$hr_headset['serial_number'] ?? null],
                            ['icon'=>'fa-tag',     'label'=>'Brand',      'val'=>$hr_headset['brand']         ?? null],
                        ];
                        foreach ($hs_fields as $f): if (empty($f['val'])) continue; ?>
                        <div class="flex items-start gap-3">
                            <div class="w-7 h-7 rounded-lg bg-purple-100 flex items-center justify-center flex-shrink-0 mt-0.5">
                                <i class="fas <?php echo $f['icon']; ?> text-purple-600 text-base"></i>
                            </div>
                            <div class="min-w-0">
                                <div class="text-base font-black text-gray-400 uppercase tracking-wide"><?php echo $f['label']; ?></div>
                                <div class="font-bold text-gray-800 text-base break-all"><?php echo htmlspecialchars($f['val']); ?></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <div class="flex flex-col items-center justify-center py-8 text-center">
                        <i class="fas fa-headset text-4xl text-gray-200 mb-3"></i>
                        <p class="text-base font-bold text-gray-400">No headset assigned</p>
                        <p class="text-base text-gray-300 mt-1">Contact IT Admin</p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

        </div><!-- /equipment grid -->
    </div><!-- /maintab-content-equipment -->

</div><!-- /main container -->


<!-- ══════════════════════════════════════════════════════════
     VA DOCUMENTS MODALS
══════════════════════════════════════════════════════════ -->

<!-- FILES MODAL -->
<div id="filesModal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-3xl mx-4 max-h-[90vh] overflow-y-auto shadow-2xl border-2 border-gray-200">
        <div class="px-6 py-4 border-b-2 border-gray-200 bg-gradient-to-r from-emerald-50 to-white sticky top-0 z-10">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-m font-bold text-gray-900 flex items-center gap-2">
                        <i class="fas fa-folder-open text-emerald-600"></i> Documents
                    </h3>
                    <p class="text-m text-gray-500 mt-0.5 font-medium" id="filesModalSubtitle"></p>
                </div>
                <button onclick="closeFilesModal()" class="text-gray-400 hover:text-gray-700 p-2 hover:bg-gray-100 rounded-lg transition">
                    <i class="fas fa-times text-m"></i>
                </button>
            </div>
        </div>
        <div class="p-6">
            <div class="flex items-center gap-3 mb-5 flex-wrap">
                <div id="filesProgressBadge" class="px-3 py-1.5 rounded-lg border-2 text-m font-bold bg-gray-100 text-gray-500 border-gray-300">
                    <i class="fas fa-folder mr-1"></i>Loading...
                </div>
                <div class="ml-auto flex items-center gap-2">
                    <div class="relative">
                        <select id="filesTypeFilter" onchange="renderFilteredFiles()"
                                class="pl-3 pr-8 py-2 border-2 border-gray-200 rounded-lg text-m font-semibold appearance-none cursor-pointer focus:border-[#1e7b4b] focus:outline-none bg-white text-gray-700">
                            <option value="">All Types</option>
                        </select>
                        <i class="fas fa-chevron-down absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none text-m"></i>
                    </div>
                    <button onclick="openUploadModal(filesModalVaId, filesModalName)"
                            class="flex items-center gap-2 px-4 py-2 bg-[#1e7b4b] text-white rounded-xl text-m font-bold hover:bg-[#0c4a2e] transition shadow border border-[#165c38]">
                        <i class="fas fa-upload"></i> Upload
                    </button>
                </div>
            </div>
            <div id="filesListContent" class="space-y-3">
                <div class="flex items-center justify-center gap-3 py-10 text-gray-400">
                    <i class="fas fa-spinner fa-spin text-2xl"></i>
                </div>
            </div>
        </div>
        <div class="flex justify-end px-6 py-4 border-t-2 border-gray-200 bg-gray-50 sticky bottom-0">
            <button onclick="closeFilesModal()" class="px-5 py-2.5 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition">Close</button>
        </div>
    </div>
</div>

<!-- FILE VIEWER MODAL -->
<div id="viewFileModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.85);z-index:60;align-items:center;justify-content:center;padding:16px;">
    <div class="bg-white rounded-2xl w-full max-w-5xl shadow-2xl border-2 border-gray-200 flex flex-col" style="height:90vh;">
        <div class="flex items-center justify-between px-5 py-3 border-b-2 border-gray-200 flex-shrink-0">
            <div class="flex items-center gap-2 min-w-0">
                <i id="viewFileIcon" class="fas fa-file text-gray-500 flex-shrink-0"></i>
                <span id="viewFileTitle" class="font-bold text-gray-900 text-m truncate max-w-xs"></span>
                <span id="viewFileCounter" class="ml-2 px-2 py-0.5 bg-gray-100 text-gray-500 rounded-full text-m font-bold border border-gray-200 flex-shrink-0"></span>
            </div>
            <div class="flex items-center gap-2 flex-shrink-0">
                <button id="viewFilePrev" onclick="navigateFile(-1)" class="w-8 h-8 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg transition inline-flex items-center justify-center border border-gray-300"><i class="fas fa-chevron-left"></i></button>
                <button id="viewFileNext" onclick="navigateFile(1)"  class="w-8 h-8 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-lg transition inline-flex items-center justify-center border border-gray-300"><i class="fas fa-chevron-right"></i></button>
                <a id="viewFileDownload" href="#" class="px-4 py-2 bg-[#1e7b4b] text-white rounded-lg text-m font-bold hover:bg-[#0c4a2e] border border-[#165c38] inline-flex items-center gap-1.5 transition">
                    <i class="fas fa-download text-m"></i> Download
                </a>
                <button onclick="closeViewFile()" class="text-gray-400 hover:text-gray-700 hover:bg-gray-100 p-1.5 rounded-lg transition"><i class="fas fa-times"></i></button>
            </div>
        </div>
        <div class="flex-1 overflow-hidden bg-gray-900 rounded-b-2xl relative">
            <iframe id="viewFileFrame" src="" class="w-full h-full border-0"></iframe>
            <img id="viewFileImg" src="" alt="" class="hidden w-full h-full object-contain p-4">
        </div>
    </div>
</div>

<!-- UPLOAD / REPLACE MODAL -->
<div id="uploadModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:70;align-items:center;justify-content:center;padding:16px;">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-6 py-4 border-b-2 border-gray-200 flex items-center justify-between">
            <div>
                <h3 class="text-m font-bold text-gray-900" id="uploadModalTitle">Upload Document</h3>
                <p class="text-m text-gray-500 mt-0.5" id="uploadModalSubtitle"></p>
            </div>
            <button onclick="closeUploadModal()" class="text-gray-400 hover:text-gray-700 p-1.5 hover:bg-gray-100 rounded-lg transition"><i class="fas fa-times text-m"></i></button>
        </div>
        <div class="p-6 space-y-4">
            <div id="uploadDocTypeRow">
                <label class="block text-m font-bold text-gray-700 mb-1.5 uppercase tracking-wider">Document Type <span class="text-red-500">*</span></label>
                <div class="relative">
                    <select id="uploadDocType" class="w-full px-3 py-2.5 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-[#1e7b4b] focus:outline-none transition appearance-none bg-white"></select>
                    <i class="fas fa-chevron-down absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none text-m"></i>
                </div>
                <div id="uploadTypeStatus" class="hidden mt-1.5 text-m font-semibold"></div>
            </div>
            <div id="uploadReplaceTypeRow" class="hidden">
                <label class="block text-m font-bold text-gray-700 mb-1.5 uppercase tracking-wider">Replacing Document Type</label>
                <div class="px-3 py-2.5 border-2 border-amber-200 bg-amber-50 rounded-xl text-m font-bold text-amber-800 flex items-center gap-2">
                    <i class="fas fa-sync-alt text-amber-500"></i>
                    <span id="uploadReplaceTypeName"></span>
                </div>
            </div>
            <div>
                <label class="block text-m font-bold text-gray-700 mb-1.5 uppercase tracking-wider">File <span class="text-red-500">*</span></label>
                <div id="dropZone" onclick="document.getElementById('uploadFileInput').click()"
                     ondragover="event.preventDefault();this.classList.add('border-[#1e7b4b]','bg-emerald-50')"
                     ondragleave="this.classList.remove('border-[#1e7b4b]','bg-emerald-50')"
                     ondrop="handleUploadDrop(event)"
                     class="border-2 border-dashed border-gray-300 rounded-xl p-6 text-center cursor-pointer hover:border-[#1e7b4b] hover:bg-emerald-50 transition">
                    <i class="fas fa-cloud-upload-alt text-xl text-gray-300 mb-1 block"></i>
                    <p class="text-m font-semibold text-gray-600">Click or drag file here</p>
                    <p class="text-m text-gray-400 mt-0.5">PDF, JPG, PNG · Max 10MB</p>
                    <input type="file" id="uploadFileInput" accept=".pdf,.jpg,.jpeg,.png" class="hidden" onchange="handleUploadFileSelect(this)">
                </div>
                <div id="uploadPreview" class="hidden mt-2 p-3 bg-gray-50 border-2 border-gray-200 rounded-xl">
                    <div class="flex items-center gap-2">
                        <i id="uploadPreviewIcon" class="fas fa-file text-gray-400 text-lg flex-shrink-0"></i>
                        <div class="min-w-0 flex-1">
                            <p id="uploadPreviewName" class="text-m font-bold text-gray-800 truncate"></p>
                            <p id="uploadPreviewSize" class="text-m text-gray-400"></p>
                        </div>
                        <button onclick="clearUploadFile()" class="text-gray-400 hover:text-red-500 p-1 rounded transition"><i class="fas fa-times text-m"></i></button>
                    </div>
                </div>
            </div>
            <div id="uploadingProgress" class="hidden p-3 bg-blue-50 border border-blue-200 rounded-xl flex items-center gap-2">
                <i class="fas fa-spinner fa-spin text-blue-600 text-m"></i>
                <span class="text-m text-blue-700 font-semibold">Uploading...</span>
            </div>
            <div id="uploadResultMsg" class="hidden"></div>
        </div>
        <div class="flex justify-end gap-3 px-6 py-4 border-t-2 border-gray-200">
            <button onclick="closeUploadModal()" class="px-4 py-2 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition">Cancel</button>
            <button onclick="doUpload()" id="doUploadBtn" class="px-4 py-2 bg-[#1e7b4b] text-white rounded-xl text-m font-bold hover:bg-[#0c4a2e] transition shadow border border-[#165c38] inline-flex items-center gap-2">
                <i class="fas fa-upload text-m" id="doUploadBtnIcon"></i>
                <span id="doUploadBtnLabel">Upload</span>
            </button>
        </div>
    </div>
</div>

<!-- DELETE DOC CONFIRM MODAL -->
<div id="deleteDocModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:80;align-items:center;justify-content:center;padding:16px;">
    <div class="bg-white rounded-2xl w-full max-w-sm shadow-2xl border-2 border-gray-200">
        <div class="px-6 py-4 border-b-2 border-gray-200"><h3 class="text-m font-bold text-gray-900">Delete Document</h3></div>
        <div class="p-6 text-center">
            <div class="w-14 h-14 bg-red-100 rounded-full flex items-center justify-center mx-auto mb-4 border-2 border-red-200"><i class="fas fa-trash-alt text-red-600 text-lg"></i></div>
            <p class="text-m font-bold text-gray-900 mb-2">Delete this document?</p>
            <p class="text-m font-bold text-red-700 bg-red-50 p-2.5 rounded-lg border border-red-200 truncate" id="deleteDocName"></p>
            <p class="text-m text-gray-500 mt-3">This action cannot be undone.</p>
        </div>
        <div class="flex justify-end gap-3 px-6 py-4 border-t-2 border-gray-200">
            <button onclick="closeDeleteDoc()" class="px-4 py-2 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition">Cancel</button>
            <button onclick="confirmDeleteDoc()" id="confirmDelDocBtn" class="px-4 py-2 bg-red-600 text-white rounded-xl text-m font-bold hover:bg-red-700 transition border border-red-700 inline-flex items-center gap-1.5">
                <i class="fas fa-trash-alt text-m"></i> Delete
            </button>
        </div>
    </div>
</div>

<!-- DELETE DOC TYPE CONFIRM MODAL -->
<div id="deleteDocTypeModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:100;align-items:center;justify-content:center;padding:16px;">
    <div class="bg-white rounded-2xl w-full max-w-sm shadow-2xl border-2 border-gray-200">
        <div class="px-6 py-4 border-b-2 border-gray-200"><h3 class="text-m font-bold text-gray-900">Delete Document Type</h3></div>
        <div class="p-6 text-center">
            <div class="w-14 h-14 bg-red-100 rounded-full flex items-center justify-center mx-auto mb-4 border-2 border-red-200"><i class="fas fa-trash-alt text-red-600 text-lg"></i></div>
            <p class="text-m font-bold text-gray-900 mb-2">Remove this document type?</p>
            <p class="text-m font-bold text-red-700 bg-red-50 p-2.5 rounded-lg border border-red-200" id="deleteDocTypeName"></p>
            <p class="text-m text-gray-500 mt-3">Already uploaded files will not be affected.</p>
        </div>
        <div class="flex justify-end gap-3 px-6 py-4 border-t-2 border-gray-200">
            <button onclick="closeDeleteDocTypeModal()" class="px-4 py-2 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition">Cancel</button>
            <button onclick="confirmDeleteDocType()" id="confirmDelDocTypeBtn" class="px-4 py-2 bg-red-600 text-white rounded-xl text-m font-bold hover:bg-red-700 transition border border-red-700 inline-flex items-center gap-1.5">
                <i class="fas fa-trash-alt text-m"></i> Delete
            </button>
        </div>
    </div>
</div>

<!-- MANAGE DOC TYPES MODAL -->
<div id="docTypesModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:90;align-items:center;justify-content:center;padding:16px;">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-6 py-4 border-b-2 border-gray-200 flex items-center justify-between bg-gradient-to-r from-indigo-50 to-white">
            <div>
                <h3 class="text-m font-bold text-gray-900 flex items-center gap-2"><i class="fas fa-list-ul text-indigo-600"></i> Manage Document Types</h3>
                <p class="text-m text-gray-500 mt-0.5">Add or remove dropdown options</p>
            </div>
            <button onclick="closeDocTypesModal()" class="text-gray-400 hover:text-gray-700 p-1.5 hover:bg-gray-100 rounded-lg transition"><i class="fas fa-times text-m"></i></button>
        </div>
        <div class="p-6">
            <div class="flex gap-2 mb-5">
                <input type="text" id="newDocTypeName" placeholder="e.g. Medical Certificate"
                       class="flex-1 px-3 py-2.5 border-2 border-gray-200 rounded-xl text-m font-medium focus:border-indigo-500 focus:outline-none transition"
                       onkeydown="if(event.key==='Enter'){addDocType();}">
                <button onclick="addDocType()" class="px-4 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-m font-bold transition border border-indigo-700 inline-flex items-center gap-1.5">
                    <i class="fas fa-plus"></i> Add
                </button>
            </div>
            <div id="docTypesAddResult" class="hidden mb-3"></div>
            <div id="docTypesList" class="space-y-2 max-h-72 overflow-y-auto pr-1">
                <div class="text-center py-6 text-gray-400"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</div>
            </div>
        </div>
        <div class="flex justify-end px-6 py-4 border-t-2 border-gray-200">
            <button onclick="closeDocTypesModal()" class="px-5 py-2.5 text-m font-bold text-gray-700 hover:bg-gray-100 rounded-xl border-2 border-gray-300 transition">Done</button>
        </div>
    </div>
</div>

<!-- ATTENDANCE CONFIRM MODAL -->
<div id="confirm-modal" class="fixed inset-0 bg-black/50 z-50 p-4 backdrop-blur-sm" style="display:none;align-items:center;justify-content:center;">
    <div class="bg-white rounded-2xl w-full max-w-sm shadow-2xl border-2 border-gray-200 mx-auto my-auto">
        <div class="p-8 text-center">
            <div id="ci-icon" class="w-14 h-14 rounded-full flex items-center justify-center mx-auto mb-3 text-xl"></div>
            <h3 class="text-xl font-black text-gray-900 mb-1" id="ci-title"></h3>
            <p  class="text-base text-gray-500 mb-2" id="ci-sub"></p>
            <p  class="font-mono text-4xl font-black text-gray-900 mb-0.5" id="ci-time"></p>
            <p  class="text-base text-gray-400 mb-6" id="ci-date"></p>
            <div class="flex gap-3 justify-center">
                <button onclick="closeConfirm()" class="px-5 py-2.5 border-2 border-gray-200 rounded-xl text-base font-bold text-gray-600 hover:bg-gray-50 cursor-pointer">Cancel</button>
                <button id="ci-confirm" onclick="doConfirm()" class="px-5 py-2.5 rounded-xl text-base font-bold border-2 cursor-pointer">Confirm</button>
            </div>
        </div>
    </div>
</div>

<!-- MED CERT VIEWER MODAL -->
<div id="med-viewer-modal" class="fixed inset-0 bg-black/80 flex items-center justify-center hidden z-[60] p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-3xl max-h-[90vh] shadow-2xl border-2 border-gray-200 flex flex-col overflow-hidden">
        <div class="px-6 py-4 border-b-2 border-gray-100 flex items-center justify-between flex-shrink-0">
            <h3 class="text-xl font-black text-gray-900 flex items-center gap-2"><i class="fas fa-file-medical text-emerald-600"></i> Medical Certificate</h3>
            <button onclick="closeMedViewer()" class="w-9 h-9 flex items-center justify-center text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-xl"><i class="fas fa-times text-xl"></i></button>
        </div>
        <div id="med-viewer-content" class="flex-1 overflow-auto p-4 flex items-center justify-center bg-gray-100 min-h-[400px]">
            <div class="text-gray-400 text-lg font-semibold">Loading...</div>
        </div>
        <div class="px-6 py-4 border-t-2 border-gray-100 flex justify-end gap-3 flex-shrink-0">
            <a id="med-download-link" href="#" download class="px-5 py-2.5 bg-[#1e3a5f] text-white rounded-xl text-base font-black hover:bg-[#2a4a7f] flex items-center gap-2">
                <i class="fas fa-download"></i> Download
            </a>
            <button onclick="closeMedViewer()" class="px-5 py-2.5 border-2 border-gray-200 rounded-xl text-base font-bold text-gray-600 hover:bg-gray-50">Close</button>
        </div>
    </div>
</div>

<!-- Toast -->
<div id="toast" class="fixed bottom-6 right-6 z-[9999] flex items-center gap-3 px-4 py-3 rounded-xl shadow-xl border-2 text-base font-bold max-w-xs opacity-0 translate-y-20"
    style="transition:all .35s cubic-bezier(.34,1.56,.64,1);">
    <i id="toast-i" class="fas fa-check-circle"></i><span id="toast-m">—</span>
</div>

<!-- PTO Day Popup -->
<div id="pto-day-popup" class="fixed z-50 hidden bg-white border-2 border-gray-200 rounded-2xl shadow-2xl p-4 min-w-[240px] max-w-xs" style="top:100px;left:100px;">
    <div class="flex items-center justify-between mb-3">
        <div id="pdp-date" class="font-black text-gray-800 text-base"></div>
        <button onclick="document.getElementById('pto-day-popup').classList.add('hidden')" class="text-gray-400 hover:text-gray-700 text-lg leading-none">×</button>
    </div>
    <div id="pdp-list" class="space-y-1.5 text-base"></div>
</div>


<script>
const TODAY   = '<?php echo $today;?>';
const CUR_UID = <?php echo $current_user_id;?>;
const BLIMIT  = <?php echo BREAK_LIMIT;?>;
const LLIMIT  = <?php echo LUNCH_LIMIT;?>;
const CLIMIT  = <?php echo COFFEE_LIMIT;?>;
const PTO_MAX = <?php echo PTO_MAX_PER_DAY;?>;

let rec       = <?php echo json_encode($today_record?:null);?>;
let timerIv   = null;
let statIv    = [];
let pendAct   = null;
let selectedMedFile = null;
let ptoCalYear  = new Date().getFullYear();
let ptoCalMonth = new Date().getMonth();
let ptoCalData  = [];
let myPtoBalance = {total_days:<?php echo $my_balance['total_days'];?>, used_days:<?php echo $my_balance['used_days'];?>};

// VA Docs vars
let uploadVaId = null, uploadFile = null, uploadReplaceId = 0;
let pendingDelId = null, pendingDelTypeId = null;
let filesModalVaId = null, filesModalName = null;
let allFilesCache = [], viewerFiles = [], viewerIndex = 0;

const g = id => document.getElementById(id);
const MONTHS_FULL  = ['January','February','March','April','May','June','July','August','September','October','November','December'];
const MONTHS_SHORT = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const DAYS_SHORT   = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];

function fmtT(s)    { if(!s)return'—'; return new Date(s.replace(' ','T')).toLocaleTimeString('en-PH',{hour:'2-digit',minute:'2-digit',hour12:true}); }
function getPHNow() { return new Date(new Date().toLocaleString('en-US',{timeZone:'Asia/Manila'})); }
function fmt12(d)   { return d.toLocaleTimeString('en-PH',{hour:'2-digit',minute:'2-digit',hour12:true}); }
function fmtFull(d) { return d.toLocaleDateString('en-PH',{weekday:'long',year:'numeric',month:'long',day:'numeric'}); }
function secsToHMS(s){ s=Math.max(0,s|0); const h=s/3600|0,m=(s%3600)/60|0,sc=s%60; return`${String(h).padStart(2,'0')}:${String(m).padStart(2,'0')}:${String(sc).padStart(2,'0')}`; }
function fmtDateShort(ds){ const d=new Date(ds+'T12:00:00'); return`${MONTHS_SHORT[d.getMonth()]} ${d.getDate()} (${DAYS_SHORT[d.getDay()]})`; }
function fmtDateNice(ds){ const d=new Date(ds+'T12:00:00'); return`${MONTHS_SHORT[d.getMonth()]} ${d.getDate()}, ${d.getFullYear()}`; }
function escHtml(s) { if(!s) return ''; return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }
function fmtBytes(b) { if (b>=1048576) return (b/1048576).toFixed(1)+' MB'; if (b>=1024) return (b/1024).toFixed(0)+' KB'; return b+' B'; }

/* ══ LIVE CLOCK ══ */
setInterval(()=>{
    const _d=new Date(new Date().toLocaleString('en-US',{timeZone:'Asia/Manila'}));
    const _D=['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
    const _M=['January','February','March','April','May','June','July','August','September','October','November','December'];
    if(g('live-date-sub')) g('live-date-sub').textContent=_D[_d.getDay()]+', '+_M[_d.getMonth()]+' '+_d.getDate()+', '+_d.getFullYear()+' - Philippines Standard Time';
},1000);

/* ══ TOAST ══ */
function toast(msg,type='ok'){
    const C={ok:{bg:'#f0fdf4',bo:'#86efac',tx:'#166534',ic:'fa-check-circle',cc:'#16a34a'},err:{bg:'#fef2f2',bo:'#fca5a5',tx:'#991b1b',ic:'fa-times-circle',cc:'#dc2626'},warn:{bg:'#fffbeb',bo:'#fcd34d',tx:'#92400e',ic:'fa-exclamation-triangle',cc:'#d97706'}}[type]||{bg:'#f9fafb',bo:'#e5e7eb',tx:'#374151',ic:'fa-info-circle',cc:'#6b7280'};
    const t=g('toast'),i=g('toast-i'),m=g('toast-m');
    t.style.background=C.bg;t.style.borderColor=C.bo;t.style.color=C.tx;
    i.className=`fas ${C.ic}`;i.style.color=C.cc;m.textContent=msg;
    t.style.transform='translateY(0)';t.style.opacity='1';
    setTimeout(()=>{t.style.transform='translateY(80px)';t.style.opacity='0';},3500);
}

/* ══ MAIN TAB SWITCH ══ */
function setMainTab(tab){
    ['attendance','documents','teams','equipment'].forEach(t=>{
        const el=g(`maintab-content-${t}`);
        const btn=g(`maintab-${t}`);
        if(el) el.style.display=(t===tab?'block':'none');
        if(!btn)return;
        const isActive = t===tab;
        const isTeams = t==='teams';
        const isEquip = t==='equipment';
        if(isActive){
            btn.className=btn.className.replace(/bg-\S+|text-white|border-\S+/g,'').trim();
            if(isTeams)  btn.className='px-6 py-3 text-base font-bold rounded-t-xl border-2 border-b-0 transition-all -mb-0.5 whitespace-nowrap bg-indigo-600 text-white border-indigo-600';
            else if(isEquip) btn.className='px-6 py-3 text-base font-bold rounded-t-xl border-2 border-b-0 transition-all -mb-0.5 whitespace-nowrap bg-orange-500 text-white border-orange-500';
            else btn.className='px-6 py-3 text-base font-bold rounded-t-xl border-2 border-b-0 transition-all -mb-0.5 whitespace-nowrap bg-emerald-600 text-white border-emerald-600';
        } else {
            btn.className='px-6 py-3 text-base font-bold rounded-t-xl border-2 border-b-0 transition-all -mb-0.5 whitespace-nowrap bg-white text-gray-500 border-gray-200 hover:bg-gray-50';
        }
    });
}

/* ══ ATTENDANCE SUB-TAB ══ */
function setView(v){
    ['my','history','pto'].forEach(id=>{
        const el=g(`view-${id}`); const tab=g(`tab-${id}`);
        if(el) el.style.display=(id===v?'block':'none');
        if(!tab)return;
        if(id===v){tab.classList.remove('text-gray-500','border-transparent');tab.classList.add('text-emerald-700','border-emerald-600');}
        else{tab.classList.remove('text-emerald-700','border-emerald-600');tab.classList.add('text-gray-500','border-transparent');}
    });
    if(v==='history') loadHistory();
    if(v==='pto'){ setPtoTab('calendar'); loadPtoCal(); }
}

/* ══ PTO SUB-TAB ══ */
function setPtoTab(tab){
    ['calendar','request','myhistory'].forEach(t=>{
        const panel=g(`ptopanel-${t}`); const btn=g(`ptotab-${t}`);
        if(panel) panel.style.display=(t===tab?'block':'none');
        if(!btn)return;
        if(t===tab){btn.classList.remove('border-gray-200','text-gray-600');btn.classList.add('border-emerald-600','bg-emerald-600','text-white');}
        else{btn.classList.remove('border-emerald-600','bg-emerald-600','text-white');btn.classList.add('border-gray-200','text-gray-600');}
    });
    if(tab==='myhistory') loadMyPtoHistory();
}

/* ══ MED CERT HANDLING ══ */
function ptoTypeChanged(){
    const type=g('pf-type')?.value;
    const medSection=g('med-cert-section');
    const medCbRow=g('medcert-checkbox-row');
    if(type==='Sick Leave'){if(medSection)medSection.style.display='block';if(medCbRow)medCbRow.style.display='none';}
    else{if(medSection)medSection.style.display='none';if(medCbRow)medCbRow.style.display='flex';}
}
function handleMedFile(file){
    if(!file)return;
    if(!['application/pdf','image/jpeg','image/png'].includes(file.type)){toast('Only PDF, JPG, PNG files allowed.','err');return;}
    if(file.size>5*1024*1024){toast('File must be under 5MB.','err');return;}
    selectedMedFile=file;
    const ext=file.name.split('.').pop().toLowerCase();
    const iconMap={pdf:'fa-file-pdf text-red-500',jpg:'fa-file-image text-blue-500',jpeg:'fa-file-image text-blue-500',png:'fa-file-image text-blue-500'};
    g('med-file-icon').className=`fas ${iconMap[ext]||'fa-file text-gray-500'} text-xl`;
    g('med-file-name').textContent=file.name;
    g('med-file-size').textContent=(file.size/1024).toFixed(1)+' KB';
    g('med-cert-preview').classList.remove('hidden');
    g('med-drop-zone').classList.add('hidden');
}
function handleMedDrop(e){e.preventDefault();e.currentTarget.classList.remove('border-emerald-500','bg-emerald-100');const file=e.dataTransfer.files[0];if(file)handleMedFile(file);}
function clearMedCert(){selectedMedFile=null;g('med-cert-file-input').value='';g('med-cert-preview').classList.add('hidden');g('med-drop-zone').classList.remove('hidden');}
function viewMedCertFromHistory(ptoId){openMedViewer(`?view_med_cert=${ptoId}`,ptoId);}
function openMedViewer(url,ptoId){
    const modal=g('med-viewer-modal'),content=g('med-viewer-content'),dlLink=g('med-download-link');
    content.innerHTML='<div class="text-gray-400 text-lg font-semibold flex items-center gap-2"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
    modal.classList.remove('hidden');document.body.style.overflow='hidden';
    dlLink.href=url;dlLink.download=`med_cert_${ptoId}`;
    fetch(url,{method:'HEAD'}).then(r=>{
        const ct=r.headers.get('content-type')||'';
        if(ct.includes('pdf')) content.innerHTML=`<iframe src="${url}" class="w-full min-h-[500px] rounded-xl border-0" style="height:60vh;"></iframe>`;
        else if(ct.includes('image')) content.innerHTML=`<img src="${url}" class="max-w-full max-h-[65vh] rounded-xl shadow-lg object-contain" alt="Medical Certificate">`;
        else content.innerHTML=`<div class="text-red-500 text-lg font-bold">Cannot preview this file type.</div>`;
    }).catch(()=>{content.innerHTML=`<iframe src="${url}" class="w-full min-h-[500px] rounded-xl border-0" style="height:60vh;"></iframe>`;});
}
function closeMedViewer(){g('med-viewer-modal')?.classList.add('hidden');document.body.style.overflow='auto';}

/* ══ PTO CALENDAR ══ */
async function loadPtoCal(){
    const m=String(ptoCalMonth+1).padStart(2,'0');
    try{const r=await fetch(`?get_pto_calendar=1&month=${ptoCalYear}-${m}`);ptoCalData=await r.json();renderPtoCal();}
    catch(e){console.error(e);}
}
function renderPtoCal(){
    const m=String(ptoCalMonth+1).padStart(2,'0');
    g('pto-cal-title').textContent=`${MONTHS_FULL[ptoCalMonth]} ${ptoCalYear}`;
    const firstDay=new Date(`${ptoCalYear}-${m}-01`).getDay();
    const daysInMonth=new Date(ptoCalYear,ptoCalMonth+1,0).getDate();
    const dayMap={};
    ptoCalData.forEach(req=>{
        const s=new Date(req.start_date+'T12:00:00'),e=new Date(req.end_date+'T12:00:00');
        for(let d=new Date(s);d<=e;d.setDate(d.getDate()+1)){
            if([0,6].includes(d.getDay()))continue;
            const ds=d.toISOString().split('T')[0];
            if(ds.startsWith(`${ptoCalYear}-${m}`)){if(!dayMap[ds])dayMap[ds]=[];dayMap[ds].push(req);}
        }
    });
    let html='';
    for(let i=0;i<firstDay;i++) html+=`<div class="border border-gray-100 bg-gray-50 min-h-[80px] p-1"></div>`;
    for(let d=1;d<=daysInMonth;d++){
        const ds=`${ptoCalYear}-${m}-${String(d).padStart(2,'0')}`;
        const dow=new Date(ds+'T12:00:00').getDay();
        const isWe=dow===0||dow===6,isToday=ds===TODAY,isPast=ds<TODAY;
        const entries=dayMap[ds]||[],approved=entries.filter(x=>x.status==='Approved');
        const isFull=approved.length>=PTO_MAX;
        let bg=isWe?'bg-gray-100':'bg-white';if(isToday)bg='bg-emerald-50';
        const border=isToday?'border-2 border-emerald-400':'border border-gray-100';
        html+=`<div class="${bg} ${border} min-h-[80px] p-1.5 cursor-pointer hover:bg-blue-50 transition-colors relative" onclick="showDayPopup('${ds}',event)">`;
        html+=`<div class="flex items-center justify-between mb-1"><span class="text-base font-black ${isToday?'text-emerald-700':isWe?'text-gray-400':'text-gray-700'} ${isPast&&!isToday?'opacity-60':''}">${d}</span>${isFull&&!isWe?'<span class="text-base bg-red-100 text-red-700 font-black rounded px-1">Full</span>':''}</div>`;
        if(!isWe){
            entries.slice(0,3).forEach(req=>{
                const isMe=parseInt(req.user_id)===CUR_UID;
                const tc={'Vacation Leave':'bg-blue-200 text-blue-800','Birthday Leave':'bg-pink-200 text-pink-800','Sick Leave':'bg-amber-200 text-amber-800','Emergency Leave':'bg-red-200 text-red-800'};
                const sb=req.status==='Approved'?'border-emerald-400':'border-amber-400';
                html+=`<div class="${tc[req.leave_type]||'bg-gray-200 text-gray-800'} border ${sb} ${isMe?'ring-2 ring-blue-500':''} rounded text-base font-bold px-1 py-0.5 mb-0.5 truncate">${req.first_name}${isMe?' (You)':''}</div>`;
            });
            if(entries.length>3) html+=`<div class="text-base text-gray-400 font-bold">+${entries.length-3} more</div>`;
        }
        html+='</div>';
    }
    const trailing=(firstDay+daysInMonth)%7===0?0:7-((firstDay+daysInMonth)%7);
    for(let i=0;i<trailing;i++) html+=`<div class="border border-gray-100 bg-gray-50 min-h-[80px]"></div>`;
    g('pto-cal-grid').innerHTML=html;
}
function showDayPopup(ds,e){
    const entries=ptoCalData.filter(r=>{const s=new Date(r.start_date+'T12:00:00'),ed=new Date(r.end_date+'T12:00:00'),d=new Date(ds+'T12:00:00');return d>=s&&d<=ed;});
    const popup=g('pto-day-popup');
    g('pdp-date').textContent=fmtDateNice(ds);
    if(!entries.length){g('pdp-list').innerHTML='<div class="text-gray-400 italic text-base">No leave on this day.</div>';}
    else{
        const tc={'Vacation Leave':'bg-blue-100 text-blue-800','Birthday Leave':'bg-pink-100 text-pink-800','Sick Leave':'bg-amber-100 text-amber-800','Emergency Leave':'bg-red-100 text-red-800'};
        const SC={Approved:'bg-emerald-100 text-emerald-800',Pending:'bg-amber-100 text-amber-800',Declined:'bg-red-100 text-red-800',Cancelled:'bg-gray-100 text-gray-600'};
        g('pdp-list').innerHTML=entries.map(r=>`<div class="flex items-center gap-2 py-1 border-b border-gray-100 last:border-0"><div class="w-7 h-7 rounded-full bg-gradient-to-br from-emerald-500 to-teal-600 text-white text-base font-black flex items-center justify-center flex-shrink-0">${(r.first_name||'?')[0].toUpperCase()}</div><div class="flex-1 min-w-0"><div class="font-black text-gray-800 text-base truncate">${r.first_name} ${r.last_name}</div><div class="flex gap-1 mt-0.5 flex-wrap"><span class="text-base font-bold px-1.5 py-0.5 rounded ${tc[r.leave_type]||'bg-gray-100'}">${r.leave_type}</span><span class="text-base font-bold px-1.5 py-0.5 rounded ${SC[r.status]||'bg-gray-100'}">${r.status}</span></div></div></div>`).join('');
    }
    const rect=e.currentTarget.getBoundingClientRect();
    let left=rect.right+window.scrollX+4,top=rect.top+window.scrollY;
    if(left+260>window.innerWidth) left=rect.left+window.scrollX-264;
    popup.style.left=left+'px';popup.style.top=top+'px';popup.classList.remove('hidden');
}
document.addEventListener('click',function(e){const popup=g('pto-day-popup');if(popup&&!popup.contains(e.target)&&!e.target.closest('[onclick^="showDayPopup"]'))popup.classList.add('hidden');});
function ptoCalPrev(){if(ptoCalMonth===0){ptoCalMonth=11;ptoCalYear--;}else ptoCalMonth--;loadPtoCal();}
function ptoCalNext(){if(ptoCalMonth===11){ptoCalMonth=0;ptoCalYear++;}else ptoCalMonth++;loadPtoCal();}
function countWorkingDaysJS(sd,ed){let count=0,d=new Date(sd);const e=new Date(ed);while(d<=e){if(![0,6].includes(d.getDay()))count++;d.setDate(d.getDate()+1);}return Math.max(1,count);}
function ptoUpdatePreview(){
    const s=g('pf-start')?.value,e=g('pf-end')?.value;
    if(!s){g('pf-days-val').textContent='—';return;}
    const end=e||s;if(end<s){g('pf-days-val').textContent='⚠';return;}
    const days=countWorkingDaysJS(s,end);g('pf-days-val').textContent=days+' day'+(days>1?'s':'');
    if(g('pf-end'))g('pf-end').min=s;
}

/* ══ SUBMIT PTO ══ */
async function submitPtoRequest(){
    const warn=g('pf-warn'),type=g('pf-type')?.value,start=g('pf-start')?.value,end=g('pf-end')?.value||start,reason=g('pf-reason')?.value,medcert=g('pf-medcert')?.checked;
    warn.classList.add('hidden');
    if(!start){warn.textContent='Please select a start date.';warn.classList.remove('hidden');return;}
    if(end<start){warn.textContent='End date must be on or after start date.';warn.classList.remove('hidden');return;}
    const days=countWorkingDaysJS(start,end);
    const remaining=myPtoBalance.total_days-myPtoBalance.used_days;
    if(days>remaining){warn.textContent=`Not enough PTO balance. You have ${remaining} day(s) left.`;warn.classList.remove('hidden');return;}
    const fd=new FormData();
    fd.append('action','pto_submit');fd.append('leave_type',type);fd.append('start_date',start);fd.append('end_date',end);fd.append('reason',reason);
    if(medcert)fd.append('med_cert','1');
    if(type==='Sick Leave'&&selectedMedFile)fd.append('med_cert_file',selectedMedFile);
    try{
        const r=await fetch(location.href,{method:'POST',body:fd});
        const d=await r.json();
        if(d.success){
            toast(d.message,'ok');
            g('pf-start').value='';g('pf-end').value='';g('pf-reason').value='';if(g('pf-medcert'))g('pf-medcert').checked=false;
            g('pf-days-val').textContent='—';clearMedCert();loadPtoCal();loadMyPtoHistory();
        }else{warn.textContent=d.message||'Error.';warn.classList.remove('hidden');}
    }catch(e){toast('Network error','err');}
}

/* ══ MY PTO HISTORY ══ */
async function loadMyPtoHistory(){
    const yr=g('pto-hist-year')?.value||new Date().getFullYear();
    const tb=g('pto-hist-body');if(!tb)return;
    tb.innerHTML=`<tr><td colspan="8" class="text-center py-10 text-gray-400 bg-blue-50 border border-blue-200"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</td></tr>`;
    try{
        const r=await fetch(`?get_pto_history=1&year=${yr}`);const data=await r.json();renderMyPtoHistory(data);
        const rb=await fetch(`?get_pto_balance=1&year=${yr}`);const bal=await rb.json();
        if(bal){
            myPtoBalance=bal;const rem=bal.total_days-bal.used_days;
            const ring=g('pto-ring');if(ring)ring.style.strokeDashoffset=314-(314*(rem/bal.total_days));
            if(g('pto-bal-num'))g('pto-bal-num').textContent=`${rem}/${bal.total_days}`;
            if(g('pto-bal-remain'))g('pto-bal-remain').textContent=rem;
            if(g('pto-bal-used'))g('pto-bal-used').textContent=bal.used_days;
            if(g('pf-bal-display'))g('pf-bal-display').innerHTML=`${rem}<span class="text-base font-bold text-gray-400">/${bal.total_days}</span>`;
        }
    }catch(e){g('pto-hist-body').innerHTML=`<tr><td colspan="8" class="text-center py-6 text-red-500 border border-blue-100">Failed to load.</td></tr>`;}
}
function renderMyPtoHistory(data){
    const tb=g('pto-hist-body');if(!tb)return;
    const SC={Pending:'bg-amber-100 text-amber-800 border-amber-300',Approved:'bg-emerald-100 text-emerald-800 border-emerald-300',Declined:'bg-red-100 text-red-800 border-red-300',Cancelled:'bg-gray-100 text-gray-600 border-gray-300'};
    const tc={'Vacation Leave':'bg-blue-100 text-blue-800','Birthday Leave':'bg-pink-100 text-pink-800','Sick Leave':'bg-amber-100 text-amber-800','Emergency Leave':'bg-red-100 text-red-800'};
    if(!data.length){tb.innerHTML=`<tr><td colspan="8" class="text-center py-12 text-gray-400 bg-blue-50 border border-blue-200">No PTO records found.</td></tr>`;return;}
    let rows='',idx=0;
    data.forEach(r=>{
        const bg=idx%2===0?'#eff6ff':'#dbeafe';idx++;
        const canCancel=r.status==='Pending'||r.status==='Approved';
        const hasCert=r.med_cert&&r.med_cert_path;
        rows+=`<tr style="background:${bg};">
            <td class="border border-blue-200 px-3 py-2.5 text-center"><span class="inline-block px-2 py-0.5 rounded text-base font-black ${tc[r.leave_type]||'bg-gray-100 text-gray-700'}">${r.leave_type}</span></td>
            <td class="border border-blue-200 px-3 py-2.5 text-center font-black text-base">${r.days_count}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center font-mono text-base font-bold">${fmtDateNice(r.start_date)}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center font-mono text-base font-bold">${fmtDateNice(r.end_date)}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-base text-gray-600 max-w-[160px] truncate">${r.reason||'<span class="italic text-gray-400">—</span>'}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center text-base">${hasCert?`<button onclick="viewMedCertFromHistory(${r.id})" class="px-3 py-1.5 bg-amber-500 text-white text-base font-black rounded-lg border border-amber-600 hover:bg-amber-600 flex items-center gap-1 mx-auto"><i class="fas fa-eye"></i> View</button>`:r.med_cert?'<span class="text-emerald-600 font-black text-base">✓ Yes</span>':'<span class="text-gray-400 text-base">No</span>'}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center"><span class="inline-block px-2 py-0.5 rounded border text-base font-black ${SC[r.status]||'bg-gray-100'}">${r.status}</span>${r.admin_note?`<div class="text-base text-gray-500 mt-0.5 italic">${r.admin_note}</div>`:''}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">${canCancel?`<button onclick="cancelPto(${r.id})" class="px-3 py-1.5 bg-red-500 text-white text-base font-black rounded-lg border border-red-600 hover:bg-red-600">Cancel</button>`:'<span class="text-gray-300 text-base">—</span>'}</td>
        </tr>`;
    });
    tb.innerHTML=rows;
}
async function cancelPto(id){
    if(!confirm('Cancel this PTO request?'))return;
    const fd=new FormData();fd.append('action','pto_cancel');fd.append('pto_id',id);
    try{const r=await fetch(location.href,{method:'POST',body:fd});const d=await r.json();
        if(d.success){toast(d.message,'ok');loadMyPtoHistory();loadPtoCal();}else toast(d.message||'Error','err');
    }catch(e){toast('Network error','err');}
}

/* ══ BUTTON GRID ══ */
const BTN_ROWS=[
    [{label:'Log In',icon:'fa-sign-in-alt',act:'clock_in',base:'bg-green-800 border-green-900 border-4 text-white',doneFn:r=>!!r?.clock_in,lockedFn:r=>!!r?.clock_in},
     {label:'Log Out',icon:'fa-sign-out-alt',act:'clock_out',base:'bg-red-700 border-red-900 border-4 text-white',doneFn:r=>!!r?.clock_out,lockedFn:r=>!r?.clock_in||!!r?.clock_out}],
    [{label:'First Break Start',icon:'fa-coffee',act:'break1_start',base:'bg-green-500 border-green-700 border-4 text-white',doneFn:r=>!!r?.break1_start,lockedFn:r=>!r?.clock_in||!!r?.clock_out||!!r?.break1_start},
     {label:'First Break End',icon:'fa-play',act:'break1_end',base:'bg-orange-500 border-orange-700 border-4 text-white',doneFn:r=>!!r?.break1_end,lockedFn:r=>!r?.break1_start||!!r?.break1_end}],
    [{label:'Lunch Start',icon:'fa-utensils',act:'lunch_start',base:'bg-green-500 border-green-700 border-4 text-white',doneFn:r=>!!r?.lunch_start,lockedFn:r=>!r?.break1_end||!!r?.clock_out||!!r?.lunch_start},
     {label:'Lunch End',icon:'fa-check',act:'lunch_end',base:'bg-orange-500 border-orange-700 border-4 text-white',doneFn:r=>!!r?.lunch_end,lockedFn:r=>!r?.lunch_start||!!r?.lunch_end}],
    [{label:'Coffee Break Start',icon:'fa-mug-hot',act:'break2_start',base:'bg-green-500 border-green-700 border-4 text-white',doneFn:r=>!!r?.break2_start,lockedFn:r=>!r?.lunch_end||!!r?.clock_out||!!r?.break2_start},
     {label:'Coffee Break End',icon:'fa-play-circle',act:'break2_end',base:'bg-orange-500 border-orange-700 border-4 text-white',doneFn:r=>!!r?.break2_end,lockedFn:r=>!r?.break2_start||!!r?.break2_end}],
    [{label:'Meeting Start',icon:'fa-users',act:'meeting_start',base:'bg-green-500 border-green-700 border-4 text-white',doneFn:r=>!!r?.meeting_start,lockedFn:r=>!r?.clock_in||!!r?.clock_out||!!r?.meeting_start},
     {label:'Meeting End',icon:'fa-check-circle',act:'meeting_end',base:'bg-orange-500 border-orange-700 border-4 text-white',doneFn:r=>!!r?.meeting_end,lockedFn:r=>!r?.meeting_start||!!r?.meeting_end}],
    [{label:'Coaching Start',icon:'fa-graduation-cap',act:'coaching_start',base:'bg-green-500 border-green-700 border-4 text-white',doneFn:r=>!!r?.coaching_start,lockedFn:r=>!r?.clock_in||!!r?.clock_out||!!r?.coaching_start},
     {label:'Coaching End',icon:'fa-check-circle',act:'coaching_end',base:'bg-orange-500 border-orange-700 border-4 text-white',doneFn:r=>!!r?.coaching_end,lockedFn:r=>!r?.coaching_start||!!r?.coaching_end}],
];
function renderBtnGrid(){
    const grid=g('btn-grid');if(!grid)return;
    let html='';
    BTN_ROWS.forEach(row=>{
        row.forEach(btn=>{
            const done=btn.doneFn(rec),locked=btn.lockedFn(rec);
            let cls=`flex items-center justify-center gap-2 px-3 py-4 rounded-xl text-base font-black transition-all `;
            if(locked&&!done) cls+=`${btn.base} opacity-30 cursor-not-allowed`;
            else if(done) cls+=`bg-gray-200 border-4 border-gray-300 text-gray-400 cursor-default`;
            else cls+=`${btn.base} hover:opacity-90 cursor-pointer active:scale-95`;
            const onclick=(locked&&!done)||done?'':`onclick="doAction('${btn.act}')"`;
            html+=`<button ${onclick} class="${cls}" ${(locked&&!done)||done?'disabled':''}><i class="fas ${btn.icon}"></i>${btn.label}${done?' ✓':''}</button>`;
        });
    });
    grid.innerHTML=html;
}

/* ══ LOGGED TABLE ══ */
function refreshLoggedTable(){
    const tb=g('logged-body');if(!tb)return;
    const r=rec;
    const fT=s=>s?new Date(s.replace(' ','T')).toLocaleTimeString('en-PH',{hour:'2-digit',minute:'2-digit',hour12:true}):'—';
    function durStr(s,e){if(!s)return'—';if(!e)return'<span class="text-amber-500 font-mono font-bold">ongoing</span>';
        const sec=Math.max(0,Math.round((new Date(e.replace(' ','T'))-new Date(s.replace(' ','T')))/1000));
        return`<span class="font-mono font-black text-gray-800">${secsToHMS(sec)}</span>`;}
    const entries=[
        {label:'Work',s:r?.clock_in,e:r?.clock_out,color:'text-emerald-700'},
        {label:'Break',s:r?.break1_start,e:r?.break1_end,color:'text-amber-700'},
        {label:'Lunch',s:r?.lunch_start,e:r?.lunch_end,color:'text-blue-700'},
        {label:'Coffee',s:r?.break2_start,e:r?.break2_end,color:'text-purple-700'},
        {label:'Meeting',s:r?.meeting_start,e:r?.meeting_end,color:'text-teal-700'},
        {label:'Coaching',s:r?.coaching_start,e:r?.coaching_end,color:'text-orange-700'},
    ];
    let rowIdx=0,html='';
    entries.forEach(en=>{
        if(!en.s)return;
        const bg=rowIdx%2===0?'#eff6ff':'#dbeafe';rowIdx++;
        html+=`<tr style="background:${bg};"><td class="px-3 py-2 border border-blue-100 font-black text-base ${en.color}">${en.label}</td><td class="px-3 py-2 border border-blue-100 text-center font-mono text-base font-bold">${fT(en.s)}</td><td class="px-3 py-2 border border-blue-100 text-center font-mono text-base font-bold">${fT(en.e)||'—'}</td><td class="px-3 py-2 border border-blue-100 text-center text-base">${durStr(en.s,en.e)}</td></tr>`;
    });
    tb.innerHTML=html||`<tr><td colspan="4" class="px-3 py-4 text-center text-gray-400 italic text-base border border-blue-100 bg-blue-50">No entries yet.</td></tr>`;
}

/* ══ STATS REFRESH ══ */
function refreshStats(){
    const r=rec;
    statIv.forEach(iv=>clearInterval(iv));statIv=[];
    function staticSec(s,e){if(!s||!e)return null;return Math.max(0,Math.round((new Date(e.replace(' ','T'))-new Date(s.replace(' ','T')))/1000));}
    function setRowStatic(wid,vid,secs,over){
        const sv=g(vid),wr=g(wid);
        if(sv)sv.textContent=secs!==null?secsToHMS(secs):'—';
        if(wr){wr.classList.toggle('border-red-300',!!over);wr.classList.toggle('border-gray-200',!over);}
        if(sv){sv.classList.toggle('text-red-600',!!over);sv.classList.toggle('text-gray-900',!over);}
    }
    function setRowLive(wid,vid,startStr,limit){
        const sv=g(vid),wr=g(wid);if(!sv)return;
        const tick=()=>{
            const secs=Math.max(0,Math.round((Date.now()-new Date(startStr.replace(' ','T')).getTime())/1000));
            const over=limit>0&&secs>=limit*60;
            sv.textContent=secsToHMS(secs);
            if(wr){wr.classList.toggle('border-red-300',over);wr.classList.toggle('border-gray-200',!over);}
            sv.classList.toggle('text-red-600',over);sv.classList.toggle('text-gray-900',!over);
        };
        tick();statIv.push(setInterval(tick,1000));
    }
    if(!r?.clock_in)setRowStatic('sr-working','sv-working',null,false);
    else if(r?.clock_out)setRowStatic('sr-working','sv-working',staticSec(r.clock_in,r.clock_out),false);
    else{const tickW=()=>{const sv=g('sv-working');if(!sv)return;sv.textContent=secsToHMS(Math.max(0,Math.round((Date.now()-new Date(r.clock_in.replace(' ','T')).getTime())/1000)));};tickW();statIv.push(setInterval(tickW,1000));}
    if(!r?.break1_start)setRowStatic('sr-break','sv-break',null,false);
    else if(r?.break1_end){const s=staticSec(r.break1_start,r.break1_end);setRowStatic('sr-break','sv-break',s,s>BLIMIT*60);}
    else setRowLive('sr-break','sv-break',r.break1_start,BLIMIT);
    if(!r?.lunch_start)setRowStatic('sr-lunch','sv-lunch',null,false);
    else if(r?.lunch_end){const s=staticSec(r.lunch_start,r.lunch_end);setRowStatic('sr-lunch','sv-lunch',s,s>LLIMIT*60);}
    else setRowLive('sr-lunch','sv-lunch',r.lunch_start,LLIMIT);
    if(!r?.break2_start)setRowStatic('sr-coffee','sv-coffee',null,false);
    else if(r?.break2_end){const s=staticSec(r.break2_start,r.break2_end);setRowStatic('sr-coffee','sv-coffee',s,s>CLIMIT*60);}
    else setRowLive('sr-coffee','sv-coffee',r.break2_start,CLIMIT);
    if(!r?.meeting_start)setRowStatic('sr-meeting','sv-meeting',null,false);
    else if(r?.meeting_end)setRowStatic('sr-meeting','sv-meeting',staticSec(r.meeting_start,r.meeting_end),false);
    else setRowLive('sr-meeting','sv-meeting',r.meeting_start,0);
    if(!r?.coaching_start)setRowStatic('sr-coaching','sv-coaching',null,false);
    else if(r?.coaching_end)setRowStatic('sr-coaching','sv-coaching',staticSec(r.coaching_start,r.coaching_end),false);
    else setRowLive('sr-coaching','sv-coaching',r.coaching_start,0);
}

/* ══ TIMER BAR ══ */
function updateTimer(){
    if(timerIv){clearInterval(timerIv);timerIv=null;}
    const bar=g('timer-bar'),lbl=g('tb-label'),val=g('tb-val'),hint=g('tb-hint');
    if(!bar)return;
    function getActive(){
        if(rec?.break1_start&&!rec?.break1_end)   return{s:rec.break1_start,limit:BLIMIT,name:'First Break'};
        if(rec?.lunch_start&&!rec?.lunch_end)      return{s:rec.lunch_start,limit:LLIMIT,name:'Lunch'};
        if(rec?.break2_start&&!rec?.break2_end)    return{s:rec.break2_start,limit:CLIMIT,name:'Coffee Break'};
        if(rec?.coaching_start&&!rec?.coaching_end)return{s:rec.coaching_start,limit:9999,name:'Coaching'};
        if(rec?.meeting_start&&!rec?.meeting_end)  return{s:rec.meeting_start,limit:9999,name:'Meeting'};
        return null;
    }
    const ab=getActive();
    if(!ab){
        bar.className='flex items-center justify-between gap-3 border-2 border-gray-200 rounded-xl px-4 py-2 bg-white min-w-[180px]';
        lbl.textContent='No Active Session';lbl.className='text-base font-black uppercase tracking-widest text-gray-400';
        val.textContent='—';val.className='font-mono text-lg font-black text-gray-800';
        if(hint)hint.textContent='';return;
    }
    const tick=()=>{
        const ab2=getActive();if(!ab2)return;
        const secs=Math.max(0,Math.floor((Date.now()-new Date(ab2.s.replace(' ','T')).getTime())/1000));
        const m=secs/60|0,s=secs%60,over=ab2.limit<9999&&m>=ab2.limit;
        val.textContent=`${String(m).padStart(2,'0')}:${String(s).padStart(2,'0')}`;
        lbl.textContent=ab2.name;
        if(hint)hint.textContent=ab2.limit<9999?(over?`⚠ Over ${ab2.limit}m`:`limit ${ab2.limit}m`):'';
        bar.className=`flex items-center justify-between gap-3 border-2 rounded-xl px-4 py-2 min-w-[180px] ${over?'border-red-300 bg-red-50':'border-emerald-300 bg-emerald-50'}`;
        lbl.className=`text-base font-black uppercase tracking-widest ${over?'text-red-600':'text-emerald-600'}`;
        val.className=`font-mono text-lg font-black ${over?'text-red-700':'text-emerald-800'}`;
    };
    tick();timerIv=setInterval(tick,1000);
}

/* ══ CONFIRM MODAL ══ */
const AMETA={
    clock_in:{label:'Log In',ib:'#d1fae5',ic:'#065f46',bg:'#059669',bo:'#047857'},
    clock_out:{label:'Log Out',ib:'#fee2e2',ic:'#b91c1c',bg:'#dc2626',bo:'#b91c1c'},
    break1_start:{label:'First Break Start',ib:'#fef3c7',ic:'#b45309',bg:'#f59e0b',bo:'#d97706'},
    break1_end:{label:'First Break End',ib:'#fef3c7',ic:'#b45309',bg:'#f59e0b',bo:'#d97706'},
    lunch_start:{label:'Lunch Start',ib:'#dbeafe',ic:'#1d4ed8',bg:'#3b82f6',bo:'#2563eb'},
    lunch_end:{label:'Lunch End',ib:'#dbeafe',ic:'#1d4ed8',bg:'#3b82f6',bo:'#2563eb'},
    break2_start:{label:'Coffee Break Start',ib:'#ede9fe',ic:'#6d28d9',bg:'#8b5cf6',bo:'#7c3aed'},
    break2_end:{label:'Coffee Break End',ib:'#ede9fe',ic:'#6d28d9',bg:'#8b5cf6',bo:'#7c3aed'},
    meeting_start:{label:'Meeting Start',ib:'#ccfbf1',ic:'#0f766e',bg:'#14b8a6',bo:'#0d9488'},
    meeting_end:{label:'Meeting End',ib:'#ccfbf1',ic:'#0f766e',bg:'#14b8a6',bo:'#0d9488'},
    coaching_start:{label:'Coaching Start',ib:'#ffedd5',ic:'#c2410c',bg:'#f97316',bo:'#ea580c'},
    coaching_end:{label:'Coaching End',ib:'#ffedd5',ic:'#c2410c',bg:'#f97316',bo:'#ea580c'},
};
function doAction(action){
    const m=AMETA[action];if(!m)return;
    const now=getPHNow();
    const ic=g('ci-icon');
    ic.style.cssText=`background:${m.ib};color:${m.ic};width:56px;height:56px;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 12px;font-size:22px;`;
    ic.innerHTML=`<i class="fas fa-clock"></i>`;
    g('ci-title').textContent=`Confirm: ${m.label}`;g('ci-sub').textContent='Log this action now?';
    g('ci-time').textContent=fmt12(now);g('ci-date').textContent=fmtFull(now);
    const cb=g('ci-confirm');
    cb.style.cssText=`background:${m.bg};border-color:${m.bo};color:#fff;padding:10px 22px;border-radius:12px;font-size:1rem;font-weight:700;border:2px solid;cursor:pointer;`;
    pendAct=action;g('confirm-modal').style.display='flex';document.body.style.overflow='hidden';
}
function closeConfirm(){g('confirm-modal').style.display='none';document.body.style.overflow='auto';pendAct=null;}
async function doConfirm(){
    if(!pendAct)return;
    const action=pendAct;closeConfirm();
    const wm=g('work-mode-select')?.value||'Onsite';
    const fd=new FormData();fd.append('action',action);fd.append('work_date',TODAY);fd.append('work_mode',wm);
    try{
        const res=await fetch(location.href,{method:'POST',body:fd});const d=await res.json();
        if(d.success){toast(d.message,'ok');rec=d.record;reRenderAll(d.record);}
        else toast(d.message||'Error','err');
    }catch(e){toast('Network error','err');}
}

function reRenderAll(r){
    const working=!!(r?.clock_in&&!r?.clock_out),clockedOut=!!r?.clock_out;
    const SC={'Present':'bg-emerald-100 text-emerald-800 border-emerald-300','Late':'bg-amber-100 text-amber-800 border-amber-300','Absent':'bg-red-100 text-red-800 border-red-300','Half Day':'bg-blue-100 text-blue-800 border-blue-300','Leave':'bg-rose-100 text-rose-800 border-rose-300'};
    const sCls=SC[r?.status]||'bg-gray-100 text-gray-600 border-gray-300';
    g('my-status-cell').innerHTML=r?.status?`<span class="inline-block px-3 py-1 rounded-lg border-2 text-base font-black ${sCls}">${r.status}</span>`:'';
    const b=g('clock-status');
    if(b){
        if(working){b.className='flex items-center gap-2 px-3 py-1.5 rounded-xl border-2 text-base font-black border-emerald-300 text-emerald-700';b.innerHTML='<span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>Working';}
        else if(clockedOut){b.className='flex items-center gap-2 px-3 py-1.5 rounded-xl border-2 text-base font-black border-gray-300 text-gray-500';b.innerHTML='<span class="w-2 h-2 rounded-full bg-gray-400"></span>Shift Ended';}
        else{b.className='flex items-center gap-2 px-3 py-1.5 rounded-xl border-2 text-base font-black border-gray-200 text-gray-400';b.innerHTML='<span class="w-2 h-2 rounded-full bg-gray-300"></span>Not Clocked In';}
    }
    const wms=g('work-mode-select');
    if(wms){if(r?.clock_in)wms.classList.add('opacity-50','pointer-events-none');else wms.classList.remove('opacity-50','pointer-events-none');}
    renderBtnGrid();refreshLoggedTable();updateTimer();refreshStats();
}

/* ══ MY HISTORY ══ */
async function loadHistory(){
    const month=g('hist-month')?.value||'<?php echo date('Y-m');?>';
    const tb=g('hist-body');if(!tb)return;
    tb.innerHTML=`<tr><td colspan="8" class="text-center py-10 text-gray-400 bg-blue-50 text-base border border-blue-100"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</td></tr>`;
    try{const r=await fetch(`?get_calendar=1&month=${month}`);renderHistory(await r.json(),month);}
    catch(e){g('hist-body').innerHTML=`<tr><td colspan="8" class="text-center py-6 text-red-500 text-base border border-blue-100">Failed to load.</td></tr>`;}
}
function histDuration(s,e,lim){
    if(!s)return'<span class="text-gray-300 font-mono font-bold">—</span>';
    if(!e)return'<span class="text-amber-500 font-mono font-bold text-base">ongoing</span>';
    const secs=Math.max(0,Math.round((new Date(e.replace(' ','T'))-new Date(s.replace(' ','T')))/1000));
    const hms=secsToHMS(secs),over=lim>0&&(secs/60|0)>=lim;
    return over?`<span class="bg-red-100 text-red-800 font-black rounded-lg px-2 py-0.5 font-mono text-base">${hms} ⚠</span>`
               :`<span class="bg-emerald-100 text-emerald-800 font-black rounded-lg px-2 py-0.5 font-mono text-base">${hms}</span>`;}
function calcWork(r){
    if(!r?.clock_in||!r?.clock_out)return'<span class="text-gray-300 font-mono font-bold">—</span>';
    const raw=Math.max(0,Math.round((new Date(r.clock_out.replace(' ','T'))-new Date(r.clock_in.replace(' ','T')))/1000));
    return`<span class="font-mono font-black text-gray-900 text-base">${secsToHMS(raw)}</span>`;}
function renderHistory(data,month){
    const tb=g('hist-body');if(!tb)return;
    const[yr,mo]=month.split('-').map(Number);const dim=new Date(yr,mo,0).getDate();
    const SC={'Present':'bg-emerald-100 text-emerald-800 border-emerald-300','Late':'bg-amber-100 text-amber-800 border-amber-300','Absent':'bg-red-100 text-red-800 border-red-300','Half Day':'bg-blue-100 text-blue-800 border-blue-300','Leave':'bg-rose-100 text-rose-800 border-rose-300'};
    let rows='',rowIdx=0;
    for(let d=1;d<=dim;d++){
        const ds=`${yr}-${String(mo).padStart(2,'0')}-${String(d).padStart(2,'0')}`;
        const dow=new Date(ds+'T12:00:00').getDay();

        // REST DAY (weekend) — merged row, red background
        if(dow===0||dow===6){
            rows+=`<tr style="background:#fee2e2;">
                <td class="border border-red-300 px-3 py-2 text-left"><span class="font-black text-base text-red-700">${fmtDateShort(ds)}</span></td>
                <td colspan="7" class="border border-red-300 px-3 py-2 text-center">
                    <span class="inline-block px-4 py-1 rounded-lg bg-red-200 text-red-800 font-black text-base tracking-wider">🛑 REST DAY</span>
                </td>
            </tr>`;
            continue;
        }

        const r=data[ds],isT=ds===TODAY,isFu=ds>TODAY;
        const status=r?r.status:(isFu?null:'Absent');

        // ON LEAVE — merged row, amber/yellow background
        if(status==='Leave'){
            rows+=`<tr style="background:#fef3c7;">
                <td class="border border-amber-300 px-3 py-2 text-left">
                    <span class="font-black text-base text-amber-800">${fmtDateShort(ds)}</span>
                </td>
                <td colspan="7" class="border border-amber-300 px-3 py-2 text-center">
                    <span class="inline-block px-4 py-1 rounded-lg bg-amber-200 text-amber-800 font-black text-base tracking-wider">🏖️ ON LEAVE</span>
                </td>
            </tr>`;
            rowIdx++;
            continue;
        }

        const evenBg=rowIdx%2===0?'#eff6ff':'#dbeafe';
        const rowStyle=isT?'background:#ecfdf5;outline:2px solid #6ee7b7;outline-offset:-2px;':'background:'+evenBg+';';
        rowIdx++;
        let statusCell='';
        if(isFu)statusCell='<span class="text-gray-300 text-base">—</span>';
        else if(status)statusCell=`<span class="inline-block px-2 py-0.5 rounded border-2 text-base font-black ${SC[status]||'bg-gray-100 text-gray-600 border-gray-300'}">${status}</span>`;
        else statusCell='<span class="text-gray-300 text-base">—</span>';
        rows+=`<tr style="${rowStyle}"><td class="border border-blue-200 px-3 py-2.5 text-left"><span class="font-black text-base text-gray-800">${fmtDateShort(ds)}</span></td><td class="border border-blue-200 px-3 py-2.5 text-center">${statusCell}</td><td class="border border-blue-200 px-3 py-2.5 text-center">${calcWork(r)}</td><td class="border border-blue-200 px-3 py-2.5 text-center">${histDuration(r?.break1_start,r?.break1_end,BLIMIT)}</td><td class="border border-blue-200 px-3 py-2.5 text-center">${histDuration(r?.lunch_start,r?.lunch_end,LLIMIT)}</td><td class="border border-blue-200 px-3 py-2.5 text-center">${histDuration(r?.break2_start,r?.break2_end,CLIMIT)}</td><td class="border border-blue-200 px-3 py-2.5 text-center">${histDuration(r?.coaching_start,r?.coaching_end,0)}</td><td class="border border-blue-200 px-3 py-2.5 text-center">${histDuration(r?.meeting_start,r?.meeting_end,0)}</td></tr>`;
    }
    tb.innerHTML=rows||`<tr><td colspan="8" class="text-center py-12 text-gray-400 text-base border border-blue-200 bg-blue-50">No records for this month.</td></tr>`;}
/* ══ VA DOCUMENTS ══ */
function showModal(id) { document.getElementById(id).style.display = 'flex'; document.body.style.overflow = 'hidden'; }
function hideModal(id) { document.getElementById(id).style.display = 'none'; document.body.style.overflow = 'auto'; }

function copyCell(btn, text) {
    navigator.clipboard.writeText(text).then(() => {
        const icon = btn.querySelector('i');
        if (icon) { const orig = icon.className; icon.className = 'fas fa-check text-emerald-500 text-m flex-shrink-0'; setTimeout(() => icon.className = orig, 1800); }
    });
}

function openFilesModal(vaId, vaName) {
    filesModalVaId = vaId; filesModalName = vaName;
    document.getElementById('filesModalSubtitle').textContent = vaName;
    document.getElementById('filesModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    loadFilesList(vaId);
}
function closeFilesModal() {
    document.getElementById('filesModal').classList.add('hidden');
    document.body.style.overflow = 'auto';
    filesModalVaId = null; filesModalName = null; allFilesCache = []; viewerFiles = [];
}
function loadFilesList(vaId) {
    const list = document.getElementById('filesListContent');
    list.innerHTML = '<div class="flex items-center justify-center gap-3 py-10 text-gray-400"><i class="fas fa-spinner fa-spin text-2xl"></i></div>';
    fetch('?get_docs=' + vaId).then(r => r.json()).then(data => {
        allFilesCache = data.documents || [];
        const totalTypes = data.total_types || 0, filledTypes = data.filled_types || 0;
        const badge = document.getElementById('filesProgressBadge');
        const isComplete = totalTypes > 0 && filledTypes >= totalTypes;
        if (isComplete) { badge.className = 'px-3 py-1.5 rounded-lg border-2 text-m font-bold bg-emerald-100 text-emerald-700 border-emerald-300'; badge.innerHTML = `<i class="fas fa-check-circle mr-1"></i>${filledTypes}/${totalTypes} Complete`; }
        else if (filledTypes > 0) { badge.className = 'px-3 py-1.5 rounded-lg border-2 text-m font-bold bg-amber-100 text-amber-700 border-amber-300'; badge.innerHTML = `<i class="fas fa-folder-open mr-1"></i>${filledTypes}/${totalTypes} types filled`; }
        else { badge.className = 'px-3 py-1.5 rounded-lg border-2 text-m font-bold bg-gray-100 text-gray-500 border-gray-300'; badge.innerHTML = `<i class="fas fa-folder mr-1"></i>0/${totalTypes} types filled`; }
        const filterSel = document.getElementById('filesTypeFilter');
        const prevFilter = filterSel.value;
        const types = [...new Set(allFilesCache.map(d => d.doc_type))].sort();
        filterSel.innerHTML = '<option value="">All Types</option>' + types.map(t => `<option value="${escHtml(t)}"${t === prevFilter ? ' selected' : ''}>${escHtml(t)}</option>`).join('');
        renderFilteredFiles();
    }).catch(() => { document.getElementById('filesListContent').innerHTML = '<div class="p-4 bg-red-50 border-2 border-red-200 text-red-700 rounded-xl font-semibold">Error loading documents.</div>'; });
}
function renderFilteredFiles() {
    const filterVal = document.getElementById('filesTypeFilter').value;
    viewerFiles = filterVal ? allFilesCache.filter(d => d.doc_type === filterVal) : allFilesCache;
    const list = document.getElementById('filesListContent');
    if (!viewerFiles.length) {
        list.innerHTML = `<div class="text-center py-12 bg-gray-50 rounded-xl border-2 border-dashed border-gray-300"><i class="fas fa-folder-open text-5xl text-gray-200 mb-3 block"></i><p class="text-m font-semibold text-gray-400">${filterVal ? 'No files for this type' : 'No documents yet'}</p></div>`;
        return;
    }
    const grouped = {};
    viewerFiles.forEach(doc => { const t = doc.doc_type || 'Other'; if (!grouped[t]) grouped[t] = []; grouped[t].push(doc); });
    let html = '';
    Object.keys(grouped).sort().forEach(type => {
        html += `<div class="mb-4"><div class="flex items-center gap-2 mb-2"><span class="px-2.5 py-1 bg-indigo-100 text-indigo-800 border border-indigo-300 rounded-full text-m font-bold">${escHtml(type)}</span></div>`;
        grouped[type].forEach(doc => {
            const flatIdx = viewerFiles.findIndex(d => d.id === doc.id);
            const isPdf = doc.file_mime === 'application/pdf';
            const bgCls = isPdf ? 'bg-red-50 border-red-200 hover:border-red-300' : 'bg-purple-50 border-purple-200 hover:border-purple-300';
            const iconCls = isPdf ? 'fa-file-pdf text-red-500' : 'fa-file-image text-purple-500';
            const typeLabel = isPdf ? 'PDF' : (doc.ext ? doc.ext.toUpperCase() : 'IMG');
            html += `<div class="flex items-center gap-3 p-3.5 ${bgCls} border-2 rounded-xl transition-all mb-2">
                <div class="w-10 h-10 bg-white rounded-lg flex items-center justify-center flex-shrink-0 border border-gray-200 shadow-sm"><i class="fas ${iconCls} text-lg"></i></div>
                <div class="min-w-0 flex-1">
                    <p class="font-bold text-gray-800 truncate text-m">${escHtml(doc.file_name)}</p>
                    <p class="text-m text-gray-400 mt-0.5"><span class="px-1.5 py-0.5 bg-white border border-gray-200 rounded text-m font-semibold text-gray-600">${typeLabel}</span> &bull; ${doc.file_size_formatted} &bull; ${doc.created_at_formatted}</p>
                </div>
                <div class="flex items-center gap-1.5 flex-shrink-0">
                    <button onclick="viewFileAt(${flatIdx})" class="px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-m font-bold border border-blue-700 transition inline-flex items-center gap-1"><i class="fas fa-eye"></i> View</button>
                    <button onclick="openReplaceModal(${doc.id}, '${escHtml(doc.doc_type)}')" class="px-3 py-1.5 bg-amber-500 hover:bg-amber-600 text-white rounded-lg text-m font-bold border border-amber-600 transition" title="Replace file"><i class="fas fa-sync-alt"></i></button>
                    <button onclick="askDeleteDoc(${doc.id},'${escHtml(doc.file_name)}')" class="px-3 py-1.5 bg-red-600 hover:bg-red-700 text-white rounded-lg text-m font-bold border border-red-700 transition"><i class="fas fa-trash"></i></button>
                </div>
            </div>`;
        });
        html += `</div>`;
    });
    list.innerHTML = html;
}

function viewFileAt(idx) { viewerIndex = idx; renderViewerFile(); showModal('viewFileModal'); }
function renderViewerFile() {
    if (!viewerFiles.length) return;
    const doc = viewerFiles[viewerIndex];
    const url = '?view_doc=' + doc.id;
    const isPdf = doc.file_mime === 'application/pdf', isImg = doc.file_mime && doc.file_mime.startsWith('image/');
    document.getElementById('viewFileTitle').textContent   = doc.file_name;
    document.getElementById('viewFileCounter').textContent = (viewerIndex + 1) + ' / ' + viewerFiles.length;
    document.getElementById('viewFileDownload').href       = url;
    document.getElementById('viewFileDownload').download   = doc.file_name;
    document.getElementById('viewFileIcon').className      = 'fas fa-' + (isPdf ? 'file-pdf text-red-500' : 'file-image text-purple-500') + ' flex-shrink-0';
    document.getElementById('viewFilePrev').disabled       = viewerIndex === 0;
    document.getElementById('viewFileNext').disabled       = viewerIndex === viewerFiles.length - 1;
    const frame = document.getElementById('viewFileFrame'), img = document.getElementById('viewFileImg');
    if (isImg) { frame.classList.add('hidden'); frame.src = ''; img.classList.remove('hidden'); img.src = url; }
    else       { img.classList.add('hidden'); img.src = ''; frame.classList.remove('hidden'); frame.src = url; }
}
function navigateFile(dir) { const n = viewerIndex + dir; if (n < 0 || n >= viewerFiles.length) return; viewerIndex = n; renderViewerFile(); }
function closeViewFile() { hideModal('viewFileModal'); document.getElementById('viewFileFrame').src = ''; document.getElementById('viewFileImg').src = ''; }

function openUploadModal(vaId, vaName) {
    uploadVaId = vaId; uploadReplaceId = 0; clearUploadFile();
    document.getElementById('uploadResultMsg').classList.add('hidden');
    document.getElementById('uploadModalTitle').textContent    = 'Upload Document';
    document.getElementById('uploadModalSubtitle').textContent = vaName || '';
    document.getElementById('uploadDocTypeRow').classList.remove('hidden');
    document.getElementById('uploadReplaceTypeRow').classList.add('hidden');
    document.getElementById('doUploadBtnIcon').className    = 'fas fa-upload text-m';
    document.getElementById('doUploadBtnLabel').textContent = 'Upload';
    refreshUploadTypeDropdown(vaId);
    showModal('uploadModal');
}
function openReplaceModal(docId, docType) {
    uploadVaId = filesModalVaId; uploadReplaceId = docId; clearUploadFile();
    document.getElementById('uploadResultMsg').classList.add('hidden');
    document.getElementById('uploadModalTitle').textContent    = 'Replace File';
    document.getElementById('uploadModalSubtitle').textContent = filesModalName || '';
    document.getElementById('uploadDocTypeRow').classList.add('hidden');
    document.getElementById('uploadReplaceTypeRow').classList.remove('hidden');
    document.getElementById('uploadReplaceTypeName').textContent = docType;
    document.getElementById('doUploadBtnIcon').className    = 'fas fa-sync-alt text-m';
    document.getElementById('doUploadBtnLabel').textContent = 'Replace';
    showModal('uploadModal');
}
function refreshUploadTypeDropdown(vaId) {
    const sel = document.getElementById('uploadDocType'), status = document.getElementById('uploadTypeStatus');
    sel.innerHTML = '<option>Loading...</option>'; sel.disabled = true;
    fetch('?get_doc_types_for_va=' + vaId).then(r => r.json()).then(types => {
        sel.disabled = false;
        const available = types.filter(t => !t.taken);
        if (!available.length) { sel.innerHTML = '<option disabled selected>All types already uploaded</option>'; status.innerHTML = `<span class="text-emerald-700"><i class="fas fa-check-circle mr-1"></i>All types uploaded. Use Replace to update.</span>`; status.classList.remove('hidden'); return; }
        sel.innerHTML = types.map(t => t.taken ? `<option value="${escHtml(t.type_name)}" disabled style="color:#9ca3af;">${escHtml(t.type_name)} (already uploaded)</option>` : `<option value="${escHtml(t.type_name)}">${escHtml(t.type_name)}</option>`).join('');
        sel.value = available[0].type_name; status.classList.add('hidden');
    });
}
function closeUploadModal() { hideModal('uploadModal'); uploadVaId = null; uploadReplaceId = 0; clearUploadFile(); document.getElementById('uploadTypeStatus').classList.add('hidden'); }
function handleUploadFileSelect(input) { if (input.files[0]) { uploadFile = input.files[0]; showUploadPreview(uploadFile); } }
function handleUploadDrop(e) { e.preventDefault(); const file = e.dataTransfer.files[0]; if (file) { uploadFile = file; showUploadPreview(file); } }
function showUploadPreview(file) {
    const isPdf = file.type === 'application/pdf', isImg = file.type.startsWith('image/');
    document.getElementById('uploadPreviewIcon').className = 'fas fa-' + (isPdf ? 'file-pdf text-red-500' : isImg ? 'file-image text-purple-500' : 'file text-gray-400') + ' text-lg flex-shrink-0';
    document.getElementById('uploadPreviewName').textContent = file.name;
    document.getElementById('uploadPreviewSize').textContent = fmtBytes(file.size);
    document.getElementById('uploadPreview').classList.remove('hidden');
}
function clearUploadFile() { uploadFile = null; document.getElementById('uploadPreview').classList.add('hidden'); document.getElementById('uploadFileInput').value = ''; }
function doUpload() {
    if (!uploadFile) { showUploadError('Please select a file first.'); return; }
    const allowed = ['application/pdf','image/jpeg','image/jpg','image/png'];
    if (!allowed.includes(uploadFile.type)) { showUploadError('Only PDF, JPG, PNG allowed.'); return; }
    if (uploadFile.size > 10*1024*1024) { showUploadError('Max file size is 10MB.'); return; }
    if (!uploadReplaceId) { const sel = document.getElementById('uploadDocType'); if (!sel.value || sel.options[sel.selectedIndex]?.disabled) { showUploadError('Please select an available document type.'); return; } }
    const prog = document.getElementById('uploadingProgress'), btn = document.getElementById('doUploadBtn');
    prog.classList.remove('hidden'); document.getElementById('uploadResultMsg').classList.add('hidden'); btn.disabled = true;
    const fd = new FormData();
    fd.append('action', 'upload_doc'); fd.append('va_id', uploadVaId); fd.append('replace_id', uploadReplaceId);
    fd.append('doc_type', uploadReplaceId ? document.getElementById('uploadReplaceTypeName').textContent : document.getElementById('uploadDocType').value);
    fd.append('doc_file', uploadFile);
    fetch(location.href, {method:'POST',body:fd}).then(r=>r.json()).then(data => {
        prog.classList.add('hidden'); btn.disabled = false;
        if (data.success) {
            const res = document.getElementById('uploadResultMsg');
            res.innerHTML = `<div class="p-3 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-xl text-m font-semibold flex items-center gap-2"><i class="fas fa-check-circle"></i>${escHtml(data.message)}</div>`;
            res.classList.remove('hidden'); clearUploadFile();
            const openVaId = uploadVaId;
            setTimeout(() => { closeUploadModal(); if (filesModalVaId && filesModalVaId == openVaId) loadFilesList(openVaId); else location.reload(); }, 1000);
        } else { showUploadError(data.message); }
    }).catch(() => { prog.classList.add('hidden'); btn.disabled = false; showUploadError('Upload failed.'); });
}
function showUploadError(msg) {
    const res = document.getElementById('uploadResultMsg');
    res.innerHTML = `<div class="p-3 bg-red-50 border border-red-200 text-red-700 rounded-xl text-m font-semibold flex items-center gap-2"><i class="fas fa-exclamation-circle"></i>${escHtml(msg)}</div>`;
    res.classList.remove('hidden');
}
function askDeleteDoc(docId, fileName) { pendingDelId = docId; document.getElementById('deleteDocName').textContent = fileName; showModal('deleteDocModal'); }
function closeDeleteDoc() { hideModal('deleteDocModal'); pendingDelId = null; }
function confirmDeleteDoc() {
    if (!pendingDelId) return;
    const btn = document.getElementById('confirmDelDocBtn');
    btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Deleting...';
    const fd = new FormData(); fd.append('action','delete_doc'); fd.append('doc_id', pendingDelId);
    fetch(location.href,{method:'POST',body:fd}).then(r=>r.json()).then(data => {
        btn.disabled = false; btn.innerHTML = '<i class="fas fa-trash-alt text-m"></i> Delete';
        closeDeleteDoc();
        if (data.success && filesModalVaId) { loadFilesList(filesModalVaId); setTimeout(()=>location.reload(), 1500); }
    });
}
function openDocTypesModal() { showModal('docTypesModal'); loadDocTypesList(); }
function closeDocTypesModal() { hideModal('docTypesModal'); }
function loadDocTypesList() {
    const list = document.getElementById('docTypesList');
    list.innerHTML = '<div class="text-center py-6 text-gray-400"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</div>';
    fetch('?get_doc_types=1').then(r=>r.json()).then(types => {
        if (!types.length) { list.innerHTML = '<p class="text-center text-m text-gray-400 py-6">No document types yet.</p>'; return; }
        list.innerHTML = types.map(t => {
            const hasFiles = t.usage_count > 0;
            return `<div class="flex items-center justify-between p-3 bg-gray-50 border-2 border-gray-200 rounded-xl hover:border-indigo-300 transition">
                <div class="flex items-center gap-2 min-w-0">
                    <span class="text-m font-semibold text-gray-800 truncate">${escHtml(t.type_name)}</span>
                    ${hasFiles ? `<span class="px-2 py-0.5 bg-amber-100 text-amber-700 border border-amber-300 rounded-full text-m font-bold flex-shrink-0">${t.usage_count} file${t.usage_count!==1?'s':''}</span>` : ''}
                </div>
                <button onclick="askDeleteDocType(${t.id},'${escHtml(t.type_name)}',${hasFiles})"
                        class="p-1.5 ${hasFiles ? 'text-gray-300 cursor-not-allowed' : 'text-red-400 hover:text-red-600 hover:bg-red-50'} rounded-lg transition flex-shrink-0">
                    <i class="fas fa-trash text-m"></i>
                </button>
            </div>`;
        }).join('');
    });
}
function askDeleteDocType(id, name, hasFiles) {
    if (hasFiles) {
        const res = document.getElementById('docTypesAddResult');
        res.innerHTML = `<div class="p-2.5 bg-amber-50 border border-amber-300 text-amber-800 rounded-lg text-m font-semibold flex items-center gap-2"><i class="fas fa-lock"></i>Cannot delete — files exist.</div>`;
        res.classList.remove('hidden'); setTimeout(() => res.classList.add('hidden'), 4000); return;
    }
    pendingDelTypeId = id;
    document.getElementById('deleteDocTypeName').textContent = name;
    showModal('deleteDocTypeModal');
}
function closeDeleteDocTypeModal() { hideModal('deleteDocTypeModal'); pendingDelTypeId = null; }
function confirmDeleteDocType() {
    if (!pendingDelTypeId) return;
    const btn = document.getElementById('confirmDelDocTypeBtn');
    btn.disabled = true; btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Deleting...';
    const fd = new FormData(); fd.append('action','delete_doc_type'); fd.append('type_id', pendingDelTypeId);
    fetch(location.href,{method:'POST',body:fd}).then(r=>r.json()).then(data => {
        btn.disabled = false; btn.innerHTML = '<i class="fas fa-trash-alt text-m"></i> Delete';
        closeDeleteDocTypeModal();
        if (data.success) loadDocTypesList();
        else { const res = document.getElementById('docTypesAddResult'); res.innerHTML = `<div class="p-2.5 bg-red-50 border border-red-200 text-red-700 rounded-lg text-m font-semibold">${escHtml(data.message)}</div>`; res.classList.remove('hidden'); setTimeout(()=>res.classList.add('hidden'),4000); }
    });
}
function addDocType() {
    const input = document.getElementById('newDocTypeName'), name = input.value.trim(), res = document.getElementById('docTypesAddResult');
    if (!name) { input.focus(); return; }
    const fd = new FormData(); fd.append('action','add_doc_type'); fd.append('type_name', name);
    fetch(location.href,{method:'POST',body:fd}).then(r=>r.json()).then(data => {
        if (data.success) { input.value = ''; res.innerHTML = `<div class="p-2.5 bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-lg text-m font-semibold flex items-center gap-2"><i class="fas fa-check-circle"></i>${escHtml(data.message)}</div>`; res.classList.remove('hidden'); loadDocTypesList(); setTimeout(()=>res.classList.add('hidden'),2500); }
        else { res.innerHTML = `<div class="p-2.5 bg-red-50 border border-red-200 text-red-700 rounded-lg text-m font-semibold">${escHtml(data.message)}</div>`; res.classList.remove('hidden'); }
    });
}

/* ══ SEARCH HANDLERS ══ */
let st, ts;
document.getElementById('searchInput')?.addEventListener('input', function () {
    clearTimeout(st); st = setTimeout(() => { const url = new URL(window.location); url.searchParams.set('search', this.value); url.searchParams.set('page','1'); url.searchParams.set('tab','documents'); window.location = url; }, 500);
});
document.getElementById('teamSearchInput')?.addEventListener('input', function () {
    clearTimeout(ts); ts = setTimeout(() => { const url = new URL(window.location); url.searchParams.set('team_search', this.value); url.searchParams.set('tab','teams'); window.location = url; }, 500);
});

function applyFilter(key, val) { const url = new URL(window.location); val ? url.searchParams.set(key, val) : url.searchParams.delete(key); url.searchParams.set('page','1'); url.searchParams.set('tab','documents'); window.location = url; }
function applyTeamFilter(key, val) { const url = new URL(window.location); val ? url.searchParams.set(key, val) : url.searchParams.delete(key); url.searchParams.set('tab','teams'); window.location = url; }

/* ══ KEYBOARD / BACKDROP ══ */
document.addEventListener('keydown', e => {
    if (document.getElementById('viewFileModal').style.display === 'flex') {
        if (e.key === 'ArrowLeft') { e.preventDefault(); navigateFile(-1); return; }
        if (e.key === 'ArrowRight') { e.preventDefault(); navigateFile(1); return; }
    }
    if (e.key === 'Escape') {
        closeUploadModal(); closeViewFile(); closeDeleteDoc(); closeDeleteDocTypeModal();
        document.getElementById('filesModal').classList.add('hidden');
        hideModal('docTypesModal');
        g('confirm-modal').style.display='none';
        g('med-viewer-modal')?.classList.add('hidden');
        document.body.style.overflow = 'auto';
    }
});
g('confirm-modal')?.addEventListener('click',function(e){if(e.target===this){this.style.display='none';document.body.style.overflow='auto';}});
g('med-viewer-modal')?.addEventListener('click',function(e){if(e.target===this){this.classList.add('hidden');document.body.style.overflow='auto';}});

/* ══ INIT ══ */
document.addEventListener('DOMContentLoaded',()=>{
    renderBtnGrid();refreshLoggedTable();refreshStats();updateTimer();ptoTypeChanged();
    if('<?php echo $view_mode;?>'==='history') loadHistory();
    if('<?php echo $view_mode;?>'==='pto'){ setPtoTab('calendar'); loadPtoCal(); }
});
</script>

<?php require_once $root_path . '/includes/footer.php'; ?>