<?php

namespace Acms\Plugins\CloudflareCache\Services;

use Acms\Plugins\CloudflareCache\Services\Purge\CloudflareApiClient;
use Acms\Plugins\CloudflareCache\Services\Purge\DryRunPurgeClient;
use Acms\Plugins\CloudflareCache\Services\Purge\FailureNotice;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeClientInterface;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeGateway;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeQueue;
use Acms\Plugins\CloudflareCache\Services\Site\SiteMap;

/**
 * ServiceProvider・POST モジュール・設定画面で共通に使う部品の組み立て
 *
 * SiteMap（ブログの一覧と URL）は DB を読むため、必要になったときに 1 リクエスト 1 回だけ作る。
 */
final class Plugin
{
    private static ?Config $config = null;

    private static ?SiteMap $siteMap = null;

    public static function config(): Config
    {
        return self::$config ??= Config::createFromEnvironment();
    }

    public static function siteMap(): SiteMap
    {
        return self::$siteMap ??= SiteMap::fromDatabase(self::config()->extraHosts());
    }

    public static function gateway(Config $config): PurgeGateway
    {
        return new PurgeGateway($config, static function (string $zoneId) use ($config): PurgeClientInterface {
            if ($config->isDryRun()) {
                return new DryRunPurgeClient();
            }
            return new CloudflareApiClient($config->apiToken(), $zoneId);
        });
    }

    public static function queue(Config $config): PurgeQueue
    {
        return new PurgeQueue(
            $config,
            self::gateway($config),
            FailureNotice::createDefault(),
            static fn (string $tag): ?string => self::hostOfTag($tag),
            static fn (): array => self::siteMap()->siteHosts(),
            static fn (int $entryId): string => self::entryUrl($entryId)
        );
    }

    /**
     * 本体のタグ（bid-N / eid-N）が付いたページのホスト名（送り先のゾーンを決めるため）
     */
    public static function hostOfTag(string $tag): ?string
    {
        if (preg_match('/^(bid|eid)-(\d+)$/', $tag, $m) !== 1) {
            return null;
        }
        $blogId = (int) $m[2];
        if ($m[1] === 'eid') {
            if (!class_exists('ACMS_RAM')) {
                return null;
            }
            $blogId = \ACMS_RAM::entryBlog($blogId);
        }
        return self::siteMap()->hostOfBlog($blogId);
    }

    /**
     * エントリーの公開側 URL（429 時の URL パージ用）。求められないときは空文字
     */
    public static function entryUrl(int $entryId): string
    {
        try {
            if (!function_exists('acmsLink') || !class_exists('ACMS_RAM')) {
                return '';
            }
            $blogId = \ACMS_RAM::entryBlog($entryId);
            if ($blogId === 0) {
                return '';
            }
            $categoryId = \ACMS_RAM::entryCategory($entryId);
            $url = acmsLink([
                'bid' => $blogId,
                'cid' => $categoryId !== null && $categoryId > 0 ? $categoryId : null,
                'eid' => $entryId,
                'sid' => null,
            ], false);
            return is_string($url) ? $url : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * テスト用
     */
    public static function reset(): void
    {
        self::$config = null;
        self::$siteMap = null;
        RootConfig::reset();
    }
}
