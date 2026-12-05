<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

http_response_code(200);
echo json_encode([
    'success' => true,
    'service' => 'MDRRMO Emergency Reporting API',
    'status' => 'online',
    'health' => '/health.php',
    'endpoints' => [
        'create_incident' => [
            'method' => 'POST',
            'path' => '/api/incidents/create.php'
        ],
        'list_incidents' => [
            'method' => 'GET',
            'path' => '/api/incidents/list.php'
        ]
    ]
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
