<?php

/**
 * Risposte HTTP delle viste del flusso sicuro (D13): sempre JSON o CSV, mai pagine HTML,
 * così il widget JavaScript non deve interpretare mai un errore del kernel.
 */
class SafeImportHttp
{
    public static function json(array $data, $status = 200)
    {
        self::headers($status, 'application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        self::end();
    }

    public static function fail($code, array $params = [], $status = 400)
    {
        self::json(['ok' => false, 'code' => $code, 'message' => CsvImportMessages::text($code, $params)], $status);
    }

    /**
     * Il nodo scritto dal browser: solo un numero (vedi ImportGuard::parseNodeId), altrimenti 400.
     *
     * @param mixed $raw
     * @return int
     */
    public static function nodeId($raw)
    {
        $nodeId = ImportGuard::parseNodeId($raw);
        if ($nodeId === null) {
            self::fail('node_invalid', [], 400);
        }

        return $nodeId;
    }

    public static function csv($filename, $content)
    {
        self::headers(200, 'text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"');
        echo $content;
        self::end();
    }

    public static function requireMethod($method)
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== $method) {
            header('Allow: ' . $method);
            self::fail('unexpected', [], 405);
        }
    }

    private static function headers($status, $contentType)
    {
        http_response_code($status);
        header('Content-Type: ' . $contentType);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }

    private static function end()
    {
        eZDB::checkTransactionCounter();
        eZExecution::cleanExit();
    }
}
