<?php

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
    echo json_encode(['error' => 'Database connection failed']);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
