<?php

// ------------------------
// CONFIG for lfm2do.php
// ------------------------
define("CLIENT_KEY", "<your client key here>");
define("LASTFM_SESSION_USER", "<your LastFM session user here>");
define("DAYONE_JOURNAL", "<your DayOne journal name here>");
define('PROGRESS_FILE', __DIR__ . '/progress.json');
define('LOG_FILE', __DIR__ . '/lastfm_import.log');
define('FETCH_LIMIT', 200);
define('MAX_RETRIES', 5);
define('DEBUG', TRUE);
