<?php

namespace App\Services\Pnr;

use RuntimeException;

/** An alert channel (email list / WhatsApp group) hasn't been set up yet. */
class NotConfiguredException extends RuntimeException
{
}
