<?php

namespace App\Support\Backup\Recovery;

/** The files swap failed; `undone` says whether every entry was proven back in place. */
final class FileSwapFailed extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $undone)
    {
        parent::__construct($message);
    }
}
