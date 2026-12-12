<?php

declare(strict_types=1);

namespace App\Share;

use Doctrine\DBAL\Connection;
use PersonalHub\Sdk\Purge\Purger;
use Tkotosz\CloudEventsOutbox\EventRecorder;

/** Links revoked or expired before the cutoff are removed for good (they no longer work anyway). */
final class SharePurger implements Purger
{
    public function __construct(private readonly Connection $db, private readonly EventRecorder $events)
    {
    }

    public function name(): string
    {
        return 'shares';
    }

    public function purge(\DateTimeImmutable $deletedBefore): int
    {
        return $this->db->transactional(function (Connection $db) use ($deletedBefore): int {
            $ids = $db->fetchFirstColumn(
                'DELETE FROM shares WHERE revoked_at < :cutoff OR expires_at < :cutoff RETURNING id',
                ['cutoff' => $deletedBefore->format('c')],
            );
            foreach ($ids as $id) {
                $this->events->record('shares.share.purged', (string) $id, ['id' => $id]);
            }

            return count($ids);
        });
    }
}
