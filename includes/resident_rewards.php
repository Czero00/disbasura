<?php

/** Create the resident participation points ledger on installations that predate it. */
function ensure_resident_rewards_table(PDO $db): void {
    static $ready = false;
    if ($ready) return;

    $db->exec("CREATE TABLE IF NOT EXISTS resident_reward_events (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        activity_type ENUM('schedule_feedback','pickup_feedback') NOT NULL,
        activity_id INT NOT NULL,
        points SMALLINT UNSIGNED NOT NULL DEFAULT 10,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_resident_reward_activity (user_id, activity_type, activity_id),
        INDEX idx_resident_reward_user (user_id),
        CONSTRAINT fk_resident_reward_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $ready = true;
}

/** Award points once per completed collection feedback, even if the rating is later edited. */
function award_resident_feedback_points(PDO $db, int $userId, string $activityType, int $activityId): bool {
    if (!in_array($activityType, ['schedule_feedback', 'pickup_feedback'], true) || $userId < 1 || $activityId < 1) {
        return false;
    }
    ensure_resident_rewards_table($db);
    $stmt = $db->prepare('INSERT IGNORE INTO resident_reward_events (user_id,activity_type,activity_id,points) VALUES (?,?,?,10)');
    $stmt->execute([$userId, $activityType, $activityId]);
    return $stmt->rowCount() === 1;
}

