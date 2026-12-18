<?php

namespace App\Services\Delivery;

use RuntimeException;

/**
 * A delivery service refused an order, answered with something unreadable, or could not be reached. The message is safe
 * to show to the shop owner.
 */
class DeliveryException extends RuntimeException {}
