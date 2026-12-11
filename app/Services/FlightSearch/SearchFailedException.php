<?php

namespace App\Services\FlightSearch;

use RuntimeException;

/** The search could not run at all (no price source available, or nothing to search). Shown to the agent. */
class SearchFailedException extends RuntimeException
{
}
