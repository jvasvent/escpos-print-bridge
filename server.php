<?php
declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Mike42\Escpos\PrintConnectors\WindowsPrintConnector;
use Mike42\Escpos\Printer;
use Workerman\Worker;

$logDir = __DIR__ . '/logs';
if (!is_dir($logDir)) {
    mkdir($logDir, 0777, true);
}

$writeLog = function (string $level, string $message, array $context = []) use ($logDir): void {
    $date = date('Y-m-d');
    $time = date('Y-m-d H:i:s.v');
    $file = $logDir . '/bridge-' . $date . '.log';
    $ctx  = empty($context) ? '' : ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $line = "[{$time}] [{$level}] {$message}{$ctx}" . PHP_EOL;

    file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
};

set_error_handler(function (int $severity, string $errstr, string $errfile, int $errline) use ($writeLog): bool {
    $writeLog('PHP_ERROR', $errstr, [
        'severity' => $severity,
        'file'     => $errfile,
        'line'     => $errline,
    ]);
    return false;
});

set_exception_handler(function (Throwable $e) use ($writeLog): void {
    $writeLog('UNCAUGHT_EXCEPTION', $e->getMessage(), [
        'type'  => get_class($e),
        'file'  => $e->getFile(),
        'line'  => $e->getLine(),
        'trace' => $e->getTraceAsString(),
    ]);
});

register_shutdown_function(function () use ($writeLog): void {
    $error = error_get_last();
    if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        $writeLog('FATAL_SHUTDOWN', $error['message'], [
            'type' => $error['type'],
            'file' => $error['file'],
            'line' => $error['line'],
        ]);
    }
});

$certFile = __DIR__ . '/ssl/cert.pem';
$keyFile  = __DIR__ . '/ssl/key.pem';

if (!is_file($certFile) || !is_file($keyFile)) {
    $writeLog('FATAL_CONFIG', 'Faltan certificados SSL para WSS', [
        'cert' => $certFile,
        'key'  => $keyFile,
    ]);
    fwrite(STDERR, "ERROR: No se encontraron ssl/cert.pem o ssl/key.pem\n");
    exit(1);
}

$context = [
    'ssl' => [
        'local_cert'  => $certFile,
        'local_pk'    => $keyFile,
        'verify_peer' => false,
    ],
];

$wsWorker = new Worker('websocket://127.0.0.1:6441', $context);
$wsWorker->transport = 'ssl';
$wsWorker->count = 1;

$wsWorker->onWorkerStart = function () use ($writeLog, $certFile): void {
    $writeLog('INFO', 'Servidor WSS iniciado en wss://127.0.0.1:6441', [
        'pid'        => getmypid(),
        'transport'  => 'ssl',
        'cert'       => $certFile,
        'php_binary' => PHP_BINARY,
        'php_ini'    => php_ini_loaded_file(),
    ]);
};

$wsWorker->onConnect = function ($connection) use ($writeLog): void {
    $writeLog('CONNECT', 'Cliente WSS conectado', [
        'id'     => $connection->id,
        'remote' => $connection->getRemoteIp() . ':' . $connection->getRemotePort(),
    ]);
};

$wsWorker->onMessage = function ($connection, $data) use ($writeLog): void {
    $raw = (string) $data;
    $writeLog('MESSAGE_IN', 'Mensaje recibido', [
        'id'      => $connection->id,
        'payload' => $raw,
    ]);

    $payload = json_decode($raw, true);

    if (!is_array($payload)) {
        $resp = ['ok' => false, 'error' => 'JSON invalido'];
        $writeLog('WARN', 'JSON invalido recibido', ['id' => $connection->id]);
        $connection->send(json_encode($resp, JSON_UNESCAPED_UNICODE));
        return;
    }

    $printerName = (string) ($payload['printer'] ?? 'POS-80');
    $title       = (string) ($payload['title'] ?? 'TICKET');
    $items       = is_array($payload['items'] ?? null) ? $payload['items'] : [];

    try {
        $connector = new WindowsPrintConnector($printerName);
        $printer   = new Printer($connector);

        $printer->initialize();
        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->setEmphasis(true);
        $printer->text($title . "\n");
        $printer->setEmphasis(false);
        $printer->feed(1);

        $printer->setJustification(Printer::JUSTIFY_LEFT);
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name  = mb_substr((string) ($item['name'] ?? 'Item'), 0, 20);
            $qty   = (int) ($item['qty'] ?? 1);
            $price = (string) ($item['price'] ?? '0.00');
            $printer->text(sprintf("%dx %-20s %8s\n", $qty, $name, $price));
        }

        $printer->feed(3);
        $printer->cut();
        $printer->close();

        $resp = ['ok' => true, 'message' => 'Impreso correctamente por WSS'];
        $writeLog('PRINT_OK', 'Ticket impreso', [
            'id'      => $connection->id,
            'printer' => $printerName,
            'items'   => count($items),
        ]);
        $connection->send(json_encode($resp, JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {
        $resp = ['ok' => false, 'error' => $e->getMessage()];
        $writeLog('PRINT_ERROR', $e->getMessage(), [
            'id'      => $connection->id,
            'printer' => $printerName,
            'file'    => $e->getFile(),
            'line'    => $e->getLine(),
        ]);
        $connection->send(json_encode($resp, JSON_UNESCAPED_UNICODE));
    }
};

$wsWorker->onClose = function ($connection) use ($writeLog): void {
    $writeLog('CLOSE', 'Conexion WSS cerrada', ['id' => $connection->id]);
};

Worker::runAll();