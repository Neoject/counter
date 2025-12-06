<?php
/**
 * Скрипт для отправки FCM уведомлений по расписанию
 * Запускать через cron: php /path/to/send_fcm_notifications.php
 * Или каждые 5 минут
 */

require_once __DIR__ . '/classes/FCMService.php';

$db_host = 'localhost';
$db_name = 'uberssite_counter';
$db_user = 'uberssite_c17';
$db_pass = 'hohol1488';

// Firebase Server Key - ЗАМЕНИТЕ НА ВАШ СЕРВЕРНЫЙ КЛЮЧ из Firebase Console
$firebaseServerKey = 'YOUR_FIREBASE_SERVER_KEY';

try {
    $fcmService = new FCMService($db_host, $db_name, $db_user, $db_pass, $firebaseServerKey);
    $results = $fcmService->sendScheduledNotifications();

    foreach ($results as $result) {
        echo $result['message'] . "\n";
    }
} catch (PDOException $e) {
    error_log("Database error: " . $e->getMessage());
    echo "Database error: " . $e->getMessage() . "\n";
} catch (Exception $e) {
    error_log("Error: " . $e->getMessage());
    echo "Error: " . $e->getMessage() . "\n";
}

