<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

try {
    require_once __DIR__ . '/../src/db_connection.php';
    $pdo = getDatabaseConnection();
    $database = $pdo->query('SELECT 1')->fetchColumn();
    $postgis = $pdo->query('SELECT PostGIS_Version()')->fetchColumn();

    http_response_code(200);
    echo json_encode([
        'success' => true,
        'status' => 'healthy',
        'service' => 'MDRRMO Emergency Reporting API',
        'database' => $database == 1 ? 'connected' : 'unavailable',
        'postgis' => $postgis ?: 'unavailable',
        'checked_at' => gmdate('c')
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    error_log('MDRRMO health check failed: ' . get_class($error) . ': ' . $error->getMessage());
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'status' => 'unhealthy',
        'service' => 'MDRRMO Emergency Reporting API',
        'message' => 'Database or PostGIS is unavailable.',
        'checked_at' => gmdate('c')
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
