<?php

namespace Acms\Plugins\CloudflareCache\Services\Purge;

use Acms\Plugins\CloudflareCache\Services\Config;

/**
 * 削除の依頼を、ホスト名から求めたゾーンごとに分けて送る
 *
 * - 送り先は Config::zoneIdForHost()（.env の「ドメイン=Zone ID」）で決める
 * - どのゾーンにも当てはまらないものは送らず、ログに残す
 * - 1 回の API 呼び出しは 100 件まで（超える分は分けて送る）
 * - 結果は 1 つにまとめる（どれかが失敗したら失敗。429 があれば 429 を優先して返す）
 */
class PurgeGateway
{
    /**
     * @var \Closure(string): PurgeClientInterface
     */
    private \Closure $clientFactory;

    /**
     * @var array<string, PurgeClientInterface>
     */
    private array $clients = [];

    /**
     * @param \Closure(string): PurgeClientInterface $clientFactory Zone ID からクライアントを作る
     */
    public function __construct(private Config $config, \Closure $clientFactory)
    {
        $this->clientFactory = $clientFactory;
    }

    /**
     * @param array<string, string[]> $tagsByHost ホスト名 => タグ（タグはゾーンごとに別のため、どのホスト名のページに付いたタグかで送り先を決める）
     */
    public function purgeTags(array $tagsByHost): PurgeResult
    {
        $byZone = [];
        foreach ($tagsByHost as $host => $tags) {
            $zoneId = $this->zoneOf($host, 'tags');
            if ($zoneId === null) {
                continue;
            }
            $byZone[$zoneId] = array_values(array_unique(array_merge($byZone[$zoneId] ?? [], $tags)));
        }
        return $this->send($byZone, static fn (PurgeClientInterface $client, array $items): PurgeResult => $client->purgeTags($items), count($tagsByHost) > 0);
    }

    /**
     * @param string[] $hosts
     */
    public function purgeHosts(array $hosts): PurgeResult
    {
        return $this->send(
            $this->groupByZone($hosts, static fn (string $host): string => $host, 'hosts'),
            static fn (PurgeClientInterface $client, array $items): PurgeResult => $client->purgeHosts($items),
            $hosts !== []
        );
    }

    /**
     * @param string[] $prefixes 「ホスト名/パス」
     */
    public function purgePrefixes(array $prefixes): PurgeResult
    {
        return $this->send(
            $this->groupByZone($prefixes, static fn (string $prefix): string => explode('/', $prefix, 2)[0], 'prefixes'),
            static fn (PurgeClientInterface $client, array $items): PurgeResult => $client->purgePrefixes($items),
            $prefixes !== []
        );
    }

    /**
     * @param string[] $urls
     */
    public function purgeUrls(array $urls): PurgeResult
    {
        return $this->send(
            $this->groupByZone($urls, static function (string $url): string {
                $host = parse_url($url, PHP_URL_HOST);
                return is_string($host) ? $host : '';
            }, 'files'),
            static fn (PurgeClientInterface $client, array $items): PurgeResult => $client->purgeUrls($items),
            $urls !== []
        );
    }

    /**
     * @param string[] $items
     * @param \Closure(string): string $hostOf
     * @return array<string, string[]> Zone ID => 項目
     */
    private function groupByZone(array $items, \Closure $hostOf, string $kind): array
    {
        $byZone = [];
        foreach (array_unique($items) as $item) {
            $zoneId = $this->zoneOf($hostOf($item), $kind, $item);
            if ($zoneId !== null) {
                $byZone[$zoneId][] = $item;
            }
        }
        return $byZone;
    }

    private function zoneOf(string $host, string $kind, string $item = ''): ?string
    {
        $zoneId = $host === '' ? null : $this->config->zoneIdForHost($host);
        if ($zoneId === null && class_exists('AcmsLogger')) {
            \AcmsLogger::warning('Cloudflare Cache: どのゾーンにも当てはまらないため送りませんでした（.env の CLOUDFLARE_ZONE_ID を確認してください）', [
                'kind' => $kind,
                'host' => $host,
                'item' => $item,
            ]);
        }
        return $zoneId;
    }

    /**
     * @param array<string, string[]> $byZone
     * @param \Closure(PurgeClientInterface, string[]): PurgeResult $call
     */
    private function send(array $byZone, \Closure $call, bool $requested): PurgeResult
    {
        if ($byZone === []) {
            return $requested ? PurgeResult::failure(0, '送り先のゾーンが見つかりませんでした') : PurgeResult::ok(0);
        }
        $failure = null;
        foreach ($byZone as $zoneId => $items) {
            foreach (array_chunk($items, PurgeClientInterface::MAX_ITEMS_PER_REQUEST) as $chunk) {
                $result = $call($this->client($zoneId), $chunk);
                if (!$result->success && ($failure === null || $result->isRateLimited())) {
                    $failure = $result;
                }
            }
        }
        return $failure ?? PurgeResult::ok();
    }

    private function client(string $zoneId): PurgeClientInterface
    {
        return $this->clients[$zoneId] ??= ($this->clientFactory)($zoneId);
    }
}
