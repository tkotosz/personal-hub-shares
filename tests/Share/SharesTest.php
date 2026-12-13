<?php

declare(strict_types=1);

namespace App\Tests\Share;

use App\Access\Caller;
use App\Share\ShareSchemas;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The admin schema against the real database and the stand-in files service. Each test runs in
 * a transaction that is rolled back.
 */
final class SharesTest extends KernelTestCase
{
    private const VIDEO = '0193c1a0-0000-7000-8000-000000000001';
    private const NOTE = '0193c1a0-0000-7000-8000-000000000002';

    private Connection $db;
    private ShareSchemas $schemas;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->schemas = self::getContainer()->get(ShareSchemas::class);
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    private function as(?Caller $caller, string $query, array $variables = []): array
    {
        return $this->schemas->admin($caller)->execute($query, $variables);
    }

    /** @return array<string, mixed> the createShare payload */
    private function create(Caller $caller, string $fileId, ?int $days = 30): array
    {
        $result = $this->as($caller, 'mutation($f: ID!, $d: Int) { createShare(input: { fileId: $f, expiresInDays: $d }) {
            share { id url file { id } fileName createdBy expiresAt active views } userErrors { code path } } }', ['f' => $fileId, 'd' => $days]);

        return $result['data']['createShare'];
    }

    /** @return list<string> event types in the outbox for one link, oldest first */
    private function events(string $id): array
    {
        return $this->db->fetchFirstColumn("SELECT body::jsonb->>'type' FROM messenger_messages WHERE queue_name = 'outbox' AND body::jsonb->>'subject' = ? ORDER BY id", [$id]);
    }

    public function testTheNameComesFromTheFilePathHeaderAndMayBeAnyName(): void
    {
        $payload = $this->create(Caller::service('wornways'), '0193c1a0-0000-7000-8000-000000000004');

        self::assertSame([], $payload['userErrors']);
        self::assertSame('Ősz túra, 2026.mp4', $payload['share']['fileName']);
    }

    public function testTheOwnerSharesAnyFile(): void
    {
        $payload = $this->create(Caller::owner(), self::NOTE);

        self::assertSame([], $payload['userErrors']);
        $share = $payload['share'];
        self::assertMatchesRegularExpression('~^https://share\.test/[A-Za-z0-9_-]{22}$~', $share['url']);
        self::assertSame(['id' => self::NOTE], $share['file']);
        self::assertSame('private.txt', $share['fileName']);
        self::assertSame('owner', $share['createdBy']);
        self::assertTrue($share['active']);
        self::assertSame(0, $share['views']);
        $days = (new \DateTimeImmutable($share['expiresAt']))->diff(new \DateTimeImmutable())->days;
        self::assertContains($days, [29, 30]);
        self::assertSame(['shares.share.created'], $this->events($share['id']));
    }

    public function testAServiceSharesOnlyWhatItMayRead(): void
    {
        $wornways = Caller::service('wornways');

        self::assertSame('wornways', $this->create($wornways, self::VIDEO)['share']['createdBy']);
        self::assertSame([['code' => 'FORBIDDEN', 'path' => ['input', 'fileId']]], $this->create($wornways, self::NOTE)['userErrors']);
        self::assertSame('NOT_FOUND', $this->create($wornways, '0193c1a0-0000-7000-8000-00000000ffff')['userErrors'][0]['code']);
    }

    public function testExpiry(): void
    {
        self::assertNull($this->create(Caller::owner(), self::NOTE, null)['share']['expiresAt'], 'null: never');
        self::assertSame('OUT_OF_RANGE', $this->create(Caller::owner(), self::NOTE, 0)['userErrors'][0]['code']);
        self::assertSame('OUT_OF_RANGE', $this->create(Caller::owner(), self::NOTE, 3651)['userErrors'][0]['code']);
    }

    public function testAServiceSeesAndRevokesOnlyItsOwnLinks(): void
    {
        $owners = $this->create(Caller::owner(), self::VIDEO)['share']['id'];
        $its = $this->create(Caller::service('wornways'), self::VIDEO)['share']['id'];
        $wornways = Caller::service('wornways');

        $listed = $this->as($wornways, '{ shares { nodes { id } totalCount } }')['data']['shares'];
        self::assertSame([['id' => $its]], $listed['nodes']);
        self::assertSame(1, $listed['totalCount']);
        self::assertNull($this->as($wornways, 'query($id: ID!) { share(id: $id) { id } }', ['id' => $owners])['data']['share']);
        $refused = $this->as($wornways, 'mutation($id: ID!) { revokeShare(id: $id) { userErrors { code } } }', ['id' => $owners]);
        self::assertSame('NOT_FOUND', $refused['data']['revokeShare']['userErrors'][0]['code']);

        $all = $this->as(Caller::owner(), 'query($f: ID) { shares(fileId: $f) { totalCount } }', ['f' => self::VIDEO]);
        self::assertSame(2, $all['data']['shares']['totalCount']);
    }

    public function testRevoking(): void
    {
        $id = $this->create(Caller::owner(), self::VIDEO)['share']['id'];
        $revoke = 'mutation($id: ID!) { revokeShare(id: $id) { share { active revokedAt } userErrors { code } } }';

        $payload = $this->as(Caller::owner(), $revoke, ['id' => $id])['data']['revokeShare'];
        self::assertFalse($payload['share']['active']);
        self::assertNotNull($payload['share']['revokedAt']);
        $again = $this->as(Caller::owner(), $revoke, ['id' => $id])['data']['revokeShare'];
        self::assertSame([], $again['userErrors'], 'revoking twice is fine');
        self::assertSame(['shares.share.created', 'shares.share.revoked'], $this->events($id));
        self::assertSame(0, $this->as(Caller::owner(), '{ shares(activeOnly: true) { totalCount } }')['data']['shares']['totalCount']);
    }

    public function testWithoutAnIdentityOnlyTheSchemaAnswers(): void
    {
        $refused = $this->as(null, '{ shares { totalCount } }');
        self::assertStringContainsString('Unauthenticated', $refused['errors'][0]['message']);
        $sdl = $this->as(null, '{ _service { sdl } }');
        self::assertStringContainsString('type Share', $sdl['data']['_service']['sdl']);
    }

    public function testShareIsAnEntity(): void
    {
        $id = $this->create(Caller::owner(), self::VIDEO)['share']['id'];
        $result = $this->as(Caller::owner(), 'query($r: [_Any!]!) { _entities(representations: $r) { ... on Share { fileName } } }', [
            'r' => [['__typename' => 'Share', 'id' => $id]],
        ]);
        self::assertSame([['fileName' => 'ride.mp4']], $result['data']['_entities']);
    }
}
