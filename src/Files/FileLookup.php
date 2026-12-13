<?php

declare(strict_types=1);

namespace App\Files;

/** What the files service answers about a caller and one file: the access, and the file's name when readable. */
final class FileLookup
{
    public function __construct(public readonly FileAccess $access, public readonly ?string $name)
    {
    }
}
