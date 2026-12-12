<?php

declare(strict_types=1);

namespace App\Http;

use Artprima\PrometheusMetricsBundle\Metrics\Renderer;
use Doctrine\DBAL\Connection;
use Prometheus\CollectorRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/** Contract endpoints for operations: health and Prometheus metrics. */
#[AsController]
final class OperationsController
{
    public function __construct(
        private readonly Connection $db,
        private readonly CollectorRegistry $metrics,
        private readonly Renderer $renderer,
        private readonly string $messageBrokerHost,
    ) {
    }

    #[Route('/health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        $checks = [
            'database' => $this->check(fn () => $this->db->fetchOne('SELECT 1')),
            'message-broker' => $this->check(function (): void {
                $socket = @fsockopen($this->messageBrokerHost, 5672, $errno, $error, 1.0);
                if ($socket === false) {
                    throw new \RuntimeException($error);
                }
                fclose($socket);
            }),
        ];
        $ok = !in_array('down', $checks, true);

        return new JsonResponse(['status' => $ok ? 'ok' : 'down', 'checks' => $checks], $ok ? 200 : 503);
    }

    /** Request metrics come from the bundle; the gauges are read from the database at scrape time. */
    #[Route('/metrics', methods: ['GET'])]
    public function metrics(): Response
    {
        $shares = $this->metrics->getOrRegisterGauge('shares', 'links', 'Share links by state.', ['state']);
        $counts = $this->db->fetchAssociative(<<<'SQL'
            SELECT
                count(*) FILTER (WHERE revoked_at IS NULL AND (expires_at IS NULL OR expires_at > now())) AS active,
                count(*) FILTER (WHERE revoked_at IS NULL AND expires_at <= now()) AS expired,
                count(*) FILTER (WHERE revoked_at IS NOT NULL) AS revoked
            FROM shares
            SQL) ?: [];
        foreach ($counts as $state => $count) {
            $shares->set((int) $count, [(string) $state]);
        }
        $this->metrics->getOrRegisterGauge('shares', 'outbox_pending', 'Events not yet sent to the message broker.')
            ->set((int) $this->db->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'outbox' AND delivered_at IS NULL"));
        $this->metrics->getOrRegisterGauge('shares', 'failed_messages', 'Messages that failed and wait for a retry by hand.')
            ->set((int) $this->db->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'failed'"));

        return $this->renderer->renderResponse();
    }

    private function check(callable $probe): string
    {
        try {
            $probe();

            return 'ok';
        } catch (\Throwable) {
            return 'down';
        }
    }
}
