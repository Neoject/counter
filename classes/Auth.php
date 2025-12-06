<?php

class Auth
{
    private $pdo;
    private $validApiKeys;

    public function __construct($pdo, $validApiKeys = [])
    {
        $this->pdo = $pdo;
        $this->validApiKeys = $validApiKeys;
    }

    /**
     * Extract username from Authorization header (Bearer) or cookie, if present
     * @return string
     */
    public function getRequestUser(): string
    {
        if (isset($_SERVER['PHP_AUTH_USER'])) {
            return $_SERVER['PHP_AUTH_USER'];
        }

        $headers = getallheaders();
        if (isset($headers['Authorization'])) {
            $authHeader = $headers['Authorization'];
            if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
                return 'token:' . $matches[1];
            }
        }

        if (isset($_GET['api_key'])) {
            return 'key:' . $_GET['api_key'];
        }

        return 'anonymous';
    }

    /**
     * Request to database to authenticate user
     * @return bool
     */
    public function authenticateRequest(): bool
    {
        $headers = getallheaders();

        if (isset($headers['Authorization'])) {
            $authHeader = $headers['Authorization'];
            if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
                $token = $matches[1];

                if ($this->pdo) {
                    try {
                        // First try to verify by api_token
                        $stmt = $this->pdo->prepare("SELECT id FROM users WHERE api_token = ?");
                        $stmt->execute([$token]);
                        if ($stmt->fetch(PDO::FETCH_ASSOC)) {
                            return true;
                        }
                        // If not found by api_token, try username (for backward compatibility)
                        $stmt = $this->pdo->prepare("SELECT id FROM users WHERE username = ?");
                        $stmt->execute([$token]);
                        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
                    } catch (PDOException $e) {
                        error_log('Token auth error: ' . $e->getMessage());
                    }
                }
            }
        }

        if (isset($_SERVER['PHP_AUTH_USER']) && isset($_SERVER['PHP_AUTH_PW'])) {
            $username = $_SERVER['PHP_AUTH_USER'];
            $password = $_SERVER['PHP_AUTH_PW'];

            if ($this->pdo) {
                try {
                    $stmt = $this->pdo->prepare("SELECT id, password_hash FROM users WHERE username = ?");
                    $stmt->execute([$username]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);

                    return $user && password_verify($password, $user['password_hash']);
                } catch (PDOException $e) {
                    error_log('Basic auth error: ' . $e->getMessage());
                }
            }
        }

        if (isset($_GET['api_key'])) {
            return in_array($_GET['api_key'], $this->validApiKeys);
        }

        return false;
    }

    /**
     * Check if the current user is an admin
     * @return bool
     */
    public function isAdmin(): bool
    {
        $headers = getallheaders();
        if (isset($headers['Authorization'])) {
            $authHeader = $headers['Authorization'];
            if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
                $token = $matches[1];
                
                try {
                    // First try to verify by api_token
                    $stmt = $this->pdo->prepare("SELECT role FROM users WHERE api_token = ?");
                    $stmt->execute([$token]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    // If not found by api_token, try username (for backward compatibility)
                    if (!$user) {
                        $stmt = $this->pdo->prepare("SELECT role FROM users WHERE username = ?");
                        $stmt->execute([$token]);
                        $user = $stmt->fetch(PDO::FETCH_ASSOC);
                    }
                    
                    return $user && $user['role'] === 'admin';
                } catch (PDOException $e) {
                    return false;
                }
            }
        }
        return false;
    }

    /**
     * Get user ID from token
     * @return int|null
     */
    public function getUserIdFromToken(): ?int
    {
        $headers = getallheaders();
        $token = null;
        if (isset($headers['Authorization'])) {
            $authHeader = $headers['Authorization'];
            if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
                $token = $matches[1];
            }
        }

        if (!$token) {
            return null;
        }

        try {
            $stmt = $this->pdo->prepare("SELECT id FROM users WHERE api_token = ? OR username = ?");
            $stmt->execute([$token, $token]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            return $user ? (int)$user['id'] : null;
        } catch (PDOException $e) {
            return null;
        }
    }
}


