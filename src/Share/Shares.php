<?php

declare(strict_types=1);

namespace App\Share;

use App\Access\Caller;
use App\Files\FileAccess;
use App\Files\FilesClient;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;
use Tkotosz\CloudEventsOutbox\EventRecorder;

/**
 * Write side. Each change and its event are stored in one transaction. Every method returns a
 * mutation payload: { share, userErrors }.
 */
final class Shares
{
    public const MAX_DAYS = 3650;

    public function __construct(
        private readonly Connection $db,
        private readonly EventRecorder $events,
        private readonly ShareQueries $queries,
        private readonly FilesClient $files,
    ) {
    }

    /** @return array{share: ?array<string, mixed>, userErrors: list<array<string, mixed>>} */
    public function create(Caller $caller, string $fileId, ?int $expiresInDays): array
    {
        if ($expiresInDays !== null && ($expiresInDays < 1 || $expiresInDays > self::MAX_DAYS)) {
            return self::failed(['input', 'expiresInDays'], 'OUT_OF_RANGE', sprintf('Between 1 and %d days, or null for never.', self::MAX_DAYS));
        }
        $file = $this->files->lookup($caller, $fileId);
        $error = match ($file->access) {
            FileAccess::Readable => null,
            FileAccess::NotFound => ['NOT_FOUND', 'No file with this id.'],
            FileAccess::Forbidden => ['FORBIDDEN', 'The caller may not read this file, so it may not share it.'],
            FileAccess::Unavailable => ['FILES_UNAVAILABLE', 'The files service did not answer; try again.'],
        };
        if ($error !== null) {
            return self::failed(['input', 'fileId'], $error[0], $error[1]);
        }
        $id = Uuid::v7()->toRfc4122();
        $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $name = $file->name ?? $fileId;

        $this->db->transactional(function (Connection $db) use ($id, $token, $fileId, $name, $caller, $expiresInDays): void {
            $db->executeStatement(
                'INSERT INTO shares (id, token, file_id, file_name, created_by, created_at, expires_at)'
                . ' VALUES (:id, :token, :file, :name, :caller, now(), now() + make_interval(days => :days))',
                ['id' => $id, 'token' => $token, 'file' => $fileId, 'name' => $name, 'caller' => $caller->name, 'days' => $expiresInDays],
            );
            $this->events->record('shares.share.created', $id, ['id' => $id, 'fileId' => $fileId]);
        });

        return self::succeeded($this->queries->find($id));
    }

    /** @return array{share: ?array<string, mixed>, userErrors: list<array<string, mixed>>} */
    public function revoke(Caller $caller, string $id): array
    {
        $share = $this->queries->find($id);
        if ($share === null || !self::mayManage($caller, $share)) {
            return self::failed(['id'], 'NOT_FOUND', 'No link with this id.');
        }
        if ($share['revokedAt'] !== null) {
            return self::succeeded($share);
        }
        $this->db->transactional(function (Connection $db) use ($id, $share): void {
            $db->executeStatement('UPDATE shares SET revoked_at = now() WHERE id = ?', [$id]);
            $this->events->record('shares.share.revoked', $id, ['id' => $id, 'fileId' => $share['file']['id']]);
        });

        return self::succeeded($this->queries->find($id));
    }

    /**
     * The owner manages every link; a service only the ones it made.
     *
     * @param array<string, mixed> $share
     */
    public static function mayManage(Caller $caller, array $share): bool
    {
        return $caller->isOwner() || $share['createdBy'] === $caller->name;
    }

    /**
     * @param ?array<string, mixed> $share
     * @return array{share: ?array<string, mixed>, userErrors: list<array<string, mixed>>}
     */
    private static function succeeded(?array $share): array
    {
        return ['share' => $share, 'userErrors' => []];
    }

    /**
     * @param list<string> $path
     * @return array{share: ?array<string, mixed>, userErrors: list<array<string, mixed>>}
     */
    private static function failed(array $path, string $code, string $message): array
    {
        return ['share' => null, 'userErrors' => [['path' => $path, 'code' => $code, 'message' => $message]]];
    }
}
