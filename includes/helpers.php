<?php
// ============================================================
//  DisBasura — Shared Helper Functions (Updated v2)
// ============================================================

// db.php defines get_db(), now_pht(), fmt_date() — require_once is safe even
// if middleware already included it; it will NOT run twice.
require_once __DIR__ . '/../config/db.php';

function get_sitios(): array {
    // Unassigned legacy rows are repaired in Manage Locations, not offered for new assignments.
    return get_db()->query("SELECT name FROM sitios WHERE barangay_id IS NOT NULL ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
}

// ── Geographic hierarchy (Cities -> Barangays -> Sitios -> Sites) ─
function get_cities(): array {
    return get_db()->query("SELECT * FROM cities ORDER BY name")->fetchAll();
}

function get_barangays(int $city_id = 0): array {
    if ($city_id) {
        $s = get_db()->prepare("SELECT * FROM barangays WHERE city_id=? ORDER BY name");
        $s->execute([$city_id]);
        return $s->fetchAll();
    }
    return get_db()->query("SELECT b.*, c.name AS city_name FROM barangays b JOIN cities c ON b.city_id=c.id ORDER BY c.name, b.name")->fetchAll();
}

function get_sitios_by_barangay(int $barangay_id): array {
    $s = get_db()->prepare("SELECT * FROM sitios WHERE barangay_id=? ORDER BY name");
    $s->execute([$barangay_id]);
    return $s->fetchAll();
}

function get_sites(int $sitio_id): array {
    $s = get_db()->prepare("SELECT * FROM sites WHERE sitio_id=? ORDER BY name");
    $s->execute([$sitio_id]);
    return $s->fetchAll();
}

function get_unread_count(int $user_id): int {
    $s = get_db()->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0");
    $s->execute([$user_id]);
    return (int)$s->fetchColumn();
}

function ensure_admin_notifications_table(PDO $db): void {
    static $ready = false;
    if ($ready) return;
    $db->exec("CREATE TABLE IF NOT EXISTS admin_notifications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        admin_id INT NOT NULL,
        title VARCHAR(100) NOT NULL DEFAULT 'Admin Alert',
        message TEXT NOT NULL,
        is_read TINYINT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_admin_notifications_unread (admin_id, is_read, created_at),
        CONSTRAINT fk_admin_notifications_admin FOREIGN KEY (admin_id) REFERENCES administrators(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $ready = true;
}

function get_unread_admin_count(int $admin_id): int {
    $db = get_db();
    ensure_admin_notifications_table($db);
    $s = $db->prepare('SELECT COUNT(*) FROM admin_notifications WHERE admin_id = ? AND is_read = 0');
    $s->execute([$admin_id]);
    return (int)$s->fetchColumn();
}

/** Insert notification fields supported by the installed database schema. */
function insert_user_notification(PDO $db, int $user_id, string $message, string $title): void {
    static $columns = null;
    if ($columns === null) {
        $columns = array_column($db->query('SHOW COLUMNS FROM notifications')->fetchAll(), 'Field');
    }

    $values = ['user_id' => $user_id, 'message' => $message];
    if (in_array('title', $columns, true)) $values['title'] = $title;
    if (in_array('status', $columns, true)) $values['status'] = 'sent';
    if (in_array('created_at', $columns, true)) $values['created_at'] = now_pht();

    $fields = array_keys($values);
    $fieldList = implode(',', array_map(static fn($field) => "`$field`", $fields));
    $placeholders = implode(',', array_fill(0, count($fields), '?'));
    $db->prepare("INSERT INTO notifications ($fieldList) VALUES ($placeholders)")
       ->execute(array_values($values));
}

function notify_user(PDO $db, int $user_id, string $message, string $title = 'Notification'): void {
    insert_user_notification($db, $user_id, $message, $title);
}

function ensure_collector_notifications_table(PDO $db): void {
    static $ready = false;
    if ($ready) return;
    $db->exec("CREATE TABLE IF NOT EXISTS collector_notifications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        collector_id INT NOT NULL,
        title VARCHAR(100) NOT NULL DEFAULT 'Notification',
        message TEXT NOT NULL,
        is_read TINYINT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_collector_notifications_unread (collector_id, is_read, created_at),
        CONSTRAINT fk_collector_notifications_collector FOREIGN KEY (collector_id) REFERENCES collectors(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $ready = true;
}

function notify_collector(PDO $db, int $collector_id, string $message, string $title = 'Notification'): void {
    ensure_collector_notifications_table($db);
    $db->prepare('INSERT INTO collector_notifications (collector_id,title,message,created_at) VALUES (?,?,?,?)')
       ->execute([$collector_id, $title, $message, now_pht()]);
}

function notify_all_sitio(PDO $db, string $sitio, string $message, string $title = 'Announcement'): void {
    $stmt = $db->prepare("SELECT id FROM users WHERE sitio=? AND role IN ('resident','leader')");
    $stmt->execute([$sitio]);
    foreach ($stmt->fetchAll() as $r) {
        insert_user_notification($db, (int)$r['id'], $message, $title);
    }
    // SMS notify
    if (file_exists(__DIR__.'/../config/sms.php')) {
        require_once __DIR__.'/../config/sms.php';
        send_sms_to_sitio($sitio, strip_tags($message));
    }
}

function notify_all_admins(PDO $db, string $message, string $title = 'Admin Alert'): void {
    try {
        ensure_admin_notifications_table($db);
        $admins = $db->query('SELECT id FROM administrators')->fetchAll();
        $ins = $db->prepare('INSERT INTO admin_notifications (admin_id,title,message,created_at) VALUES (?,?,?,?)');
        foreach ($admins as $admin) $ins->execute([$admin['id'], $title, $message, now_pht()]);
    } catch (Throwable $e) {
        error_log('Could not create admin notification: ' . $e->getMessage());
    }
}

// ── Activity Log ─────────────────────────────────────────────
// actor_type: 'admin' | 'collector' | 'resident' | 'leader' — matches
// the manuscript's polymorphic actor_id/actor_type design (Table 21),
// so collector/resident actions can be logged too, not just admin's.
function log_activity(int $actor_id, string $action_type, string $details = '', string $actor_type = 'admin', ?string $affected_table = null, ?int $affected_record_id = null): void {
    try {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $db = get_db();
        static $columns = null;
        if ($columns === null) {
            $columns = array_column($db->query('SHOW COLUMNS FROM activity_log')->fetchAll(), 'Field');
        }
        $data = [];
        $actorColumn = in_array('actor_id', $columns, true) ? 'actor_id' : null;
        if (!$actorColumn && $actor_type === 'admin' && in_array('admin_id', $columns, true)) $actorColumn = 'admin_id';
        if (!$actorColumn && in_array($actor_type === 'collector' ? 'collector_id' : 'user_id', $columns, true)) {
            $actorColumn = $actor_type === 'collector' ? 'collector_id' : 'user_id';
        }
        if ($actorColumn) $data[$actorColumn] = $actor_id;
        if (in_array('actor_type', $columns, true)) $data['actor_type'] = $actor_type;
        if (in_array('action_type', $columns, true)) $data['action_type'] = $action_type;
        elseif (in_array('action', $columns, true)) $data['action'] = $action_type;
        if (in_array('details', $columns, true)) $data['details'] = $details;
        if (in_array('affected_table', $columns, true)) $data['affected_table'] = $affected_table;
        if (in_array('affected_record_id', $columns, true)) $data['affected_record_id'] = $affected_record_id;
        if (in_array('ip_address', $columns, true)) $data['ip_address'] = $ip;
        if (in_array('created_at', $columns, true)) $data['created_at'] = now_pht();
        elseif (in_array('timestamp', $columns, true)) $data['timestamp'] = now_pht();
        if (!$data) return;
        $fields = array_keys($data);
        $quotedFields = array_map(static fn($field) => '`' . $field . '`', $fields);
        $placeholders = implode(',', array_fill(0, count($fields), '?'));
        $db->prepare('INSERT INTO activity_log (' . implode(',', $quotedFields) . ') VALUES (' . $placeholders . ')')
           ->execute(array_values($data));
    } catch (Exception $e) {}
}

function notify_sitio_leaders(PDO $db, string $sitio, string $message, string $title = 'Sitio Alert'): int {
    $stmt = $db->prepare("SELECT id FROM users WHERE role='leader' AND sitio=?");
    $stmt->execute([$sitio]);
    $leaders = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($leaders as $leaderId) {
        insert_user_notification($db, (int)$leaderId, $message, $title);
    }
    return count($leaders);
}

// ── Auto-Flag Missed Collections ─────────────────────────────
function auto_flag_missed(PDO $db): void {
    $now = now_pht();
    $stmt = $db->prepare("
        UPDATE schedules
        SET status='unverified'
        WHERE status IN ('scheduled','assigned')
        AND scheduled_at < ?
    ");
    $stmt->execute([$now]);
    $flagged = $stmt->rowCount();
    if ($flagged > 0) {
        notify_all_admins($db, "⚠️ $flagged schedule(s) passed their time without being marked as completed. Please verify.");
    }
}

// ── User Preferences ─────────────────────────────────────────
function get_preferences(int $user_id): array {
    try {
        $s = get_db()->prepare("SELECT * FROM user_preferences WHERE user_id=?");
        $s->execute([$user_id]);
        return $s->fetch() ?: ['dark_mode' => 0, 'language' => 'en'];
    } catch (Exception $e) {
        return ['dark_mode' => 0, 'language' => 'en'];
    }
}

function save_preferences(int $user_id, int $dark_mode, string $language): void {
    static $languageColumnReady = false;
    if (!$languageColumnReady) {
        get_db()->exec("ALTER TABLE user_preferences MODIFY COLUMN language VARCHAR(8) NOT NULL DEFAULT 'en'");
        $languageColumnReady = true;
    }
    if (!in_array($language, ['en', 'fil', 'ceb'], true)) $language = 'en';
    get_db()->prepare("INSERT INTO user_preferences (user_id,dark_mode,language) VALUES (?,?,?)
        ON DUPLICATE KEY UPDATE dark_mode=VALUES(dark_mode), language=VALUES(language), updated_at=NOW()")
        ->execute([$user_id, $dark_mode, $language]);
}

// ── Language ─────────────────────────────────────────────────
function get_lang(int $user_id = 0): array {
    $lang = 'en';
    if ($user_id) {
        $p = get_preferences($user_id);
        $lang = in_array(($p['language'] ?? 'en'), ['en', 'fil', 'ceb'], true) ? $p['language'] : 'en';
    }
    $file = __DIR__.'/../lang/'.$lang.'.php';
    if (!file_exists($file)) $file = __DIR__.'/../lang/en.php';
    return require $file;
}

// ── File Upload ───────────────────────────────────────────────
function save_upload(array $file, string $prefix): ?string {
    if ($file['error'] !== UPLOAD_ERR_OK) return null;
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['png','jpg','jpeg','webp','gif'])) return null;
    $fname = $prefix.'_'.time().'.'.$ext;
    $dest  = __DIR__.'/../uploads/'.$fname;
    return move_uploaded_file($file['tmp_name'], $dest) ? $fname : null;
}

function e(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}
