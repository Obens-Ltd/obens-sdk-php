<?php

declare(strict_types=1);

namespace Obens\Sdk;

class ObensClient
{
    public const VERSION = '0.1.7';

    public readonly Resource $subActors;
    public readonly Resource $facilities;
    public readonly Resource $machines;
    public readonly Resource $containers;
    public readonly Resource $people;
    public readonly Resource $tools;
    public readonly Resource $transport;
    public readonly Resource $workers;
    public readonly Resource $socialFundDocuments;
    public readonly Resource $revenues;
    public readonly Accounts $accounts;
    public readonly Mappings $mappings;
    public readonly Batches $batches;
    public readonly Transactions $transactions;
    private Http $http;
    private ?string $workspaceId = null;
    /** @var array<string,string> */
    private array $ids = [];

    /**
     * `$baseUrl` is the core api, e.g. `https://api.obens.so/v2/core`.
     * `$httpTransport` replaces curl (see Http), mainly for tests.
     * `$traceUrl` is the trace api that holds batches and transactions; it defaults to `$baseUrl` with `/v2/core`
     * swapped for `/v2/trace`. Creations are heavy and the server waits for them, hence `$traceTimeout`.
     */
    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private float $timeout = 30.0,
        private int $maxRetries = 3,
        private float $retryDelay = 0.5,
        private $httpTransport = null,
        ?string $accountId = null,
        private ?string $traceUrl = null,
        private float $traceTimeout = 90.0,
        private ?string $sustainabilityUrl = null
    ) {
        $this->http = new Http($baseUrl, $apiKey, $timeout, $maxRetries, $retryDelay, $httpTransport, $accountId);
        $trace = new Http(
            $traceUrl ?? preg_replace('#/v2/core/*$#', '/v2/trace', $baseUrl),
            $apiKey, $traceTimeout, $maxRetries, $retryDelay, $httpTransport, $accountId,
            fn(): array => ['X-WORKSPACE-ID' => $this->workspace()]
        );
        // workers, social fund and living wage: the sustainability api, routed by the workspace id like the trace api
        $sustainability = new Http(
            $sustainabilityUrl ?? preg_replace('#/v2/core/*$#', '/v2/sustainability', $baseUrl),
            $apiKey, $timeout, $maxRetries, $retryDelay, $httpTransport, $accountId,
            fn(): array => ['X-WORKSPACE-ID' => $this->workspace()]
        );
        $this->batches = new Batches($trace, fn(array $push): array => $this->resolve($push, false));
        $this->transactions = new Transactions($trace, fn(array $push): array => $this->resolve($push, true));
        $this->subActors = new SubActorResource($this->http, '/integration/sub-actors');
        $this->facilities = new Resource($this->http, '/integration/facilities');
        $this->machines = new Resource($this->http, '/integration/machines');
        $this->containers = new Resource($this->http, '/integration/containers');
        $this->people = new Resource($this->http, '/integration/people');
        $this->tools = new Resource($this->http, '/integration/tools');
        $this->transport = new Resource($this->http, '/integration/transport');
        $this->workers = new Resource($sustainability, '/integration/workers', 'worker');
        $this->socialFundDocuments = new Resource($sustainability, '/integration/social-fund/documents', 'document');
        $this->revenues = new Resource($sustainability, '/integration/living-wage/revenues', 'revenue');
        $this->accounts = new Accounts($this->http);
        $this->mappings = new Mappings($this->http);
    }

    /**
     * A client acting as an account delegated to the key's account (see accounts->accessible()): farmers,
     * facilities, links and id tables are then those of that account. Its ids are separate from the key account's.
     */
    public function forAccount(string $accountId): static
    {
        return new static($this->baseUrl, $this->apiKey, $this->timeout, $this->maxRetries, $this->retryDelay, $this->httpTransport, $accountId, $this->traceUrl, $this->traceTimeout, $this->sustainabilityUrl);
    }

    /** The key's workspace: the trace api is routed by it, and core knows it from the key. */
    private function workspace(): string
    {
        return $this->workspaceId ??= (string) $this->whoami()['workspaceId'];
    }

    private function internal(string $type, string $externalId): string
    {
        return $this->ids["$type:$externalId"] ??= (string) $this->mappings->toInternal($type, $externalId)['id'];
    }

    /**
     * Replaces your own ids in a transaction with platform ids: `subActorExternalId` -> `subActorId`,
     * `supplierExternalId` / `clientExternalId` -> `supplierId` / `clientId` (linked accounts) and
     * `collected.facilityExternalIds` -> `collected.facilityIds`,
     * and `receivingFacilityExternalIds` -> `receivingFacilityIds`.
     */
    private function resolve(array $push, bool $transaction): array
    {
        if (!$transaction) {
            return $push;
        }
        if (isset($push['subActorExternalId'])) {
            $push['subActorId'] = $this->internal('SUB_ACTOR', (string) $push['subActorExternalId']);
            unset($push['subActorExternalId']);
        }
        foreach (['supplier', 'client'] as $role) {
            if (isset($push[$role . 'ExternalId'])) {
                $push[$role . 'Id'] = $this->internal('ACCOUNT', (string) $push[$role . 'ExternalId']);
                unset($push[$role . 'ExternalId']);
            }
        }
        if (isset($push['collected']['facilityExternalIds'])) {
            $push['collected']['facilityIds'] = array_map(
                fn($f) => $this->internal('FACILITY', (string) $f),
                $push['collected']['facilityExternalIds']
            );
            unset($push['collected']['facilityExternalIds']);
        }
        if (isset($push['receivingFacilityExternalIds'])) {
            $push['receivingFacilityIds'] = array_map(
                fn($f) => $this->internal('FACILITY', (string) $f),
                $push['receivingFacilityExternalIds']
            );
            unset($push['receivingFacilityExternalIds']);
        }
        return $push;
    }

    /** Who the key is: keyId, keyName, accountId, workspaceId. Handy as a connection check. */
    public function whoami(): array
    {
        return $this->http->request('GET', '/integration/whoami');
    }

    /** The lists farmers can be created in: id, name, path. */
    public function elements(): array
    {
        return $this->http->request('GET', '/integration/elements');
    }

    /** Custom fields of the farmers in a list. Use a field's name (or staticId) as a key of `data`. */
    public function subActorSchema(string $elementId): array
    {
        return $this->http->request('GET', '/integration/sub-actors/schema?element-id=' . rawurlencode($elementId));
    }

    /** Id table for SUB_ACTOR | FACILITY | ACCOUNT. Call ->load() to fill it. */
    public function idMap(string $type): IdMap
    {
        return new IdMap($this, $type);
    }

    /**
     * Initial load + push-on-change for "sub_actors", "facilities", "machines", "containers", "people", "tools",
     * "transport", "workers", "social_fund_documents" or "revenues".
     *
     * @param callable(mixed):array $map
     * @param (callable(SyncReport):void)|null $onProgress
     */
    public function syncer(string $kind, callable $map, int $chunkSize = 200, ?callable $onProgress = null): Syncer
    {
        $resource = match ($kind) {
            'sub_actors' => $this->subActors,
            'facilities' => $this->facilities,
            'machines' => $this->machines,
            'containers' => $this->containers,
            'people' => $this->people,
            'tools' => $this->tools,
            'transport' => $this->transport,
            'workers' => $this->workers,
            'social_fund_documents' => $this->socialFundDocuments,
            'revenues' => $this->revenues,
            default => throw new \InvalidArgumentException("unknown kind '$kind'"),
        };
        return new Syncer($resource, $kind, $map, $chunkSize, $onProgress);
    }
}
