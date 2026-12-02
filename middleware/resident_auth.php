<?php
// ── Resident / Leader Guard ──────────────────────────────────
// Uses a role-specific cookie plus user_id + role, separate from all other areas.
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/db.php';

// A browser tab entering /leader/ reads the leader cookie; /resident/ reads
// the resident cookie. Also enforce the matching role so the two areas cannot
// be crossed by reusing a URL.
$path = $_SERVER['SCRIPT_NAME'] ?? '';
$expectedRole = strpos($path, '/leader/') !== false ? 'leader' : 'resident';
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== $expectedRole) {
    header('Location: /disbasura/login.php');
    exit;
}
