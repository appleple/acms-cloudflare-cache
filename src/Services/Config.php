<?php

namespace Acms\Plugins\CloudflareCache\Services;

/**
 * プラグイン設定
 *
 * 秘密情報（API Token・Zone ID）は a-blog cms 設置ディレクトリ直下の .env から読み、
 * それ以外（自動パージの ON/OFF・対象ホスト名・タグ接頭辞・dry-run）は管理画面のコンフィグから読む。
 * API Token を config テーブルに持たせないのは、DB・管理画面・バックアップ書き出しに露出させないため。
 */
class Config
{
    public const ENV_API_TOKEN = 'CLOUDFLARE_API_TOKEN';
    public const ENV_ZONE_ID = 'CLOUDFLARE_ZONE_ID';

    public const CONFIG_PURGE_MODE = 'cloudflare_cache_mode';
    public const CONFIG_HOSTS = 'cloudflare_cache_hosts';
    public const CONFIG_TAG_PREFIX = 'cloudflare_cache_tag_prefix';
    public const CONFIG_DRY_RUN = 'cloudflare_cache_dry_run';

    /**
     * 自動パージのモード
     *
     * - off   : 自動では何も消さない（Cache-Tag も付けない）。緊急パージのみ
     * - entry : エントリー単位（eid-N）の削除だけを送る。本体の全削除・ブログ単位（bid-N）の削除は伝えない
     * - all   : eid-N・bid-N のタグ削除と、全削除時のホスト名パージを送る
     *
     * 既定は entry（本体の投稿時のキャッシュクリア対象の既定が all のため、all を既定にするとヒット率が下がる）
     */
    public const MODE_OFF = 'off';
    public const MODE_ENTRY = 'entry';
    public const MODE_ALL = 'all';

    /**
     * @param string $apiToken Cloudflare API Token（権限は Zone > Cache Purge のみ）
     * @param string $zoneId 対象ゾーンの Zone ID
     * @param string $purgeMode 自動パージのモード（MODE_OFF / MODE_ENTRY / MODE_ALL）
     * @param string[] $hosts ホスト名パージ・緊急パージの対象ホスト名
     * @param string $tagPrefix Cache-Tag の接頭辞（同じゾーンで複数サイトを運用する場合の衝突回避用）
     * @param bool $dryRun API を呼ばずログ出力のみ行うモード
     */
    public function __construct(
        private string $apiToken,
        private string $zoneId,
        private string $purgeMode = self::MODE_ENTRY,
        private array $hosts = [],
        private string $tagPrefix = '',
        private bool $dryRun = false
    ) {
    }

    /**
     * .env と管理画面のコンフィグから設定を組み立てる
     *
     * 資格情報が未設定のときは、コンフィグやブログのドメイン（DB）を読まずに返す
     * （init() はリクエストのたびに呼ばれるため、動作しない状態で余計な処理をしない）
     *
     * @param (\Closure(): string)|null $defaultHostResolver 対象ホスト名が未設定のときに使うホスト名（ブログのドメイン）を返す
     */
    public static function createFromEnvironment(?\Closure $defaultHostResolver = null): self
    {
        $apiToken = trim(env(self::ENV_API_TOKEN));
        $zoneId = trim(env(self::ENV_ZONE_ID));
        if ($apiToken === '' || $zoneId === '') {
            return new self($apiToken, $zoneId, self::MODE_OFF);
        }
        $hosts = self::parseHosts(self::readConfig(self::CONFIG_HOSTS));
        if ($hosts === [] && $defaultHostResolver !== null) {
            $defaultHost = $defaultHostResolver();
            if ($defaultHost !== '') {
                $hosts = [$defaultHost];
            }
        }
        return new self(
            $apiToken,
            $zoneId,
            self::normalizeMode(self::readConfig(self::CONFIG_PURGE_MODE, self::MODE_ENTRY)),
            $hosts,
            trim(self::readConfig(self::CONFIG_TAG_PREFIX)),
            self::readConfig(self::CONFIG_DRY_RUN, 'off') === 'on'
        );
    }

    /**
     * 不明な値は既定（entry）として扱う
     */
    public static function normalizeMode(string $value): string
    {
        return in_array($value, [self::MODE_OFF, self::MODE_ENTRY, self::MODE_ALL], true) ? $value : self::MODE_ENTRY;
    }

    /**
     * 改行・カンマ区切りのホスト名を配列にする（重複・空要素は除く）
     *
     * @return string[]
     */
    public static function parseHosts(string $value): array
    {
        $hosts = [];
        $parts = preg_split('/[\s,]+/', strtolower($value));
        foreach ($parts === false ? [] : $parts as $host) {
            if ($host !== '' && !in_array($host, $hosts, true)) {
                $hosts[] = $host;
            }
        }
        return $hosts;
    }

    public function apiToken(): string
    {
        return $this->apiToken;
    }

    public function zoneId(): string
    {
        return $this->zoneId;
    }

    public function purgeMode(): string
    {
        return $this->purgeMode;
    }

    /**
     * 自動パージ（Cache-Tag 付与・削除イベントの追随）を行うか
     */
    public function isAutoPurge(): bool
    {
        return $this->purgeMode !== self::MODE_OFF;
    }

    /**
     * エントリー単位の削除だけを送るモードか
     */
    public function isEntryOnly(): bool
    {
        return $this->purgeMode === self::MODE_ENTRY;
    }

    /**
     * @return string[]
     */
    public function hosts(): array
    {
        return $this->hosts;
    }

    public function tagPrefix(): string
    {
        return $this->tagPrefix;
    }

    public function isDryRun(): bool
    {
        return $this->dryRun;
    }

    /**
     * 資格情報が揃っているか（プラグインを動作させる最低条件）
     */
    public function isCredentialed(): bool
    {
        return $this->apiToken !== '' && $this->zoneId !== '';
    }

    private static function readConfig(string $key, string $default = ''): string
    {
        if (!function_exists('config')) {
            return $default;
        }
        return config($key, $default);
    }
}
