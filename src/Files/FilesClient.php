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

    public function access(Caller $caller, string $fileId): FileAccess
    {
        try {
            $status = $this->request('HEAD', '/ids/' . rawurlencode($fileId), $caller->name)->getStatusCode();
        } catch (ExceptionInterface) {
            return FileAccess::Unavailable;
        }

        return match ($status) {
            200 => FileAccess::Readable,
            404 => FileAccess::NotFound,
            403 => FileAccess::Forbidden,
            default => FileAccess::Unavailable,
        };
    }

    /** The file's name, from the files service's GraphQL; null when it cannot be read. */
    public function name(string $fileId): ?string
    {
        try {
            $answer = $this->request('POST', '/graphql/admin', self::SELF, [
                'json' => ['query' => 'query($id: ID!) { file(id: $id) { name } }', 'variables' => ['id' => $fileId]],
            ])->toArray(false);
        } catch (ExceptionInterface) {
            return null;
        }
        $name = $answer['data']['file']['name'] ?? null;

        return is_string($name) && $name !== '' ? $name : null;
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
