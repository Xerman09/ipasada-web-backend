<?php

namespace App\Support\Payments;

use RuntimeException;

/** The gateway refused a request or could not be reached. */
final class GatewayError extends RuntimeException {}
