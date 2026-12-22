<?php

declare(strict_types=1);

namespace App\Tests\Events;

use App\Access\CallerTokens;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The booted application, its real wiring: the events of a request name the client that sent it. */
final class WhoDidItTest extends WebTestCase
{
    public function testAnEventNamesWhoDidIt(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            foreach (['admin-app', 'claude', null] as $client) {
                $server = ['CONTENT_TYPE' => 'application/json',
                    'HTTP_AUTHORIZATION' => 'Bearer ' . self::getContainer()->get(CallerTokens::class)->tokenFor('owner')];
                if ($client !== null) {
                    $server['HTTP_X_HUB_CLIENT'] = $client;
                }
                $browser->request('POST', '/graphql/admin', server: $server, content: (string) json_encode([
                    'query' => 'mutation { createShare(input: { fileId: "0193c1a0-0000-7000-8000-000000000001", expiresInDays: 30 })'
                        . ' { userErrors { code } } }',
                ]));
                self::assertResponseIsSuccessful();
            }

            self::assertSame(['owner', 'claude', null], $db->fetchFirstColumn(
                "SELECT body::jsonb->>'actor' FROM messenger_messages WHERE queue_name = 'outbox'"
                . " AND body::jsonb->>'type' = 'shares.share.created' ORDER BY id DESC LIMIT 3",
            ) |> array_reverse(...));
        } finally {
            $db->rollBack();
        }
    }
}
