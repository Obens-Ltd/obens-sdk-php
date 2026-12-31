<?php

declare(strict_types=1);

namespace Obens\Sdk;

/**
 * Farmers. Their `data` may hold files (a FileSource, or a list of them) next to plain links: the farmer is pushed
 * first, then each file is uploaded to the place the platform hands out, then the links are written into the fields.
 */
final class SubActorResource extends Resource
{
    /** @return array<string,mixed> the fields of `data` that hold a file to upload */
    private function fileFields(array $push): array
    {
        $out = [];
        foreach (is_array($push['data'] ?? null) ? $push['data'] : [] as $field => $value) {
            $isFile = $value instanceof FileSource
                || (is_array($value) && array_filter($value, fn ($v) => $v instanceof FileSource) !== []);
            if ($isFile) {
                $out[$field] = $value;
            }
        }
        return $out;
    }

    /** @return array{url:string,name:string} */
    private function uploaded(string $externalId, string $field, FileSource $file): array
    {
        $slot = $this->http->request('POST', $this->path . '/' . rawurlencode($externalId) . '/files/'
            . rawurlencode($field) . '?name=' . rawurlencode($file->name));
        $this->http->upload($slot['uploadUrl'], $file->name, $file->read());
        return ['url' => $slot['downloadUrl'], 'name' => $file->name];
    }

    public function upsert(array $push): array
    {
        $files = $this->fileFields($push);
        if ($files === []) {
            return parent::upsert($push);
        }
        if (empty($push['externalId'])) {
            throw new \InvalidArgumentException('externalId is required');
        }
        $plain = array_diff_key($push['data'], $files);
        $rest = $push;
        unset($rest['data']);
        $first = parent::upsert($plain === [] ? $rest : $rest + ['data' => $plain]);
        $links = [];
        foreach ($files as $field => $value) {
            $links[$field] = $value instanceof FileSource
                ? $this->uploaded((string) $push['externalId'], $field, $value)
                : array_map(fn ($v) => $v instanceof FileSource ? $this->uploaded((string) $push['externalId'], $field, $v) : $v, $value);
        }
        $second = parent::upsert(['externalId' => $push['externalId'], 'data' => $links]);
        return array_merge($first, ['id' => $second['id'] ?? $first['id'] ?? null, 'error' => null]);
    }

    public function bulk(array $items, int $chunkSize = self::MAX_BULK): array
    {
        $any = false;
        foreach ($items as $item) {
            $any = $any || $this->fileFields($item) !== [];
        }
        if (!$any) {
            return parent::bulk($items, $chunkSize);
        }
        // a farmer with files needs the upload steps, so it goes one by one; the others still go in bulk, all in order
        $results = [];
        $run = [];
        foreach ($items as $item) {
            if ($this->fileFields($item) === []) {
                $run[] = $item;
                continue;
            }
            if ($run !== []) {
                $results = array_merge($results, parent::bulk($run, $chunkSize));
                $run = [];
            }
            try {
                $results[] = $this->upsert($item);
            } catch (\RuntimeException $e) {
                $results[] = ['externalId' => $item['externalId'] ?? null, 'id' => null, 'outcome' => 'FAILED', 'error' => $e->getMessage()];
            }
        }
        if ($run !== []) {
            $results = array_merge($results, parent::bulk($run, $chunkSize));
        }
        return $results;
    }
}
