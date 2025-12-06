<?php

require_once __DIR__ . '/Database.php';

class FCMService
{
    private $db;
    private $pdo;
    private $firebaseServerKey;

    public function __construct($dbHost, $dbName, $dbUser, $dbPass, $firebaseServerKey)
    {
        $this->db = new Database($dbHost, $dbName, $dbUser, $dbPass);
        $this->pdo = $this->db->getPdo();
        $this->firebaseServerKey = $firebaseServerKey;
    }

    /**
     * Отправка FCM уведомления
     */
    public function sendFCMNotification($token, $displayName = null)
    {
        $url = 'https://fcm.googleapis.com/fcm/send';
        
        $notification = [
            'title' => 'Учет 19',
            'body' => 'Напоминание: не забудьте внести запись',
            'icon' => '/favicon.svg',
            'sound' => 'default'
        ];

        $data = [
            'notification' => $notification,
            'to' => $token,
            'priority' => 'high'
        ];

        $headers = [
            'Authorization: key=' . $this->firebaseServerKey,
            'Content-Type: application/json'
        ];

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($error) {
            return ['success' => false, 'error' => $error];
        }

        $responseData = json_decode($response, true);

        if ($httpCode === 200 && isset($responseData['success']) && $responseData['success'] == 1) {
            return ['success' => true];
        } else {
            // Проверить, не является ли токен недействительным
            $invalidToken = false;
            if (isset($responseData['results'][0]['error'])) {
                $errorCode = $responseData['results'][0]['error'];
                // Коды ошибок, указывающие на недействительный токен
                if (in_array($errorCode, ['InvalidRegistration', 'NotRegistered', 'MismatchSenderId'])) {
                    $invalidToken = true;
                }
            }

            return [
                'success' => false,
                'error' => $responseData['results'][0]['error'] ?? 'Unknown error',
                'invalid_token' => $invalidToken
            ];
        }
    }

    /**
     * Отправить уведомления по расписанию
     */
    public function sendScheduledNotifications()
    {
        try {
            // Получить всех пользователей, которым нужно отправить уведомление
            $stmt = $this->pdo->query("
                SELECT 
                    uns.user_id,
                    uns.interval_ms,
                    uft.fcm_token,
                    u.display_name
                FROM user_notification_schedules uns
                INNER JOIN user_fcm_tokens uft ON uns.user_id = uft.user_id
                INNER JOIN users u ON uns.user_id = u.id
                WHERE uns.next_notification_at <= NOW()
                AND uft.fcm_token IS NOT NULL
                AND uft.fcm_token != ''
            ");

            $notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $results = [];

            foreach ($notifications as $notification) {
                $userId = $notification['user_id'];
                $fcmToken = $notification['fcm_token'];
                $intervalMs = $notification['interval_ms'];
                $displayName = $notification['display_name'];

                // Отправить уведомление через FCM
                $result = $this->sendFCMNotification($fcmToken, $displayName);

                if ($result['success']) {
                    // Обновить время следующего уведомления
                    $nextNotification = date('Y-m-d H:i:s', time() + ($intervalMs / 1000));
                    $updateStmt = $this->pdo->prepare("
                        UPDATE user_notification_schedules 
                        SET last_notification_at = NOW(), 
                            next_notification_at = ?,
                            updated_at = CURRENT_TIMESTAMP
                        WHERE user_id = ?
                    ");
                    $updateStmt->execute([$nextNotification, $userId]);
                    
                    $results[] = [
                        'user_id' => $userId,
                        'success' => true,
                        'message' => "Notification sent to user $userId. Next: $nextNotification"
                    ];
                } else {
                    $errorMsg = "Failed to send notification to user $userId: " . $result['error'];
                    $results[] = [
                        'user_id' => $userId,
                        'success' => false,
                        'message' => $errorMsg
                    ];
                    
                    // Если токен недействителен, удалить его
                    if (isset($result['invalid_token']) && $result['invalid_token']) {
                        $deleteStmt = $this->pdo->prepare("DELETE FROM user_fcm_tokens WHERE user_id = ? AND fcm_token = ?");
                        $deleteStmt->execute([$userId, $fcmToken]);
                        $results[count($results) - 1]['message'] .= " Removed invalid token for user $userId";
                    }
                }
            }

            return $results;
        } catch (PDOException $e) {
            error_log("Database error: " . $e->getMessage());
            throw new Exception("Database error: " . $e->getMessage());
        }
    }
}


