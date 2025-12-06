<?php
// Set error reporting for debugging (disable in production)
// error_reporting(E_ALL);
// ini_set('display_errors', 0);

// Set headers first for CORS
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

// Handle OPTIONS preflight request
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Check if classes directory exists
if (!file_exists(__DIR__ . '/classes/CounterAPI.php')) {
    http_response_code(500);
    echo json_encode([
        'error' => 'API configuration error',
        'message' => 'CounterAPI class file not found',
        'path' => __DIR__ . '/classes/CounterAPI.php'
    ]);
    exit;
}

require_once __DIR__ . '/classes/CounterAPI.php';

$db_host = 'localhost';
$db_name = 'uberssite_counter';
$db_user = 'uberssite_c17';
$db_pass = 'hohol1488';
$validApiKeys = ['pugrMwmcXrwEgQngkrY7ksYhXmgA8JPVGqXsB3FZirzvXgC83KxPw1crB4g4frroJBZK4w4bbGnAi3UtchfJ'];

try {
    $api = new CounterAPI($db_host, $db_name, $db_user, $db_pass, $validApiKeys);
    $api->run();
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database connection failed', 'message' => $e->getMessage()]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
