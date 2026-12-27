<?php

declare(strict_types=1);

namespace App\Share;

use App\Access\Caller;
use GraphQL\Error\UserError;
use Psr\Log\LoggerInterface;
use Tkotosz\GraphQLFederation\Subgraph;

/**
 * The admin subgraph: schema file + resolver map. The caller comes from the identity token
 * (the gateways send the owner's; a service calling directly sends its own); without one, only
 * the federation's `_service { sdl }` answers.
 */
final class ShareSchemas
{
    public function __construct(
        private readonly Shares $shares,
        private readonly ShareQueries $queries,
        private readonly LoggerInterface $logger,
        private readonly string $schemaDir,
    ) {
    }

    public function admin(?Caller $caller): Subgraph
    {
        $sdl = (string) file_get_contents($this->schemaDir . '/admin.graphql');
        $need = static function () use ($caller): Caller {
            return $caller ?? throw new UserError('Unauthenticated: an identity token is needed.');
        };
        $visible = fn (?array $share): ?array => $share !== null && Shares::mayManage($need(), $share) ? $share : null;

        return new Subgraph($sdl, [
            'Query.shares' => fn ($root, array $args): array => $this->queries->list(
                $need(),
                $args['first'] ?? null,
                $args['after'] ?? null,
                $args['fileId'] ?? null,
                (bool) ($args['activeOnly'] ?? false),
            ),
            'Query.share' => fn ($root, array $args): ?array => $visible($this->queries->find($args['id'])),
            'Mutation.createShare' => fn ($root, array $args): array => $this->shares->create(
                $need(),
                $args['input']['fileId'],
                $args['input']['expiresInDays'] ?? null,
                (bool) ($args['input']['asPage'] ?? false),
            ),
            'Mutation.updateShare' => fn ($root, array $args): array => $this->shares->moveTo($need(), $args['id'], $args['fileId']),
            'Mutation.revokeShare' => fn ($root, array $args): array => $this->shares->revoke($need(), $args['id']),
        ], [
            'Share' => fn (array $key): ?array => $visible($this->queries->find((string) $key['id'])),
        ], $this->logger);
    }
}
