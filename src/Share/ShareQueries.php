<?php

declare(strict_types=1);

namespace App\Share;

use App\Access\Caller;
use Doctrine\DBAL\Connection;
use PersonalHub\Sdk\GraphQL\Connection as Page;

/** Read side, and the public lookup of a link by its token. */
final class ShareQueries
{
    private const ACTIVE = 'revoked_at IS NULL AND (expires_at IS NULL OR expires_at > now())';

    public function __construct(private readonly Connection $db, private readonly string $shareBaseUrl)
    {
    }

    /** @return array<string, mixed> newest first; a service sees only the links it made */
    public function list(Caller $caller, ?int $first, ?string $after, ?string $fileId, bool $activeOnly): array
    {
        $first = Page::first($first);
        $afterId = Page::decodeCursor($after);
        $where = ['TRUE'];
        $params = [];
        if (!$caller->isOwner()) {
            $where[] = 'created_by = :caller';
            $params['caller'] = $caller->name;
        }
        if ($fileId !== null) {
            $where[] = 'file_id = :file';
            $params['file'] = $fileId;
        }
        if ($activeOnly) {
            $where[] = self::ACTIVE;
        }
        $total = (int) $this->db->fetchOne('SELECT count(*) FROM shares WHERE ' . implode(' AND ', $where), $params);
        if ($afterId !== null) {
            $where[] = 'id < :after';
            $params['after'] = $afterId;
        }
        $rows = $this->db->fetchAllAssociative(
            'SELECT *, ' . self::ACTIVE . ' AS active FROM shares WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT :limit',
            $params + ['limit' => $first + 1],
        );

        return Page::build(array_map($this->share(...), $rows), $first, $total);
    }

    /** @return ?array<string, mixed> */
    public function find(string $id): ?array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id) !== 1) {
            return null;
        }
        $row = $this->db->fetchAssociative('SELECT *, ' . self::ACTIVE . ' AS active FROM shares WHERE id = ?', [$id]);

        return $row === false ? null : $this->share($row);
    }

    /** @return ?array{id: string, fileId: string, fileName: string, asPage: bool} the link when it works (not revoked, not expired) */
    public function findActiveByToken(string $token): ?array
    {
        $row = $this->db->fetchAssociative('SELECT id, file_id, file_name, as_page FROM shares WHERE token = ? AND ' . self::ACTIVE, [$token]);

        return $row === false ? null : [
            'id' => (string) $row['id'],
            'fileId' => (string) $row['file_id'],
            'fileName' => (string) $row['file_name'],
            'asPage' => (bool) $row['as_page'],
        ];
    }

    public function recordView(string $id): void
    {
        $this->db->executeStatement('UPDATE shares SET views = views + 1, last_viewed_at = now() WHERE id = ?', [$id]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function share(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'url' => rtrim($this->shareBaseUrl, '/') . '/' . $row['token'],
            'file' => ['id' => (string) $row['file_id']],
            'fileName' => (string) $row['file_name'],
            'asPage' => (bool) $row['as_page'],
            'createdBy' => (string) $row['created_by'],
            'createdAt' => self::time($row['created_at']),
            'expiresAt' => self::time($row['expires_at']),
            'revokedAt' => self::time($row['revoked_at']),
            'views' => (int) $row['views'],
            'lastViewedAt' => self::time($row['last_viewed_at']),
            'active' => (bool) $row['active'],
        ];
    }

    private static function time(mixed $value): ?string
    {
        return $value === null ? null : (new \DateTimeImmutable((string) $value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
