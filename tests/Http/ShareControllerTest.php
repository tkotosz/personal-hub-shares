<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Access\Caller;
use App\Share\Shares;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** The public route, through the kernel, with the stand-in files service behind it. */
final class ShareControllerTest extends WebTestCase
{
    private const VIDEO = '0193c1a0-0000-7000-8000-000000000001';
    private const NOTE = '0193c1a0-0000-7000-8000-000000000002';
    private const SVG = '0193c1a0-0000-7000-8000-000000000003';
    private const PLAN = '0193c1a0-0000-7000-8000-000000000005';
    private const PLAN_2 = '0193c1a0-0000-7000-8000-000000000006';
    private const XML = '0193c1a0-0000-7000-8000-000000000007';
    private const XHTML = '0193c1a0-0000-7000-8000-000000000008';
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
    private function share(string $fileId, bool $asPage = false): array
    {
        $share = self::getContainer()->get(Shares::class)->create(Caller::owner(), $fileId, 30, $asPage)['share'];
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

    #[DataProvider('activeFiles')]
    public function testActiveContentIsDownloadedNotShown(string $fileId, string $name): void
    {
        $share = $this->share($fileId);
        foreach (['GET', 'HEAD'] as $method) {
            $this->browser->request($method, '/' . $share['token']);
            $response = $this->browser->getInternalResponse();
            self::assertSame("attachment; filename*=UTF-8''" . $name, $response->getHeader('content-disposition'));
            self::assertSame("default-src 'none'; sandbox", $response->getHeader('content-security-policy'));
            self::assertSame('nosniff', $response->getHeader('x-content-type-options'));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function activeFiles(): iterable
    {
        yield 'HTML' => [self::PLAN, 'plan.html'];
        yield 'SVG' => [self::SVG, 'map.svg'];
        yield 'XML' => [self::XML, 'feed.xml'];
        yield 'XHTML' => [self::XHTML, 'page.xhtml'];
    }

    public function testAPageIsShownWithItsOwnPolicy(): void
    {
        $share = $this->share(self::PLAN, asPage: true);
        $this->browser->request('GET', '/' . $share['token']);
        $response = $this->browser->getInternalResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('First version', $response->getContent());
        self::assertSame('text/html; charset=utf-8', $response->getHeader('content-type'));
        self::assertSame("inline; filename*=UTF-8''plan.html", $response->getHeader('content-disposition'));
        self::assertSame(
            "default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; img-src data: https:; font-src data:;"
            . " frame-src https:; connect-src 'none'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'",
            $response->getHeader('content-security-policy'),
        );
        self::assertSame('noindex, nofollow', $response->getHeader('x-robots-tag'));
        self::assertSame('nosniff', $response->getHeader('x-content-type-options'));
        self::assertSame('no-referrer', $response->getHeader('referrer-policy'));
        self::assertSame(1, $this->views($share['id']));
    }

    public function testAPageAndADownloadOfTheSameFileKeepApart(): void
    {
        $this->share(self::PLAN, asPage: true);
        $download = $this->share(self::PLAN);
        $this->browser->request('GET', '/' . $download['token']);
        self::assertStringStartsWith('attachment', (string) $this->browser->getInternalResponse()->getHeader('content-disposition'));
    }

    /** The files service has the last word on the type: a page whose file is no HTML any more is no page. */
    #[DataProvider('activeFilesButHtml')]
    public function testAPageLinkNeverShowsAnotherActiveType(string $fileId): void
    {
        $share = $this->share(self::PLAN, asPage: true);
        $this->db->executeStatement('UPDATE shares SET file_id = ? WHERE id = ?', [$fileId, $share['id']]);
        $this->browser->request('GET', '/' . $share['token']);
        $response = $this->browser->getInternalResponse();
        self::assertStringStartsWith('attachment', (string) $response->getHeader('content-disposition'));
        self::assertSame("default-src 'none'; sandbox", $response->getHeader('content-security-policy'));
    }

    /** @return iterable<string, array{string}> */
    public static function activeFilesButHtml(): iterable
    {
        yield 'SVG' => [self::SVG];
        yield 'XML' => [self::XML];
        yield 'XHTML' => [self::XHTML];
    }

    public function testTheSameLinkShowsTheNewVersion(): void
    {
        $share = $this->share(self::PLAN, asPage: true);
        self::getContainer()->get(Shares::class)->moveTo(Caller::owner(), $share['id'], self::PLAN_2);

        $this->browser->request('GET', '/' . $share['token']);
        $response = $this->browser->getInternalResponse();
        self::assertStringContainsString('Second version', $response->getContent());
        self::assertSame("inline; filename*=UTF-8''plan-2.html", $response->getHeader('content-disposition'));
        self::assertStringContainsString('max-age=0', (string) $response->getHeader('cache-control'), 'a browser asks again');
    }

    public function testTheBrowsersPlayerPageMayLoadAVideoFromTheLink(): void
    {
        $share = $this->share(self::VIDEO);
        $this->browser->request('GET', '/' . $share['token']);
        self::assertSame(
            "default-src 'none'; media-src 'self'",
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
