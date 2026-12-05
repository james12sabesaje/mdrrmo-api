<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

echo json_encode([
    'success' => true,
    'service' => 'MDRRMO Emergency Reporting API',
    'status' => 'running',
    'endpoints' => [
        'health' => '/health.php',
        'create_incident' => '/api/incidents/create.php',
        'list_incidents' => '/api/incidents/list.php'
    ]
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
