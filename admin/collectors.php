<?php
require_once __DIR__ . '/../middleware/admin_auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/contact_validation.php';
require_once __DIR__ . '/../includes/base_admin.php';
$db = get_db();
try { $db->exec("ALTER TABLE collectors ADD COLUMN IF NOT EXISTS email VARCHAR(255) NULL"); } catch(Exception $e){}
// Fix collectors.status ENUM if 'sick' or 'unavailable' are missing
try {
    $db->exec("ALTER TABLE collectors MODIFY COLUMN status ENUM('available','sick','unavailable') NOT NULL DEFAULT 'available'");
} catch(Exception $e){}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_collector'])) {
        // Require working credentials because collectors sign in through the landing page.
        $un = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        if (preg_match('/^CT-/i', $un)) $un = 'CT-' . substr($un, 3);
        elseif ($un !== '') $un = 'CT-' . $un;
        if ($un === '' || $password === '') {
            $_SESSION['collector_form_error'] = 'Username and password are required for collector sign-in.';
            header('Location: /disbasura/admin/collectors.php'); exit;
        }
        if (!preg_match('/^CT-[a-zA-Z0-9_]+$/', $un)) {
            $_SESSION['collector_form_error'] = 'Use letters, numbers, and underscores for the collector username.';
            header('Location: /disbasura/admin/collectors.php'); exit;
        }
        $email = normalize_contact_email($_POST['email'] ?? '');
        $phone = normalize_ph_mobile($_POST['phone'] ?? '');
        if (!$email || !$phone) {
            $_SESSION['collector_form_error'] = 'Enter a valid email with an active mail domain and a Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX).';
            header('Location: /disbasura/admin/collectors.php'); exit;
        }
        if (contact_email_exists($db, $email) || contact_phone_exists($db, $phone)) {
            $_SESSION['collector_form_error'] = 'That email or phone number is already used by another account.';
            header('Location: /disbasura/admin/collectors.php'); exit;
        }
        $pw = password_hash($password, PASSWORD_BCRYPT);
        $db->prepare("INSERT INTO collectors (full_name,sitio,email,phone,username,password) VALUES (?,?,?,?,?,?)")
           ->execute([trim($_POST['full_name']),$_POST['sitio'],$email,$phone,$un,$pw]);
    } elseif (isset($_POST['edit_collector'])) {
        $cid=(int)$_POST['id'];
        $email = normalize_contact_email($_POST['email'] ?? '');
        $phone = normalize_ph_mobile($_POST['phone'] ?? '');
        if (!$email || !$phone) {
            $_SESSION['collector_form_error'] = 'Enter a valid email with an active mail domain and a Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX).';
            header('Location: /disbasura/admin/collectors.php'); exit;
        }
        if (contact_email_exists($db, $email, 'collectors', $cid) || contact_phone_exists($db, $phone, 'collectors', $cid)) {
            $_SESSION['collector_form_error'] = 'That email or phone number is already used by another account.';
            header('Location: /disbasura/admin/collectors.php'); exit;
        }
        $newUsername = trim($_POST['username'] ?? '');
        if ($newUsername !== '') {
            if (preg_match('/^CT-/i', $newUsername)) $newUsername = 'CT-' . substr($newUsername, 3);
            else $newUsername = 'CT-' . $newUsername;
            if (!preg_match('/^CT-[a-zA-Z0-9_]+$/', $newUsername)) {
                $_SESSION['collector_form_error'] = 'Use letters, numbers, and underscores for the collector username.';
                header('Location: /disbasura/admin/collectors.php'); exit;
            }
        }
        $db->prepare("UPDATE collectors SET full_name=?,sitio=?,email=?,phone=? WHERE id=?")
           ->execute([trim($_POST['full_name']),$_POST['sitio'],$email,$phone,$cid]);
        if($newUsername !== '') $db->prepare("UPDATE collectors SET username=? WHERE id=?")->execute([$newUsername,$cid]);
        if($_POST['password']) $db->prepare("UPDATE collectors SET password=? WHERE id=?")->execute([password_hash($_POST['password'],PASSWORD_BCRYPT),$cid]);
    } elseif (isset($_POST['delete_collector'])) {
        $db->prepare("DELETE FROM collectors WHERE id=?")->execute([$_POST['id']]);
    } elseif (isset($_POST['update_status'])) {
        $db->prepare("UPDATE collectors SET status=? WHERE id=?")->execute([$_POST['status'],$_POST['id']]);
    }
    header('Location: /disbasura/admin/collectors.php'); exit;
}
$sitios_list = get_sitios();
$collectorFormError = $_SESSION['collector_form_error'] ?? '';
unset($_SESSION['collector_form_error']);
$collectors  = $db->query("SELECT c.*,
    COALESCE(ss.schedule_count,0) AS schedule_count,
    COALESCE(rs.request_count,0) AS request_count,
    COALESCE(ss.schedule_completed,0)+COALESCE(rs.request_completed,0) AS completed_count
    FROM collectors c
    LEFT JOIN (SELECT collector_id,COUNT(*) AS schedule_count,SUM(status='completed') AS schedule_completed FROM schedules GROUP BY collector_id) ss ON ss.collector_id=c.id
    LEFT JOIN (SELECT collector_id,COUNT(*) AS request_count,SUM(status='completed') AS request_completed FROM requests WHERE collector_id IS NOT NULL GROUP BY collector_id) rs ON rs.collector_id=c.id
    ORDER BY c.full_name")->fetchAll();
$unread = get_unread_admin_count($_SESSION['admin_id']);
render_admin_header('collectors',$unread,'Collectors — DisBasura Admin');
?>
<div class="page-header-row">
  <div class="page-header"><h1>Garbage Collectors</h1><p>Manage collector accounts and availability</p></div>
  <button class="btn-add" onclick="document.getElementById('addColModal').style.display='flex'">+ Add Collector</button>
</div>
<?php if ($collectorFormError): ?><div class="alert-error" style="margin-bottom:1rem"><?= htmlspecialchars($collectorFormError, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
<?php if($collectors): ?>
<div class="collectors-grid">
  <?php foreach($collectors as $c): ?>
  <div class="collector-card <?= ($c['status']&&$c['status']!='available')?'card-unavailable':'' ?>">
    <div class="collector-avatar <?= ($c['status']&&$c['status']!='available')?'avatar-off':'' ?>">
      <svg fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
    </div>
    <div class="collector-info">
      <div class="collector-name-row">
        <strong><?= htmlspecialchars($c['full_name']) ?></strong>
        <span class="status-badge status-<?= $c['status']??'available' ?>">
          <?= $c['status']==='sick'?'🤒 Sick':($c['status']==='unavailable'?'⛔ Off':'✅ Available') ?>
        </span>
      </div>
      <span>📍 <?= htmlspecialchars($c['sitio']) ?></span>
      <span>📞 <?= htmlspecialchars($c['phone']??'No phone') ?></span>
      <?php if($c['username']): ?><span class="collector-login-tag">🔑 Login: <code><?= htmlspecialchars($c['username']) ?></code></span><?php else: ?><span class="collector-login-tag no-login">No login account</span><?php endif; ?>
      <span>Email: <?= htmlspecialchars($c['email'] ?? 'No email') ?></span>
      <div class="collector-stats">
        <span class="c-stat"><?= $c['schedule_count'] ?> schedules</span>
        <span class="c-stat"><?= $c['request_count'] ?> requests</span>
        <span class="c-stat completed-tag"><?= (int)$c['completed_count'] ?> completed</span>
      </div>
      <div class="status-controls">
        <span class="status-label">Status:</span>
        <form method="POST" style="display:inline">
          <input type="hidden" name="update_status" value="1"><input type="hidden" name="id" value="<?= $c['id'] ?>">
          <button type="submit" name="status" value="available" class="status-btn s-green <?= (!$c['status']||$c['status']==='available')?'s-active':'' ?>">Available</button>
          <button type="submit" name="status" value="sick" class="status-btn s-orange <?= $c['status']==='sick'?'s-active':'' ?>">Sick</button>
          <button type="submit" name="status" value="unavailable" class="status-btn s-red <?= $c['status']==='unavailable'?'s-active':'' ?>">Off</button>
        </form>
      </div>
      <div style="margin-top:.75rem;display:flex;gap:.5rem;flex-wrap:wrap">
        <button type="button" class="btn-save" style="font-size:.78rem;padding:.35rem .9rem"
          onclick="openEditCol(<?= $c['id'] ?>,'<?= addslashes(htmlspecialchars($c['full_name'])) ?>','<?= addslashes(htmlspecialchars($c['sitio'])) ?>','<?= addslashes($c['phone']??'') ?>','<?= addslashes($c['username']??'') ?>')">✏️ Edit</button>
        <form method="POST" onsubmit="return confirm('Remove this collector?')"><input type="hidden" name="delete_collector" value="1"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button type="submit" class="btn-reject" style="font-size:.78rem;padding:.35rem .8rem">Remove</button></form>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>
<?php else: ?>
<div class="empty-state" style="padding:4rem"><p>No collectors yet. Add one to get started.</p></div>
<?php endif; ?>

<!-- Add Modal -->
<div id="addColModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);backdrop-filter:blur(4px);z-index:400;align-items:center;justify-content:center;padding:1.5rem">
  <div class="modal" style="max-width:500px">
    <h3>Add Collector</h3>
    <form method="POST"><input type="hidden" name="add_collector" value="1">
      <div class="field"><label>Full Name</label><input type="text" name="full_name" placeholder="Juan Santos" required/></div>
      <div class="field"><label>Sitio</label><select name="sitio" required><option value="">Select sitio</option><?php foreach($sitios_list as $s): ?><option><?= htmlspecialchars($s) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label>Email *</label><input type="email" name="email" placeholder="collector@example.com" required autocomplete="email"/></div>
      <div class="field"><label>Phone *</label><input type="tel" name="phone" placeholder="09XXXXXXXXX or +639XXXXXXXXX" inputmode="tel" oninput="this.value=this.value.replace(/[^0-9+() .-]/g,'')" required autocomplete="tel"/></div>
      <hr style="border:none;border-top:1px solid var(--border);margin:1rem 0">
      <div class="field"><label>Username *</label><input type="text" name="username" placeholder="juan" autocomplete="username" required/><small>CT- will be added automatically.</small></div>
      <div class="field"><label>Password *</label><input type="password" name="password" autocomplete="new-password" required/></div>
      <div class="modal-actions"><button type="button" class="btn-cancel" onclick="document.getElementById('addColModal').style.display='none'">Cancel</button><button type="submit" class="btn-save">Add Collector</button></div>
    </form>
  </div>
</div>
<!-- Edit Modal -->
<div id="editColModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.5);backdrop-filter:blur(4px);z-index:400;align-items:center;justify-content:center;padding:1.5rem">
  <div class="modal" style="max-width:500px">
    <h3>Edit Collector</h3>
    <form method="POST" id="editColForm"><input type="hidden" name="edit_collector" value="1"><input type="hidden" name="id" id="ec_id">
      <div class="field"><label>Full Name</label><input type="text" name="full_name" id="ec_name" required/></div>
      <div class="field"><label>Sitio</label><select name="sitio" id="ec_sitio" required><?php foreach($sitios_list as $s): ?><option><?= htmlspecialchars($s) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label>Email *</label><input type="email" name="email" id="ec_email" required autocomplete="email"/></div>
      <div class="field"><label>Phone *</label><input type="tel" name="phone" id="ec_phone" inputmode="tel" oninput="this.value=this.value.replace(/[^0-9+() .-]/g,'')" required autocomplete="tel"/></div>
      <hr style="border:none;border-top:1px solid var(--border);margin:1rem 0">
      <div class="field"><label>New Username</label><input type="text" name="username" id="ec_username" autocomplete="off" placeholder="Leave blank to keep current"/><small>CT- will be added automatically.</small></div>
      <div class="field"><label>New Password</label><input type="password" name="password" id="ec_pw" autocomplete="new-password" placeholder="Leave blank to keep current"/></div>
      <div class="modal-actions"><button type="button" class="btn-cancel" onclick="document.getElementById('editColModal').style.display='none'">Cancel</button><button type="submit" class="btn-save">Save Changes</button></div>
    </form>
  </div>
</div>
<script>
const collectorEmails = <?= json_encode(array_column($collectors, 'email', 'id'), JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_AMP|JSON_HEX_QUOT) ?>;
function openEditCol(id,name,sitio,phone,username){
  document.getElementById('ec_id').value=id;
  document.getElementById('ec_name').value=name;
  document.getElementById('ec_sitio').value=sitio;
  document.getElementById('ec_phone').value=phone;
  document.getElementById('ec_email').value=collectorEmails[id]||'';
  document.getElementById('ec_username').value='';
  document.getElementById('ec_pw').value='';
  document.getElementById('editColModal').style.display='flex';
}
</script>
<?php render_admin_footer(); ?>
