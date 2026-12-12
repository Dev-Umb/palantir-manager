<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class ExcelQuotationWebSearch
{
    private const LIMIT = 1048576;

    public function lookupExchangeRate(string $base = 'USD', string $quote = 'CNY'): array
    {
        $context = ['base' => $base, 'quote' => $quote, 'requires_user_confirmation' => true];
        $missing = [...$context, 'available' => false, 'limitations' => ['未查到可核验的结算汇率，请手动输入。']];
        if (! preg_match('/^[A-Z]{3}$/D', $base) || ! preg_match('/^[A-Z]{3}$/D', $quote)) {
            return $missing;
        }
        $endpoints = config('quotation.excel_assistant.fx_endpoints');
        $key = 'excel-quote:fx:'.$base.$quote.':'.md5(json_encode($endpoints));

        return Cache::remember($key, now()->addHours(6), function () use ($context, $endpoints, $base, $quote): ?array {
            foreach ($endpoints as $pattern) {
                $url = strtr($pattern, ['{base}' => $base, '{quote}' => $quote]);
                try {
                    $body = json_decode($this->fetch($url), true, flags: JSON_THROW_ON_ERROR);
                    $rate = (string) ($body['rates'][$quote] ?? '');
                    $date = $body['date'] ?? $body['time_last_update_utc'] ?? null;
                    if (! $date || ($body['base_code'] ?? $body['base'] ?? $base) !== $base || ! $this->validNumber($rate)) {
                        continue;
                    }

                    return [...$context, 'available' => true, 'rate' => $rate, 'as_of_date' => CarbonImmutable::parse($date)->toDateString(),
                        'source_name' => parse_url($url, PHP_URL_HOST), 'source_url' => $url];
                } catch (Throwable) {
                    continue;
                }
            }
            $pattern = '/1\s*'.preg_quote($base, '/').'\s*(?:=|兑换|兑)\s*(\d+(?:\.\d+)?)\s*'.$quote.'/i';
            foreach ($this->pages("$base $quote 中国外汇交易中心 银行汇率") as $page) {
                if (preg_match($pattern, $page['text'], $match) && $this->validNumber($match[1])
                    && preg_match('/\b20\d\d-\d\d-\d\d\b/', $page['text'], $date)) {
                    return [...$context, 'available' => true, 'rate' => $match[1], 'as_of_date' => $date[0],
                        'source_name' => $page['title'], 'source_url' => $page['url']];
                }
            }

            return null;
        }) ?? $missing;
    }

    public function searchMaterialPrice(string $keyword, string $unitHint = '', ?string $region = null): array
    {
        $candidates = [];
        foreach ($this->pages(trim("$keyword $unitHint $region 价格 元")) as $page) {
            $pattern = '/'.preg_quote($keyword, '/').'.{0,80}?(?<![\d.])(\d+(?:\.\d+)?)(?:\s*[-~至–]\s*(\d+(?:\.\d+)?))?\s*元\s*[\/／每]\s*(吨|t|平方米|㎡|m²|m2|张|块|个|套|公斤|kg|米)/iu';
            if (! preg_match($pattern, $page['text'], $prices) || ! $this->validNumber($prices[1])) {
                continue;
            }
            $unit = $prices[3];
            $normalize = fn (string $u): string => match (strtolower($u)) {
                '吨' => 't','平方米','㎡','m2' => 'm²',default => strtolower($u)
            };
            $same = ! $unitHint || $normalize($unit) === $normalize($unitHint);
            $candidates[] = [
                'item_name' => $keyword, 'suggested_price' => $same ? $prices[1] : null,
                'price_range' => [$prices[1], $prices[2] ?: $prices[1]], 'unit' => $unit,
                'conversion_note' => $same ? ($prices[2] ? '区间下限，仅供确认' : '同单位参考') : "与原表 $unitHint 不同，请核实换算后手填",
                'source_title' => $page['title'], 'source_url' => $page['url'], 'retrieved_at' => now()->toIso8601String(),
                'requires_user_confirmation' => true,
            ];
        }

        return ['candidates' => $candidates, 'limitations' => $candidates ? ['规格、地区和税费口径请人工核实。'] : ['无可核实网价，请手填单价。'], 'requires_user_confirmation' => true];
    }

    private function validNumber(string $value): bool
    {
        return preg_match('/^\d{1,12}(?:\.\d{1,8})?$/D', $value) && (float) $value > 0;
    }

    private function pages(string $query): iterable
    {
        $provider = config('quotation.excel_assistant.search_provider');
        $key = config('quotation.excel_assistant.search_api_key');
        $links = [];
        try {
            if ($key && $provider === 'bocha') {
                $data = json_decode($this->fetch('https://api.bochaai.com/v1/web-search', ['query' => $query, 'count' => 4], $key), true);
                $links = $data['data']['webPages']['value'] ?? [];
            } elseif ($key && $provider === 'tavily') {
                $data = json_decode($this->fetch('https://api.tavily.com/search', ['query' => $query, 'max_results' => 4], $key), true);
                $links = $data['results'] ?? [];
            }
        } catch (Throwable) {
            $links = [];
        }
        if (! $links) {
            try {
                $rss = $this->fetch('https://www.bing.com/search?'.http_build_query(['q' => $query, 'format' => 'rss']));
                $xml = simplexml_load_string($rss, options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
                foreach ($xml->channel->item ?? [] as $item) {
                    $links[] = ['url' => (string) $item->link, 'title' => (string) $item->title];
                }
            } catch (Throwable) {
                return;
            }
        }
        foreach (array_slice($links, 0, 4) as $link) {
            try {
                $url = $link['url'];
                $html = $this->fetch($url);
                $plain = strip_tags(preg_replace('~<(script|style|noscript)\b[^>]*>.*?</\1>~is', ' ', $html));
                yield ['url' => $url, 'title' => mb_substr($link['title'] ?? $url, 0, 150),
                    'text' => preg_replace('/\s+/u', ' ', html_entity_decode($plain))];
            } catch (Throwable) {
                continue;
            }
        }
    }

    protected function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $records = dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        return [...array_column($records, 'ip'), ...array_column($records, 'ipv6')];
    }

    private function fetch(string $url, ?array $body = null, ?string $token = null): string
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? '';
        $port = match ($parts['scheme'] ?? '') {
            'https' => 443,'http' => 80,default => 0
        };
        if (! $port || ($parts['port'] ?? $port) !== $port || isset($parts['user']) || isset($parts['pass'])
            || ! filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[\\\\\x00-\x20]/', $url)
            || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || ! preg_match('/\.[a-z]{2,}$/iD', $host) && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            throw new RuntimeException('无效公开来源。');
        }
        $ips = $this->addresses($host);
        if (! $ips || ! extension_loaded('curl')) {
            throw new RuntimeException('无法绑定公网地址。');
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new RuntimeException('非公网地址。');
            }
        }
        $ip = str_contains($ips[0], ':') ? '['.$ips[0].']' : $ips[0];
        $request = Http::connectTimeout(5)->timeout(10)->withOptions([
            'allow_redirects' => false, 'decode_content' => false,
            'curl' => [CURLOPT_RESOLVE => ["$host:$port:$ip"], CURLOPT_PROXY => '', CURLOPT_FRESH_CONNECT => true, CURLOPT_MAXFILESIZE => self::LIMIT],
            'on_headers' => function (ResponseInterface $response): void {
                if ((int) $response->getHeaderLine('Content-Length') > self::LIMIT) {
                    throw new RuntimeException('响应超过 1 MB。');
                }
            },
            'progress' => function (float $total, float $downloaded): void {
                if (max($total, $downloaded) > self::LIMIT) {
                    throw new RuntimeException('响应超过 1 MB。');
                }
            },
        ]);
        $response = $body === null ? $request->get($url) : $request->withToken($token)->post($url, $body);
        if (! $response->successful() || strlen($response->body()) > self::LIMIT) {
            throw new RuntimeException('公开来源不可用。');
        }

        return $response->body();
    }
}
