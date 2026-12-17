<?php

namespace Tests\Feature\Sync;

use App\Services\Notion\NotionClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NotionClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'services.notion.token' => 'test-only',
            'services.notion.data_source_id' => 'demo',
            'services.notion.proxy' => 'http://localhost:9000',
        ]);
    }

    public function test_it_sends_both_properties_and_follows_body_cursors_until_the_draft(): void
    {
        $pages = json_decode(file_get_contents(base_path('tests/Fixtures/Notion/pages.json')), true);
        $calls = 0;
        Http::fake(function (Request $request, array $options) use (&$calls, $pages) {
            $this->assertSame('POST', $request->method());
            $this->assertSame(
                'https://api.notion.com/v1/data_sources/demo/query?filter_properties=title&filter_properties=Published',
                $request->url(),
            );
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer test-only'));
            $this->assertTrue($request->hasHeader('Notion-Version', '2026-12-01'));
            $this->assertTrue($request->hasHeader('Content-Type', 'application/json'));
            $this->assertSame('http://localhost:9000', $options['proxy']);
            $this->assertSame(3, $options['connect_timeout']);
            $this->assertSame(10, $options['timeout']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(1, $request['page_size']);
            $this->assertSame($calls ? 'cursor-'.$calls : null, $request['start_cursor'] ?? null);

            $page = $pages[$calls++];

            return Http::response([
                'object' => 'list',
                'results' => [$page],
                'has_more' => $calls < 3,
                'next_cursor' => $calls < 3 ? 'cursor-'.$calls : null,
            ]);
        });

        $this->assertSame($pages, iterator_to_array(app(NotionClient::class)->pages(pageSize: 1)));
        Http::assertSentCount(3);
    }
}
