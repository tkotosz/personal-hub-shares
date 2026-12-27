<?php

declare(strict_types=1);

namespace App\Files;

use App\Access\Caller;
use App\Access\CallerTokens;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The files service's internal API (contract/files.md in personal-hub). Shares reads files as
 * itself (`personal-hub.files.read=*`); whether a caller may share a file is asked with the
 * caller's own token, so a service can share only what it may read.
 */
final class FilesClient
{
    public const SELF = 'shares';

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly CallerTokens $tokens,
        private readonly string $filesUrl,
    ) {
    }

    /**
     * One `HEAD /ids/<id>` with the caller's token: whether the caller may read the file, its
     * name (the last segment of `X-File-Path`, percent-encoded there) and its media type.
     */
    public function lookup(Caller $caller, string $fileId): FileLookup
    {
        try {
            $response = $this->request('HEAD', '/ids/' . rawurlencode($fileId), $caller->name);
            $status = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $path = $headers['x-file-path'][0] ?? null;
        } catch (ExceptionInterface) {
            return new FileLookup(FileAccess::Unavailable, null);
        }
        $access = match ($status) {
            200 => FileAccess::Readable,
            404 => FileAccess::NotFound,
            403 => FileAccess::Forbidden,
            default => FileAccess::Unavailable,
        };
        $segments = is_string($path) ? explode('/', $path) : [];
        $name = rawurldecode((string) end($segments));

        return $access === FileAccess::Readable
            ? new FileLookup($access, $name !== '' ? $name : null, $headers['content-type'][0] ?? null)
            : new FileLookup($access, null);
    }

    /**
     * The file's bytes as the files service sends them (status, headers, streamed body), as
     * shares itself. `$range` is passed on as the `Range` header.
     */
    public function open(string $fileId, ?string $range, bool $headOnly = false): ResponseInterface
    {
        return $this->request($headOnly ? 'HEAD' : 'GET', '/ids/' . rawurlencode($fileId), self::SELF, [
            'headers' => $range === null ? [] : ['Range' => $range],
            'buffer' => false,
        ]);
    }

    /** @return iterable<string> the body of a response from open(), chunk by chunk */
    public function stream(ResponseInterface $response): iterable
    {
        foreach ($this->client->stream($response) as $chunk) {
            yield $chunk->getContent();
        }
    }

    /** @param array<string, mixed> $options */
    private function request(string $method, string $path, string $caller, array $options = []): ResponseInterface
    {
        $options['auth_bearer'] = $this->tokens->tokenFor($caller);

        return $this->client->request($method, rtrim($this->filesUrl, '/') . $path, $options);
    }
}
