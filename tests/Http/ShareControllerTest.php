<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Access\Caller;
use App\Share\Shares;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The public route, through the kernel, with the stand-in files service behind it. */
final class ShareControllerTest extends WebTestCase
{
    private const VIDEO = '0193c1a0-0000-7000-8000-000000000001';
    private const NOTE = '0193c1a0-0000-7000-8000-000000000002';
    private const SVG = '0193c1a0-0000-7000-8000-000000000003';
    private const BYTES = 'not really a video, 0123456789';

    private KernelBrowser $browser;
    private Connection $db;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        parent::tearDown();
    }

    /** @return array{id: string, token: string} */
    private function share(string $fileId): array
    {
        $share = self::getContainer()->get(Shares::class)->create(Caller::owner(), $fileId, 30)['share'];
        self::assertIsArray($share);

        return ['id' => $share['id'], 'token' => substr($share['url'], strrpos($share['url'], '/') + 1)];
    }

    private function views(string $id): int
    {
        return (int) $this->db->fetchOne('SELECT views FROM shares WHERE id = ?', [$id]);
    }

    public function testALinkServesTheFile(): void
    {
        $share = $this->share(self::VIDEO);

        $this->browser->request('GET', '/' . $share['token']);
        $response = $this->browser->getInternalResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::BYTES, $response->getContent());
        self::assertSame('video/mp4', $response->getHeader('content-type'));
        self::assertSame((string) strlen(self::BYTES), $response->getHeader('content-length'));
        self::assertSame("inline; filename*=UTF-8''ride.mp4", $response->getHeader('content-disposition'));
        self::assertSame('noindex, nofollow', $response->getHeader('x-robots-tag'));
        self::assertSame('bytes', $response->getHeader('accept-ranges'));
        self::assertSame(1, $this->views($share['id']));
    }

    public function testARangeIsPassedOnAndCountsAsAViewOnlyFromTheStart(): void
    {
        $share = $this->share(self::VIDEO);

        $this->browser->request('GET', '/' . $share['token'], server: ['HTTP_RANGE' => 'bytes=20-']);
        $response = $this->browser->getInternalResponse();
        self::assertSame(206, $response->getStatusCode());
        self::assertSame('0123456789', $response->getContent());
        self::assertSame('bytes 20-29/30', $response->getHeader('content-range'));
        self::assertSame(0, $this->views($share['id']));

        $this->browser->request('GET', '/' . $share['token'], server: ['HTTP_RANGE' => 'bytes=0-']);
        self::assertSame(1, $this->views($share['id']));
    }

    public function testActiveContentIsDownloadedNotShown(): void
    {
        $share = $this->share(self::SVG);
        $this->browser->request('GET', '/' . $share['token']);
        self::assertSame("attachment; filename*=UTF-8''map.svg", $this->browser->getInternalResponse()->getHeader('content-disposition'));
        self::assertStringContainsString('sandbox', (string) $this->browser->getInternalResponse()->getHeader('content-security-policy'));
    }

    public function testTheBrowsersPlayerPageMayLoadAVideoFromTheLink(): void
    {
        $share = $this->share(self::VIDEO);
        $this->browser->request('GET', '/' . $share['token']);
        self::assertSame(
            "default-src 'none'; media-src 'self'; sandbox allow-same-origin",
            $this->browser->getInternalResponse()->getHeader('content-security-policy'),
        );
    }

    public function testOtherFilesKeepTheStrictPolicy(): void
    {
        $share = $this->share(self::NOTE);
        $this->browser->request('GET', '/' . $share['token']);
        self::assertSame("default-src 'none'; sandbox", $this->browser->getInternalResponse()->getHeader('content-security-policy'));
    }

    public function testUnknownRevokedAndExpiredLinksAllGetTheSame404(): void
    {
        $revoked = $this->share(self::VIDEO);
        self::getContainer()->get(Shares::class)->revoke(Caller::owner(), $revoked['id']);
        $expired = $this->share(self::VIDEO);
        $this->db->executeStatement("UPDATE shares SET expires_at = now() - interval '1 second' WHERE id = ?", [$expired['id']]);

        $bodies = [];
        foreach (['AAAAAAAAAAAAAAAAAAAAAA', $revoked['token'], $expired['token']] as $token) {
            $this->browser->request('GET', '/' . $token);
            self::assertSame(404, $this->browser->getInternalResponse()->getStatusCode());
            $bodies[] = $this->browser->getInternalResponse()->getContent();
        }
        self::assertCount(1, array_unique($bodies));
    }

    public function testOnlyTokensAreRoutes(): void
    {
        $this->browser->request('GET', '/short');
        self::assertSame(404, $this->browser->getInternalResponse()->getStatusCode());
    }
}
