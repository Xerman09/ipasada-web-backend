<?php

namespace App\Exceptions;

use RuntimeException;

/** The eKYC vendor failed; nothing was recorded and the user can try again. */
class KycProviderException extends RuntimeException {}
