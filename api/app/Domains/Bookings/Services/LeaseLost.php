<?php

declare(strict_types=1);

namespace App\Domains\Bookings\Services;

use RuntimeException;

final class LeaseLost extends RuntimeException {}
