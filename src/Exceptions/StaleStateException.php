<?php

namespace Webrek\StateMachine\Exceptions;

class StaleStateException extends TransitionNotAllowedException
{
    public static function changed(string $expected, string $actual): self
    {
        return new self("The persisted state changed from [{$expected}] to [{$actual}]. Reload the model before applying a transition.");
    }
}
