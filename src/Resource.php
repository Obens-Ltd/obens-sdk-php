<?php

declare(strict_types=1);

namespace Obens\Sdk;

/**
 * One kind of record: farmers, facilities, the production tools, workers, social fund documents or living wage
 * revenues. For the sustainability kinds (workers, social fund, living wage) you push the same flat array; the
 * platform's bulk format nests the fields under `$bodyField`, which is done here.
 */
class Resource
{
    public const MAX_BULK = 500;

    public function __construct(protected Http $http, protected string $path, private ?string $bodyField = null)
    {
    }

    /** Creates the record the first time `externalId` is seen, updates it afterwards. Safe to repeat. */
    public function upsert(array $push): array
    {
        if (empty($push['externalId'])) {
            throw new \InvalidArgumentException('externalId is required');
        }
        $body = $push;
        if ($this->bodyField !== null) {
            unset($body['externalId']); // the id is in the path
        }
        return $this->http->request('PUT', $this->path . '/' . rawurlencode((string) $push['externalId']), $body);
    }

    /**
     * Upserts many in requests of at most 500. One result per item, in order, failures included.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    public function bulk(array $items, int $chunkSize = self::MAX_BULK): array
    {
        $size = max(1, min($chunkSize, self::MAX_BULK));
        $results = [];
        foreach (array_chunk($items, $size) as $chunk) {
            if ($this->bodyField !== null) {
                $chunk = array_map(function (array $item): array {
                    $externalId = $item['externalId'] ?? null;
                    unset($item['externalId']);
                    return ['externalId' => $externalId, $this->bodyField => (object) $item];
                }, $chunk);
            }
            $results = array_merge($results, $this->http->request('POST', $this->path . '/bulk', ['items' => $chunk]));
        }
        return $results;
    }

    /**
     * Where to upload a file of a record that has files (a machine's `image`; a container's `image`, `technical-file`,
     * `certificate`, `migration-test`; a tool's `image`, `technical-file`, `certificate`): attachmentId, uploadUrl,
     * downloadUrl. POST the file (multipart, part `file`) to `uploadUrl`. For a file that already lives at an
     * address, set the record's `imageUrl` (and the like) in the push instead.
     */
    public function fileSlot(string $externalId, string $slot): array
    {
        if ($this->bodyField !== null) {
            throw new \LogicException('this kind has no files');
        }
        return $this->http->request('POST', $this->path . '/' . rawurlencode($externalId) . '/files/' . rawurlencode($slot));
    }

    /** `$subActor`: the external id of the farmer a facility belongs to (facility ids are unique per owner). */
    public function get(string $externalId, ?string $subActor = null): array
    {
        $query = $subActor ? '?sub-actor=' . rawurlencode($subActor) : '';
        return $this->http->request('GET', $this->path . '/' . rawurlencode($externalId) . $query);
    }
}
