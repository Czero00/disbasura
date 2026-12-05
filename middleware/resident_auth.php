<?php
// ── Resident / Leader Guard ──────────────────────────────────
// Uses a role-specific cookie plus user_id + role, separate from all other areas.
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/db.php';

// A browser tab entering /leader/ reads the leader cookie; /resident/ reads
// the resident cookie. Also enforce the matching role so the two areas cannot
// be crossed by reusing a URL.
$path = $_SERVER['SCRIPT_NAME'] ?? '';
$normalizedPath = str_replace('\\', '/', $path);
$isLeaderPreferencesApi = strpos($normalizedPath, '/api/leader-preferences.php') !== false;
$expectedRole = (strpos($normalizedPath, '/leader/') !== false || $isLeaderPreferencesApi) ? 'leader' : 'resident';
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== $expectedRole) {
    $_SESSION = [];
    session_destroy();
    header('Location: /disbasura/login.php');
    exit;
}
$userCheck = get_db()->prepare('SELECT 1 FROM users WHERE id=? AND role=? LIMIT 1');
$userCheck->execute([(int)$_SESSION['user_id'], $expectedRole]);
if (!$userCheck->fetchColumn()) {
    $_SESSION = [];
    session_destroy();
    header('Location: /disbasura/login.php');
    exit;
}
