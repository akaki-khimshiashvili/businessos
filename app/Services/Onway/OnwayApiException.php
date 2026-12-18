<?php

namespace App\Services\Onway;

use App\Services\Delivery\DeliveryException;

/**
 * Onway.ge refused a call, answered with something we cannot read, or could not be reached.
 * The message is safe to show to the owner: it never contains the login.
 */
class OnwayApiException extends DeliveryException {}
