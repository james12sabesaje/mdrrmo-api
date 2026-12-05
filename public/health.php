<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    require_once __DIR__ . '/../src/db_connection.php';
    $pdo = getDatabaseConnection();
    $pdo->query('SELECT 1');

    http_response_code(200);
    echo json_encode([
        'success' => true,
        'status' => 'healthy',
        'database' => 'connected'
    ]);
} catch (Throwable $error) {
    error_log('MDRRMO health check failed: ' . $error->getMessage());
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'status' => 'unhealthy',
        'database' => 'unavailable',
        'message' => 'Configure DATABASE_URL and verify PostgreSQL connectivity.'
    ]);
}
