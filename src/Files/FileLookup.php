<?php

declare(strict_types=1);

namespace App\Files;

/** What the files service answers about a caller and one file: the access, and the file's name and media type when readable. */
final class FileLookup
{
    public function __construct(
        public readonly FileAccess $access,
        public readonly ?string $name,
        public readonly ?string $mediaType = null,
    ) {
    }

    /** Only HTML can be shown as a page: not XHTML, SVG or XML, which run scripts too. */
    public function isHtml(): bool
    {
        return $this->mediaType !== null && self::isHtmlType($this->mediaType);
    }

    public static function isHtmlType(string $contentType): bool
    {
        return strtolower(trim(explode(';', $contentType, 2)[0])) === 'text/html';
    }
}
