<?php

declare(strict_types=1);

namespace Obens\Sdk\Tests;

use Obens\Sdk\ObensClient;
use PHPUnit\Framework\TestCase;

/** The production tools, workers, social fund and living wage, against a fake of the platform's integration api. */
final class ToolsAndSustainabilityTest extends TestCase
{
    /** @var list<array{method:string,url:string,headers:array,body:mixed}> */
    private array $calls = [];

    private function client(): ObensClient
    {
        return new ObensClient('https://api.test/v2/core', 'obk_good', 5.0, 3, 0.0, $this->transport(...));
    }

    private function transport(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $this->calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body === null ? null : json_decode($body, true)];
        $path = parse_url($url, PHP_URL_PATH);
        // the sdk calls <host>/v2/core/... and <host>/v2/sustainability/...; routes are what follows the prefix
        $route = preg_replace('#^/v2/(core|sustainability)#', '', $path);
        $decoded = $body === null ? null : json_decode($body, true);
        if ($route === '/integration/whoami') {
            return [200, json_encode(['keyId' => 'k', 'keyName' => 'n', 'accountId' => 'a', 'workspaceId' => 'ws-1']), []];
        }
        if ($method === 'PUT') {
            return [200, json_encode(['externalId' => rawurldecode(basename($route)), 'id' => 'id-1', 'outcome' => 'CREATED']), []];
        }
        if (str_ends_with($route, '/bulk')) {
            return [200, json_encode(array_map(fn($i) => ['externalId' => $i['externalId'], 'id' => 'id', 'outcome' => 'CREATED'], $decoded['items'])), []];
        }
        if (str_contains($route, '/files/')) {
            return [200, json_encode(['attachmentId' => 'att', 'uploadUrl' => 'https://cdn/up', 'downloadUrl' => 'https://cdn/down']), []];
        }
        return [404, '', []];
    }

    private function last(): array
    {
        return $this->calls[array_key_last($this->calls)];
    }

    public function testTheProductionToolsUseTheCoreApiWithTheFlatPushAsTheBody(): void
    {
        $client = $this->client();
        foreach (['machines', 'containers', 'people', 'tools', 'transport'] as $resource) {
            $result = $client->$resource->upsert(['externalId' => 'x 1', 'name' => 'N']);
            $this->assertSame('CREATED', $result['outcome']);
            $this->assertSame("https://api.test/v2/core/integration/$resource/x%201", $this->last()['url']);
            $this->assertSame(['externalId' => 'x 1', 'name' => 'N'], $this->last()['body']);
        }
        $slot = $client->containers->fileSlot('ibc 7', 'technical-file');
        $this->assertSame('https://cdn/up', $slot['uploadUrl']);
        $this->assertSame('https://api.test/v2/core/integration/containers/ibc%207/files/technical-file', $this->last()['url']);
    }

    public function testSustainabilityGoesToItsApiWithTheWorkspaceIdAndNestsBulkItems(): void
    {
        $client = $this->client();
        $client->workers->upsert(['externalId' => 'w-1', 'fullName' => 'Amina', 'memberNumber' => '12']);
        $call = $this->last();
        $this->assertSame('PUT', $call['method']);
        $this->assertSame('https://api.test/v2/sustainability/integration/workers/w-1', $call['url']);
        $this->assertContains('X-WORKSPACE-ID: ws-1', $call['headers']);
        $this->assertSame(['fullName' => 'Amina', 'memberNumber' => '12'], $call['body']); // the id is in the path

        $results = $client->socialFundDocuments->bulk([
            ['externalId' => 'd-1', 'amount' => 10, 'type' => 'DEPOSIT'],
            ['externalId' => 'd-2', 'amount' => 5, 'type' => 'WITHDRAWAL'],
        ]);
        $this->assertCount(2, $results);
        $call = $this->last();
        $this->assertSame('https://api.test/v2/sustainability/integration/social-fund/documents/bulk', $call['url']);
        $this->assertSame(['items' => [
            ['externalId' => 'd-1', 'document' => ['amount' => 10, 'type' => 'DEPOSIT']],
            ['externalId' => 'd-2', 'document' => ['amount' => 5, 'type' => 'WITHDRAWAL']],
        ]], $call['body']);

        $client->revenues->bulk([['externalId' => 'r-1', 'memberNumber' => '12', 'year' => 2026, 'month' => 3, 'values' => ['amount' => 100]]]);
        $this->assertSame('https://api.test/v2/sustainability/integration/living-wage/revenues/bulk', $this->last()['url']);
        $this->assertSame(['amount' => 100], $this->last()['body']['items'][0]['revenue']['values']);
        $this->expectException(\InvalidArgumentException::class);
        $client->workers->upsert(['fullName' => 'no id']);
    }

    public function testAKindWithoutFilesRefusesASlot(): void
    {
        $this->expectException(\LogicException::class);
        $this->client()->workers->fileSlot('w-1', 'image');
    }

    public function testSyncersExistForEveryKindAndOnlyFarmersAndFacilitiesCanBeRemoved(): void
    {
        $client = $this->client();
        foreach (['sub_actors', 'facilities', 'machines', 'containers', 'people', 'tools', 'transport', 'workers', 'social_fund_documents', 'revenues'] as $kind) {
            $this->assertNotNull($client->syncer($kind, fn($r) => ['externalId' => $r['id']]), $kind);
        }
        $machines = $client->syncer('machines', fn($r) => ['externalId' => $r['id'], 'name' => $r['title']]);
        $report = $machines->init([['id' => 'm1', 'title' => 'Press'], ['id' => 'm2', 'title' => 'Mill']]);
        $this->assertSame(2, $report->created);
        try {
            $machines->remove(['id' => 'm1', 'title' => 'Press']);
            $this->fail('machines cannot be removed');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('cannot be removed', $e->getMessage());
        }
        $workers = $client->syncer('workers', fn($r) => ['externalId' => $r['id'], 'fullName' => $r['name']]);
        $this->assertSame('CREATED', $workers->push(['id' => 'w1', 'name' => 'A'])['outcome']);
        $this->expectException(\LogicException::class);
        $workers->remove(['id' => 'w1', 'name' => 'A']);
    }

    public function testAnUnknownKindIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->client()->syncer('nope', fn($r) => []);
    }
}
