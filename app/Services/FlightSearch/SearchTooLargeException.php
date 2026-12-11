<?php

namespace App\Services\FlightSearch;

use RuntimeException;

/** The search has more date pairs / combinations (× airport combinations) than the cap allows. */
class SearchTooLargeException extends RuntimeException
{
    public $count;
    public $cap;

    public function __construct(int $count, int $cap)
    {
        $this->count = $count;
        $this->cap = $cap;
        parent::__construct("This search has {$count} combinations; the limit is {$cap}. Remove some dates or narrow the limits.");
    }
}
