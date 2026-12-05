<?php

declare(strict_types=1);

// The shared database handler validates the request, queries PostgreSQL,
// and emits the JSON response. Keep this public route as a thin wrapper.
require_once __DIR__ . '/../../../src/database.php';
