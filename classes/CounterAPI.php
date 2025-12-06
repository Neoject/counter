<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Logger.php';
require_once __DIR__ . '/Auth.php';

class CounterAPI
{
    private $db;
    private $pdo;
    private $logger;
    private $auth;

    public function __construct($dbHost, $dbName, $dbUser, $dbPass, $validApiKeys = [])
    {
        $this->db = new Database($dbHost, $dbName, $dbUser, $dbPass);
        $this->pdo = $this->db->getPdo();
        $this->logger = new Logger();
        $this->auth = new Auth($this->pdo, $validApiKeys);
    }

    /**
     * @param $data
     * @param int $statusCode
     * @return void
     */
    private function jsonResponse($data, int $statusCode = 200)
    {
        http_response_code($statusCode);
        echo json_encode($data);
        exit;
    }

    /**
     * Handle POST requests
     */
    public function handlePost($input)
    {
        $action = trim($input['action'] ?? '');

        switch ($action) {
            case 'login':
                $this->handleLogin($input);
                break;
            case 'verify':
                $this->handleVerify();
                break;
            case 'register':
                $this->handleRegister($input);
                break;
            case 'create_user':
                $this->handleCreateUser($input);
                break;
            case 'list_users':
                $this->handleListUsers();
                break;
            case 'save_fcm_token':
                $this->handleSaveFcmToken($input);
                break;
            case 'remove_fcm_token':
                $this->handleRemoveFcmToken();
                break;
            case 'update_notification_schedule':
                $this->handleUpdateNotificationSchedule($input);
                break;
            case 'create':
                $this->handleCreate($input);
                break;
            case 'update':
                $this->handleUpdate($input);
                break;
            case 'delete':
                $this->handleDelete($input);
                break;
            default:
                $this->logger->writeLog('invalid_action', ['input' => $input], false, 'Invalid action');
                $this->jsonResponse(['error' => 'Invalid action'], 400);
        }
    }

    /**
     * Handle GET requests
     */
    public function handleGet()
    {
        if (!$this->auth->authenticateRequest()) {
            $this->logger->writeLog('auth_failed', [], false, 'Invalid credentials');
            $this->jsonResponse(['error' => 'Authentication required'], 401);
        }

        try {
            $stmt = $this->pdo->query("SELECT id, entry_date, TIME_FORMAT(time_value, '%H:%i') as time, amount as count, status FROM time_entries WHERE status IS NULL OR status = 0 ORDER BY entry_date DESC, time");
            $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $groupedEntries = [];

            foreach ($entries as $entry) {
                $date = date('m-d', strtotime($entry['entry_date']));
                if (!isset($groupedEntries[$date])) {
                    $groupedEntries[$date] = [
                        'date' => $date,
                        'total' => 0,
                        'entries' => []
                    ];
                }
                $groupedEntries[$date]['total'] += $entry['count'];
                $groupedEntries[$date]['entries'][] = $entry;
            }

            $this->jsonResponse(array_values($groupedEntries));
        } catch (PDOException $e) {
            $this->jsonResponse(['error' => 'Database query failed'], 500);
        }
    }

    /**
     * Handle login action
     */
    private function handleLogin($input)
    {
        if (empty($input['username']) || empty($input['password'])) {
            $this->logger->writeLog('login_failed_validation', ['input' => $input], false, 'Missing username or password');
            $this->jsonResponse(['error' => 'Username and password are required'], 400);
        }

        $username = $input['username'];
        $password = $input['password'];

        try {
            $stmt = $this->pdo->prepare("SELECT id, username, password_hash, display_name, api_token FROM users WHERE username = ?");
            $stmt->execute([$username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user && password_verify($password, $user['password_hash'])) {
                // Generate API token if it doesn't exist
                $api_token = $user['api_token'];
                if (empty($api_token)) {
                    $api_token = bin2hex(random_bytes(32));
                    $updateStmt = $this->pdo->prepare("UPDATE users SET api_token = ? WHERE id = ?");
                    $updateStmt->execute([$api_token, $user['id']]);
                }

                $this->logger->writeLog('login_success', ['username' => $username, 'user_id' => $user['id']], true, null);
                $this->jsonResponse([
                    'success' => true,
                    'username' => $user['username'],
                    'display_name' => $user['display_name'],
                    'api_token' => $api_token
                ]);
            } else {
                $this->logger->writeLog('login_failed', ['username' => $username], false, 'Неверные логин или пароль');
                $this->jsonResponse(['error' => 'Invalid username or password'], 401);
            }
        } catch (PDOException $e) {
            $this->logger->writeLog('login_error', ['username' => $username], false, $e->getMessage());
            $this->jsonResponse(['error' => 'Database error during login'], 500);
        }
    }

    /**
     * Handle verify action
     */
    private function handleVerify()
    {
        $headers = getallheaders();
        if (isset($headers['Authorization'])) {
            $authHeader = $headers['Authorization'];
            if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
                $token = $matches[1];

                try {
                    // First try to verify by api_token
                    $stmt = $this->pdo->prepare("SELECT id, username, display_name, role FROM users WHERE api_token = ?");
                    $stmt->execute([$token]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);

                    // If not found by api_token, try username (for backward compatibility)
                    if (!$user) {
                        $stmt = $this->pdo->prepare("SELECT id, username, display_name, role FROM users WHERE username = ?");
                        $stmt->execute([$token]);
                        $user = $stmt->fetch(PDO::FETCH_ASSOC);
                    }

                    if ($user) {
                        $this->logger->writeLog('verify_success', ['username' => $user['username'], 'user_id' => $user['id']], true, null);
                        $this->jsonResponse([
                            'success' => true,
                            'username' => $user['username'],
                            'display_name' => $user['display_name'],
                            'role' => $user['role']
                        ]);
                    }
                } catch (PDOException $e) {
                    $this->logger->writeLog('verify_error', [], false, $e->getMessage());
                }
            }
        }

        $this->logger->writeLog('verify_failed', [], false, 'Invalid token');
        $this->jsonResponse(['error' => 'Invalid token'], 401);
    }

    /**
     * Handle register action
     */
    private function handleRegister($input)
    {
        try {
            $stmt = $this->pdo->query("SELECT COUNT(*) as count FROM users");
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $userCount = (int)$result['count'];

            if ($userCount > 0) {
                $this->logger->writeLog('register_failed', [], false, 'Registration is closed. Users already exist.');
                $this->jsonResponse(['error' => 'Registration is closed. Please contact an administrator.'], 403);
            }
        } catch (PDOException $e) {
            $this->logger->writeLog('register_error', [], false, 'Failed to check user count: ' . $e->getMessage());
            $this->jsonResponse(['error' => 'Database error during registration check'], 500);
        }

        if (empty($input['username']) || empty($input['password']) || empty($input['display_name'])) {
            $this->logger->writeLog('register_validation_failed', ['input' => $input], false, 'Missing required fields');
            $this->jsonResponse(['error' => 'Username, password, and display name are required'], 400);
        }

        $username = trim($input['username']);
        $password = $input['password'];
        $display_name = trim($input['display_name']);

        if (!preg_match('/^[a-zA-Z0-9_]{3,20}$/', $username)) {
            $this->logger->writeLog('register_invalid_username', ['username' => $username], false, 'Invalid username format');
            $this->jsonResponse(['error' => 'Username must be 3-20 characters long and contain only letters, numbers, and underscores'], 400);
        }

        if (strlen($password) < 6) {
            $this->logger->writeLog('register_weak_password', [], false, 'Password too short');
            $this->jsonResponse(['error' => 'Password must be at least 6 characters long'], 400);
        }

        try {
            $stmt = $this->pdo->prepare("SELECT id FROM users WHERE username = ?");
            $stmt->execute([$username]);
            if ($stmt->fetch()) {
                $this->logger->writeLog('register_username_exists', ['username' => $username], false, 'Username already exists');
                $this->jsonResponse(['error' => 'Username already exists'], 409);
            }

            // First user becomes admin
            $role = 'admin';
            $api_token = bin2hex(random_bytes(32)); // Generate a secure token

            $stmt = $this->pdo->prepare("INSERT INTO users (username, password_hash, display_name, role, api_token) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([
                $username,
                password_hash($password, PASSWORD_DEFAULT),
                $display_name,
                $role,
                $api_token
            ]);

            $newUserId = $this->pdo->lastInsertId();
            $this->logger->writeLog('register_success', [
                'new_user_id' => $newUserId,
                'username' => $username,
                'display_name' => $display_name,
                'role' => $role
            ], true, null);

            $this->jsonResponse([
                'success' => true,
                'user_id' => $newUserId,
                'username' => $username,
                'display_name' => $display_name,
                'role' => $role,
                'api_token' => $api_token
            ]);
        } catch (PDOException $e) {
            $this->logger->writeLog('register_error', ['username' => $username], false, $e->getMessage());
            $this->jsonResponse(['error' => 'Failed to register user: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Handle create_user action
     */
    private function handleCreateUser($input)
    {
        if (!$this->auth->authenticateRequest()) {
            $this->logger->writeLog('create_user_auth_failed', [], false, 'Authentication required');
            $this->jsonResponse(['error' => 'Authentication required'], 401);
        }

        if (!$this->auth->isAdmin()) {
            $this->logger->writeLog('create_user_permission_denied', [], false, 'Admin access required');
            $this->jsonResponse(['error' => 'Admin access required'], 403);
        }

        if (empty($input['username']) || empty($input['password']) || empty($input['display_name'])) {
            $this->logger->writeLog('create_user_validation_failed', ['input' => $input], false, 'Missing required fields');
            $this->jsonResponse(['error' => 'Username, password, and display name are required'], 400);
        }

        $username = trim($input['username']);
        $password = $input['password'];
        $display_name = trim($input['display_name']);
        $role = isset($input['role']) && in_array($input['role'], ['admin', 'user']) ? $input['role'] : 'user';

        if (!preg_match('/^[a-zA-Z0-9_]{3,20}$/', $username)) {
            $this->logger->writeLog('create_user_invalid_username', ['username' => $username], false, 'Invalid username format');
            $this->jsonResponse(['error' => 'Username must be 3-20 characters long and contain only letters, numbers, and underscores'], 400);
        }

        if (strlen($password) < 6) {
            $this->logger->writeLog('create_user_weak_password', [], false, 'Password too short');
            $this->jsonResponse(['error' => 'Password must be at least 6 characters long'], 400);
        }

        try {
            $stmt = $this->pdo->prepare("SELECT id FROM users WHERE username = ?");
            $stmt->execute([$username]);
            if ($stmt->fetch()) {
                $this->logger->writeLog('create_user_username_exists', ['username' => $username], false, 'Username already exists');
                $this->jsonResponse(['error' => 'Username already exists'], 409);
            }

            $api_token = bin2hex(random_bytes(32)); // Generate a secure token
            $stmt = $this->pdo->prepare("INSERT INTO users (username, password_hash, display_name, role, api_token) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([
                $username,
                password_hash($password, PASSWORD_DEFAULT),
                $display_name,
                $role,
                $api_token
            ]);

            $newUserId = $this->pdo->lastInsertId();
            $this->logger->writeLog('create_user_success', [
                'new_user_id' => $newUserId,
                'username' => $username,
                'display_name' => $display_name,
                'role' => $role
            ], true, null);

            $this->jsonResponse([
                'success' => true,
                'user_id' => $newUserId,
                'username' => $username,
                'display_name' => $display_name,
                'role' => $role
            ]);
        } catch (PDOException $e) {
            $this->logger->writeLog('create_user_error', ['username' => $username], false, $e->getMessage());
            $this->jsonResponse(['error' => 'Failed to create user: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Handle list_users action
     */
    private function handleListUsers()
    {
        if (!$this->auth->authenticateRequest()) {
            $this->logger->writeLog('list_users_auth_failed', [], false, 'Authentication required');
            $this->jsonResponse(['error' => 'Authentication required'], 401);
        }

        if (!$this->auth->isAdmin()) {
            $this->logger->writeLog('list_users_permission_denied', [], false, 'Admin access required');
            $this->jsonResponse(['error' => 'Admin access required'], 403);
        }

        try {
            $stmt = $this->pdo->query("SELECT id, username, display_name, role, created_at FROM users ORDER BY created_at DESC");
            $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            $this->logger->writeLog('list_users_success', ['count' => count($users)], true, null);
            $this->jsonResponse(['success' => true, 'users' => $users]);
        } catch (PDOException $e) {
            $this->logger->writeLog('list_users_error', [], false, $e->getMessage());
            $this->jsonResponse(['error' => 'Failed to fetch users'], 500);
        }
    }

    /**
     * Handle save_fcm_token action
     */
    private function handleSaveFcmToken($input)
    {
        if (!$this->auth->authenticateRequest()) {
            $this->logger->writeLog('save_fcm_token_auth_failed', [], false, 'Authentication required');
            $this->jsonResponse(['error' => 'Authentication required'], 401);
        }

        if (empty($input['fcm_token'])) {
            $this->logger->writeLog('save_fcm_token_validation_failed', [], false, 'FCM token is required');
            $this->jsonResponse(['error' => 'FCM token is required'], 400);
        }

        try {
            $userId = $this->auth->getUserIdFromToken();
            if (!$userId) {
                $this->jsonResponse(['error' => 'Invalid token'], 401);
            }

            $fcmToken = $input['fcm_token'];

            // Создать таблицу, если её нет
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS user_fcm_tokens (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                fcm_token VARCHAR(255) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY unique_user_token (user_id, fcm_token),
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )");

            // Сохранить или обновить токен
            $stmt = $this->pdo->prepare("INSERT INTO user_fcm_tokens (user_id, fcm_token) 
                                       VALUES (?, ?) 
                                       ON DUPLICATE KEY UPDATE fcm_token = VALUES(fcm_token), updated_at = CURRENT_TIMESTAMP");
            $stmt->execute([$userId, $fcmToken]);

            $this->logger->writeLog('save_fcm_token_success', ['user_id' => $userId], true, null);
            $this->jsonResponse(['success' => true, 'message' => 'FCM token saved']);
        } catch (PDOException $e) {
            $this->logger->writeLog('save_fcm_token_error', [], false, $e->getMessage());
            $this->jsonResponse(['error' => 'Failed to save FCM token: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Handle remove_fcm_token action
     */
    private function handleRemoveFcmToken()
    {
        if (!$this->auth->authenticateRequest()) {
            $this->logger->writeLog('remove_fcm_token_auth_failed', [], false, 'Authentication required');
            $this->jsonResponse(['error' => 'Authentication required'], 401);
        }

        try {
            $userId = $this->auth->getUserIdFromToken();
            if (!$userId) {
                $this->jsonResponse(['error' => 'Invalid token'], 401);
            }

            // Удалить все токены пользователя
            $stmt = $this->pdo->prepare("DELETE FROM user_fcm_tokens WHERE user_id = ?");
            $stmt->execute([$userId]);

            $this->logger->writeLog('remove_fcm_token_success', ['user_id' => $userId], true, null);
            $this->jsonResponse(['success' => true, 'message' => 'FCM token removed']);
        } catch (PDOException $e) {
            $this->logger->writeLog('remove_fcm_token_error', [], false, $e->getMessage());
            $this->jsonResponse(['error' => 'Failed to remove FCM token: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Handle update_notification_schedule action
     */
    private function handleUpdateNotificationSchedule($input)
    {
        if (!$this->auth->authenticateRequest()) {
            $this->logger->writeLog('update_notification_schedule_auth_failed', [], false, 'Authentication required');
            $this->jsonResponse(['error' => 'Authentication required'], 401);
        }

        if (!isset($input['interval_ms']) || $input['interval_ms'] <= 0) {
            $this->logger->writeLog('update_notification_schedule_validation_failed', [], false, 'Invalid interval');
            $this->jsonResponse(['error' => 'Valid interval_ms is required'], 400);
        }

        try {
            $userId = $this->auth->getUserIdFromToken();
            if (!$userId) {
                $this->jsonResponse(['error' => 'Invalid token'], 401);
            }

            $intervalMs = (int)$input['interval_ms'];

            // Создать таблицу, если её нет
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS user_notification_schedules (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL UNIQUE,
                interval_ms INT NOT NULL,
                last_notification_at TIMESTAMP NULL,
                next_notification_at TIMESTAMP NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            )");

            // Вычислить следующее время уведомления
            $nextNotification = date('Y-m-d H:i:s', time() + ($intervalMs / 1000));

            // Сохранить или обновить расписание
            $stmt = $this->pdo->prepare("INSERT INTO user_notification_schedules (user_id, interval_ms, next_notification_at) 
                                       VALUES (?, ?, ?) 
                                       ON DUPLICATE KEY UPDATE interval_ms = VALUES(interval_ms), 
                                       next_notification_at = VALUES(next_notification_at), 
                                       updated_at = CURRENT_TIMESTAMP");
            $stmt->execute([$userId, $intervalMs, $nextNotification]);

            $this->logger->writeLog('update_notification_schedule_success', [
                'user_id' => $userId,
                'interval_ms' => $intervalMs
            ], true, null);
            $this->jsonResponse(['success' => true, 'next_notification_at' => $nextNotification]);
        } catch (PDOException $e) {
            $this->logger->writeLog('update_notification_schedule_error', [], false, $e->getMessage());
            $this->jsonResponse(['error' => 'Failed to update schedule: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Handle create action
     */
    private function handleCreate($input)
    {
        if (empty($input['time']) || !isset($input['count']) || empty($input['date'])) {
            $this->logger->writeLog('create_failed_validation', ['input' => $input], false, 'Missing required fields');
            $this->jsonResponse(['error' => 'Time, date and count are required'], 400);
        }

        try {
            $stmt = $this->pdo->prepare("INSERT INTO time_entries (entry_date, time_value, amount) VALUES (:date, :time, :amount)");
            $stmt->execute([
                ':date' => $input['date'],
                ':time' => $input['time'],
                ':amount' => (int)$input['count']
            ]);

            $newId = $this->pdo->lastInsertId();
            $this->logger->writeLog('create', [
                'id' => $newId,
                'date' => $input['date'],
                'time' => $input['time'],
                'count' => (int)$input['count']
            ], true, null);

            $this->jsonResponse(['success' => true, 'id' => $newId]);
        } catch (PDOException $e) {
            $this->logger->writeLog('create_error', ['input' => $input], false, $e->getMessage());
            $this->jsonResponse(['error' => 'Failed to create entry ' . $e->getMessage()], 500);
        }
    }

    /**
     * Handle update action
     */
    private function handleUpdate($input)
    {
        if (empty($input['id']) || !isset($input['data']) || !is_array($input['data'])) {
            $this->logger->writeLog('update_failed_validation', ['input' => $input], false, 'Missing ID or data');
            $this->jsonResponse(['error' => 'ID and data are required for update'], 400);
        }

        $id = (int)$input['id'];
        $fields = [];
        $params = [':id' => $id];

        if (isset($input['data']['status'])) {
            $fields[] = 'status = :status';
            $params[':status'] = (int)$input['data']['status'];
        }

        if (empty($fields)) {
            $this->logger->writeLog('update_failed_validation', ['input' => $input], false, 'No valid fields');
            $this->jsonResponse(['error' => 'No valid fields to update'], 400);
        }

        try {
            $sql = 'UPDATE time_entries SET ' . implode(', ', $fields) . ' WHERE id = :id';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $this->logger->writeLog('update', ['id' => $id, 'data' => $input['data']], true, null);
            $this->jsonResponse(['success' => true]);
        } catch (PDOException $e) {
            $this->logger->writeLog('update_error', ['id' => $id, 'data' => $input['data']], false, $e->getMessage());
            $this->jsonResponse(['error' => 'Failed to update entry'], 500);
        }
    }

    /**
     * Handle delete action
     */
    private function handleDelete($input)
    {
        if (empty($input['id'])) {
            $this->logger->writeLog('delete_failed_validation', ['input' => $input], false, 'Missing ID');
            $this->jsonResponse(['error' => 'ID is required for deletion'], 400);
        }

        try {
            $stmt = $this->pdo->prepare("UPDATE time_entries SET status = 1 WHERE id = :id");
            $stmt->execute([':id' => (int)$input['id']]);
            $this->logger->writeLog('delete', ['id' => (int)$input['id'], 'status' => 1], true, null);
            $this->jsonResponse(['success' => true]);
        } catch (PDOException $e) {
            $this->logger->writeLog('delete_error', ['id' => (int)$input['id']], false, $e->getMessage());
            $this->jsonResponse(['error' => 'Failed to delete entry'], 500);
        }
    }

    /**
     * Main entry point for API
     */
    public function run()
    {
        header('Content-Type: application/json');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        
        // Handle OPTIONS request for CORS preflight
        if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            http_response_code(200);
            exit;
        }

        $method = $_SERVER['REQUEST_METHOD'];
        $raw_input = file_get_contents('php://input');
        $input = json_decode($raw_input, true) ?? [];

        if ($method === 'POST') {
            // Check authentication for actions that require it
            $publicActions = ['login', 'register', 'verify'];
            $action = trim($input['action'] ?? '');
            
            if (!in_array($action, $publicActions) && !$this->auth->authenticateRequest()) {
                $this->logger->writeLog('auth_failed', [], false, 'Invalid credentials');
                $this->jsonResponse(['error' => 'Authentication required'], 401);
            }

            $this->handlePost($input);
        } elseif ($method === 'GET') {
            $this->handleGet();
        } else {
            $this->jsonResponse(['error' => 'Invalid request method'], 405);
        }
    }
}

