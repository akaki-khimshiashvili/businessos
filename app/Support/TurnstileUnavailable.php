<?php

namespace App\Support;

use RuntimeException;

/**
 * Cloudflare could not check a Turnstile token (network failure or a server error): the visitor is asked to retry.
 */
class TurnstileUnavailable extends RuntimeException {}
