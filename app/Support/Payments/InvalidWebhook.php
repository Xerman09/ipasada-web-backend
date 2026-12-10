<?php

namespace App\Support\Payments;

use RuntimeException;

/** A webhook whose signature is missing or wrong: nothing in it may be trusted. */
final class InvalidWebhook extends RuntimeException {}
