<?php

namespace App\Services\FlightSearch;

use RuntimeException;
use Throwable;

/** SerpApi could not answer a request (the price of the multi-city estimate has no requests of its own). */
class FlightSourceException extends RuntimeException
{
    /** @var string serpapi */
    public $source;

    /** @var string|null short error kind, e.g. quota, hourly, key, http, connection */
    public $kind;

    public function __construct(string $source, string $message, ?string $kind = null, ?Throwable $previous = null)
    {
        $this->source = $source;
        $this->kind = $kind;
        parent::__construct($message, 0, $previous);
    }
}
