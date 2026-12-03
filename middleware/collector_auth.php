<?php
// ── Collector Guard ──────────────────────────────────────────
// Uses collector_id — completely separate from admin and resident.
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/db.php';

$collectorId = (int)($_SESSION['collector_id'] ?? 0);
$collectorSessionValid = $collectorId > 0;
if ($collectorSessionValid) {
    $collectorCheck = get_db()->prepare('SELECT 1 FROM collectors WHERE id=? LIMIT 1');
    $collectorCheck->execute([$collectorId]);
    $collectorSessionValid = (bool)$collectorCheck->fetchColumn();
}

if (!$collectorSessionValid) {
    $_SESSION = [];
    session_destroy();
    header('Location: /disbasura/collector/login.php');
    exit;
}
