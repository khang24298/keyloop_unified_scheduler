<?php

namespace App\Exceptions;

use Exception;

class SlotUnavailableException extends Exception
{
    public function __construct(string $message = 'The requested time slot is no longer available.')
    {
        parent::__construct($message);
    }
}
