<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/__health') {
    http_response_code(200);
    echo 'ok';
    return true;
}

$raw = file_get_contents('php://input') ?: '';
$headers = function_exists('getallheaders') ? getallheaders() : [];
$record = [
    'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
    'path' => $path,
    'headers' => array_change_key_case($headers, CASE_LOWER),
    'body' => json_decode($raw, true),
    'raw' => $raw,
];
$stateDirectory = getenv('FAKE_ADMIN_STATE_DIR');
if (is_string($stateDirectory) && $stateDirectory !== '') {
    file_put_contents(
        $stateDirectory . '/requests.jsonl',
        json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

header('Content-Type: application/json');
if (in_array($path, ['/api/registry', '/api/registryRemove', '/api/callback'], true)) {
    echo json_encode(['code' => 200, 'data' => null, 'msg' => 'Success', 'success' => true]);
    return true;
}

http_response_code(404);
echo json_encode(['code' => 404, 'msg' => 'Not Found']);
return true;
