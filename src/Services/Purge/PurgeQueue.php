<?php

namespace Acms\Plugins\CloudflareCache\Services\Purge;

use Acms\Plugins\CloudflareCache\Services\Config;

/**
 * リクエスト中に発生したページキャッシュ削除イベントを集約し、
 * シャットダウン時に 1 回の API コールへまとめて送信するキュー
 *
 * 本体はページキャッシュ削除を register_shutdown_function 内で行う経路がある
 * （ACMS_POST::fire の自動クリア）ため、送信もシャットダウン関数として
 * 「最初のイベント発生時に」遅延登録する。シャットダウン処理中に登録された
 * 関数も現在の関数の後に実行される PHP の仕様により、取りこぼしは起きない。
 */
class PurgeQueue
{
    /**
     * Cloudflare の 1 リクエストあたりの上限。超える場合はホスト名パージにまとめる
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
     * @param callable|null $shutdownRegistrar テスト用。通常は null（register_shutdown_function）
     */
    public function __construct(
        private Config $config,
        private PurgeClientInterface $client,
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
                // 全削除はタグで表現できず、100 件超は分割するとレート制限の枠を使い切りやすいため、
                // ホスト名パージ 1 回にまとめる（docs/requirements.md 4.1 / 4.2）
                $hosts = $this->config->hosts();
                if ($hosts === []) {
                    $this->warn('Cloudflare Cache: 対象ホスト名が未設定のため、ホスト名パージをスキップしました');
                    return;
                }
                $this->client->purgeHosts($hosts);
                return;
            }
            $prefix = $this->config->tagPrefix();
            $this->client->purgeTags(array_map(
                static function (string $tag) use ($prefix): string {
                    return $prefix . $tag;
                },
                $tags
            ));
        } catch (\Throwable $e) {
            $this->warn('Cloudflare Cache: パージの送信中にエラーが発生しました', ['message' => $e->getMessage()]);
        }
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
