<?php
// Mock signin OAuth endpoint for CliTokenCacheCheck.php (router for `php -S`).
//
// State lives in CLI_OAUTH_STATE_DIR:
//   count         number of refresh calls served so far
//   control.json  optional one-shot action run before responding:
//                 {"action": "remove", "path": "..."}           (simulates logout)
//                 {"action": "save", "path": "...", "content": "..."} (simulates login / another process)
//                 {"refresh_token": "..."}                       (return a new refresh_token)
//                 {"invalid_grant": true}                        (answer HTTP 400 invalid_grant)

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../src/Common/autoload.php';

use Volcengine\Common\Auth\Providers\CliTokenCacheStore;

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/health') {
    echo 'ok';
    return;
}

$stateDir = getenv('CLI_OAUTH_STATE_DIR');
$countFile = $stateDir . '/count';
$fp = fopen($countFile, 'c+');
flock($fp, LOCK_EX);
$count = (int) stream_get_contents($fp) + 1;
ftruncate($fp, 0);
rewind($fp);
fwrite($fp, (string) $count);
flock($fp, LOCK_UN);
fclose($fp);

$control = [];
$controlFile = $stateDir . '/control.json';
if (file_exists($controlFile)) {
    $control = json_decode(file_get_contents($controlFile), true);
    unlink($controlFile);
}
if (isset($control['action']) && $control['action'] === 'remove') {
    CliTokenCacheStore::removeTokenCacheFile($control['path']);
} elseif (isset($control['action']) && $control['action'] === 'save') {
    CliTokenCacheStore::saveTokenCacheFile($control['path'], $control['content']);
}

if (!empty($control['invalid_grant'])) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'invalid_grant', 'error_description' => 'refresh token revoked']);
    return;
}

$response = [
    'access_token' => json_encode([
        'access_key_id' => 'AK_NEW_' . $count,
        'secret_access_key' => 'SK_NEW',
        'session_token' => 'TOKEN_NEW',
    ]),
    'expires_in' => 900,
    'token_type' => 'Bearer',
];
if (isset($control['refresh_token'])) {
    $response['refresh_token'] = $control['refresh_token'];
}
header('Content-Type: application/json');
echo json_encode($response);
