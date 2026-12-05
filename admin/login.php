<?php
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/contact_validation.php';
require_once __DIR__ . '/../includes/mailer.php';

$db = get_db();
// Send old setup-completion links straight to the public landing page.
if (($_GET['setup'] ?? '') === 'complete') {
    header('Location: /disbasura/index.php');
    exit;
}
try { $db->exec("ALTER TABLE administrators ADD COLUMN IF NOT EXISTS phone VARCHAR(50) NULL"); } catch(Exception $e){}
$adminSessionId = (int)($_SESSION['admin_id'] ?? 0);
if ($adminSessionId > 0 && ($_SESSION['admin_role'] ?? '') === 'admin') {
    $sessionCheck = $db->prepare('SELECT id FROM administrators WHERE id=? LIMIT 1');
    $sessionCheck->execute([$adminSessionId]);
    if ($sessionCheck->fetchColumn()) {
        header('Location: /disbasura/admin/dashboard.php'); exit;
    }

    // A reset may have removed this account while its browser session remained active.
    unset($_SESSION['admin_id'], $_SESSION['admin_role'], $_SESSION['admin_name'], $_SESSION['admin_user']);
    session_regenerate_id(true);
}
$no_admin = !$db->query("SELECT id FROM administrators LIMIT 1")->fetch();
$isSetupRoute = basename($_SERVER['SCRIPT_NAME'] ?? '') === 'setup.php';
if ($no_admin && !$isSetupRoute) { header('Location: /disbasura/admin/setup.php'); exit; }
if (!$no_admin && $isSetupRoute) { header('Location: /disbasura/admin/login.php'); exit; }
$error = '';
$setupCsrf = $_SESSION['admin_setup_csrf'] ??= bin2hex(random_bytes(32));
if (isset($_GET['cancel_setup'])) unset($_SESSION['admin_setup_pending']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string)($_POST['setup_csrf'] ?? '');
    if (isset($_POST['verify_admin_email'])) {
        $pending = $_SESSION['admin_setup_pending'] ?? null;
        $code = trim((string)($_POST['verification_code'] ?? ''));
        if (!hash_equals($setupCsrf, $postedCsrf)) {
            $error = 'Your setup session expired. Refresh the page and try again.';
        } elseif (!$no_admin) {
            unset($_SESSION['admin_setup_pending']);
            $error = 'The first admin account has already been created. Please sign in.';
        } elseif (!$pending || (int)$pending['expires_at'] < time()) {
            unset($_SESSION['admin_setup_pending']);
            $error = 'The verification code expired. Start the setup again.';
        } elseif ((int)$pending['attempts'] >= 5) {
            unset($_SESSION['admin_setup_pending']);
            $error = 'Too many incorrect codes. Start the setup again.';
        } elseif (!password_verify($code, $pending['code_hash'])) {
            $_SESSION['admin_setup_pending']['attempts']++;
            $error = 'That code did not match. Check your Gmail and try again.';
        } else {
            $lock = (int)$db->query("SELECT GET_LOCK('disbasura_first_admin_setup', 5)")->fetchColumn();
            if ($lock !== 1) {
                $error = 'Admin setup is busy. Please try again.';
            } else {
                try {
                    $no_admin = !$db->query('SELECT id FROM administrators LIMIT 1')->fetch();
                    if (!$no_admin) {
                        $error = 'The first admin account has already been created. Please sign in.';
                    } elseif (contact_email_exists($db, $pending['email']) || contact_phone_exists($db, $pending['phone'])) {
                        $error = 'That email or phone number is already used by another account.';
                    } else {
                        $nameCheck = $db->prepare('SELECT id FROM administrators WHERE username=? LIMIT 1');
                        $nameCheck->execute([$pending['username']]);
                        if ($nameCheck->fetchColumn()) {
                            $error = 'That admin username is already in use. Start the setup again.';
                        } else {
                            $db->prepare('INSERT INTO administrators (full_name,username,email,phone,password) VALUES (?,?,?,?,?)')
                                ->execute([$pending['full_name'], $pending['username'], $pending['email'], $pending['phone'], $pending['password_hash']]);
                            unset($_SESSION['admin_setup_pending']);
                            $_SESSION['admin_setup_csrf'] = bin2hex(random_bytes(32));
                            header('Location: /disbasura/index.php');
                            exit;
                        }
                    }
                } finally {
                    $db->query("SELECT RELEASE_LOCK('disbasura_first_admin_setup')");
                }
            }
        }
    } elseif ($no_admin && isset($_POST['start_admin_setup'])) {
        $fn = trim((string)($_POST['full_name'] ?? ''));
        $un = trim((string)($_POST['username'] ?? ''));
        if (preg_match('/^AD-/i', $un)) $un = 'AD-' . substr($un, 3);
        elseif ($un !== '') $un = 'AD-' . $un;
        $em = normalize_contact_email((string)($_POST['email'] ?? '')) ?? '';
        $pw = (string)($_POST['password'] ?? '');
        $phone = normalize_ph_mobile((string)($_POST['phone'] ?? '')) ?? '';
        if (preg_match('/^AD-/i', $un)) $un = 'AD-' . substr($un, 3);
        if (!hash_equals($setupCsrf, $postedCsrf)) {
            $error = 'Your setup session expired. Refresh the page and try again.';
        } elseif (!$fn || strlen($fn) > 100 || !preg_match('/^AD-[a-zA-Z0-9_]+$/', $un)) {
            $error = 'Enter your name and use letters, numbers, or underscores for the username.';
        } elseif (!$em || !preg_match('/@gmail\.com$/i', $em)) {
            $error = 'Use a valid Gmail address. We will send a code to verify that you can receive email there.';
        } elseif (!$phone) {
            $error = 'Enter a valid Philippine mobile number (09XXXXXXXXX or +639XXXXXXXXX).';
        } elseif (strlen($pw) < 10) {
            $error = 'Choose a password with at least 10 characters.';
        } elseif (contact_email_exists($db, $em) || contact_phone_exists($db, $phone)) {
            $error = 'That email or phone number is already used by another account.';
        } else {
            $code = (string)random_int(100000, 999999);
            if (!send_admin_setup_verification_email($em, $fn, $code)) {
                $error = 'We could not send the verification code. The system Gmail sender must be configured first.';
            } else {
                $_SESSION['admin_setup_pending'] = [
                    'full_name' => $fn,
                    'username' => $un,
                    'email' => $em,
                    'phone' => $phone,
                    'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
                    'code_hash' => password_hash($code, PASSWORD_DEFAULT),
                    'expires_at' => time() + 600,
                    'attempts' => 0,
                ];
                header('Location: /disbasura/admin/setup.php?setup=verify');
                exit;
            }
        }
    } elseif ($no_admin) {
        $error = 'Complete the one-time admin setup form.';
    } else {
        // The login form accepts either the admin username or registered email.
        // The login form accepts either the admin username or registered email.
        $identity = trim($_POST['username'] ?? '');
        $u = $db->prepare("SELECT * FROM administrators WHERE username=? OR email=? LIMIT 1");
        $u->execute([$identity, $identity]); $u = $u->fetch();
        if ($u && password_verify($_POST['password'], $u['password'])) {
            $_SESSION['admin_id']   = $u['id'];
            $_SESSION['admin_name'] = $u['full_name'];
            $_SESSION['admin_user'] = $u['username'];
            $_SESSION['admin_role'] = 'admin';
            header('Location: /disbasura/admin/dashboard.php'); exit;
        }
        $error = 'Invalid credentials.';
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="<?= $no_admin ? 'admin-setup-page' : '' ?>">
<head><link rel="icon" type="image/png" href="/disbasura/assets/images/disbasura-icon.png">
  <meta charset="UTF-8"/><meta name="viewport" content="width=device-width,initial-scale=1.0"/>
  <title>DisBasura</title>
  <link rel="stylesheet" href="/disbasura/assets/css/base.css"/>
  <link rel="stylesheet" href="/disbasura/assets/css/auth.css"/>
  <style>
    /* Small motion cues make the admin setup and sign-in panel easier to follow. */
    .auth-card { animation: adminCardIn .55s cubic-bezier(.2,.8,.2,1) both; transition: transform .22s ease, box-shadow .22s ease; }
    .auth-card:hover { transform: translateY(-2px); }
    .auth-card .field input { transition: border-color .18s ease, box-shadow .18s ease, background .18s ease; }
    .auth-card .field input:focus { border-color: rgba(28,150,86,.8); box-shadow: 0 0 0 3px rgba(28,150,86,.15); }
    .admin-setup-page, .admin-setup-page body { min-height:100%; height:auto; overflow:auto; }
    .admin-setup-page .auth-bg { min-height:100vh; height:auto; padding:48px 30px; overflow:hidden; align-items:center; background:radial-gradient(ellipse at 82% 40%,rgba(72,201,128,.12),transparent 36%),linear-gradient(125deg,#fff 0%,#fbfefc 48%,#f0faf4 100%); }
    .admin-setup-page .auth-bg:after { content:"";position:absolute;z-index:0;left:-5%;right:-5%;bottom:-26%;height:42%;border-radius:50% 50% 0 0/34% 34% 0 0;background:linear-gradient(110deg,#e1f5e8 0%,#c9efd7 52%,#e9f8ed 100%);transform:rotate(-2deg);pointer-events:none; }
    .admin-setup-page .auth-blob, .admin-setup-page .auth-bg-svg { display:none; }
    .admin-setup-page .auth-card-wrap { width:min(1220px,100%);max-width:none;padding:0;display:grid;grid-template-columns:minmax(0,1fr) minmax(400px,500px);align-items:center;gap:clamp(38px,7vw,100px); }
    .setup-intro { position:relative;z-index:1;max-width:620px;color:#173d30; }
    .setup-intro .setup-kicker { display:inline-flex;align-items:center;gap:9px;margin-bottom:22px;padding:9px 14px;border:1px solid #d7eee0;border-radius:999px;background:rgba(240,250,244,.9);color:#187c56;font-size:11px;font-weight:800;letter-spacing:1.05px;text-transform:uppercase; }
    .setup-intro .setup-kicker:before { content:"";width:8px;height:8px;border-radius:50%;background:#16b87e;box-shadow:0 0 0 4px rgba(22,184,126,.12); }
    .setup-intro h2 { margin:0 0 18px;color:#173d30;font-size:clamp(38px,5vw,64px);line-height:1.08;letter-spacing:-2.8px;font-weight:800; }
    .setup-intro h2 span { display:block;background:linear-gradient(95deg,#168b5d,#05aa72 60%,#39bd84);background-clip:text;-webkit-background-clip:text;color:transparent; }
    .setup-intro p { max-width:560px;color:#557466;font-size:17px;line-height:1.7; }
    .setup-intro img { display:block;width:min(100%,520px);max-height:270px;object-fit:contain;object-position:left center;margin:20px 0 -10px;filter:drop-shadow(0 18px 26px rgba(31,87,57,.12)); }
    .admin-setup-page .auth-card { position:relative;z-index:1;padding:34px 36px 30px;background:rgba(255,255,255,.96);border:1px solid #e1eee5;border-radius:25px;box-shadow:0 22px 65px rgba(31,87,57,.12),inset 0 1px 0 #fff;backdrop-filter:blur(12px); }
    .admin-setup-page .auth-brand { justify-content:flex-start;margin-bottom:25px; }
    .admin-setup-page .auth-brand-text h1 { color:#173d30; }
    .admin-setup-page .auth-brand-text p { color:#668476; }
    .admin-setup-page .auth-card h2 { margin-bottom:13px;color:#173d30; }
    .admin-setup-page .auth-notice { color:#315c49;background:#effaf3;border:1px solid #d6ecde;line-height:1.5; }
    .admin-setup-page .field label { display:block;margin:0 0 6px 4px;color:#315c49;font-size:.8rem;font-weight:700; }
    .admin-setup-page .field input { min-height:51px;padding:.78rem 1rem;background:#fff;border:1px solid #d5e5da;border-radius:13px;color:#173d30;backdrop-filter:none; }
    .admin-setup-page .field input:not(.no-icon) { padding-left:2.8rem; }
    .admin-setup-page .field input.no-icon { padding-left:1rem; }
    .admin-setup-page .field input::placeholder { color:#8b9f94; }
    .admin-setup-page .field-icon { color:#789387; }
    .admin-setup-page .field small { display:block;margin:5px 0 0 4px;color:#71877b;line-height:1.45; }
    .admin-setup-page .btn-primary { min-height:52px;border-radius:13px;background:linear-gradient(110deg,#19bd82,#079d6d);box-shadow:0 8px 18px rgba(0,168,121,.2); }
    .admin-setup-page .btn-primary:hover { box-shadow:0 10px 22px rgba(0,168,121,.25); }
    .admin-setup-page .auth-footer { margin-top:20px;color:#71877b; }
    .admin-setup-page .auth-footer a { color:#16865f; }
    .admin-setup-page .auth-footer a:hover { color:#075d40; }
    .admin-setup-page .auth-credit { grid-column:2;position:relative;z-index:1;margin-top:-34px;color:#81988b; }
    .admin-setup-page .alert-error { color:#9f2635;background:#fff0f1;border-color:#f2bdc3; }
    @keyframes adminCardIn { from { opacity: 0; transform: translateY(14px) scale(.985); } to { opacity: 1; transform: translateY(0) scale(1); } }
    @media (prefers-reduced-motion: reduce) { .auth-card { animation: none; transition: none; } }
    @media (max-width:850px) { .admin-setup-page .auth-bg { padding:32px 20px; }.admin-setup-page .auth-card-wrap { max-width:540px;grid-template-columns:1fr;gap:25px; }.setup-intro { text-align:center;margin:0 auto; }.setup-intro .setup-kicker { margin-bottom:14px; }.setup-intro h2 { max-width:620px;margin:0 auto 12px;font-size:clamp(34px,7vw,48px);letter-spacing:-1.8px; }.setup-intro p { margin:auto;font-size:15px; }.setup-intro img { width:min(100%,380px);height:170px;margin:8px auto -6px;object-position:center; }.admin-setup-page .auth-card { width:100%; }.admin-setup-page .auth-credit { grid-column:auto;margin-top:-15px;margin-bottom:0; } }
    @media (max-width:520px) { .admin-setup-page .auth-bg { padding:24px 15px; }.admin-setup-page .auth-card { padding:27px 22px 24px;border-radius:21px; }.admin-setup-page .auth-brand-icon { width:58px;height:58px; }.admin-setup-page .auth-brand-text h1 { font-size:1.6rem; }.admin-setup-page .auth-card-wrap>div[style*="grid-template-columns"] { grid-template-columns:1fr!important;gap:0!important; }.setup-intro h2 { font-size:34px; }.setup-intro p { font-size:14px; }.setup-intro img { height:130px; } }
  </style>
</head>
<body class="<?= $no_admin ? 'admin-setup-page' : '' ?>">
<div class="auth-bg">

  <div class="auth-blob auth-blob-1"></div>
  <div class="auth-blob auth-blob-2"></div>
  <div class="auth-blob auth-blob-3"></div>
  <div class="auth-blob auth-blob-4"></div>

  <svg class="auth-bg-svg" viewBox="0 0 1200 800" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
    <polygon points="60,100 120,66 180,100 180,168 120,202 60,168"   fill="none" stroke="rgba(255,255,255,.12)" stroke-width="1.5"/>
    <polygon points="900,50 980,6 1060,50 1060,138 980,182 900,138"  fill="none" stroke="rgba(255,255,255,.1)" stroke-width="1.5"/>
    <polygon points="980,200 1060,156 1140,200 1140,288 1060,332 980,288" fill="none" stroke="rgba(0,220,160,.15)" stroke-width="1.5"/>
    <polygon points="30,350 110,306 190,350 190,438 110,482 30,438"  fill="none" stroke="rgba(255,255,255,.08)" stroke-width="1"/>
    <polygon points="850,450 950,394 1050,450 1050,562 950,618 850,562" fill="none" stroke="rgba(0,200,160,.1)" stroke-width="1.5"/>
    <line x1="180" y1="134" x2="900" y2="94"  stroke="rgba(0,220,160,.1)" stroke-width="1"/>
    <line x1="900" y1="94"  x2="980" y2="244" stroke="rgba(0,220,160,.12)" stroke-width="1"/>
    <line x1="110" y1="482" x2="200" y2="606" stroke="rgba(0,220,160,.1)" stroke-width="1"/>
    <line x1="950" y1="506" x2="1060" y2="244" stroke="rgba(0,220,160,.1)" stroke-width="1"/>
    <circle cx="180"  cy="134" r="4"   fill="rgba(0,255,160,.5)"/>
    <circle cx="980"  cy="244" r="4"   fill="rgba(0,220,180,.45)"/>
    <circle cx="950"  cy="506" r="3.5" fill="rgba(0,200,200,.5)"/>
    <circle cx="750"  cy="150" r="2.5" fill="rgba(255,255,255,.5)"/>
    <circle cx="1100" cy="500" r="3"   fill="rgba(200,255,220,.4)"/>
  </svg>

  <div class="auth-card-wrap">
    <?php if ($no_admin): ?>
    <section class="setup-intro" aria-label="DisBasura admin setup introduction">
      <span class="setup-kicker">Community-powered waste collection</span>
      <h2>Get your community<span>started smarter.</span></h2>
      <p>Create the first administrator account to configure sitios, collection schedules, and the people who keep your barangay clean.</p>
      <img src="/disbasura/assets/images/collection-hero.png" alt="DisBasura waste collection truck illustration">
    </section>
    <?php endif; ?>
    <div class="auth-card">

      <div class="auth-brand">
        <img class="panel-brand-logo auth-brand-icon" width="72" height="72" src="/disbasura/assets/images/disbasura-logo.png" alt="DisBasura logo">
        <div class="auth-brand-text">
          <h1>DisBasura</h1>
          <p>Waste Management System</p>
        </div>
      </div>

      <span class="auth-portal-label admin">🔒 Admin Panel</span>

      <?php if($no_admin): ?>
        <h2>First Time Setup</h2>
        <div class="auth-notice">⚙️ <strong>Welcome!</strong> Create your admin account to get started. This only appears once.</div>
        <?php if($error): ?><div class="alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <?php if (!empty($_SESSION['admin_setup_pending'])): $pendingAdmin = $_SESSION['admin_setup_pending']; ?>
          <p style="margin:0 0 1rem;color:#637368;font-size:.9rem">A 6-digit code was sent to <strong><?= htmlspecialchars($pendingAdmin['email'], ENT_QUOTES, 'UTF-8') ?></strong>. It expires in 10 minutes.</p>
          <form method="POST">
            <input type="hidden" name="setup_csrf" value="<?= htmlspecialchars($setupCsrf, ENT_QUOTES, 'UTF-8') ?>"/>
            <div class="field"><input type="text" name="verification_code" placeholder="6-digit Gmail code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required/></div>
            <button type="submit" name="verify_admin_email" value="1" class="btn-primary">Verify Gmail &amp; Create Admin</button>
          </form>
          <p style="margin-top:1rem;text-align:center;font-size:.82rem"><a href="/disbasura/admin/setup.php?cancel_setup=1">Use another email or start again</a></p>
        <?php else: ?>
        <form method="POST">
          <input type="hidden" name="setup_csrf" value="<?= htmlspecialchars($setupCsrf, ENT_QUOTES, 'UTF-8') ?>"/>
          <input type="hidden" name="start_admin_setup" value="1"/>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:.6rem;margin-bottom:.75rem">
            <div class="field" style="margin-bottom:0">
              <input type="text" name="full_name" placeholder="Full Name" class="no-icon" required/>
            </div>
            <div class="field" style="margin-bottom:0">
              <input type="text" name="username" placeholder="Username (rey)" class="no-icon" required/>
              <small>AD- will be added automatically.</small>
            </div>
          </div>
          <div class="field">
            <span class="field-icon">
              <svg width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="M22 7l-10 7L2 7"/></svg>
            </span>
            <input type="email" name="email" placeholder="Admin Gmail address" autocomplete="email" required/>
          </div>
          <div class="field"><label for="adminSetupPhone">Mobile number *</label><input id="adminSetupPhone" type="tel" name="phone" value="<?= htmlspecialchars($_POST['phone'] ?? '+63', ENT_QUOTES, 'UTF-8') ?>" placeholder="+63 9XXXXXXXXX" inputmode="tel" oninput="this.value=this.value.replace(/[^0-9+() .-]/g,'')" maxlength="13" required autocomplete="tel"/><small>Enter your 10-digit mobile number after +63.</small></div>
          <div class="field">
            <span class="field-icon">
              <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/><circle cx="12" cy="16" r="1.5" fill="currentColor"/></svg>
            </span>
            <input type="password" name="password" placeholder="Password (10+ characters)" minlength="10" autocomplete="new-password" required/>
          </div>
          <button type="submit" class="btn-primary">Verify Gmail &amp; Continue</button>
        </form>
        <?php endif; ?>
      <?php else: ?>
        <h2>Log In</h2>
        <?php if($error): ?><div class="alert-error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <form method="POST">
          <div class="field">
            <label>Username</label>
            <span class="field-icon">
              <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 20c0-4 3.6-7 8-7s8 3 8 7"/></svg>
            </span>
            <input type="text" name="username" placeholder="Username or Email" required autocomplete="username"/>
          </div>
          <div class="field">
            <label>Password</label>
            <span class="field-icon">
              <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/><circle cx="12" cy="16" r="1.5" fill="currentColor"/></svg>
            </span>
            <input type="password" name="password" placeholder="Password" required/>
          </div>
          <div class="auth-row">
            <label class="auth-remember">
              <input type="checkbox" name="remember"/> Remember Me
            </label>
            <a href="/disbasura/forgot-password.php" class="auth-forgot">Forgot Password?</a>
          </div>
          <button type="submit" class="btn-primary">Sign In</button>
        </form>
      <?php endif; ?>

      <?php if (!$no_admin): ?>
      <div class="auth-footer">
        <a href="/disbasura/login.php">← Resident Login</a>
        &nbsp;·&nbsp; <a href="/disbasura/collector/login.php">Collector Login</a>
      </div>
      <?php endif; ?>

    </div>
    <div class="auth-credit">UC · DisBasura Capstone Project · 2026</div>
  </div>

</div>
</body>
</html>
