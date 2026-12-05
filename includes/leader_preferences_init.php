<?php
$leaderPrefs = get_preferences((int)($_SESSION['user_id'] ?? 0));
$leaderLangCode = in_array(($leaderPrefs['language'] ?? 'en'), ['en', 'fil', 'ceb'], true) ? $leaderPrefs['language'] : 'en';
$leaderLangTag = $leaderLangCode;
$leaderIsDark = !empty($leaderPrefs['dark_mode']);
$leaderT = get_lang((int)($_SESSION['user_id'] ?? 0));
