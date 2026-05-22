<?php
session_start();
$root_path = realpath(__DIR__ . '/../../');
require_once $root_path . '/config/database.php';

$db = (new Database())->getConnection();
$current_user_id = $_SESSION['user_id'] ?? 0;

$cu_stmt = $db->prepare("SELECT id, profile_image, first_name, last_name, email, role, office FROM users WHERE id = ?");
$cu_stmt->execute([$current_user_id]);
$current_user = $cu_stmt->fetch(PDO::FETCH_ASSOC);

if (!$current_user) { header('Location: ../../login.php'); exit(); }

$user_name    = ($current_user['first_name'] ?? '') . ' ' . ($current_user['last_name'] ?? '');
$first_letter = strtoupper(substr($current_user['first_name'] ?? 'U', 0, 1));
$role         = $current_user['role'] ?? '';
$is_admin     = ($role === 'IT Admin');

// ── ATTENDANCE TABLE ─────────────────────────────────────────────────────────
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

// ── PTO TABLES ───────────────────────────────────────────────────────────────
$db->exec("CREATE TABLE IF NOT EXISTS `pto_requests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `leave_type` enum('Vacation Leave','Birthday Leave','Sick Leave','Emergency Leave') NOT NULL DEFAULT 'Vacation Leave',
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `days_count` int(11) NOT NULL DEFAULT 1,
  `reason` text DEFAULT NULL,
  `med_cert` tinyint(1) NOT NULL DEFAULT 0,
  `med_cert_path` varchar(500) DEFAULT NULL,
  `status` enum('Pending','Approved','Declined','Cancelled') NOT NULL DEFAULT 'Pending',
  `admin_note` text DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// Add med_cert_path column if not exists
try { $db->exec("ALTER TABLE pto_requests ADD COLUMN `med_cert_path` varchar(500) DEFAULT NULL AFTER `med_cert`"); } catch(Exception $e) {}
// Add auto_approved column for admin self-approvals
try { $db->exec("ALTER TABLE pto_requests ADD COLUMN `auto_approved` tinyint(1) NOT NULL DEFAULT 0 AFTER `med_cert_path`"); } catch(Exception $e) {}

$db->exec("CREATE TABLE IF NOT EXISTS `pto_balance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `year` int(4) NOT NULL,
  `total_days` int(11) NOT NULL DEFAULT 19,
  `used_days` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_user_year` (`user_id`,`year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

// ── TIMEZONE & CONSTANTS ─────────────────────────────────────────────────────
date_default_timezone_set('Asia/Manila');
$today = date('Y-m-d');
$now   = date('Y-m-d H:i:s');
$cur_year = date('Y');

define('BREAK_LIMIT',  15);
define('LUNCH_LIMIT',  60);
define('COFFEE_LIMIT', 15);
define('PTO_TOTAL',    19);
define('PTO_MAX_PER_DAY', 3);

// Med cert upload directory
define('MED_CERT_DIR', $root_path . '/uploads/med_certs/');
if (!is_dir(MED_CERT_DIR)) { mkdir(MED_CERT_DIR, 0755, true); }

// ── ENSURE BALANCE ROW ───────────────────────────────────────────────────────
$db->prepare("INSERT IGNORE INTO pto_balance (user_id,year,total_days,used_days) VALUES (?,?,19,0)")->execute([$current_user_id,$cur_year]);

// ── HELPER: count working days ───────────────────────────────────────────────
function countWorkingDays($start, $end) {
    $s = new DateTime($start); $e = new DateTime($end); $count = 0;
    while ($s <= $e) {
        if (!in_array($s->format('N'), [6,7])) $count++;
        $s->modify('+1 day');
    }
    return max(1, $count);
}

// ── HELPER: Upload med cert ──────────────────────────────────────────────────
function uploadMedCert($file) {
    $allowed = ['application/pdf','image/jpeg','image/jpg','image/png'];
    $allowedExt = ['pdf','jpg','jpeg','png'];
    if (!isset($file['tmp_name']) || empty($file['tmp_name'])) return ['success'=>false,'message'=>'No file uploaded.'];
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $mime = mime_content_type($file['tmp_name']);
    if (!in_array($mime, $allowed) || !in_array($ext, $allowedExt)) {
        return ['success'=>false,'message'=>'Only PDF, JPG, and PNG files are allowed.'];
    }
    if ($file['size'] > 5 * 1024 * 1024) {
        return ['success'=>false,'message'=>'File must be under 5MB.'];
    }
    $filename = 'medcert_' . uniqid() . '_' . time() . '.' . $ext;
    $dest = MED_CERT_DIR . $filename;
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        return ['success'=>false,'message'=>'Failed to save file.'];
    }
    return ['success'=>true,'path'=>'uploads/med_certs/' . $filename];
}

// ═══════════════════════════════════════════════════════════════════════════════
// POST HANDLERS
// ═══════════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    $time_actions = ['clock_in','clock_out','break1_start','break1_end','lunch_start','lunch_end','break2_start','break2_end','meeting_start','meeting_end','coaching_start','coaching_end'];

    // ── ATTENDANCE ACTIONS ───────────────────────────────────────────────────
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
            case 'clock_in':     if ($record['clock_in']) $err='Already clocked in.'; break;
            case 'break1_start': if (!$record['clock_in']) $err='Clock in first.'; elseif ($record['clock_out']) $err='Already clocked out.'; elseif ($record['break1_start']) $err='Break already started.'; break;
            case 'break1_end':   if (!$record['break1_start']) $err='Start break first.'; elseif ($record['break1_end']) $err='Break already ended.'; break;
            case 'lunch_start':  if (!$record['break1_end']) $err='End your break first.'; elseif ($record['clock_out']) $err='Already clocked out.'; elseif ($record['lunch_start']) $err='Lunch already started.'; break;
            case 'lunch_end':    if (!$record['lunch_start']) $err='Start lunch first.'; elseif ($record['lunch_end']) $err='Lunch already ended.'; break;
            case 'break2_start': if (!$record['lunch_end']) $err='End lunch first.'; elseif ($record['clock_out']) $err='Already clocked out.'; elseif ($record['break2_start']) $err='Coffee already started.'; break;
            case 'break2_end':   if (!$record['break2_start']) $err='Start coffee first.'; elseif ($record['break2_end']) $err='Coffee already ended.'; break;
            case 'meeting_start':if (!$record['clock_in']) $err='Clock in first.'; elseif ($record['clock_out']) $err='Already clocked out.'; elseif ($record['meeting_start']) $err='Meeting already started.'; break;
            case 'meeting_end':  if (!$record['meeting_start']) $err='Start meeting first.'; elseif ($record['meeting_end']) $err='Meeting already ended.'; break;
            case 'coaching_start':if (!$record['clock_in']) $err='Clock in first.'; elseif ($record['clock_out']) $err='Already clocked out.'; elseif ($record['coaching_start']) $err='Coaching already started.'; break;
            case 'coaching_end':  if (!$record['coaching_start']) $err='Start coaching first.'; elseif ($record['coaching_end']) $err='Coaching already ended.'; break;
            case 'clock_out':    if (!$record['clock_in']) $err='Clock in first.'; elseif ($record['clock_out']) $err='Already clocked out.'; break;
        }
        if ($err) { echo json_encode(['success'=>false,'message'=>$err]); exit(); }

        $db->prepare("UPDATE attendance_records SET `{$action}`=?,work_mode=?,updated_at=NOW() WHERE id=?")->execute([$now,$work_mode,$record['id']]);
        if ($action==='clock_out' && $record['clock_in']) {
            $ci=new DateTime($record['clock_in']); $co=new DateTime($now); $df=$co->diff($ci);
            $db->prepare("UPDATE attendance_records SET total_hours=? WHERE id=?")->execute([$df->h+($df->i/60)+($df->days*24),$record['id']]);
        }
        $upd=$db->prepare("SELECT * FROM attendance_records WHERE id=?"); $upd->execute([$record['id']]);
        echo json_encode(['success'=>true,'record'=>$upd->fetch(PDO::FETCH_ASSOC),'message'=>ucwords(str_replace('_',' ',$action)).' recorded!']);
        exit();
    }

    if ($action==='log_special') {
        header('Content-Type: application/json');
        $work_date=$_POST['work_date']??$today; $event_type=$_POST['event_type']??'';
        $rec=$db->prepare("SELECT * FROM attendance_records WHERE user_id=? AND work_date=?"); $rec->execute([$current_user_id,$work_date]);
        $record=$rec->fetch(PDO::FETCH_ASSOC);
        if (!$record||!$record['clock_in']) { echo json_encode(['success'=>false,'message'=>'Clock in first.']); exit(); }
        $events=json_decode($record['special_events']??'[]',true)?:[];
        if (in_array($event_type,['early_out'])&&in_array($event_type,array_column($events,'type'))) { echo json_encode(['success'=>false,'message'=>'Already logged.']); exit(); }
        $events[]=['type'=>$event_type,'time'=>$now,'label'=>ucwords(str_replace('_',' ',$event_type))];
        $db->prepare("UPDATE attendance_records SET special_events=?,updated_at=NOW() WHERE id=?")->execute([json_encode($events),$record['id']]);
        echo json_encode(['success'=>true,'message'=>'Logged!','events'=>$events]); exit();
    }

    if ($action==='admin_save' && $is_admin) {
        header('Content-Type: application/json');
        $uid=(int)$_POST['user_id']; $wdate=$_POST['work_date'];
        $todt=fn($t)=>empty($t)?null:$wdate.' '.$t.':00';
        $data=['clock_in'=>$todt($_POST['clock_in']??''),'clock_out'=>$todt($_POST['clock_out']??''),
               'break1_start'=>$todt($_POST['break1_start']??''),'break1_end'=>$todt($_POST['break1_end']??''),
               'lunch_start'=>$todt($_POST['lunch_start']??''),'lunch_end'=>$todt($_POST['lunch_end']??''),
               'break2_start'=>$todt($_POST['break2_start']??''),'break2_end'=>$todt($_POST['break2_end']??''),
               'meeting_start'=>$todt($_POST['meeting_start']??''),'meeting_end'=>$todt($_POST['meeting_end']??''),
               'coaching_start'=>$todt($_POST['coaching_start']??''),'coaching_end'=>$todt($_POST['coaching_end']??''),
               'work_mode'=>$_POST['work_mode']??'Onsite','status'=>$_POST['status']??'Present','notes'=>trim($_POST['notes']??'')];
        if ($data['clock_in']&&$data['clock_out']) {
            $ci=new DateTime($data['clock_in']); $co=new DateTime($data['clock_out']); $df=$co->diff($ci);
            $data['total_hours']=round($df->h+($df->i/60)+($df->days*24),2);
        }
        $chk=$db->prepare("SELECT id FROM attendance_records WHERE user_id=? AND work_date=?"); $chk->execute([$uid,$wdate]);
        if ($chk->fetch()) {
            $sets=implode(', ',array_map(fn($k)=>"`$k`=?",array_keys($data))); $p=array_values($data); $p[]=$current_user_id; $p[]=$uid; $p[]=$wdate;
            $db->prepare("UPDATE attendance_records SET $sets,edited_by=?,updated_at=NOW() WHERE user_id=? AND work_date=?")->execute($p);
        } else {
            $data['user_id']=$uid; $data['work_date']=$wdate; $data['edited_by']=$current_user_id;
            $cols=implode(', ',array_map(fn($k)=>"`$k`",array_keys($data))); $vals=implode(', ',array_fill(0,count($data),'?'));
            $db->prepare("INSERT INTO attendance_records ($cols) VALUES ($vals)")->execute(array_values($data));
        }
        echo json_encode(['success'=>true,'message'=>'Saved.']); exit();
    }

    // ── PTO ACTIONS ──────────────────────────────────────────────────────────

    // Submit PTO request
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

        // Handle med cert upload if sick leave
        if ($leave_type === 'Sick Leave' && isset($_FILES['med_cert_file']) && !empty($_FILES['med_cert_file']['tmp_name'])) {
            $upload = uploadMedCert($_FILES['med_cert_file']);
            if (!$upload['success']) { echo json_encode(['success'=>false,'message'=>$upload['message']]); exit(); }
            $med_cert_path = $upload['path'];
            $med_cert = 1;
        }

        $days = countWorkingDays($start_date, $end_date);

        // Check balance
        $bal_row = $db->prepare("SELECT * FROM pto_balance WHERE user_id=? AND year=?");
        $bal_row->execute([$current_user_id, date('Y', strtotime($start_date))]);
        $bal = $bal_row->fetch(PDO::FETCH_ASSOC);
        $remaining = $bal ? ($bal['total_days'] - $bal['used_days']) : PTO_TOTAL;

        if ($days > $remaining) {
            echo json_encode(['success'=>false,'message'=>"Not enough PTO balance. You have {$remaining} day(s) left but requested {$days}."]); exit();
        }

        // Check per-day limit (max 3 people per day)
        $s = new DateTime($start_date); $e = new DateTime($end_date);
        while ($s <= $e) {
            if (!in_array($s->format('N'), [6,7])) {
                $ds = $s->format('Y-m-d');
                $cnt = $db->prepare("SELECT COUNT(*) FROM pto_requests WHERE status='Approved' AND start_date <= ? AND end_date >= ?");
                $cnt->execute([$ds,$ds]);
                $c = (int)$cnt->fetchColumn();
                if ($c >= PTO_MAX_PER_DAY) {
                    echo json_encode(['success'=>false,'message'=>"Max ".PTO_MAX_PER_DAY." people can be on leave on {$ds}. Please choose another date."]); exit();
                }
            }
            $s->modify('+1 day');
        }

        // Check for overlapping pending/approved request
        $ovlp = $db->prepare("SELECT id FROM pto_requests WHERE user_id=? AND status IN ('Pending','Approved') AND start_date<=? AND end_date>=?");
        $ovlp->execute([$current_user_id, $end_date, $start_date]);
        if ($ovlp->fetch()) { echo json_encode(['success'=>false,'message'=>'You already have an overlapping PTO request.']); exit(); }

        // If admin is filing leave, auto-approve it
        if ($is_admin) {
            // Re-check per-day limit for auto-approval
            $s2 = new DateTime($start_date); $e2 = new DateTime($end_date);
            while ($s2 <= $e2) {
                if (!in_array($s2->format('N'),[6,7])) {
                    $ds2 = $s2->format('Y-m-d');
                    $cnt2 = $db->prepare("SELECT COUNT(*) FROM pto_requests WHERE status='Approved' AND start_date <= ? AND end_date >= ?");
                    $cnt2->execute([$ds2,$ds2]);
                    $c2 = (int)$cnt2->fetchColumn();
                    if ($c2 >= PTO_MAX_PER_DAY) {
                        echo json_encode(['success'=>false,'message'=>"Max ".PTO_MAX_PER_DAY." approvals reached on {$ds2}."]); exit();
                    }
                }
                $s2->modify('+1 day');
            }
            $yr_a = date('Y', strtotime($start_date));
            $db->prepare("INSERT IGNORE INTO pto_balance (user_id,year,total_days,used_days) VALUES (?,?,19,0)")->execute([$current_user_id,$yr_a]);
            $db->prepare("INSERT INTO pto_requests (user_id,leave_type,start_date,end_date,days_count,reason,med_cert,med_cert_path,status,reviewed_by,reviewed_at,auto_approved) VALUES (?,?,?,?,?,?,?,?,'Approved',?,NOW(),1)")
               ->execute([$current_user_id,$leave_type,$start_date,$end_date,$days,$reason,$med_cert,$med_cert_path,$current_user_id]);
            $db->prepare("UPDATE pto_balance SET used_days=used_days+? WHERE user_id=? AND year=?")->execute([$days,$current_user_id,$yr_a]);
            echo json_encode(['success'=>true,'message'=>'Leave filed and auto-approved (Admin).','days'=>$days]); exit();
        }

        $db->prepare("INSERT INTO pto_requests (user_id,leave_type,start_date,end_date,days_count,reason,med_cert,med_cert_path,status) VALUES (?,?,?,?,?,?,?,?,'Pending')")
           ->execute([$current_user_id,$leave_type,$start_date,$end_date,$days,$reason,$med_cert,$med_cert_path]);
        echo json_encode(['success'=>true,'message'=>'PTO request submitted! Waiting for admin approval.','days'=>$days]); exit();
    }

    // Cancel PTO (employee cancels own pending request)
    if ($action === 'pto_cancel') {
        header('Content-Type: application/json');
        $pto_id = (int)($_POST['pto_id'] ?? 0);
        $row = $db->prepare("SELECT * FROM pto_requests WHERE id=? AND user_id=?");
        $row->execute([$pto_id, $current_user_id]);
        $pto = $row->fetch(PDO::FETCH_ASSOC);
        if (!$pto) { echo json_encode(['success'=>false,'message'=>'Request not found.']); exit(); }
        if (!in_array($pto['status'],['Pending','Approved'])) { echo json_encode(['success'=>false,'message'=>'Cannot cancel this request.']); exit(); }
        $db->prepare("UPDATE pto_requests SET status='Cancelled',updated_at=NOW() WHERE id=?")->execute([$pto_id]);
        // Restore balance if was approved
        if ($pto['status']==='Approved') {
            $yr = date('Y', strtotime($pto['start_date']));
            $db->prepare("UPDATE pto_balance SET used_days=GREATEST(0,used_days-?) WHERE user_id=? AND year=?")->execute([$pto['days_count'],$current_user_id,$yr]);
        }
        echo json_encode(['success'=>true,'message'=>'PTO request cancelled.']); exit();
    }

    // Admin: approve / decline PTO
    if ($action === 'pto_review' && $is_admin) {
        header('Content-Type: application/json');
        $pto_id    = (int)($_POST['pto_id'] ?? 0);
        $decision  = $_POST['decision'] ?? '';
        $admin_note= trim($_POST['admin_note'] ?? '');
        if (!in_array($decision,['Approved','Declined'])) { echo json_encode(['success'=>false,'message'=>'Invalid decision.']); exit(); }
        $row = $db->prepare("SELECT * FROM pto_requests WHERE id=?");
        $row->execute([$pto_id]);
        $pto = $row->fetch(PDO::FETCH_ASSOC);
        if (!$pto) { echo json_encode(['success'=>false,'message'=>'Request not found.']); exit(); }
        if ($pto['status'] !== 'Pending') { echo json_encode(['success'=>false,'message'=>'Already reviewed.']); exit(); }

        // If approving, re-check per-day limit
        if ($decision === 'Approved') {
            $s = new DateTime($pto['start_date']); $e = new DateTime($pto['end_date']);
            while ($s <= $e) {
                if (!in_array($s->format('N'),[6,7])) {
                    $ds = $s->format('Y-m-d');
                    $cnt = $db->prepare("SELECT COUNT(*) FROM pto_requests WHERE id!=? AND status='Approved' AND start_date<=? AND end_date>=?");
                    $cnt->execute([$pto_id,$ds,$ds]);
                    $c=(int)$cnt->fetchColumn();
                    if ($c >= PTO_MAX_PER_DAY) { echo json_encode(['success'=>false,'message'=>"Max ".PTO_MAX_PER_DAY." approvals reached on {$ds}."]); exit(); }
                }
                $s->modify('+1 day');
            }
            // Deduct balance
            $yr = date('Y', strtotime($pto['start_date']));
            $db->prepare("INSERT INTO pto_balance (user_id,year,total_days,used_days) VALUES (?,?,19,?) ON DUPLICATE KEY UPDATE used_days=used_days+?")
               ->execute([$pto['user_id'],$yr,$pto['days_count'],$pto['days_count']]);
        }

        $db->prepare("UPDATE pto_requests SET status=?,admin_note=?,reviewed_by=?,reviewed_at=NOW(),updated_at=NOW() WHERE id=?")
           ->execute([$decision,$admin_note,$current_user_id,$pto_id]);
        echo json_encode(['success'=>true,'message'=>"Request {$decision}."]); exit();
    }
}

// ═══════════════════════════════════════════════════════════════════════════════
// GET HANDLERS
// ═══════════════════════════════════════════════════════════════════════════════

if (isset($_GET['get_calendar'])) {
    header('Content-Type: application/json');
    $month=$_GET['month']??date('Y-m'); $uid=isset($_GET['user_id'])?(int)$_GET['user_id']:($is_admin?0:$current_user_id);
    if (!$is_admin) $uid=$current_user_id;
    $start=$month.'-01'; $end=date('Y-m-t',strtotime($start));
    $s=$db->prepare("SELECT * FROM attendance_records WHERE user_id=? AND work_date BETWEEN ? AND ?");
    $s->execute([$uid,$start,$end]);
    $rows=$s->fetchAll(PDO::FETCH_ASSOC); $idx=[]; foreach($rows as $r) $idx[$r['work_date']]=$r;
    // Also attach approved PTO leave for each day in range
    $ps=$db->prepare("SELECT start_date,end_date,leave_type FROM pto_requests WHERE user_id=? AND status='Approved' AND start_date<=? AND end_date>=?");
    $ps->execute([$uid,$end,$start]);
    $ptos=$ps->fetchAll(PDO::FETCH_ASSOC);
    // Build a leave map: date => leave_type
    $leaveMap=[];
    foreach($ptos as $pto){
        $ds=new DateTime($pto['start_date']); $de=new DateTime($pto['end_date']);
        while($ds<=$de){$leaveMap[$ds->format('Y-m-d')]=$pto['leave_type'];$ds->modify('+1 day');}
    }
    echo json_encode(['records'=>$idx,'leave_map'=>$leaveMap]); exit();
}

if (isset($_GET['get_staff_attendance'])&&$is_admin) {
    header('Content-Type: application/json');
    $date=$_GET['date']??$today;
    $s=$db->prepare("SELECT u.id,u.first_name,u.last_name,u.role,u.office,ar.id as record_id,ar.clock_in,ar.clock_out,ar.break1_start,ar.break1_end,ar.lunch_start,ar.lunch_end,ar.break2_start,ar.break2_end,ar.meeting_start,ar.meeting_end,ar.coaching_start,ar.coaching_end,ar.work_mode,ar.status,ar.special_events,ar.notes,ar.work_date FROM users u LEFT JOIN attendance_records ar ON u.id=ar.user_id AND ar.work_date=? WHERE u.is_archived=0 ORDER BY u.last_name,u.first_name");
    $s->execute([$date]); echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); exit();
}

// PTO: get calendar data (approved PTOs for a month, all users)
if (isset($_GET['get_pto_calendar'])) {
    header('Content-Type: application/json');
    $month = $_GET['month'] ?? date('Y-m');
    $start = $month.'-01'; $end = date('Y-m-t', strtotime($start));
    $s = $db->prepare("SELECT pr.id, pr.user_id, pr.leave_type, pr.start_date, pr.end_date, pr.days_count, pr.status,
        u.first_name, u.last_name
        FROM pto_requests pr JOIN users u ON pr.user_id=u.id
        WHERE pr.status IN ('Approved','Pending') AND pr.start_date<=? AND pr.end_date>=?
        ORDER BY pr.start_date");
    $s->execute([$end, $start]);
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); exit();
}

// PTO: get my balance
if (isset($_GET['get_pto_balance'])) {
    header('Content-Type: application/json');
    $yr = $_GET['year'] ?? $cur_year;
    $uid = $is_admin && isset($_GET['user_id']) ? (int)$_GET['user_id'] : $current_user_id;
    $db->prepare("INSERT IGNORE INTO pto_balance (user_id,year,total_days,used_days) VALUES (?,?,19,0)")->execute([$uid,$yr]);
    $row = $db->prepare("SELECT * FROM pto_balance WHERE user_id=? AND year=?");
    $row->execute([$uid,$yr]);
    echo json_encode($row->fetch(PDO::FETCH_ASSOC)); exit();
}

// PTO: get my history
if (isset($_GET['get_pto_history'])) {
    header('Content-Type: application/json');
    $uid = $is_admin && isset($_GET['user_id']) ? (int)$_GET['user_id'] : $current_user_id;
    $yr  = $_GET['year'] ?? $cur_year;
    $s   = $db->prepare("SELECT pr.*, u.first_name, u.last_name, u.role,
        ru.first_name AS rev_first, ru.last_name AS rev_last
        FROM pto_requests pr
        JOIN users u ON pr.user_id=u.id
        LEFT JOIN users ru ON pr.reviewed_by=ru.id
        WHERE pr.user_id=? AND YEAR(pr.start_date)=?
        ORDER BY pr.created_at DESC");
    $s->execute([$uid, $yr]);
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); exit();
}

// PTO: admin get all pending requests
if (isset($_GET['get_pto_admin']) && $is_admin) {
    header('Content-Type: application/json');
    $status_filter = $_GET['status'] ?? 'Pending';
    $q = "SELECT pr.*, u.first_name, u.last_name, u.role,
        ru.first_name AS rev_first, ru.last_name AS rev_last
        FROM pto_requests pr
        JOIN users u ON pr.user_id=u.id
        LEFT JOIN users ru ON pr.reviewed_by=ru.id";
    if ($status_filter && $status_filter !== 'All') {
        $s = $db->prepare($q . " WHERE pr.status=? ORDER BY pr.created_at DESC");
        $s->execute([$status_filter]);
    } else {
        $s = $db->query($q . " ORDER BY pr.created_at DESC");
    }
    echo json_encode($s->fetchAll(PDO::FETCH_ASSOC)); exit();
}

// Serve med cert file (admin only, or own file)
if (isset($_GET['view_med_cert'])) {
    $pto_id = (int)($_GET['view_med_cert'] ?? 0);
    $row = $db->prepare("SELECT * FROM pto_requests WHERE id=?");
    $row->execute([$pto_id]);
    $pto = $row->fetch(PDO::FETCH_ASSOC);
    if (!$pto || empty($pto['med_cert_path'])) { http_response_code(404); exit('Not found'); }
    if (!$is_admin && $pto['user_id'] != $current_user_id) { http_response_code(403); exit('Forbidden'); }
    $full = $root_path . '/' . $pto['med_cert_path'];
    if (!file_exists($full)) { http_response_code(404); exit('File missing'); }
    $mime = mime_content_type($full);
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="' . basename($full) . '"');
    readfile($full);
    exit();
}

// ── PAGE DATA ────────────────────────────────────────────────────────────────
$today_stmt=$db->prepare("SELECT * FROM attendance_records WHERE user_id=? AND work_date=?");
$today_stmt->execute([$current_user_id,$today]);
$today_record=$today_stmt->fetch(PDO::FETCH_ASSOC);

$all_users=$is_admin?$db->query("SELECT id,first_name,last_name,role FROM users WHERE is_archived=0 ORDER BY role,last_name,first_name")->fetchAll(PDO::FETCH_ASSOC):[];
$users_by_role=[];
foreach($all_users as $u){ $users_by_role[$u['role']][]=$u; }

// PTO balance for current user
$bal_stmt = $db->prepare("SELECT * FROM pto_balance WHERE user_id=? AND year=?");
$bal_stmt->execute([$current_user_id, $cur_year]);
$my_balance = $bal_stmt->fetch(PDO::FETCH_ASSOC) ?: ['total_days'=>19,'used_days'=>0];
$my_remaining = $my_balance['total_days'] - $my_balance['used_days'];

// Pending PTO count for admin badge (exclude admin's own auto-approved)
$pending_pto_count = 0;
if ($is_admin) {
    $pq = $db->query("SELECT COUNT(*) FROM pto_requests WHERE status='Pending'");
    $pending_pto_count = (int)$pq->fetchColumn();
}

$allowed_views=$is_admin?['my','history','staff','pto']:['my','history','pto'];
$view_mode=in_array($_GET['view']??'my',$allowed_views)?($_GET['view']??'my'):'my';
$page_title='Attendance';

$tr          = $today_record;
$clocked_out = $tr && $tr['clock_out'];
$working     = $tr && $tr['clock_in'] && !$clocked_out;
$SC = ['Present'=>'bg-emerald-100 text-emerald-800 border-emerald-300','Late'=>'bg-amber-100 text-amber-800 border-amber-300','Absent'=>'bg-red-100 text-red-800 border-red-300','Half Day'=>'bg-blue-100 text-blue-800 border-blue-300','Leave'=>'bg-rose-100 text-rose-800 border-rose-300'];
$cur_status  = $tr ? $tr['status'] : '—';
$sc_cls      = $SC[$cur_status] ?? 'bg-gray-100 text-gray-600 border-gray-300';

require_once $root_path.'/includes/header.php';
require_once $root_path.'/includes/sidebar.php';
?>

<div class="lg:ml-72 min-h-screen bg-gray-50 p-4 sm:p-6 lg:p-8">

<!-- PAGE HEADER -->
<div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 mb-8 pb-6 border-b-2 border-gray-200">
    <div>
        <h1 class="text-3xl lg:text-4xl font-bold text-gray-900 tracking-tight">Attendance</h1>
        <p id="live-date-sub" class="text-lg text-gray-600 mt-1 font-medium"><?php echo date('l, F j, Y');?> - Philippines Standard Time</p>
    </div>
    <div class="flex items-center gap-3 flex-wrap">
        <div id="timer-bar" class="flex items-center justify-between gap-3 border-2 border-gray-200 rounded-xl px-4 py-2 bg-white min-w-[180px]">
            <div>
                <div id="tb-label" class="text-base font-black uppercase tracking-widest text-gray-400">No Active Session</div>
                <div id="tb-hint" class="text-base font-bold text-gray-400 mt-0.5"></div>
            </div>
            <span class="w-2.5 h-2.5 rounded-full bg-emerald-500 animate-pulse flex-shrink-0"></span>
            <div id="tb-val" class="font-mono text-xl font-black text-gray-800">—</div>
        </div>
        <div class="flex items-center gap-3 px-4 py-2.5 bg-white rounded-2xl border-2 border-gray-200 shadow-sm">
            <?php if (!empty($current_user['profile_image']) && file_exists($root_path.'/'.$current_user['profile_image'])): ?>
                <div class="w-10 h-10 rounded-full border-2 border-white shadow overflow-hidden flex-shrink-0">
                    <img src="<?php echo '../../'.$current_user['profile_image']; ?>" alt="Profile" class="w-full h-full object-cover">
                </div>
            <?php else: ?>
                <div class="w-10 h-10 rounded-full bg-gradient-to-br from-[#1e7b4b] to-[#2e8b57] flex items-center justify-center text-white font-bold text-xl flex-shrink-0"><?php echo $first_letter; ?></div>
            <?php endif; ?>
            <div>
                <div class="font-bold text-gray-900 text-base"><?php echo htmlspecialchars($user_name); ?></div>
                <div class="text-base text-gray-400 font-semibold"><?php echo htmlspecialchars($role); ?></div>
            </div>
        </div>
    </div>
</div>

<!-- TABS -->
<div class="flex items-center border-b-2 border-gray-200 mb-6 overflow-x-auto gap-1">
    <?php
    $tabs=['my'=>'My Log','history'=>'My History'];
    if($is_admin) $tabs['staff']='Staff';
    $tabs['pto']='Paid Time Off';
    foreach($tabs as $tv=>$tl): $isA=$view_mode===$tv;
    ?>
    <button onclick="setView('<?php echo $tv;?>')" id="tab-<?php echo $tv;?>"
        class="px-5 py-2.5 text-lg font-black whitespace-nowrap flex-shrink-0 border-b-4 -mb-0.5 transition-all relative
               <?php echo $isA?'text-emerald-700 border-emerald-600':'text-gray-500 hover:text-gray-700 border-transparent';?>">
        <?php echo $tl;?>
        <?php if($tv==='pto' && $is_admin && $pending_pto_count > 0): ?>
        <span class="absolute -top-1 -right-1 bg-red-500 text-white text-base font-black rounded-full w-5 h-5 flex items-center justify-center"><?php echo $pending_pto_count;?></span>
        <?php endif;?>
    </button>
    <?php endforeach; ?>
</div>

<!-- ════════════ MY LOG VIEW ════════════ -->
<div id="view-my" style="display:<?php echo $view_mode!=='my'?'none':'block';?>;">
<div class="grid grid-cols-1 lg:grid-cols-[1fr_320px] border-2 border-gray-200 rounded-2xl overflow-hidden bg-white">

    <!-- LEFT PANEL -->
    <div class="border-b-2 lg:border-b-0 lg:border-r-2 border-gray-200 p-6 flex flex-col gap-5">
        <div class="flex items-center justify-between flex-wrap gap-3">
            <div class="flex items-center gap-3 flex-wrap">
                <div id="clock-status" class="flex items-center gap-2 px-3 py-1.5 rounded-xl border-2 text-lg font-black
                    <?php echo $working?'border-emerald-300 text-emerald-700':'border-gray-200 text-gray-400';?>">
                    <span class="w-2 h-2 rounded-full <?php echo $working?'bg-emerald-500 animate-pulse':'bg-gray-300';?>"></span>
                    <?php echo $working?'Working':($clocked_out?'Shift Ended':'Not Clocked In');?>
                </div>
                <div id="my-status-cell">
                    <?php if($tr): ?>
                    <span class="inline-block px-3 py-1 rounded-lg border-2 text-lg font-black <?php echo $sc_cls;?>"><?php echo htmlspecialchars($cur_status);?></span>
                    <?php endif;?>
                </div>
            </div>
            <select id="work-mode-select"
                class="appearance-none border-2 border-gray-200 rounded-xl px-3 py-2 text-lg font-bold text-gray-700 bg-white cursor-pointer outline-none focus:border-emerald-400 transition-colors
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
            <div class="text-base font-semibold text-gray-400">HH:MM:SS</div>
        </div>
        <div id="sr-coaching" class="border-2 border-gray-200 rounded-xl px-3.5 py-3 flex flex-col gap-1">
            <div class="text-base font-black uppercase tracking-widest text-gray-400">Coaching</div>
            <div id="sv-coaching" class="font-mono text-xl font-black text-gray-900">—</div>
            <div class="text-base font-semibold text-gray-400">HH:MM:SS</div>
        </div>
    </div>
</div>
</div>


<!-- ════════════ MY HISTORY VIEW ════════════ -->
<div id="view-history" style="display:<?php echo $view_mode!=='history'?'none':'block';?>;">
    <div class="bg-white border-2 border-gray-200 rounded-2xl overflow-hidden">
        <div class="px-5 py-4 border-b-2 border-gray-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <h3 class="text-xl font-black text-gray-800 flex items-center gap-2">
                <i class="fas fa-history text-emerald-600"></i> My Attendance History
            </h3>
            <input type="month" id="hist-month" value="<?php echo date('Y-m');?>"
                class="px-3 py-2 bg-white border-2 border-gray-200 rounded-xl text-lg font-bold text-gray-700 focus:border-emerald-400 outline-none"
                onchange="loadHistory()">
        </div>
        <div class="overflow-x-auto p-4">
            <table class="w-full border-collapse" style="min-width:700px;">
                <thead>
                    <tr>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-left" style="min-width:130px;">Date</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:90px;">Status</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:110px;">Working</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:100px;">1st Break</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:100px;">Lunch</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:100px;">Coffee</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:100px;">Coaching</th>
                        <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:100px;">Meeting</th>
                    </tr>
                </thead>
                <tbody id="hist-body">
                    <tr><td colspan="8" class="text-center py-10 text-gray-400 bg-blue-50 text-base border border-blue-200">
                        <i class="fas fa-spinner fa-spin mr-2"></i>Loading...
                    </td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>


<?php if($is_admin):?>
<!-- ════════════ STAFF VIEW ════════════ -->
<div id="view-staff" style="display:<?php echo $view_mode!=='staff'?'none':'block';?>;">
    <div class="flex flex-wrap items-center gap-3 mb-5 p-5 bg-white border-2 border-gray-200 rounded-2xl shadow-md">
        <div class="flex items-center gap-2">
            <label class="text-base font-black text-gray-500 uppercase tracking-wide">Date:</label>
            <input type="date" id="staff-date" value="<?php echo $today;?>"
                class="px-4 py-2.5 bg-white border-2 border-gray-300 rounded-xl text-lg font-bold focus:border-emerald-500 focus:outline-none"
                onchange="loadStaff()">
        </div>
        <select id="staff-user-filter" class="px-4 py-2.5 bg-white border-2 border-gray-300 rounded-xl text-lg font-bold appearance-none focus:border-emerald-500 focus:outline-none min-w-[180px]" onchange="filterStaff()">
            <option value="">All Roles</option>
            <?php foreach(array_keys($users_by_role) as $grp_role): ?>
            <option value="<?php echo htmlspecialchars($grp_role);?>"><?php echo htmlspecialchars($grp_role);?></option>
            <?php endforeach; ?>
        </select>
        <select id="staff-filter" class="px-4 py-2.5 bg-white border-2 border-gray-300 rounded-xl text-lg font-bold appearance-none focus:border-emerald-500 focus:outline-none" onchange="filterStaff()">
            <option value="">All Status</option><option>Present</option><option>Absent</option><option>Half Day</option><option>Leave</option>
        </select>
        <div class="relative">
            <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400"></i>
            <input type="text" id="staff-search" placeholder="Search name..." oninput="filterStaff()"
                class="pl-10 pr-4 py-2.5 bg-white border-2 border-gray-300 rounded-xl text-lg focus:border-emerald-500 focus:outline-none w-48">
        </div>
        <div class="ml-auto flex gap-2" id="staff-summary"></div>
    </div>
    <div class="bg-white border-2 border-gray-200 rounded-2xl shadow-md overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full border-collapse" style="min-width:900px;">
                <thead><tr>
                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="width:40px;">#</th>
                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-left" style="min-width:180px;">Name</th>
                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:75px;">Mode</th>
                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:85px;">Status</th>
                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:110px;">Working</th>
                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:110px;">1st Break</th>
                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:110px;">Lunch (60m)</th>
                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:110px;">Coffee (15m)</th>
                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:110px;">Coaching</th>
                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:110px;">Meeting</th>
                    <th class="bg-[#0f172a] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-gray-800 text-center" style="min-width:130px;">⏱ Timer</th>
                    <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:60px;">Edit</th>
                </tr></thead>
                <tbody id="staff-tbody">
                    <tr><td colspan="12" class="text-center py-12 text-gray-400 bg-blue-50 border border-blue-200">
                        <i class="fas fa-spinner fa-spin mr-2"></i>Loading...
                    </td></tr>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif;?>


<!-- ════════════ PTO VIEW ════════════ -->
<div id="view-pto" style="display:<?php echo $view_mode!=='pto'?'none':'block';?>;">

    <!-- PTO sub-tabs -->
    <div class="flex gap-2 mb-6 flex-wrap">
        <button onclick="setPtoTab('calendar')" id="ptotab-calendar"
            class="px-5 py-2 rounded-xl text-base font-black border-2 border-emerald-600 bg-emerald-600 text-white transition-all">
            📅 PTO Calendar
        </button>
        <button onclick="setPtoTab('request')" id="ptotab-request"
            class="px-5 py-2 rounded-xl text-base font-black border-2 border-gray-200 text-gray-600 hover:border-emerald-400 transition-all">
            ➕ File a Leave
        </button>
        <button onclick="setPtoTab('myhistory')" id="ptotab-myhistory"
            class="px-5 py-2 rounded-xl text-base font-black border-2 border-gray-200 text-gray-600 hover:border-emerald-400 transition-all">
            📋 My PTO History
        </button>
        <?php if($is_admin): ?>
        <button onclick="setPtoTab('admin')" id="ptotab-admin"
            class="px-5 py-2 rounded-xl text-base font-black border-2 border-gray-200 text-gray-600 hover:border-emerald-400 transition-all relative">
            🛡️ Admin Review
            <?php if($pending_pto_count > 0): ?>
            <span class="absolute -top-1.5 -right-1.5 bg-red-500 text-white text-base font-black rounded-full w-5 h-5 flex items-center justify-center" id="admin-badge"><?php echo $pending_pto_count;?></span>
            <?php endif;?>
        </button>
        <?php endif;?>
    </div>

    <!-- ── CALENDAR + BALANCE ─────────────────────────── -->
    <div id="ptopanel-calendar">
        <div class="grid grid-cols-1 lg:grid-cols-[1fr_280px] gap-5">

            <!-- Calendar -->
            <div class="bg-white border-2 border-gray-200 rounded-2xl overflow-hidden">
                <div class="bg-[#1e3a5f] px-5 py-4 flex items-center justify-between">
                    <button onclick="ptoCalPrev()" class="w-9 h-9 rounded-xl bg-white/10 hover:bg-white/20 text-white flex items-center justify-center font-black text-xl transition-all">‹</button>
                    <div class="text-center">
                        <div id="pto-cal-title" class="text-xl font-black text-white"></div>
                        <div class="text-base text-blue-200 font-semibold">PTO Schedule — Max <?php echo PTO_MAX_PER_DAY;?>/day</div>
                    </div>
                    <button onclick="ptoCalNext()" class="w-9 h-9 rounded-xl bg-white/10 hover:bg-white/20 text-white flex items-center justify-center font-black text-xl transition-all">›</button>
                </div>
                <!-- Day headers -->
                <div class="grid grid-cols-7 bg-[#2a4a7f]">
                    <?php foreach(['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $dh): ?>
                    <div class="text-center text-base font-black text-blue-200 py-2"><?php echo $dh;?></div>
                    <?php endforeach;?>
                </div>
                <!-- Calendar grid -->
                <div id="pto-cal-grid" class="grid grid-cols-7 border-t border-gray-100"></div>
                <!-- Legend -->
                <div class="px-5 py-3 border-t border-gray-100 flex flex-wrap gap-4">
                    <div class="flex items-center gap-2 text-base font-bold text-gray-600"><span class="w-3 h-3 rounded bg-emerald-200 border border-emerald-400"></span>Approved</div>
                    <div class="flex items-center gap-2 text-base font-bold text-gray-600"><span class="w-3 h-3 rounded bg-amber-200 border border-amber-400"></span>Pending</div>
                    <div class="flex items-center gap-2 text-base font-bold text-gray-600"><span class="w-3 h-3 rounded bg-blue-200 border border-blue-400"></span>You</div>
                    <div class="flex items-center gap-2 text-base font-bold text-gray-600"><span class="w-3 h-3 rounded bg-red-200 border border-red-400"></span>Full (<?php echo PTO_MAX_PER_DAY;?>/<?php echo PTO_MAX_PER_DAY;?>)</div>
                </div>
            </div>

            <!-- Balance Card -->
            <div class="flex flex-col gap-4">
                <!-- Balance ring -->
                <div class="bg-white border-2 border-gray-200 rounded-2xl p-5 text-center">
                    <div class="text-base font-black uppercase tracking-widest text-gray-400 mb-3">Total Paid Time Off Balance</div>
                    <div class="relative w-36 h-36 mx-auto mb-3">
                        <svg class="w-36 h-36 -rotate-90" viewBox="0 0 120 120">
                            <circle cx="60" cy="60" r="50" fill="none" stroke="#e2e8f0" stroke-width="12"/>
                            <circle cx="60" cy="60" r="50" fill="none" stroke="#059669" stroke-width="12"
                                stroke-dasharray="314"
                                id="pto-ring" stroke-dashoffset="<?php echo 314 - (314 * $my_remaining / 19);?>"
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

                <!-- Leave type legend -->
                <div class="bg-white border-2 border-gray-200 rounded-2xl p-4">
                    <div class="text-base font-black uppercase tracking-widest text-gray-400 mb-3">Leave Types</div>
                    <div class="space-y-2">
                        <div class="flex items-center gap-3"><span class="w-3 h-3 rounded-full bg-blue-500 flex-shrink-0"></span><span class="text-base font-semibold text-gray-700">Vacation Leave</span></div>
                        <div class="flex items-center gap-3"><span class="w-3 h-3 rounded-full bg-pink-500 flex-shrink-0"></span><span class="text-base font-semibold text-gray-700">Birthday Leave</span></div>
                        <div class="flex items-center gap-3"><span class="w-3 h-3 rounded-full bg-amber-500 flex-shrink-0"></span><span class="text-base font-semibold text-gray-700">Sick Leave</span></div>
                        <div class="flex items-center gap-3"><span class="w-3 h-3 rounded-full bg-red-600 flex-shrink-0"></span><span class="text-base font-semibold text-gray-700">Emergency Leave</span></div>
                    </div>
                </div>

                <!-- My History quick link -->
                <button onclick="setPtoTab('myhistory')" class="w-full py-3 bg-[#1e3a5f] text-white rounded-2xl font-black text-base hover:bg-[#2a4a7f] transition-all flex items-center justify-center gap-2">
                    <i class="fas fa-history"></i> My History
                </button>
            </div>
        </div>
    </div>

    <!-- ── FILE A LEAVE ──────────────────────────────── -->
    <div id="ptopanel-request" style="display:none;">
        <div class="grid grid-cols-1 lg:grid-cols-[1fr_280px] gap-5">
            <div class="bg-white border-2 border-gray-200 rounded-2xl p-6">
                <h3 class="text-xl font-black text-gray-800 mb-5 flex items-center gap-2">
                    <span class="w-8 h-8 rounded-lg bg-emerald-100 flex items-center justify-center text-emerald-700"><i class="fas fa-paper-plane"></i></span>
                    File a Leave Request
                    <?php if($is_admin): ?>
                    <span class="ml-2 px-3 py-1 bg-blue-100 text-blue-800 border border-blue-300 rounded-lg text-base font-black">Auto-Approved for Admin</span>
                    <?php endif;?>
                </h3>
                <div class="space-y-4" id="pto-form">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">Leave Type *</label>
                            <select id="pf-type" onchange="ptoTypeChanged()" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-lg font-bold focus:border-emerald-500 focus:outline-none appearance-none">
                                <option>Vacation Leave</option>
                                <option>Birthday Leave</option>
                                <option>Sick Leave</option>
                                <option>Emergency Leave</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">Start Date *</label>
                            <input type="date" id="pf-start" min="<?php echo $today;?>"
                                class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-lg font-bold focus:border-emerald-500 focus:outline-none"
                                onchange="ptoUpdatePreview()">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">End Date *</label>
                            <input type="date" id="pf-end" min="<?php echo $today;?>"
                                class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-lg font-bold focus:border-emerald-500 focus:outline-none"
                                onchange="ptoUpdatePreview()">
                        </div>
                        <div id="pf-days-preview" class="flex flex-col justify-center px-4 py-3 bg-emerald-50 border-2 border-emerald-200 rounded-xl">
                            <div class="text-base font-black uppercase tracking-wide text-emerald-600">Working Days</div>
                            <div id="pf-days-val" class="text-xl font-black text-emerald-700">—</div>
                        </div>
                    </div>
                    <div>
                        <label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">Reason</label>
                        <textarea id="pf-reason" rows="3" placeholder="Brief reason for leave..."
                            class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-lg focus:border-emerald-500 focus:outline-none resize-none"></textarea>
                    </div>

                    <!-- Medical Certificate Upload (shown only for Sick Leave) -->
                    <div id="med-cert-section" style="display:none;">
                        <div class="bg-amber-50 border-2 border-amber-200 rounded-2xl p-4">
                            <div class="flex items-center gap-2 mb-3">
                                <i class="fas fa-file-medical text-amber-600 text-xl"></i>
                                <span class="text-base font-black text-amber-800 uppercase tracking-wide">Medical Certificate</span>
                                <span class="text-base font-bold text-amber-600">(Required for Sick Leave)</span>
                            </div>
                            <div id="med-drop-zone"
                                class="border-2 border-dashed border-amber-300 rounded-xl p-6 text-center cursor-pointer hover:border-amber-500 hover:bg-amber-100 transition-all"
                                onclick="document.getElementById('med-cert-file-input').click()"
                                ondragover="event.preventDefault();this.classList.add('border-amber-500','bg-amber-100')"
                                ondragleave="this.classList.remove('border-amber-500','bg-amber-100')"
                                ondrop="handleMedDrop(event)">
                                <i class="fas fa-cloud-upload-alt text-amber-400 text-3xl mb-2"></i>
                                <div class="text-lg font-bold text-amber-700">Click or drag & drop</div>
                                <div class="text-base font-semibold text-amber-500 mt-1">PDF, JPG, PNG — max 5MB</div>
                            </div>
                            <input type="file" id="med-cert-file-input" accept=".pdf,.jpg,.jpeg,.png" class="hidden" onchange="handleMedFile(this.files[0])">
                            <div id="med-cert-preview" class="mt-3 hidden">
                                <div class="flex items-center gap-3 p-3 bg-white border-2 border-amber-200 rounded-xl">
                                    <i id="med-file-icon" class="fas fa-file-pdf text-red-500 text-xl"></i>
                                    <div class="flex-1 min-w-0">
                                        <div id="med-file-name" class="font-bold text-gray-800 text-base truncate"></div>
                                        <div id="med-file-size" class="text-base text-gray-500"></div>
                                    </div>
                                    <button onclick="clearMedCert()" class="w-8 h-8 flex items-center justify-center text-red-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition-all">
                                        <i class="fas fa-times"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center gap-3" id="medcert-checkbox-row">
                        <input type="checkbox" id="pf-medcert" class="w-5 h-5 rounded border-gray-300 text-emerald-600 cursor-pointer">
                        <label for="pf-medcert" class="text-base font-bold text-gray-700 cursor-pointer">I will attach a Medical Certificate (for Sick Leave)</label>
                    </div>
                    <div id="pf-warn" class="hidden px-4 py-3 bg-red-50 border-2 border-red-200 rounded-xl text-base font-bold text-red-700"></div>
                    <button onclick="submitPtoRequest()" class="w-full py-3.5 bg-emerald-600 hover:bg-emerald-700 text-white font-black text-lg rounded-xl border-2 border-emerald-700 transition-all flex items-center justify-center gap-2">
                        <i class="fas fa-paper-plane"></i> Submit Leave Request
                    </button>
                </div>
            </div>

            <!-- Right: balance reminder -->
            <div class="flex flex-col gap-4">
                <div class="bg-white border-2 border-gray-200 rounded-2xl p-5">
                    <div class="text-base font-black uppercase tracking-widest text-gray-400 mb-3">Your Balance</div>
                    <div class="text-4xl font-black text-gray-900 mb-1" id="pf-bal-display"><?php echo $my_remaining;?><span class="text-lg font-bold text-gray-400">/<span id="pf-bal-total"><?php echo $my_balance['total_days'];?></span></span></div>
                    <div class="text-base text-gray-500 font-semibold">days remaining in <?php echo $cur_year;?></div>
                </div>
                <div class="bg-amber-50 border-2 border-amber-200 rounded-2xl p-4 text-base font-semibold text-amber-800 space-y-1.5">
                    <div class="font-black text-amber-900 text-lg">📌 Reminders</div>
                    <div>• Max <?php echo PTO_MAX_PER_DAY;?> people on leave per day</div>
                    <div>• Balance deducted only upon approval</div>
                    <div>• You can cancel Pending requests</div>
                    <div>• Weekends are not counted</div>
                    <?php if($is_admin): ?>
                    <div class="text-blue-800 font-black">• As Admin, your leave is auto-approved</div>
                    <?php endif;?>
                </div>
            </div>
        </div>
    </div>

    <!-- ── MY PTO HISTORY ────────────────────────────── -->
    <div id="ptopanel-myhistory" style="display:none;">
        <div class="bg-white border-2 border-gray-200 rounded-2xl overflow-hidden">
            <div class="px-5 py-4 border-b-2 border-gray-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <h3 class="text-xl font-black text-gray-800 flex items-center gap-2">
                    <i class="fas fa-calendar-check text-emerald-600"></i> My PTO History
                </h3>
                <select id="pto-hist-year" class="px-3 py-2 bg-white border-2 border-gray-200 rounded-xl text-lg font-bold focus:border-emerald-400 outline-none" onchange="loadMyPtoHistory()">
                    <?php for($y=$cur_year;$y>=$cur_year-3;$y--): ?>
                    <option value="<?php echo $y;?>" <?php echo $y==$cur_year?'selected':'';?>><?php echo $y;?></option>
                    <?php endfor;?>
                </select>
            </div>
            <div class="overflow-x-auto p-4">
                <table class="w-full border-collapse" style="min-width:750px;">
                    <thead>
                        <tr>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">Leave Type</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">Days</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">Start</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">End</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-left">Reason</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">Med Cert</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">Status</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody id="pto-hist-body">
                        <tr><td colspan="8" class="text-center py-10 text-gray-400 bg-blue-50 border border-blue-200">
                            <i class="fas fa-spinner fa-spin mr-2"></i>Loading...
                        </td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- ── ADMIN REVIEW ──────────────────────────────── -->
    <?php if($is_admin): ?>
    <div id="ptopanel-admin" style="display:none;">
        <div class="bg-white border-2 border-gray-200 rounded-2xl overflow-hidden">
            <div class="px-5 py-4 border-b-2 border-gray-100 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
                <h3 class="text-xl font-black text-gray-800 flex items-center gap-2">
                    <i class="fas fa-shield-alt text-emerald-600"></i> PTO Requests — Admin Review
                </h3>
                <select id="pto-admin-filter" class="px-3 py-2 bg-white border-2 border-gray-200 rounded-xl text-lg font-bold focus:border-emerald-400 outline-none" onchange="loadAdminPto()">
                    <option value="Pending">Pending</option>
                    <option value="Approved">Approved</option>
                    <option value="Declined">Declined</option>
                    <option value="All">All</option>
                </select>
            </div>
            <div class="overflow-x-auto p-4">
                <table class="w-full border-collapse" style="min-width:900px;">
                    <thead>
                        <tr>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-left">Employee</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">Leave Type</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">Days</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">Start</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">End</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-left">Reason</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">Med Cert</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center">Status</th>
                            <th class="bg-[#1e3a5f] text-white font-black text-base uppercase tracking-wide px-3 py-3 border border-blue-900 text-center" style="min-width:150px;">Action</th>
                        </tr>
                    </thead>
                    <tbody id="pto-admin-body">
                        <tr><td colspan="9" class="text-center py-10 text-gray-400 bg-blue-50 border border-blue-200">
                            <i class="fas fa-spinner fa-spin mr-2"></i>Loading...
                        </td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif;?>

</div><!-- /view-pto -->


</div><!-- /main container -->


<!-- CONFIRM MODAL -->
<div id="confirm-modal" class="fixed inset-0 bg-black/50 z-50 p-4 backdrop-blur-sm" style="display:none;align-items:center;justify-content:center;">
    <div class="bg-white rounded-2xl w-full max-w-sm shadow-2xl border-2 border-gray-200 mx-auto my-auto">
        <div class="p-8 text-center">
            <div id="ci-icon" class="w-14 h-14 rounded-full flex items-center justify-center mx-auto mb-3 text-xl"></div>
            <h3 class="text-xl font-black text-gray-900 mb-1" id="ci-title"></h3>
            <p  class="text-lg text-gray-500 mb-2" id="ci-sub"></p>
            <p  class="font-mono text-4xl font-black text-gray-900 mb-0.5" id="ci-time"></p>
            <p  class="text-base text-gray-400 mb-6" id="ci-date"></p>
            <div class="flex gap-3 justify-center">
                <button onclick="closeConfirm()" class="px-5 py-2.5 border-2 border-gray-200 rounded-xl text-lg font-bold text-gray-600 hover:bg-gray-50 cursor-pointer">Cancel</button>
                <button id="ci-confirm" onclick="doConfirm()" class="px-5 py-2.5 rounded-xl text-lg font-bold border-2 cursor-pointer">Confirm</button>
            </div>
        </div>
    </div>
</div>

<!-- ADMIN EDIT MODAL -->
<div id="edit-modal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-2xl max-h-[92vh] overflow-y-auto shadow-2xl border-2 border-gray-200">
        <div class="sticky top-0 bg-white px-7 py-5 border-b-2 border-gray-100 flex items-center justify-between z-10">
            <div><h3 class="text-xl font-black text-gray-900">Edit Attendance</h3><p class="text-lg text-gray-500 mt-0.5 font-semibold" id="edit-sub"></p></div>
            <button onclick="closeEdit()" class="w-10 h-10 flex items-center justify-center text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-xl"><i class="fas fa-times text-xl"></i></button>
        </div>
        <form id="edit-form" class="p-7 space-y-5">
            <input type="hidden" id="edit-uid" name="user_id"><input type="hidden" id="edit-date" name="work_date"><input type="hidden" name="action" value="admin_save">
            <div class="grid grid-cols-2 gap-4">
                <div><label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">Status</label>
                    <select name="status" id="edit-status" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-lg font-bold focus:border-emerald-500 focus:outline-none">
                        <option>Present</option><option>Absent</option><option>Late</option><option>Half Day</option><option>Leave</option>
                    </select></div>
                <div><label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">Work Mode</label>
                    <select name="work_mode" id="edit-mode" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-lg font-bold focus:border-emerald-500 focus:outline-none">
                        <option value="Onsite">🏢 Onsite</option><option value="WFH">🏠 WFH</option>
                    </select></div>
            </div>
            <div class="border-t-2 border-dashed border-gray-200 pt-4">
                <p class="text-base font-black text-gray-500 uppercase tracking-wider mb-4">Time Logs <span class="text-gray-400 font-semibold normal-case">(24-hour)</span></p>
                <div class="grid grid-cols-2 gap-4">
                    <?php foreach([['clock_in','🟢 Clock In'],['clock_out','🔴 Clock Out'],['break1_start','☕ Break Start'],['break1_end','☕ Break End'],['lunch_start','🍽️ Lunch Start'],['lunch_end','🍽️ Lunch End'],['break2_start','☕ Coffee Start'],['break2_end','☕ Coffee End'],['coaching_start','🎓 Coaching Start'],['coaching_end','🎓 Coaching End'],['meeting_start','👥 Meeting Start'],['meeting_end','👥 Meeting End']] as [$f,$l]):?>
                    <div><label class="block text-base font-bold text-gray-600 mb-1"><?php echo $l;?></label>
                        <input type="time" name="<?php echo $f;?>" id="ef-<?php echo $f;?>" class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-lg font-mono font-bold focus:border-emerald-500 focus:outline-none"></div>
                    <?php endforeach;?>
                </div>
            </div>
            <div class="flex justify-end gap-3 pt-2">
                <button type="button" onclick="closeEdit()" class="px-6 py-3 border-2 border-gray-300 rounded-xl text-lg font-bold text-gray-600 hover:bg-gray-50">Cancel</button>
                <button type="submit" class="px-7 py-3 bg-emerald-600 text-white rounded-xl text-lg font-black hover:bg-emerald-700 border-2 border-emerald-700 flex items-center gap-2"><i class="fas fa-save"></i> Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- ADMIN PTO REVIEW MODAL -->
<div id="pto-review-modal" class="fixed inset-0 bg-black/60 flex items-center justify-center hidden z-50 p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-md shadow-2xl border-2 border-gray-200">
        <div class="px-6 py-5 border-b-2 border-gray-100 flex items-center justify-between">
            <h3 class="text-xl font-black text-gray-900" id="prm-title">Review PTO Request</h3>
            <button onclick="closePtoReview()" class="w-9 h-9 flex items-center justify-center text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-xl"><i class="fas fa-times text-xl"></i></button>
        </div>
        <div class="p-6 space-y-4">
            <div id="prm-details" class="bg-gray-50 rounded-xl p-4 space-y-1.5 font-semibold text-gray-700 text-base"></div>
            <!-- Med cert preview in review modal -->
            <div id="prm-medcert-section" class="hidden">
                <div class="flex items-center justify-between bg-amber-50 border-2 border-amber-200 rounded-xl px-4 py-3">
                    <div class="flex items-center gap-2">
                        <i class="fas fa-file-medical text-amber-600 text-xl"></i>
                        <span class="font-black text-amber-800 text-base">Medical Certificate Attached</span>
                    </div>
                    <button id="prm-view-cert" onclick="viewMedCert()" class="px-4 py-2 bg-amber-600 text-white rounded-xl text-base font-black hover:bg-amber-700 transition-all flex items-center gap-2">
                        <i class="fas fa-eye"></i> Preview
                    </button>
                </div>
            </div>
            <div>
                <label class="block text-base font-black text-gray-600 mb-2 uppercase tracking-wide">Admin Note (optional)</label>
                <textarea id="prm-note" rows="2" placeholder="Add a note for the employee..."
                    class="w-full px-4 py-3 border-2 border-gray-200 rounded-xl text-base focus:border-emerald-500 focus:outline-none resize-none"></textarea>
            </div>
            <input type="hidden" id="prm-id">
            <input type="hidden" id="prm-pto-id-for-cert">
            <div class="flex gap-3">
                <button onclick="doPtoReview('Declined')" class="flex-1 py-3 bg-red-600 text-white rounded-xl font-black text-lg hover:bg-red-700 border-2 border-red-700 flex items-center justify-center gap-2">
                    <i class="fas fa-times-circle"></i> Decline
                </button>
                <button onclick="doPtoReview('Approved')" class="flex-1 py-3 bg-emerald-600 text-white rounded-xl font-black text-lg hover:bg-emerald-700 border-2 border-emerald-700 flex items-center justify-center gap-2">
                    <i class="fas fa-check-circle"></i> Approve
                </button>
            </div>
        </div>
    </div>
</div>

<!-- MED CERT VIEWER MODAL -->
<div id="med-viewer-modal" class="fixed inset-0 bg-black/80 flex items-center justify-center hidden z-[60] p-4 backdrop-blur-sm">
    <div class="bg-white rounded-2xl w-full max-w-3xl max-h-[90vh] shadow-2xl border-2 border-gray-200 flex flex-col overflow-hidden">
        <div class="px-6 py-4 border-b-2 border-gray-100 flex items-center justify-between flex-shrink-0">
            <h3 class="text-xl font-black text-gray-900 flex items-center gap-2">
                <i class="fas fa-file-medical text-amber-600"></i> Medical Certificate
            </h3>
            <button onclick="closeMedViewer()" class="w-9 h-9 flex items-center justify-center text-gray-400 hover:text-gray-700 hover:bg-gray-100 rounded-xl">
                <i class="fas fa-times text-xl"></i>
            </button>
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

<!-- Day Detail Popup for PTO calendar -->
<div id="pto-day-popup" class="fixed z-50 hidden bg-white border-2 border-gray-200 rounded-2xl shadow-2xl p-4 min-w-[240px] max-w-xs" style="top:100px;left:100px;">
    <div class="flex items-center justify-between mb-3">
        <div id="pdp-date" class="font-black text-gray-800 text-base"></div>
        <button onclick="document.getElementById('pto-day-popup').classList.add('hidden')" class="text-gray-400 hover:text-gray-700 text-lg leading-none">×</button>
    </div>
    <div id="pdp-list" class="space-y-1.5 text-base"></div>
</div>

<script>
const IS_ADMIN = <?php echo $is_admin?'true':'false'; ?>;
const TODAY    = '<?php echo $today; ?>';
const CUR_UID  = <?php echo $current_user_id; ?>;
const BLIMIT   = <?php echo BREAK_LIMIT; ?>;
const LLIMIT   = <?php echo LUNCH_LIMIT; ?>;
const CLIMIT   = <?php echo COFFEE_LIMIT; ?>;
const PTO_MAX  = <?php echo PTO_MAX_PER_DAY; ?>;

let rec       = <?php echo json_encode($today_record ?: null); ?>;
let timerIv   = null;
let statIv    = null;
let pendAct   = null;
let staffData = [];
const staffTimers = {};

// PTO state
let ptoCalYear  = new Date().getFullYear();
let ptoCalMonth = new Date().getMonth(); // 0-based
let ptoCalData  = [];
let myPtoBalance = {total_days: <?php echo $my_balance['total_days'];?>, used_days: <?php echo $my_balance['used_days'];?>};
let currentMedCertPtoId = null;
let selectedMedFile = null;

const g = id => document.getElementById(id);
const MONTHS_FULL  = ['January','February','March','April','May','June','July','August','September','October','November','December'];
const MONTHS_SHORT = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
const DAYS_SHORT   = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];

function fmtT(s)    { if(!s)return'—'; return new Date(s.replace(' ','T')).toLocaleTimeString('en-PH',{hour:'2-digit',minute:'2-digit',hour12:true}); }
function getPHNow() { return new Date(new Date().toLocaleString('en-US',{timeZone:'Asia/Manila'})); }
function fmt12(d)   { return d.toLocaleTimeString('en-PH',{hour:'2-digit',minute:'2-digit',hour12:true}); }
function fmtFull(d) { return d.toLocaleDateString('en-PH',{weekday:'long',year:'numeric',month:'long',day:'numeric'}); }
function secsToHMS(s){ s=Math.max(0,s|0); const h=s/3600|0,m=(s%3600)/60|0,sc=s%60; return`${String(h).padStart(2,'0')}:${String(m).padStart(2,'0')}:${String(sc).padStart(2,'0')}`; }
function durSecs(s,e){ if(!s||!e)return 0; return Math.max(0,Math.round((new Date(e.replace(' ','T'))-new Date(s.replace(' ','T')))/1000)); }
function getDur(s,e) { if(!s||!e)return null; const sec=Math.round((new Date(e.replace(' ','T'))-new Date(s.replace(' ','T')))/1000); return{m:sec/60|0,sc:sec%60,disp:`${sec/60|0}m ${sec%60}s`}; }
function fmtDateShort(ds){ const d=new Date(ds+'T12:00:00'); return`${MONTHS_SHORT[d.getMonth()]} ${d.getDate()} (${DAYS_SHORT[d.getDay()]})`; }
function fmtDateNice(ds){ const d=new Date(ds+'T12:00:00'); return`${MONTHS_SHORT[d.getMonth()]} ${d.getDate()}, ${d.getFullYear()}`; }

/* ══ LIVE CLOCK ══ */
setInterval(()=>{
    const now=new Date();
    const _d=new Date(now.toLocaleString('en-US',{timeZone:'Asia/Manila'}));
    const _D=['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
    const _M=['January','February','March','April','May','June','July','August','September','October','November','December'];
    const pd=_D[_d.getDay()]+', '+_M[_d.getMonth()]+' '+_d.getDate()+', '+_d.getFullYear();
    if(g('live-date-sub')) g('live-date-sub').textContent=pd+' - Philippines Standard Time';
},1000);

/* ══ TOAST ══ */
function toast(msg,type='ok'){
    const C={ok:{bg:'#f0fdf4',bo:'#86efac',tx:'#166534',ic:'fa-check-circle',cc:'#16a34a'},err:{bg:'#fef2f2',bo:'#fca5a5',tx:'#991b1b',ic:'fa-times-circle',cc:'#dc2626'},warn:{bg:'#fffbeb',bo:'#fcd34d',tx:'#92400e',ic:'fa-exclamation-triangle',cc:'#d97706'}}[type]||{bg:'#f9fafb',bo:'#e5e7eb',tx:'#374151',ic:'fa-info-circle',cc:'#6b7280'};
    const t=g('toast'),i=g('toast-i'),m=g('toast-m');
    t.style.background=C.bg; t.style.borderColor=C.bo; t.style.color=C.tx;
    i.className=`fas ${C.ic}`; i.style.color=C.cc;
    m.textContent=msg;
    t.style.transform='translateY(0)'; t.style.opacity='1';
    setTimeout(()=>{t.style.transform='translateY(80px)';t.style.opacity='0';},3500);
}

/* ══ VIEW SWITCH ══ */
function setView(v){
    ['my','history','staff','pto'].forEach(id=>{
        const el=g(`view-${id}`); const tab=g(`tab-${id}`);
        if(el) el.style.display=(id===v?'block':'none');
        if(!tab)return;
        if(id===v){tab.classList.remove('text-gray-500','border-transparent');tab.classList.add('text-emerald-700','border-emerald-600');}
        else{tab.classList.remove('text-emerald-700','border-emerald-600');tab.classList.add('text-gray-500','border-transparent');}
    });
    if(v==='staff') loadStaff();
    if(v==='history') loadHistory();
    if(v==='pto'){ setPtoTab('calendar'); loadPtoCal(); }
}

/* ══ PTO SUB-TAB ══ */
function setPtoTab(tab){
    ['calendar','request','myhistory','admin'].forEach(t=>{
        const panel=g(`ptopanel-${t}`); const btn=g(`ptotab-${t}`);
        if(panel) panel.style.display=(t===tab?'block':'none');
        if(!btn)return;
        if(t===tab){btn.classList.remove('border-gray-200','text-gray-600');btn.classList.add('border-emerald-600','bg-emerald-600','text-white');}
        else{btn.classList.remove('border-emerald-600','bg-emerald-600','text-white');btn.classList.add('border-gray-200','text-gray-600');}
    });
    if(tab==='myhistory') loadMyPtoHistory();
    if(tab==='admin') loadAdminPto();
}

/* ══ MED CERT HANDLING ══ */
function ptoTypeChanged(){
    const type = g('pf-type')?.value;
    const medSection = g('med-cert-section');
    const medCbRow = g('medcert-checkbox-row');
    if(type === 'Sick Leave'){
        if(medSection) medSection.style.display = 'block';
        if(medCbRow) medCbRow.style.display = 'none';
    } else {
        if(medSection) medSection.style.display = 'none';
        if(medCbRow) medCbRow.style.display = 'flex';
    }
}

function handleMedFile(file){
    if(!file) return;
    const allowed = ['application/pdf','image/jpeg','image/png'];
    if(!allowed.includes(file.type)){
        toast('Only PDF, JPG, PNG files are allowed.','err'); return;
    }
    if(file.size > 5*1024*1024){
        toast('File must be under 5MB.','err'); return;
    }
    selectedMedFile = file;
    const ext = file.name.split('.').pop().toLowerCase();
    const iconMap = {pdf:'fa-file-pdf text-red-500', jpg:'fa-file-image text-blue-500', jpeg:'fa-file-image text-blue-500', png:'fa-file-image text-blue-500'};
    g('med-file-icon').className = `fas ${iconMap[ext]||'fa-file text-gray-500'} text-xl`;
    g('med-file-name').textContent = file.name;
    g('med-file-size').textContent = (file.size/1024).toFixed(1) + ' KB';
    g('med-cert-preview').classList.remove('hidden');
    g('med-drop-zone').classList.add('hidden');
}

function handleMedDrop(e){
    e.preventDefault();
    e.currentTarget.classList.remove('border-amber-500','bg-amber-100');
    const file = e.dataTransfer.files[0];
    if(file) handleMedFile(file);
}

function clearMedCert(){
    selectedMedFile = null;
    g('med-cert-file-input').value = '';
    g('med-cert-preview').classList.add('hidden');
    g('med-drop-zone').classList.remove('hidden');
}

function viewMedCert(){
    const ptoId = g('prm-pto-id-for-cert')?.value;
    if(!ptoId) return;
    openMedViewer(`?view_med_cert=${ptoId}`, ptoId);
}

function viewMedCertFromHistory(ptoId){
    openMedViewer(`?view_med_cert=${ptoId}`, ptoId);
}

function openMedViewer(url, ptoId){
    const modal = g('med-viewer-modal');
    const content = g('med-viewer-content');
    const dlLink = g('med-download-link');
    content.innerHTML = '<div class="text-gray-400 text-lg font-semibold flex items-center gap-2"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';
    modal.classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    dlLink.href = url;
    dlLink.download = `med_cert_${ptoId}`;
    // Detect type via fetch HEAD or just render as iframe / img
    fetch(url, {method:'HEAD'}).then(r=>{
        const ct = r.headers.get('content-type')||'';
        if(ct.includes('pdf')){
            content.innerHTML = `<iframe src="${url}" class="w-full min-h-[500px] rounded-xl border-0" style="height:60vh;"></iframe>`;
        } else if(ct.includes('image')){
            content.innerHTML = `<img src="${url}" class="max-w-full max-h-[65vh] rounded-xl shadow-lg object-contain" alt="Medical Certificate">`;
        } else {
            content.innerHTML = `<div class="text-red-500 text-lg font-bold">Cannot preview this file type.</div>`;
        }
    }).catch(()=>{
        content.innerHTML = `<iframe src="${url}" class="w-full min-h-[500px] rounded-xl border-0" style="height:60vh;"></iframe>`;
    });
}

function closeMedViewer(){
    g('med-viewer-modal')?.classList.add('hidden');
    document.body.style.overflow = 'auto';
}

/* ══ PTO CALENDAR ══ */
async function loadPtoCal(){
    const m = String(ptoCalMonth+1).padStart(2,'0');
    const monthStr = `${ptoCalYear}-${m}`;
    try{
        const r = await fetch(`?get_pto_calendar=1&month=${monthStr}`);
        ptoCalData = await r.json();
        renderPtoCal();
    }catch(e){ console.error(e); }
}

function renderPtoCal(){
    const m = String(ptoCalMonth+1).padStart(2,'0');
    g('pto-cal-title').textContent = `${MONTHS_FULL[ptoCalMonth]} ${ptoCalYear}`;

    const firstDay = new Date(`${ptoCalYear}-${m}-01`).getDay();
    const daysInMonth = new Date(ptoCalYear, ptoCalMonth+1, 0).getDate();
    const todayStr = TODAY;

    const dayMap = {};
    ptoCalData.forEach(req => {
        const s = new Date(req.start_date+'T12:00:00');
        const e = new Date(req.end_date+'T12:00:00');
        for(let d=new Date(s); d<=e; d.setDate(d.getDate()+1)){
            if([0,6].includes(d.getDay())) continue;
            const ds = d.toISOString().split('T')[0];
            if(ds.startsWith(`${ptoCalYear}-${m}`)){
                if(!dayMap[ds]) dayMap[ds]=[];
                dayMap[ds].push(req);
            }
        }
    });

    let html = '';
    for(let i=0;i<firstDay;i++) html+=`<div class="border border-gray-100 bg-gray-50 min-h-[80px] p-1"></div>`;

    for(let d=1;d<=daysInMonth;d++){
        const ds = `${ptoCalYear}-${m}-${String(d).padStart(2,'0')}`;
        const dow = new Date(ds+'T12:00:00').getDay();
        const isWe = dow===0||dow===6;
        const isToday = ds===todayStr;
        const isPast = ds<todayStr;
        const entries = dayMap[ds]||[];
        const approved = entries.filter(x=>x.status==='Approved');
        const isFull = approved.length >= PTO_MAX;

        let bg = isWe?'bg-gray-100':'bg-white';
        if(isToday) bg='bg-emerald-50';
        let borderCls = isToday?'border-2 border-emerald-400':'border border-gray-100';

        html+=`<div class="${bg} ${borderCls} min-h-[80px] p-1.5 cursor-pointer hover:bg-blue-50 transition-colors relative" onclick="showDayPopup('${ds}',event)">`;
        html+=`<div class="flex items-center justify-between mb-1">
            <span class="text-base font-black ${isToday?'text-emerald-700':isWe?'text-gray-400':'text-gray-700'} ${isPast&&!isToday?'opacity-60':''}">${d}</span>
            ${isFull&&!isWe?'<span class="text-base bg-red-100 text-red-700 font-black rounded px-1">Full</span>':''}
        </div>`;

        if(!isWe){
            const shown = entries.slice(0,3);
            shown.forEach(req=>{
                const isMe = parseInt(req.user_id)===CUR_UID;
                const typeColors = {'Vacation Leave':'bg-blue-200 text-blue-800','Birthday Leave':'bg-pink-200 text-pink-800','Sick Leave':'bg-amber-200 text-amber-800','Emergency Leave':'bg-red-200 text-red-800'};
                const statusBorder = req.status==='Approved'?'border-emerald-400':'border-amber-400';
                const cls = (typeColors[req.leave_type]||'bg-gray-200 text-gray-800') + ` border ${statusBorder}`;
                html+=`<div class="${cls} ${isMe?'ring-2 ring-blue-500':''} rounded text-base font-bold px-1 py-0.5 mb-0.5 truncate">${req.first_name} ${isMe?'(You)':''}</div>`;
            });
            if(entries.length>3) html+=`<div class="text-base text-gray-400 font-bold">+${entries.length-3} more</div>`;
        }
        html+='</div>';
    }

    const totalCells = firstDay + daysInMonth;
    const trailing = totalCells%7===0?0:7-(totalCells%7);
    for(let i=0;i<trailing;i++) html+=`<div class="border border-gray-100 bg-gray-50 min-h-[80px]"></div>`;

    g('pto-cal-grid').innerHTML = html;
}

function showDayPopup(ds, e){
    const entries = ptoCalData.filter(req=>{
        const s=new Date(req.start_date+'T12:00:00'), ed=new Date(req.end_date+'T12:00:00'), d=new Date(ds+'T12:00:00');
        return d>=s&&d<=ed;
    });
    const popup = g('pto-day-popup');
    g('pdp-date').textContent = fmtDateNice(ds);
    if(!entries.length){
        g('pdp-list').innerHTML='<div class="text-gray-400 italic text-base">No leave on this day.</div>';
    } else {
        const typeColors={'Vacation Leave':'bg-blue-100 text-blue-800','Birthday Leave':'bg-pink-100 text-pink-800','Sick Leave':'bg-amber-100 text-amber-800','Emergency Leave':'bg-red-100 text-red-800'};
        const SC={'Approved':'bg-emerald-100 text-emerald-800','Pending':'bg-amber-100 text-amber-800','Declined':'bg-red-100 text-red-800','Cancelled':'bg-gray-100 text-gray-600'};
        g('pdp-list').innerHTML = entries.map(r=>`
            <div class="flex items-center gap-2 py-1 border-b border-gray-100 last:border-0">
                <div class="w-7 h-7 rounded-full bg-gradient-to-br from-emerald-500 to-teal-600 text-white text-base font-black flex items-center justify-center flex-shrink-0">${(r.first_name||'?')[0].toUpperCase()}</div>
                <div class="flex-1 min-w-0">
                    <div class="font-black text-gray-800 text-base truncate">${r.first_name} ${r.last_name}</div>
                    <div class="flex gap-1 mt-0.5 flex-wrap">
                        <span class="text-base font-bold px-1.5 py-0.5 rounded ${typeColors[r.leave_type]||'bg-gray-100'}">${r.leave_type}</span>
                        <span class="text-base font-bold px-1.5 py-0.5 rounded ${SC[r.status]||'bg-gray-100'}">${r.status}</span>
                    </div>
                </div>
            </div>`).join('');
    }
    const rect = e.currentTarget.getBoundingClientRect();
    let left = rect.right + window.scrollX + 4;
    let top  = rect.top + window.scrollY;
    if(left + 260 > window.innerWidth) left = rect.left + window.scrollX - 264;
    popup.style.left=left+'px'; popup.style.top=top+'px';
    popup.classList.remove('hidden');
}
document.addEventListener('click',function(e){
    const popup=g('pto-day-popup');
    if(popup&&!popup.contains(e.target)&&!e.target.closest('[onclick^="showDayPopup"]')){
        popup.classList.add('hidden');
    }
});

function ptoCalPrev(){ if(ptoCalMonth===0){ptoCalMonth=11;ptoCalYear--;}else ptoCalMonth--; loadPtoCal(); }
function ptoCalNext(){ if(ptoCalMonth===11){ptoCalMonth=0;ptoCalYear++;}else ptoCalMonth++; loadPtoCal(); }

/* ══ PTO WORKING DAYS PREVIEW ══ */
function countWorkingDaysJS(s,e){
    const sd=new Date(s+'T12:00:00'), ed=new Date(e+'T12:00:00');
    let count=0, d=new Date(sd);
    while(d<=ed){if(![0,6].includes(d.getDay()))count++;d.setDate(d.getDate()+1);}
    return Math.max(1,count);
}
function ptoUpdatePreview(){
    const s=g('pf-start')?.value, e=g('pf-end')?.value;
    if(!s){ g('pf-days-val').textContent='—'; return; }
    const end=e||s;
    if(end<s){ g('pf-days-val').textContent='⚠'; return; }
    const days=countWorkingDaysJS(s,end);
    g('pf-days-val').textContent=days+' day'+(days>1?'s':'');
    if(g('pf-end')) g('pf-end').min=s;
}

/* ══ SUBMIT PTO ══ */
async function submitPtoRequest(){
    const warn=g('pf-warn');
    const type=g('pf-type')?.value;
    const start=g('pf-start')?.value;
    const end=g('pf-end')?.value||start;
    const reason=g('pf-reason')?.value;
    const medcert=g('pf-medcert')?.checked;
    warn.classList.add('hidden');

    if(!start){ warn.textContent='Please select a start date.'; warn.classList.remove('hidden'); return; }
    if(end<start){ warn.textContent='End date must be on or after start date.'; warn.classList.remove('hidden'); return; }

    const days=countWorkingDaysJS(start,end);
    const remaining=myPtoBalance.total_days-myPtoBalance.used_days;
    if(days>remaining){ warn.textContent=`Not enough PTO balance. You have ${remaining} day(s) left.`; warn.classList.remove('hidden'); return; }

    const fd=new FormData();
    fd.append('action','pto_submit');
    fd.append('leave_type',type);
    fd.append('start_date',start);
    fd.append('end_date',end);
    fd.append('reason',reason);
    if(medcert) fd.append('med_cert','1');

    // Attach med cert file if sick leave
    if(type === 'Sick Leave' && selectedMedFile){
        fd.append('med_cert_file', selectedMedFile);
    }

    try{
        const r=await fetch(location.href,{method:'POST',body:fd});
        const d=await r.json();
        if(d.success){
            toast(d.message,'ok');
            g('pf-start').value=''; g('pf-end').value=''; g('pf-reason').value=''; g('pf-medcert').checked=false;
            g('pf-days-val').textContent='—';
            clearMedCert();
            loadPtoCal(); loadMyPtoHistory();
        } else {
            warn.textContent=d.message||'Error submitting request.';
            warn.classList.remove('hidden');
        }
    }catch(e){ toast('Network error','err'); }
}

/* ══ MY PTO HISTORY ══ */
async function loadMyPtoHistory(){
    const yr=g('pto-hist-year')?.value||new Date().getFullYear();
    const tb=g('pto-hist-body'); if(!tb)return;
    tb.innerHTML=`<tr><td colspan="8" class="text-center py-10 text-gray-400 bg-blue-50 border border-blue-200"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</td></tr>`;
    try{
        const r=await fetch(`?get_pto_history=1&year=${yr}`);
        const data=await r.json();
        renderMyPtoHistory(data);
        const rb=await fetch(`?get_pto_balance=1&year=${yr}`);
        const bal=await rb.json();
        if(bal){
            myPtoBalance=bal;
            const rem=bal.total_days-bal.used_days;
            const ring=g('pto-ring');
            if(ring) ring.style.strokeDashoffset=314-(314*(rem/bal.total_days));
            if(g('pto-bal-num')) g('pto-bal-num').textContent=`${rem}/${bal.total_days}`;
            if(g('pto-bal-remain')) g('pto-bal-remain').textContent=rem;
            if(g('pto-bal-used')) g('pto-bal-used').textContent=bal.used_days;
            if(g('pf-bal-display')) g('pf-bal-display').innerHTML=`${rem}<span class="text-lg font-bold text-gray-400">/${bal.total_days}</span>`;
        }
    }catch(e){ tb.innerHTML=`<tr><td colspan="8" class="text-center py-6 text-red-500 border border-blue-100">Failed to load.</td></tr>`; }
}

function renderMyPtoHistory(data){
    const tb=g('pto-hist-body'); if(!tb)return;
    const SC={Pending:'bg-amber-100 text-amber-800 border-amber-300',Approved:'bg-emerald-100 text-emerald-800 border-emerald-300',Declined:'bg-red-100 text-red-800 border-red-300',Cancelled:'bg-gray-100 text-gray-600 border-gray-300'};
    const typeColors={'Vacation Leave':'bg-blue-100 text-blue-800','Birthday Leave':'bg-pink-100 text-pink-800','Sick Leave':'bg-amber-100 text-amber-800','Emergency Leave':'bg-red-100 text-red-800'};
    if(!data.length){ tb.innerHTML=`<tr><td colspan="8" class="text-center py-12 text-gray-400 bg-blue-50 border border-blue-200">No PTO records found.</td></tr>`; return; }
    let rows='',idx=0;
    data.forEach(r=>{
        const bg=idx%2===0?'#eff6ff':'#dbeafe'; idx++;
        const canCancel=r.status==='Pending'||r.status==='Approved';
        const hasCert = r.med_cert && r.med_cert_path;
        rows+=`<tr style="background:${bg};">
            <td class="border border-blue-200 px-3 py-2.5 text-center">
                <span class="inline-block px-2 py-0.5 rounded text-base font-black ${typeColors[r.leave_type]||'bg-gray-100 text-gray-700'}">${r.leave_type}</span>
            </td>
            <td class="border border-blue-200 px-3 py-2.5 text-center font-black text-base">${r.days_count}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center font-mono text-base font-bold">${fmtDateNice(r.start_date)}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center font-mono text-base font-bold">${fmtDateNice(r.end_date)}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-base text-gray-600 max-w-[160px] truncate">${r.reason||'<span class="italic text-gray-400">—</span>'}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center text-base">
                ${hasCert
                    ?`<button onclick="viewMedCertFromHistory(${r.id})" class="px-3 py-1.5 bg-amber-500 text-white text-base font-black rounded-lg border border-amber-600 hover:bg-amber-600 transition-all flex items-center gap-1 mx-auto"><i class="fas fa-eye"></i> View</button>`
                    :r.med_cert?'<span class="text-emerald-600 font-black text-base">✓ Yes</span>':'<span class="text-gray-400 text-base">No</span>'}
            </td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">
                <span class="inline-block px-2 py-0.5 rounded border text-base font-black ${SC[r.status]||'bg-gray-100 text-gray-700'}">${r.status}</span>
                ${r.auto_approved?'<div class="text-base text-blue-600 font-bold mt-0.5">Auto (Admin)</div>':''}
                ${r.admin_note?`<div class="text-base text-gray-500 mt-0.5 italic">${r.admin_note}</div>`:''}
            </td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">
                ${canCancel
                    ?`<button onclick="cancelPto(${r.id})" class="px-3 py-1.5 bg-red-500 text-white text-base font-black rounded-lg border border-red-600 hover:bg-red-600 transition-all">Cancel</button>`
                    :'<span class="text-gray-300 text-base">—</span>'}
            </td>
        </tr>`;
    });
    tb.innerHTML=rows;
}

async function cancelPto(id){
    if(!confirm('Cancel this PTO request?')) return;
    const fd=new FormData(); fd.append('action','pto_cancel'); fd.append('pto_id',id);
    try{
        const r=await fetch(location.href,{method:'POST',body:fd});
        const d=await r.json();
        if(d.success){toast(d.message,'ok');loadMyPtoHistory();loadPtoCal();}
        else toast(d.message||'Error','err');
    }catch(e){ toast('Network error','err'); }
}

/* ══ ADMIN PTO ══ */
async function loadAdminPto(){
    const status=g('pto-admin-filter')?.value||'Pending';
    const tb=g('pto-admin-body'); if(!tb)return;
    tb.innerHTML=`<tr><td colspan="9" class="text-center py-10 text-gray-400 bg-blue-50 border border-blue-200"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</td></tr>`;
    try{
        const r=await fetch(`?get_pto_admin=1&status=${status}`);
        const data=await r.json();
        renderAdminPto(data);
    }catch(e){ tb.innerHTML=`<tr><td colspan="9" class="text-center py-6 text-red-500 border border-blue-100">Failed to load.</td></tr>`; }
}

function renderAdminPto(data){
    const tb=g('pto-admin-body'); if(!tb)return;
    const SC={Pending:'bg-amber-100 text-amber-800 border-amber-300',Approved:'bg-emerald-100 text-emerald-800 border-emerald-300',Declined:'bg-red-100 text-red-800 border-red-300',Cancelled:'bg-gray-100 text-gray-600 border-gray-300'};
    const typeColors={'Vacation Leave':'bg-blue-100 text-blue-800','Birthday Leave':'bg-pink-100 text-pink-800','Sick Leave':'bg-amber-100 text-amber-800','Emergency Leave':'bg-red-100 text-red-800'};
    if(!data.length){ tb.innerHTML=`<tr><td colspan="9" class="text-center py-12 text-gray-400 bg-blue-50 border border-blue-200">No requests found.</td></tr>`; return; }
    let rows='',idx=0;
    data.forEach(r=>{
        const bg=idx%2===0?'#eff6ff':'#dbeafe'; idx++;
        const hasCert = r.med_cert && r.med_cert_path;
        rows+=`<tr style="background:${bg};">
            <td class="border border-blue-200 px-3 py-2.5">
                <div class="font-black text-base text-gray-800">${r.last_name}, ${r.first_name}</div>
                <div class="text-base text-gray-400">${r.role||''}</div>
            </td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">
                <span class="inline-block px-2 py-0.5 rounded text-base font-black ${typeColors[r.leave_type]||'bg-gray-100'}">${r.leave_type}</span>
            </td>
            <td class="border border-blue-200 px-3 py-2.5 text-center font-black text-base">${r.days_count}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center font-mono text-base font-bold">${fmtDateNice(r.start_date)}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center font-mono text-base font-bold">${fmtDateNice(r.end_date)}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-base text-gray-600 max-w-[150px] truncate">${r.reason||'<span class="italic text-gray-400">—</span>'}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">
                ${hasCert
                    ?`<button onclick="viewMedCertFromHistory(${r.id})" class="px-3 py-1.5 bg-amber-500 text-white text-base font-black rounded-lg border border-amber-600 hover:bg-amber-600 transition-all flex items-center gap-1 mx-auto"><i class="fas fa-eye"></i> View</button>`
                    :r.med_cert?'<span class="text-emerald-600 font-black text-base">✓</span>':'<span class="text-gray-400 text-base">—</span>'}
            </td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">
                <span class="inline-block px-2 py-0.5 rounded border text-base font-black ${SC[r.status]||''}">${r.status}</span>
                ${r.auto_approved?'<div class="text-base text-blue-600 font-bold mt-0.5">Auto (Admin)</div>':''}
                ${r.rev_first?`<div class="text-base text-gray-400 mt-0.5">by ${r.rev_first}</div>`:''}
                ${r.admin_note?`<div class="text-base text-gray-500 italic">${r.admin_note}</div>`:''}
            </td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">
                ${r.status==='Pending'
                    ?`<button onclick="openPtoReview(${r.id},'${(r.first_name+' '+r.last_name).replace(/'/g,"\\'")}','${r.leave_type}','${r.start_date}','${r.end_date}',${r.days_count},${r.med_cert&&r.med_cert_path?r.id:0})"
                        class="px-3 py-1.5 bg-blue-600 text-white text-base font-black rounded-lg border border-blue-700 hover:bg-blue-700 transition-all">
                        Review
                    </button>`
                    :'<span class="text-gray-300 text-base">Done</span>'}
            </td>
        </tr>`;
    });
    tb.innerHTML=rows;
}

function openPtoReview(id,name,type,start,end,days,certPtoId){
    g('prm-id').value=id;
    g('prm-pto-id-for-cert').value=certPtoId||0;
    g('prm-title').textContent=`Review: ${name}`;
    g('prm-note').value='';
    g('prm-details').innerHTML=`
        <div><span class="font-black text-gray-700">Employee:</span> ${name}</div>
        <div><span class="font-black text-gray-700">Leave Type:</span> ${type}</div>
        <div><span class="font-black text-gray-700">Duration:</span> ${fmtDateNice(start)} → ${fmtDateNice(end)} (${days} day${days>1?'s':''})</div>
    `;
    const certSection = g('prm-medcert-section');
    if(certPtoId && parseInt(certPtoId)>0){
        certSection.classList.remove('hidden');
    } else {
        certSection.classList.add('hidden');
    }
    g('pto-review-modal').classList.remove('hidden');
    document.body.style.overflow='hidden';
}
function closePtoReview(){g('pto-review-modal').classList.add('hidden');document.body.style.overflow='auto';}

async function doPtoReview(decision){
    const id=g('prm-id').value;
    const note=g('prm-note').value;
    const fd=new FormData();
    fd.append('action','pto_review');
    fd.append('pto_id',id);
    fd.append('decision',decision);
    fd.append('admin_note',note);
    try{
        const r=await fetch(location.href,{method:'POST',body:fd});
        const d=await r.json();
        if(d.success){
            toast(d.message,'ok');
            closePtoReview();
            loadAdminPto();
            loadPtoCal();
            const badge=g('admin-badge');
            if(badge){
                const cnt=parseInt(badge.textContent)-1;
                if(cnt<=0) badge.style.display='none'; else badge.textContent=cnt;
            }
        } else toast(d.message||'Error','err');
    }catch(e){ toast('Network error','err'); }
}

/* ══ BUTTON GRID ══ */
const BTN_ROWS=[
    [{label:'Log In',icon:'fa-sign-in-alt',act:'clock_in',base:'bg-green-800 border-green-900 border-4 text-white',doneFn:r=>!!r?.clock_in,activeFn:r=>false,lockedFn:r=>!!r?.clock_in},
     {label:'Log Out',icon:'fa-sign-out-alt',act:'clock_out',base:'bg-red-700 border-red-900 border-4 text-white',doneFn:r=>!!r?.clock_out,activeFn:r=>false,lockedFn:r=>!r?.clock_in||!!r?.clock_out}],
    [{label:'First Break Start',icon:'fa-coffee',act:'break1_start',base:'bg-green-500 border-green-700 border-4 text-white',doneFn:r=>!!r?.break1_start,activeFn:r=>!!(r?.break1_start&&!r?.break1_end),lockedFn:r=>!r?.clock_in||!!r?.clock_out||!!r?.break1_start},
     {label:'First Break End',icon:'fa-play',act:'break1_end',base:'bg-orange-500 border-orange-700 border-4 text-white',doneFn:r=>!!r?.break1_end,activeFn:r=>false,lockedFn:r=>!r?.break1_start||!!r?.break1_end}],
    [{label:'Lunch Start',icon:'fa-utensils',act:'lunch_start',base:'bg-green-500 border-green-700 border-4 text-white',doneFn:r=>!!r?.lunch_start,activeFn:r=>!!(r?.lunch_start&&!r?.lunch_end),lockedFn:r=>!r?.break1_end||!!r?.clock_out||!!r?.lunch_start},
     {label:'Lunch End',icon:'fa-check',act:'lunch_end',base:'bg-orange-500 border-orange-700 border-4 text-white',doneFn:r=>!!r?.lunch_end,activeFn:r=>false,lockedFn:r=>!r?.lunch_start||!!r?.lunch_end}],
    [{label:'Coffee Break Start',icon:'fa-mug-hot',act:'break2_start',base:'bg-green-500 border-green-700 border-4 text-white',doneFn:r=>!!r?.break2_start,activeFn:r=>!!(r?.break2_start&&!r?.break2_end),lockedFn:r=>!r?.lunch_end||!!r?.clock_out||!!r?.break2_start},
     {label:'Coffee Break End',icon:'fa-play-circle',act:'break2_end',base:'bg-orange-500 border-orange-700 border-4 text-white',doneFn:r=>!!r?.break2_end,activeFn:r=>false,lockedFn:r=>!r?.break2_start||!!r?.break2_end}],
    [{label:'Meeting Start',icon:'fa-users',act:'meeting_start',base:'bg-green-500 border-green-700 border-4 text-white',doneFn:r=>!!r?.meeting_start,activeFn:r=>!!(r?.meeting_start&&!r?.meeting_end),lockedFn:r=>!r?.clock_in||!!r?.clock_out||!!r?.meeting_start},
     {label:'Meeting End',icon:'fa-check-circle',act:'meeting_end',base:'bg-orange-500 border-orange-700 border-4 text-white',doneFn:r=>!!r?.meeting_end,activeFn:r=>false,lockedFn:r=>!r?.meeting_start||!!r?.meeting_end}],
    [{label:'Coaching Start',icon:'fa-graduation-cap',act:'coaching_start',base:'bg-green-500 border-green-700 border-4 text-white',doneFn:r=>!!r?.coaching_start,activeFn:r=>!!(r?.coaching_start&&!r?.coaching_end),lockedFn:r=>!r?.clock_in||!!r?.clock_out||!!r?.coaching_start},
     {label:'Coaching End',icon:'fa-check-circle',act:'coaching_end',base:'bg-orange-500 border-orange-700 border-4 text-white',doneFn:r=>!!r?.coaching_end,activeFn:r=>false,lockedFn:r=>!r?.coaching_start||!!r?.coaching_end}],
];

function renderBtnGrid(){
    const grid=g('btn-grid'); if(!grid)return;
    let html='';
    BTN_ROWS.forEach(row=>{
        row.forEach(btn=>{
            const done=btn.doneFn(rec),active=btn.activeFn(rec),locked=btn.lockedFn(rec);
            let cls=`flex items-center justify-center gap-2 px-3 py-4 rounded-xl text-base font-black transition-all `;
            let anim='';
            if(done) cls+='bg-gray-100 border-2 border-gray-200 text-gray-400 cursor-default';
            else if(locked) cls+=btn.base+' opacity-40 cursor-not-allowed';
            else if(active){cls+=btn.base;anim='style="animation:abPulse 1.3s ease-in-out infinite;"';}
            else{cls+=btn.base+' hover:brightness-110 hover:-translate-y-0.5';anim='style="animation:abNext 1.3s ease-in-out infinite;"';}
            const disabled=(done||locked)?'disabled':'';
            const onclick=(!done&&!locked)?`onclick="doAction('${btn.act}')"` :'';
            html+=`<button class="${cls}" ${disabled} ${onclick} ${anim}>
                <i class="fas ${btn.icon}"></i>${btn.label}${done?' <span class="opacity-60 text-base">✓</span>':''}${active?' <span class="text-yellow-300 text-base">●</span>':''}
            </button>`;
        });
    });
    grid.innerHTML=html;
}

/* ══ LOGGED TODAY TABLE ══ */
function refreshLoggedTable(){
    const tb=g('logged-body'); if(!tb)return;
    const rows=[];
    function addRow(lbl,tS,tE,limit){
        if(!tS)return;
        const d=getDur(tS,tE),over=limit>0&&d&&d.m>=limit;
        const durHtml=d?`<span class="${over?'bg-red-100 text-red-800':'bg-emerald-100 text-emerald-800'} font-black rounded px-2 py-0.5 text-base">${d.disp}${over?' ⚠':''}</span>`:'<span class="text-gray-400 italic text-base">ongoing</span>';
        rows.push(`<tr>
            <td class="border border-blue-100 bg-blue-50 px-3 py-2 text-left font-black text-base">${lbl}</td>
            <td class="border border-blue-100 bg-blue-50 px-3 py-2 text-center font-mono text-base">${fmtT(tS)}</td>
            <td class="border border-blue-100 bg-blue-50 px-3 py-2 text-center font-mono text-base">${tE?fmtT(tE):'<span class="text-gray-400">—</span>'}</td>
            <td class="border border-blue-100 bg-blue-50 px-3 py-2 text-center">${durHtml}</td>
        </tr>`);
    }
    if(rec?.clock_in)     addRow('🟢 Log In',     rec.clock_in,     null,           0);
    if(rec?.break1_start) addRow('☕ First Break', rec.break1_start, rec.break1_end, BLIMIT);
    if(rec?.lunch_start)  addRow('🍽️ Lunch',      rec.lunch_start,  rec.lunch_end,  LLIMIT);
    if(rec?.break2_start) addRow('☕ Coffee',      rec.break2_start, rec.break2_end, CLIMIT);
    if(rec?.coaching_start)addRow('🎓 Coaching',   rec.coaching_start,rec.coaching_end,0);
    if(rec?.meeting_start)addRow('👥 Meeting',     rec.meeting_start,rec.meeting_end,0);
    if(rec?.clock_out)    addRow('🔴 Log Out',     rec.clock_out,    null,           0);
    tb.innerHTML=rows.length?rows.join(''):`<tr><td colspan="4" class="px-3 py-4 text-center text-gray-400 italic text-base border border-blue-100 bg-blue-50">No entries yet.</td></tr>`;
}

/* ══ HEADER ACTIVE TIMER ══ */
function updateTimer(){
    if(timerIv){clearInterval(timerIv);timerIv=null;}
    const bar=g('timer-bar'),lbl=g('tb-label'),val=g('tb-val'),hint=g('tb-hint');
    if(!bar)return;
    function getActive(){
        if(rec?.break1_start  &&!rec?.break1_end)  return{s:rec.break1_start, limit:BLIMIT,name:'First Break'};
        if(rec?.lunch_start   &&!rec?.lunch_end)   return{s:rec.lunch_start,  limit:LLIMIT,name:'Lunch'};
        if(rec?.break2_start  &&!rec?.break2_end)  return{s:rec.break2_start, limit:CLIMIT,name:'Coffee Break'};
        if(rec?.coaching_start&&!rec?.coaching_end) return{s:rec.coaching_start,limit:9999,  name:'Coaching'};
        if(rec?.meeting_start &&!rec?.meeting_end) return{s:rec.meeting_start,limit:9999,  name:'Meeting'};
        return null;
    }
    const ab=getActive();
    if(!ab){
        bar.className='flex items-center justify-between gap-3 border-2 border-gray-200 rounded-xl px-4 py-2 bg-white min-w-[180px]';
        lbl.textContent='No Active Session'; lbl.className='text-base font-black uppercase tracking-widest text-gray-400';
        val.textContent='—'; val.className='font-mono text-xl font-black text-gray-800';
        if(hint) hint.textContent=''; return;
    }
    const tick=()=>{
        const ab2=getActive(); if(!ab2)return;
        const secs=Math.max(0,Math.floor((Date.now()-new Date(ab2.s.replace(' ','T')).getTime())/1000));
        const m=secs/60|0,s=secs%60,over=ab2.limit<9999&&m>=ab2.limit;
        val.textContent=`${String(m).padStart(2,'0')}:${String(s).padStart(2,'0')}`;
        lbl.textContent=ab2.name;
        if(hint) hint.textContent=ab2.limit<9999?(over?`⚠ Over ${ab2.limit}m`:`limit ${ab2.limit}m`):'';
        bar.className=`flex items-center justify-between gap-3 border-2 rounded-xl px-4 py-2 min-w-[180px] ${over?'border-red-300 bg-red-50':'border-emerald-300 bg-emerald-50'}`;
        lbl.className=`text-base font-black uppercase tracking-widest ${over?'text-red-600':'text-emerald-600'}`;
        val.className=`font-mono text-xl font-black ${over?'text-red-700':'text-emerald-800'}`;
    };
    tick(); timerIv=setInterval(tick,1000);
}

/* ══ STATS PANEL ══ */
function refreshStats(){
    if(statIv){clearInterval(statIv);statIv=null;}
    const bS=durSecs(rec?.break1_start,rec?.break1_end),lS=durSecs(rec?.lunch_start,rec?.lunch_end),cS=durSecs(rec?.break2_start,rec?.break2_end),mS=durSecs(rec?.meeting_start,rec?.meeting_end),coS=durSecs(rec?.coaching_start,rec?.coaching_end);
    function setRow(wid,vid,secs,has,over){
        const sv=g(vid); if(sv) sv.textContent=has?secsToHMS(secs):'—';
        const wr=g(wid); if(wr){wr.classList.toggle('border-red-300',over);wr.classList.toggle('border-gray-200',!over);}
        if(sv){sv.classList.toggle('text-red-600',over);sv.classList.toggle('text-gray-900',!over);}
    }
    setRow('sr-break',  'sv-break',  bS, !!rec?.break1_start, bS>BLIMIT*60&&!!rec?.break1_end);
    setRow('sr-lunch',  'sv-lunch',  lS, !!rec?.lunch_start,  lS>LLIMIT*60&&!!rec?.lunch_end);
    setRow('sr-coffee', 'sv-coffee', cS, !!rec?.break2_start, cS>CLIMIT*60&&!!rec?.break2_end);
    setRow('sr-meeting','sv-meeting',mS, !!rec?.meeting_start, false);
    setRow('sr-coaching','sv-coaching',coS,!!rec?.coaching_start,false);
    function tickW(){
        const sv=g('sv-working'); if(!sv)return;
        if(!rec?.clock_in){sv.textContent='—';return;}
        const end=rec?.clock_out?new Date(rec.clock_out.replace(' ','T')):new Date();
        sv.textContent=secsToHMS(Math.max(0,Math.round((end-new Date(rec.clock_in.replace(' ','T')))/1000)));
    }
    tickW();
    if(rec?.clock_in&&!rec?.clock_out) statIv=setInterval(tickW,1000);
}

/* ══ CONFIRM MODAL ══ */
const AMETA={
    clock_in:      {label:'Log In',          ib:'#d1fae5',ic:'#065f46',bg:'#059669',bo:'#047857'},
    clock_out:     {label:'Log Out',          ib:'#fee2e2',ic:'#b91c1c',bg:'#dc2626',bo:'#b91c1c'},
    break1_start:  {label:'First Break Start',ib:'#fef3c7',ic:'#b45309',bg:'#f59e0b',bo:'#d97706'},
    break1_end:    {label:'First Break End',  ib:'#fef3c7',ic:'#b45309',bg:'#f59e0b',bo:'#d97706'},
    lunch_start:   {label:'Lunch Start',      ib:'#dbeafe',ic:'#1d4ed8',bg:'#3b82f6',bo:'#2563eb'},
    lunch_end:     {label:'Lunch End',        ib:'#dbeafe',ic:'#1d4ed8',bg:'#3b82f6',bo:'#2563eb'},
    break2_start:  {label:'Coffee Break Start',ib:'#ede9fe',ic:'#6d28d9',bg:'#8b5cf6',bo:'#7c3aed'},
    break2_end:    {label:'Coffee Break End',  ib:'#ede9fe',ic:'#6d28d9',bg:'#8b5cf6',bo:'#7c3aed'},
    meeting_start: {label:'Meeting Start',    ib:'#ccfbf1',ic:'#0f766e',bg:'#14b8a6',bo:'#0d9488'},
    meeting_end:   {label:'Meeting End',      ib:'#ccfbf1',ic:'#0f766e',bg:'#14b8a6',bo:'#0d9488'},
    coaching_start:{label:'Coaching Start',   ib:'#ffedd5',ic:'#c2410c',bg:'#f97316',bo:'#ea580c'},
    coaching_end:  {label:'Coaching End',     ib:'#ffedd5',ic:'#c2410c',bg:'#f97316',bo:'#ea580c'},
};

function doAction(action){
    const m=AMETA[action]; if(!m)return;
    const now=getPHNow();
    const ic=g('ci-icon');
    ic.style.cssText=`background:${m.ib};color:${m.ic};width:56px;height:56px;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 12px;font-size:22px;`;
    ic.innerHTML=`<i class="fas fa-clock"></i>`;
    g('ci-title').textContent=`Confirm: ${m.label}`;
    g('ci-sub').textContent='Log this action now?';
    g('ci-time').textContent=fmt12(now);
    g('ci-date').textContent=fmtFull(now);
    const cb=g('ci-confirm');
    cb.style.cssText=`background:${m.bg};border-color:${m.bo};color:#fff;padding:10px 22px;border-radius:12px;font-size:1rem;font-weight:700;border:2px solid;cursor:pointer;`;
    pendAct=action;
    const modal=g('confirm-modal'); modal.style.display='flex'; document.body.style.overflow='hidden';
}
function closeConfirm(){g('confirm-modal').style.display='none';document.body.style.overflow='auto';pendAct=null;}

async function doConfirm(){
    if(!pendAct)return;
    const action=pendAct; closeConfirm();
    const wm=g('work-mode-select')?.value||'Onsite';
    const fd=new FormData(); fd.append('action',action); fd.append('work_date',TODAY); fd.append('work_mode',wm);
    try{
        const res=await fetch(location.href,{method:'POST',body:fd});
        const d=await res.json();
        if(d.success){toast(d.message,'ok');rec=d.record;reRenderAll(d.record);}
        else toast(d.message||'Error','err');
    }catch(e){toast('Network error','err');}
}

/* ══ RE-RENDER MY LOG ══ */
function reRenderAll(r){
    const working=!!(r?.clock_in&&!r?.clock_out),clockedOut=!!r?.clock_out;
    const SC={'Present':'bg-emerald-100 text-emerald-800 border-emerald-300','Late':'bg-amber-100 text-amber-800 border-amber-300','Absent':'bg-red-100 text-red-800 border-red-300','Half Day':'bg-blue-100 text-blue-800 border-blue-300','Leave':'bg-rose-100 text-rose-800 border-rose-300'};
    const sCls=SC[r?.status]||'bg-gray-100 text-gray-600 border-gray-300';
    g('my-status-cell').innerHTML=r?.status?`<span class="inline-block px-3 py-1 rounded-lg border-2 text-lg font-black ${sCls}">${r.status}</span>`:'';
    const b=g('clock-status');
    if(b){
        if(working){b.className='flex items-center gap-2 px-3 py-1.5 rounded-xl border-2 text-lg font-black border-emerald-300 text-emerald-700';b.innerHTML='<span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>Working';}
        else if(clockedOut){b.className='flex items-center gap-2 px-3 py-1.5 rounded-xl border-2 text-lg font-black border-gray-300 text-gray-500';b.innerHTML='<span class="w-2 h-2 rounded-full bg-gray-400"></span>Shift Ended';}
        else{b.className='flex items-center gap-2 px-3 py-1.5 rounded-xl border-2 text-lg font-black border-gray-200 text-gray-400';b.innerHTML='<span class="w-2 h-2 rounded-full bg-gray-300"></span>Not Clocked In';}
    }
    const wms=g('work-mode-select');
    if(wms){if(r?.clock_in){wms.classList.add('opacity-50','pointer-events-none');}else{wms.classList.remove('opacity-50','pointer-events-none');}}
    renderBtnGrid(); refreshLoggedTable(); updateTimer(); refreshStats();
}

/* ══ MY HISTORY ══ */
async function loadHistory(){
    const month=g('hist-month')?.value||'<?php echo date('Y-m');?>';
    const tb=g('hist-body'); if(!tb)return;
    tb.innerHTML=`<tr><td colspan="8" class="text-center py-10 text-gray-400 bg-blue-50 text-base border border-blue-100"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</td></tr>`;
    try{
        const uid=IS_ADMIN&&g('hist-user')?g('hist-user').value:CUR_UID;
        const r=await fetch(`?get_calendar=1&month=${month}&user_id=${uid}`);
        const json=await r.json();
        // Support both old format (plain object) and new format ({records, leave_map})
        const data = json.records !== undefined ? json.records : json;
        const leaveMap = json.leave_map || {};
        renderHistory(data, leaveMap, month);
    }catch(e){
        tb.innerHTML=`<tr><td colspan="8" class="text-center py-6 text-red-500 text-base border border-blue-100">Failed to load.</td></tr>`;
    }
}

function histDuration(s,e,lim){
    if(!s) return '<span class="text-gray-300 font-mono font-bold">—</span>';
    if(!e) return '<span class="text-amber-500 font-mono font-bold text-base">ongoing</span>';
    const secs=Math.max(0,Math.round((new Date(e.replace(' ','T'))-new Date(s.replace(' ','T')))/1000));
    const hms=secsToHMS(secs),over=lim>0&&(secs/60|0)>=lim;
    return over
        ? `<span class="bg-red-100 text-red-800 font-black rounded-lg px-2 py-0.5 font-mono text-base">${hms} ⚠</span>`
        : `<span class="bg-emerald-100 text-emerald-800 font-black rounded-lg px-2 py-0.5 font-mono text-base">${hms}</span>`;
}

function calcWork(r){
    if(!r?.clock_in||!r?.clock_out) return '<span class="text-gray-300 font-mono font-bold">—</span>';
    const raw=Math.max(0,Math.round((new Date(r.clock_out.replace(' ','T'))-new Date(r.clock_in.replace(' ','T')))/1000));
    return `<span class="font-mono font-black text-gray-900 text-base">${secsToHMS(raw)}</span>`;
}

function renderHistory(data, leaveMap, month){
    const tb=g('hist-body'); if(!tb)return;
    const[yr,mo]=month.split('-').map(Number);
    const dim=new Date(yr,mo,0).getDate();
    const SC={'Present':'bg-emerald-100 text-emerald-800 border-emerald-300','Late':'bg-amber-100 text-amber-800 border-amber-300','Absent':'bg-red-100 text-red-800 border-red-300','Half Day':'bg-blue-100 text-blue-800 border-blue-300','Leave':'bg-rose-100 text-rose-800 border-rose-300'};
    const LEAVE_COLORS={
        'Vacation Leave':  {bg:'#ede9fe',color:'#5b21b6',border:'#c4b5fd',emoji:'🏖️'},
        'Birthday Leave':  {bg:'#fce7f3',color:'#9d174d',border:'#f9a8d4',emoji:'🎂'},
        'Sick Leave':      {bg:'#fef3c7',color:'#92400e',border:'#fcd34d',emoji:'🤒'},
        'Emergency Leave': {bg:'#fee2e2',color:'#991b1b',border:'#fca5a5',emoji:'🚨'},
    };
    let rows='';
    let rowIdx=0;
    for(let d=1;d<=dim;d++){
        const ds=`${yr}-${String(mo).padStart(2,'0')}-${String(d).padStart(2,'0')}`;
        const dow=new Date(ds+'T12:00:00').getDay();
        const isWe=dow===0||dow===6;

        // REST DAY row
        if(isWe){
            rows+=`<tr style="background:#fee2e2;">
                <td class="border border-red-300 px-3 py-2.5 text-left"><span class="font-black text-base text-red-700">${fmtDateShort(ds)}</span></td>
                <td colspan="7" class="border border-red-300 px-3 py-2.5 text-center">
                    <span class="inline-block px-4 py-1 rounded-lg bg-red-200 text-red-800 font-black text-base tracking-wider">🛑 REST DAY</span>
                </td>
            </tr>`;
            continue;
        }

        const r=data[ds], isT=ds===TODAY, isFu=ds>TODAY;
        const leaveType=leaveMap[ds]||null;

        // LEAVE row (approved PTO) — merged columns, colored by leave type
        if(leaveType){
            const lc=LEAVE_COLORS[leaveType]||{bg:'#f5f3ff',color:'#5b21b6',border:'#c4b5fd',emoji:'📅'};
            rows+=`<tr style="background:${lc.bg};${isT?'outline:2px solid #6ee7b7;outline-offset:-2px;':''}">
                <td style="border:1px solid ${lc.border};padding:10px 12px;text-align:left;">
                    <span class="font-black text-base" style="color:${lc.color};">${fmtDateShort(ds)}</span>
                </td>
                <td colspan="7" style="border:1px solid ${lc.border};padding:10px 12px;text-align:center;">
                    <span style="display:inline-block;background:${lc.bg};color:${lc.color};border:2px solid ${lc.border};font-weight:900;font-size:0.95rem;letter-spacing:.06em;padding:4px 28px;border-radius:8px;">
                        ${lc.emoji} ${leaveType.toUpperCase()}
                    </span>
                </td>
            </tr>`;
            rowIdx++;
            continue;
        }

        const status=r?r.status:(isFu?null:'Absent');
        const evenBg=rowIdx%2===0?'#eff6ff':'#dbeafe';
        const rowStyle=isT?'background:#ecfdf5;outline:2px solid #6ee7b7;outline-offset:-2px;':'background:'+evenBg+';';
        rowIdx++;
        let statusCell='';
        if(isFu)        statusCell='<span class="text-gray-300 text-base">—</span>';
        else if(status) statusCell=`<span class="inline-block px-2 py-0.5 rounded border-2 text-base font-black ${SC[status]||'bg-gray-100 text-gray-600 border-gray-300'}">${status}</span>`;
        else            statusCell='<span class="text-gray-300 text-base">—</span>';
        rows+=`<tr style="${rowStyle}">
            <td class="border border-blue-200 px-3 py-2.5 text-left"><span class="font-black text-base text-gray-800">${fmtDateShort(ds)}</span></td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">${statusCell}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">${calcWork(r)}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">${histDuration(r?.break1_start,r?.break1_end,BLIMIT)}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">${histDuration(r?.lunch_start,r?.lunch_end,LLIMIT)}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">${histDuration(r?.break2_start,r?.break2_end,CLIMIT)}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">${histDuration(r?.coaching_start,r?.coaching_end,0)}</td>
            <td class="border border-blue-200 px-3 py-2.5 text-center">${histDuration(r?.meeting_start,r?.meeting_end,0)}</td>
        </tr>`;
    }
    tb.innerHTML=rows||`<tr><td colspan="8" class="text-center py-12 text-gray-400 text-base border border-blue-200 bg-blue-50">No records for this month.</td></tr>`;
}
/* ══ STAFF ══ */
async function loadStaff(){
    const date=g('staff-date')?.value||TODAY;
    const tb=g('staff-tbody'); if(!tb)return;
    tb.innerHTML=`<tr><td colspan="12" class="text-center py-12 text-gray-400 bg-blue-50 border border-blue-200"><i class="fas fa-spinner fa-spin mr-2"></i>Loading...</td></tr>`;
    try{const r=await fetch(`?get_staff_attendance=1&date=${date}`);staffData=await r.json();renderStaff();}
    catch(e){tb.innerHTML=`<tr><td colspan="12" class="text-center py-10 text-red-500 border border-blue-200">Failed to load</td></tr>`;}
}
function filterStaff(){renderStaff();}

function renderStaff(){
    const tb=g('staff-tbody'); if(!tb)return;
    const sf=(g('staff-filter')?.value||'').toLowerCase();
    const sq=(g('staff-search')?.value||'').toLowerCase().trim();
    const uf=g('staff-user-filter')?.value||'';
    const fl=staffData.filter(u=>{
        const s=u.status||(u.record_id?'Present':'Absent');
        if(sf&&s.toLowerCase()!==sf)return false;
        if(sq&&!`${u.first_name} ${u.last_name}`.toLowerCase().includes(sq))return false;
        if(uf&&(u.role||'')!==uf)return false;
        return true;
    });
    let present=0,absent=0;
    fl.forEach(u=>{const s=u.status||(u.record_id?'Present':'Absent');if(s==='Present'||s==='Late')present++;else absent++;});
    const bar=g('staff-summary');
    if(bar) bar.innerHTML=`<span class="px-4 py-2 bg-emerald-100 text-emerald-800 border-2 border-emerald-300 rounded-xl text-base font-black">${present} Present</span><span class="px-4 py-2 bg-red-100 text-red-800 border-2 border-red-300 rounded-xl text-base font-black">${absent} Absent</span>`;
    if(!fl.length){tb.innerHTML=`<tr><td colspan="12" class="text-center py-12 text-gray-400 border border-blue-200 bg-blue-50">No staff found</td></tr>`;return;}
    const SC={Present:'bg-emerald-100 text-emerald-800 border-emerald-300',Late:'bg-amber-100 text-amber-800 border-amber-300',Absent:'bg-red-100 text-red-800 border-red-300','Half Day':'bg-blue-100 text-blue-800 border-blue-300',Leave:'bg-rose-100 text-rose-800 border-rose-300'};
    const fT=dt=>dt?new Date(dt.replace(' ','T')).toLocaleTimeString('en-PH',{hour:'2-digit',minute:'2-digit',hour12:true}):'—';
    const bChip=(s,e,limit)=>{
        if(!s)return'<span style="color:#94a3b8;font-size:15px;">—</span>';
        const tStr=fT(s);
        if(!e)return`<div style="display:flex;flex-direction:column;align-items:center;gap:2px;"><span style="font-family:monospace;font-size:14px;font-weight:700;color:#111827;">${tStr}</span><span style="font-size:14px;color:#9ca3af;font-weight:700;">ongoing</span></div>`;
        const secs=Math.max(0,Math.round((new Date(e.replace(' ','T'))-new Date(s.replace(' ','T')))/1000));
        const hms=secsToHMS(secs),over=limit>0&&(secs/60|0)>=limit;
        return`<div style="display:flex;flex-direction:column;align-items:center;gap:2px;">
            <span style="font-family:monospace;font-size:14px;font-weight:700;color:#111827;">${tStr}</span>
            <span style="font-family:monospace;font-size:14px;font-weight:900;padding:1px 8px;border-radius:5px;${over?'background:#fee2e2;color:#991b1b;':'background:#d1fae5;color:#065f46;'}">${hms}${over?' ⚠':''}</span>
        </div>`;
    };
    Object.keys(staffTimers).forEach(id=>{clearInterval(staffTimers[id]);delete staffTimers[id];});
    if(!document.getElementById('staff-hover-style')){
        const st=document.createElement('style');
        st.id='staff-hover-style';
        st.textContent=`
            #staff-tbody tr{transition:background .12s;}
            #staff-tbody tr:hover td{background:#bfdbfe!important;}
            #staff-tbody tr:hover td[data-dark]{background:#1e293b!important;}
            #hist-body tr{transition:background .12s;}
            #hist-body tr:hover td{background:#bfdbfe!important;}
            #hist-body tr:hover td{border-color:#93c5fd!important;}
        `;
        document.head.appendChild(st);
    }
    let rows='';
    fl.forEach((u,i)=>{
        const s=u.status||(u.record_id?'Present':'Absent');
        const sCls=SC[s]||'bg-gray-100 text-gray-600 border-gray-300';
        const isWorking=!!(u.clock_in&&!u.clock_out);
        const hasActive=isWorking&&((u.break1_start&&!u.break1_end)||(u.lunch_start&&!u.lunch_end)||(u.break2_start&&!u.break2_end)||(u.coaching_start&&!u.coaching_end)||(u.meeting_start&&!u.meeting_end));
        const rowBg=i%2===0?'#eff6ff':'#dbeafe';
        let workingCell='<span style="color:#cbd5e1;font-size:15px;">—</span>';
        if(u.clock_in){
            if(u.clock_out){
                const secs=Math.max(0,Math.round((new Date(u.clock_out.replace(' ','T'))-new Date(u.clock_in.replace(' ','T')))/1000));
                workingCell=`<span style="font-family:monospace;font-size:14px;font-weight:900;color:#065f46;background:#d1fae5;padding:2px 8px;border-radius:5px;">${secsToHMS(secs)}</span>`;
            } else {
                workingCell=`<span id="swt-${u.id}" style="font-family:monospace;font-size:14px;font-weight:900;color:#1d4ed8;background:#dbeafe;padding:2px 8px;border-radius:5px;">00:00:00</span>`;
            }
        }
        rows+=`<tr style="background:${rowBg};">
            <td style="padding:12px 10px;text-align:center;font-size:15px;font-weight:700;color:#6b7280;border:1px solid #93c5fd;">${i+1}</td>
            <td style="padding:12px 14px;text-align:left;border:1px solid #93c5fd;">
                <div style="display:flex;align-items:center;gap:10px;">
                    <div style="width:34px;height:34px;border-radius:50%;background:linear-gradient(135deg,#059669,#047857);display:flex;align-items:center;justify-content:center;color:#fff;font-weight:900;font-size:15px;flex-shrink:0;">${(u.first_name||'U')[0].toUpperCase()}</div>
                    <div><div style="font-size:15px;font-weight:700;color:#111827;">${u.last_name}, ${u.first_name}</div><div style="font-size:14px;color:#9ca3af;">${u.role||''}</div></div>
                </div>
            </td>
            <td style="padding:12px 10px;text-align:center;font-size:15px;font-weight:600;color:#374151;border:1px solid #93c5fd;">${u.work_mode||'—'}</td>
            <td style="padding:12px 10px;text-align:center;border:1px solid #93c5fd;"><span class="inline-block px-2 py-0.5 rounded border-2 text-base font-black ${sCls}">${s}</span></td>
            <td style="padding:10px;text-align:center;border:1px solid #93c5fd;">${workingCell}</td>
            <td style="padding:8px 10px;text-align:center;border:1px solid #93c5fd;">${bChip(u.break1_start,u.break1_end,BLIMIT)}</td>
            <td style="padding:8px 10px;text-align:center;border:1px solid #93c5fd;">${bChip(u.lunch_start,u.lunch_end,LLIMIT)}</td>
            <td style="padding:8px 10px;text-align:center;border:1px solid #93c5fd;">${bChip(u.break2_start,u.break2_end,CLIMIT)}</td>
            <td style="padding:8px 10px;text-align:center;border:1px solid #93c5fd;">${bChip(u.coaching_start,u.coaching_end,9999)}</td>
            <td style="padding:8px 10px;text-align:center;border:1px solid #93c5fd;">${bChip(u.meeting_start,u.meeting_end,9999)}</td>
            <td data-dark="1" style="padding:8px 10px;text-align:center;background:#0f172a;border:1px solid #1e293b;">
                ${hasActive
                    ?`<div style="display:flex;flex-direction:column;align-items:center;gap:2px;">
                        <div id="stl-${u.id}" style="font-size:12px;font-weight:900;text-transform:uppercase;letter-spacing:.08em;color:#fbbf24;">—</div>
                        <div id="stt-${u.id}" style="font-family:monospace;font-size:1.1rem;font-weight:900;color:#fbbf24;line-height:1;">00:00:00</div>
                      </div>`
                    :'<span style="color:#4b5563;font-size:15px;">—</span>'}
            </td>
            <td style="padding:8px 10px;text-align:center;border:1px solid #93c5fd;">
                <button onclick="openEdit(${u.id},'${(u.first_name+' '+u.last_name).replace(/'/g,"\\'")}')"
                    style="width:34px;height:34px;background:#f59e0b;border:1px solid #d97706;border-radius:8px;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;color:#1f2937;font-size:15px;">
                    <i class="fas fa-edit"></i>
                </button>
            </td>
        </tr>`;
    });
    tb.innerHTML=rows;
    fl.forEach(u=>{
        const isWorking=!!(u.clock_in&&!u.clock_out); if(!isWorking)return;
        const swtEl=document.getElementById(`swt-${u.id}`);
        if(swtEl){
            const ciMs=new Date(u.clock_in.replace(' ','T')).getTime();
            const tickW=()=>{swtEl.textContent=secsToHMS(Math.max(0,Math.floor((Date.now()-ciMs)/1000)));};
            tickW(); staffTimers[`w-${u.id}`]=setInterval(tickW,1000);
        }
        let ab=null;
        if(u.break1_start &&!u.break1_end)   ab={start:u.break1_start, limit:BLIMIT,name:'Break'};
        else if(u.lunch_start  &&!u.lunch_end)    ab={start:u.lunch_start,  limit:LLIMIT,name:'Lunch'};
        else if(u.break2_start &&!u.break2_end)   ab={start:u.break2_start, limit:CLIMIT,name:'Coffee'};
        else if(u.coaching_start&&!u.coaching_end) ab={start:u.coaching_start,limit:9999, name:'Coaching'};
        else if(u.meeting_start&&!u.meeting_end)  ab={start:u.meeting_start,limit:9999,  name:'Meeting'};
        if(!ab)return;
        const elT=document.getElementById(`stt-${u.id}`);
        const elL=document.getElementById(`stl-${u.id}`);
        if(!elT)return;
        const tick=()=>{
            const elapsed=Date.now()-new Date(ab.start.replace(' ','T')).getTime();
            const secs=Math.max(0,Math.floor(elapsed/1000));
            const over=ab.limit<9999&&(secs/60|0)>=ab.limit;
            elT.textContent=secsToHMS(secs);
            elT.style.color=over?'#f87171':'#fbbf24';
            if(elL){elL.textContent=ab.name;elL.style.color=over?'#f87171':'#fbbf24';}
        };
        tick(); staffTimers[u.id]=setInterval(tick,1000);
    });
}

/* ══ ADMIN EDIT ══ */
function openEdit(uid,name){
    const date=g('staff-date')?.value||TODAY;
    g('edit-uid').value=uid; g('edit-date').value=date;
    g('edit-sub').textContent=`${name} · ${fmtDateShort(date)}`;
    const u=staffData.find(x=>parseInt(x.id)===parseInt(uid));
    const toT=dt=>{if(!dt)return'';const d=new Date(dt.replace(' ','T'));return`${String(d.getHours()).padStart(2,'0')}:${String(d.getMinutes()).padStart(2,'0')}`;};
    ['clock_in','clock_out','break1_start','break1_end','lunch_start','lunch_end','break2_start','break2_end','coaching_start','coaching_end','meeting_start','meeting_end']
        .forEach(f=>{const el=g(`ef-${f}`);if(el)el.value=u?toT(u[f]):'';});
    if(u){g('edit-status').value=u.status||'Present';g('edit-mode').value=u.work_mode||'Onsite';}
    g('edit-modal').classList.remove('hidden');
    document.body.style.overflow='hidden';
}
function closeEdit(){g('edit-modal').classList.add('hidden');document.body.style.overflow='auto';}
document.getElementById('edit-form')?.addEventListener('submit',async function(e){
    e.preventDefault();
    try{
        const r=await fetch(location.href,{method:'POST',body:new FormData(this)});
        const d=await r.json();
        if(d.success){toast('Saved!','ok');closeEdit();loadStaff();}
        else toast(d.message||'Error','err');
    }catch(e){toast('Failed to save','err');}
});

/* ══ KEYBOARD / BACKDROP ══ */
document.addEventListener('keydown',e=>{
    if(e.key==='Escape'){
        const m=g('confirm-modal');if(m&&m.style.display==='flex'){m.style.display='none';document.body.style.overflow='auto';}
        g('edit-modal')?.classList.add('hidden');
        g('pto-review-modal')?.classList.add('hidden');
        g('med-viewer-modal')?.classList.add('hidden');
        document.body.style.overflow='auto';
    }
});
g('confirm-modal')?.addEventListener('click',function(e){if(e.target===this){this.style.display='none';document.body.style.overflow='auto';}});
g('edit-modal')?.addEventListener('click',function(e){if(e.target===this){this.classList.add('hidden');document.body.style.overflow='auto';}});
g('pto-review-modal')?.addEventListener('click',function(e){if(e.target===this){this.classList.add('hidden');document.body.style.overflow='auto';}});
g('med-viewer-modal')?.addEventListener('click',function(e){if(e.target===this){this.classList.add('hidden');document.body.style.overflow='auto';}});

/* Button animation styles */
const animStyle=document.createElement('style');
animStyle.textContent=`
@keyframes abPulse{0%,100%{box-shadow:0 0 0 0 rgba(255,112,67,.45);}60%{box-shadow:0 0 0 8px rgba(255,112,67,0);}}
@keyframes abNext {0%,100%{box-shadow:0 0 0 0 rgba(76,175,80,.45);}  60%{box-shadow:0 0 0 8px rgba(76,175,80,0);}}
select{-webkit-appearance:none;appearance:none;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%236b7280' stroke-width='2.5' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E");background-repeat:no-repeat;background-position:right 10px center;padding-right:34px!important;}
`;
document.head.appendChild(animStyle);

/* ══ INIT ══ */
document.addEventListener('DOMContentLoaded',()=>{
    renderBtnGrid();
    refreshLoggedTable();
    refreshStats();
    updateTimer();
    ptoTypeChanged(); // init med cert section visibility
    if('<?php echo $view_mode;?>'==='history') loadHistory();
    if('<?php echo $view_mode;?>'==='pto'){ setPtoTab('calendar'); loadPtoCal(); }
    <?php if($is_admin):?>
    if('<?php echo $view_mode;?>'==='staff') loadStaff();
    <?php endif;?>
});
</script>

<?php require_once $root_path.'/includes/footer.php'; ?>