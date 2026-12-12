<?php

namespace Tests\Feature;

use App\Support\ExcelQuotationWebSearch;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ExcelQuotationWebSearchTest extends TestCase
{
    private ExcelQuotationWebSearch $search;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->search = new class extends ExcelQuotationWebSearch
        {
            protected function addresses(string $host): array
            {
                return match ($host) {
                    'mixed.test' => ['8.8.8.8', 'fd00::1'],
                    default => [filter_var($host, FILTER_VALIDATE_IP) ? $host : '8.8.8.8'],
                };
            }
        };
    }

    public function test_public_rate_is_pinned_dated_and_cached(): void
    {
        Http::fake(['open.er-api.com/*' => Http::response(['base_code' => 'USD', 'rates' => ['CNY' => 7.12], 'date' => '2026-12-10'])]);
        $rate = $this->search->lookupExchangeRate();
        $this->assertSame('7.12', $rate['rate']);
        $this->assertTrue($rate['requires_user_confirmation']);
        $this->assertSame('2026-12-10', $rate['as_of_date']);
        $this->assertSame('https://open.er-api.com/v6/latest/USD', $rate['source_url']);
        $this->assertSame($rate, $this->search->lookupExchangeRate());
        Http::assertSentCount(1);
        $this->travel(361)->minutes();
        $this->search->lookupExchangeRate();
        Http::assertSentCount(2);
    }

    public function test_nonpublic_mixed_and_invalid_origins_are_rejected_before_http(): void
    {
        config(['quotation.excel_assistant.fx_endpoints' => ['http://127.0.0.1', 'http://10.0.0.1', 'http://169.254.169.254',
            'http://mixed.test', 'https://example.test:444', 'http://user@public.test', 'file:///a', 'http://[::1]', 'http://2130706433']]);
        Http::fake(['*' => Http::response('')]);
        $this->assertFalse($this->search->lookupExchangeRate()['available']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://www.bing.com/search?'));
    }

    public function test_redirects_and_oversized_references_never_become_evidence(): void
    {
        $valid = json_encode(['rates' => ['CNY' => 7.1], 'date' => '2026-12-10']);
        Http::fake(['open.er-api.com/*' => Http::response($valid, 302, ['Location' => 'http://127.0.0.1']),
            'api.frankfurter.app/*' => Http::response($valid.str_repeat(' ', 1048576)), 'www.bing.com/*' => Http::response('', 503)]);
        $rate = $this->search->lookupExchangeRate();
        $this->assertFalse($rate['available']);
        $this->assertArrayNotHasKey('rate', $rate);
        Http::assertSentCount(3);
    }

    public function test_public_material_quotes_preserve_unit_source_and_confirmation_for_all_providers(): void
    {
        $link = ['title' => '市场公示', 'url' => 'https://example.test/board'];
        Http::fake([
            'www.bing.com/*' => Http::response('<rss><channel><item><title>市场公示</title><link>https://example.test/board</link></item></channel></rss>'),
            'api.tavily.com/*' => Http::response(['results' => [$link]]),
            'api.bochaai.com/*' => Http::response(['data' => ['webPages' => ['value' => [$link]]]]),
            'example.test/*' => Http::response('<p>木模板 35–42 元/㎡</p>'),
        ]);
        foreach (['bing_rss', 'bocha', 'tavily'] as $provider) {
            config(['quotation.excel_assistant.search_provider' => $provider, 'quotation.excel_assistant.search_api_key' => 'fake']);
            $result = $this->search->searchMaterialPrice('木模板', 'm²');
            $reference = $result['candidates'][0];
            $this->assertSame(['35', '42'], $reference['price_range']);
            $this->assertTrue($reference['requires_user_confirmation']);
            $this->assertSame($link['url'], $reference['source_url']);
            $this->assertNotEmpty($reference['retrieved_at']);
        }
        $this->assertNull($this->search->searchMaterialPrice('木模板', 't')['candidates'][0]['suggested_price']);
        Http::assertSentCount(8);
    }

    public function test_curl_is_pinned_with_no_proxy_redirects_or_oversized_transfers(): void
    {
        $sent = [];
        Http::fake(function ($request, array $options) use (&$sent) {
            $sent[] = $options;

            return Http::response(['rates' => ['CNY' => '7.10'], 'date' => '2026-12-11']);
        });
        $this->search->lookupExchangeRate();
        $this->assertCount(1, $sent);
        $this->assertFalse($sent[0]['allow_redirects']);
        $this->assertSame(10, $sent[0]['timeout']);
        $this->assertSame('', $sent[0]['curl'][CURLOPT_PROXY]);
        $this->assertSame(['open.er-api.com:443:8.8.8.8'], $sent[0]['curl'][CURLOPT_RESOLVE]);
        $this->assertSame(1048576, $sent[0]['curl'][CURLOPT_MAXFILESIZE]);
        $this->expectException(\RuntimeException::class);
        $sent[0]['progress'](0, 1048577);
    }

    public function test_failed_exchange_endpoints_use_only_dated_public_evidence(): void
    {
        config(['quotation.excel_assistant.fx_endpoints' => []]);
        Http::fake([
            'www.bing.com/*' => Http::response('<rss><channel><item><title>银行牌价</title><link>https://fx.test/rate</link></item></channel></rss>'),
            'fx.test/*' => Http::response('2026-12-09 1 USD = 7.23 CNY'),
        ]);
        $rate = $this->search->lookupExchangeRate();
        $this->assertSame('7.23', $rate['rate']);
        $this->assertSame('2026-12-09', $rate['as_of_date']);
        $this->assertSame('https://fx.test/rate', $rate['source_url']);
        $this->assertTrue($rate['requires_user_confirmation']);
    }
}
