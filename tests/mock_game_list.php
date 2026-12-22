<?php

declare(strict_types=1);

/**
 * Mock game list for tests (php -S ... tests/mock_game_list.php): answers POST /register and POST /unregister like
 * games.dragonsys.org and keeps what it was sent.
 *
 * MOCK_DIR (env) holds:
 *   requests.json  every request received: method, path, body, user agent, accept, content type, cookie present
 *   answer.json    optional {"/register": {"status": 404, "body": {...} or "raw text"}, ...} to answer differently
 */

$dir = getenv('MOCK_DIR') ?: sys_get_temp_dir();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$fh = fopen("$dir/requests.json", 'c+');
flock($fh, LOCK_EX);
$log = json_decode((string)stream_get_contents($fh), true) ?: [];
$log[] = ['method' => $method, 'path' => $path, 'body' => file_get_contents('php://input'), 'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
    'accept' => $_SERVER['HTTP_ACCEPT'] ?? '', 'content_type' => $_SERVER['CONTENT_TYPE'] ?? '', 'cookie' => isset($_SERVER['HTTP_COOKIE'])];
ftruncate($fh, 0);
rewind($fh);
fwrite($fh, json_encode($log));
flock($fh, LOCK_UN);
fclose($fh);

header('Cache-Control: no-store');
$scripted = is_file("$dir/answer.json") ? (json_decode((string)file_get_contents("$dir/answer.json"), true) ?: []) : [];
if (isset($scripted[$path])) {
    http_response_code((int)($scripted[$path]['status'] ?? 200));
    $body = $scripted[$path]['body'] ?? '';
    if (isset($scripted[$path]['location'])) {
        header('Location: ' . $scripted[$path]['location']);
    }
    header('Content-Type: application/json');
    echo is_string($body) ? $body : json_encode($body);
    return;
}

header('Content-Type: application/json');
if ($method !== 'POST') {
    http_response_code(405);
    echo '{"ok":false,"error":"Use POST"}';
} elseif ($path === '/register') {
    http_response_code(201);
    echo '{"ok":true,"status":"added","name":"Mock game"}';
} elseif ($path === '/unregister') {
    echo '{"ok":true,"status":"removed"}';
} else {
    http_response_code(404);
    echo '{"ok":false,"error":"Not found"}';
}
