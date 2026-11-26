<?php
$candidates = [
    dirname(__DIR__, 3) . '/eduplay_backend/public/index.php',
    dirname(__DIR__, 2) . '/eduplay_backend/public/index.php',
    dirname(__DIR__, 2) . '/eduplay_backend/backend/public/index.php',
    dirname(__DIR__) . '/backend/public/index.php',
];
foreach ($candidates as $path) {
    if (is_file($path)) {
        require_once $path;
        return;
    }
}
http_response_code(500);
header('Content-Type: application/json');
echo json_encode(['ok' => false, 'error' => ['code' => 'BACKEND_NOT_FOUND', 'message' => 'EduPlay backend path not found.']]);
