<?php
// DisBasura — Simple session, NO timeout, NO expiry
//
// Each role area gets its own session cookie so accounts can stay signed
// in independently in different tabs of the same browser.
if (session_status() === PHP_SESSION_NONE) {
    $path = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $isLeaderPreferencesApi = strpos($path, '/api/leader-preferences.php') !== false;
    $role = $_GET['role'] ?? ''; // used by logout.php, which sits outside /admin//collector/
    if (strpos($path, '/admin/') !== false || $role === 'admin') {
        session_name('disbasura_admin');
    } elseif (strpos($path, '/collector/') !== false || $role === 'collector') {
        session_name('disbasura_collector');
    } elseif (strpos($path, '/leader/') !== false || $isLeaderPreferencesApi || $role === 'leader') {
        session_name('disbasura_leader');
    } elseif (strpos($path, '/resident/') !== false || $role === 'resident') {
        session_name('disbasura_resident');
    } else {
        session_name('disbasura_resident'); // public pages and resident registration
    }
    session_start();
}
