<?php

namespace giantbits\crelish\components\DeepClone;

/**
 * Outcome of a DeepClone run.
 */
class DeepCloneResult
{
    /** uuid of the new parent record */
    public string $newUuid = '';

    /** @var array<string,int> copied records per child ctype or junction table */
    public array $counts = [];

    /** @var list<string> shown in the flash message */
    public array $messages = [];
}
