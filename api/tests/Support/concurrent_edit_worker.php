<?php

declare(strict_types=1);

/**
 * Independent edit worker for B03. Two processes PATCH the same stop against
 * the same expected revision.
 */
$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

$item = $argv[1] ?? '';
$guest = $argv[2] ?? '';
$starts = $argv[3] ?? '';
$revision = $argv[4] ?? '';

$request = Illuminate\Http\Request::create(
    '/api/itinerary-items/'.$item,
    'PATCH',
    [],
    [],
    [],
    [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_GUEST_TOKEN' => $guest,
        'CONTENT_TYPE' => 'application/json',
    ],
    json_encode([
        'starts_at' => $starts,
        'expected_revision' => (int) $revision,
    ], JSON_THROW_ON_ERROR),
);

$response = $kernel->handle($request);
fwrite(STDOUT, $response->getStatusCode()."\n");
$kernel->terminate($request, $response);
