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
    private const SVG = '0193c1a0-0000-7000-8000-000000000003';
    private const PLAN = '0193c1a0-0000-7000-8000-000000000005';
    private const PLAN_2 = '0193c1a0-0000-7000-8000-000000000006';
    private const XHTML = '0193c1a0-0000-7000-8000-000000000008';
    private const REPORT = '0193c1a0-0000-7000-8000-000000000009';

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

    /** @return array<string, mixed> the createShare payload */
    private function createPage(Caller $caller, string $fileId): array
    {
        return $this->as($caller, 'mutation($f: ID!) { createShare(input: { fileId: $f, asPage: true }) {
            share { id url asPage fileName file { id } expiresAt } userErrors { code path } } }', ['f' => $fileId])['data']['createShare'];
    }

    /** @return array<string, mixed> the updateShare payload */
    private function move(Caller $caller, string $id, string $fileId): array
    {
        return $this->as($caller, 'mutation($id: ID!, $f: ID!) { updateShare(id: $id, fileId: $f) {
            share { id url asPage fileName file { id } expiresAt } userErrors { code path } } }', ['id' => $id, 'f' => $fileId])['data']['updateShare'];
    }

    public function testALinkIsNoPageUnlessAskedFor(): void
    {
        $id = $this->create(Caller::owner(), self::PLAN)['share']['id'];
        self::assertFalse($this->as(Caller::owner(), 'query($id: ID!) { share(id: $id) { asPage } }', ['id' => $id])['data']['share']['asPage']);
    }

    public function testTheOwnerMakesAnHtmlFileAPage(): void
    {
        $payload = $this->createPage(Caller::owner(), self::PLAN);
        self::assertSame([], $payload['userErrors']);
        self::assertTrue($payload['share']['asPage']);
    }

    public function testOnlyHtmlCanBeAPage(): void
    {
        foreach ([self::NOTE, self::SVG, self::XHTML, self::VIDEO] as $file) {
            self::assertSame([['code' => 'NOT_HTML', 'path' => ['input', 'fileId']]], $this->createPage(Caller::owner(), $file)['userErrors']);
        }
    }

    public function testAServiceCannotMakeAPageEvenOfItsOwnFile(): void
    {
        $wornways = Caller::service('wornways');
        self::assertSame([], $this->create($wornways, self::REPORT)['userErrors'], 'a download of it is fine');
        self::assertSame([['code' => 'FORBIDDEN', 'path' => ['input', 'asPage']]], $this->createPage($wornways, self::REPORT)['userErrors']);
    }

    public function testAPageMovesToANewVersionWithTheSameAddressAndEnd(): void
    {
        $page = $this->createPage(Caller::owner(), self::PLAN)['share'];

        $moved = $this->move(Caller::owner(), $page['id'], self::PLAN_2);
        self::assertSame([], $moved['userErrors']);
        self::assertSame(self::PLAN_2, $moved['share']['file']['id']);
        self::assertSame('plan-2.html', $moved['share']['fileName']);
        self::assertTrue($moved['share']['asPage']);
        self::assertSame([$page['url'], $page['expiresAt']], [$moved['share']['url'], $moved['share']['expiresAt']]);

        self::assertSame([], $this->move(Caller::owner(), $page['id'], self::PLAN_2)['userErrors'], 'the same file again is fine');
        self::assertSame(['shares.share.created', 'shares.share.updated'], $this->events($page['id']));
    }

    public function testAPageMovesOnlyToHtml(): void
    {
        $id = $this->createPage(Caller::owner(), self::PLAN)['share']['id'];
        self::assertSame([['code' => 'NOT_HTML', 'path' => ['fileId']]], $this->move(Caller::owner(), $id, self::SVG)['userErrors']);
        self::assertSame([['code' => 'NOT_FOUND', 'path' => ['fileId']]], $this->move(Caller::owner(), $id, '0193c1a0-0000-7000-8000-00000000ffff')['userErrors']);
        self::assertSame(['shares.share.created'], $this->events($id));
    }

    public function testADownloadLinkStaysADownloadWhenItMovesToHtml(): void
    {
        $id = $this->create(Caller::owner(), self::NOTE)['share']['id'];
        $moved = $this->move(Caller::owner(), $id, self::PLAN);
        self::assertSame([], $moved['userErrors']);
        self::assertFalse($moved['share']['asPage']);
    }

    public function testALinkThatEndedDoesNotMove(): void
    {
        $revoked = $this->createPage(Caller::owner(), self::PLAN)['share']['id'];
        $this->as(Caller::owner(), 'mutation($id: ID!) { revokeShare(id: $id) { share { id } } }', ['id' => $revoked]);
        $expired = $this->createPage(Caller::owner(), self::PLAN)['share']['id'];
        $this->db->executeStatement("UPDATE shares SET expires_at = now() - interval '1 second' WHERE id = ?", [$expired]);
        foreach ([$revoked, $expired] as $id) {
            self::assertSame([['code' => 'NOT_ACTIVE', 'path' => ['id']]], $this->move(Caller::owner(), $id, self::PLAN_2)['userErrors']);
        }
    }

    public function testAServiceMovesOnlyItsOwnLinksAndNoPage(): void
    {
        $wornways = Caller::service('wornways');
        $owners = $this->createPage(Caller::owner(), self::PLAN)['share']['id'];
        self::assertSame('NOT_FOUND', $this->move($wornways, $owners, self::REPORT)['userErrors'][0]['code']);

        $its = $this->create($wornways, self::VIDEO)['share']['id'];
        self::assertSame('FORBIDDEN', $this->move($wornways, $its, self::PLAN)['userErrors'][0]['code'], 'a file it may not read');
        self::assertSame([], $this->move($wornways, $its, self::REPORT)['userErrors']);

        $this->db->executeStatement('UPDATE shares SET as_page = true WHERE id = ?', [$its]);
        self::assertSame([['code' => 'FORBIDDEN', 'path' => ['id']]], $this->move($wornways, $its, self::REPORT)['userErrors']);
    }

    /** The automations' steps run these tools as the owner: none of them may make or change a page. */
    public function testTheServicesOwnToolsKnowNoPages(): void
    {
        $tools = (string) file_get_contents(dirname(__DIR__, 2) . '/mcp-tools/admin.graphql');
        self::assertStringNotContainsString('asPage:', $tools);
        self::assertStringNotContainsString('updateShare', $tools);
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
