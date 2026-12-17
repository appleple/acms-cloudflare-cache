<?php

namespace Acms\Plugins\CloudflareCache\Services\Purge;

use Acms\Plugins\CloudflareCache\Services\Config;

/**
 * リクエスト中に発生したページキャッシュ削除イベントを集約し、
 * シャットダウン時に 1 回の送信へまとめるキュー
 *
 * 本体はページキャッシュ削除を register_shutdown_function 内で行う経路がある
 * （ACMS_POST::fire の自動クリア）ため、送信もシャットダウン関数として
 * 「最初のイベント発生時に」遅延登録する。シャットダウン処理中に登録された
 * 関数も現在の関数の後に実行される PHP の仕様により、取りこぼしは起きない。
 *
 * マルチブログでは、タグがどのブログのページに付いたものかでホスト名（＝送り先のゾーン）を決める。
 */
class PurgeQueue
{
    /**
     * 1 リクエストのタグがこれを超えたら、分けて送らずにサイト全体のホスト名パージにまとめる
     */
    public const MAX_TAGS_PER_REQUEST = 100;

    /**
     * @var string[]
     */
    private array $tags = [];

    private bool $flushAll = false;

    private bool $registered = false;

    /**
     * @var callable
     */
    private $shutdownRegistrar;

    /**
     * @param \Closure(string): ?string $tagHostResolver 本体のタグ（bid-N / eid-N）から、そのページのホスト名を返す
     * @param \Closure(): string[] $siteHostsResolver サイト全体のホスト名を返す
     * @param \Closure(int): string $entryUrlResolver エントリー ID から公開側の URL を返す（429 時の URL パージ用。求められなければ空文字）
     * @param callable|null $shutdownRegistrar テスト用。通常は null（register_shutdown_function）
     */
    public function __construct(
        private Config $config,
        private PurgeGateway $gateway,
        private ?FailureNotice $failureNotice,
        private \Closure $tagHostResolver,
        private \Closure $siteHostsResolver,
        private \Closure $entryUrlResolver,
        ?callable $shutdownRegistrar = null
    ) {
        $this->shutdownRegistrar = $shutdownRegistrar ?? 'register_shutdown_function';
    }

    /**
     * タグ指定のキャッシュ削除イベントを追加する
     *
     * @param string[] $tags 本体のページキャッシュタグ（bid-N / eid-N）
     */
    public function enqueueTags(array $tags): void
    {
        foreach ($tags as $tag) {
            if ($tag !== '' && !in_array($tag, $this->tags, true)) {
                $this->tags[] = $tag;
            }
        }
        if ($this->tags !== []) {
            $this->registerShutdown();
        }
    }

    /**
     * ページキャッシュ全削除イベントを追加する
     */
    public function enqueueFlushAll(): void
    {
        $this->flushAll = true;
        $this->registerShutdown();
    }

    /**
     * 集約したイベントを Cloudflare へ送信する（シャットダウン時に呼ばれる）
     *
     * 例外は外へ投げない（シャットダウン中の例外はページ表示・保存処理の結果と食い違うため）
     */
    public function send(): void
    {
        $tags = $this->tags;
        $flushAll = $this->flushAll;
        $this->tags = [];
        $this->flushAll = false;
        $this->registered = false;

        if ($this->config->isEntryOnly()) {
            // エントリーのみ: 全削除・ブログ単位（bid-N）の削除は Cloudflare に伝えず、
            // エントリー単位（eid-N）だけを送る（本体のキャッシュクリア設定に関わらず詳細ページだけが消える）
            $flushAll = false;
            $tags = array_values(array_filter($tags, static function (string $tag): bool {
                return str_starts_with($tag, 'eid-');
            }));
        }
        if ($tags === [] && !$flushAll) {
            return;
        }
        try {
            if ($flushAll || count($tags) > self::MAX_TAGS_PER_REQUEST) {
                // 本体の全削除は全ブログに効き、タグで表現できない。100 件超は分けると回数制限の枠を使い切りやすい。
                // どちらもサイト全体のホスト名パージ 1 回にまとめる
                $hosts = ($this->siteHostsResolver)();
                $result = $this->gateway->purgeHosts($hosts);
                if (!$result->success) {
                    $this->failureNotice?->record('hosts', $hosts, $result);
                }
                return;
            }

            $result = $this->gateway->purgeTags($this->groupTagsByHost($tags));
            if ($result->success) {
                return;
            }
            if ($result->isRateLimited()) {
                // タグ削除の回数制限にかかったときは、別枠で制限の緩い URL パージに切り替える
                $urlResult = $this->purgeEntryUrls($tags);
                if ($urlResult !== null && $urlResult->success) {
                    return;
                }
                $result = $urlResult ?? $result;
            }
            $this->failureNotice?->record('tags', $tags, $result);
        } catch (\Throwable $e) {
            $this->warn('Cloudflare Cache: パージの送信中にエラーが発生しました', ['message' => $e->getMessage()]);
        }
    }

    /**
     * @param string[] $tags
     * @return array<string, string[]> ホスト名 => 接頭辞付きのタグ
     */
    private function groupTagsByHost(array $tags): array
    {
        $prefix = $this->config->tagPrefix();
        $byHost = [];
        foreach ($tags as $tag) {
            $host = ($this->tagHostResolver)($tag);
            if ($host === null || $host === '') {
                $this->warn('Cloudflare Cache: タグのブログが分からないため送りませんでした', ['tag' => $tag]);
                continue;
            }
            $byHost[$host][] = $prefix . $tag;
        }
        return $byHost;
    }

    /**
     * eid-N のタグからエントリーの URL を求めて URL パージする
     *
     * @param string[] $tags
     * @return PurgeResult|null URL を 1 つも求められなかったときは null
     */
    private function purgeEntryUrls(array $tags): ?PurgeResult
    {
        $urls = [];
        foreach ($tags as $tag) {
            if (preg_match('/^eid-(\d+)$/', $tag, $m) !== 1) {
                continue;
            }
            $url = ($this->entryUrlResolver)((int) $m[1]);
            if ($url !== '' && !in_array($url, $urls, true)) {
                $urls[] = $url;
            }
        }
        if ($urls === []) {
            return null;
        }
        return $this->gateway->purgeUrls($urls);
    }

    private function registerShutdown(): void
    {
        if ($this->registered) {
            return;
        }
        $this->registered = true;
        ($this->shutdownRegistrar)([$this, 'send']);
    }

    /**
     * AcmsLogger への警告出力（テスト等で本体が初期化されていない場合は何もしない）
     *
     * @param array<string, mixed> $context
     */
    protected function warn(string $message, array $context = []): void
    {
        if (class_exists('AcmsLogger')) {
            \AcmsLogger::warning($message, $context);
        }
    }
}
