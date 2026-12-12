<?php

declare(strict_types=1);

namespace App\Files;

/** What the files service answers about a caller and one file. */
enum FileAccess
{
    case Readable;
    case NotFound;
    case Forbidden;
    /** The files service did not answer as expected (down, or an error). */
    case Unavailable;
}
