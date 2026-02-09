<?php

/**
 * f2do.php
 *
 * Scan through last seven days last.fm scrobbles and output them to a DayOne journal.
 *
 * @author     Neil Thompson <neil@spokenlikeageek.com>
 * @copyright  2026 Neil Thompson
 * @license    https://www.gnu.org/licenses/gpl-3.0.en.html  GNU General Public License v3.0
 * @link       https://github.com/williamsdb/lastfm-to-dayone
 * @see        https://www.spokenlikeageek.com/2026/12/01/exporting-lastfm-tracks-to-day-one/ Blog post
 *
 * ARGUMENTS
 * - None
 *
 */

// turn off reporting of notices
error_reporting(E_ALL & ~E_NOTICE);

// ------------------------
// LOAD PARAMETERS
// ------------------------
try {
    require __DIR__ . '/config.php';
} catch (\Throwable $th) {
    die('config.php file not found. Have you renamed from config_dummy.php?');
}

// ------------------------
// LOAD PROGRESS
// ------------------------
$state = [
    'last_imported_id' => null
];

// ------------------------
// FETCH LASTFM TRACKS, FILTER, GROUP BY DATE, AND IMPORT TO DAYONE
// ------------------------
if (file_exists(PROGRESS_FILE)) {
    $raw = file_get_contents(PROGRESS_FILE);
    $json = json_decode($raw, true);
    if (is_array($json)) {
        $state = array_merge($state, $json);
    }
}

// Fetch last seven days of tracks from Last.fm
$sevenDaysAgo = time() - (7 * 24 * 60 * 60);
$tracks = fetchLastfmTracks(
    LASTFM_SESSION_USER,
    CLIENT_KEY,
    FETCH_LIMIT,
    $sevenDaysAgo,
    $state['last_imported_id']
);

// Filter tracks after last imported and group by date
$groupedByDate = [];
$latestImported = null;
foreach ($tracks as $track) {
    $timestamp = (int)$track['date']['uts'];

    if ($timestamp < $sevenDaysAgo) break;
    if ($state['last_imported_id'] !== null && $timestamp <= $state['last_imported_id']) break;

    $date = date('Y-m-d', $timestamp);
    if (!isset($groupedByDate[$date])) {
        $groupedByDate[$date] = [];
    }

    $groupedByDate[$date][] = [
        'artist' => $track['artist']['#text'] ?? '',
        'album' => $track['album']['#text'] ?? '',
        'name' => $track['name'] ?? '',
        'url' => $track['url'] ?? '',
        'date' => $track['date']['#text'] ?? ''
    ];

    if ($latestImported === null || $timestamp > $latestImported) {
        $latestImported = $timestamp;
    }
}
// Process each day and import to Day One
foreach ($groupedByDate as $date => $dayTracks) {

    $markdown = generateTrackTable($dayTracks, $date);
    importTracksToDayOne($markdown, $date);
}

logMessage("Last.fm import complete for last 7 days.");

if ($latestImported !== null) {
    $state['last_imported_id'] = $latestImported;
    saveProgress($state);
}

// ------------------------
// FUNCTIONS
// ------------------------

function fetchLastfmTracks($user, $apiKey, $limit = 200, $minTimestamp = null, $lastImportedId = null)
{
    $allTracks = [];
    $page = 1;
    $totalPages = 1;
    $limit = min((int)$limit, 200);

    do {
        $result = fetchLastfmPage($user, $apiKey, $limit, $page);
        $pageTracks = $result['tracks'];
        $attr = $result['attr'];

        if (isset($attr['totalPages'])) {
            $totalPages = (int)$attr['totalPages'];
        }

        foreach ($pageTracks as $track) {
            if (!isset($track['date']['uts'])) {
                // Skip "now playing" items that don't have a timestamp.
                continue;
            }

            $timestamp = (int)$track['date']['uts'];

            if ($minTimestamp !== null && $timestamp < $minTimestamp) {
                break 2;
            }

            if ($lastImportedId !== null && $timestamp <= $lastImportedId) {
                break 2;
            }

            $allTracks[] = $track;
        }

        $page++;
    } while ($page <= $totalPages);

    return $allTracks;
}

function fetchLastfmPage($user, $apiKey, $limit, $page)
{
    $url = "https://ws.audioscrobbler.com/2.0/"
        . "?method=user.getrecenttracks"
        . "&user=" . urlencode($user)
        . "&api_key=" . urlencode($apiKey)
        . "&limit=" . urlencode($limit)
        . "&page=" . urlencode($page)
        . "&format=json";

    $maxRetries = defined('MAX_RETRIES') ? max(1, (int)MAX_RETRIES) : 3;
    $attempt = 0;

    while (true) {
        $attempt++;

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'lastfm-to-dayone/1.0',
        ]);

        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response !== false && $httpCode >= 200 && $httpCode < 300) {
            $data = json_decode($response, true);
            if (!isset($data['recenttracks']['track'])) {
                throw new RuntimeException("Unexpected Last.fm API response format");
            }

            $tracks = $data['recenttracks']['track'];
            $tracks = is_array($tracks[0] ?? null) ? $tracks : [$tracks];
            $attr = $data['recenttracks']['@attr'] ?? [];

            return [
                'tracks' => $tracks,
                'attr' => $attr,
            ];
        }

        if ($attempt >= $maxRetries) {
            if ($response === false) {
                throw new RuntimeException("cURL error: " . $curlError);
            }
            throw new RuntimeException("HTTP error $httpCode: $response");
        }

        // Exponential backoff (1s, 2s, 4s, ...)
        $delaySeconds = 1 << ($attempt - 1);
        sleep($delaySeconds);
    }
}

function generateTrackTable($tracks, $date)
{
    $markdown = "# Tracks Played " . PHP_EOL . PHP_EOL;

    foreach ($tracks as $track) {
        $markdown .= "- [" . $track['name'] . "](" . $track['url'] . ") by " . $track['artist'];
        if (!empty($track['album'])) {
            $markdown .= " from *" . $track['album'] . "*";
        }
        $markdown .= PHP_EOL;
    }

    return $markdown;
}

function importTracksToDayOne($markdown, $date)
{
    $formatted_date = date('Y-m-d H:i:s', strtotime($date));

    $cmd = 'dayone --journal "' . addslashes(DAYONE_JOURNAL) . '" --date "' . $formatted_date . '"';
    $cmd .= ' new ' . escapeshellarg($markdown);

    exec($cmd . ' 2>&1', $output, $return_var);
    if ($return_var != 0) {
        logMessage("Error creating DayOne entry for $date: " . implode("\n", $output));
        throw new RuntimeException("DayOne import failed");
    }

    logMessage("Imported tracks for $formatted_date");
}

function saveProgress($state)
{
    file_put_contents(PROGRESS_FILE, json_encode($state), LOCK_EX);
}

function logMessage($msg)
{
    if (!DEBUG) return;
    $timestamp = date('Y-m-d H:i:s');
    echo "[$timestamp] $msg\n";
    file_put_contents(LOG_FILE, "[$timestamp] $msg\n", FILE_APPEND);
}
