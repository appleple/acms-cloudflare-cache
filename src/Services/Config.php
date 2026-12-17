<?php

namespace Acms\Plugins\CloudflareCache\Services;

/**
 * プラグイン設定
 *
 * - 秘密情報（API Token・Zone ID）は a-blog cms 設置ディレクトリ直下の .env から読む
 *   （config テーブルに持たせないのは、DB・管理画面・バックアップ書き出しに露出させないため）
 * - それ以外はルートブログの設定画面で保存した値を、どのブログからでも読む（RootConfig）
 */
class Config
{
    public const ENV_API_TOKEN = 'CLOUDFLARE_API_TOKEN';
    public const ENV_ZONE_ID = 'CLOUDFLARE_ZONE_ID';

    public const CONFIG_PURGE_MODE = 'cloudflare_cache_mode';
    public const CONFIG_EXTRA_HOSTS = 'cloudflare_cache_extra_hosts';
    public const CONFIG_TAG_PREFIX = 'cloudflare_cache_tag_prefix';
    public const CONFIG_DRY_RUN = 'cloudflare_cache_dry_run';
    public const CONFIG_HEADER_CONTROL = 'cloudflare_cache_header';
    public const CONFIG_ENTRY_TTL = 'cloudflare_cache_entry_ttl';
    public const CONFIG_DEFAULT_TTL = 'cloudflare_cache_default_ttl';

    /**
     * 自動パージのモード
     *
     * - off   : 自動では何も消さない（Cache-Tag も付けない）。緊急パージのみ
     * - entry : エントリー単位（eid-N）の削除だけを送る。本体の全削除・ブログ単位（bid-N）の削除は伝えない
     * - all   : eid-N・bid-N のタグ削除と、全削除時のサイト全体のホスト名パージを送る
     *
     * 既定は entry（本体の投稿時のキャッシュクリア対象の既定が all のため、all を既定にするとヒット率が下がる）
     */
    public const MODE_OFF = 'off';
    public const MODE_ENTRY = 'entry';
    public const MODE_ALL = 'all';

    /**
     * @var array<string, string> ドメイン => Zone ID（.env の「ドメイン=Zone ID」形式）
     */
    private array $zoneMap = [];

    private string $defaultZoneId = '';

    /**
     * @param string $apiToken Cloudflare API Token（権限は Zone > Cache Purge のみ）
     * @param string $zoneSetting .env の CLOUDFLARE_ZONE_ID（「Zone ID」または「ドメイン=Zone ID,ドメイン=Zone ID」）
     * @param string $purgeMode 自動パージのモード（MODE_OFF / MODE_ENTRY / MODE_ALL）
     * @param string[] $extraHosts ブログの一覧に出ないが、サイト全体の削除で消すホスト名
     * @param string $tagPrefix Cache-Tag の接頭辞（同じゾーンで複数サイトを運用する場合の衝突回避用）
     * @param bool $dryRun API を呼ばずログ出力のみ行うモード
     * @param bool $headerControl キャッシュヘッダーを Cloudflare 向けに書き換えるか
     * @param int|null $entryTtl エントリー詳細ページの CDN TTL（秒）。null なら本体の s-maxage のまま
     * @param int|null $defaultTtl それ以外のページの CDN TTL（秒）。null なら本体の s-maxage のまま
     */
    public function __construct(
        private string $apiToken,
        string $zoneSetting,
        private string $purgeMode = self::MODE_ENTRY,
        private array $extraHosts = [],
        private string $tagPrefix = '',
        private bool $dryRun = false,
        private bool $headerControl = true,
        private ?int $entryTtl = null,
        private ?int $defaultTtl = null
    ) {
        [$this->defaultZoneId, $this->zoneMap] = self::parseZoneSetting($zoneSetting);
    }

    /**
     * .env とルートブログの設定から組み立てる
     *
     * @param (\Closure(string, string): string)|null $reader 設定値を読む関数（テスト用）。null ならルートブログから読む
     */
    public static function createFromEnvironment(?\Closure $reader = null): self
    {
        $read = $reader ?? static function (string $key, string $default): string {
            return RootConfig::read($key, $default);
        };
        return new self(
            trim(env(self::ENV_API_TOKEN)),
            trim(env(self::ENV_ZONE_ID)),
            self::normalizeMode($read(self::CONFIG_PURGE_MODE, self::MODE_ENTRY)),
            self::parseHosts($read(self::CONFIG_EXTRA_HOSTS, '')),
            trim($read(self::CONFIG_TAG_PREFIX, '')),
            $read(self::CONFIG_DRY_RUN, 'off') === 'on',
            $read(self::CONFIG_HEADER_CONTROL, 'on') !== 'off',
            self::parseTtl($read(self::CONFIG_ENTRY_TTL, '')),
            self::parseTtl($read(self::CONFIG_DEFAULT_TTL, ''))
        );
    }

    /**
     * CLOUDFLARE_ZONE_ID を解釈する
     *
     * - 「xxxx」: すべてのホスト名をこのゾーンに送る
     * - 「example.com=xxxx,example.org=yyyy」: ホスト名の末尾が一致するドメイン（最長一致）のゾーンに送る
     *
     * @return array{0: string, 1: array<string, string>} [既定の Zone ID, ドメイン => Zone ID]
     */
    public static function parseZoneSetting(string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            return ['', []];
        }
        if (!str_contains($value, '=')) {
            return [$value, []];
        }
        $map = [];
        foreach (explode(',', $value) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $domain = strtolower(trim($parts[0]));
            $zoneId = trim($parts[1]);
            if ($domain !== '' && $zoneId !== '') {
                $map[$domain] = $zoneId;
            }
        }
        return ['', $map];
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

    /**
     * TTL（秒）の入力値を解釈する。空・数字以外は null（本体の値のまま）
     */
    public static function parseTtl(string $value): ?int
    {
        $value = trim($value);
        if ($value === '' || !ctype_digit($value)) {
            return null;
        }
        return (int) $value;
    }

    public function apiToken(): string
    {
        return $this->apiToken;
    }

    /**
     * ホスト名を送るゾーンの Zone ID。どのゾーンにも当てはまらなければ null
     */
    public function zoneIdForHost(string $host): ?string
    {
        if ($this->defaultZoneId !== '') {
            return $this->defaultZoneId;
        }
        $host = strtolower($host);
        $matched = null;
        $matchedLength = 0;
        foreach ($this->zoneMap as $domain => $zoneId) {
            if (($host === $domain || str_ends_with($host, '.' . $domain)) && strlen($domain) > $matchedLength) {
                $matched = $zoneId;
                $matchedLength = strlen($domain);
            }
        }
        return $matched;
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
    public function extraHosts(): array
    {
        return $this->extraHosts;
    }

    public function tagPrefix(): string
    {
        return $this->tagPrefix;
    }

    public function isDryRun(): bool
    {
        return $this->dryRun;
    }

    public function isHeaderControl(): bool
    {
        return $this->headerControl;
    }

    public function entryTtl(): ?int
    {
        return $this->entryTtl;
    }

    public function defaultTtl(): ?int
    {
        return $this->defaultTtl;
    }

    /**
     * 資格情報が揃っているか（パージを動かす最低条件）
     */
    public function isCredentialed(): bool
    {
        return $this->apiToken !== '' && ($this->defaultZoneId !== '' || $this->zoneMap !== []);
    }

    /**
     * 自動パージ用の Cache-Tag を付けるか（資格情報があり、自動パージがオフでないとき）
     */
    public function shouldTagResponses(): bool
    {
        return $this->isCredentialed() && $this->isAutoPurge();
    }
}
