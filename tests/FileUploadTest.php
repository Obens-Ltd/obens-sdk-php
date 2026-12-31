<?php

declare(strict_types=1);

namespace Obens\Sdk\Tests;

use Obens\Sdk\FileSource;
use Obens\Sdk\ObensClient;
use PHPUnit\Framework\TestCase;

final class FileUploadTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];
    /** @var list<array> */
    private array $puts = [];
    /** @var array<string,string> */
    private array $uploaded = [];

    private function client(): ObensClient
    {
        return new ObensClient('https://api.test/v2/core/', 'obk_good', 5.0, 3, 0.0, $this->transport(...));
    }

    private function transport(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $parts = parse_url($url);
        $route = substr($parts['path'], strlen('/v2/core'));
        $this->calls[] = $method . ' ' . $route . (isset($parts['query']) ? '?' . $parts['query'] : '');
        if (str_starts_with($parts['path'], '/upload/')) {
            // the file storage: no api key
            $this->assertNotContains('X-API-KEY: obk_good', $headers);
            $this->uploaded[$parts['path']] = (string) $body;
            return [200, '{"ok":true}', []];
        }
        if ($method === 'POST' && str_contains($route, '/files/')) {
            if (str_ends_with($route, '/Broken')) {
                return [400, '{"error":"UNKNOWN_FIELD"}', []];
            }
            $tail = substr($route, strpos($route, '/files'));
            return [200, json_encode(['attachmentId' => 'a1', 'uploadUrl' => 'https://storage.test/upload' . $tail,
                'downloadUrl' => 'https://cdn.test' . $tail . '/file']), []];
        }
        if ($method === 'PUT') {
            $this->puts[] = json_decode((string) $body, true);
            return [200, json_encode(['externalId' => basename($route), 'id' => 'id-1',
                'outcome' => count($this->puts) === 1 ? 'CREATED' : 'UPDATED', 'error' => null]), []];
        }
        if ($method === 'POST' && $route === '/integration/sub-actors/bulk') {
            $out = array_map(fn ($i) => ['externalId' => $i['externalId'], 'id' => 'b', 'outcome' => 'CREATED', 'error' => null],
                json_decode((string) $body, true)['items']);
            return [200, json_encode($out), []];
        }
        return [404, '', []];
    }

    public function testAFileInADataFieldIsUploadedAndItsLinkWrittenAfterTheFarmer(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'obens') ?: '';
        file_put_contents($path, 'PDFBYTES');
        $result = $this->client()->subActors->upsert(['externalId' => 'farmer-42', 'name' => 'Amina', 'data' => [
            'Crop' => 'Coffee',
            'Certificate' => 'https://files.example.com/c.pdf',
            'Sheet' => FileSource::fromPath($path),
            'Photos' => [FileSource::fromBytes('a.jpg', 'AAA'), 'https://x.test/b.jpg'],
        ]]);
        unlink($path);

        $this->assertSame('CREATED', $result['outcome']);
        $this->assertSame(['Crop' => 'Coffee', 'Certificate' => 'https://files.example.com/c.pdf'], $this->puts[0]['data']);
        $second = $this->puts[1]['data'];
        $this->assertSame('https://cdn.test/files/Sheet/file', $second['Sheet']['url']);
        $this->assertSame(basename($path), $second['Sheet']['name']);
        $this->assertSame('a.jpg', $second['Photos'][0]['name']);
        $this->assertSame('https://x.test/b.jpg', $second['Photos'][1]);
        $this->assertStringContainsString('PDFBYTES', $this->uploaded['/upload/files/Sheet']);
        $this->assertStringContainsString('AAA', $this->uploaded['/upload/files/Photos']);
    }

    public function testAPushWithoutFilesIsOneRequestAsBefore(): void
    {
        $this->client()->subActors->upsert(['externalId' => 'f', 'name' => 'N', 'data' => ['Certificate' => 'https://x.test/c.pdf']]);
        $this->assertSame(['PUT /integration/sub-actors/f'], $this->calls);
    }

    public function testInABulkFarmersWithFilesGoOneByOneAndAFailingFileFailsOnlyItsOwnItem(): void
    {
        $results = $this->client()->subActors->bulk([
            ['externalId' => 'a', 'name' => 'A'],
            ['externalId' => 'b', 'name' => 'B', 'data' => ['Sheet' => FileSource::fromBytes('s.pdf', 'X')]],
            ['externalId' => 'x', 'name' => 'X', 'data' => ['Broken' => FileSource::fromBytes('s.pdf', 'X')]],
            ['externalId' => 'c', 'name' => 'C'],
        ]);
        $this->assertSame(['a', 'b', 'x', 'c'], array_column($results, 'externalId'));
        $this->assertSame(['CREATED', 'CREATED', 'FAILED', 'CREATED'], array_column($results, 'outcome'));
        $this->assertSame(2, count(array_filter($this->calls, fn ($c) => $c === 'POST /integration/sub-actors/bulk')));
    }
}
