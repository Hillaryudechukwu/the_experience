<?php

declare(strict_types=1);

/**
 * Independent restore worker for B02. Bootstraps the app and handles one
 * restore request so two processes can race on committed fixtures.
 */
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$token = $argv[1] ?? '';
$guest = $argv[2] ?? '';

$request = Illuminate\Http\Request::create(
    '/api/itinerary-items/restore',
    'POST',
    [],
    [],
    [],
    [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_GUEST_TOKEN' => $guest,
        'CONTENT_TYPE' => 'application/json',
    ],
    json_encode(['token' => $token], JSON_THROW_ON_ERROR),
);

$response = $kernel->handle($request);
fwrite(STDOUT, $response->getStatusCode()."\n");
$kernel->terminate($request, $response);
