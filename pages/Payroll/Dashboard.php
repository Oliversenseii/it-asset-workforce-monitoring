<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

$db = (new Database())->getConnection();
$current_user_id = $_SESSION['user_id'] ?? 0;
if (!$current_user_id) { header('Location: ../../login.php'); exit; }

$stmt = $db->prepare("SELECT * FROM users WHERE id = ? AND role = 'Payroll'");
$stmt->execute([$current_user_id]);
$current_user = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$current_user) { header('Location: ../../login.php'); exit; }

// ── TABLE SETUP ───────────────────────────────────────────────────────────────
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
try { $db->exec("ALTER TABLE attendance_records ADD COLUMN `meeting_start` datetime DEFAULT NULL AFTER `break2_end`"); } catch(Exception $e) {}
try { $db->exec("ALTER TABLE attendance_records ADD COLUMN `meeting_end` datetime DEFAULT NULL AFTER `meeting_start`"); } catch(Exception $e) {}
try { $db->exec("ALTER TABLE attendance_records ADD COLUMN `coaching_start` datetime DEFAULT NULL AFTER `meeting_end`"); } catch(Exception $e) {}
try { $db->exec("ALTER TABLE attendance_records ADD COLUMN `coaching_end` datetime DEFAULT NULL AFTER `coaching_start`"); } catch(Exception $e) {}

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
try { $db->exec("ALTER TABLE pto_requests ADD COLUMN `auto_approved` tinyint(1) NOT NULL DEFAULT 0 AFTER `med_cert_path`"); } catch(Exception $e) {}

$db->exec("CREATE TABLE IF NOT EXISTS `pto_balance` (
  `id` int(11) NOT NULL AUTO_INCREMENT, `user_id` int(11) NOT NULL, `year` int(4) NOT NULL,
  `total_days` int(11) NOT NULL DEFAULT 19, `used_days` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`), UNIQUE KEY `unique_user_year` (`user_id`,`year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ── CONSTANTS ─────────────────────────────────────────────────────────────────
date_default_timezone_set('Asia/Manila');
$today    = date('Y-m-d');
$now      = date('Y-m-d H:i:s');
$cur_year = date('Y');

define('BREAK_LIMIT',  15);
define('LUNCH_LIMIT',  60);
define('COFFEE_LIMIT', 15);
define('PTO_TOTAL',    19);
define('PTO_MAX_PER_DAY', 3);
define('MED_CERT_DIR', $root_path . '/uploads/med_certs/');
if (!is_dir(MED_CERT_DIR)) { mkdir(MED_CERT_DIR, 0755, true); }

// Ensure balance row
$db->prepare("INSERT IGNORE INTO pto_balance (user_id,year,total_days,used_days) VALUES (?,?,19,0)")->execute([$current_user_id,$cur_year]);

// ── HELPERS ───────────────────────────────────────────────────────────────────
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

function secsToHMS($s) {
    $s = max(0, (int)$s);
    $h = intdiv($s, 3600); $m = intdiv($s % 3600, 60); $sc = $s % 60;
    return sprintf('%02d:%02d:%02d', $h, $m, $sc);
}

function calcDurSecs($start, $end) {
    if (!$start || !$end) return 0;
    return max(0, strtotime($end) - strtotime($start));
}

// ══════════════════════════════════════════════════════════════════════════════
// POST HANDLERS
// ══════════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    $time_actions = ['clock_in','clock_out','break1_start','break1_end','lunch_start','lunch_end',
                     'break2_start','break2_end','meeting_start','meeting_end','coaching_start','coaching_end'];

    // ── ATTENDANCE ───────────────────────────────────────────────────────────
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
            case 'clock_in':      if ($record['clock_in']) $err='Already clocked in.'; break;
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

    // ── PTO SUBMIT ────────────────────────────────────────────────────────────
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
        $s = new DateTime($start_date); $e = new DateTime($end_date);
        while ($s <= $e) {
            if (!in_array($s->format('N'),[6,7])) {
                $ds = $s->format('Y-m-d');
                $cnt = $db->prepare("SELECT COUNT(*) FROM pto_requests WHERE status='Approved' AND start_date<=? AND end_date>=?");
                $cnt->execute([$ds,$ds]);
                if ((int)$cnt->fetchColumn() >= PTO_MAX_PER_DAY) { echo json_encode(['success'=>false,'message'=>"Max ".PTO_MAX_PER_DAY." people on leave on {$ds}."]); exit(); }
            }
            $s->modify('+1 day');
        }
        $ovlp = $db->prepare("SELECT id FROM pto_requests WHERE user_id=? AND status IN ('Pending','Approved') AND start_date<=? AND end_date>=?");
        $ovlp->execute([$current_user_id, $end_date, $start_date]);
        if ($ovlp->fetch()) { echo json_encode(['success'=>false,'message'=>'You already have an overlapping PTO request.']); exit(); }
        $db->prepare("INSERT INTO pto_requests (user_id,leave_type,start_date,end_date,days_count,reason,med_cert,med_cert_path,status) VALUES (?,?,?,?,?,?,?,?,'Pending')")
           ->execute([$current_user_id,$leave_type,$start_date,$end_date,$days,$reason,$med_cert,$med_cert_path]);
        echo json_encode(['success'=>true,'message'=>'PTO request submitted! IT Admin will review your request.','days'=>$days]); exit();
    }

    // ── PTO CANCEL ────────────────────────────────────────────────────────────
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
}

// ══════════════════════════════════════════════════════════════════════════════
// GET / AJAX HANDLERS
// ══════════════════════════════════════════════════════════════════════════════

if (isset($_GET['get_calendar'])) {
    header('Content-Type: application/json');
    $month = $_GET['month'] ?? date('Y-m');
    $start = $month.'-01'; $end = date('Y-m-t', strtotime($start));
    $s = $db->prepare("SELECT * FROM attendance_records WHERE user_id=? AND work_date BETWEEN ? AND ?");
    $s->execute([$current_user_id,$start,$end]);
    $rows = $s->fetchAll(PDO::FETCH_ASSOC); $idx = [];
    foreach ($rows as $r) $idx[$r['work_date']] = $r;
    echo json_encode($idx); exit();
}

if (isset($_GET['get_all_attendance'])) {
    header('Content-Type: application/json');
    $date = $_GET['date'] ?? $today;
    $s = $db->prepare("SELECT u.id, u.first_name, u.last_name, u.role, u.office,
        u.team_leader_id,
        tl.id AS tl_id, tl.first_name AS tl_first, tl.last_name AS tl_last,
        ar.id as record_id, ar.clock_in, ar.clock_out,
        ar.break1_start, ar.break1_end, ar.lunch_start, ar.lunch_end,
        ar.break2_start, ar.break2_end, ar.meeting_start, ar.meeting_end,
        ar.coaching_start, ar.coaching_end,
        ar.work_mode, ar.status, ar.total_hours, ar.work_date,
        pto.leave_type AS pto_leave_type, pto.status AS pto_status
        FROM users u
        LEFT JOIN users tl ON u.team_leader_id = tl.id
        LEFT JOIN attendance_records ar ON u.id=ar.user_id AND ar.work_date=?
        LEFT JOIN pto_requests pto ON u.id=pto.user_id AND pto.status='Approved'
            AND pto.start_date<=? AND pto.end_date>=?
        WHERE u.is_archived=0
        ORDER BY u.role, u.last_name, u.first_name");
    $s->execute([$date, $date, $date]);
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); exit();
}

if (isset($_GET['get_report'])) {
    header('Content-Type: application/json');
    $start = $_GET['start'] ?? date('Y-m-01');
    $end   = $_GET['end']   ?? date('Y-m-t');
    $team_leader_id = isset($_GET['tl_id']) && $_GET['tl_id'] ? (int)$_GET['tl_id'] : null;
    $role_filter    = $_GET['role'] ?? '';

    $q = "SELECT u.id AS user_id, u.first_name, u.last_name, u.role, u.office,
        tl.first_name AS tl_first, tl.last_name AS tl_last,
        ar.work_date, ar.clock_in, ar.clock_out,
        ar.break1_start, ar.break1_end, ar.lunch_start, ar.lunch_end,
        ar.break2_start, ar.break2_end, ar.meeting_start, ar.meeting_end,
        ar.coaching_start, ar.coaching_end,
        ar.work_mode, ar.status, ar.total_hours
        FROM users u
        LEFT JOIN users tl ON u.team_leader_id = tl.id
        LEFT JOIN attendance_records ar ON u.id=ar.user_id AND ar.work_date BETWEEN ? AND ?
        WHERE u.is_archived=0 AND u.role NOT IN ('IT Admin')";
    $params = [$start, $end];
    if ($team_leader_id) { $q .= " AND u.team_leader_id=?"; $params[] = $team_leader_id; }
    if ($role_filter)    { $q .= " AND u.role=?";           $params[] = $role_filter; }
    $q .= " ORDER BY u.role, u.last_name, u.first_name, ar.work_date";
    $s = $db->prepare($q); $s->execute($params);
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); exit();
}

if (isset($_GET['get_summary'])) {
    header('Content-Type: application/json');
    $date = $_GET['date'] ?? $today;
    $total = (int)$db->query("SELECT COUNT(*) FROM users WHERE is_archived=0 AND role NOT IN ('IT Admin')")->fetchColumn();
    $present = $db->prepare("SELECT COUNT(DISTINCT user_id) FROM attendance_records WHERE work_date=? AND clock_in IS NOT NULL");
    $present->execute([$date]); $present_count = (int)$present->fetchColumn();
    $on_break = $db->prepare("SELECT COUNT(*) FROM attendance_records WHERE work_date=? AND clock_in IS NOT NULL AND clock_out IS NULL AND (break1_start IS NOT NULL AND break1_end IS NULL OR lunch_start IS NOT NULL AND lunch_end IS NULL OR break2_start IS NOT NULL AND break2_end IS NULL)");
    $on_break->execute([$date]); $break_count = (int)$on_break->fetchColumn();
    $on_leave = $db->prepare("SELECT COUNT(*) FROM pto_requests WHERE status='Approved' AND start_date<=? AND end_date>=?");
    $on_leave->execute([$date,$date]); $leave_count = (int)$on_leave->fetchColumn();
    $wfh = $db->prepare("SELECT COUNT(*) FROM attendance_records WHERE work_date=? AND work_mode='WFH' AND clock_in IS NOT NULL");
    $wfh->execute([$date]); $wfh_count = (int)$wfh->fetchColumn();
    $late = $db->prepare("SELECT COUNT(*) FROM attendance_records WHERE work_date=? AND status='Late'");
    $late->execute([$date]); $late_count = (int)$late->fetchColumn();
    echo json_encode([
        'total'   => $total,
        'present' => $present_count,
        'absent'  => $total - $present_count - $leave_count,
        'on_break'=> $break_count,
        'on_leave'=> $leave_count,
        'wfh'     => $wfh_count,
        'late'    => $late_count,
        'date'    => $date,
    ]); exit();
}

if (isset($_GET['get_pto_calendar'])) {
    header('Content-Type: application/json');
    $month = $_GET['month'] ?? date('Y-m');
    $start = $month.'-01'; $end = date('Y-m-t', strtotime($start));
    $s = $db->prepare("SELECT pr.id,pr.user_id,pr.leave_type,pr.start_date,pr.end_date,pr.days_count,pr.status,u.first_name,u.last_name
        FROM pto_requests pr JOIN users u ON pr.user_id=u.id
        WHERE pr.status IN ('Approved','Pending') AND pr.start_date<=? AND pr.end_date>=?
        ORDER BY pr.start_date");
    $s->execute([$end,$start]);
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); exit();
}

if (isset($_GET['get_pto_balance'])) {
    header('Content-Type: application/json');
    $yr = $_GET['year'] ?? $cur_year;
    $db->prepare("INSERT IGNORE INTO pto_balance (user_id,year,total_days,used_days) VALUES (?,?,19,0)")->execute([$current_user_id,$yr]);
    $row = $db->prepare("SELECT * FROM pto_balance WHERE user_id=? AND year=?");
    $row->execute([$current_user_id,$yr]);
    echo json_encode($row->fetch(PDO::FETCH_ASSOC)); exit();
}

if (isset($_GET['get_pto_history'])) {
    header('Content-Type: application/json');
    $yr = $_GET['year'] ?? $cur_year;
    $s = $db->prepare("SELECT pr.*, u.first_name, u.last_name, u.role,
        ru.first_name AS rev_first, ru.last_name AS rev_last
        FROM pto_requests pr JOIN users u ON pr.user_id=u.id
        LEFT JOIN users ru ON pr.reviewed_by=ru.id
        WHERE pr.user_id=? AND YEAR(pr.start_date)=?
        ORDER BY pr.created_at DESC");
    $s->execute([$current_user_id,$yr]);
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); exit();
}

if (isset($_GET['get_team_leaders'])) {
    header('Content-Type: application/json');
    $s = $db->query("SELECT id, first_name, last_name FROM users WHERE role='Team Leader' AND is_archived=0 ORDER BY last_name, first_name");
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); exit();
}

if (isset($_GET['export_csv'])) {
    $start  = $_GET['start']  ?? date('Y-m-01');
    $end    = $_GET['end']    ?? date('Y-m-t');
    $tl_id  = isset($_GET['tl_id'])   && $_GET['tl_id']   ? (int)$_GET['tl_id']   : null;
    $role_f = isset($_GET['role'])    && $_GET['role']     ? $_GET['role']          : '';

    $q = "SELECT u.first_name, u.last_name, u.role, u.office,
        tl.first_name AS tl_first, tl.last_name AS tl_last,
        ar.work_date, ar.clock_in, ar.clock_out,
        ar.break1_start, ar.break1_end, ar.lunch_start, ar.lunch_end,
        ar.break2_start, ar.break2_end,
        ar.meeting_start, ar.meeting_end, ar.coaching_start, ar.coaching_end,
        ar.work_mode, ar.status, ar.total_hours
        FROM users u
        LEFT JOIN users tl ON u.team_leader_id = tl.id
        LEFT JOIN attendance_records ar ON u.id=ar.user_id AND ar.work_date BETWEEN ? AND ?
        WHERE u.is_archived=0 AND u.role NOT IN ('IT Admin')";
    $params = [$start, $end];
    if ($tl_id)  { $q .= " AND u.team_leader_id=?"; $params[] = $tl_id; }
    if ($role_f) { $q .= " AND u.role=?";            $params[] = $role_f; }
    $q .= " ORDER BY u.role, u.last_name, u.first_name, ar.work_date";
    $s = $db->prepare($q); $s->execute($params);
    $rows = $s->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="attendance_report_'.$start.'_to_'.$end.'.csv"');
    $out = fopen('php://output','w');
    fputcsv($out, ['Last Name','First Name','Role','Office','Team Leader',
        'Date','Clock In','Clock Out','Break Start','Break End',
        'Lunch Start','Lunch End','Coffee Start','Coffee End',
        'Meeting Start','Meeting End','Coaching Start','Coaching End',
        'Work Mode','Status','Total Hours']);
    foreach ($rows as $r) {
        $tl = trim(($r['tl_last']??'').' '.($r['tl_first']??'')) ?: '—';
        $total = $r['total_hours'] ? number_format($r['total_hours'],2) : '—';
        $fmt = fn($dt) => $dt ? date('H:i', strtotime($dt)) : '';
        fputcsv($out, [
            $r['last_name'], $r['first_name'], $r['role'], $r['office']??'', $tl,
            $r['work_date']??'', $fmt($r['clock_in']), $fmt($r['clock_out']),
            $fmt($r['break1_start']), $fmt($r['break1_end']),
            $fmt($r['lunch_start']), $fmt($r['lunch_end']),
            $fmt($r['break2_start']), $fmt($r['break2_end']),
            $fmt($r['meeting_start']), $fmt($r['meeting_end']),
            $fmt($r['coaching_start']), $fmt($r['coaching_end']),
            $r['work_mode']??'', $r['status']??'', $total,
        ]);
    }
    fclose($out); exit();
}

if (isset($_GET['export_pdf_data'])) {
    header('Content-Type: application/json');
    $start  = $_GET['start']  ?? date('Y-m-01');
    $end    = $_GET['end']    ?? date('Y-m-t');
    $tl_id  = isset($_GET['tl_id'])  && $_GET['tl_id']  ? (int)$_GET['tl_id']  : null;
    $role_f = isset($_GET['role'])   && $_GET['role']   ? $_GET['role']          : '';

    $q = "SELECT u.first_name, u.last_name, u.role, u.office,
        tl.first_name AS tl_first, tl.last_name AS tl_last,
        ar.work_date, ar.clock_in, ar.clock_out, ar.work_mode, ar.status, ar.total_hours,
        ar.break1_start, ar.break1_end, ar.lunch_start, ar.lunch_end,
        ar.break2_start, ar.break2_end, ar.meeting_start, ar.meeting_end,
        ar.coaching_start, ar.coaching_end
        FROM users u
        LEFT JOIN users tl ON u.team_leader_id = tl.id
        LEFT JOIN attendance_records ar ON u.id=ar.user_id AND ar.work_date BETWEEN ? AND ?
        WHERE u.is_archived=0 AND u.role NOT IN ('IT Admin')";
    $params = [$start,$end];
    if ($tl_id)  { $q .= " AND u.team_leader_id=?"; $params[] = $tl_id; }
    if ($role_f) { $q .= " AND u.role=?";            $params[] = $role_f; }
    $q .= " ORDER BY u.role, u.last_name, u.first_name, ar.work_date";
    $s = $db->prepare($q); $s->execute($params);
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); exit();
}

if (isset($_GET['view_med_cert'])) {
    $pto_id = (int)($_GET['view_med_cert'] ?? 0);
    $row = $db->prepare("SELECT * FROM pto_requests WHERE id=? AND user_id=?");
    $row->execute([$pto_id, $current_user_id]);
    $pto = $row->fetch(PDO::FETCH_ASSOC);
    if (!$pto || empty($pto['med_cert_path'])) { http_response_code(404); exit('Not found'); }
    $full = $root_path.'/'.$pto['med_cert_path'];
    if (!file_exists($full)) { http_response_code(404); exit('File missing'); }
    header('Content-Type: '.mime_content_type($full));
    header('Content-Disposition: inline; filename="'.basename($full).'"');
    readfile($full); exit();
}

// ══════════════════════════════════════════════════════════════════════════════
// PAGE DATA
// ══════════════════════════════════════════════════════════════════════════════
$today_stmt = $db->prepare("SELECT * FROM attendance_records WHERE user_id=? AND work_date=?");
$today_stmt->execute([$current_user_id, $today]);
$today_record = $today_stmt->fetch(PDO::FETCH_ASSOC);

$bal_stmt = $db->prepare("SELECT * FROM pto_balance WHERE user_id=? AND year=?");
$bal_stmt->execute([$current_user_id, $cur_year]);
$my_balance  = $bal_stmt->fetch(PDO::FETCH_ASSOC) ?: ['total_days'=>19,'used_days'=>0];
$my_remaining = $my_balance['total_days'] - $my_balance['used_days'];

$tl_list = $db->query("SELECT id, first_name, last_name FROM users WHERE role='Team Leader' AND is_archived=0 ORDER BY last_name, first_name")->fetchAll(PDO::FETCH_ASSOC);
$role_list = $db->query("SELECT DISTINCT role FROM users WHERE is_archived=0 AND role NOT IN ('IT Admin') ORDER BY role")->fetchAll(PDO::FETCH_COLUMN);

$user_name    = $current_user['first_name'].' '.$current_user['last_name'];
$first_letter = strtoupper(substr($current_user['first_name'], 0, 1));

$tr          = $today_record;
$clocked_out = $tr && $tr['clock_out'];
$working     = $tr && $tr['clock_in'] && !$clocked_out;
$SC = ['Present'=>'bg-emerald-100 text-emerald-800 border-emerald-300','Late'=>'bg-amber-100 text-amber-800 border-amber-300','Absent'=>'bg-red-100 text-red-800 border-red-300','Half Day'=>'bg-blue-100 text-blue-800 border-blue-300','Leave'=>'bg-rose-100 text-rose-800 border-rose-300'];
$cur_status  = $tr ? $tr['status'] : '—';
$sc_cls      = $SC[$cur_status] ?? 'bg-gray-100 text-gray-600 border-gray-300';

$allowed_tabs = ['mylog','attendance','pto'];
$main_tab = in_array($_GET['tab']??'mylog',$allowed_tabs) ? ($_GET['tab']??'mylog') : 'mylog';

require_once $root_path.'/includes/header.php';
require_once $root_path.'/includes/sidebar.php';
?>

<div class="lg:ml-72 min-h-screen bg-gray-50 p-4 sm:p-6 lg:p-8">

<!-- ════════════ PAGE HEADER ════════════ -->
<div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-8 pb-6 border-b-2 border-gray-200">
    <div>
        <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight flex items-center gap-3">
            <span class="w-12 h-12 rounded-2xl bg-gradient-to-br from-violet-600 to-purple-700 flex items-center justify-center flex-shrink-0 shadow-lg">
                <i class="fas fa-dollar-sign text-white text-xl"></i>
            </span>
            Payroll Dashboard
        </h1>
        <p id="live-date-sub" class="text-lg text-gray-600 mt-1 font-medium"><?php echo date('l, F j, Y');?> — Philippines Standard Time</p>
    </div>
    <div class="flex items-center gap-3 flex-wrap">
        <div id="timer-bar" class="flex items-center justify-between gap-3 border-2 border-gray-200 rounded-xl px-4 py-2 bg-white min-w-[200px]">
            <div>
                <div id="tb-label" class="text-base font-black uppercase tracking-widest text-gray-400">No Active Session</div>
                <div id="tb-hint"  class="text-base font-bold text-gray-400 mt-0.5"></div>
            </div>
            <span class="w-2.5 h-2.5 rounded-full bg-violet-500 animate-pulse flex-shrink-0"></span>
            <div id="tb-val" class="font-mono text-2xl font-black text-gray-800">—</div>
        </div>
        <div class="flex items-center gap-3 px-4 py-2.5 bg-white rounded-2xl border-2 border-gray-200 shadow-sm">
            <?php if (!empty($current_user['profile_image']) && file_exists($root_path.'/'.$current_user['profile_image'])): ?>
                <div class="w-10 h-10 rounded-full border-2 border-white shadow overflow-hidden flex-shrink-0">
                    <img src="<?php echo '../../'.$current_user['profile_image'];?>" alt="Profile" class="w-full h-full object-cover">
                </div>
            <?php else: ?>
                <div class="w-10 h-10 rounded-full bg-gradient-to-br from-violet-600 to-purple-700 flex items-center justify-center text-white font-bold text-xl flex-shrink-0"><?php echo $first_letter;?></div>
            <?php endif; ?>
            <div>
                <div class="flex items-center gap-2 flex-wrap">
                    <span class="font-bold text-gray-900 text-base"><?php echo htmlspecialchars($user_name);?></span>
                    <span class="px-2 py-0.5 bg-violet-50 text-violet-700 rounded-full text-base font-bold border border-violet-200 whitespace-nowrap">
                        <i class="fas fa-calculator mr-1 text-violet-500"></i>Payroll
                    </span>
                </div>
                <div class="text-base text-gray-400 font-semibold"><?php echo htmlspecialchars($current_user['email']);?></div>
            </div>
        </div>
    </div>
</div>

<!-- ════════════ MAIN TABS ════════════ -->
<div class="flex items-center border-b-2 border-gray-200 mb-6 overflow-x-auto gap-1">
    <?php
    $tabs = ['mylog'=>['🕐','My Log'],'attendance'=>['📋','Attendance'],'pto'=>['🏖️','My Leave']];
    foreach ($tabs as $tv => [$ico,$tl]):
        $isA = $main_tab === $tv;
    ?>
    <button onclick="setTab('<?php echo $tv;?>')" id="mtab-<?php echo $tv;?>"
        class="px-5 py-2.5 text-base font-black whitespace-nowrap flex-shrink-0 border-b-4 -mb-0.5 transition-all flex items-center gap-2
               <?php echo $isA?'text-violet-700 border-violet-600':'text-gray-500 hover:text-gray-700 border-transparent';?>">
        <?php echo $ico;?> <?php echo $tl;?>
    </button>
    <?php endforeach;?>
</div>


<!-- ════════════════════════════════════════════════════════════ -->
<!-- ATTENDANCE TAB                                              -->
<!-- ════════════════════════════════════════════════════════════ -->
<div id="tab-content-attendance" style="display:<?php echo $main_tab==='attendance'?'block':'none';?>;">

    <div class="flex flex-wrap items-center gap-3 mb-4 p-4 bg-white border-2 border-gray-200 rounded-2xl shadow-sm">
        <label class="text-base font-black text-gray-500 uppercase tracking-wider">Date:</label>
        <input type="date" id="att-date" value="<?php echo $today;?>" max="<?php echo $today;?>"
            class="px-4 py-2 bg-white border-2 border-gray-200 rounded-xl text-base font-bold focus:border-violet-400 outline-none"
            onchange="loadAttendance()">
        <button onclick="loadAttendance()" class="px-5 py-2 bg-violet-600 text-white rounded-xl text-base font-black hover:bg-violet-700 border-2 border-violet-700 transition-all flex items-center gap-2">
            <i class="fas fa-sync-alt"></i> Refresh
        </button>
        <div class="ml-auto flex items-center gap-2 flex-wrap">
            <button onclick="exportAttCSV()" class="px-4 py-2 bg-emerald-600 text-white rounded-xl text-base font-black hover:bg-emerald-700 border-2 border-emerald-700 flex items-center gap-2 transition-all">
                <i class="fas fa-file-csv"></i> CSV
            </button>
            <button onclick="exportAttPDF()" class="px-4 py-2 bg-red-600 text-white rounded-xl text-base font-black hover:bg-red-700 border-2 border-red-700 flex items-center gap-2 transition-all">
                <i class="fas fa-file-pdf"></i> PDF
            </button>
        </div>
    </div>

    <!-- Sub-tabs: Overview | Teams -->
    <div class="flex gap-1 border-b-2 border-gray-200 mb-5">
        <button id="atab-overview" onclick="setAttTab('overview')"
            class="px-5 py-2.5 text-base font-black whitespace-nowrap border-b-4 -mb-0.5 transition-all text-violet-700 border-violet-600">
            📊 Overview
        </button>
        <button id="atab-teams" onclick="setAttTab('teams')"
            class="px-5 py-2.5 text-base font-black whitespace-nowrap border-b-4 -mb-0.5 transition-all text-gray-500 border-transparent">
            👥 VA Teams
        </button>
    </div>

    <!-- ── OVERVIEW sub-tab ── -->
    <div id="attab-overview">
        <div class="flex flex-wrap items-center gap-3 mb-4">
            <select id="ov-status-filter" onchange="filterOverview()" class="px-4 py-2 bg-white border-2 border-gray-200 rounded-xl text-base font-bold focus:border-violet-400 outline-none">
                <option value="">All Status</option>
                <option>Present</option><option>Absent</option>
            </select>
            <div class="relative">
                <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input type="text" id="ov-search" placeholder="Search name..." oninput="filterOverview()"
                    class="pl-9 pr-4 py-2 bg-white border-2 border-gray-200 rounded-xl text-base focus:border-violet-400 outline-none w-52">
            </div>
            <div id="ov-summary" class="flex gap-2 ml-auto"></div>
        </div>
        <div id="ov-roles-wrap" class="space-y-6"></div>
    </div>

    <!-- ── TEAMS sub-tab (VA only) ── -->
    <div id="attab-teams" style="display:none;">
        <div class="flex flex-wrap items-center gap-3 mb-4">
            <select id="att-tl-filter" onchange="filterTeams()" class="px-4 py-2 bg-white border-2 border-gray-200 rounded-xl text-base font-bold focus:border-violet-400 outline-none">
                <option value="">All TL Teams</option>
                <?php foreach ($tl_list as $tl): ?>
                <option value="<?php echo $tl['id'];?>"><?php echo htmlspecialchars($tl['last_name'].', '.$tl['first_name']);?></option>
                <?php endforeach;?>
            </select>
            <div class="relative">
                <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
                <input type="text" id="teams-search" placeholder="Search VA name..." oninput="filterTeams()"
                    class="pl-9 pr-4 py-2 bg-white border-2 border-gray-200 rounded-xl text-base focus:border-violet-400 outline-none w-52">
            </div>
        </div>
        <div id="att-teams-wrap" class="space-y-5"></div>
    </div>

</div>


<!-- ════════════════════════════════════════════════════════════ -->
<!-- MY LOG TAB                                                  -->
<!-- ════════════════════════════════════════════════════════════ -->
<div id="tab-content-mylog" style="display:<?php echo $main_tab==='mylog'?'block':'none';?>;">

    <div class="flex gap-1 border-b-2 border-gray-100 mb-5 overflow-x-auto">
        <button onclick="setMyLogTab('today')" id="mltab-today"
            class="px-4 py-2 text-base font-black whitespace-nowrap border-b-4 -mb-0.5 text-violet-700 border-violet-600 transition-all">
            Today's Log
        </button>
        <button onclick="setMyLogTab('history')" id="mltab-history"
            class="px-4 py-2 text-base font-black whitespace-nowrap border-b-4 -mb-0.5 text-gray-500 border-transparent transition-all">
            My History
        </button>
    </div>

    <!-- Today's Log panel -->
    <div id="mylog-today">
    <div class="grid grid-cols-1 lg:grid-cols-[1fr_300px] border-2 border-gray-200 rounded-2xl overflow-hidden bg-white">
        <!-- LEFT -->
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
                    class="border-2 border-gray-200 rounded-xl px-3 py-2 text-base font-bold text-gray-700 bg-white cursor-pointer outline-none focus:border-violet-400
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
        <!-- RIGHT -->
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
                <div class="text-base font-black uppercase tracking-widest text-gray-400">Lunch</div>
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
    </div>

    <!-- My History panel -->
    <div id="mylog-history" style="display:none;">
    <div class="bg-white border-2 border-gray-200 rounded-2xl overflow-hidden">
        <div class="px-5 py-4 border-b-2 border-gray-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <h3 class="text-xl font-black text-gray-800 flex items-center gap-2"><i class="fas fa-history text-violet-600"></i> My Attendance History</h3>
            <input type="month" id="hist-month" value="<?php echo date('Y-m');?>" max="<?php echo date('Y-m');?>"
                class="px-3 py-2 border-2 border-gray-200 rounded-xl text-base font-bold focus:border-violet-400 outline-none" onchange="loadHistory()">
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
                    <tr><td colspan="8" class="text-center py-10 text-gray-400 bg-blue-50 border border-blue-100"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</td></tr>
                </tbody>
            </table>
        </div>
    </div>
    </div>
</div>


<!-- ════════════════════════════════════════════════════════════ -->
<!-- MY LEAVE / PTO TAB                                         -->
<!-- ════════════════════════════════════════════════════════════ -->
<div id="tab-content-pto" style="display:<?php echo $main_tab==='pto'?'block':'none';?>;">

    <div class="flex flex-wrap gap-2 mb-5">
        <button id="ptotab-calendar" onclick="setPtoTab('calendar')"
            class="px-4 py-2 rounded-xl border-2 text-base font-black transition-all border-violet-600 bg-violet-600 text-white">
            <i class="fas fa-calendar-alt mr-1"></i> Calendar
        </button>
        <button id="ptotab-request" onclick="setPtoTab('request')"
            class="px-4 py-2 rounded-xl border-2 text-base font-black transition-all border-gray-200 text-gray-600 hover:border-violet-400">
            <i class="fas fa-paper-plane mr-1"></i> File Leave
        </button>
        <button id="ptotab-myhistory" onclick="setPtoTab('myhistory')"
            class="px-4 py-2 rounded-xl border-2 text-base font-black transition-all border-gray-200 text-gray-600 hover:border-violet-400">
            <i class="fas fa-history mr-1"></i> My History
        </button>
    </div>

    <!-- PTO Calendar -->
    <div id="ptopanel-calendar">
        <div class="grid grid-cols-1 lg:grid-cols-[1fr_260px] gap-5">
            <div class="bg-white border-2 border-gray-200 rounded-2xl overflow-hidden">
                <div class="bg-[#1e3a5f] px-5 py-4 flex items-center justify-between">
                    <button onclick="ptoCalPrev()" class="w-9 h-9 rounded-xl bg-white/10 hover:bg-white/20 text-white flex items-center justify-center font-black text-xl">‹</button>
                    <div class="text-center">
                        <div id="pto-cal-title" class="text-xl font-black text-white"></div>
                        <div class="text-base text-blue-200 font-semibold">PTO Schedule — Max <?php echo PTO_MAX_PER_DAY;?>/day</div>
                    </div>
                    <button onclick="ptoCalNext()" class="w-9 h-9 rounded-xl bg-white/10 hover:bg-white/20 text-white flex items-center justify-center font-black text-xl">›</button>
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
                </div>
            </div>
            <div class="flex flex-col gap-4">
                <div class="bg-white border-2 border-gray-200 rounded-2xl p-5 text-center">
                    <div class="text-base font-black uppercase tracking-widest text-gray-400 mb-3">My PTO Balance <?php echo $cur_year;?></div>
                    <div class="relative w-36 h-36 mx-auto mb-3">
                        <svg class="w-36 h-36 -rotate-90" viewBox="0 0 120 120">
                            <circle cx="60" cy="60" r="50" fill="none" stroke="#e2e8f0" stroke-width="12"/>
                            <circle cx="60" cy="60" r="50" fill="none" stroke="#7c3aed" stroke-width="12"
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
                        <div class="bg-emerald-50 rounded-xl p-2"><div class="font-black text-emerald-700" id="pto-bal-remain"><?php echo $my_remaining;?></div><div class="text-gray-500 font-semibold">Remaining</div></div>
                        <div class="bg-red-50 rounded-xl p-2"><div class="font-black text-red-600" id="pto-bal-used"><?php echo $my_balance['used_days'];?></div><div class="text-gray-500 font-semibold">Used</div></div>
                    </div>
                </div>
                <div class="bg-violet-50 border-2 border-violet-200 rounded-2xl p-4 text-base font-semibold text-violet-800 space-y-1.5">
                    <div class="font-black text-violet-900 text-base">📌 Note</div>
                    <div>• Your leave requests go to IT Admin</div>
                    <div>• IT Admin will approve or decline</div>
                    <div>• Max <?php echo PTO_MAX_PER_DAY;?> people on leave per day</div>
                    <div>• Weekends are not counted</div>
                </div>
                <button onclick="setPtoTab('request')" class="w-full py-3 bg-violet-600 text-white rounded-2xl font-black text-base hover:bg-violet-700 transition-all flex items-center justify-center gap-2 border-2 border-violet-700">
                    <i class="fas fa-paper-plane"></i> File a Leave
                </button>
            </div>
        </div>
    </div>

    <!-- File Leave -->
    <div id="ptopanel-request" style="display:none;">
        <div class="grid grid-cols-1 lg:grid-cols-[1fr_260px] gap-5">
            <div class="bg-white border-2 border-gray-200 rounded-2xl p-6">
                <h3 class="text-xl font-black text-gray-800 mb-5 flex items-center gap-2">
                    <span class="w-8 h-8 rounded-lg bg-violet-100 flex items-center justify-center text-violet-700"><i class="fas fa-paper-plane"></i></span>
                    File a Leave Request
                    <span class="ml-2 px-3 py-1 bg-blue-100 text-blue-800 border border-blue-300 rounded-lg text-base font-black">IT Admin Reviews</span>
                </h3>
                <div class="space-y-4">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div><label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">Leave Type *</label>
                            <select id="pf-type" onchange="ptoTypeChanged()" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-bold focus:border-violet-500 outline-none">
                                <option>Vacation Leave</option><option>Birthday Leave</option><option>Sick Leave</option><option>Emergency Leave</option>
                            </select></div>
                        <div><label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">Start Date *</label>
                            <input type="date" id="pf-start" min="<?php echo $today;?>" onchange="ptoUpdatePreview()"
                                class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-bold focus:border-violet-500 outline-none"></div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div><label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">End Date *</label>
                            <input type="date" id="pf-end" min="<?php echo $today;?>" onchange="ptoUpdatePreview()"
                                class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base font-bold focus:border-violet-500 outline-none"></div>
                        <div id="pf-days-preview" class="flex flex-col justify-center px-4 py-3 bg-violet-50 border-2 border-violet-200 rounded-xl">
                            <div class="text-base font-black uppercase tracking-wide text-violet-600">Working Days</div>
                            <div id="pf-days-val" class="text-xl font-black text-violet-700">—</div>
                        </div>
                    </div>
                    <div><label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">Reason</label>
                        <textarea id="pf-reason" rows="3" placeholder="Brief reason for leave..."
                            class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base focus:border-violet-500 outline-none resize-none"></textarea></div>
                    <div id="med-cert-section" style="display:none;">
                        <div class="bg-amber-50 border-2 border-amber-200 rounded-2xl p-4">
                            <div class="flex items-center gap-2 mb-3"><i class="fas fa-file-medical text-amber-600 text-xl"></i><span class="text-base font-black text-amber-800 uppercase tracking-wide">Medical Certificate</span></div>
                            <div id="med-drop-zone" class="border-2 border-dashed border-amber-300 rounded-xl p-6 text-center cursor-pointer hover:border-amber-500 hover:bg-amber-100 transition-all"
                                onclick="document.getElementById('med-cert-file-input').click()"
                                ondragover="event.preventDefault();this.classList.add('border-amber-500','bg-amber-100')"
                                ondragleave="this.classList.remove('border-amber-500','bg-amber-100')"
                                ondrop="handleMedDrop(event)">
                                <i class="fas fa-cloud-upload-alt text-amber-400 text-3xl mb-2"></i>
                                <div class="text-base font-bold text-amber-700">Click or drag & drop</div>
                                <div class="text-base font-semibold text-amber-500 mt-1">PDF, JPG, PNG — max 5MB</div>
                            </div>
                            <input type="file" id="med-cert-file-input" accept=".pdf,.jpg,.jpeg,.png" class="hidden" onchange="handleMedFile(this.files[0])">
                            <div id="med-cert-preview" class="mt-3 hidden">
                                <div class="flex items-center gap-3 p-3 bg-white border-2 border-amber-200 rounded-xl">
                                    <i id="med-file-icon" class="fas fa-file-pdf text-red-500 text-xl"></i>
                                    <div class="flex-1 min-w-0"><div id="med-file-name" class="font-bold text-gray-800 text-base truncate"></div><div id="med-file-size" class="text-base text-gray-500"></div></div>
                                    <button onclick="clearMedCert()" class="w-8 h-8 flex items-center justify-center text-red-400 hover:text-red-600 rounded-lg"><i class="fas fa-times"></i></button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="flex items-center gap-3" id="medcert-checkbox-row">
                        <input type="checkbox" id="pf-medcert" class="w-5 h-5 rounded border-gray-300 text-violet-600 cursor-pointer">
                        <label for="pf-medcert" class="text-base font-bold text-gray-700 cursor-pointer">I will attach a Medical Certificate (for Sick Leave)</label>
                    </div>
                    <div id="pf-warn" class="hidden px-4 py-3 bg-red-50 border-2 border-red-200 rounded-xl text-base font-bold text-red-700"></div>
                    <button onclick="submitPtoRequest()" class="w-full py-3.5 bg-violet-600 hover:bg-violet-700 text-white font-black text-base rounded-xl border-2 border-violet-700 transition-all flex items-center justify-center gap-2">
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
                <div class="bg-violet-50 border-2 border-violet-200 rounded-2xl p-4 text-base font-semibold text-violet-800 space-y-1.5">
                    <div class="font-black text-violet-900 text-base">📌 Reminders</div>
                    <div>• Reviewed by IT Admin only</div>
                    <div>• Max <?php echo PTO_MAX_PER_DAY;?> people per day</div>
                    <div>• Can cancel Pending requests</div>
                    <div>• Weekends not counted</div>
                </div>
            </div>
        </div>
    </div>

    <!-- My History -->
    <div id="ptopanel-myhistory" style="display:none;">
        <div class="bg-white border-2 border-gray-200 rounded-2xl overflow-hidden">
            <div class="px-5 py-4 border-b-2 border-gray-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <h3 class="text-xl font-black text-gray-800 flex items-center gap-2"><i class="fas fa-calendar-check text-violet-600"></i> My PTO History</h3>
                <select id="pto-hist-year" class="px-3 py-2 bg-white border-2 border-gray-200 rounded-xl text-base font-bold focus:border-violet-400 outline-none" onchange="loadMyPtoHistory()">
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
</div>


<!-- ════════════ MODALS ════════════ -->

<!-- Confirm Modal -->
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

<!-- Med Cert Viewer Modal -->
<div id="med-viewer-modal" class="fixed inset-0 bg-black/80 flex items-center justify-center hidden z-[60] p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-3xl max-h-[90vh] shadow-2xl border-2 border-gray-200 flex flex-col overflow-hidden">
        <div class="px-6 py-4 border-b-2 border-gray-100 flex items-center justify-between flex-shrink-0">
            <h3 class="text-xl font-black text-gray-900 flex items-center gap-2"><i class="fas fa-file-medical text-amber-600"></i> Medical Certificate</h3>
            <button onclick="closeMedViewer()" class="w-9 h-9 flex items-center justify-center text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-xl"><i class="fas fa-times text-xl"></i></button>
        </div>
        <div id="med-viewer-content" class="flex-1 overflow-auto p-4 flex items-center justify-center bg-gray-100 min-h-[400px]">
            <div class="text-gray-400 font-semibold">Loading...</div>
        </div>
        <div class="px-6 py-4 border-t-2 border-gray-100 flex justify-end gap-3 flex-shrink-0">
            <a id="med-download-link" href="#" download class="px-5 py-2.5 bg-[#1e3a5f] text-white rounded-xl text-base font-black hover:bg-[#2a4a7f] flex items-center gap-2"><i class="fas fa-download"></i> Download</a>
            <button onclick="closeMedViewer()" class="px-5 py-2.5 border-2 border-gray-200 rounded-xl text-base font-bold text-gray-600 hover:bg-gray-50">Close</button>
        </div>
    </div>
</div>

<!-- PTO Day Popup -->
<div id="pto-day-popup" class="fixed z-50 hidden bg-white border-2 border-gray-200 rounded-2xl shadow-2xl p-4 min-w-[240px] max-w-xs" style="top:100px;left:100px;">
    <div class="flex items-center justify-between mb-3">
        <div id="pdp-date" class="font-black text-gray-800 text-base"></div>
        <button onclick="document.getElementById('pto-day-popup').classList.add('hidden')" class="text-gray-400 hover:text-gray-700 text-lg leading-none">×</button>
    </div>
    <div id="pdp-list" class="space-y-1.5 text-base"></div>
</div>

<!-- Toast -->
<div id="toast" class="fixed bottom-6 right-6 z-[9999] flex items-center gap-3 px-4 py-3 rounded-xl shadow-xl border-2 text-base font-bold max-w-xs opacity-0 translate-y-20"
    style="transition:all .35s cubic-bezier(.34,1.56,.64,1);">
    <i id="toast-i" class="fas fa-check-circle"></i><span id="toast-m">—</span>
</div>

<!-- PDF Print Template (hidden) -->
<div id="pdf-print-area" class="hidden"></div>

</div><!-- /main container -->

<script>
const TODAY    = '<?php echo $today;?>';
const CUR_UID  = <?php echo $current_user_id;?>;
const BLIMIT   = <?php echo BREAK_LIMIT;?>;
const LLIMIT   = <?php echo LUNCH_LIMIT;?>;
const CLIMIT   = <?php echo COFFEE_LIMIT;?>;
const PTO_MAX  = <?php echo PTO_MAX_PER_DAY;?>;

let rec             = <?php echo json_encode($today_record?:null);?>;
let timerIv         = null;
let statIv          = [];
let pendAct         = null;
let selectedMedFile = null;
let allAttData      = [];
let rptData         = [];

let ptoCalYear  = new Date().getFullYear();
let ptoCalMonth = new Date().getMonth();
let ptoCalData  = [];
let myPtoBalance = {total_days:<?php echo $my_balance['total_days'];?>, used_days:<?php echo $my_balance['used_days'];?>};

const g = id => document.getElementById(id);
const MONTHS_FULL  = ['January','February','March','April','May','June','July','August','September','October','November','December'];
const MONTHS_SHORT = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const DAYS_SHORT   = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];

function fmtT(s)    { if(!s)return'—'; return new Date(s.replace(' ','T')).toLocaleTimeString('en-PH',{hour:'2-digit',minute:'2-digit',hour12:true}); }
function fmtT24(s)  { if(!s)return''; return new Date(s.replace(' ','T')).toLocaleTimeString('en-PH',{hour:'2-digit',minute:'2-digit',hour12:false}); }
function getPHNow() { return new Date(new Date().toLocaleString('en-US',{timeZone:'Asia/Manila'})); }
function fmt12(d)   { return d.toLocaleTimeString('en-PH',{hour:'2-digit',minute:'2-digit',hour12:true}); }
function fmtFull(d) { return d.toLocaleDateString('en-PH',{weekday:'long',year:'numeric',month:'long',day:'numeric'}); }
function secsToHMS(s){ s=Math.max(0,s|0); const h=s/3600|0,m=(s%3600)/60|0,sc=s%60; return`${String(h).padStart(2,'0')}:${String(m).padStart(2,'0')}:${String(sc).padStart(2,'0')}`; }
function durSecs(s,e){ if(!s||!e)return 0; return Math.max(0,Math.round((new Date(e.replace(' ','T'))-new Date(s.replace(' ','T')))/1000)); }
function fmtDateShort(ds){ const d=new Date(ds+'T12:00:00'); return`${MONTHS_SHORT[d.getMonth()]} ${d.getDate()} (${DAYS_SHORT[d.getDay()]})`; }
function fmtDateNice(ds){ const d=new Date(ds+'T12:00:00'); return`${MONTHS_SHORT[d.getMonth()]} ${d.getDate()}, ${d.getFullYear()}`; }
function calcDurSecs(s,e){ if(!s||!e)return 0; return Math.max(0,Math.round((new Date(e.replace(' ','T'))-new Date(s.replace(' ','T')))/1000)); }

/* ── FIX 3: hmsStr — no ⚠, red cell background ── */
function hmsStr(s,e,limit){
    if(!s)return'<span class="text-gray-300">—</span>';
    if(!e)return'<span class="text-amber-500 font-mono font-black text-base">ongoing</span>';
    const secs=calcDurSecs(s,e), over=limit>0&&secs>limit*60;
    return over
        ?`<span style="display:inline-block;background:#fca5a5;color:#7f1d1d;font-weight:900;font-family:monospace;font-size:0.9rem;padding:3px 8px;border-radius:6px;">${secsToHMS(secs)}</span>`
        :`<span class="font-mono font-black text-base px-1 py-0.5 rounded bg-emerald-100 text-emerald-800">${secsToHMS(secs)}</span>`;
}

/* ── FIX 3: histDur — no ⚠, red cell background ── */
function histDur(s,e,lim){
    if(!s)return'<span class="text-gray-300 font-mono font-bold">—</span>';
    if(!e)return'<span class="text-amber-500 font-mono font-bold text-base">ongoing</span>';
    const secs=Math.max(0,Math.round((new Date(e.replace(' ','T'))-new Date(s.replace(' ','T')))/1000));
    const hms=secsToHMS(secs),over=lim>0&&(secs/60|0)>=lim;
    return over
        ?`<span style="display:inline-block;background:#fca5a5;color:#7f1d1d;font-weight:900;font-family:monospace;font-size:0.9rem;padding:3px 8px;border-radius:6px;">${hms}</span>`
        :`<span class="bg-emerald-100 text-emerald-800 font-black rounded px-1 py-0.5 font-mono text-base">${hms}</span>`;
}

/* ── FIX 3: ovBreakCell — no ⚠, red cell background ── */
function ovBreakCell(s,e,lim){
    if(!s) return '<span class="text-gray-300 font-mono text-base">—</span>';
    if(!e) return '<span class="text-amber-500 font-mono font-black text-base">ongoing</span>';
    const secs=Math.max(0,Math.round((new Date(e.replace(' ','T'))-new Date(s.replace(' ','T')))/1000));
    const hms=secsToHMS(secs);
    const over=lim>0&&(secs/60|0)>=lim;
    return over
        ?`<span style="display:inline-block;background:#fca5a5;color:#7f1d1d;font-weight:900;font-family:monospace;font-size:0.9rem;padding:3px 8px;border-radius:6px;width:100%;text-align:center;">${hms}</span>`
        :`<span class="bg-emerald-100 text-emerald-800 font-black rounded px-1.5 py-0.5 font-mono text-base">${hms}</span>`;
}

/* ══ LIVE CLOCK ══ */
setInterval(()=>{
    const _d=new Date(new Date().toLocaleString('en-US',{timeZone:'Asia/Manila'}));
    const _D=['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
    const _M=['January','February','March','April','May','June','July','August','September','October','November','December'];
    if(g('live-date-sub')) g('live-date-sub').textContent=_D[_d.getDay()]+', '+_M[_d.getMonth()]+' '+_d.getDate()+', '+_d.getFullYear()+' — Philippines Standard Time';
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

/* ══ MAIN TAB ══ */
function setTab(tab){
    ['mylog','attendance','pto'].forEach(t=>{
        const el=g(`tab-content-${t}`),btn=g(`mtab-${t}`);
        if(el) el.style.display=(t===tab?'block':'none');
        if(!btn)return;
        if(t===tab){btn.classList.remove('text-gray-500','border-transparent');btn.classList.add('text-violet-700','border-violet-600');}
        else{btn.classList.remove('text-violet-700','border-violet-600');btn.classList.add('text-gray-500','border-transparent');}
    });
    if(tab==='attendance') loadAttendance();
    if(tab==='pto'){ setPtoTab('calendar');loadPtoCal(); }
}

/* ══ ATTENDANCE SUB-TAB ══ */
function setAttTab(t){
    g('attab-overview').style.display = t==='overview'?'block':'none';
    g('attab-teams').style.display    = t==='teams'?'block':'none';
    const ob=g('atab-overview'), tb=g('atab-teams');
    if(t==='overview'){
        ob.classList.add('text-violet-700','border-violet-600');ob.classList.remove('text-gray-500','border-transparent');
        tb.classList.add('text-gray-500','border-transparent');tb.classList.remove('text-violet-700','border-violet-600');
    } else {
        tb.classList.add('text-violet-700','border-violet-600');tb.classList.remove('text-gray-500','border-transparent');
        ob.classList.add('text-gray-500','border-transparent');ob.classList.remove('text-violet-700','border-violet-600');
    }
}

/* ══ MY LOG SUB-TAB ══ */
function setMyLogTab(t){
    g('mylog-today').style.display=t==='today'?'block':'none';
    g('mylog-history').style.display=t==='history'?'block':'none';
    const today=g('mltab-today'),hist=g('mltab-history');
    if(t==='today'){today.classList.add('text-violet-700','border-violet-600');today.classList.remove('text-gray-500','border-transparent');hist.classList.add('text-gray-500','border-transparent');hist.classList.remove('text-violet-700','border-violet-600');}
    else{hist.classList.add('text-violet-700','border-violet-600');hist.classList.remove('text-gray-500','border-transparent');today.classList.add('text-gray-500','border-transparent');today.classList.remove('text-violet-700','border-violet-600');}
    if(t==='history') loadHistory();
}

/* ══ PTO SUB-TAB ══ */
function setPtoTab(tab){
    ['calendar','request','myhistory'].forEach(t=>{
        const panel=g(`ptopanel-${t}`),btn=g(`ptotab-${t}`);
        if(panel) panel.style.display=(t===tab?'block':'none');
        if(!btn)return;
        if(t===tab){btn.classList.remove('border-gray-200','text-gray-600');btn.classList.add('border-violet-600','bg-violet-600','text-white');}
        else{btn.classList.remove('border-violet-600','bg-violet-600','text-white');btn.classList.add('border-gray-200','text-gray-600');}
    });
    if(tab==='myhistory') loadMyPtoHistory();
}

/* ══════════════════════════════════
   LOAD ATTENDANCE
══════════════════════════════════ */
const ovTimers = {};

async function loadAttendance(){
    const date = g('att-date')?.value || TODAY;
    const ovWrap    = g('ov-roles-wrap');
    const teamsWrap = g('att-teams-wrap');
    if(ovWrap)    ovWrap.innerHTML  = `<div class="text-center py-12 text-gray-400"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</div>`;
    if(teamsWrap) teamsWrap.innerHTML=`<div class="text-center py-12 text-gray-400"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</div>`;
    try{
        const r = await fetch(`?get_all_attendance=1&date=${date}`);
        allAttData = await r.json();
        filterOverview();
        filterTeams();
    }catch(e){
        if(ovWrap) ovWrap.innerHTML=`<div class="text-center py-10 text-red-500">Failed to load.</div>`;
    }
}

/* ══ OVERVIEW (role-grouped) ══ */
const collapsedRoles = new Set(); // tracks which role sections are collapsed

function getEffectiveStatus(u){
    if(u.pto_leave_type && u.pto_status==='Approved') return {label: u.pto_leave_type, type:'leave'};
    if(u.clock_in) return {label:'Present', type:'present'};
    return {label:'Absent', type:'absent'};
}

function toggleRoleSection(roleName){
    const key = roleName;
    if(collapsedRoles.has(key)) collapsedRoles.delete(key);
    else collapsedRoles.add(key);
    const isNowCollapsed = collapsedRoles.has(key);
    // Toggle the overflow-x-auto table wrapper div
    const wrappers = document.querySelectorAll(`[data-role-wrap="${CSS.escape(key)}"]`);
    wrappers.forEach(w => w.style.display = isNowCollapsed ? 'none' : '');
    // Rotate chevron
    const chevron = document.getElementById(`role-chevron-${key}`);
    if(chevron) chevron.style.transform = isNowCollapsed ? 'rotate(-90deg)' : 'rotate(0deg)';
}

function filterOverview(){
    const sf = g('ov-status-filter')?.value||'';
    const sq = (g('ov-search')?.value||'').toLowerCase().trim();
    const fl = allAttData.filter(u=>{
        const s = u.status||(u.record_id?'Present':'Absent');
        if(sf && s!==sf) return false;
        if(sq && !`${u.first_name} ${u.last_name}`.toLowerCase().includes(sq)) return false;
        return true;
    });
    let present=0,absent=0,onLeave=0;
    fl.forEach(u=>{
        const eff=getEffectiveStatus(u);
        if(eff.type==='present') present++;
        else if(eff.type==='leave') onLeave++;
        else absent++;
    });
    const sum=g('ov-summary');
    if(sum) sum.innerHTML=
        `<span class="px-4 py-2 bg-emerald-100 text-emerald-800 border-2 border-emerald-300 rounded-xl text-base font-black">${present} Present</span>`+
        (onLeave?`<span class="px-4 py-2 bg-violet-100 text-violet-800 border-2 border-violet-300 rounded-xl text-base font-black">${onLeave} On Leave</span>`:'')+
        `<span class="px-4 py-2 bg-red-100 text-red-800 border-2 border-red-300 rounded-xl text-base font-black">${absent} Absent</span>`;
    renderOverview(fl);
}

function renderOverview(data){
    const wrap=g('ov-roles-wrap'); if(!wrap) return;
    Object.values(ovTimers).forEach(iv=>clearInterval(iv));

    if(!data.length){
        wrap.innerHTML=`<div class="text-center py-16 text-gray-400 bg-white border-2 border-gray-200 rounded-2xl text-base">No records found.</div>`;
        return;
    }

    const SC={Present:'bg-emerald-100 text-emerald-800 border-emerald-300',Absent:'bg-red-100 text-red-800 border-red-300'};

    const LEAVE_COLORS={
        'Vacation Leave':  {bg:'#ede9fe',color:'#5b21b6',border:'#c4b5fd'},
        'Birthday Leave':  {bg:'#fce7f3',color:'#9d174d',border:'#f9a8d4'},
        'Sick Leave':      {bg:'#fef3c7',color:'#92400e',border:'#fcd34d'},
        'Emergency Leave': {bg:'#fee2e2',color:'#991b1b',border:'#fca5a5'},
    };

    // Group by role
    const roles = {};
    data.forEach(u=>{
        const r = u.role||'Other';
        if(!roles[r]) roles[r]=[];
        roles[r].push(u);
    });

    let html='';
    Object.entries(roles).forEach(([roleName, members])=>{
        const present = members.filter(u=>getEffectiveStatus(u).type==='present').length;
        const onLeave = members.filter(u=>getEffectiveStatus(u).type==='leave').length;
        const absent  = members.length - present - onLeave;
        const isCollapsed = collapsedRoles.has(roleName);
        const safeRole = roleName.replace(/"/g,'&quot;');

        html+=`
        <div class="bg-white border-2 border-gray-200 rounded-2xl overflow-hidden shadow-sm">
            <div class="px-5 py-3 bg-gradient-to-r from-[#1e3a5f] to-[#2d5a8e] flex items-center justify-between cursor-pointer select-none"
                 onclick="toggleRoleSection('${safeRole}')">
                <div class="flex items-center gap-3">
                    <i id="role-chevron-${safeRole}" class="fas fa-chevron-down text-blue-300 text-base transition-transform" style="transition:transform .2s;transform:${isCollapsed?'rotate(-90deg)':'rotate(0deg)'}"></i>
                    <span class="font-black text-white text-xl">${roleName}</span>
                    <span class="text-blue-200 text-base font-semibold">${members.length} staff</span>
                </div>
                <div class="flex gap-2 flex-wrap">
                    <span class="px-3 py-1 bg-emerald-500/20 border border-emerald-300/50 text-emerald-100 rounded-lg text-base font-black">${present} Present</span>
                    ${onLeave?`<span class="px-3 py-1 bg-violet-500/20 border border-violet-300/50 text-violet-100 rounded-lg text-base font-black">${onLeave} On Leave</span>`:''}
                    <span class="px-3 py-1 bg-red-500/20 border border-red-300/50 text-red-100 rounded-lg text-base font-black">${absent} Absent</span>
                </div>
            </div>
            <div class="overflow-x-auto" data-role-wrap="${safeRole}" style="${isCollapsed?'display:none':''}">
                <table class="w-full border-collapse" style="min-width:1000px;">
                    <thead><tr>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center w-8">#</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-left" style="min-width:160px;">Name</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Mode</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Status</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Clock In</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Break</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Lunch</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Coffee</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Clock Out</th>
                        <th class="bg-[#0f172a] text-white font-black text-base uppercase px-3 py-2.5 border border-gray-800 text-center">⏱ Timer</th>
                    </tr></thead>
                    <tbody>`;

        members.forEach((u,i)=>{
            const eff       = getEffectiveStatus(u);
            const isAbsent  = eff.type==='absent';
            const isLeave   = eff.type==='leave';
            const isWorking = !!(u.clock_in&&!u.clock_out);
            const bg        = isAbsent ? '#fef2f2'
                            : isLeave  ? '#f5f3ff'
                            : i%2===0  ? '#eff6ff' : '#dbeafe';
            const initials  = (u.first_name||'?')[0].toUpperCase();

            // ── ABSENT ROW (merged) ──
            if(isAbsent){
                html+=`<tr style="background:${bg};">
                    <td class="border border-red-200 px-2 py-3 text-center text-base font-bold text-red-400">${i+1}</td>
                    <td class="border border-red-200 px-3 py-3">
                        <div class="flex items-center gap-2">
                            <div class="w-7 h-7 rounded-full bg-gradient-to-br from-red-400 to-red-600 text-white font-black flex items-center justify-center flex-shrink-0">${initials}</div>
                            <div class="font-black text-base text-red-800">${u.last_name}, ${u.first_name}</div>
                        </div>
                    </td>
                    <td colspan="7" class="border border-red-200 text-center py-3">
                        <span style="background:#fee2e2;color:#991b1b;border:2px solid #fca5a5;font-weight:900;font-size:1rem;letter-spacing:.12em;padding:4px 24px;border-radius:8px;text-transform:uppercase;">ABSENT</span>
                    </td>
                    <td style="background:#0f172a;" class="border border-gray-800 px-2 py-2 text-center">
                        <span style="color:#ef4444;font-family:monospace;font-weight:900;font-size:1.1rem;">—</span>
                    </td>
                </tr>`;
                return;
            }

            // ── ON LEAVE ROW (merged) ──
            if(isLeave){
                const lc=LEAVE_COLORS[eff.label]||{bg:'#f3f4f6',color:'#374151',border:'#d1d5db'};
                html+=`<tr style="background:${bg};">
                    <td class="border border-purple-200 px-2 py-3 text-center text-base font-bold text-purple-400">${i+1}</td>
                    <td class="border border-purple-200 px-3 py-3">
                        <div class="flex items-center gap-2">
                            <div class="w-7 h-7 rounded-full bg-gradient-to-br from-violet-400 to-purple-600 text-white font-black flex items-center justify-center flex-shrink-0">${initials}</div>
                            <div class="font-black text-base text-purple-900">${u.last_name}, ${u.first_name}</div>
                        </div>
                    </td>
                    <td colspan="7" class="border border-purple-200 text-center py-3">
                        <span style="background:${lc.bg};color:${lc.color};border:2px solid ${lc.border};font-weight:900;font-size:0.95rem;letter-spacing:.06em;padding:4px 20px;border-radius:8px;">🏖️ ${eff.label.toUpperCase()}</span>
                    </td>
                    <td style="background:#0f172a;" class="border border-gray-800 px-2 py-2 text-center">
                        <span style="color:#a78bfa;font-family:monospace;font-weight:900;font-size:1.1rem;">—</span>
                    </td>
                </tr>`;
                return;
            }

            // ── PRESENT ROW (original style: Status column, hover:bg-blue-200) ──
            const brkCell=ovBreakCell(u.break1_start,u.break1_end,BLIMIT);
            const lunCell=ovBreakCell(u.lunch_start,u.lunch_end,LLIMIT);
            const cofCell=ovBreakCell(u.break2_start,u.break2_end,CLIMIT);
            const sCls=SC['Present'];

            let timerCell='<span style="color:#6b7280;">—</span>';
            if(isWorking){
                timerCell=`<span id="ovt-${u.id}" style="font-family:monospace;font-weight:900;font-size:1.2rem;color:#60a5fa;letter-spacing:.04em;">00:00:00</span>`;
            } else if(u.clock_in&&u.clock_out){
                timerCell=`<span style="font-family:monospace;font-weight:900;font-size:1.2rem;color:#10b981;">${secsToHMS(calcDurSecs(u.clock_in,u.clock_out))}</span>`;
            }
            let ab=null;
            if(u.break1_start&&!u.break1_end)  ab={start:u.break1_start,name:'1st Break',limit:BLIMIT};
            else if(u.lunch_start&&!u.lunch_end) ab={start:u.lunch_start,name:'Lunch',limit:LLIMIT};
            else if(u.break2_start&&!u.break2_end) ab={start:u.break2_start,name:'Coffee',limit:CLIMIT};
            else if(u.coaching_start&&!u.coaching_end) ab={start:u.coaching_start,name:'Coaching',limit:9999};
            else if(u.meeting_start&&!u.meeting_end) ab={start:u.meeting_start,name:'Meeting',limit:9999};
            if(ab&&isWorking) timerCell=`<div style="display:flex;flex-direction:column;align-items:center;gap:2px;"><div style="font-weight:900;color:#fbbf24;text-transform:uppercase;font-size:.75em;letter-spacing:.06em;">${ab.name}</div><div id="ovt-${u.id}" style="font-family:monospace;font-weight:900;font-size:1.2rem;color:#fbbf24;letter-spacing:.04em;">00:00:00</div></div>`;

            html+=`<tr style="background:${bg};" class="hover:bg-blue-200 transition-colors cursor-default">
                <td class="border border-blue-200 px-2 py-2 text-center text-base font-bold text-gray-400">${i+1}</td>
                <td class="border border-blue-200 px-3 py-2">
                    <div class="flex items-center gap-2">
                        <div class="w-7 h-7 rounded-full bg-gradient-to-br from-violet-500 to-purple-600 text-white font-black flex items-center justify-center flex-shrink-0">${initials}</div>
                        <div class="font-black text-base text-gray-900">${u.last_name}, ${u.first_name}</div>
                        ${isWorking?'<span style="width:8px;height:8px;border-radius:50%;background:#10b981;display:inline-block;flex-shrink:0;" title="Working"></span>':''}
                    </div>
                </td>
                <td class="border border-blue-200 px-2 py-2 text-center text-base font-semibold">${u.work_mode||'—'}</td>
                <td class="border border-blue-200 px-2 py-2 text-center"><span class="inline-block px-2 py-0.5 rounded border text-base font-black ${sCls}">Present</span></td>
                <td class="border border-blue-200 px-2 py-2 text-center font-mono text-base font-bold">${fmtT(u.clock_in)}</td>
                <td class="border border-blue-200 px-2 py-2 text-center">${brkCell}</td>
                <td class="border border-blue-200 px-2 py-2 text-center">${lunCell}</td>
                <td class="border border-blue-200 px-2 py-2 text-center">${cofCell}</td>
                <td class="border border-blue-200 px-2 py-2 text-center font-mono text-base font-bold">${fmtT(u.clock_out)}</td>
                <td style="background:#0f172a;" class="border border-gray-800 px-2 py-2 text-center">${timerCell}</td>
            </tr>`;
        });
        html+=`</tbody></table></div></div>`;
    });
    wrap.innerHTML = html;

    /* Start live timers */
    data.forEach(u=>{
        if(!u.clock_in||u.clock_out) return;
        const el=g(`ovt-${u.id}`); if(!el) return;
        let ab=null;
        if(u.break1_start&&!u.break1_end) ab={start:u.break1_start,limit:BLIMIT};
        else if(u.lunch_start&&!u.lunch_end) ab={start:u.lunch_start,limit:LLIMIT};
        else if(u.break2_start&&!u.break2_end) ab={start:u.break2_start,limit:CLIMIT};
        else if(u.coaching_start&&!u.coaching_end) ab={start:u.coaching_start,limit:9999};
        else if(u.meeting_start&&!u.meeting_end) ab={start:u.meeting_start,limit:9999};
        const refMs = ab ? new Date(ab.start.replace(' ','T')).getTime()
                        : new Date(u.clock_in.replace(' ','T')).getTime();
        const tick=()=>{
            const secs=Math.max(0,Math.floor((Date.now()-refMs)/1000));
            el.textContent=secsToHMS(secs);
            if(ab&&ab.limit<9999&&(secs/60|0)>=ab.limit) el.style.color='#f87171';
        };
        tick(); ovTimers[u.id]=setInterval(tick,1000);
    });
}

/* ══ FIX 4: TEAMS sub-tab — Virtual Assistants ONLY ══ */
function filterTeams(){
    const tlf = g('att-tl-filter')?.value||'';
    const sq  = (g('teams-search')?.value||'').toLowerCase().trim();
    const fl  = allAttData.filter(u=>{
        if(u.role !== 'Virtual Assistant') return false;
        if(tlf && String(u.team_leader_id)!==String(tlf)) return false;
        if(sq && !`${u.first_name} ${u.last_name}`.toLowerCase().includes(sq)) return false;
        return true;
    });
    renderTeamsAttTable(fl);
}

function renderTeamsAttTable(data){
    const wrap=g('att-teams-wrap'); if(!wrap) return;
    if(!data.length){
        wrap.innerHTML=`<div class="text-center py-16 text-gray-400 bg-white border-2 border-gray-200 rounded-2xl text-base">No Virtual Assistant records found.</div>`;
        return;
    }
    const SC={Present:'bg-emerald-100 text-emerald-800 border-emerald-300',Absent:'bg-red-100 text-red-800 border-red-300'};

    const teams={};
    data.forEach(u=>{
        const k=u.team_leader_id?`${u.tl_last||''}_${u.tl_first||''}_${u.team_leader_id}`:'__no_tl__';
        const name=(u.tl_last&&u.tl_first)?`TL: ${u.tl_last}, ${u.tl_first}`:'No TL Assigned';
        if(!teams[k]) teams[k]={name,members:[]};
        teams[k].members.push(u);
    });

    let html='';
    Object.values(teams).forEach(team=>{
        const present=team.members.filter(u=>(u.status||(u.record_id?'Present':'Absent'))==='Present').length;
        const absent=team.members.length-present;
        html+=`
        <div class="bg-white border-2 border-gray-200 rounded-2xl overflow-hidden shadow-sm">
            <div class="px-5 py-3 bg-gradient-to-r from-violet-600 to-purple-700 flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <span class="font-black text-white text-xl">${team.name}</span>
                    <span class="text-violet-200 text-base font-semibold">${team.members.length} VAs</span>
                </div>
                <div class="flex gap-2">
                    <span class="px-3 py-1 bg-emerald-500/20 border border-emerald-300/50 text-emerald-100 rounded-lg text-base font-black">${present} Present</span>
                    <span class="px-3 py-1 bg-red-500/20 border border-red-300/50 text-red-100 rounded-lg text-base font-black">${absent} Absent</span>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full border-collapse" style="min-width:850px;">
                    <thead><tr>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center w-8">#</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-left" style="min-width:160px;">Name</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Mode</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Clock In</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Clock Out</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">1st Break</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Lunch</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Coffee</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Meeting</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Coaching</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase px-3 py-2.5 border border-blue-900 text-center">Total Hrs</th>
                    </tr></thead>
                    <tbody>`;
        team.members.forEach((u,i)=>{
            const bg=i%2===0?'#eff6ff':'#dbeafe';
            let totalCell='<span class="text-gray-300 font-mono text-base">—</span>';
            if(u.clock_in&&u.clock_out) totalCell=`<span class="font-mono text-base font-black">${secsToHMS(calcDurSecs(u.clock_in,u.clock_out))}</span>`;
            else if(u.total_hours) totalCell=`<span class="font-mono text-base font-black">${parseFloat(u.total_hours).toFixed(2)}h</span>`;
            html+=`<tr style="background:${bg};" class="hover:bg-blue-200 transition-colors">
                <td class="border border-blue-200 px-2 py-2 text-center text-base font-bold text-gray-400">${i+1}</td>
                <td class="border border-blue-200 px-3 py-2">
                    <div class="font-black text-base text-gray-900">${u.last_name}, ${u.first_name}</div>
                </td>
                <td class="border border-blue-200 px-2 py-2 text-center text-base font-semibold">${u.work_mode||'—'}</td>
                <td class="border border-blue-200 px-2 py-2 text-center font-mono text-base font-bold">${fmtT(u.clock_in)}</td>
                <td class="border border-blue-200 px-2 py-2 text-center font-mono text-base font-bold">${fmtT(u.clock_out)}</td>
                <td class="border border-blue-200 px-2 py-2 text-center">${hmsStr(u.break1_start,u.break1_end,BLIMIT)}</td>
                <td class="border border-blue-200 px-2 py-2 text-center">${hmsStr(u.lunch_start,u.lunch_end,LLIMIT)}</td>
                <td class="border border-blue-200 px-2 py-2 text-center">${hmsStr(u.break2_start,u.break2_end,CLIMIT)}</td>
                <td class="border border-blue-200 px-2 py-2 text-center">${hmsStr(u.meeting_start,u.meeting_end,0)}</td>
                <td class="border border-blue-200 px-2 py-2 text-center">${hmsStr(u.coaching_start,u.coaching_end,0)}</td>
                <td class="border border-blue-200 px-2 py-2 text-center">${totalCell}</td>
            </tr>`;
        });
        html+=`</tbody></table></div></div>`;
    });
    wrap.innerHTML=html;
}

/* ══ EXPORT ══ */
function exportAttCSV(){
    const date = g('att-date')?.value || TODAY;
    const tlf = g('att-tl-filter')?.value||'';
    let url = `?export_csv=1&start=${date}&end=${date}`;
    if(tlf) url+=`&tl_id=${tlf}`;
    window.location.href=url;
    toast('CSV download started!','ok');
}

async function exportAttPDF(){
    const date = g('att-date')?.value || TODAY;
    const tlf = g('att-tl-filter')?.value||'';
    let url=`?export_pdf_data=1&start=${date}&end=${date}`;
    if(tlf) url+=`&tl_id=${tlf}`;
    try{
        const r=await fetch(url);
        const data=await r.json();
        generatePDF(data,date,date);
    }catch(e){toast('Failed to generate PDF.','err');}
}

/* ══ FIX 1 & 2: PDF — single date title, no Date column ══ */
function generatePDF(data, start, end){
    const hasRec = data.filter(r=>r.work_date);
    const SC={Present:'#d1fae5',Late:'#fef3c7',Absent:'#fee2e2','Half Day':'#dbeafe',Leave:'#ffe4e6'};
    const SCt={Present:'#065f46',Late:'#78350f',Absent:'#991b1b','Half Day':'#1e3a8a',Leave:'#9d174d'};

    const rows = hasRec.map((r,i)=>{
        const s=r.status||'Absent';
        const tl=(r.tl_last&&r.tl_first)?`${r.tl_last}, ${r.tl_first}`:'—';
        const bg=i%2===0?'#eff6ff':'#dbeafe';
        const totalSecs=r.clock_in&&r.clock_out?calcDurSecs(r.clock_in,r.clock_out):0;
        /* FIX 2: no Date column + FIX 3: red cell for over-limit, no ⚠ */
        const sdur=(s,e,l)=>{
            if(!s||!e)return'—';
            const sec=calcDurSecs(s,e);
            const over=l>0&&sec>l*60;
            return over
                ?`<span style="background:#fca5a5;color:#7f1d1d;padding:1px 5px;border-radius:3px;font-family:monospace;">${secsToHMS(sec)}</span>`
                :secsToHMS(sec);
        };
        return `<tr style="background:${bg};">
            <td style="border:1px solid #93c5fd;padding:4px 6px;font-size:11px;font-weight:700;">${r.last_name}, ${r.first_name}</td>
            <td style="border:1px solid #93c5fd;padding:4px 6px;font-size:11px;text-align:center;">${r.role||'—'}</td>
            <td style="border:1px solid #93c5fd;padding:4px 6px;font-size:10px;text-align:center;">${tl}</td>
            <td style="border:1px solid #93c5fd;padding:4px 6px;text-align:center;"><span style="background:${SC[s]||'#f3f4f6'};color:${SCt[s]||'#374151'};padding:1px 6px;border-radius:4px;font-size:10px;font-weight:900;">${s}</span></td>
            <td style="border:1px solid #93c5fd;padding:4px 6px;font-size:10px;text-align:center;font-family:monospace;">${fmtT24(r.clock_in)||'—'}</td>
            <td style="border:1px solid #93c5fd;padding:4px 6px;font-size:10px;text-align:center;font-family:monospace;">${fmtT24(r.clock_out)||'—'}</td>
            <td style="border:1px solid #93c5fd;padding:4px 6px;font-size:10px;text-align:center;font-family:monospace;font-weight:900;">${totalSecs?secsToHMS(totalSecs):'—'}</td>
            <td style="border:1px solid #93c5fd;padding:4px 6px;font-size:10px;text-align:center;">${sdur(r.break1_start,r.break1_end,BLIMIT)}</td>
            <td style="border:1px solid #93c5fd;padding:4px 6px;font-size:10px;text-align:center;">${sdur(r.lunch_start,r.lunch_end,LLIMIT)}</td>
            <td style="border:1px solid #93c5fd;padding:4px 6px;font-size:10px;text-align:center;">${sdur(r.break2_start,r.break2_end,CLIMIT)}</td>
            <td style="border:1px solid #93c5fd;padding:4px 6px;font-size:10px;text-align:center;">${sdur(r.meeting_start,r.meeting_end,0)}</td>
            <td style="border:1px solid #93c5fd;padding:4px 6px;font-size:10px;text-align:center;">${r.work_mode||'—'}</td>
        </tr>`;
    }).join('');

    const present=hasRec.filter(r=>r.status==='Present'||r.status==='Late').length;
    const absent=hasRec.filter(r=>r.status==='Absent').length;
    const late=hasRec.filter(r=>r.status==='Late').length;

    /* FIX 1: single date if start===end */
    const dateLabel = start===end ? fmtDateNice(start) : `${fmtDateNice(start)} — ${fmtDateNice(end)}`;

    const html=`<!DOCTYPE html><html><head><meta charset="utf-8"><title>Attendance Report — ${dateLabel}</title>
    <style>
        *{margin:0;padding:0;box-sizing:border-box;}
        body{font-family:Arial,sans-serif;font-size:12px;color:#1f2937;padding:20px;}
        .header{background:linear-gradient(135deg,#5b21b6,#7c3aed);color:white;padding:20px 24px;border-radius:10px;margin-bottom:16px;}
        .header h1{font-size:20px;font-weight:900;letter-spacing:-.5px;}
        .header p{font-size:12px;opacity:.8;margin-top:4px;}
        .stats{display:flex;gap:12px;margin-bottom:16px;flex-wrap:wrap;}
        .stat{flex:1;min-width:100px;border-radius:8px;padding:10px 14px;}
        .stat .num{font-size:22px;font-weight:900;}
        .stat .lbl{font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;opacity:.7;}
        table{width:100%;border-collapse:collapse;}
        thead tr{background:#1e3a5f;}
        thead th{color:white;font-size:10px;font-weight:900;text-transform:uppercase;padding:6px 8px;border:1px solid #1e3a5f;letter-spacing:.04em;}
        @media print{body{padding:10px;}@page{size:A4 landscape;margin:10mm;}}
    </style></head><body>
    <div class="header">
        <h1>📋 Attendance Report</h1>
        <p>${dateLabel} &nbsp;|&nbsp; Generated ${getPHNow().toLocaleString('en-PH')} &nbsp;|&nbsp; By Payroll</p>
    </div>
    <div class="stats">
        <div class="stat" style="background:#d1fae5;color:#065f46;"><div class="num">${hasRec.length}</div><div class="lbl">Total Records</div></div>
        <div class="stat" style="background:#d1fae5;color:#065f46;"><div class="num">${present}</div><div class="lbl">Present Days</div></div>
        <div class="stat" style="background:#fee2e2;color:#991b1b;"><div class="num">${absent}</div><div class="lbl">Absent Days</div></div>
        <div class="stat" style="background:#fef3c7;color:#78350f;"><div class="num">${late}</div><div class="lbl">Late Days</div></div>
    </div>
    <table>
        <!-- FIX 2: No Date column -->
        <thead><tr>
            <th style="min-width:120px;text-align:left;">Name</th>
            <th>Role</th><th>Team Leader</th><th>Status</th>
            <th>Clock In</th><th>Clock Out</th><th>Total Hrs</th>
            <th>Break</th><th>Lunch</th><th>Coffee</th><th>Meeting</th><th>Mode</th>
        </tr></thead>
        <tbody>${rows||'<tr><td colspan="12" style="text-align:center;padding:20px;color:#9ca3af;">No records found.</td></tr>'}</tbody>
    </table>
    <script>window.onload=function(){window.print();}<\/script>
    </body></html>`;

    const win=window.open('','_blank');
    win.document.write(html);
    win.document.close();
    toast('PDF print dialog opened!','ok');
}

/* ══════════════════════════════════
   PTO CALENDAR
══════════════════════════════════ */
async function loadPtoCal(){
    const m=String(ptoCalMonth+1).padStart(2,'0');
    try{const r=await fetch(`?get_pto_calendar=1&month=${ptoCalYear}-${m}`);ptoCalData=await r.json();renderPtoCal();}
    catch(e){console.error(e);}
}
function renderPtoCal(){
    const m=String(ptoCalMonth+1).padStart(2,'0');
    g('pto-cal-title').textContent=`${MONTHS_FULL[ptoCalMonth]} ${ptoCalYear}`;
    const firstDay=new Date(`${ptoCalYear}-${m}-01`).getDay();
    const dim=new Date(ptoCalYear,ptoCalMonth+1,0).getDate();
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
    for(let d=1;d<=dim;d++){
        const ds=`${ptoCalYear}-${m}-${String(d).padStart(2,'0')}`;
        const dow=new Date(ds+'T12:00:00').getDay();
        const isWe=dow===0||dow===6,isToday=ds===TODAY,isPast=ds<TODAY;
        const entries=dayMap[ds]||[];
        const approved=entries.filter(x=>x.status==='Approved');
        const isFull=approved.length>=PTO_MAX;
        let bg=isWe?'bg-gray-100':'bg-white';if(isToday)bg='bg-violet-50';
        const border=isToday?'border-2 border-violet-400':'border border-gray-100';
        html+=`<div class="${bg} ${border} min-h-[80px] p-1.5 cursor-pointer hover:bg-blue-50 transition-colors" onclick="showDayPopup('${ds}',event)">`;
        html+=`<div class="flex items-center justify-between mb-1"><span class="text-base font-black ${isToday?'text-violet-700':isWe?'text-gray-400':'text-gray-700'} ${isPast&&!isToday?'opacity-60':''}">${d}</span>${isFull&&!isWe?'<span class="text-base bg-red-100 text-red-700 font-black rounded px-1">Full</span>':''}</div>`;
        if(!isWe){
            const tc={'Vacation Leave':'bg-blue-200 text-blue-800','Birthday Leave':'bg-pink-200 text-pink-800','Sick Leave':'bg-amber-200 text-amber-800','Emergency Leave':'bg-red-200 text-red-800'};
            entries.slice(0,3).forEach(req=>{
                const isMe=parseInt(req.user_id)===CUR_UID;
                const sb=req.status==='Approved'?'border-emerald-400':'border-amber-400';
                html+=`<div class="${tc[req.leave_type]||'bg-gray-200 text-gray-800'} border ${sb} ${isMe?'ring-2 ring-violet-500':''} rounded text-base font-bold px-1 py-0.5 mb-0.5 truncate">${req.first_name}${isMe?' (You)':''}</div>`;
            });
            if(entries.length>3) html+=`<div class="text-base text-gray-400 font-bold">+${entries.length-3} more</div>`;
        }
        html+='</div>';
    }
    const trailing=(firstDay+dim)%7===0?0:7-((firstDay+dim)%7);
    for(let i=0;i<trailing;i++) html+=`<div class="border border-gray-100 bg-gray-50 min-h-[80px]"></div>`;
    g('pto-cal-grid').innerHTML=html;
}
function ptoCalPrev(){if(ptoCalMonth===0){ptoCalMonth=11;ptoCalYear--;}else ptoCalMonth--;loadPtoCal();}
function ptoCalNext(){if(ptoCalMonth===11){ptoCalMonth=0;ptoCalYear++;}else ptoCalMonth++;loadPtoCal();}
function showDayPopup(ds,e){
    const entries=ptoCalData.filter(r=>{const s=new Date(r.start_date+'T12:00:00'),ed=new Date(r.end_date+'T12:00:00'),d=new Date(ds+'T12:00:00');return d>=s&&d<=ed;});
    const popup=g('pto-day-popup');
    g('pdp-date').textContent=fmtDateNice(ds);
    if(!entries.length){g('pdp-list').innerHTML='<div class="text-gray-400 italic text-base">No leave on this day.</div>';}
    else{
        const tc={'Vacation Leave':'bg-blue-100 text-blue-800','Birthday Leave':'bg-pink-100 text-pink-800','Sick Leave':'bg-amber-100 text-amber-800','Emergency Leave':'bg-red-100 text-red-800'};
        const SC={Approved:'bg-emerald-100 text-emerald-800',Pending:'bg-amber-100 text-amber-800',Declined:'bg-red-100 text-red-800',Cancelled:'bg-gray-100 text-gray-600'};
        g('pdp-list').innerHTML=entries.map(r=>`<div class="flex items-center gap-2 py-1 border-b border-gray-100 last:border-0">
            <div class="w-7 h-7 rounded-full bg-gradient-to-br from-violet-500 to-purple-600 text-white text-base font-black flex items-center justify-center flex-shrink-0">${(r.first_name||'?')[0].toUpperCase()}</div>
            <div class="flex-1 min-w-0"><div class="font-black text-gray-800 text-base truncate">${r.first_name} ${r.last_name}</div>
            <div class="flex gap-1 mt-0.5 flex-wrap"><span class="text-base font-bold px-1.5 py-0.5 rounded ${tc[r.leave_type]||'bg-gray-100'}">${r.leave_type}</span><span class="text-base font-bold px-1.5 py-0.5 rounded ${SC[r.status]||'bg-gray-100'}">${r.status}</span></div></div>
        </div>`).join('');
    }
    const rect=e.currentTarget.getBoundingClientRect();
    let left=rect.right+window.scrollX+4,top=rect.top+window.scrollY;
    if(left+260>window.innerWidth) left=rect.left+window.scrollX-264;
    popup.style.left=left+'px';popup.style.top=top+'px';popup.classList.remove('hidden');
}
document.addEventListener('click',function(e){
    const popup=g('pto-day-popup');
    if(popup&&!popup.contains(e.target)&&!e.target.closest('[onclick^="showDayPopup"]')) popup.classList.add('hidden');
});

/* ══ PTO FORM ══ */
function ptoTypeChanged(){
    const type=g('pf-type')?.value;
    const ms=g('med-cert-section'),mc=g('medcert-checkbox-row');
    if(type==='Sick Leave'){if(ms)ms.style.display='block';if(mc)mc.style.display='none';}
    else{if(ms)ms.style.display='none';if(mc)mc.style.display='flex';}
}
function handleMedFile(file){
    if(!file)return;
    if(!['application/pdf','image/jpeg','image/png'].includes(file.type)){toast('Only PDF, JPG, PNG allowed.','err');return;}
    if(file.size>5*1024*1024){toast('File must be under 5MB.','err');return;}
    selectedMedFile=file;
    const ext=file.name.split('.').pop().toLowerCase();
    const iconMap={pdf:'fa-file-pdf text-red-500',jpg:'fa-file-image text-blue-500',jpeg:'fa-file-image text-blue-500',png:'fa-file-image text-blue-500'};
    g('med-file-icon').className=`fas ${iconMap[ext]||'fa-file text-gray-500'} text-xl`;
    g('med-file-name').textContent=file.name;g('med-file-size').textContent=(file.size/1024).toFixed(1)+' KB';
    g('med-cert-preview').classList.remove('hidden');g('med-drop-zone').classList.add('hidden');
}
function handleMedDrop(e){e.preventDefault();e.currentTarget.classList.remove('border-amber-500','bg-amber-100');const f=e.dataTransfer.files[0];if(f)handleMedFile(f);}
function clearMedCert(){selectedMedFile=null;g('med-cert-file-input').value='';g('med-cert-preview').classList.add('hidden');g('med-drop-zone').classList.remove('hidden');}
function viewMedCertFromHistory(id){openMedViewer(`?view_med_cert=${id}`,id);}
function openMedViewer(url,ptoId){
    const modal=g('med-viewer-modal'),content=g('med-viewer-content'),dl=g('med-download-link');
    content.innerHTML='<div class="text-gray-400 font-semibold flex items-center gap-2"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
    modal.classList.remove('hidden');document.body.style.overflow='hidden';
    dl.href=url;dl.download=`med_cert_${ptoId}`;
    fetch(url,{method:'HEAD'}).then(r=>{
        const ct=r.headers.get('content-type')||'';
        if(ct.includes('pdf')) content.innerHTML=`<iframe src="${url}" class="w-full min-h-[500px] rounded-xl border-0" style="height:60vh;"></iframe>`;
        else if(ct.includes('image')) content.innerHTML=`<img src="${url}" class="max-w-full max-h-[65vh] rounded-xl shadow-lg object-contain" alt="Medical Certificate">`;
        else content.innerHTML=`<div class="text-red-500 font-bold">Cannot preview this file type.</div>`;
    }).catch(()=>{content.innerHTML=`<iframe src="${url}" class="w-full min-h-[500px] rounded-xl border-0" style="height:60vh;"></iframe>`;});
}
function closeMedViewer(){g('med-viewer-modal')?.classList.add('hidden');document.body.style.overflow='auto';}

function countWorkingDaysJS(sd,ed){let count=0,d=new Date(sd+'T12:00:00');const e=new Date(ed+'T12:00:00');while(d<=e){if(![0,6].includes(d.getDay()))count++;d.setDate(d.getDate()+1);}return Math.max(1,count);}
function ptoUpdatePreview(){
    const s=g('pf-start')?.value,e=g('pf-end')?.value;
    if(!s){g('pf-days-val').textContent='—';return;}
    const end=e||s;if(end<s){g('pf-days-val').textContent='⚠';return;}
    g('pf-days-val').textContent=countWorkingDaysJS(s,end)+' day(s)';
    if(g('pf-end'))g('pf-end').min=s;
}

async function submitPtoRequest(){
    const warn=g('pf-warn'),type=g('pf-type')?.value,start=g('pf-start')?.value,end=g('pf-end')?.value||start,reason=g('pf-reason')?.value,medcert=g('pf-medcert')?.checked;
    warn.classList.add('hidden');
    if(!start){warn.textContent='Please select a start date.';warn.classList.remove('hidden');return;}
    if(end<start){warn.textContent='End date must be on or after start date.';warn.classList.remove('hidden');return;}
    const days=countWorkingDaysJS(start,end);
    const rem=myPtoBalance.total_days-myPtoBalance.used_days;
    if(days>rem){warn.textContent=`Not enough PTO balance. You have ${rem} day(s) left.`;warn.classList.remove('hidden');return;}
    const fd=new FormData();
    fd.append('action','pto_submit');fd.append('leave_type',type);fd.append('start_date',start);fd.append('end_date',end);fd.append('reason',reason);
    if(medcert)fd.append('med_cert','1');
    if(type==='Sick Leave'&&selectedMedFile)fd.append('med_cert_file',selectedMedFile);
    try{
        const r=await fetch(location.href,{method:'POST',body:fd});const d=await r.json();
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
        const canCancel=r.status==='Pending';
        const hasCert=r.med_cert&&r.med_cert_path;
        rows+=`<tr style="background:${bg};">
            <td class="border border-blue-200 px-3 py-2 text-center"><span class="inline-block px-2 py-0.5 rounded text-base font-black ${tc[r.leave_type]||'bg-gray-100 text-gray-700'}">${r.leave_type}</span></td>
            <td class="border border-blue-200 px-3 py-2 text-center font-black text-base">${r.days_count}</td>
            <td class="border border-blue-200 px-3 py-2 text-center font-mono text-base font-bold">${fmtDateNice(r.start_date)}</td>
            <td class="border border-blue-200 px-3 py-2 text-center font-mono text-base font-bold">${fmtDateNice(r.end_date)}</td>
            <td class="border border-blue-200 px-3 py-2 text-base text-gray-600 max-w-[140px] truncate">${r.reason||'<span class="italic text-gray-400">—</span>'}</td>
            <td class="border border-blue-200 px-3 py-2 text-center">${hasCert?`<button onclick="viewMedCertFromHistory(${r.id})" class="px-2 py-1 bg-amber-500 text-white text-base font-black rounded border border-amber-600 hover:bg-amber-600 flex items-center gap-1 mx-auto"><i class="fas fa-eye"></i></button>`:r.med_cert?'<span class="text-emerald-600 font-black text-base">✓</span>':'<span class="text-gray-400 text-base">—</span>'}</td>
            <td class="border border-blue-200 px-3 py-2 text-center">
                <span class="inline-block px-2 py-0.5 rounded border text-base font-black ${SC[r.status]||'bg-gray-100'}">${r.status}</span>
                ${r.admin_note?`<div class="text-base text-gray-500 mt-0.5 italic">${r.admin_note}</div>`:''}
                ${r.rev_first?`<div class="text-base text-blue-500 mt-0.5">by ${r.rev_first}</div>`:''}
            </td>
            <td class="border border-blue-200 px-3 py-2 text-center">${canCancel?`<button onclick="cancelPto(${r.id})" class="px-2 py-1 bg-red-500 text-white text-base font-black rounded border border-red-600 hover:bg-red-600">Cancel</button>`:'<span class="text-gray-300 text-base">—</span>'}</td>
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
    [{label:'1st Break Start',icon:'fa-coffee',act:'break1_start',base:'bg-green-500 border-green-700 border-4 text-white',doneFn:r=>!!r?.break1_start,lockedFn:r=>!r?.clock_in||!!r?.clock_out||!!r?.break1_start},
     {label:'1st Break End',icon:'fa-play',act:'break1_end',base:'bg-orange-500 border-orange-700 border-4 text-white',doneFn:r=>!!r?.break1_end,lockedFn:r=>!r?.break1_start||!!r?.break1_end}],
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
    const grid=g('btn-grid');if(!grid)return;let html='';
    BTN_ROWS.forEach(row=>{
        row.forEach(btn=>{
            const done=btn.doneFn(rec),locked=btn.lockedFn(rec);
            let cls=`flex items-center justify-center gap-2 px-3 py-3.5 rounded-xl text-base font-black transition-all `;
            if(done) cls+='bg-gray-200 border-4 border-gray-300 text-gray-400 cursor-default';
            else if(locked) cls+=btn.base+' opacity-30 cursor-not-allowed';
            else cls+=btn.base+' hover:opacity-90 cursor-pointer active:scale-95';
            const onclick=(!done&&!locked)?`onclick="doAction('${btn.act}')"` :'';
            html+=`<button ${onclick} class="${cls}" ${done||locked?'disabled':''}><i class="fas ${btn.icon}"></i>${btn.label}${done?' ✓':''}</button>`;
        });
    });
    grid.innerHTML=html;
}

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
        if(!en.s)return;const bg=rowIdx%2===0?'#eff6ff':'#dbeafe';rowIdx++;
        html+=`<tr style="background:${bg};"><td class="px-3 py-2 border border-blue-100 font-black text-base ${en.color}">${en.label}</td><td class="px-3 py-2 border border-blue-100 text-center font-mono text-base font-bold">${fT(en.s)}</td><td class="px-3 py-2 border border-blue-100 text-center font-mono text-base font-bold">${fT(en.e)||'—'}</td><td class="px-3 py-2 border border-blue-100 text-center text-base">${durStr(en.s,en.e)}</td></tr>`;
    });
    tb.innerHTML=html||`<tr><td colspan="4" class="px-3 py-4 text-center text-gray-400 italic text-base border border-blue-100 bg-blue-50">No entries yet.</td></tr>`;
}

function refreshStats(){
    const r=rec;
    statIv.forEach(iv=>clearInterval(iv));statIv=[];
    function staticSec(s,e){if(!s||!e)return null;return Math.max(0,Math.round((new Date(e.replace(' ','T'))-new Date(s.replace(' ','T')))/1000));}
    function setRowS(wid,vid,secs,over){const sv=g(vid),wr=g(wid);if(sv)sv.textContent=secs!==null?secsToHMS(secs):'—';if(wr){wr.classList.toggle('border-red-300',!!over);wr.classList.toggle('border-gray-200',!over);}if(sv){sv.classList.toggle('text-red-600',!!over);sv.classList.toggle('text-gray-900',!over);}}
    function setRowL(wid,vid,startStr,limit){const sv=g(vid),wr=g(wid);if(!sv)return;
        const tick=()=>{const secs=Math.max(0,Math.round((Date.now()-new Date(startStr.replace(' ','T')).getTime())/1000));const over=limit>0&&secs>=limit*60;sv.textContent=secsToHMS(secs);if(wr){wr.classList.toggle('border-red-300',over);wr.classList.toggle('border-gray-200',!over);}sv.classList.toggle('text-red-600',over);sv.classList.toggle('text-gray-900',!over);};
        tick();statIv.push(setInterval(tick,1000));}
    if(!r?.clock_in)setRowS('sr-working','sv-working',null,false);
    else if(r?.clock_out)setRowS('sr-working','sv-working',staticSec(r.clock_in,r.clock_out),false);
    else{const t=()=>{const sv=g('sv-working');if(sv)sv.textContent=secsToHMS(Math.max(0,Math.round((Date.now()-new Date(r.clock_in.replace(' ','T')).getTime())/1000)));};t();statIv.push(setInterval(t,1000));}
    if(!r?.break1_start)setRowS('sr-break','sv-break',null,false);else if(r?.break1_end){const s=staticSec(r.break1_start,r.break1_end);setRowS('sr-break','sv-break',s,s>BLIMIT*60);}else setRowL('sr-break','sv-break',r.break1_start,BLIMIT);
    if(!r?.lunch_start)setRowS('sr-lunch','sv-lunch',null,false);else if(r?.lunch_end){const s=staticSec(r.lunch_start,r.lunch_end);setRowS('sr-lunch','sv-lunch',s,s>LLIMIT*60);}else setRowL('sr-lunch','sv-lunch',r.lunch_start,LLIMIT);
    if(!r?.break2_start)setRowS('sr-coffee','sv-coffee',null,false);else if(r?.break2_end){const s=staticSec(r.break2_start,r.break2_end);setRowS('sr-coffee','sv-coffee',s,s>CLIMIT*60);}else setRowL('sr-coffee','sv-coffee',r.break2_start,CLIMIT);
    if(!r?.meeting_start)setRowS('sr-meeting','sv-meeting',null,false);else if(r?.meeting_end)setRowS('sr-meeting','sv-meeting',staticSec(r.meeting_start,r.meeting_end),false);else setRowL('sr-meeting','sv-meeting',r.meeting_start,0);
    if(!r?.coaching_start)setRowS('sr-coaching','sv-coaching',null,false);else if(r?.coaching_end)setRowS('sr-coaching','sv-coaching',staticSec(r.coaching_start,r.coaching_end),false);else setRowL('sr-coaching','sv-coaching',r.coaching_start,0);
}

/* ══ FIX 3: TIMER BAR — bigger numbers ══ */
function updateTimer(){
    if(timerIv){clearInterval(timerIv);timerIv=null;}
    const bar=g('timer-bar'),lbl=g('tb-label'),val=g('tb-val'),hint=g('tb-hint');if(!bar)return;
    function getAct(){
        if(rec?.break1_start&&!rec?.break1_end)   return{s:rec.break1_start,limit:BLIMIT,name:'First Break'};
        if(rec?.lunch_start  &&!rec?.lunch_end)   return{s:rec.lunch_start, limit:LLIMIT,name:'Lunch'};
        if(rec?.break2_start &&!rec?.break2_end)  return{s:rec.break2_start,limit:CLIMIT,name:'Coffee Break'};
        if(rec?.coaching_start&&!rec?.coaching_end)return{s:rec.coaching_start,limit:9999,name:'Coaching'};
        if(rec?.meeting_start &&!rec?.meeting_end) return{s:rec.meeting_start,limit:9999,name:'Meeting'};
        return null;
    }
    const ab=getAct();
    if(!ab){
        bar.className='flex items-center justify-between gap-3 border-2 border-gray-200 rounded-xl px-4 py-2 bg-white min-w-[200px]';
        lbl.textContent='No Active Session';lbl.className='text-base font-black uppercase tracking-widest text-gray-400';
        val.textContent='—';val.className='font-mono text-2xl font-black text-gray-800';
        if(hint)hint.textContent='';return;
    }
    const tick=()=>{
        const ab2=getAct();if(!ab2)return;
        const secs=Math.max(0,Math.floor((Date.now()-new Date(ab2.s.replace(' ','T')).getTime())/1000));
        const m=secs/60|0,s=secs%60,over=ab2.limit<9999&&m>=ab2.limit;
        val.textContent=`${String(m).padStart(2,'0')}:${String(s).padStart(2,'0')}`;
        lbl.textContent=ab2.name;
        if(hint)hint.textContent=ab2.limit<9999?(over?`Over ${ab2.limit}m limit`:`limit ${ab2.limit}m`):'';
        bar.className=`flex items-center justify-between gap-3 border-2 rounded-xl px-4 py-2 min-w-[200px] ${over?'border-red-300 bg-red-50':'border-violet-300 bg-violet-50'}`;
        lbl.className=`text-base font-black uppercase tracking-widest ${over?'text-red-600':'text-violet-600'}`;
        val.className=`font-mono text-2xl font-black ${over?'text-red-700':'text-violet-800'}`;
    };
    tick();timerIv=setInterval(tick,1000);
}

const AMETA={
    clock_in:      {label:'Log In',           ib:'#d1fae5',ic:'#065f46',bg:'#059669',bo:'#047857'},
    clock_out:     {label:'Log Out',           ib:'#fee2e2',ic:'#b91c1c',bg:'#dc2626',bo:'#b91c1c'},
    break1_start:  {label:'1st Break Start',  ib:'#fef3c7',ic:'#b45309',bg:'#f59e0b',bo:'#d97706'},
    break1_end:    {label:'1st Break End',    ib:'#fef3c7',ic:'#b45309',bg:'#f59e0b',bo:'#d97706'},
    lunch_start:   {label:'Lunch Start',       ib:'#dbeafe',ic:'#1d4ed8',bg:'#3b82f6',bo:'#2563eb'},
    lunch_end:     {label:'Lunch End',         ib:'#dbeafe',ic:'#1d4ed8',bg:'#3b82f6',bo:'#2563eb'},
    break2_start:  {label:'Coffee Break Start',ib:'#ede9fe',ic:'#6d28d9',bg:'#8b5cf6',bo:'#7c3aed'},
    break2_end:    {label:'Coffee Break End',  ib:'#ede9fe',ic:'#6d28d9',bg:'#8b5cf6',bo:'#7c3aed'},
    meeting_start: {label:'Meeting Start',     ib:'#ccfbf1',ic:'#0f766e',bg:'#14b8a6',bo:'#0d9488'},
    meeting_end:   {label:'Meeting End',       ib:'#ccfbf1',ic:'#0f766e',bg:'#14b8a6',bo:'#0d9488'},
    coaching_start:{label:'Coaching Start',    ib:'#ffedd5',ic:'#c2410c',bg:'#f97316',bo:'#ea580c'},
    coaching_end:  {label:'Coaching End',      ib:'#ffedd5',ic:'#c2410c',bg:'#f97316',bo:'#ea580c'},
};
function doAction(action){
    const m=AMETA[action];if(!m)return;
    const now=getPHNow();
    const ic=g('ci-icon');
    ic.style.cssText=`background:${m.ib};color:${m.ic};width:56px;height:56px;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 12px;font-size:22px;`;
    ic.innerHTML='<i class="fas fa-clock"></i>';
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
        if(d.success){toast(d.message,'ok');rec=d.record;reRenderMyLog(d.record);}
        else toast(d.message||'Error','err');
    }catch(e){toast('Network error','err');}
}

function reRenderMyLog(r){
    const working=!!(r?.clock_in&&!r?.clock_out),clockedOut=!!r?.clock_out;
    const SC={'Present':'bg-emerald-100 text-emerald-800 border-emerald-300','Late':'bg-amber-100 text-amber-800 border-amber-300','Absent':'bg-red-100 text-red-800 border-red-300','Half Day':'bg-blue-100 text-blue-800 border-blue-300','Leave':'bg-rose-100 text-rose-800 border-rose-300'};
    const sCls=SC[r?.status]||'bg-gray-100 text-gray-600 border-gray-300';
    g('my-status-cell').innerHTML=r?.status?`<span class="inline-block px-3 py-1 rounded-lg border-2 text-base font-black ${sCls}">${r.status}</span>`:'';
    const b=g('clock-status');
    if(b){if(working){b.className='flex items-center gap-2 px-3 py-1.5 rounded-xl border-2 text-base font-black border-emerald-300 text-emerald-700';b.innerHTML='<span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>Working';}else if(clockedOut){b.className='flex items-center gap-2 px-3 py-1.5 rounded-xl border-2 text-base font-black border-gray-300 text-gray-500';b.innerHTML='<span class="w-2 h-2 rounded-full bg-gray-400"></span>Shift Ended';}else{b.className='flex items-center gap-2 px-3 py-1.5 rounded-xl border-2 text-base font-black border-gray-200 text-gray-400';b.innerHTML='<span class="w-2 h-2 rounded-full bg-gray-300"></span>Not Clocked In';}}
    const wms=g('work-mode-select');if(wms){if(r?.clock_in)wms.classList.add('opacity-50','pointer-events-none');else wms.classList.remove('opacity-50','pointer-events-none');}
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

function calcWork(r){
    if(!r?.clock_in||!r?.clock_out)return'<span class="text-gray-300 font-mono font-bold">—</span>';
    return`<span class="font-mono font-black text-gray-900 text-base">${secsToHMS(Math.max(0,Math.round((new Date(r.clock_out.replace(' ','T'))-new Date(r.clock_in.replace(' ','T')))/1000)))}</span>`;}

function renderHistory(data,month){
    const tb=g('hist-body');if(!tb)return;
    const[yr,mo]=month.split('-').map(Number);const dim=new Date(yr,mo,0).getDate();
    const SC={'Present':'bg-emerald-100 text-emerald-800 border-emerald-300','Late':'bg-amber-100 text-amber-800 border-amber-300','Absent':'bg-red-100 text-red-800 border-red-300','Half Day':'bg-blue-100 text-blue-800 border-blue-300','Leave':'bg-rose-100 text-rose-800 border-rose-300'};
    let rows='',rowIdx=0;
    for(let d=1;d<=dim;d++){
        const ds=`${yr}-${String(mo).padStart(2,'0')}-${String(d).padStart(2,'0')}`;
        const dow=new Date(ds+'T12:00:00').getDay();
        if(dow===0||dow===6){
            rows+=`<tr style="background:#fee2e2;">
                <td class="border border-red-300 px-3 py-2 text-left"><span class="font-black text-base text-red-700">${fmtDateShort(ds)}</span></td>
                <td colspan="7" class="border border-red-300 px-3 py-2 text-center"><span class="inline-block px-4 py-1 rounded-lg bg-red-200 text-red-800 font-black text-base tracking-wider">🛑 REST DAY</span></td>
            </tr>`;
            continue;
        }
        const r=data[ds],isT=ds===TODAY,isFu=ds>TODAY;
        const status=r?r.status:(isFu?null:'Absent');
        const rowStyle=isT?'background:#ecfdf5;outline:2px solid #6ee7b7;outline-offset:-2px;':'background:'+(rowIdx%2===0?'#eff6ff':'#dbeafe')+';';
        rowIdx++;
        let sc='';
        if(isFu)sc='<span class="text-gray-300 text-base">—</span>';
        else if(status)sc=`<span class="inline-block px-1.5 py-0.5 rounded border text-base font-black ${SC[status]||'bg-gray-100'}">${status}</span>`;
        else sc='<span class="text-gray-300 text-base">—</span>';
        rows+=`<tr style="${rowStyle}" class="hover:bg-blue-200 transition-colors">
            <td class="border border-blue-200 px-3 py-2 text-left"><span class="font-black text-base text-gray-800">${fmtDateShort(ds)}</span></td>
            <td class="border border-blue-200 px-3 py-2 text-center">${sc}</td>
            <td class="border border-blue-200 px-3 py-2 text-center">${calcWork(r)}</td>
            <td class="border border-blue-200 px-3 py-2 text-center">${histDur(r?.break1_start,r?.break1_end,BLIMIT)}</td>
            <td class="border border-blue-200 px-3 py-2 text-center">${histDur(r?.lunch_start,r?.lunch_end,LLIMIT)}</td>
            <td class="border border-blue-200 px-3 py-2 text-center">${histDur(r?.break2_start,r?.break2_end,CLIMIT)}</td>
            <td class="border border-blue-200 px-3 py-2 text-center">${histDur(r?.coaching_start,r?.coaching_end,0)}</td>
            <td class="border border-blue-200 px-3 py-2 text-center">${histDur(r?.meeting_start,r?.meeting_end,0)}</td>
        </tr>`;
    }
    tb.innerHTML=rows||`<tr><td colspan="8" class="text-center py-12 text-gray-400 text-base border border-blue-200 bg-blue-50">No records for this month.</td></tr>`;}

/* ══ KEYBOARD ══ */
document.addEventListener('keydown',e=>{
    if(e.key==='Escape'){
        const m=g('confirm-modal');if(m&&m.style.display==='flex'){m.style.display='none';document.body.style.overflow='auto';}
        g('med-viewer-modal')?.classList.add('hidden');document.body.style.overflow='auto';
    }
});
g('confirm-modal')?.addEventListener('click',function(e){if(e.target===this){this.style.display='none';document.body.style.overflow='auto';}});
g('med-viewer-modal')?.addEventListener('click',function(e){if(e.target===this){this.classList.add('hidden');document.body.style.overflow='auto';}});

/* ══ STYLES ══ */
const style=document.createElement('style');
style.textContent=`
select{-webkit-appearance:none;appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%236b7280' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 10px center;padding-right:34px!important;}
`;
document.head.appendChild(style);

/* ══ INIT ══ */
document.addEventListener('DOMContentLoaded',()=>{
    renderBtnGrid();refreshLoggedTable();refreshStats();updateTimer();ptoTypeChanged();
    const tab='<?php echo $main_tab;?>';
    if(tab==='mylog'||tab==='') setMyLogTab('today');
    if(tab==='attendance'){ loadAttendance(); }
    if(tab==='pto'){setPtoTab('calendar');loadPtoCal();}

    setInterval(()=>{
        if(g('tab-content-attendance')&&g('tab-content-attendance').style.display!=='none'
           && g('attab-overview')&&g('attab-overview').style.display!=='none') loadAttendance();
    }, 60000);
});
</script>

<?php require_once $root_path.'/includes/footer.php'; ?>