<?php
require_once __DIR__ . '/../middleware/resident_auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/payment_helpers.php';
require_once __DIR__ . '/../includes/request_feedback.php';
require_once __DIR__ . '/../includes/resident_rewards.php';
require_once __DIR__ . '/../includes/request_dispute_helpers.php';
require_once __DIR__ . '/../config/sms.php';
if ($_SESSION['role'] === 'leader') { header('Location: /disbasura/leader/dashboard.php'); exit; }

$db    = get_db();
ensure_pickup_payment_tables($db);
ensure_request_feedback_table($db);
ensure_request_disputes_table($db);
$paymentSettings = get_pickup_payment_settings($db);
$uid   = $_SESSION['user_id'];
$sitio = $_SESSION['sitio'] ?? '';
$prefs = get_preferences($uid);
$lang  = get_lang($uid);

// Handle POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['submit_pickup_payment'])) {
        $rid = (int)($_POST['request_id'] ?? 0);
        $reqStmt = $db->prepare("SELECT * FROM requests WHERE id=? AND resident_id=? AND status='approved'");
        $reqStmt->execute([$rid, $uid]); $req = $reqStmt->fetch();
        $latest = $req ? get_latest_pickup_payment($db, $rid) : null;
        $method = (string)($_POST['payment_method'] ?? 'qrph');
        if (!in_array($method, ['cash', 'qrph'], true)) $method = '';
        $methodEnabled = $method === 'cash' ? !empty($paymentSettings['allow_cash'])
            : ($method === 'qrph' && !empty($paymentSettings['allow_qrph']));
        if ($req && is_pickup_payment_required($paymentSettings) && $methodEnabled && (!$latest || $latest['status'] === 'rejected')) {
            $reference = trim($_POST['reference_number'] ?? '');
            $proof = null;
            if ($method === 'qrph') {
                if (!empty($_FILES['payment_proof']['name']) && ($_FILES['payment_proof']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    $proof = save_upload($_FILES['payment_proof'], "payment_{$rid}_{$uid}");
                }
                if (!$proof || $reference === '') {
                    $_SESSION['payment_error'] = 'For manual QR Ph payments, add the transaction reference and upload a clear receipt photo.';
                    header('Location: /disbasura/resident/dashboard.php'); exit;
                }
            }
            $db->prepare("INSERT INTO pickup_payments (request_id,resident_id,amount,method,reference_number,proof_photo,status) VALUES (?,?,?,?,?,?,'pending')")
                ->execute([$rid, $uid, (float)$paymentSettings['fee'], $method, $reference ?: null, $proof]);
            $paymentId = (int)$db->lastInsertId();
            notify_sitio_leaders($db, (string)$req['sitio'], "Resident submitted payment for special pickup request #{$rid}; please verify it.", 'Payment awaiting review');
            notify_user($db, $uid, 'Your payment submission is waiting for your Sitio Leader to verify.');
        }
        header('Location: /disbasura/resident/dashboard.php'); exit;
    }
    if (isset($_POST['cancel_request'])) {
        $rid = (int)$_POST['rid'];
        $db->prepare("DELETE FROM requests WHERE id=? AND resident_id=? AND status='pending'")->execute([$rid,$uid]);
        header('Location: /disbasura/resident/dashboard.php'); exit;
    }
    if (isset($_POST['submit_resident_proof'])) {
        $sid = (int)$_POST['schedule_id'];
        // Verify this schedule belongs to resident's sitio
        $sched = $db->prepare("SELECT * FROM schedules WHERE id=? AND sitio=?");
        $sched->execute([$sid, $sitio]);
        $sched = $sched->fetch();
        if ($sched && isset($_FILES['resident_proof']) && $_FILES['resident_proof']['error']===UPLOAD_ERR_OK) {
            $fname = save_upload($_FILES['resident_proof'], "res_proof_{$sid}_{$uid}");
            if ($fname) {
                $db->prepare("UPDATE schedules SET resident_proof_photo=? WHERE id=?")->execute([$fname, $sid]);
                notify_all_admins($db, "📸 Resident submitted proof photo for schedule in {$sched['sitio']} — {$sched['waste_type']}.");
                notify_user($db, $uid, "✅ Your proof photo for {$sched['sitio']} ({$sched['waste_type']}) has been submitted to the admin.");
            }
        }
        header('Location: /disbasura/resident/dashboard.php'); exit;
    }
    if (isset($_POST['submit_request_proof'])) {
        $rid = (int)$_POST['request_id'];
        // Ensure column exists
        try { $db->exec("ALTER TABLE requests ADD COLUMN IF NOT EXISTS resident_proof_photo VARCHAR(500) DEFAULT NULL"); } catch(Exception $e){}
        $req = $db->prepare("SELECT * FROM requests WHERE id=? AND resident_id=?");
        $req->execute([$rid, $uid]);
        $req = $req->fetch();
        if ($req && isset($_FILES['request_proof']) && $_FILES['request_proof']['error']===UPLOAD_ERR_OK) {
            $fname = save_upload($_FILES['request_proof'], "reqres_proof_{$rid}_{$uid}");
            if ($fname) {
                $db->prepare("UPDATE requests SET resident_proof_photo=? WHERE id=?")->execute([$fname, $rid]);
                notify_all_admins($db, "📸 Resident submitted proof for pickup request #{$rid} in {$req['sitio']} — {$req['waste_type']}. Collector: ".($req['collector_id'] ? "assigned" : "unassigned").".");
                notify_user($db, $uid, "✅ Your proof photo for pickup request in {$req['sitio']} has been submitted to the admin.");
            }
        }
        header('Location: /disbasura/resident/dashboard.php'); exit;
    }
    if (isset($_POST['save_lang'])) {
        $language = $_POST['language'] ?? 'en';
        if (!in_array($language, ['en', 'fil', 'ceb'], true)) $language = 'en';
        save_preferences($uid, $prefs['dark_mode'], $language);
        header('Location: /disbasura/resident/dashboard.php'); exit;
    }
    if (isset($_POST['toggle_dark'])) {
        save_preferences($uid, $prefs['dark_mode'] ? 0 : 1, $prefs['language']);
        header('Location: /disbasura/resident/dashboard.php'); exit;
    }
    if (isset($_POST['save_prefs'])) {
        $language = $_POST['language'] ?? 'en';
        if (!in_array($language, ['en', 'fil', 'ceb'], true)) $language = 'en';
        save_preferences($uid, isset($_POST['dark_mode'])?1:0, $language);
        header('Location: /disbasura/resident/dashboard.php'); exit;
    }
}

// Data
// Auto-migrate: ensure optional columns exist
foreach ([
    "ALTER TABLE requests ADD COLUMN IF NOT EXISTS proof_photo VARCHAR(500) DEFAULT NULL",
    "ALTER TABLE requests ADD COLUMN IF NOT EXISTS completed_at DATETIME DEFAULT NULL",
    "ALTER TABLE requests ADD COLUMN IF NOT EXISTS resident_proof_photo VARCHAR(500) DEFAULT NULL",
    "ALTER TABLE schedules ADD COLUMN IF NOT EXISTS resident_proof_photo VARCHAR(500) DEFAULT NULL",
] as $sql) { try { $db->exec($sql); } catch(Exception $e){} }
// Fix ENUM if 'assigned' is missing
try { $db->exec("ALTER TABLE requests MODIFY COLUMN status ENUM('pending','leader_approved','approved','rejected','completed','assigned') NOT NULL DEFAULT 'pending'"); } catch(Exception $e){}
try { $db->exec("UPDATE requests SET status='assigned' WHERE collector_id IS NOT NULL AND (status='' OR status IS NULL)"); } catch(Exception $e){}

$my_requests = $db->prepare("SELECT r.*,c.full_name as collector_name FROM requests r LEFT JOIN collectors c ON r.collector_id=c.id WHERE r.resident_id=? ORDER BY r.created_at DESC");
$my_requests->execute([$uid]); $my_requests = $my_requests->fetchAll();

// Weekly schedule — show all sitios, highlight own
$upcoming_schedules = $db->prepare("SELECT s.*,c.full_name AS collector_name FROM schedules s LEFT JOIN collectors c ON s.collector_id=c.id WHERE s.sitio=? AND DATE(s.scheduled_at)>=CURDATE() ORDER BY s.scheduled_at ASC");
$upcoming_schedules->execute([$sitio]); $upcoming_schedules = $upcoming_schedules->fetchAll();

// Recent one-time schedules for resident's sitio (from schedules table — admin-created)
$schedules = $db->prepare("SELECT s.*,c.full_name as collector_name FROM schedules s LEFT JOIN collectors c ON s.collector_id=c.id WHERE s.sitio=? AND DATE(s.scheduled_at)<CURDATE() AND DATE(s.scheduled_at)>=DATE_SUB(CURDATE(),INTERVAL 30 DAY) ORDER BY s.scheduled_at DESC LIMIT 15");
$schedules->execute([$sitio]); $schedules = $schedules->fetchAll();

$disputeHasUserId = (bool)$db->query("SHOW COLUMNS FROM disputes LIKE 'user_id'")->fetch();
if ($disputeHasUserId) {
    $my_dispute_ids = $db->prepare("SELECT schedule_id FROM disputes WHERE user_id=?");
    $my_dispute_ids->execute([$uid]);
} else {
    // Legacy dispute tables cannot distinguish which resident filed a dispute.
    $my_dispute_ids = $db->query('SELECT schedule_id FROM disputes');
}
$my_dispute_ids = array_column($my_dispute_ids->fetchAll(),'schedule_id');

$feedbackColumns = array_column($db->query('SHOW COLUMNS FROM feedback')->fetchAll(), 'Field');
$feedbackUserColumn = null;
foreach (['user_id', 'rated_by', 'resident_id'] as $candidate) {
    if (in_array($candidate, $feedbackColumns, true)) { $feedbackUserColumn = $candidate; break; }
}
if ($feedbackUserColumn) {
    $my_feedback_ids = $db->prepare("SELECT schedule_id FROM feedback WHERE `$feedbackUserColumn`=?");
    $my_feedback_ids->execute([$uid]);
} else {
    // Legacy feedback tables without a resident reference can only store one
    // rating per schedule, so treat those schedules as already rated.
    $my_feedback_ids = $db->query('SELECT schedule_id FROM feedback');
}
$my_feedback_ids = array_column($my_feedback_ids->fetchAll(),'schedule_id');
$my_pickup_feedback = $db->prepare('SELECT request_id FROM pickup_request_feedback WHERE resident_id=?');
$my_pickup_feedback->execute([$uid]);
$my_pickup_feedback_ids = array_map('intval', array_column($my_pickup_feedback->fetchAll(), 'request_id'));
$my_pickup_disputes_stmt = $db->prepare('SELECT request_id,status FROM pickup_request_disputes WHERE resident_id=?');
$my_pickup_disputes_stmt->execute([$uid]);
$my_pickup_disputes = [];
foreach ($my_pickup_disputes_stmt->fetchAll() as $pickupDispute) $my_pickup_disputes[(int)$pickupDispute['request_id']] = $pickupDispute['status'];

$unread = get_unread_count($uid);

$announcements = $db->prepare("SELECT * FROM announcements WHERE sitio IS NULL OR sitio=? ORDER BY created_at DESC LIMIT 5");
$announcements->execute([$sitio]); $announcements = $announcements->fetchAll();

ensure_resident_rewards_table($db);
$rewardStmt = $db->prepare('SELECT COALESCE(SUM(points),0) FROM resident_reward_events WHERE user_id=?');
$rewardStmt->execute([$uid]);
$residentPoints = (int)$rewardStmt->fetchColumn();
$residentBadge = $residentPoints >= 100 ? $lang['reward_badge_champion'] : ($residentPoints >= 30 ? $lang['reward_badge_active'] : $lang['reward_badge_starter']);
$nextRewardGoal = $residentPoints >= 100 ? 100 : ($residentPoints >= 30 ? 100 : 30);
$progressStart = $residentPoints >= 100 ? 100 : ($residentPoints >= 30 ? 30 : 0);
$rewardProgress = $residentPoints >= 100 ? 100 : (int)round(min(1, max(0, ($residentPoints - $progressStart) / max(1, $nextRewardGoal - $progressStart))) * 100);

$dark = $prefs['dark_mode'] ? 'dark' : '';
?>
<!DOCTYPE html>
<html lang="<?= e(in_array(($prefs['language'] ?? 'en'), ['en', 'fil', 'ceb'], true) ? $prefs['language'] : 'en') ?>" class="<?= $dark ?>">
<head><link rel="icon" type="image/png" href="/disbasura/assets/images/disbasura-icon.png">
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>DisBasura</title>
  <link rel="stylesheet" href="/disbasura/assets/css/base.css"/>
  <link rel="stylesheet" href="/disbasura/assets/css/dashboard.css"/>
  <style>
    /* ── Dark mode vars ── */
    html.dark{--bg-page:#0d1f14;--bg-card:#152b1e;--bg-sidebar:#0f2318;--text-dark:#e2f0e8;--text-mid:#8baa96;--border:#243d2c;--border-light:#1e3328}
    html.dark body{background:var(--bg-page);color:var(--text-dark)}
    html.dark .res-sidebar{background:var(--bg-sidebar)!important;border-color:var(--border)!important}
    html.dark .res-main{background:var(--bg-page)!important}
    html.dark .panel,html.dark .stat-card{background:var(--bg-card)!important;border-color:var(--border)!important}
    html.dark table th,html.dark table td{border-color:var(--border)!important;color:var(--text-dark)}
    html.dark .sched-row-own{background:rgba(45,134,83,.18)!important}
    html.dark input,html.dark select,html.dark textarea{background:#152b1e!important;border-color:var(--border)!important;color:var(--text-dark)!important}
    html.dark .sidebar-nav a{color:#8baa96}
    html.dark .sidebar-nav a:hover,html.dark .sidebar-nav a.active{background:rgba(45,134,83,.25);color:#e2f0e8}

    /* ── Layout ── */
    *{box-sizing:border-box;margin:0;padding:0}
    body{background:#f0f6f3;min-height:100vh;font-family:'Plus Jakarta Sans','Inter',sans-serif}
    .res-layout{display:flex;min-height:100vh}

    /* ── Sidebar ── */
    .res-sidebar{width:240px;flex-shrink:0;background:#fff;border-right:1px solid #e4ede8;display:flex;flex-direction:column;position:sticky;top:0;height:100vh;overflow-y:auto}
    .sidebar-brand{padding:1.5rem 1.25rem 1rem;border-bottom:1px solid #e4ede8}
    .sidebar-brand-inner{display:flex;align-items:center;gap:.65rem;width:100%}
    .sidebar-brand-inner>div{flex:1;min-width:0}
    .sidebar-logo{width:36px;height:36px;background:linear-gradient(135deg,#1e5c38,#2d8653);border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:1.2rem;flex-shrink:0}
    .sidebar-brand h2{font-size:1rem;font-weight:800;color:#1a3a2a;line-height:1.1}
    .sidebar-brand p{font-size:.7rem;color:#7aab8a;margin-top:.1rem}
    .sidebar-user{padding:.85rem 1.25rem;border-bottom:1px solid #e4ede8}
    .sidebar-user a{display:flex;align-items:center;gap:.65rem;text-decoration:none;border-radius:10px;padding:.35rem .5rem;margin:-.35rem -.5rem;transition:background .16s}
    .sidebar-user a:hover{background:rgba(30,107,60,.07);text-decoration:none}
    html.dark .sidebar-user a:hover{background:rgba(45,134,83,.15)}
    .sidebar-avatar{width:36px;height:36px;border-radius:50%;background:linear-gradient(135deg,#1e5c38,#2d8653);display:flex;align-items:center;justify-content:center;font-size:.95rem;font-weight:800;color:#fff;flex-shrink:0}
    .sidebar-user-info{margin-left:.65rem;overflow:hidden}
    .sidebar-user-info strong{font-size:.82rem;font-weight:700;color:#1a3a2a;display:block;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    .sidebar-user-info span{font-size:.72rem;color:#7aab8a}
    .sidebar-nav{flex:1;padding:.75rem .75rem}
    .sidebar-nav a{display:flex;align-items:center;gap:.65rem;padding:.62rem .85rem;border-radius:10px;text-decoration:none;font-size:.84rem;font-weight:600;color:#4a7a5a;margin-bottom:.2rem;transition:all .16s;position:relative}
    .sidebar-nav a:hover{background:#f0faf4;color:#1a3a2a}
    .sidebar-nav a.active{background:#e8f5ee;color:#1a3a2a}
    .sidebar-nav a .nav-icon{font-size:1rem;width:22px;text-align:center;flex-shrink:0}
    .notif-badge{position:absolute;right:.75rem;background:#e74c3c;color:#fff;border-radius:20px;font-size:.62rem;padding:.1rem .4rem;font-weight:800;line-height:1.4}
    .sidebar-bottom{position:sticky;bottom:0;z-index:20;flex-shrink:0;padding:.65rem .85rem calc(.65rem + env(safe-area-inset-bottom));border-top:1px solid #e4ede8;background:#fff}
    html.dark .sidebar-bottom{background:var(--bg-sidebar);border-color:var(--border)}
    .sb-bottom-row{display:flex;align-items:center;gap:.4rem;margin-bottom:.45rem}
    .sb-icon-btn{display:inline-flex;align-items:center;justify-content:center;gap:.3rem;padding:.4rem .7rem;border:1.5px solid #d4e6db;border-radius:8px;background:transparent;cursor:pointer;font-size:.75rem;font-weight:600;color:#4a7a5a;font-family:inherit;transition:all .16s;white-space:nowrap;flex:1}
    .sb-icon-btn:hover{background:#f0faf4;border-color:#2d8653;color:#1a3a2a}
    html.dark .sb-icon-btn{border-color:rgba(255,255,255,.15);color:#8baa96}
    html.dark .sb-icon-btn:hover{background:rgba(45,134,83,.15);border-color:rgba(76,175,128,.4);color:#e2f0e8}
    .sb-lang-select{flex:0 0 auto;border:1.5px solid #d4e6db;border-radius:8px;padding:.4rem .45rem;font-size:.75rem;background:transparent;color:#4a7a5a;font-family:inherit;cursor:pointer;max-width:72px}
    html.dark .sb-lang-select{border-color:rgba(255,255,255,.15);background:transparent;color:#8baa96}
    .signout-btn{position:relative;z-index:1;display:flex;align-items:center;justify-content:center;gap:.4rem;width:100%;min-height:42px;padding:.55rem;border:1.5px solid rgba(192,57,43,.38);border-radius:8px;background:#fff6f5;cursor:pointer;font-size:.8rem;font-weight:700;color:#a93226;font-family:inherit;text-decoration:none;transition:all .16s;white-space:nowrap}
    .signout-btn:hover{background:#fdecea;border-color:var(--red);text-decoration:none}
    html.dark .signout-btn{background:rgba(192,57,43,.12);border-color:rgba(255,130,118,.45);color:#ff9f96}
    html.dark .signout-btn:hover{background:rgba(192,57,43,.22)}

    /* ── Main content ── */
    .res-main{flex:1;padding:1.75rem 2rem;overflow-y:auto;min-width:0}
    .page-greeting h1{font-size:1.35rem;font-weight:800;color:#1a3a2a;margin-bottom:.2rem}
    html.dark .page-greeting h1{color:var(--text-dark)}
    .page-greeting p{font-size:.83rem;color:#7aab8a}

    /* ── Panels ── */
    .panel{background:#fff;border-radius:14px;border:1px solid #e4ede8;margin-bottom:1.25rem;overflow:hidden}
    html.dark .panel{background:var(--bg-card);border-color:var(--border)}
    .panel-hd{padding:.85rem 1.25rem;border-bottom:1px solid #e4ede8;display:flex;align-items:center;justify-content:space-between}
    html.dark .panel-hd{border-color:var(--border)}
    .panel-hd h3{font-size:.9rem;font-weight:700;color:#1a3a2a}
    html.dark .panel-hd h3{color:var(--text-dark)}

    /* ── Schedule table ── */
    .sched-table{width:100%;border-collapse:collapse;font-size:.82rem}
    .sched-table th{padding:.55rem .85rem;text-align:left;color:#7aab8a;font-weight:600;border-bottom:2px solid #e4ede8;white-space:nowrap}
    .sched-table td{padding:.6rem .85rem;border-bottom:1px solid #f0f5f2;vertical-align:middle}
    html.dark .sched-table th{color:#5a8a6a;border-color:var(--border)}
    html.dark .sched-table td{border-color:var(--border);color:var(--text-dark)}
    .sched-row-own{background:#f2faf5}
    .sched-row-own td:first-child{font-weight:700}
    .today-pill{font-size:.68rem;background:#1e6b3c;color:#fff;border-radius:20px;padding:.1rem .45rem;margin-left:.35rem;vertical-align:middle}
    .own-pill{font-size:.68rem;background:#e8f5ee;color:#1e6b3c;border:1px solid #b6d9c3;border-radius:20px;padding:.1rem .45rem;margin-left:.35rem;vertical-align:middle;font-weight:700}

    /* ── Request items ── */
    .req-item{display:flex;align-items:center;justify-content:space-between;padding:.75rem 1.25rem;border-bottom:1px solid #f0f5f2;gap:.75rem;flex-wrap:wrap}
    html.dark .req-item{border-color:var(--border)}
    .req-item:last-child{border-bottom:none}
    .req-meta strong{font-size:.85rem;font-weight:700;color:#1a3a2a;display:block}
    html.dark .req-meta strong{color:var(--text-dark)}
    .req-meta span{font-size:.75rem;color:#7aab8a}
    .req-actions{min-width:0}

    /* ── Announcement ── */
    .ann-item{padding:.7rem 1.25rem;border-bottom:1px solid #f0f5f2}
    html.dark .ann-item{border-color:var(--border)}
    .ann-item:last-child{border-bottom:none}

    /* Responsive */
    /* Ham btn — hidden on desktop, shown on mobile via media query */
    .res-ham-btn{display:flex;flex-direction:column;justify-content:center;gap:4px;position:static;z-index:1000;width:32px;height:32px;padding:6px;background:#2d8653;border:none;border-radius:8px;cursor:pointer;box-shadow:0 2px 7px rgba(45,134,83,.22);flex-shrink:0;margin-left:auto;margin-right:.2rem}
    .sidebar-brand-inner .res-ham-btn{margin-left:0;margin-right:0}
    .sidebar-layout-tools .res-ham-btn{margin-left:.5rem;margin-right:0}
    .res-ham-btn span{display:block;width:100%;height:2.5px;background:#fff;border-radius:2px}
    /* Resident overlay */
    .res-mob-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.52);z-index:199;cursor:pointer}
    .res-mob-overlay.show{display:block}
    @media(max-width:768px){
      .res-ham-btn{display:flex!important}
      .res-sidebar{position:fixed!important;left:-260px;top:0;height:100vh!important;height:100dvh!important;max-height:100dvh;z-index:200;transition:left .3s cubic-bezier(.4,0,.2,1);box-shadow:none;overflow-y:auto;width:240px}
      .res-sidebar.open{left:0!important;box-shadow:6px 0 30px rgba(0,0,0,.4)}
      .res-main{width:100%!important;padding:1.25rem}
      .req-item{align-items:flex-start}
      .req-actions{width:100%;flex:1 1 100%;flex-shrink:1!important;align-items:stretch!important}
      .pickup-payment-form{display:grid!important;grid-template-columns:minmax(0,1fr);width:100%;min-width:0;gap:.6rem!important}
      .pickup-payment-form select,.pickup-payment-form input,.pickup-payment-form button{box-sizing:border-box;width:100%!important;max-width:100%!important;min-width:0;min-height:44px}
      .payment-qr-fields{width:100%;flex-direction:column;align-items:stretch!important;gap:.55rem!important}
      .payment-qr-fields input[type=file]{padding:.5rem;background:var(--bg-card);border-radius:8px}
      .pickup-payment-form .btn-approve{display:block;min-height:46px}
    }

    @keyframes fadeUp{from{opacity:0;transform:translateY(10px)}to{opacity:1;transform:translateY(0)}}
    .fade-up{animation:fadeUp .3s ease forwards}
    .star-btn{background:none;border:none;font-size:1.4rem;cursor:pointer;color:#d4e6db;transition:color .15s;padding:0 .1rem}
    .star-btn:hover,.star-btn.active{color:#f5a623}

    /* ── Weekly schedule grouped cards ── */
    .day-group{margin-bottom:.85rem;border-radius:12px;overflow:hidden;border:1px solid #e4ede8}
    html.dark .day-group{border-color:var(--border)}
    .day-group-header{display:flex;align-items:center;gap:.75rem;padding:.7rem 1.1rem;background:#f5faf7;border-bottom:1px solid #e4ede8}
    html.dark .day-group-header{background:rgba(30,83,56,.25);border-color:var(--border)}
    .day-group-header.is-today{background:linear-gradient(90deg,#e8f5ee,#f0faf5);border-bottom-color:#b6d9c3}
    html.dark .day-group-header.is-today{background:rgba(45,134,83,.2)}
    .day-badge{display:flex;flex-direction:column;align-items:center;justify-content:center;width:46px;height:46px;border-radius:10px;background:#fff;border:1.5px solid #d4e6db;flex-shrink:0}
    html.dark .day-badge{background:rgba(255,255,255,.07);border-color:var(--border)}
    .day-badge.today-badge{background:#1e6b3c;border-color:#1e6b3c}
    .day-badge .day-num{font-family:'Plus Jakarta Sans',sans-serif;font-size:1.1rem;font-weight:800;color:#1a3a2a;line-height:1}
    html.dark .day-badge .day-num{color:var(--text-dark)}
    .day-badge.today-badge .day-num{color:#fff}
    .day-badge .day-mon{font-size:.6rem;font-weight:700;text-transform:uppercase;color:#7aab8a;letter-spacing:.04em;margin-top:.1rem}
    .day-badge.today-badge .day-mon{color:rgba(255,255,255,.75)}
    .day-header-info h4{font-family:'Plus Jakarta Sans',sans-serif;font-size:.9rem;font-weight:800;color:#1a3a2a;margin-bottom:.05rem}
    html.dark .day-header-info h4{color:var(--text-dark)}
    .day-header-info p{font-size:.74rem;color:#7aab8a}
    .sched-entry{display:flex;align-items:center;justify-content:space-between;padding:.6rem 1.1rem;border-bottom:1px solid #f0f5f2;gap:.5rem;flex-wrap:wrap}
    html.dark .sched-entry{border-color:var(--border)}
    .sched-entry:last-child{border-bottom:none}
    .sched-entry.mine{background:#f2faf5}
    html.dark .sched-entry.mine{background:rgba(45,134,83,.1)}
    .sched-entry-left{display:flex;align-items:center;gap:.55rem;flex:1;min-width:0}
    .sched-time-chip{display:flex;align-items:center;justify-content:center;padding:.22rem .55rem;background:#e8f5ee;color:#1e6b3c;border-radius:6px;font-size:.72rem;font-weight:700;white-space:nowrap;flex-shrink:0}
    html.dark .sched-time-chip{background:rgba(45,134,83,.25);color:#7ee8b0}
    .sched-sitio{font-size:.84rem;font-weight:600;color:#1a3a2a}
    html.dark .sched-sitio{color:var(--text-dark)}
    .sched-entry-right{display:flex;align-items:center;gap:.45rem;flex-shrink:0}
  </style>
</head>
<body>
<div class="res-layout">

  <!-- ══ SIDEBAR ══ -->
  <aside class="res-sidebar">
    <!-- Brand -->
    <div class="sidebar-brand">
      <div class="sidebar-brand-inner">
        <img class="panel-brand-logo" width="40" height="40" src="/disbasura/assets/images/disbasura-logo.png" alt="DisBasura logo">
        <div>
          <h2>DisBasura</h2>
          <p>Resident Portal</p>
        </div>
      </div>
    </div>

    <!-- User info -->
    <div class="sidebar-user">
      <a href="/disbasura/resident/profile.php" style="display:flex;align-items:center;gap:.65rem;text-decoration:none;flex:1;min-width:0">
        <?php
          // Show profile photo if set
          $res_profile_photo = null;
          try {
            $rpp = $db->prepare("SELECT profile_photo FROM users WHERE id=?");
            $rpp->execute([$uid]);
            $res_profile_photo = $rpp->fetchColumn();
          } catch(Exception $e) {}
        ?>
        <?php if ($res_profile_photo): ?>
          <img src="/disbasura/uploads/<?= e($res_profile_photo) ?>" alt="" style="width:36px;height:36px;border-radius:50%;object-fit:cover;border:2px solid rgba(255,255,255,.25);flex-shrink:0"/>
        <?php else: ?>
          <div class="sidebar-avatar"><?= strtoupper(substr($_SESSION['full_name'],0,1)) ?></div>
        <?php endif; ?>
        <div class="sidebar-user-info">
          <strong><?= e($_SESSION['full_name']) ?></strong>
          <span>📍 <?= e($sitio) ?></span>
        </div>
      </a>
    </div>

    <!-- Nav -->
    <nav class="sidebar-nav">
      <a href="/disbasura/resident/dashboard.php" class="active">
        <span class="nav-icon">🏠</span> <?= $lang['dashboard'] ?>
      </a>
      <a href="/disbasura/resident/submit-request.php" style="position:relative">
        <span class="nav-icon">🚛</span> <?= $lang['submit_request'] ?>
        <?php
          $pending_req_count = count(array_filter($my_requests, fn($r) => in_array($r['status'],['pending','assigned','approved'])));
          if($pending_req_count > 0):
        ?><span class="notif-badge"><?= $pending_req_count > 99 ? '99+' : $pending_req_count ?></span><?php endif; ?>
      </a>
      <a href="/disbasura/resident/tracker.php">
        <span class="nav-icon">📍</span> <?= $lang['live_tracker'] ?>
      </a>
      <a href="/disbasura/resident/notifications.php" style="position:relative">
        <span class="nav-icon">🔔</span> <?= $lang['notifications'] ?>
        <?php if($unread>0): ?><span class="notif-badge"><?= $unread > 99 ? '99+' : $unread ?></span><?php endif; ?>
      </a>
    </nav>

    <!-- Bottom controls -->
    <div class="sidebar-bottom">
      <!-- Keep sign out before the preferences so it remains visible on short screens. -->
      <a href="/disbasura/logout.php?role=resident" class="signout-btn">
        <svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
        <?= $lang['sign_out'] ?>
      </a>
      <!-- Row: dark mode + language side by side -->
      <div class="sb-bottom-row">
        <form method="POST" style="display:contents">
          <input type="hidden" name="toggle_dark" value="1">
          <button type="submit" class="sb-icon-btn">
            <?= $prefs['dark_mode'] ? '☀️ Light' : '🌙 Dark' ?>
          </button>
        </form>
        <form method="POST" style="display:contents">
          <input type="hidden" name="save_lang" value="1">
          <select name="language" onchange="this.form.submit()" class="sb-lang-select">
            <option value="en"  <?= $prefs['language']==='en' ?'selected':'' ?>>🇬🇧 EN</option>
            <option value="fil" <?= $prefs['language']==='fil'?'selected':'' ?>>🇵🇭 FIL</option>
            <option value="ceb" <?= $prefs['language']==='ceb'?'selected':'' ?>>🇵🇭 CEB</option>
          </select>
        </form>
      </div>
    </div>
  </aside>

  <!-- ══ MAIN ══ -->
  <main class="res-main">

    <!-- Greeting -->
    <div class="page-greeting fade-up" style="margin-bottom:1.5rem">
      <h1><?= $lang['welcome'] ?>, <?= e($_SESSION['full_name']) ?> 👋</h1>
      <p>📍 <?= e($sitio) ?></p>
    </div>

    <section class="panel fade-up" aria-labelledby="participation-title" style="margin-bottom:1.25rem;border-left:4px solid #e9a51d">
      <div style="display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap">
        <div>
          <h2 id="participation-title" style="font-size:1rem;margin:0 0 .3rem;color:var(--text-dark)"><?= e($lang['reward_title']) ?></h2>
          <p style="font-size:.82rem;color:var(--text-mid);margin:0"><?= e($lang['reward_badge']) ?>: <strong><?= e($residentBadge) ?></strong></p>
        </div>
        <div style="text-align:right"><strong style="font-size:1.5rem;color:#18804b"><?= $residentPoints ?></strong><div style="font-size:.75rem;color:var(--text-mid)"><?= e($lang['reward_points']) ?></div></div>
      </div>
      <div style="height:9px;margin-top:.8rem;border-radius:99px;background:#e8f1eb;overflow:hidden" role="progressbar" aria-label="<?= e($lang['reward_progress']) ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $rewardProgress ?>"><div style="height:100%;width:<?= $rewardProgress ?>%;border-radius:inherit;background:linear-gradient(90deg,#2d8653,#e9a51d);transition:width .3s"></div></div>
      <p style="font-size:.73rem;color:var(--text-mid);margin:.4rem 0 0"><?= $residentPoints >= 100 ? e($lang['reward_max_badge']) : e(sprintf($lang['reward_next'], max(0, $nextRewardGoal - $residentPoints))) ?></p>
      <p style="font-size:.72rem;color:var(--text-light);margin:.45rem 0 0"><?= e($lang['reward_how']) ?></p>
    </section>

    <!-- Announcements -->
    <?php if($announcements): ?>
    <div class="panel fade-up" style="border-left:4px solid #f5a623;margin-bottom:1.25rem">
      <div class="panel-hd"><h3>📢 <?= $lang['announcements'] ?></h3></div>
      <?php foreach($announcements as $ann): ?>
      <div class="ann-item">
        <strong style="font-size:.85rem"><?= e($ann['title']) ?></strong>
        <p style="font-size:.8rem;color:#7aab8a;margin-top:.15rem"><?= e($ann['message']) ?></p>
        <span style="font-size:.7rem;color:#aac4b2"><?= fmt_date($ann['created_at']) ?></span>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Collection Schedule: only dates created by the admin for this sitio -->
    <div class="panel fade-up">
      <div class="panel-hd">
        <h3>&#128197; <?= e($lang['my_schedule']) ?></h3>
        <span style="font-size:.75rem;color:#7aab8a">Schedules set by your admin</span>
      </div>
      <?php if ($upcoming_schedules): ?>
      <div style="overflow-x:auto;padding:.25rem .85rem .85rem">
        <table class="sched-table">
          <thead><tr><th>Date &amp; Time</th><th>Waste Type</th><th>Collector</th><th>Status</th><th>Action</th></tr></thead>
          <tbody>
          <?php foreach ($upcoming_schedules as $s): ?>
          <tr>
            <td><?= fmt_date($s['scheduled_at']) ?></td>
            <td><?= e($s['waste_type']) ?></td>
            <td style="color:#7aab8a"><?= e($s['collector_name'] ?? 'Not assigned') ?></td>
            <td><span class="badge <?= e($s['status']) ?>"><?= e($s['status']) ?></span></td>
            <td style="white-space:nowrap;vertical-align:middle">
              <?php if ($s['status'] === 'completed'): ?>
                <?php if (!in_array($s['id'], $my_feedback_ids)): ?>
                <button onclick="openFeedback(<?= (int)$s['id'] ?>)" style="font-size:.73rem;background:#fff3e0;color:#f5a623;border:1px solid #fdd9a0;border-radius:20px;padding:.25rem .65rem;cursor:pointer;font-family:inherit;font-weight:700">⭐ Rate</button>
                <?php else: ?>
                <span style="font-size:.72rem;color:#f5a623;font-weight:700;background:#fff3e0;padding:.2rem .6rem;border-radius:20px;border:1px solid #fdd9a0">⭐ Rated</span>
                <?php endif; ?>
                <a href="/disbasura/resident/dispute.php?sid=<?= (int)$s['id'] ?>" style="display:inline-flex;align-items:center;gap:.3rem;background:#fff0ed;color:#a52a1a;border:1px solid #efb5aa;border-radius:20px;padding:.3rem .75rem;text-decoration:none;font-size:.75rem;font-weight:800">Report Issue</a>
                <?php if (empty($s['resident_proof_photo'])): ?>
                <button onclick="openResProof(<?= (int)$s['id'] ?>,'<?= htmlspecialchars($s['waste_type'], ENT_QUOTES) ?> — <?= htmlspecialchars($s['sitio'] ?? $sitio, ENT_QUOTES) ?>')" style="font-size:.73rem;background:#1e6b3c;color:#fff;border:none;border-radius:20px;padding:.3rem .7rem;cursor:pointer;font-family:inherit;font-weight:700">📷 Submit Photo Proof</button>
                <?php else: ?>
                <span style="font-size:.72rem;color:#1e6b3c;font-weight:700;background:#e8f5ee;padding:.2rem .6rem;border-radius:20px;border:1px solid #b6d9c3">📷 Proof Sent</span>
              <?php endif; ?>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php else: ?>
      <div style="padding:2rem;text-align:center;color:#7aab8a;font-size:.85rem">No collection schedules have been set for your sitio yet.</div>
      <?php endif; ?>
    </div>
    <!-- ── One-time Schedules for this sitio (admin-assigned) ── -->
    <?php if($schedules): ?>
    <div class="panel fade-up">
      <div class="panel-hd">
        <h3>🗓 <?= $lang['recent_schedules'] ?> <?= e($sitio) ?></h3>
      </div>
      <div style="overflow-x:auto">
        <table class="sched-table">
          <thead><tr>
            <th>Date & Time</th>
            <th>Type</th>
            <th>Collector</th>
            <th>Status</th>
            <th></th>
          </tr></thead>
          <tbody>
          <?php foreach($schedules as $s): ?>
          <tr>
            <td><?= fmt_date($s['scheduled_at']) ?></td>
            <td><?= e($s['waste_type']) ?></td>
            <td style="color:#7aab8a"><?= e($s['collector_name'] ?? '—') ?></td>
            <td><span class="badge <?= $s['status'] ?>"><?= e($s['status']) ?></span></td>
            <td style="white-space:nowrap;vertical-align:middle">
              <div style="display:flex;flex-wrap:wrap;gap:.3rem;align-items:center">
              <?php if($s['status']==='completed'): ?>
                <?php if(!in_array($s['id'],$my_feedback_ids)): ?>
                <button onclick="openFeedback(<?= $s['id'] ?>)" style="font-size:.73rem;background:#fff3e0;color:#f5a623;border:1px solid #fdd9a0;border-radius:20px;padding:.25rem .65rem;cursor:pointer;font-family:inherit;font-weight:700">⭐ Rate</button>
                <?php else: ?><span style="font-size:.72rem;color:#f5a623;font-weight:700;background:#fff3e0;padding:.2rem .6rem;border-radius:20px;border:1px solid #fdd9a0">⭐ Rated</span><?php endif; ?>
                <a class="schedule-dispute-action" href="/disbasura/resident/dispute.php?sid=<?= (int)$s['id'] ?>" style="display:inline-flex;align-items:center;gap:.3rem;background:#fff0ed;color:#a52a1a;border:1px solid #efb5aa;border-radius:20px;padding:.3rem .75rem;text-decoration:none;font-size:.75rem;font-weight:800">Report Issue</a>
              <?php endif; ?>
              <?php
                // Allow proof for completed, unverified, assigned, scheduled
                $proof_ok = in_array($s['status'], ['completed','unverified','assigned','scheduled']);
                $has_proof = !empty($s['resident_proof_photo']);
              ?>
              <?php if($proof_ok && !$has_proof): ?>
              <button onclick="openResProof(<?= $s['id'] ?>,'<?= htmlspecialchars($s['waste_type'],ENT_QUOTES) ?> — <?= htmlspecialchars($s['sitio'] ?? $sitio,ENT_QUOTES) ?>')"
                style="font-size:.75rem;background:#1e6b3c;color:#fff;border:none;border-radius:20px;padding:.3rem .8rem;cursor:pointer;font-family:inherit;font-weight:700;display:inline-flex;align-items:center;gap:.3rem">
                📷 Submit Proof
              </button>
              <?php elseif($has_proof): ?>
              <span style="font-size:.72rem;color:#1e6b3c;font-weight:700;background:#e8f5ee;padding:.25rem .65rem;border-radius:20px;border:1px solid #b6d9c3">📷 Proof Sent</span>
              <?php endif; ?>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>

    <!-- ── My Pickup Requests ── -->
    <div class="panel fade-up">
      <?php if (!empty($_SESSION['payment_error'])): ?><div style="margin-bottom:.75rem;color:#a33"><?= e((string)$_SESSION['payment_error']); unset($_SESSION['payment_error']); ?></div><?php endif; ?>
      <div class="panel-hd">
        <h3><?= $lang['my_requests'] ?></h3>
        <a href="/disbasura/resident/submit-request.php" style="font-size:.78rem;color:#1e6b3c;font-weight:700;text-decoration:none">+ <?= $lang['new_request'] ?></a>
      </div>
      <?php if($my_requests): foreach($my_requests as $r): ?>
      <?php $pickupPayment = get_latest_pickup_payment($db, (int)$r['id']); ?>
      <div class="req-item">
        <div class="req-meta" style="flex:1;min-width:0">
          <strong><?= e($r['waste_type']) ?></strong>
          <span>📍 <?= e($r['sitio']) ?> · 📅 <?= fmt_date($r['preferred_date']) ?></span>
          <?php if($r['collector_name']): ?><span>🚛 <?= e($r['collector_name']) ?></span><?php endif; ?>
          <?php if(!empty($r['note'])): ?><span>💬 <?= e($r['note']) ?></span><?php endif; ?>
        </div>
        <div class="req-actions" style="display:flex;flex-wrap:wrap;align-items:center;gap:.4rem;flex-shrink:0">
          <span class="badge <?= $r['status'] ?>"><?= e($r['status']) ?></span>
          <?php if (is_pickup_payment_required($paymentSettings) && in_array($r['status'], ['approved','assigned','completed'], true)): ?>
            <?php if ($pickupPayment && $pickupPayment['status']==='paid'): ?>
              <span class="badge completed">Paid · ₱<?= number_format((float)$pickupPayment['amount'],2) ?></span>
            <?php elseif ($pickupPayment && $pickupPayment['status']==='pending'): ?>
              <span class="badge pending">Payment pending verification</span>
            <?php elseif ($r['status']==='approved'): ?>
              <form method="POST" enctype="multipart/form-data" class="pickup-payment-form" style="display:flex;flex-wrap:wrap;gap:.35rem;align-items:center">
                <input type="hidden" name="request_id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="submit_pickup_payment" value="1">
                <select name="payment_method" onchange="this.form.querySelector('.payment-qr-fields').style.display=this.value==='qrph'?'flex':'none'" style="font:inherit;font-size:.72rem;border:1px solid #cfe2d5;border-radius:8px;padding:.35rem">
                  <?php if (!empty($paymentSettings['allow_qrph'])): ?><option value="qrph">QR Ph (manual review)</option><?php endif; ?>
                  <?php if (!empty($paymentSettings['allow_cash'])): ?><option value="cash">Cash at office</option><?php endif; ?>
                </select>
                <div class="payment-qr-fields" style="display:<?= !empty($paymentSettings['allow_qrph']) ? 'flex' : 'none' ?>;gap:.3rem;flex-wrap:wrap;align-items:center"><input name="reference_number" placeholder="Transaction reference" style="width:145px;font-size:.72rem"><input type="file" name="payment_proof" accept="image/*" style="max-width:145px;font-size:.7rem"></div>
                <button type="submit" class="btn-approve" style="font-size:.72rem;padding:.35rem .6rem">Pay ₱<?= number_format((float)$paymentSettings['fee'],2) ?></button>
              </form>
              <?php if ($pickupPayment && $pickupPayment['status']==='rejected'): ?><small style="width:100%;color:#a33">Previous attempt rejected<?= $pickupPayment['admin_note'] ? ': '.e($pickupPayment['admin_note']) : '' ?>. Submit a corrected payment below.</small><?php endif; ?>
              <?php if (!empty($paymentSettings['merchant_name'])): ?><small style="width:100%;color:var(--text-mid)">Payee: <?= e((string)$paymentSettings['merchant_name']) ?></small><?php endif; ?>
              <?php if (!empty($paymentSettings['instructions'])): ?><small style="width:100%;color:var(--text-mid)"><?= nl2br(e((string)$paymentSettings['instructions'])) ?></small><?php endif; ?>
              <?php if (!empty($paymentSettings['qr_image'])): ?><a href="/disbasura/uploads/<?= e($paymentSettings['qr_image']) ?>" target="_blank" style="font-size:.72rem">View barangay QR</a><?php endif; ?>
            <?php elseif ($pickupPayment && $pickupPayment['status']==='rejected'): ?>
              <span style="font-size:.72rem;color:#a33">Payment rejected<?= $pickupPayment['admin_note'] ? ': '.e($pickupPayment['admin_note']) : '' ?>. You may resubmit.</span>
            <?php else: ?><span style="font-size:.72rem;color:var(--text-mid)">Payment required before assignment</span><?php endif; ?>
          <?php endif; ?>
          <?php if($r['status']==='pending'): ?>
          <form method="POST" onsubmit="return confirm('Cancel this request?')" style="display:inline">
            <input type="hidden" name="cancel_request" value="1">
            <input type="hidden" name="rid" value="<?= $r['id'] ?>">
            <button type="submit" class="btn-reject" style="font-size:.72rem;padding:.25rem .6rem"><?= $lang['cancel'] ?></button>
          </form>
          <?php endif; ?>
          <?php if($r['status']==='completed'): ?>
            <?php $has_req_proof = !empty($r['resident_proof_photo']); ?>
            <?php if (isset($my_pickup_disputes[(int)$r['id']])): ?>
              <span style="font-size:.72rem;color:<?= $my_pickup_disputes[(int)$r['id']]==='pending'?'#916300':'#52627a' ?>;font-weight:700;background:<?= $my_pickup_disputes[(int)$r['id']]==='pending'?'#fff4d9':'#eef2f6' ?>;padding:.25rem .65rem;border-radius:20px;border:1px solid <?= $my_pickup_disputes[(int)$r['id']]==='pending'?'#f0d58b':'#d6dde5' ?>">⚠️ <?= $my_pickup_disputes[(int)$r['id']]==='pending'?'Dispute pending review':'Dispute reviewed' ?></span>
            <?php else: ?>
              <a href="/disbasura/resident/dispute.php?rid=<?= (int)$r['id'] ?>" style="font-size:.75rem;background:#fff0ed;color:#a52a1a;border:1px solid #efb5aa;border-radius:20px;padding:.3rem .8rem;text-decoration:none;font-weight:800">⚠️ Report Issue</a>
            <?php endif; ?>
            <?php if (!empty($r['collector_id'])): ?>
              <?php if (in_array((int)$r['id'], $my_pickup_feedback_ids, true)): ?>
                <span style="font-size:.72rem;color:#f5a623;font-weight:700;background:#fff3e0;padding:.25rem .65rem;border-radius:20px;border:1px solid #fdd9a0">⭐ Rated</span>
              <?php else: ?>
                <button type="button" onclick="openFeedback(<?= (int)$r['id'] ?>,'request')" style="font-size:.75rem;background:#fff3e0;color:#b87900;border:1px solid #fdd9a0;border-radius:20px;padding:.3rem .8rem;cursor:pointer;font-family:inherit;font-weight:700">⭐ Rate Collector</button>
              <?php endif; ?>
            <?php endif; ?>
            <?php if(!$has_req_proof): ?>
            <button onclick="openReqProof(<?= $r['id'] ?>,'<?= e($r['waste_type']) ?> — <?= e($r['sitio']) ?>')"
              style="font-size:.75rem;background:#1e6b3c;color:#fff;border:none;border-radius:20px;padding:.3rem .8rem;cursor:pointer;font-family:inherit;font-weight:700;display:inline-flex;align-items:center;gap:.3rem">
              📷 Submit Proof
            </button>
            <?php else: ?>
            <span style="font-size:.72rem;color:#1e6b3c;font-weight:700;background:#e8f5ee;padding:.25rem .65rem;border-radius:20px;border:1px solid #b6d9c3">📷 Proof Sent</span>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
      <?php endforeach; else: ?>
      <div style="padding:2rem;text-align:center;color:#7aab8a;font-size:.85rem"><?= $lang['no_requests'] ?> <a href="/disbasura/resident/submit-request.php" style="color:#1e6b3c"><?= $lang['submit_request'] ?>?</a></div>
      <?php endif; ?>
    </div>

  </main>
</div><!-- /.res-layout -->
<!-- Mobile overlay + hamburger at root level -->
<div class="res-mob-overlay" id="resMobOverlay"></div>
<button class="mob-toggle res-ham-btn" id="resHamBtn" aria-label="Open menu" aria-expanded="true">
  <span></span><span></span><span></span>
</button>

<!-- Resident Proof Modal -->
<div id="resProofModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);backdrop-filter:blur(5px);z-index:400;align-items:center;justify-content:center;padding:1.5rem">
  <div style="background:#fff;border-radius:20px;padding:1.75rem;width:100%;max-width:440px;box-shadow:0 30px 80px rgba(0,0,0,.3)">
    <div style="text-align:center;margin-bottom:1.1rem">
      <div style="width:56px;height:56px;border-radius:50%;background:#e8f5ee;display:flex;align-items:center;justify-content:center;margin:0 auto .65rem;font-size:1.7rem">📷</div>
      <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:1.05rem;font-weight:800">Submit Proof Photo</h3>
      <p id="resProofLabel" style="font-size:.8rem;color:#7aab8a;margin-top:.2rem"></p>
    </div>
    <div style="background:#f5faf7;border-radius:10px;padding:.7rem .9rem;margin-bottom:1rem;font-size:.8rem;color:#4a7a5a;line-height:1.5">
      📌 Take a photo showing your garbage was or was <strong>not</strong> collected. This helps the barangay verify if collectors are doing their job.
    </div>
    <form method="POST" enctype="multipart/form-data" id="resProofForm">
      <input type="hidden" name="submit_resident_proof" value="1">
      <input type="hidden" name="schedule_id" id="resProofSchedId">
      <div id="resDropZone" onclick="document.getElementById('resProofFile').click()" style="border:2px dashed #b6d9c3;border-radius:12px;padding:1.5rem;text-align:center;cursor:pointer;margin-bottom:.75rem;transition:all .15s" onmouseenter="this.style.background='#f0faf4';this.style.borderColor='#1e6b3c'" onmouseleave="this.style.background='transparent';this.style.borderColor='#b6d9c3'">
        <div style="font-size:2rem;margin-bottom:.4rem">📸</div>
        <p style="font-size:.83rem;color:#7aab8a;font-weight:600">Tap to take photo or choose from gallery</p>
        <p style="font-size:.74rem;color:#aac4b2;margin-top:.15rem">JPG, PNG, WEBP accepted</p>
        <input type="file" name="resident_proof" id="resProofFile" accept="image/*" capture="environment" required style="display:none" onchange="previewResProof(this)">
      </div>
      <img id="resProofPreview" src="" alt="Preview" style="display:none;width:100%;border-radius:10px;max-height:220px;object-fit:cover;margin-bottom:.75rem;border:1.5px solid #b6d9c3"/>
      <div style="display:flex;gap:.65rem">
        <button type="button" onclick="closeResProof()" style="flex:1;padding:.78rem;border:1.5px solid #d4e6db;border-radius:10px;background:#fff;cursor:pointer;font-family:inherit;font-size:.88rem;font-weight:600;color:#4a7a5a">Cancel</button>
        <button type="submit" id="resProofSubmitBtn" style="flex:2;padding:.78rem;background:#1e6b3c;color:#fff;border:none;border-radius:10px;font-family:'Plus Jakarta Sans',sans-serif;font-size:.9rem;font-weight:800;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:.4rem">
          <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg>
          Submit to Admin
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Feedback Modal -->
<div id="feedbackModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);backdrop-filter:blur(4px);z-index:400;align-items:center;justify-content:center;padding:1.5rem">
  <div style="background:#fff;border-radius:20px;padding:2rem;width:100%;max-width:400px;box-shadow:0 30px 80px rgba(0,0,0,.25)">
    <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:1.05rem;font-weight:800;margin-bottom:.5rem">⭐ Rate this Collection</h3>
    <p style="font-size:.83rem;color:#7aab8a;margin-bottom:1.25rem">How was the garbage collection service?</p>
    <input type="hidden" id="fb_schedule_id" value="">
    <input type="hidden" id="fb_request_id" value="">
    <div style="display:flex;gap:.25rem;justify-content:center;margin-bottom:1.25rem" id="starRow">
      <?php for($i=1;$i<=5;$i++): ?>
      <button class="star-btn" data-val="<?= $i ?>" onclick="setRating(<?= $i ?>)">★</button>
      <?php endfor; ?>
    </div>
    <div style="text-align:center;font-size:.8rem;color:#7aab8a;margin-bottom:1rem" id="ratingLabel">Tap a star to rate</div>
    <textarea id="fb_comment" rows="3" placeholder='e.g. "Truck came on time!"'
      style="width:100%;border:1.5px solid #d4e6db;border-radius:8px;padding:.75rem 1rem;font-family:inherit;font-size:.88rem;resize:none;margin-bottom:.75rem"></textarea>
    <div style="display:flex;gap:.65rem">
      <button onclick="closeFeedback()" style="flex:1;padding:.75rem;border:1.5px solid #d4e6db;border-radius:8px;background:#fff;cursor:pointer;font-family:inherit">Cancel</button>
      <button onclick="submitFeedback()" style="flex:1;padding:.75rem;background:#1e6b3c;color:#fff;border:none;border-radius:8px;font-family:'Plus Jakarta Sans',sans-serif;font-weight:700;cursor:pointer"><?= $lang['submit_feedback'] ?></button>
    </div>
  </div>
</div>

<script>
function openResProof(sid, label) {
  document.getElementById('resProofSchedId').value = sid;
  document.getElementById('resProofLabel').textContent = label;
  document.getElementById('resProofPreview').style.display = 'none';
  document.getElementById('resDropZone').style.display = 'block';
  document.getElementById('resProofFile').value = '';
  const btn = document.getElementById('resProofSubmitBtn');
  btn.innerHTML = '<svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg> Submit to Admin';
  btn.disabled = false;
  document.getElementById('resProofModal').style.display = 'flex';
}
function closeResProof() { document.getElementById('resProofModal').style.display = 'none'; }
function previewResProof(input) {
  if (input.files && input.files[0]) {
    var reader = new FileReader();
    reader.onload = function(e) {
      var img = document.getElementById('resProofPreview');
      img.src = e.target.result;
      img.style.display = 'block';
      document.getElementById('resDropZone').style.display = 'none';
    };
    reader.readAsDataURL(input.files[0]);
  }
}
document.getElementById('resProofForm').addEventListener('submit', function(){
  var btn = document.getElementById('resProofSubmitBtn');
  btn.innerHTML = '⏳ Uploading…';
  btn.disabled = true;
});
document.getElementById('resProofModal').addEventListener('click', function(e){ if(e.target===this)closeResProof(); });
let currentRating = 0;
const labels = ['','Poor 😞','Fair 😐','Good 🙂','Great 😊','Excellent! 🌟'];
function openFeedback(id, type='schedule'){
  document.getElementById('fb_schedule_id').value=type==='schedule'?id:'';
  document.getElementById('fb_request_id').value=type==='request'?id:'';
  currentRating=0;
  document.querySelectorAll('.star-btn').forEach(b=>b.classList.remove('active'));
  document.getElementById('ratingLabel').textContent='Tap a star to rate';
  document.getElementById('fb_comment').value='';
  document.getElementById('feedbackModal').style.display='flex';
}
function closeFeedback(){ document.getElementById('feedbackModal').style.display='none'; }
function setRating(val){
  currentRating=val;
  document.querySelectorAll('.star-btn').forEach(b=>b.classList.toggle('active',parseInt(b.dataset.val)<=val));
  document.getElementById('ratingLabel').textContent=labels[val];
}
function submitFeedback(){
  if(!currentRating){ alert('Please select a star rating.'); return; }
  const sid=document.getElementById('fb_schedule_id').value;
  const rid=document.getElementById('fb_request_id').value;
  const comment=document.getElementById('fb_comment').value;
  const payload={rating:currentRating,comment};
  if(rid) payload.request_id=parseInt(rid);
  else payload.schedule_id=parseInt(sid);
  fetch('/disbasura/api/feedback.php',{
    method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify(payload)
  }).then(r=>r.json()).then(d=>{
    if(d.ok){ closeFeedback(); location.reload(); }
    else alert(d.error||'Failed to submit.');
  }).catch(()=>alert('Network error.'));
}
document.getElementById('feedbackModal').addEventListener('click',function(e){ if(e.target===this)closeFeedback(); });
</script>

<!-- Resident Request Proof Modal -->
<div id="reqProofModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);backdrop-filter:blur(5px);z-index:400;align-items:center;justify-content:center;padding:1.5rem">
  <div style="background:#fff;border-radius:20px;padding:1.75rem;width:100%;max-width:440px;box-shadow:0 30px 80px rgba(0,0,0,.3)">
    <div style="text-align:center;margin-bottom:1.1rem">
      <div style="width:56px;height:56px;border-radius:50%;background:#e8f5ee;display:flex;align-items:center;justify-content:center;margin:0 auto .65rem;font-size:1.7rem">📷</div>
      <h3 style="font-family:'Plus Jakarta Sans',sans-serif;font-size:1.05rem;font-weight:800">Submit Proof for Pickup</h3>
      <p id="reqProofLabel" style="font-size:.8rem;color:#7aab8a;margin-top:.2rem"></p>
    </div>
    <div style="background:#f5faf7;border-radius:10px;padding:.7rem .9rem;margin-bottom:1rem;font-size:.8rem;color:#4a7a5a;line-height:1.5">
      📌 Take a photo showing your garbage was collected (or not). This helps the admin verify if the collector completed the job properly.
    </div>
    <form method="POST" enctype="multipart/form-data" id="reqProofForm">
      <input type="hidden" name="submit_request_proof" value="1">
      <input type="hidden" name="request_id" id="reqProofId">
      <div id="reqProofDropZone" onclick="document.getElementById('reqProofFile').click()" style="border:2px dashed #b6d9c3;border-radius:12px;padding:1.5rem;text-align:center;cursor:pointer;margin-bottom:.75rem;transition:all .15s" onmouseenter="this.style.background='#f0faf4';this.style.borderColor='#1e6b3c'" onmouseleave="this.style.background='transparent';this.style.borderColor='#b6d9c3'">
        <div style="font-size:2rem;margin-bottom:.4rem">📸</div>
        <p style="font-size:.83rem;color:#7aab8a;font-weight:600">Tap to take photo or choose from gallery</p>
        <p style="font-size:.74rem;color:#aac4b2;margin-top:.15rem">JPG, PNG, WEBP accepted</p>
        <input type="file" name="request_proof" id="reqProofFile" accept="image/*" capture="environment" required style="display:none" onchange="previewReqResProof(this)">
      </div>
      <img id="reqResProofPreview" src="" alt="Preview" style="display:none;width:100%;border-radius:10px;max-height:220px;object-fit:cover;margin-bottom:.75rem;border:1.5px solid #b6d9c3"/>
      <div style="display:flex;gap:.65rem">
        <button type="button" onclick="closeReqProof()" style="flex:1;padding:.78rem;border:1.5px solid #d4e6db;border-radius:10px;background:#fff;cursor:pointer;font-family:inherit;font-size:.88rem;font-weight:600;color:#4a7a5a">Cancel</button>
        <button type="submit" id="reqProofSubmitBtn2" style="flex:2;padding:.78rem;background:#1e6b3c;color:#fff;border:none;border-radius:10px;font-family:'Plus Jakarta Sans',sans-serif;font-size:.9rem;font-weight:800;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:.4rem">
          <svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg>
          Submit to Admin
        </button>
      </div>
    </form>
  </div>
</div>
<script>
function openReqProof(rid, label) {
  document.getElementById('reqProofId').value = rid;
  document.getElementById('reqProofLabel').textContent = label;
  document.getElementById('reqResProofPreview').style.display = 'none';
  document.getElementById('reqProofDropZone').style.display = 'block';
  document.getElementById('reqProofFile').value = '';
  var btn = document.getElementById('reqProofSubmitBtn2');
  btn.innerHTML = '<svg width="15" height="15" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg> Submit to Admin';
  btn.disabled = false;
  document.getElementById('reqProofModal').style.display = 'flex';
}
function closeReqProof() { document.getElementById('reqProofModal').style.display = 'none'; }
function previewReqResProof(input) {
  if (input.files && input.files[0]) {
    var reader = new FileReader();
    reader.onload = function(e) {
      var img = document.getElementById('reqResProofPreview');
      img.src = e.target.result;
      img.style.display = 'block';
      document.getElementById('reqProofDropZone').style.display = 'none';
    };
    reader.readAsDataURL(input.files[0]);
  }
}
document.getElementById('reqProofForm').addEventListener('submit', function(){
  var btn = document.getElementById('reqProofSubmitBtn2');
  btn.innerHTML = '⏳ Uploading…'; btn.disabled = true;
});
document.getElementById('reqProofModal').addEventListener('click', function(e){ if(e.target===this)closeReqProof(); });
</script>
<script>
// ── Resident mobile sidebar ──────────────────────
var _rSb  = document.querySelector(".res-sidebar");
var _rHam = document.getElementById("resHamBtn");
var _rOv  = document.getElementById("resMobOverlay");
var _rTools = document.createElement("div");
_rTools.className = "sidebar-layout-tools";
var _rBrand = _rSb ? _rSb.querySelector(".sidebar-brand") : null;
var _rBrandInner = _rBrand ? _rBrand.querySelector(".sidebar-brand-inner") : null;
var _rRoot = document.querySelector(".res-layout");
function putResToggleOutside(){ if(_rHam){_rTools.appendChild(_rHam);document.querySelector(".res-main")?.prepend(_rTools);} }
function putResToggleInside(){ if(_rBrandInner && _rHam)_rBrandInner.appendChild(_rHam); }
if(window.innerWidth <= 768) putResToggleOutside(); else putResToggleInside();
function openResSb()  { if(_rSb)_rSb.classList.add("open");  if(_rOv)_rOv.classList.add("show"); putResToggleInside(); }
function closeResSb() { if(_rSb)_rSb.classList.remove("open"); if(_rOv)_rOv.classList.remove("show"); putResToggleOutside(); }
if(_rHam) _rHam.onclick = function(){
  if(window.innerWidth > 768){
    var hidden=_rRoot.classList.toggle("sidebar-collapsed");
    if(_rSb) _rSb.style.display = hidden ? "none" : "";
    _rHam.setAttribute("aria-expanded", String(!hidden));
    _rHam.setAttribute("aria-label", hidden ? "Show sidebar" : "Hide sidebar");
    hidden ? putResToggleOutside() : putResToggleInside();
    return;
  }
  _rSb&&_rSb.classList.contains("open") ? closeResSb() : openResSb();
};
if(_rOv)  _rOv.onclick  = closeResSb;
document.addEventListener("keydown", function(e){ if(e.key==="Escape") closeResSb(); });
</script>
</body>
</html>
