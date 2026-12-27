<?php

declare(strict_types=1);

namespace App\Share;

use App\Access\Caller;
use App\Files\FileAccess;
use App\Files\FileLookup;
use App\Files\FilesClient;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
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

    /**
     * `$asPage`: the link opens the file as a page instead of downloading it. A page may run its own scripts, so only
     * the owner decides that, link by link, and only for HTML.
     *
     * @return array{share: ?array<string, mixed>, userErrors: list<array<string, mixed>>}
     */
    public function create(Caller $caller, string $fileId, ?int $expiresInDays, bool $asPage = false): array
    {
        if ($asPage && !$caller->isOwner()) {
            return self::failed(['input', 'asPage'], 'FORBIDDEN', 'Only the owner can make a link that opens as a page.');
        }
        if ($expiresInDays !== null && ($expiresInDays < 1 || $expiresInDays > self::MAX_DAYS)) {
            return self::failed(['input', 'expiresInDays'], 'OUT_OF_RANGE', sprintf('Between 1 and %d days, or null for never.', self::MAX_DAYS));
        }
        $file = $this->files->lookup($caller, $fileId);
        $error = self::cannotShare($file, $asPage);
        if ($error !== null) {
            return self::failed(['input', 'fileId'], $error[0], $error[1]);
        }
        $id = Uuid::v7()->toRfc4122();
        $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $name = $file->name ?? $fileId;

        $this->db->transactional(function (Connection $db) use ($id, $token, $fileId, $name, $caller, $expiresInDays, $asPage): void {
            $db->executeStatement(
                'INSERT INTO shares (id, token, file_id, file_name, as_page, created_by, created_at, expires_at)'
                . ' VALUES (:id, :token, :file, :name, :page, :caller, now(), now() + make_interval(days => :days))',
                ['id' => $id, 'token' => $token, 'file' => $fileId, 'name' => $name, 'page' => $asPage, 'caller' => $caller->name, 'days' => $expiresInDays],
                ['page' => ParameterType::BOOLEAN],
            );
            $this->events->record('shares.share.created', $id, ['id' => $id, 'fileId' => $fileId]);
        });

        return self::succeeded($this->queries->find($id));
    }

    /**
     * The link goes to another file from now on: a new version behind the same address, with the same end. A page
     * stays a page, so its new file has to be HTML too; every other link stays a download.
     *
     * @return array{share: ?array<string, mixed>, userErrors: list<array<string, mixed>>}
     */
    public function moveTo(Caller $caller, string $id, string $fileId): array
    {
        $share = $this->queries->find($id);
        if ($share === null || !self::mayManage($caller, $share)) {
            return self::failed(['id'], 'NOT_FOUND', 'No link with this id.');
        }
        if ($share['asPage'] && !$caller->isOwner()) {
            return self::failed(['id'], 'FORBIDDEN', 'Only the owner can change a link that opens as a page.');
        }
        if (!$share['active']) {
            return self::failed(['id'], 'NOT_ACTIVE', 'This link has expired or was revoked; make a new one.');
        }
        $file = $this->files->lookup($caller, $fileId);
        $error = self::cannotShare($file, $share['asPage']);
        if ($error !== null) {
            return self::failed(['fileId'], $error[0], $error[1]);
        }
        if ($share['file']['id'] === $fileId) {
            return self::succeeded($share);
        }
        $this->db->transactional(function (Connection $db) use ($id, $fileId, $file): void {
            $db->executeStatement('UPDATE shares SET file_id = ?, file_name = ? WHERE id = ?', [$fileId, $file->name ?? $fileId, $id]);
            $this->events->record('shares.share.updated', $id, ['id' => $id, 'fileId' => $fileId]);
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

    /** @return ?array{string, string} the code and message of why this file can't be behind the link */
    private static function cannotShare(FileLookup $file, bool $asPage): ?array
    {
        return match ($file->access) {
            FileAccess::Readable => $asPage && !$file->isHtml()
                ? ['NOT_HTML', 'Only an HTML file (text/html) can be shown as a page.']
                : null,
            FileAccess::NotFound => ['NOT_FOUND', 'No file with this id.'],
            FileAccess::Forbidden => ['FORBIDDEN', 'The caller may not read this file, so it may not share it.'],
            FileAccess::Unavailable => ['FILES_UNAVAILABLE', 'The files service did not answer; try again.'],
        };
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
