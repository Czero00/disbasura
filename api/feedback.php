<?php
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/request_feedback.php';
require_once __DIR__ . '/../includes/resident_rewards.php';
header('Content-Type: application/json');
if (!isset($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'resident') { http_response_code(403); exit; }

$data = json_decode(file_get_contents('php://input'), true) ?? [];
$sid  = (int)($data['schedule_id'] ?? 0);
$rid  = (int)($data['request_id'] ?? 0);
$rating = max(1, min(5, (int)($data['rating'] ?? 5)));
$comment = trim((string)($data['comment'] ?? ''));
$comment = function_exists('mb_substr') ? mb_substr($comment, 0, 2000) : substr($comment, 0, 2000);
$uid = (int)$_SESSION['user_id'];

$db = get_db();
if ($rid > 0) {
    try {
        ensure_request_feedback_table($db);
        $requestStmt = $db->prepare("SELECT id, resident_id, collector_id FROM requests WHERE id=? AND resident_id=? AND status='completed' LIMIT 1");
        $requestStmt->execute([$rid, $uid]);
        $request = $requestStmt->fetch();
        if (!$request) { echo json_encode(['ok'=>false,'error'=>'Completed special pickup request not found.']); exit; }
        if (empty($request['collector_id'])) { echo json_encode(['ok'=>false,'error'=>'This request has no assigned collector to rate.']); exit; }

        $save = $db->prepare('INSERT INTO pickup_request_feedback (request_id,collector_id,resident_id,stars,comment) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE stars=VALUES(stars), comment=VALUES(comment), collector_id=VALUES(collector_id)');
        $save->execute([$rid, (int)$request['collector_id'], (int)$uid, $rating, $comment ?: null]);
        $pointsAwarded = award_resident_feedback_points($db, $uid, 'pickup_feedback', $rid);
        echo json_encode(['ok'=>true, 'points_awarded'=>$pointsAwarded ? 10 : 0]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok'=>false,'error'=>'Could not save this rating. Please try again.']);
    }
    exit;
}

if (!$sid) { echo json_encode(['ok'=>false,'error'=>'Missing schedule_id or request_id']); exit; }

$feedbackColumns = array_column($db->query('SHOW COLUMNS FROM feedback')->fetchAll(), 'Field');
// Check schedule exists and is completed and in user's sitio
$schedStmt = $db->prepare("SELECT id,collector_id FROM schedules WHERE id=? AND sitio=? AND status='completed' LIMIT 1");
$schedStmt->execute([$sid, (string)($_SESSION['sitio'] ?? '')]);
$sched = $schedStmt->fetch();
if (!$sched) { echo json_encode(['ok'=>false,'error'=>'Schedule not found']); exit; }

try {
    $userColumn = null;
    foreach (['user_id', 'rated_by', 'resident_id'] as $candidate) {
        if (in_array($candidate, $feedbackColumns, true)) { $userColumn = $candidate; break; }
    }
    $feedbackData = ['schedule_id' => $sid];
    if ($userColumn) $feedbackData[$userColumn] = $uid;
    if (in_array('collector_id', $feedbackColumns, true)) $feedbackData['collector_id'] = $sched['collector_id'];
    if (in_array('rating', $feedbackColumns, true)) $feedbackData['rating'] = $rating;
    if (in_array('stars', $feedbackColumns, true)) $feedbackData['stars'] = $rating;
    if (in_array('comment', $feedbackColumns, true)) $feedbackData['comment'] = $comment;
    $fields = array_keys($feedbackData);
    $quotedFields = array_map(static fn($field) => '`' . $field . '`', $fields);
    $updates = [];
    foreach (['rating', 'stars', 'comment'] as $field) {
        if (in_array($field, $fields, true)) $updates[] = "`$field`=VALUES(`$field`)";
    }
    $sql = 'INSERT INTO feedback (' . implode(',', $quotedFields) . ') VALUES (' . implode(',', array_fill(0, count($fields), '?')) . ')';
    if ($updates) $sql .= ' ON DUPLICATE KEY UPDATE ' . implode(',', $updates);
    $db->prepare($sql)->execute(array_values($feedbackData));
    $pointsAwarded = award_resident_feedback_points($db, $uid, 'schedule_feedback', $sid);
    echo json_encode(['ok'=>true, 'points_awarded'=>$pointsAwarded ? 10 : 0]);
} catch (Exception $e) {
    echo json_encode(['ok'=>false,'error'=>$e->getMessage()]);
}
