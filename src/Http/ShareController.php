<?php

declare(strict_types=1);

namespace App\Http;

use App\Files\FileLookup;
use App\Files\FilesClient;
use App\Share\ShareQueries;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * The public route, share.<domain>/<token>: the one way from the internet to a private file.
 * It only reads: the file is streamed from the files service (as shares, with `Range` passed
 * on, so a video can be played from any point). An unknown, expired or revoked link gets the
 * same 404.
 */
#[AsController]
final class ShareController
{
    /** Passed on from the files service as they are. */
    private const HEADERS = ['content-type', 'content-length', 'content-range', 'accept-ranges', 'etag', 'last-modified'];

    /** Types a browser would run (scripts in HTML, SVG, XML): downloaded, unless the owner made the link a page. */
    private const ACTIVE_TYPES = '~^(text/html|application/xhtml\+xml|image/svg\+xml|text/xml|application/xml)~i';

    /** Types a browser plays in a player page of its own. */
    private const MEDIA_TYPES = '~^(video|audio)/~i';

    /** Every other answer: nothing may load, and the page is sandboxed (no scripts, forms or plugins). */
    private const POLICY = "default-src 'none'; sandbox";

    /**
     * Video and audio: the browser's player page loads the file again as media, so that load is
     * allowed, from this origin only. No `sandbox`: Safari draws its player's controls and
     * layout with scripts of its own, and in a sandboxed page the video stays a small frame
     * without controls. Nothing else may load (`default-src 'none'`), and the answer is a
     * video or audio file, which has no scripts of its own.
     */
    private const MEDIA_POLICY = "default-src 'none'; media-src 'self'";

    /**
     * An HTML file the owner chose to show as a page: its own styles and scripts, pictures, and what it embeds (maps).
     * Its scripts can't call any address, it can't send a form, and it can't be embedded itself. No `sandbox`: that
     * would hold for what is embedded too, and embedded maps stay blank in it.
     */
    private const PAGE_POLICY = "default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; img-src data: https:;"
        . " font-src data:; frame-src https:; connect-src 'none'; form-action 'none'; base-uri 'none'; frame-ancestors 'none'";

    public function __construct(
        private readonly ShareQueries $queries,
        private readonly FilesClient $files,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/{token}', requirements: ['token' => '[A-Za-z0-9_-]{22}'], methods: ['GET', 'HEAD'])]
    public function download(Request $request, string $token): Response
    {
        $share = $this->queries->findActiveByToken($token);
        if ($share === null) {
            return self::notFound();
        }
        $range = $request->headers->get('Range');
        try {
            $answer = $this->files->open($share['fileId'], $range, $request->isMethod('HEAD'));
            $status = $answer->getStatusCode();
            $headers = $answer->getHeaders(false);
        } catch (ExceptionInterface $error) {
            $this->logger->error('The files service did not answer for a share', ['share' => $share['id'], 'error' => $error->getMessage()]);

            return new Response('The file cannot be served right now.', 502, self::safety());
        }
        if (!in_array($status, [200, 206, 416], true)) {
            // The file is gone (deleted in files) or the files service refused: the link no longer works.
            $this->logger->warning('A share points to a file the files service does not serve', ['share' => $share['id'], 'status' => $status]);

            return self::notFound();
        }
        if ($request->isMethod('GET') && $status !== 416 && ($range === null || preg_match('/^bytes=0-/', $range) === 1)) {
            $this->queries->recordView($share['id']);
        }

        $out = self::safety();
        foreach (self::HEADERS as $name) {
            if (isset($headers[$name][0])) {
                $out[$name] = $headers[$name][0];
            }
        }
        $type = $out['content-type'] ?? 'application/octet-stream';
        // The type is looked at again: what is behind the link now decides, not what was there when it was made.
        $isPage = $share['asPage'] && FileLookup::isHtmlType($type);
        $disposition = !$isPage && preg_match(self::ACTIVE_TYPES, $type) === 1 ? 'attachment' : 'inline';
        $out['Content-Disposition'] = sprintf("%s; filename*=UTF-8''%s", $disposition, rawurlencode($share['fileName']));
        if (preg_match(self::MEDIA_TYPES, $type) === 1) {
            $out['Content-Security-Policy'] = self::MEDIA_POLICY;
        }
        if ($isPage) {
            $out['Content-Security-Policy'] = self::PAGE_POLICY;
        }

        if ($request->isMethod('HEAD')) {
            return new Response('', $status, $out);
        }

        return new StreamedResponse(function () use ($answer): void {
            foreach ($this->files->stream($answer) as $chunk) {
                echo $chunk;
                flush();
            }
        }, $status, $out);
    }

    /** @return array<string, string> */
    private static function safety(): array
    {
        return [
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => self::POLICY,
            'Cache-Control' => 'private, max-age=0',
        ];
    }

    private static function notFound(): Response
    {
        return new Response('This link does not exist, has expired, or was revoked.', 404, self::safety() + ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
