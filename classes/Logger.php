<?php

class Logger
{
    private $logDir;
    private $logFile;

    public function __construct($logDir = null)
    {
        $this->logDir = $logDir ?? __DIR__ . '/../logs';
        $this->logFile = $this->logDir . '/actions.log.json';
    }

    /**
     * Extract username from Authorization header (Bearer) or cookie, if present
     * @return string
     */
    private function getRequestUser(): string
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
     * Append JSON log line to logs/actions.log.json
     * @param $action
     * @param array $data
     * @param bool $result
     * @param $error
     * @return void
     * @throws Exception
     */
    public function writeLog($action, array $data = [], bool $result = true, $error = null)
    {
        try {
            if (!is_dir($this->logDir)) {
                @mkdir($this->logDir, 0777, true);
            }
            $entry = [
                'timestamp' => date('c'),
                'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
                'user' => $this->getRequestUser(),
                'action' => $action,
                'data' => $data,
                'result' => $result,
                'error' => $error
            ];
            @file_put_contents(
                $this->logFile,
                json_encode($entry, JSON_UNESCAPED_UNICODE) . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        } catch (Throwable $t) {
            throw new Exception('Error while logging: ' . $t->getMessage());
        }
    }
}


