<?php
// ── Admin Guard ──────────────────────────────────────────────
// Uses admin_id + admin_role — completely separate from
// resident (user_id/role) and collector (collector_id) sessions.
// Visiting resident or collector pages will NEVER destroy this.
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/db.php';

$adminId = (int)($_SESSION['admin_id'] ?? 0);
$adminSessionValid = $adminId > 0 && ($_SESSION['admin_role'] ?? '') === 'admin';
if ($adminSessionValid) {
    $adminCheck = get_db()->prepare('SELECT 1 FROM administrators WHERE id=? LIMIT 1');
    $adminCheck->execute([$adminId]);
    $adminSessionValid = (bool)$adminCheck->fetchColumn();
}

if (!$adminSessionValid) {
    $_SESSION = [];
    session_destroy();
    header('Location: /disbasura/admin/login.php');
    exit;
}
