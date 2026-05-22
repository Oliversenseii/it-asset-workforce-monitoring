<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
if(isset($_SESSION['user_id'])) { header("Location: index.php"); exit(); }

require_once __DIR__ . '/auth/authenticate.php';
require_once __DIR__ . '/config/database.php';

$db = (new Database())->getConnection();

function countRole($db, $role) {
    $stmt = $db->prepare("SELECT COUNT(*) as total FROM users WHERE role = ? AND is_archived = 0");
    $stmt->execute([$role]);
    return $stmt->fetch(PDO::FETCH_ASSOC)['total'];
}
function getUsersByRole($db, $role, $limit = 4) {
    $limit = (int)$limit;
    $stmt = $db->prepare("SELECT first_name, last_name FROM users WHERE role = ? AND is_archived = 0 LIMIT $limit");
    $stmt->execute([$role]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$it_admins    = countRole($db, 'IT Admin');
$it_support   = countRole($db, 'IT Support');
$vas          = countRole($db, 'Virtual Assistant');
$team_leaders = countRole($db, 'Team Leader');
$hr_staff     = countRole($db, 'Human Resources');
$payroll_staff= countRole($db, 'Payroll');
$total_staff  = $it_admins + $it_support + $vas + $team_leaders + $hr_staff + $payroll_staff;

$admin_users   = getUsersByRole($db, 'IT Admin', 4);
$support_users = getUsersByRole($db, 'IT Support', 4);
$va_users      = getUsersByRole($db, 'Virtual Assistant', 4);
$tl_users      = getUsersByRole($db, 'Team Leader', 4);
$hr_users      = getUsersByRole($db, 'Human Resources', 4);
$pay_users     = getUsersByRole($db, 'Payroll', 4);

$error = '';
$login_attempted = false;
if($_SERVER['REQUEST_METHOD'] == 'POST') {
    $login_attempted = true;
    $auth = new Auth();
    $result = $auth->login($_POST['email'], $_POST['password']);
    if($result['success']) {
        $role = str_replace(' ', '', $result['role']);
        header("Location: pages/$role/Dashboard.php");
        exit();
    } else {
        $error = $result['message'];
    }
}

function renderAvatars($users, $roleImg) {
    if(empty($users)) return '';
    $html = '<div class="flex flex-wrap gap-3 mt-5">';
    foreach($users as $u) {
        $fname    = htmlspecialchars($u['first_name']);
        $lname    = htmlspecialchars($u['last_name']);
        $initials = strtoupper(substr($u['first_name'],0,1).substr($u['last_name'],0,1));
        static $aid = 0; $aid++;
        $img = htmlspecialchars($roleImg);
        $html .= '<div class="flex flex-col items-center gap-1.5 user-avatar-wrap">';
        $html .= '<div class="w-14 h-14 rounded-2xl overflow-hidden shadow-md relative">';
        $html .= '<img src="'.$img.'" alt="'.$fname.'"
                       id="avimg-'.$aid.'"
                       class="w-full h-full object-cover absolute inset-0"
                       onerror="document.getElementById(\'avimg-'.$aid.'\').style.display=\'none\';document.getElementById(\'avfb-'.$aid.'\').style.display=\'flex\';">';
        $html .= '<div id="avfb-'.$aid.'" class="absolute inset-0 items-center justify-center bg-white/25 text-white font-bold rounded-2xl" style="display:none;font-size:1.1rem">'.$initials.'</div>';
        $html .= '</div>';
        $html .= '<span class="text-white/80 font-medium t-base">'.$fname.'</span>';
        $html .= '</div>';
    }
    $html .= '</div>';
    return $html;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Archers Contact Solutions</title>
<script src="https://cdn.tailwindcss.com"></script>
<link href="https://fonts.googleapis.com/css2?family=Sora:wght@300;400;500;600;700;800&family=DM+Sans:ital,wght@0,300;0,400;0,500;0,600;1,400&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="icon" href="https://archerscontactsolutions.com/wp-content/uploads/2025/06/acs-site-icon-150x150.png">
<style>
:root{--gd:#0A3B2E;--gm:#1B5E3F;--ga:#1e7b4b;--gl:#2e8b57;}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
html{scroll-behavior:smooth;}
body{font-family:'DM Sans',sans-serif;background:#fff;color:#1a1a2e;overflow-x:hidden;}
h1,h2,h3,h4,.sora{font-family:'Sora',sans-serif;}
.t-base{font-size:1rem;line-height:1.6;}
.t-lg{font-size:1.125rem;line-height:1.65;}
.t-xl{font-size:1.25rem;line-height:1.7;}

/* scroll bar */
#scroll-bar{position:fixed;top:0;left:0;height:3px;width:0%;background:linear-gradient(90deg,#22c55e,#16a34a);z-index:300;transition:width .08s linear;}

/* navbar */
#navbar{position:fixed;top:0;left:0;right:0;z-index:100;height:72px;transition:background .4s,box-shadow .4s,backdrop-filter .4s;}
#navbar.scrolled{background:rgba(255,255,255,.96);box-shadow:0 2px 32px rgba(0,0,0,.08);backdrop-filter:blur(20px);}
#navbar .nav-link{color:rgba(255,255,255,.85);font-size:1.05rem;transition:color .25s,background .25s;}
#navbar.scrolled .nav-link{color:#374151;}
#navbar .nav-link:hover{color:#fff;background:rgba(255,255,255,.12);border-radius:.6rem;}
#navbar.scrolled .nav-link:hover{color:var(--ga);background:#f0fdf4;}
#navbar .nav-link.active-nav{color:#fff;background:rgba(255,255,255,.18);border-radius:.6rem;font-weight:700;}
#navbar.scrolled .nav-link.active-nav{color:var(--ga);background:#f0fdf4;font-weight:700;}
#nav-login-btn{background:rgba(255,255,255,.15);border:1.5px solid rgba(255,255,255,.4);color:#fff;transition:all .3s;}
#navbar.scrolled #nav-login-btn{background:linear-gradient(135deg,var(--ga),var(--gl));border-color:transparent;box-shadow:0 4px 16px rgba(30,123,75,.3);}

/* section backgrounds */
.sec-hero{background:linear-gradient(135deg,#061510 0%,var(--gd) 40%,var(--gm) 75%,#1a6b45 100%);}
.sec-light{background:#f0fdf4;}
.sec-white{background:#ffffff;}
.sec-slate{background:#f8fafc;}
.sec-dark{background:linear-gradient(135deg,#0a1628,#0d2b1f);}
.sec-cream{background:#fffdf7;}

/* reveal */
[data-reveal]{opacity:0;will-change:opacity,transform;transition:opacity .75s cubic-bezier(.22,1,.36,1),transform .75s cubic-bezier(.22,1,.36,1);}
[data-reveal="up"]{transform:translateY(36px);}
[data-reveal="down"]{transform:translateY(-36px);}
[data-reveal="left"]{transform:translateX(-48px);}
[data-reveal="right"]{transform:translateX(48px);}
[data-reveal="scale"]{transform:scale(.92);}
[data-reveal].visible{opacity:1;transform:none;}
[data-reveal].exit-down{opacity:0;transform:translateY(36px);transition:opacity .4s,transform .4s;}
[data-reveal].exit-up{opacity:0;transform:translateY(-36px);transition:opacity .4s,transform .4s;}
[data-delay="1"]{transition-delay:.1s;}[data-delay="2"]{transition-delay:.2s;}[data-delay="3"]{transition-delay:.3s;}
[data-delay="4"]{transition-delay:.4s;}[data-delay="5"]{transition-delay:.5s;}[data-delay="6"]{transition-delay:.6s;}
section{overflow:hidden;}

/* about cards */
.about-card{border-radius:2rem;overflow:hidden;transition:transform .35s cubic-bezier(.22,1,.36,1),box-shadow .35s;}
.about-card:hover{transform:translateY(-8px);box-shadow:0 32px 64px rgba(10,59,46,.14);}
.user-avatar-wrap{transition:transform .2s;}
.user-avatar-wrap:hover{transform:translateY(-4px);}

/* FAQ */
.faq-answer{max-height:0;overflow:hidden;transition:max-height .4s cubic-bezier(.22,1,.36,1);}
.faq-answer.open{max-height:400px;}
.faq-icon{transition:transform .3s;}
.faq-icon.open{transform:rotate(45deg);}

/* ═══════════════════════════════════════
   GUIDE — 3-COLUMN LAYOUT
   sidebar | steps | image preview
════════════════════════════════════════ */
.guide-section-inner{
  position:sticky;
  top:84px;
  z-index:10;
}
.guide-shell{
  display:grid;
  grid-template-columns:220px 1fr 420px;
  gap:0;
  background:#fff;
  border-radius:2rem;
  border:1.5px solid #e2e8f0;
  box-shadow:0 8px 48px rgba(10,59,46,.08);
  overflow:hidden;
  height:82vh;
  max-height:82vh;
}
@media(max-width:1200px){
  .guide-shell{grid-template-columns:200px 1fr 340px;}
}
@media(max-width:900px){
  .guide-shell{
    grid-template-columns:1fr;
    grid-template-rows:auto 1fr auto;
    height:auto;max-height:none;
  }
  .guide-img-panel{min-height:300px;}
  .guide-section-inner{position:static;}
}

/* Sidebar */
.guide-sidebar{
  background:#f8faf9;
  border-right:1.5px solid #e2e8f0;
  display:flex;
  flex-direction:column;
  overflow-y:auto;
}
.guide-sidebar::-webkit-scrollbar{width:4px;}
.guide-sidebar::-webkit-scrollbar-thumb{background:#d1fae5;border-radius:4px;}

.g-section-label{
  padding:18px 18px 8px;
  font-size:1rem;
  font-weight:800;
  letter-spacing:.12em;
  text-transform:uppercase;
  color:#94a3b8;
  font-family:'Sora',sans-serif;
}
.g-divider{height:1px;background:#e2e8f0;margin:8px 14px;}

.g-tab{
  display:flex;
  align-items:center;
  gap:10px;
  padding:11px 16px;
  margin:2px 8px;
  border-radius:.9rem;
  cursor:pointer;
  font-size:1rem;
  font-weight:500;
  color:#4b5563;
  transition:all .2s;
  border:none;
  background:transparent;
  text-align:left;
  width:calc(100% - 16px);
}
.g-tab:hover{background:#ecfdf5;color:var(--ga);}
.g-tab.active{
  background:linear-gradient(135deg,var(--ga),var(--gl));
  color:#fff;
  font-weight:700;
  box-shadow:0 4px 16px rgba(30,123,75,.25);
}
.g-tab .g-tab-icon{
  width:28px;height:28px;border-radius:.55rem;
  background:rgba(0,0,0,.06);
  display:flex;align-items:center;justify-content:center;
  font-size:1rem;flex-shrink:0;
}
.g-tab.active .g-tab-icon{background:rgba(255,255,255,.2);}

/* Steps column */
.guide-steps{
  overflow-y:auto;
  padding:32px 28px;
  background:#fff;
  border-right:1.5px solid #e2e8f0;
}
.guide-steps::-webkit-scrollbar{width:5px;}
.guide-steps::-webkit-scrollbar-track{background:#f1f5f9;border-radius:4px;}
.guide-steps::-webkit-scrollbar-thumb{background:#bbf7d0;border-radius:4px;}
.guide-steps::-webkit-scrollbar-thumb:hover{background:#4ade80;}

.guide-panel{display:none;}
.guide-panel.active{display:block;}

.g-panel-header{margin-bottom:24px;padding-bottom:20px;border-bottom:1.5px solid #f1f5f9;}
.g-panel-icon{
  width:48px;height:48px;border-radius:14px;
  background:linear-gradient(135deg,var(--ga),var(--gl));
  display:flex;align-items:center;justify-content:center;
  color:#fff;font-size:1.3rem;flex-shrink:0;
  box-shadow:0 4px 16px rgba(30,123,75,.3);
}

.step-item{
  display:flex;gap:14px;align-items:flex-start;
  padding:14px 16px;
  border-radius:1rem;
  cursor:pointer;
  transition:background .18s,box-shadow .18s;
  border:1.5px solid transparent;
  margin-bottom:6px;
}
.step-item:hover{background:#f0fdf4;border-color:#bbf7d0;}
.step-item.active-step{background:#ecfdf5;border-color:var(--ga);box-shadow:0 2px 12px rgba(30,123,75,.1);}
.step-badge{
  width:32px;height:32px;border-radius:10px;
  background:linear-gradient(135deg,var(--ga),var(--gl));
  color:#fff;font-family:'Sora',sans-serif;font-weight:700;
  display:flex;align-items:center;justify-content:center;
  font-size:1rem;flex-shrink:0;
}
.step-item:not(.active-step) .step-badge{background:#e2e8f0;color:#64748b;}
.step-item.active-step .step-badge{background:linear-gradient(135deg,var(--ga),var(--gl));color:#fff;}
.step-text{font-size:1rem;line-height:1.55;color:#374151;padding-top:5px;}
.step-item.active-step .step-text{color:#1a1a1a;font-weight:600;}

.note-box{background:#fffbeb;border-left:4px solid #f59e0b;border-radius:1rem;padding:18px 20px;margin-top:20px;}
.cred-box{background:#f0fdf4;border:1.5px solid #bbf7d0;font-family:'Courier New',monospace;border-radius:.75rem;padding:16px 20px;margin-top:10px;}
.flow-wrap{display:flex;flex-wrap:wrap;align-items:center;gap:8px;}

/* Image preview panel */
.guide-img-panel{
  background:#0f1c17;
  display:flex;
  flex-direction:column;
  position:relative;
  overflow:hidden;
}
.img-panel-header{
  padding:14px 16px 14px 20px;
  border-bottom:1px solid rgba(255,255,255,.08);
  display:flex;align-items:center;gap:10px;flex-shrink:0;
  justify-content:flex-start;
}
.img-panel-title{
  color:rgba(255,255,255,.75);
  font-size:1rem;font-weight:700;
  letter-spacing:.06em;text-transform:uppercase;
  font-family:'Sora',sans-serif;
}
.img-panel-dots{display:flex;gap:6px;}
.dot{width:10px;height:10px;border-radius:50%;}

.img-display-area{
  flex:1;
  display:flex;
  flex-direction:column;
  align-items:center;
  justify-content:center;
  padding:20px;
  position:relative;
  overflow:hidden;
}
.img-display-area img{
  max-width:100%;
  max-height:100%;
  width:auto;
  height:auto;
  object-fit:contain;
  border-radius:10px;
  box-shadow:0 8px 40px rgba(0,0,0,.5);
  display:block;
  transition:opacity .25s ease;
}
.img-empty-state{
  display:flex;flex-direction:column;align-items:center;justify-content:center;
  gap:12px;opacity:.3;text-align:center;
}
.img-empty-state i{font-size:3rem;color:#4ade80;}
.img-empty-state p{color:#fff;font-size:1rem;}

.img-panel-footer{
  padding:14px 20px;
  border-top:1px solid rgba(255,255,255,.08);
  display:flex;align-items:center;justify-content:space-between;flex-shrink:0;
}
.img-step-label{
  color:rgba(255,255,255,.5);
  font-size:1rem;
  font-family:'DM Sans',sans-serif;
}
.img-fullscreen-btn{
  display:flex;align-items:center;gap:7px;
  padding:8px 14px;border-radius:.65rem;
  background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.15);
  color:rgba(255,255,255,.8);font-size:1rem;font-weight:600;
  cursor:pointer;transition:background .2s;
  font-family:'DM Sans',sans-serif;
}
.img-fullscreen-btn:hover{background:rgba(255,255,255,.2);color:#fff;}
.img-fullscreen-btn i{font-size:1rem;}

/* Fullscreen lightbox */
#img-lightbox{
  position:fixed;inset:0;z-index:9999;
  background:rgba(0,0,0,.97);
  backdrop-filter:blur(16px);
  display:none;flex-direction:column;
  align-items:center;justify-content:center;
}
#img-lightbox.open{display:flex;animation:lbIn .22s cubic-bezier(.22,1,.36,1);}
@keyframes lbIn{from{opacity:0;}to{opacity:1;}}

#lb-img-wrap{
  position:relative;
  max-width:90vw;max-height:84vh;
  overflow:hidden;border-radius:1rem;
  box-shadow:0 40px 120px rgba(0,0,0,.7);
  cursor:grab;touch-action:none;
}
#lb-img-wrap:active{cursor:grabbing;}
#lb-img{
  display:block;max-width:90vw;max-height:84vh;
  width:auto;height:auto;object-fit:contain;
  user-select:none;pointer-events:none;
  transform-origin:center center;
  transition:transform .18s ease;
}
#lb-toolbar{
  position:fixed;top:16px;right:16px;
  display:flex;gap:8px;z-index:10001;
}
.lb-btn{
  width:42px;height:42px;border-radius:12px;
  background:rgba(255,255,255,.1);
  border:1px solid rgba(255,255,255,.18);
  color:#fff;font-size:1rem;
  display:flex;align-items:center;justify-content:center;
  cursor:pointer;transition:background .2s;
  font-family:inherit;
}
.lb-btn:hover{background:rgba(255,255,255,.22);}
#lb-caption{
  position:fixed;bottom:20px;left:50%;transform:translateX(-50%);
  background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.12);
  color:rgba(255,255,255,.7);padding:7px 18px;border-radius:999px;
  font-size:1rem;font-family:'DM Sans',sans-serif;white-space:nowrap;
  backdrop-filter:blur(8px);pointer-events:none;
}
#lb-zoom-level{
  position:fixed;top:20px;left:20px;
  color:rgba(255,255,255,.4);font-size:1rem;
  font-family:'DM Sans',sans-serif;pointer-events:none;
}

/* hero float */
@keyframes floatImg{0%,100%{transform:translateY(0) rotate(.5deg);}50%{transform:translateY(-18px) rotate(-.5deg);}}
.hero-float{animation:floatImg 6s ease-in-out infinite;}
.orb{position:absolute;border-radius:50%;pointer-events:none;will-change:transform;}

/* testimonial cards */
.tcard{border-radius:1.75rem;transition:transform .35s cubic-bezier(.22,1,.36,1),box-shadow .35s;}
.tcard:hover{transform:translateY(-10px);box-shadow:0 40px 80px rgba(10,59,46,.2);}

/* marquee */
.marquee-track{display:flex;gap:2rem;animation:marquee 30s linear infinite;white-space:nowrap;}
@keyframes marquee{from{transform:translateX(0)}to{transform:translateX(-50%)}}

/* modal */
.modal-overlay{backdrop-filter:blur(12px);background:rgba(5,18,12,.75);}
@keyframes popIn{from{transform:scale(.9) translateY(32px);opacity:0;}to{transform:scale(1) translateY(0);opacity:1;}}

/* professional login modal */
.login-modal-box{
  animation:popIn .35s cubic-bezier(.22,1,.36,1);
  width:100%;max-width:480px;
  display:grid;grid-template-columns:1fr;
  border-radius:2rem;overflow:hidden;
  box-shadow:0 40px 120px rgba(0,0,0,.6),0 0 0 1px rgba(255,255,255,.05);
  max-height:95vh;
  position:relative;
}
@media(max-width:700px){
  .login-modal-box{max-width:95vw;}
}

/* Left branding panel */
.login-modal-left{
  background:linear-gradient(155deg,#061510 0%,#0A3B2E 45%,#1B5E3F 80%,#1e7b4b 100%);
  padding:48px 40px;
  display:flex;flex-direction:column;justify-content:space-between;
  position:relative;overflow:hidden;
}
.login-modal-left::before{
  content:'';position:absolute;top:-80px;right:-80px;
  width:320px;height:320px;border-radius:50%;
  background:radial-gradient(circle,rgba(34,197,94,.15),transparent 70%);
  pointer-events:none;
}
.login-modal-left::after{
  content:'';position:absolute;bottom:-60px;left:-60px;
  width:240px;height:240px;border-radius:50%;
  background:radial-gradient(circle,rgba(16,185,129,.1),transparent 70%);
  pointer-events:none;
}

/* Right form panel */
.login-modal-right{
  background:#ffffff;
  padding:48px 44px;
  display:flex;flex-direction:column;justify-content:center;
  overflow-y:auto;
}

/* Input style upgrade */
.login-input{
  width:100%;padding:14px 18px;
  background:#f8faf9;
  border:2px solid #e2e8f0;
  border-radius:14px;
  font-size:1.05rem;
  font-family:'DM Sans',sans-serif;
  color:#1a1a2e;
  transition:border-color .2s,box-shadow .2s,background .2s;
  outline:none;
}
.login-input:focus{
  border-color:var(--ga);
  box-shadow:0 0 0 4px rgba(30,123,75,.1);
  background:#fff;
}
.login-input::placeholder{color:#a0aec0;}
.login-label{
  display:block;
  font-size:1rem;font-weight:700;
  color:#374151;margin-bottom:8px;
  letter-spacing:.04em;text-transform:uppercase;
  font-family:'Sora',sans-serif;
}
.input-icon-wrap{position:relative;}
.input-icon-wrap .input-icon{
  position:absolute;left:16px;top:50%;transform:translateY(-50%);
  color:#94a3b8;font-size:1.05rem;pointer-events:none;
}
.input-icon-wrap .login-input{padding-left:46px;}
.pw-toggle{
  position:absolute;right:16px;top:50%;transform:translateY(-50%);
  color:#94a3b8;cursor:pointer;font-size:1.05rem;
  transition:color .2s;background:none;border:none;padding:0;
}
.pw-toggle:hover{color:var(--ga);}

/* pulse */
.pulse-dot::before{content:'';display:inline-block;width:8px;height:8px;background:#4ade80;border-radius:50%;margin-right:8px;animation:pulse 1.8s infinite;}
@keyframes pulse{0%,100%{opacity:1;transform:scale(1)}50%{opacity:.5;transform:scale(1.5)}}

/* mag btn */
.mag-btn{transition:transform .2s cubic-bezier(.22,1,.36,1),box-shadow .2s;}
.mag-btn:hover{transform:scale(1.05);}
.mag-btn:active{transform:scale(.97);}

.footer-bg{background:linear-gradient(135deg,#061510,var(--gd));}

/* Floating modal close button */
#modal-close-btn{
  position:absolute;top:-18px;right:-18px;
  width:48px;height:48px;border-radius:50%;
  background:#fff;
  border:2.5px solid var(--ga);
  color:var(--ga);
  display:flex;align-items:center;justify-content:center;
  cursor:pointer;
  box-shadow:0 4px 20px rgba(30,123,75,.25);
  transition:background .25s,color .25s,transform .3s cubic-bezier(.22,1,.36,1),box-shadow .25s;
  z-index:10;
}
#modal-close-btn:hover{
  background:var(--ga);
  color:#fff;
  transform:rotate(90deg) scale(1.15);
  box-shadow:0 8px 32px rgba(30,123,75,.45);
}
#modal-close-btn:active{
  transform:rotate(90deg) scale(.95);
}
</style>
</head>
<body>

<div id="scroll-bar"></div>

<!-- ═══════════════ NAVBAR ═══════════════ -->
<nav id="navbar" class="h-[72px]">
  <div class="max-w-7xl mx-auto px-6 lg:px-12 h-full flex items-center justify-between">
    <a href="#home" class="flex items-center flex-shrink-0">
      <img src="./assets/uploads/img/archers-logo.png" alt="ACS" id="nav-logo"
           class="h-20 w-auto object-contain" style="filter:brightness(0) invert(1)"
           onerror="this.style.display='none'">
    </a>
    <div class="hidden lg:flex items-center gap-1">
      <a href="#home"         data-section="home"         class="nav-link px-4 py-2 rounded-lg font-medium">Home</a>
      <a href="#about"        data-section="about"        class="nav-link px-4 py-2 rounded-lg font-medium">About</a>
      <a href="#faq"          data-section="faq"          class="nav-link px-4 py-2 rounded-lg font-medium">FAQ's</a>
      <a href="#guide"        data-section="guide"        class="nav-link px-4 py-2 rounded-lg font-medium">Guide</a>
      <a href="#testimonials" data-section="testimonials" class="nav-link px-4 py-2 rounded-lg font-medium">Testimonials</a>
      <a href="#contact"      data-section="contact"      class="nav-link px-4 py-2 rounded-lg font-medium">Contact</a>
    </div>
    <button id="nav-login-btn" onclick="openModal()"
            class="hidden lg:flex items-center gap-2 px-5 py-2.5 rounded-xl t-base font-semibold mag-btn">
      <i class="fas fa-sign-in-alt"></i> Login
    </button>
    <button id="hamburger" onclick="toggleMobileMenu()" class="lg:hidden p-2 rounded-lg" style="color:rgba(255,255,255,.9)">
      <i class="fas fa-bars text-xl"></i>
    </button>
  </div>
  <div id="mobile-menu" class="lg:hidden hidden bg-white rounded-2xl shadow-2xl border border-gray-100 mx-4 mt-1">
    <div class="p-4 flex flex-col gap-1">
      <a href="#home"         onclick="closeMobileMenu()" class="px-4 py-3 rounded-xl t-lg font-medium text-gray-700 hover:bg-green-50 hover:text-green-700 transition-all"><i class="fas fa-home w-5 mr-2 text-green-600"></i>Home</a>
      <a href="#about"        onclick="closeMobileMenu()" class="px-4 py-3 rounded-xl t-lg font-medium text-gray-700 hover:bg-green-50 hover:text-green-700 transition-all"><i class="fas fa-users w-5 mr-2 text-green-600"></i>About</a>
      <a href="#faq"          onclick="closeMobileMenu()" class="px-4 py-3 rounded-xl t-lg font-medium text-gray-700 hover:bg-green-50 hover:text-green-700 transition-all"><i class="fas fa-question-circle w-5 mr-2 text-green-600"></i>FAQ's</a>
      <a href="#guide"        onclick="closeMobileMenu()" class="px-4 py-3 rounded-xl t-lg font-medium text-gray-700 hover:bg-green-50 hover:text-green-700 transition-all"><i class="fas fa-book w-5 mr-2 text-green-600"></i>Guide</a>
      <a href="#testimonials" onclick="closeMobileMenu()" class="px-4 py-3 rounded-xl t-lg font-medium text-gray-700 hover:bg-green-50 hover:text-green-700 transition-all"><i class="fas fa-star w-5 mr-2 text-green-600"></i>Testimonials</a>
      <a href="#contact"      onclick="closeMobileMenu()" class="px-4 py-3 rounded-xl t-lg font-medium text-gray-700 hover:bg-green-50 hover:text-green-700 transition-all"><i class="fas fa-envelope w-5 mr-2 text-green-600"></i>Contact</a>
      <div class="pt-2 border-t border-gray-100 mt-1">
        <button onclick="openModal();closeMobileMenu();" class="w-full px-4 py-3 rounded-xl t-lg font-semibold text-white" style="background:linear-gradient(135deg,var(--ga),var(--gl))">
          <i class="fas fa-sign-in-alt mr-2"></i>Login
        </button>
      </div>
    </div>
  </div>
</nav>


<!-- ═══════════════ HERO ═══════════════ -->
<section id="home" class="sec-hero min-h-screen flex items-center relative overflow-hidden">
  <div class="orb" id="orb1" style="width:500px;height:500px;top:-120px;right:-120px;background:radial-gradient(circle,rgba(34,197,94,.12),transparent 70%)"></div>
  <div class="orb" id="orb2" style="width:400px;height:400px;bottom:-80px;left:-80px;background:radial-gradient(circle,rgba(16,185,129,.1),transparent 70%)"></div>
  <div class="orb" id="orb3" style="width:260px;height:260px;top:40%;left:46%;background:radial-gradient(circle,rgba(255,255,255,.05),transparent 70%)"></div>

  <div class="max-w-7xl mx-auto px-6 lg:px-12 w-full pt-28 pb-20 grid grid-cols-1 lg:grid-cols-2 gap-16 items-center relative z-10">
    <div>
      <div class="inline-flex items-center gap-2 px-4 py-2 rounded-full bg-white/10 border border-white/20 mb-7" data-reveal="down">
        <span class="pulse-dot text-white/90 t-base font-semibold tracking-widest uppercase">Portal Active</span>
      </div>
      <h1 class="text-5xl md:text-6xl xl:text-7xl font-bold text-white leading-[1.05] mb-6 sora" data-reveal="up" data-delay="1">
        Archers<br><span style="color:#86efac">Contact</span><br>Solutions
      </h1>
      <p class="text-white/75 t-xl leading-relaxed mb-9 max-w-lg" data-reveal="up" data-delay="2">
        A trusted New Jersey-based virtual assistant company. Professional, office-based VAs from the Philippines — consistency, accountability, and seamless operations delivered.
      </p>
      <div class="flex flex-wrap gap-4" data-reveal="up" data-delay="3">
        <button onclick="openModal()" class="mag-btn px-8 py-4 rounded-2xl t-xl font-bold text-white"
                style="background:linear-gradient(135deg,#22c55e,#16a34a);box-shadow:0 12px 32px rgba(34,197,94,.4)">
          <i class="fas fa-sign-in-alt mr-2"></i>Access Portal
        </button>
        <a href="#about" class="mag-btn px-8 py-4 rounded-2xl t-xl font-semibold text-white border border-white/30 hover:bg-white/10 transition-all">
          Learn More <i class="fas fa-arrow-down ml-2"></i>
        </a>
      </div>
      <div class="mt-12 grid grid-cols-3 gap-4" data-reveal="up" data-delay="4">
        <div class="bg-white/8 border border-white/15 rounded-2xl p-5 text-center">
          <div class="text-4xl font-bold text-white sora"><?php echo $vas; ?>+</div>
          <div class="text-white/60 t-base mt-1">Virtual Assistants</div>
        </div>
        <div class="bg-white/8 border border-white/15 rounded-2xl p-5 text-center">
          <div class="text-4xl font-bold text-white sora"><?php echo $team_leaders; ?>+</div>
          <div class="text-white/60 t-base mt-1">Team Leaders</div>
        </div>
        <div class="bg-white/8 border border-white/15 rounded-2xl p-5 text-center">
          <div class="text-4xl font-bold text-white sora">3+</div>
          <div class="text-white/60 t-base mt-1">Years Running</div>
        </div>
      </div>
    </div>

    <div class="hidden lg:flex justify-center items-center" data-reveal="right" data-delay="2">
      <div class="relative">
        <img src="./assets/uploads/img/banner.png" alt="ACS Team"
             class="hero-float w-[420px] h-[480px] object-cover rounded-3xl shadow-2xl"
             onerror="this.onerror=null;this.src='./assets/uploads/img/hero.jpg';" id="hero-img">
        <div class="absolute -bottom-5 -left-8 bg-white rounded-2xl shadow-2xl px-5 py-3.5 flex items-center gap-3 z-20">
          <div class="w-10 h-10 rounded-xl bg-green-100 flex items-center justify-center flex-shrink-0">
            <i class="fas fa-shield-alt text-green-600"></i>
          </div>
          <div>
            <div class="t-base font-bold text-gray-900">Secure Portal</div>
            <div class="t-base text-gray-400">Role-based access</div>
          </div>
        </div>
        <div class="absolute -top-5 -right-8 bg-white rounded-2xl shadow-2xl px-5 py-3.5 flex items-center gap-3 z-20">
          <div class="w-10 h-10 rounded-xl bg-blue-100 flex items-center justify-center flex-shrink-0">
            <i class="fas fa-users text-blue-600"></i>
          </div>
          <div>
            <div class="t-base font-bold text-gray-900"><?php echo $total_staff; ?>+ Staff</div>
            <div class="t-base text-gray-400">Active members</div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <a href="#about" class="absolute bottom-8 left-1/2 -translate-x-1/2 text-white/40 hover:text-white transition-all animate-bounce z-10">
    <i class="fas fa-chevron-down text-2xl"></i>
  </a>
</section>


<!-- ═══════════════ ABOUT ═══════════════ -->
<section id="about" class="pt-10 pb-28 sec-light">
  <div class="max-w-7xl mx-auto px-6 lg:px-12">
    <div class="text-center mb-20" data-reveal="up">
      <span class="inline-block px-4 py-2 t-base font-bold uppercase tracking-widest rounded-full text-green-700 bg-green-200 mb-4">Our Team</span>
      <h2 class="text-4xl md:text-5xl font-bold sora text-gray-900">The People Behind ACS</h2>
      <p class="text-gray-500 mt-3 max-w-xl mx-auto t-xl">Each role carries specific responsibilities in managing IT assets, monitoring attendance, and keeping operations running efficiently.</p>
    </div>

    <?php
    $roles_cfg = [
      ['IT Admin','IT Administrator',
       'The IT Administrator holds the highest level of access in the system. They are responsible for overall system management, asset oversight, and controlling permissions for IT Support.',
       $it_admins,'fa-user-shield','from-violet-600','to-purple-800','bg-violet-100 text-violet-700','text-violet-700 bg-violet-50',
       'System · Security · Control',
       $admin_users,true,'../../assets/uploads/img/roles/ITAdmin.jpg','#f5f3ff'
      ],
      ['IT Support','IT Support Team',
       'IT Support manages and maintains all IT equipment within the organization. Their access level and permissions are configured and controlled by the IT Administrator.',
       $it_support,'fa-headset','from-blue-600','to-cyan-700','bg-blue-100 text-blue-700','text-blue-700 bg-blue-50',
       'Help · Resolve · Maintain',
       $support_users,false,'../../assets/uploads/img/roles/ITSupport.jpg','#f0f9ff'
      ],
      ['Virtual Assistant','Virtual Assistants',
       'Virtual Assistants are the heart of ACS operations. They use the system to monitor their assigned equipment and keep track of their own attendance records and history.',
       $vas,'fa-laptop','from-emerald-600','to-green-800','bg-green-100 text-green-700','text-green-700 bg-green-50',
       'Dedicated · Professional · Remote',
       $va_users,true,'../../assets/uploads/img/roles/VA.jpg','#f0fdf4'
      ],
      ['Team Leader','Team Leaders',
       'Team Leaders oversee the attendance and day-to-day activity of their assigned team members, coordinating with HR on any attendance concerns that arise.',
       $team_leaders,'fa-user-tie','from-orange-500','to-amber-700','bg-orange-100 text-orange-700','text-orange-700 bg-orange-50',
       'Lead · Coordinate · Perform',
       $tl_users,false,'../../assets/uploads/img/roles/TeamLeader.jpg','#fff7ed'
      ],
      ['Human Resources','Human Resources',
       'The HR department manages employee attendance and all workforce records within the system. They work closely with Payroll to ensure attendance data is accurate and up to date.',
       $hr_staff,'fa-heart','from-rose-500','to-pink-700','bg-pink-100 text-pink-700','text-pink-700 bg-pink-50',
       'People · Culture · Compliance',
       $hr_users,true,'../../assets/uploads/img/roles/HR.jpg','#fff1f2'
      ],
      ['Payroll','Payroll Department',
       'The Payroll Department uses attendance data from the system to calculate accurate salaries and compensation, ensuring every employee is paid correctly and on time.',
       $payroll_staff,'fa-money-check-alt','from-teal-600','to-cyan-800','bg-teal-100 text-teal-700','text-teal-700 bg-teal-50',
       'Accurate · Timely · Trusted',
       $pay_users,false,'../../assets/uploads/img/roles/Payroll.jpg','#f0fdfa'
      ],
    ];

    foreach($roles_cfg as $r):
      [$label,$title,$desc,$count,$icon,$gfrom,$gto,$badge,$cnt,$sub,$users,$imgRight,$roleImg,$bg] = $r;
    ?>
    <div class="about-card mb-10 grid grid-cols-1 md:grid-cols-2 shadow-sm border border-gray-100" style="background:<?php echo $bg; ?>">
      <div class="p-8 lg:p-12 flex flex-col justify-center <?php echo $imgRight?'':'order-1 md:order-2'; ?>" data-reveal="<?php echo $imgRight?'left':'right'; ?>">
        <span class="inline-flex items-center gap-2 px-3 py-2 rounded-full t-base font-bold <?php echo $badge; ?> mb-4 w-fit">
          <i class="fas <?php echo $icon; ?>"></i> <?php echo $label; ?>
        </span>
        <h3 class="text-2xl font-bold sora text-gray-900 mb-3"><?php echo $title; ?></h3>
        <p class="text-gray-500 t-lg leading-relaxed mb-5"><?php echo $desc; ?></p>
        
        <div class="inline-flex items-center gap-3 px-5 py-3 <?php echo $cnt; ?> rounded-2xl w-fit">
          <span class="text-3xl font-bold sora"><?php echo $count; ?>+</span>
          <span class="t-lg font-semibold"><?php echo $label; ?></span>
        </div>
        <?php echo renderAvatars($users, $roleImg); ?>
      </div>
      <div class="bg-gradient-to-br <?php echo $gfrom; ?> <?php echo $gto; ?> flex items-center justify-center min-h-64 p-10 relative overflow-hidden <?php echo $imgRight?'order-1 md:order-2':'order-2 md:order-1'; ?>" data-reveal="<?php echo $imgRight?'right':'left'; ?>">
        <img src="../../assets/uploads/img/roles/<?php echo strtolower(str_replace([' ','_'],'',$label)); ?>.jpg"
             alt="<?php echo $label; ?>"
             class="absolute inset-0 w-full h-full object-cover opacity-20 mix-blend-luminosity"
             onerror="this.style.display='none'">
        <div class="text-center relative z-10">
          <div class="w-28 h-28 mx-auto rounded-3xl bg-white/20 flex items-center justify-center mb-5 shadow-2xl">
            <i class="fas <?php echo $icon; ?> text-white" style="font-size:3rem"></i>
          </div>
          <div class="text-white sora font-bold t-xl"><?php echo $label; ?></div>
          <div class="text-white/70 t-lg mt-1"><?php echo $sub; ?></div>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</section>


<!-- ═══════════════ FAQ ═══════════════ -->
<section id="faq" class="pt-10 pb-28 sec-dark relative overflow-hidden">
  <div class="absolute top-0 right-0 w-96 h-96 rounded-full opacity-5" style="background:radial-gradient(circle,#22c55e,transparent);transform:translate(30%,-30%)"></div>
  <div class="absolute bottom-0 left-0 w-80 h-80 rounded-full opacity-5" style="background:radial-gradient(circle,#16a34a,transparent);transform:translate(-30%,30%)"></div>
  <div class="max-w-4xl mx-auto px-6 lg:px-12 relative z-10">
    <div class="text-center mb-16" data-reveal="up">
      <span class="inline-block px-4 py-2 t-base font-bold uppercase tracking-widest rounded-full text-green-400 bg-green-900/50 mb-4">FAQ's</span>
      <h2 class="text-4xl md:text-5xl font-bold sora text-white">Common Questions</h2>
      <p class="text-white/50 mt-3 t-xl">Everything you need to know about the ACS admin portal.</p>
    </div>
    <div class="space-y-3">
      <?php
      $faqs=[
        ["Who can log in to this portal?","Only authorized ACS personnel with assigned roles can access the portal — including IT Admins, IT Support, Virtual Assistants, Team Leaders, Human Resources, and Payroll staff."],
        ["I forgot my password. What should I do?","Please reach out to your IT Admin or IT Support team. They are able to reset credentials and restore your access quickly."],
        ["What should I do if I encounter a technical issue?","Contact IT Support immediately via the internal channel or email admin@archerscontactsolutions.com. Describe the issue as clearly as possible."],
        ["Can I access the portal from outside the office?","Remote access may be available depending on your role and permissions. Confirm with IT Admin if VPN or other secure access methods are required."],
        ["What roles are available in the system?","The portal supports: IT Admin, IT Support, Virtual Assistant, Team Leader, Human Resources, and Payroll."],
        ["How do I get my login credentials?","Login credentials are issued during onboarding by the IT Admin or HR team. New hires should receive their credentials on Day 1."],
      ];
      foreach($faqs as $i=>$q): ?>
      <div class="border border-white/10 rounded-2xl overflow-hidden hover:border-green-500/40 transition-all" data-reveal="up" data-delay="<?php echo min($i+1,6); ?>">
        <button class="w-full text-left px-6 py-5 flex items-center justify-between gap-4 bg-white/5 hover:bg-white/8 transition-all faq-trigger" data-index="<?php echo $i; ?>">
          <span class="font-semibold text-white t-xl"><?php echo htmlspecialchars($q[0]); ?></span>
          <i class="fas fa-plus text-green-400 flex-shrink-0 faq-icon" id="faq-icon-<?php echo $i; ?>"></i>
        </button>
        <div class="faq-answer" id="faq-answer-<?php echo $i; ?>">
          <div class="px-6 pb-5 pt-2 text-white/60 t-lg leading-relaxed border-t border-white/8"><?php echo htmlspecialchars($q[1]); ?></div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>


<!-- ═══════════════ GUIDE ═══════════════ -->
<section id="guide" class="pt-10 pb-28 sec-cream">
  <div class="max-w-[1400px] mx-auto px-6 lg:px-12">

    <div class="text-center mb-10" data-reveal="up">
      <span class="inline-block px-4 py-2 t-base font-bold uppercase tracking-widest rounded-full text-green-700 bg-green-100 mb-3">IT Guides</span>
      <h2 class="text-4xl md:text-5xl font-bold sora text-gray-900">Setup & Installation</h2>
      <p class="text-gray-500 mt-2 t-xl">Step-by-step guides for Line 2, VoIP setup, and Windows IT fixes. Click any step to preview its screenshot.</p>
    </div>

    <!-- 3-column shell — sticky with own scroll -->
    <div class="guide-section-inner" data-reveal="up" data-delay="1">
    <div class="guide-shell">
      <!-- ── COL 1: SIDEBAR ── -->
      <aside class="guide-sidebar">
        <div class="pt-5 pb-2">
          <div class="g-section-label">Line 2</div>
        </div>
        <button class="g-tab active" onclick="switchGuide('line2-reg',this)" data-guide="line2-reg">
          <span class="g-tab-icon"><i class="fas fa-user-plus"></i></span>
          <span>Registration</span>
        </button>
        <button class="g-tab" onclick="switchGuide('line2-notlogged',this)" data-guide="line2-notlogged">
          <span class="g-tab-icon"><i class="fas fa-download"></i></span>
          <span>Not Logged In</span>
        </button>
        <div class="g-divider"></div>
        <div class="pb-2">
          <div class="g-section-label">VoIP</div>
        </div>
        <button class="g-tab" onclick="switchGuide('voip-create',this)" data-guide="voip-create">
          <span class="g-tab-icon"><i class="fas fa-network-wired"></i></span>
          <span>Creating Account</span>
        </button>
        <button class="g-tab mb-4" onclick="switchGuide('voip-install',this)" data-guide="voip-install">
          <span class="g-tab-icon"><i class="fas fa-cloud-download-alt"></i></span>
          <span>Installation</span>
        </button>
        <div class="g-divider"></div>
        <div class="pb-2">
          <div class="g-section-label">IT / Windows</div>
        </div>
        <button class="g-tab" onclick="switchGuide('it-remove-pin',this)" data-guide="it-remove-pin">
          <span class="g-tab-icon"><i class="fas fa-lock-open"></i></span>
          <span>Remove PIN</span>
        </button>
        <button class="g-tab mb-4" onclick="switchGuide('it-remove-password',this)" data-guide="it-remove-password">
          <span class="g-tab-icon"><i class="fas fa-key"></i></span>
          <span>Remove Password</span>
        </button>
      </aside>

      <!-- ── COL 2: STEPS ── -->
      <div class="guide-steps" id="guide-steps-col">

        <!-- LINE 2: REGISTRATION -->
        <div class="guide-panel active" id="gp-line2-reg">
          <div class="g-panel-header">
            <div class="flex items-center gap-3 mb-3">
              <div class="g-panel-icon"><i class="fas fa-phone"></i></div>
              <div>
                <h3 class="text-xl font-bold sora text-gray-900">Line 2 — Registration</h3>
                <p class="t-base text-gray-400 mt-0.5">Create and register a new Line 2 extension</p>
              </div>
            </div>
          </div>
          <?php
          $l2_steps = [
            ['Go to the Line 2 website.','<a href="https://line2.com" target="_blank" class="inline-flex items-center gap-2 px-3 py-1 rounded-lg text-white t-base font-bold ml-2" style="background:var(--ga)"><i class="fas fa-external-link-alt"></i> Click Here</a>','../../assets/uploads/img/guides/line2-reg-step1.jpg'],
            ['Click <strong>Login</strong>.',null,'../../assets/uploads/img/guides/line2-reg-step2.jpg'],
            ['Fill up credentials. Use the account of <strong>Gene</strong>.',null,'../../assets/uploads/img/guides/line2-reg-step3.jpg'],
            ['Click <strong>"Take me to my Dashboard"</strong> — top right corner.',null,'../../assets/uploads/img/guides/line2-reg-step4.jpg'],
            ['Navigate to <strong>Account</strong> in the sidebar. Find <strong>Extension</strong> and click it.',null,'../../assets/uploads/img/guides/line2-reg-step5.jpg'],
            ['Click <strong>"Add Extension"</strong>.',null,'../../assets/uploads/img/guides/line2-reg-step6.jpg'],
            ['Type <strong>973 Area Code</strong>, select any number, then click <strong>Next</strong>.',null,'../../assets/uploads/img/guides/line2-reg-step7.jpg'],
            ['Enter credentials, then click <strong>"Create Account"</strong>.',null,'../../assets/uploads/img/guides/line2-reg-step8.jpg'],
            ['Go back to dashboard. Navigate to <strong>"10DLC and Toll Free Number Registration"</strong>. Click <strong>"Register Now"</strong>. Find the new user and click <strong>"Register Now"</strong>.',null,'../../assets/uploads/img/guides/line2-reg-step9.jpg'],
          ];
          foreach($l2_steps as $i=>[$text,$btn,$simg]): ?>
          <div class="step-item <?php echo $i===0?'active-step':''; ?>"
               onclick="selectStep(this,'<?php echo addslashes($simg); ?>','Step <?php echo $i+1; ?>')"
               data-img="<?php echo htmlspecialchars($simg); ?>"
               data-label="Step <?php echo $i+1; ?>">
            <div class="step-badge"><?php echo $i+1; ?></div>
            <div class="step-text"><?php echo $text; ?><?php echo $btn??''; ?></div>
          </div>
          <?php endforeach; ?>
          <div class="note-box mt-6">
            <div class="font-bold text-amber-700 t-xl mb-3"><i class="fas fa-exclamation-triangle mr-2"></i>Login Credentials</div>
            <div class="cred-box">
              <div class="t-base text-gray-500 font-bold mb-1">Line 2 Account Number</div>
              <div class="text-green-700 font-bold text-2xl mb-4">9739833680</div>
              <div class="t-base text-gray-500 font-bold mb-1">Password</div>
              <div class="text-green-700 font-bold text-2xl">Mercury237!</div>
            </div>
          </div>
        </div>

        <!-- LINE 2: NOT LOGGED IN -->
        <div class="guide-panel" id="gp-line2-notlogged">
          <div class="g-panel-header">
            <div class="flex items-center gap-3 mb-3">
              <div class="g-panel-icon"><i class="fas fa-download"></i></div>
              <div>
                <h3 class="text-xl font-bold sora text-gray-900">Line 2 — Not Logged In</h3>
                <p class="t-base text-gray-400 mt-0.5">Download and install Line 2 when not signed in</p>
              </div>
            </div>
          </div>
          <?php
          $l2_notlogged_steps = [
            ['Go to the Line 2 website and log in.','<a href="https://line2.com" target="_blank" class="inline-flex items-center gap-2 px-3 py-1 rounded-lg text-white t-base font-bold ml-2" style="background:var(--ga)"><i class="fas fa-external-link-alt"></i> Click Here</a>','./assets/uploads/img/guides/line2-notlogged-step1.png'],
            ['Click <strong>Download</strong> and install the application.',null,'./assets/uploads/img/guides/line2-notlogged-step2.png'],
          ];
          foreach($l2_notlogged_steps as $i=>[$text,$btn,$simg]): ?>
          <div class="step-item <?php echo $i===0?'active-step':''; ?>"
               onclick="selectStep(this,'<?php echo addslashes($simg); ?>','Step <?php echo $i+1; ?>')"
               data-img="<?php echo htmlspecialchars($simg); ?>"
               data-label="Step <?php echo $i+1; ?>">
            <div class="step-badge"><?php echo $i+1; ?></div>
            <div class="step-text"><?php echo $text; ?><?php echo $btn??''; ?></div>
          </div>
          <?php endforeach; ?>
        </div>

        <!-- VOIP: CREATING ACCOUNT -->
        <div class="guide-panel" id="gp-voip-create">
          <div class="g-panel-header">
            <div class="flex items-center gap-3 mb-3">
              <div class="g-panel-icon"><i class="fas fa-network-wired"></i></div>
              <div>
                <h3 class="text-xl font-bold sora text-gray-900">VoIP — Creating an Account</h3>
                <p class="t-base text-gray-400 mt-0.5">Create a VoIP account and sub-account on VoIP.ms</p>
              </div>
            </div>
            <!-- Quick Flow -->
            <div class="mt-4">
              <p class="font-bold text-gray-800 t-base mb-3"><i class="fas fa-route text-green-600 mr-2"></i>Quick Flow</p>
              <div class="bg-gray-50 border border-gray-200 rounded-xl p-4">
                <div class="flow-wrap">
                  <?php $flow=["Log in","DID Number","ORDER DID","US","Select State / Ask for Area Code","VIEW Numbers","Next Step","Order DID","Confirm Order"];
                  foreach($flow as $k=>$f): ?>
                  <span class="bg-white border border-gray-200 rounded-lg px-3 py-1.5 t-base font-medium text-gray-700"><?php echo $f; ?></span>
                  <?php if($k<count($flow)-1): ?><i class="fas fa-arrow-right text-green-400 t-base"></i><?php endif; endforeach; ?>
                </div>
              </div>
            </div>
            <p class="font-bold text-gray-800 t-base mt-5 mb-1"><i class="fas fa-user-plus text-green-600 mr-2"></i>Create Sub Account Steps</p>
          </div>
          <?php
          $voip_create_steps = [
            ['Go to <strong>Sub Accounts</strong>.',null,'../../assets/uploads/img/guides/voip-create-step1.jpg'],
            ['Click <strong>Create Sub Accounts</strong>.',null,'../../assets/uploads/img/guides/voip-create-step2.jpg'],
            ['Create a <strong>Username</strong>.',null,'../../assets/uploads/img/guides/voip-create-step3.jpg'],
            ['Add a <strong>Password</strong>.',null,'../../assets/uploads/img/guides/voip-create-step4.jpg'],
            ['Caller ID Number → <strong>Use one of My DIDs</strong> → select the new number.',null,'../../assets/uploads/img/guides/voip-create-step5.jpg'],
            ['Click <strong>Create Account</strong>.',null,'../../assets/uploads/img/guides/voip-create-step6.jpg'],
          ];
          foreach($voip_create_steps as $i=>[$text,$btn,$simg]): ?>
          <div class="step-item <?php echo $i===0?'active-step':''; ?>"
               onclick="selectStep(this,'<?php echo addslashes($simg); ?>','Step <?php echo $i+1; ?>')"
               data-img="<?php echo htmlspecialchars($simg); ?>"
               data-label="Step <?php echo $i+1; ?>">
            <div class="step-badge"><?php echo $i+1; ?></div>
            <div class="step-text"><?php echo $text; ?><?php echo $btn??''; ?></div>
          </div>
          <?php endforeach; ?>
          <div class="mt-6">
            <a href="https://voip.ms/signin/index.php" target="_blank" class="mag-btn inline-flex items-center gap-2 px-5 py-3 rounded-xl t-base font-semibold text-white shadow-md" style="background:linear-gradient(135deg,var(--ga),var(--gl))">
              <i class="fas fa-external-link-alt"></i> Go to VoIP.ms Login
            </a>
          </div>
        </div>

        <!-- VOIP: INSTALLATION -->
        <div class="guide-panel" id="gp-voip-install">
          <div class="g-panel-header">
            <div class="flex items-center gap-3 mb-3">
              <div class="g-panel-icon"><i class="fas fa-cloud-download-alt"></i></div>
              <div>
                <h3 class="text-xl font-bold sora text-gray-900">VoIP — Latest Installation</h3>
                <p class="t-base text-gray-400 mt-0.5">Install the latest VoIP client on a Windows machine</p>
              </div>
            </div>
          </div>
          <?php
          $voip_install_steps = [
            ['Open a browser and go to the VoIP.ms portal.','<a href="https://voip.ms/signin/index.php" target="_blank" class="inline-flex items-center gap-2 px-3 py-1 rounded-lg text-white t-base font-bold ml-2" style="background:var(--ga)"><i class="fas fa-external-link-alt"></i> Click Here</a>','../../assets/uploads/img/guides/voip-install-step1.jpg'],
            ['Select <strong>Windows</strong> and wait for the download to complete.',null,'../../assets/uploads/img/guides/voip-install-step2.jpg'],
            ['Enter your Login Credentials. Select <strong>Third Party</strong>.',null,'../../assets/uploads/img/guides/voip-install-step3.jpg'],
            ['Select <strong>"I Understand"</strong>.',null,'../../assets/uploads/img/guides/voip-install-step4.jpg'],
            ['Fill up your credentials. <strong>Do not type</strong> anything in the <em>Advanced parameters</em> section.',null,'../../assets/uploads/img/guides/voip-install-step5.jpg'],
          ];
          foreach($voip_install_steps as $i=>[$text,$btn,$simg]): ?>
          <div class="step-item <?php echo $i===0?'active-step':''; ?>"
               onclick="selectStep(this,'<?php echo addslashes($simg); ?>','Step <?php echo $i+1; ?>')"
               data-img="<?php echo htmlspecialchars($simg); ?>"
               data-label="Step <?php echo $i+1; ?>">
            <div class="step-badge"><?php echo $i+1; ?></div>
            <div class="step-text"><?php echo $text; ?><?php echo $btn??''; ?></div>
          </div>
          <?php endforeach; ?>
        </div>

        <!-- ── IT: REMOVE PIN ── -->
        <div class="guide-panel" id="gp-it-remove-pin">
          <div class="g-panel-header">
            <div class="flex items-center gap-3 mb-3">
              <div class="g-panel-icon" style="background:linear-gradient(135deg,#7c3aed,#6d28d9)"><i class="fas fa-lock-open"></i></div>
              <div>
                <h3 class="text-xl font-bold sora text-gray-900">Remove PIN</h3>
                <p class="t-base text-gray-400 mt-0.5">Delete Windows Hello PIN via Command Prompt</p>
              </div>
            </div>
          </div>

          <!-- Warning note -->
          <div class="note-box mb-6" style="background:#fef2f2;border-left-color:#ef4444;">
            <div class="font-bold t-lg mb-1" style="color:#b91c1c"><i class="fas fa-exclamation-triangle mr-2"></i>Run CMD as Administrator</div>
            <p class="t-base" style="color:#7f1d1d">All three commands must be run one at a time in an elevated Command Prompt.</p>
          </div>

          <!-- Step 1 -->
          <div class="step-item active-step"
               onclick="selectStep(this,'','Step 1')"
               data-img="" data-label="Step 1">
            <div class="step-badge">1</div>
            <div class="step-text">Open <strong>CMD</strong> and run it <strong>as Administrator</strong>. Right-click the Start menu → <em>Windows Terminal (Admin)</em> or search <em>cmd</em> → right-click → <em>Run as administrator</em>.</div>
          </div>

          <!-- Step 2 intro -->
          <div class="step-item"
               onclick="selectStep(this,'','Step 2')"
               data-img="" data-label="Step 2">
            <div class="step-badge">2</div>
            <div class="step-text">Copy and paste the following <strong>3 commands one by one</strong> and press <kbd class="inline-block px-2 py-0.5 rounded bg-gray-100 border border-gray-300 font-mono t-base">Enter</kbd> after each.</div>
          </div>

          <!-- Code blocks -->
          <div class="mt-4 space-y-4 pl-2">
            <!-- Code 1 -->
            <div class="rounded-2xl overflow-hidden border border-violet-200">
              <div class="flex items-center justify-between px-4 py-2.5 bg-violet-600">
                <span class="font-bold t-base text-white"><i class="fas fa-terminal mr-2"></i>Command 1</span>
                <button onclick="copyCode(this,'cmd1')" class="flex items-center gap-1.5 px-3 py-1 rounded-lg bg-white/15 hover:bg-white/25 text-white t-base font-semibold transition-all">
                  <i class="fas fa-copy"></i> Copy
                </button>
              </div>
              <div class="bg-gray-950 px-5 py-4">
                <code id="cmd1" class="text-green-400 t-base font-mono break-all leading-relaxed">takeown /f C:\Windows\ServiceProfiles\LocalService\AppData\Local\Microsoft\NGC /r /d y</code>
              </div>
            </div>
            <!-- Code 2 -->
            <div class="rounded-2xl overflow-hidden border border-blue-200">
              <div class="flex items-center justify-between px-4 py-2.5 bg-blue-600">
                <span class="font-bold t-base text-white"><i class="fas fa-terminal mr-2"></i>Command 2</span>
                <button onclick="copyCode(this,'cmd2')" class="flex items-center gap-1.5 px-3 py-1 rounded-lg bg-white/15 hover:bg-white/25 text-white t-base font-semibold transition-all">
                  <i class="fas fa-copy"></i> Copy
                </button>
              </div>
              <div class="bg-gray-950 px-5 py-4">
                <code id="cmd2" class="text-green-400 t-base font-mono break-all leading-relaxed">icacls C:\Windows\ServiceProfiles\LocalService\AppData\Local\Microsoft\NGC /grant administrators:F /t</code>
              </div>
            </div>
            <!-- Code 3 -->
            <div class="rounded-2xl overflow-hidden border border-red-200">
              <div class="flex items-center justify-between px-4 py-2.5 bg-red-600">
                <span class="font-bold t-base text-white"><i class="fas fa-terminal mr-2"></i>Command 3</span>
                <button onclick="copyCode(this,'cmd3')" class="flex items-center gap-1.5 px-3 py-1 rounded-lg bg-white/15 hover:bg-white/25 text-white t-base font-semibold transition-all">
                  <i class="fas fa-copy"></i> Copy
                </button>
              </div>
              <div class="bg-gray-950 px-5 py-4">
                <code id="cmd3" class="text-green-400 t-base font-mono break-all leading-relaxed">rd /s /q C:\Windows\ServiceProfiles\LocalService\AppData\Local\Microsoft\NGC</code>
              </div>
            </div>
          </div>

          <div class="note-box mt-6">
            <div class="font-bold t-lg text-amber-700 mb-1"><i class="fas fa-info-circle mr-2"></i>After Running</div>
            <p class="t-base text-amber-800">Restart the PC. The PIN will be removed and Windows will prompt to set a new one — which you can skip.</p>
          </div>
        </div>

        <!-- ── IT: REMOVE PASSWORD ── -->
        <div class="guide-panel" id="gp-it-remove-password">
          <div class="g-panel-header">
            <div class="flex items-center gap-3 mb-3">
              <div class="g-panel-icon" style="background:linear-gradient(135deg,#0369a1,#0284c7)"><i class="fas fa-key"></i></div>
              <div>
                <h3 class="text-xl font-bold sora text-gray-900">Remove Password</h3>
                <p class="t-base text-gray-400 mt-0.5">Manual and CMD methods to remove a Windows account password</p>
              </div>
            </div>
          </div>

          <!-- METHOD 1: MANUAL -->
          <div class="mb-2">
            <div class="inline-flex items-center gap-2 px-4 py-2 rounded-full bg-blue-50 border border-blue-200 mb-4">
              <i class="fas fa-mouse-pointer text-blue-600"></i>
              <span class="font-bold t-base text-blue-700 uppercase tracking-wide">Method 1 — Manual (Control Panel)</span>
            </div>
          </div>

          <div class="step-item active-step"
               onclick="selectStep(this,'../../assets/uploads/img/guides/rm-pw-step1.jpg','Manual – Step 1')"
               data-img="../../assets/uploads/img/guides/rm-pw-step1.jpg" data-label="Manual – Step 1">
            <div class="step-badge">1</div>
            <div class="step-text">Go to <strong>Search</strong> and type <strong>"Control Panel"</strong>. Then click it.</div>
          </div>
          <div class="step-item"
               onclick="selectStep(this,'../../assets/uploads/img/guides/rm-pw-step2.jpg','Manual – Step 2')"
               data-img="../../assets/uploads/img/guides/rm-pw-step2.jpg" data-label="Manual – Step 2">
            <div class="step-badge">2</div>
            <div class="step-text">Find <strong>User Accounts</strong>. Click it.</div>
          </div>
          <div class="step-item"
               onclick="selectStep(this,'../../assets/uploads/img/guides/rm-pw-step3.jpg','Manual – Step 3')"
               data-img="../../assets/uploads/img/guides/rm-pw-step3.jpg" data-label="Manual – Step 3">
            <div class="step-badge">3</div>
            <div class="step-text">Find <strong>Manage Another Account</strong>. Click it. You will see the list of users on this machine.</div>
          </div>
          <div class="step-item"
               onclick="selectStep(this,'../../assets/uploads/img/guides/rm-pw-step4.jpg','Manual – Step 4')"
               data-img="../../assets/uploads/img/guides/rm-pw-step4.jpg" data-label="Manual – Step 4">
            <div class="step-badge">4</div>
            <div class="step-text">Choose the account you want to edit. Just click it.</div>
          </div>
          <div class="step-item"
               onclick="selectStep(this,'../../assets/uploads/img/guides/rm-pw-step5.jpg','Manual – Step 5')"
               data-img="../../assets/uploads/img/guides/rm-pw-step5.jpg" data-label="Manual – Step 5">
            <div class="step-badge">5</div>
            <div class="step-text">You can <strong>change the password</strong> here, and update other credentials from this screen.</div>
          </div>

          <!-- Divider between methods -->
          <div class="flex items-center gap-3 my-6">
            <div class="flex-1 h-px bg-gray-200"></div>
            <span class="t-base text-gray-400 font-semibold">OR</span>
            <div class="flex-1 h-px bg-gray-200"></div>
          </div>

          <!-- METHOD 2: CMD -->
          <div class="mb-4">
            <div class="inline-flex items-center gap-2 px-4 py-2 rounded-full bg-gray-900 border border-gray-700">
              <i class="fas fa-terminal text-green-400"></i>
              <span class="font-bold t-base text-green-400 uppercase tracking-wide">Method 2 — Advanced (CMD)</span>
            </div>
          </div>

          <div class="step-item"
               onclick="selectStep(this,'','CMD – Step 1')"
               data-img="" data-label="CMD – Step 1">
            <div class="step-badge">1</div>
            <div class="step-text">Open <strong>Command Prompt as Administrator</strong>. Search <em>cmd</em> → right-click → <em>Run as administrator</em>.</div>
          </div>
          <div class="step-item"
               onclick="selectStep(this,'','CMD – Step 2')"
               data-img="" data-label="CMD – Step 2">
            <div class="step-badge">2</div>
            <div class="step-text">Type <code class="inline-block px-2 py-0.5 rounded bg-gray-100 border border-gray-300 font-mono t-base">net user</code> and press Enter. You will see all user accounts listed. Identify the one to update (e.g. <strong>Agent</strong>, <strong>Administrator</strong>).</div>
          </div>
          <div class="step-item"
               onclick="selectStep(this,'','CMD – Step 3')"
               data-img="" data-label="CMD – Step 3">
            <div class="step-badge">3</div>
            <div class="step-text">To <strong>change the password</strong>, type the command below (replace <em>username</em> and <em>newpassword</em> with the actual values):</div>
          </div>

          <!-- CMD code blocks for method 2 -->
          <div class="mt-4 space-y-4 pl-2">
            <div class="rounded-2xl overflow-hidden border border-blue-200">
              <div class="flex items-center justify-between px-4 py-2.5 bg-blue-700">
                <span class="font-bold t-base text-white"><i class="fas fa-key mr-2"></i>Change Password</span>
                <button onclick="copyCode(this,'cmd4')" class="flex items-center gap-1.5 px-3 py-1 rounded-lg bg-white/15 hover:bg-white/25 text-white t-base font-semibold transition-all">
                  <i class="fas fa-copy"></i> Copy
                </button>
              </div>
              <div class="bg-gray-950 px-5 py-4">
                <code id="cmd4" class="text-green-400 t-base font-mono">net user <span class="text-yellow-400">username</span> <span class="text-cyan-400">newpassword</span></code>
              </div>
              <div class="bg-gray-900 px-5 py-3 border-t border-gray-800">
                <p class="t-base text-gray-400">Example: <code class="text-green-400 font-mono">net user Agent Pass@123</code></p>
              </div>
            </div>

            <div class="rounded-2xl overflow-hidden border border-green-200">
              <div class="flex items-center justify-between px-4 py-2.5 bg-green-700">
                <span class="font-bold t-base text-white"><i class="fas fa-user-slash mr-2"></i>Set No Password (Blank)</span>
                <button onclick="copyCode(this,'cmd5')" class="flex items-center gap-1.5 px-3 py-1 rounded-lg bg-white/15 hover:bg-white/25 text-white t-base font-semibold transition-all">
                  <i class="fas fa-copy"></i> Copy
                </button>
              </div>
              <div class="bg-gray-950 px-5 py-4">
                <code id="cmd5" class="text-green-400 t-base font-mono">net user <span class="text-yellow-400">username</span> ""</code>
              </div>
              <div class="bg-gray-900 px-5 py-3 border-t border-gray-800">
                <p class="t-base text-gray-400">Example: <code class="text-green-400 font-mono">net user Agent ""</code> — sets a blank password (no password required to log in).</p>
              </div>
            </div>
          </div>

        </div>

      </div><!-- end steps col -->

      <!-- ── COL 3: IMAGE PREVIEW PANEL ── -->
      <div class="guide-img-panel" id="guide-img-panel">
        <div class="img-panel-header">
          <div class="img-panel-dots">
            <div class="dot" style="background:#ff5f57"></div>
            <div class="dot" style="background:#febc2e"></div>
            <div class="dot" style="background:#28c840"></div>
          </div>
          <div class="img-panel-title">Step Preview</div>
          <button class="img-fullscreen-btn" id="fullscreen-btn" onclick="openFullscreen()" style="display:none;margin-left:auto">
            <i class="fas fa-expand"></i> Fullscreen
          </button>
        </div>

        <div class="img-display-area" id="img-display-area">
          <!-- Empty state (shown before any step is selected on page load) -->
          <div class="img-empty-state" id="img-empty-state">
            <i class="fas fa-image"></i>
            <p>Click a step to<br>preview screenshot</p>
          </div>
          <!-- The preview image -->
          <img id="preview-img" src="" alt="Step preview"
               style="display:none;max-width:100%;max-height:100%;object-fit:contain;"
               onerror="showImgError()">
          <!-- Error state -->
          <div id="img-error-state" class="img-empty-state" style="display:none;">
            <i class="fas fa-image-slash" style="color:#ef4444"></i>
            <p style="color:rgba(255,255,255,.5)">No image available<br>for this step</p>
          </div>
        </div>

        <div class="img-panel-footer">
          <span class="img-step-label" id="img-step-label">—</span>
        </div>
      </div>

    </div><!-- end guide-shell -->
    </div><!-- end guide-section-inner -->
  </div>
</section>


<!-- ═══════════════ TESTIMONIALS ═══════════════ -->
<section id="testimonials" class="pt-10 pb-28 sec-dark relative overflow-hidden">
  <div class="orb" style="width:600px;height:600px;top:-200px;right:-200px;background:radial-gradient(circle,rgba(34,197,94,.07),transparent 70%);animation:floatImg 9s ease-in-out infinite"></div>
  <div class="orb" style="width:400px;height:400px;bottom:-100px;left:-100px;background:radial-gradient(circle,rgba(16,185,129,.06),transparent 70%);animation:floatImg 13s ease-in-out infinite reverse"></div>

  <div class="max-w-7xl mx-auto px-6 lg:px-12 relative z-10">
    <div class="overflow-hidden mb-16 opacity-8 pointer-events-none select-none">
      <div class="marquee-track text-5xl font-bold sora text-white/10">
        <?php for($m=0;$m<14;$m++) echo '<span class="mr-12">TRUSTED BY CLIENTS ★</span>'; ?>
      </div>
    </div>

    <div class="text-center mb-16" data-reveal="up">
      <span class="inline-block px-4 py-2 t-base font-bold uppercase tracking-widest rounded-full text-green-400 bg-green-900/40 mb-4">Testimonials</span>
      <h2 class="text-4xl md:text-5xl font-bold sora text-white">Trusted by Real Clients</h2>
      <p class="text-white/50 mt-3 max-w-xl mx-auto t-xl">Hear from business owners who trust ACS to power their daily operations.</p>
      <div class="mt-6 inline-flex items-center gap-3 px-6 py-3 rounded-2xl border border-yellow-500/40 bg-yellow-900/20">
        <i class="fas fa-trophy text-yellow-400 t-xl"></i>
        <span class="t-lg font-bold text-yellow-300">Rated 5.0/5.0 — Award-Winning VA Services 2024</span>
        <i class="fas fa-star text-yellow-400"></i>
      </div>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
      <?php
      $testimonials = [
        ['name'=>'Michael R.','role'=>'Real Estate Broker, New Jersey','quote'=>'ACS completely transformed how I manage my business. My VA handles everything from scheduling to follow-ups. I\'ve never been more productive — the consistency is truly unmatched. Highly recommend ACS to any business owner.','img'=>'../../assets/uploads/img/testimonials/t1.jpg','initials'=>'MR','grad'=>'from-blue-600 to-blue-800','delay'=>1],
        ['name'=>'Sarah L.','role'=>'E-commerce CEO, New York','quote'=>'The level of professionalism from the ACS team blew me away. My VA is reliable, skilled, and genuinely cares about the success of my business. The office-based model gives me full confidence in the work being done.','img'=>'../../assets/uploads/img/testimonials/t2.jpg','initials'=>'SL','grad'=>'from-rose-500 to-pink-700','delay'=>2],
        ['name'=>'David K.','role'=>'Healthcare Consultant, NJ','quote'=>'The office-based setup is a game changer. I know exactly where my VA is and what they\'re doing. Turnaround times are incredible, quality is always top-notch, and the support from ACS leadership is always responsive.','img'=>'../../assets/uploads/img/testimonials/t3.jpg','initials'=>'DK','grad'=>'from-emerald-600 to-green-800','delay'=>3],
      ];
      foreach($testimonials as $tidx=>$t):
        $tname=htmlspecialchars($t['name']);$trole=htmlspecialchars($t['role']);$tquote=htmlspecialchars($t['quote']);
        $timg=htmlspecialchars($t['img']);$tinitials=$t['initials'];$tgrad=$t['grad'];$tdelay=$t['delay'];
      ?>
      <div class="tcard bg-white/5 border border-white/10 flex flex-col overflow-hidden" data-reveal="up" data-delay="<?php echo $tdelay; ?>">
        <div class="relative h-56 bg-gradient-to-br <?php echo $tgrad; ?> overflow-hidden flex-shrink-0">
          <img src="<?php echo $timg; ?>" alt="<?php echo $tname; ?>" id="timg-<?php echo $tidx; ?>"
               class="absolute inset-0 w-full h-full object-cover object-top"
               onerror="document.getElementById('timg-<?php echo $tidx; ?>').style.display='none';document.getElementById('tfb-<?php echo $tidx; ?>').style.display='flex';">
          <div id="tfb-<?php echo $tidx; ?>" class="absolute inset-0 items-center justify-center text-white font-bold sora" style="display:none;font-size:3.5rem"><?php echo $tinitials; ?></div>
          <div class="absolute bottom-0 left-0 right-0 h-20 pointer-events-none" style="background:linear-gradient(to top,rgba(10,22,40,.85),transparent)"></div>
          <div class="absolute bottom-4 left-5 flex items-center gap-1">
            <?php for($s=0;$s<5;$s++): ?><i class="fas fa-star text-yellow-400 t-base"></i><?php endfor; ?>
            <span class="ml-1 text-yellow-300 font-bold t-base">5.0</span>
          </div>
          <div class="absolute top-4 right-4 flex items-center gap-1.5 bg-green-500/90 rounded-full px-3 py-1.5">
            <i class="fas fa-check text-white t-base"></i>
            <span class="text-white font-bold t-base">Verified</span>
          </div>
        </div>
        <div class="p-7 flex flex-col gap-4 flex-1">
          <div class="relative">
            <i class="fas fa-quote-left text-green-500/20 absolute -top-1 -left-1" style="font-size:2.5rem"></i>
            <p class="text-white/75 t-lg leading-relaxed pl-5"><?php echo $tquote; ?></p>
          </div>
          <div class="mt-auto pt-4 border-t border-white/10">
            <div class="font-bold text-white t-xl"><?php echo $tname; ?></div>
            <div class="text-white/50 t-base mt-0.5"><?php echo $trole; ?></div>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>

    <div class="mt-16 grid grid-cols-2 md:grid-cols-4 gap-5" data-reveal="up" data-delay="2">
      <?php $aw=[['fa-trophy','Best VA Company','2024','text-yellow-400','border-yellow-500/30 bg-yellow-900/20'],['fa-star','5-Star Rated','3 Years','text-orange-400','border-orange-500/30 bg-orange-900/20'],['fa-medal','Top Employer PH','2024','text-blue-400','border-blue-500/30 bg-blue-900/20'],['fa-certificate','Client Excellence','2023–24','text-green-400','border-green-500/30 bg-green-900/20']];
      foreach($aw as $a): ?>
      <div class="border <?php echo $a[4]; ?> rounded-2xl p-6 flex flex-col items-center text-center gap-2">
        <i class="fas <?php echo $a[0]; ?> <?php echo $a[3]; ?>" style="font-size:2rem"></i>
        <div class="font-bold text-white t-lg"><?php echo $a[1]; ?></div>
        <div class="text-white/40 t-base"><?php echo $a[2]; ?></div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>


<!-- ═══════════════ CONTACT ═══════════════ -->
<section id="contact" class="pt-10 pb-28 sec-light">
  <div class="max-w-7xl mx-auto px-6 lg:px-12">
    <div class="text-center mb-16" data-reveal="up">
      <span class="inline-block px-4 py-2 t-base font-bold uppercase tracking-widest rounded-full text-green-700 bg-green-200 mb-4">Contact</span>
      <h2 class="text-4xl md:text-5xl font-bold sora text-gray-900">Get In Touch</h2>
      <p class="text-gray-500 mt-3 max-w-xl mx-auto t-xl">Reach out for inquiries, support, or to learn more about our services.</p>
    </div>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-10 items-stretch">
      <div data-reveal="left">
        <div class="rounded-3xl overflow-hidden shadow-lg border border-gray-200 h-full min-h-[440px]">
          <iframe src="https://www.google.com/maps/embed?pb=!1m18!1m12!1m3!1d387193.3059445135!2d-74.25986613799748!3d40.69714941932609!2m3!1f0!2f0!3f0!3m2!1i1024!2i768!4f13.1!3m3!1m2!1s0x89c24fa5d33f083b%3A0xc80b8f06e177fe62!2sNew%20Jersey%2C%20NJ%2C%20USA!5e0!3m2!1sen!2sph!4v1699999999999"
                  style="width:100%;height:100%;min-height:440px;border:none;" allowfullscreen loading="lazy"></iframe>
        </div>
      </div>
      <div data-reveal="right" class="flex flex-col gap-5">
        <div class="grid grid-cols-3 gap-4">
          <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 flex flex-col items-center text-center gap-2">
            <div class="w-11 h-11 rounded-xl bg-green-100 flex items-center justify-center"><i class="fas fa-envelope text-green-600 t-lg"></i></div>
            <div class="t-base font-bold text-gray-800">Email</div>
            <div class="t-base text-gray-400 break-all">admin@archerscontactsolutions.com</div>
          </div>
          <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 flex flex-col items-center text-center gap-2">
            <div class="w-11 h-11 rounded-xl bg-blue-100 flex items-center justify-center"><i class="fas fa-phone-alt text-blue-600 t-lg"></i></div>
            <div class="t-base font-bold text-gray-800">Phone</div>
            <div class="t-base text-gray-400">+1 973 368 7726</div>
          </div>
          <div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5 flex flex-col items-center text-center gap-2">
            <div class="w-11 h-11 rounded-xl bg-orange-100 flex items-center justify-center"><i class="fas fa-map-marker-alt text-orange-600 t-lg"></i></div>
            <div class="t-base font-bold text-gray-800">Location</div>
            <div class="t-base text-gray-400">New Jersey, USA</div>
          </div>
        </div>
        <div class="bg-white rounded-3xl border border-gray-100 shadow-sm p-8 flex-1">
          <h3 class="text-xl font-bold sora text-gray-900 mb-6">Send Us a Message</h3>
          <div class="space-y-4" id="contact-form">
            <div class="grid grid-cols-2 gap-4">
              <div>
                <label class="block t-base font-semibold text-gray-700 mb-2 uppercase tracking-wide">First Name</label>
                <input type="text" id="cf-firstname" placeholder="John" class="w-full px-4 py-3.5 bg-gray-50 border-2 border-gray-200 rounded-xl t-lg focus:border-green-500 focus:ring-4 focus:ring-green-500/10 focus:bg-white transition-all placeholder:text-gray-400">
              </div>
              <div>
                <label class="block t-base font-semibold text-gray-700 mb-2 uppercase tracking-wide">Last Name</label>
                <input type="text" id="cf-lastname" placeholder="Doe" class="w-full px-4 py-3.5 bg-gray-50 border-2 border-gray-200 rounded-xl t-lg focus:border-green-500 focus:ring-4 focus:ring-green-500/10 focus:bg-white transition-all placeholder:text-gray-400">
              </div>
            </div>
            <div>
              <label class="block t-base font-semibold text-gray-700 mb-2 uppercase tracking-wide">Email Address</label>
              <input type="email" id="cf-email" placeholder="you@example.com" class="w-full px-4 py-3.5 bg-gray-50 border-2 border-gray-200 rounded-xl t-lg focus:border-green-500 focus:ring-4 focus:ring-green-500/10 focus:bg-white transition-all placeholder:text-gray-400">
            </div>
            <div>
              <label class="block t-base font-semibold text-gray-700 mb-2 uppercase tracking-wide">Subject</label>
              <input type="text" id="cf-subject" placeholder="How can we help?" class="w-full px-4 py-3.5 bg-gray-50 border-2 border-gray-200 rounded-xl t-lg focus:border-green-500 focus:ring-4 focus:ring-green-500/10 focus:bg-white transition-all placeholder:text-gray-400">
            </div>
            <div>
              <label class="block t-base font-semibold text-gray-700 mb-2 uppercase tracking-wide">Message</label>
              <textarea id="cf-message" rows="4" placeholder="Write your message..." class="w-full px-4 py-3.5 bg-gray-50 border-2 border-gray-200 rounded-xl t-lg focus:border-green-500 focus:ring-4 focus:ring-green-500/10 focus:bg-white transition-all placeholder:text-gray-400 resize-none"></textarea>
            </div>
            <button onclick="submitContactForm()" class="mag-btn w-full py-4 text-white font-bold t-xl rounded-xl flex items-center justify-center gap-2" style="background:linear-gradient(135deg,var(--ga),var(--gl));box-shadow:0 6px 20px rgba(30,123,75,.3)">
              <i class="fas fa-paper-plane"></i> Send Message
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>


<!-- ═══════════════ FOOTER ═══════════════ -->
<footer class="footer-bg text-white py-20 px-6 lg:px-12">
  <div class="max-w-7xl mx-auto">
    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-12 pb-12 border-b border-white/10">
      <div>
        <img src="./assets/uploads/img/archers-logo.png" alt="ACS" class="h-17 w-auto object-contain mb-5" style="filter:brightness(0) invert(1)" onerror="this.style.display='none'">
        <p class="text-white/55 t-lg leading-relaxed">A trusted NJ-based VA company providing professional, office-based virtual assistants from the Philippines.</p>
      </div>
      <div>
        <h4 class="sora font-bold t-xl mb-5">Quick Links</h4>
        <div class="flex flex-col gap-3">
          <a href="#home" class="text-white/55 hover:text-white t-lg transition-all">Home</a>
          <a href="#about" class="text-white/55 hover:text-white t-lg transition-all">About</a>
          <a href="#faq" class="text-white/55 hover:text-white t-lg transition-all">FAQ's</a>
          <a href="#guide" class="text-white/55 hover:text-white t-lg transition-all">Guide</a>
          <a href="#testimonials" class="text-white/55 hover:text-white t-lg transition-all">Testimonials</a>
          <a href="#contact" class="text-white/55 hover:text-white t-lg transition-all">Contact</a>
        </div>
      </div>
      <div>
        <h4 class="sora font-bold t-xl mb-5">Contact</h4>
        <div class="flex flex-col gap-4">
          <div class="flex items-start gap-3"><i class="fas fa-envelope text-green-400 mt-1 flex-shrink-0"></i><span class="text-white/65 t-base break-all leading-relaxed">admin@archerscontactsolutions.com</span></div>
          <div class="flex items-center gap-3"><i class="fas fa-phone-alt text-green-400 flex-shrink-0"></i><span class="text-white/65 t-lg">+1 973 368 7726</span></div>
          <div class="flex items-center gap-3"><i class="fas fa-map-marker-alt text-green-400 flex-shrink-0"></i><span class="text-white/65 t-lg">New Jersey, USA</span></div>
        </div>
      </div>
      <div>
        <h4 class="sora font-bold t-xl mb-5">Working Hours</h4>
        <div class="flex flex-col gap-3">
          <div class="bg-white/6 border border-white/10 rounded-2xl p-4">
            <div class="flex items-center gap-2 mb-1"><i class="fas fa-moon text-green-400"></i><span class="text-white/85 t-base font-bold">Monday – Friday</span></div>
            <div class="text-white/60 t-lg">8:00 PM – 5:00 AM</div>
          </div>
          <div class="bg-white/6 border border-white/10 rounded-2xl p-4">
            <div class="flex items-center gap-2 mb-1"><i class="fas fa-sun text-yellow-400"></i><span class="text-white/85 t-base font-bold">Monday – Friday</span></div>
            <div class="text-white/60 t-lg">11:00 PM – 8:00 AM</div>
          </div>
          <div class="bg-red-950/60 border border-red-800/40 rounded-2xl p-4">
            <div class="flex items-center gap-2"><i class="fas fa-times-circle text-red-400"></i><span class="text-red-300 t-base font-bold">Closed Saturday & Sunday</span></div>
          </div>
        </div>
      </div>
    </div>
    <div class="pt-6 flex flex-col md:flex-row items-center justify-between gap-3">
      <p class="text-white/35 t-base">© 2026 Archers Contact Solutions. All rights reserved.</p>
      <p class="text-white/25 t-base">Authorized personnel only. Unauthorized access is prohibited.</p>
    </div>
  </div>
</footer>


<!-- ═══════════════ LOGIN MODAL ═══════════════ -->
<div id="login-modal" class="fixed inset-0 z-[200] hidden items-center justify-center p-4">
  <div class="modal-overlay absolute inset-0" onclick="closeModal()"></div>

  <!-- Floating close button — top-right of modal box, like the image -->
  <div class="relative z-10 w-full flex justify-center items-center" style="max-width:480px;">
    <div class="login-modal-box w-full">


      <!-- ── RIGHT: Form panel ── -->
      <div class="login-modal-right">
        <div class="mb-8">
          <h3 class="text-3xl font-bold sora text-gray-900 mb-2">Sign In</h3>
          <p class="text-gray-400 t-lg">Enter your credentials to access your dashboard</p>
        </div>
        <div class="border-b border-gray-100 mb-6"></div>

        <!-- Error -->
        <div id="modal-error" class="<?php echo ($login_attempted && $error) ? '' : 'hidden'; ?> mb-6 p-4 bg-red-50 border border-red-200 rounded-2xl flex items-start gap-3">
          <div class="w-9 h-9 rounded-xl bg-red-100 flex items-center justify-center flex-shrink-0">
            <i class="fas fa-exclamation-circle text-red-600 t-lg"></i>
          </div>
          <div>
            <div class="font-bold text-red-800 t-base">Login Failed</div>
            <span class="t-base text-red-600"><?php echo htmlspecialchars($error); ?></span>
          </div>
        </div>

        <form method="POST" class="space-y-6">
          <!-- Email -->
          <div>
            <label class="login-label">Email Address</label>
            <div class="input-icon-wrap">
              <i class="fas fa-envelope input-icon"></i>
              <input type="email" name="email" placeholder="your@archerscontactsolutions.com" required
                     class="login-input">
            </div>
          </div>

          <!-- Password -->
          <div>
            <label class="login-label">Password</label>
            <div class="input-icon-wrap" style="position:relative">
              <i class="fas fa-lock input-icon"></i>
              <input type="password" name="password" id="modal-password" placeholder="Enter your password" required
                     class="login-input" style="padding-right:50px">
              <button type="button" class="pw-toggle" onclick="toggleModalPassword()" id="pw-eye">
                <i class="fas fa-eye" id="pw-eye-icon"></i>
              </button>
            </div>
          </div>

          <!-- Submit -->
          <button type="submit"
                  class="mag-btn w-full py-4 text-white font-bold t-xl rounded-2xl flex items-center justify-center gap-3 mt-2"
                  style="background:linear-gradient(135deg,var(--ga),var(--gl));box-shadow:0 8px 28px rgba(30,123,75,.4)">
            <i class="fas fa-sign-in-alt"></i>
            Sign In to Dashboard
            <i class="fas fa-arrow-right"></i>
          </button>
        </form>

        <!-- Bottom info cards -->
        <div class="border-t border-gray-100 mt-8 pt-6 space-y-3">
          <div class="flex items-center gap-3 p-4 rounded-2xl bg-gray-50 border border-gray-100">
            <div class="w-10 h-10 rounded-xl flex items-center justify-center flex-shrink-0" style="background:#f0fdf4">
              <i class="fas fa-shield-alt t-lg" style="color:var(--ga)"></i>
            </div>
            <div>
              <div class="font-bold t-base text-gray-800">Role-Based Access</div>
              <div class="t-base text-gray-400">6 department roles supported</div>
            </div>
          </div>
          <div class="flex items-center gap-3 p-4 rounded-2xl bg-gray-50 border border-gray-100">
            <div class="w-10 h-10 rounded-xl flex items-center justify-center flex-shrink-0" style="background:#f0fdf4">
              <i class="fas fa-lock t-lg" style="color:var(--ga)"></i>
            </div>
            <div>
              <div class="font-bold t-base text-gray-800">Encrypted &amp; Secure</div>
              <div class="t-base text-gray-400">All sessions are protected</div>
            </div>
          </div>
        </div>
      </div>

    </div><!-- end login-modal-box -->

    <!-- Floating X close button — top-right corner, outside the box -->
    <button onclick="closeModal()" id="modal-close-btn">
      <i class="fas fa-times" style="font-size:1.1rem"></i>
    </button>

  </div><!-- end relative wrapper -->
</div>

<?php if($login_attempted && $error): ?>
<script>window.addEventListener('DOMContentLoaded',function(){ openModal(); });</script>
<?php endif; ?>


<!-- ═══════════════ FULLSCREEN LIGHTBOX ═══════════════ -->
<div id="img-lightbox" onclick="lbClickOutside(event)">
  <div id="lb-zoom-level">100%</div>
  <div id="lb-toolbar">
    <button class="lb-btn" onclick="lbZoom(0.25)" title="Zoom In"><i class="fas fa-search-plus"></i></button>
    <button class="lb-btn" onclick="lbZoom(-0.25)" title="Zoom Out"><i class="fas fa-search-minus"></i></button>
    <button class="lb-btn" onclick="lbReset()" title="Reset Zoom"><i class="fas fa-expand-arrows-alt"></i></button>
    <button class="lb-btn" onclick="closeLightbox()" title="Close"><i class="fas fa-times"></i></button>
  </div>
  <div id="lb-img-wrap">
    <img id="lb-img" src="" alt="Step Preview">
  </div>
  <div id="lb-caption">Scroll to zoom &nbsp;·&nbsp; Drag to pan &nbsp;·&nbsp; Click outside or Esc to close</div>
</div>


<script>
/* ══════════════════════════════════════
   COPY CODE BUTTON
══════════════════════════════════════ */
function copyCode(btn, id) {
  const el = document.getElementById(id);
  const text = el.innerText;
  navigator.clipboard.writeText(text).then(() => {
    const orig = btn.innerHTML;
    btn.innerHTML = '<i class="fas fa-check"></i> Copied!';
    btn.style.background = 'rgba(74,222,128,.3)';
    setTimeout(() => { btn.innerHTML = orig; btn.style.background = ''; }, 2000);
  }).catch(() => {
    const range = document.createRange();
    range.selectNode(el);
    window.getSelection().removeAllRanges();
    window.getSelection().addRange(range);
    document.execCommand('copy');
    window.getSelection().removeAllRanges();
  });
}

/* ══════════════════════════════════════
   MODAL
══════════════════════════════════════ */
function openModal(){ const m=document.getElementById('login-modal'); m.classList.remove('hidden'); m.classList.add('flex'); document.body.style.overflow='hidden'; }
function closeModal(){ const m=document.getElementById('login-modal'); m.classList.add('hidden'); m.classList.remove('flex'); document.body.style.overflow=''; }
document.addEventListener('keydown',e=>{ if(e.key==='Escape'&&!document.getElementById('img-lightbox').classList.contains('open')) closeModal(); });
function toggleModalPassword(){
  const p=document.getElementById('modal-password');
  const icon=document.getElementById('pw-eye-icon');
  p.type=p.type==='password'?'text':'password';
  icon.className=p.type==='password'?'fas fa-eye':'fas fa-eye-slash';
}

/* ══════════════════════════════════════
   MOBILE MENU
══════════════════════════════════════ */
function toggleMobileMenu(){ document.getElementById('mobile-menu').classList.toggle('hidden'); }
function closeMobileMenu(){ document.getElementById('mobile-menu').classList.add('hidden'); }

/* ══════════════════════════════════════
   SCROLL PROGRESS
══════════════════════════════════════ */
window.addEventListener('scroll',()=>{
  const t=window.scrollY,h=document.documentElement.scrollHeight-window.innerHeight;
  document.getElementById('scroll-bar').style.width=(h>0?(t/h)*100:0)+'%';
},{passive:true});

/* ══════════════════════════════════════
   NAVBAR
══════════════════════════════════════ */
const navbar=document.getElementById('navbar');
const navLogo=document.getElementById('nav-logo');
const hamburger=document.getElementById('hamburger');
const navLinks=document.querySelectorAll('.nav-link[data-section]');
const sections=['home','about','faq','guide','testimonials','contact'];
function updateNav(){
  const scrolled=window.scrollY>60;
  navbar.classList.toggle('scrolled',scrolled);
  if(navLogo) navLogo.style.filter=scrolled?'none':'brightness(0) invert(1)';
  if(hamburger) hamburger.style.color=scrolled?'#374151':'rgba(255,255,255,.9)';
  let cur='home';
  sections.forEach(id=>{const el=document.getElementById(id);if(el&&el.getBoundingClientRect().top<=90)cur=id;});
  navLinks.forEach(l=>l.classList.toggle('active-nav',l.dataset.section===cur));
}
window.addEventListener('scroll',updateNav,{passive:true});
updateNav();

/* ══════════════════════════════════════
   PARALLAX ORBS
══════════════════════════════════════ */
document.addEventListener('mousemove',e=>{
  const mx=(e.clientX/window.innerWidth-.5)*28,my=(e.clientY/window.innerHeight-.5)*28;
  ['orb1','orb2','orb3'].forEach((id,i)=>{
    const el=document.getElementById(id);if(!el)return;
    const mult=[.7,.5,1.1][i],neg=i===1?-1:1;
    el.style.transform=`translate(${mx*mult*neg}px,${my*mult*neg}px)`;
  });
});

/* ══════════════════════════════════════
   REVEAL ANIMATIONS
══════════════════════════════════════ */
let lastY=window.scrollY;
const revEls=Array.from(document.querySelectorAll('[data-reveal]'));
const revObs=new IntersectionObserver(entries=>{
  entries.forEach(entry=>{
    const el=entry.target;
    if(entry.isIntersecting){
      el.classList.remove('exit-down','exit-up');
      const d=el.dataset.delay?parseFloat(el.dataset.delay)*100:0;
      setTimeout(()=>el.classList.add('visible'),d);
    } else {
      const goingDown=window.scrollY>=lastY;
      el.classList.remove('visible');
      el.classList.toggle('exit-down',goingDown);
      el.classList.toggle('exit-up',!goingDown);
    }
  });
},{threshold:0.1,rootMargin:'0px 0px -50px 0px'});
revEls.forEach(el=>revObs.observe(el));
window.addEventListener('scroll',()=>{lastY=window.scrollY;},{passive:true});

/* ══════════════════════════════════════
   SMOOTH SCROLL
══════════════════════════════════════ */
(function(){
  let cur=window.scrollY,tgt=window.scrollY,raf=null;
  const ease=0.09;
  function loop(){
    cur+=(tgt-cur)*ease;
    window.scrollTo(0,cur);
    if(Math.abs(tgt-cur)>0.3){raf=requestAnimationFrame(loop);}
    else{window.scrollTo(0,tgt);cur=tgt;raf=null;}
  }
  function start(){if(!raf)raf=requestAnimationFrame(loop);}
  window.addEventListener('wheel',e=>{
    e.preventDefault();
    tgt+=e.deltaY*1.15;
    tgt=Math.max(0,Math.min(tgt,document.body.scrollHeight-window.innerHeight));
    start();
  },{passive:false});
  let ty=0;
  window.addEventListener('touchstart',e=>{ty=e.touches[0].clientY;},{passive:true});
  window.addEventListener('touchmove',e=>{
    tgt+=(ty-e.touches[0].clientY)*1.6;ty=e.touches[0].clientY;
    tgt=Math.max(0,Math.min(tgt,document.body.scrollHeight-window.innerHeight));
    start();
  },{passive:true});
  document.querySelectorAll('a[href^="#"]').forEach(a=>{
    a.addEventListener('click',e=>{
      const el=document.getElementById(a.getAttribute('href').slice(1));
      if(!el)return;e.preventDefault();
      tgt=Math.max(0,el.offsetTop-72);start();
    });
  });
})();

/* ══════════════════════════════════════
   FAQ
══════════════════════════════════════ */
document.querySelectorAll('.faq-trigger').forEach(btn=>{
  btn.addEventListener('click',()=>{
    const i=btn.dataset.index;
    const ans=document.getElementById('faq-answer-'+i);
    const ico=document.getElementById('faq-icon-'+i);
    const open=ans.classList.contains('open');
    document.querySelectorAll('.faq-answer').forEach(a=>a.classList.remove('open'));
    document.querySelectorAll('.faq-icon').forEach(x=>x.classList.remove('open'));
    if(!open){ans.classList.add('open');ico.classList.add('open');}
  });
});

/* ══════════════════════════════════════
   GUIDE — sidebar + steps + image panel
══════════════════════════════════════ */
let currentImgSrc = '';

function switchGuide(id, btn) {
  // Hide all panels, deactivate all tabs
  document.querySelectorAll('.guide-panel').forEach(p => p.classList.remove('active'));
  document.querySelectorAll('.g-tab').forEach(b => b.classList.remove('active'));

  // Activate selected
  document.getElementById('gp-' + id).classList.add('active');
  btn.classList.add('active');

  // Auto-select first step in new panel
  const firstStep = document.querySelector('#gp-' + id + ' .step-item');
  if (firstStep) {
    selectStep(firstStep, firstStep.dataset.img, firstStep.dataset.label);
  } else {
    clearPreview();
  }
}

function selectStep(el, imgSrc, label) {
  // Deactivate all steps in current panel
  const panel = el.closest('.guide-panel');
  panel.querySelectorAll('.step-item').forEach(s => s.classList.remove('active-step'));
  el.classList.add('active-step');

  currentImgSrc = imgSrc;

  // Update image panel
  const previewImg   = document.getElementById('preview-img');
  const emptyState   = document.getElementById('img-empty-state');
  const errorState   = document.getElementById('img-error-state');
  const stepLabel    = document.getElementById('img-step-label');
  const fullscreenBtn= document.getElementById('fullscreen-btn');

  emptyState.style.display  = 'none';
  errorState.style.display  = 'none';
  previewImg.style.display  = 'none';
  previewImg.style.opacity  = '0';

  stepLabel.textContent = label || '—';

  if (!imgSrc) { showImgError(); return; }

  previewImg.src = imgSrc;
  previewImg.style.display = 'block';
  previewImg.style.opacity = '0';

  previewImg.onload = () => {
    previewImg.style.transition = 'opacity .25s ease';
    previewImg.style.opacity = '1';
    fullscreenBtn.style.display = 'flex';
  };
  previewImg.onerror = () => { showImgError(); };
}

function showImgError() {
  document.getElementById('preview-img').style.display = 'none';
  document.getElementById('img-empty-state').style.display = 'none';
  document.getElementById('img-error-state').style.display = 'flex';
  document.getElementById('fullscreen-btn').style.display = 'none';
}

function clearPreview() {
  document.getElementById('preview-img').style.display = 'none';
  document.getElementById('img-empty-state').style.display = 'flex';
  document.getElementById('img-error-state').style.display = 'none';
  document.getElementById('fullscreen-btn').style.display = 'none';
  document.getElementById('img-step-label').textContent = '—';
  currentImgSrc = '';
}

// Auto-load first step on page load
window.addEventListener('DOMContentLoaded', () => {
  const firstStep = document.querySelector('.guide-panel.active .step-item');
  if (firstStep) selectStep(firstStep, firstStep.dataset.img, firstStep.dataset.label);
});

function openFullscreen() {
  if (currentImgSrc) openLightbox(currentImgSrc);
}

/* ══════════════════════════════════════
   FULLSCREEN LIGHTBOX
══════════════════════════════════════ */
(function(){
  const lb      = document.getElementById('img-lightbox');
  const lbWrap  = document.getElementById('lb-img-wrap');
  const lbImg   = document.getElementById('lb-img');
  const lbZoomL = document.getElementById('lb-zoom-level');

  let scale=1, panX=0, panY=0;
  let dragging=false, dragStartX=0, dragStartY=0, panStartX=0, panStartY=0;
  const minScale=1, maxScale=5;

  function applyTransform(animate){
    lbImg.style.transition = animate ? 'transform .18s ease' : 'none';
    lbImg.style.transform = `scale(${scale}) translate(${panX/scale}px,${panY/scale}px)`;
    if(lbZoomL) lbZoomL.textContent = Math.round(scale*100)+'%';
  }

  window.openLightbox = function(src){
    lbImg.src = src;
    scale=1; panX=0; panY=0;
    applyTransform(false);
    lb.classList.add('open');
    document.body.style.overflow = 'hidden';
  };

  window.closeLightbox = function(){
    lb.classList.remove('open');
    document.body.style.overflow = '';
    setTimeout(()=>{ lbImg.src=''; },300);
  };

  window.lbZoom = function(delta){
    scale = Math.min(maxScale, Math.max(minScale, scale+delta));
    if(scale<=minScale){panX=0;panY=0;}
    applyTransform(true);
  };

  window.lbReset = function(){
    scale=1; panX=0; panY=0;
    applyTransform(true);
  };

  window.lbClickOutside = function(e){
    if(e.target===lb) closeLightbox();
  };

  // Scroll to zoom
  lbWrap.addEventListener('wheel', e=>{
    e.preventDefault();
    const delta=e.deltaY<0?0.15:-0.15;
    scale=Math.min(maxScale,Math.max(minScale,scale+delta));
    if(scale<=minScale){panX=0;panY=0;}
    applyTransform(false);
  },{passive:false});

  // Mouse drag
  lbWrap.addEventListener('mousedown', e=>{
    if(scale<=1) return;
    dragging=true; dragStartX=e.clientX; dragStartY=e.clientY;
    panStartX=panX; panStartY=panY;
    lbWrap.style.cursor='grabbing';
    e.preventDefault();
  });
  window.addEventListener('mousemove', e=>{
    if(!dragging) return;
    panX=panStartX+(e.clientX-dragStartX);
    panY=panStartY+(e.clientY-dragStartY);
    applyTransform(false);
  });
  window.addEventListener('mouseup', ()=>{
    dragging=false;
    lbWrap.style.cursor=scale>1?'grab':'default';
  });

  // Touch pinch + pan
  let lastDist=0, touches=[];
  lbWrap.addEventListener('touchstart', e=>{
    touches=Array.from(e.touches);
    if(touches.length===2){
      lastDist=Math.hypot(touches[0].clientX-touches[1].clientX, touches[0].clientY-touches[1].clientY);
    } else if(touches.length===1&&scale>1){
      dragging=true; dragStartX=touches[0].clientX; dragStartY=touches[0].clientY;
      panStartX=panX; panStartY=panY;
    }
  },{passive:true});
  lbWrap.addEventListener('touchmove', e=>{
    e.preventDefault();
    touches=Array.from(e.touches);
    if(touches.length===2){
      const dist=Math.hypot(touches[0].clientX-touches[1].clientX, touches[0].clientY-touches[1].clientY);
      scale=Math.min(maxScale,Math.max(minScale,scale+(dist-lastDist)*0.01));
      lastDist=dist;
      if(scale<=minScale){panX=0;panY=0;}
      applyTransform(false);
    } else if(touches.length===1&&dragging){
      panX=panStartX+(touches[0].clientX-dragStartX);
      panY=panStartY+(touches[0].clientY-dragStartY);
      applyTransform(false);
    }
  },{passive:false});
  lbWrap.addEventListener('touchend', ()=>{ dragging=false; });

  // Keyboard
  document.addEventListener('keydown', e=>{
    if(!lb.classList.contains('open')) return;
    if(e.key==='Escape') closeLightbox();
    if(e.key==='+'||e.key==='=') lbZoom(0.25);
    if(e.key==='-') lbZoom(-0.25);
    if(e.key==='r'||e.key==='R') lbReset();
  });
})();

/* ══════════════════════════════════════
   CONTACT FORM
══════════════════════════════════════ */
function submitContactForm(){
  const first=document.getElementById('cf-firstname').value.trim();
  const email=document.getElementById('cf-email').value.trim();
  const msg=document.getElementById('cf-message').value.trim();
  if(!first||!email||!msg){alert('Please fill in your name, email, and message.');return;}
  document.getElementById('contact-form').innerHTML=`
    <div class="flex flex-col items-center justify-center gap-5 py-10 text-center">
      <div class="w-20 h-20 rounded-full bg-green-100 flex items-center justify-center">
        <i class="fas fa-check-circle text-green-500" style="font-size:2.5rem"></i>
      </div>
      <div>
        <div class="text-xl font-bold sora text-gray-900 mb-2">Message Sent!</div>
        <div class="t-lg text-gray-500">Thanks, ${first}! We'll get back to you at <strong>${email}</strong> soon.</div>
      </div>
    </div>`;
}
</script>
</body>
</html>