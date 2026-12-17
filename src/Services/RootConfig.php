<?php

namespace Acms\Plugins\CloudflareCache\Services;

/**
 * ルートブログのブログ単位のコンフィグから、このプラグインの設定を読む
 *
 * 本体の config() は「今のブログ」の設定を、コンフィグセットを通して読む。そのため
 * - 子ブログではルートブログで保存した値が読めない（コンフィグは親から引き継がれない）
 * - コンフィグセットを使っているブログでは、ブログ単位で保存した値が読まれない
 * という問題がある。このプラグインの設定はサイトで 1 か所（ルートブログ）と決めているので、
 * config テーブルのルートブログの行（ルール・モジュール・コンフィグセットなし）を直接読む。
 *
 * 1 リクエストにつき 1 回だけ読み、結果を持っておく。
 */
class RootConfig
{
    /**
     * @var array<string, string>|null
     */
    private static ?array $values = null;

    public static function read(string $key, string $default = ''): string
    {
        $values = self::load();
        return array_key_exists($key, $values) ? $values[$key] : $default;
    }

    /**
     * テストや設定の保存直後に読み直すとき用
     */
    public static function reset(): void
    {
        self::$values = null;
    }

    /**
     * @return array<string, string>
     */
    private static function load(): array
    {
        if (self::$values !== null) {
            return self::$values;
        }
        self::$values = [];
        if (!defined('RBID') || !class_exists('SQL') || !class_exists('DB') || !function_exists('dsn')) {
            return self::$values;
        }
        try {
            $sql = \SQL::newSelect('config');
            $sql->setSelect('config_key');
            $sql->addSelect('config_value');
            $sql->addWhereOpr('config_blog_id', RBID);
            $sql->addWhereOpr('config_rule_id', null);
            $sql->addWhereOpr('config_module_id', null);
            $sql->addWhereOpr('config_set_id', null);
            $sql->addWhereOpr('config_key', 'cloudflare_cache_%', 'LIKE');
            $sql->setOrder('config_sort', 'ASC');
            $rows = \DB::query($sql->get(dsn()), 'all');
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    // 複数の値を持つキーは先頭（config_sort が最小）の値だけを使う
                    if (is_array($row) && is_string($row['config_key'] ?? null) && !array_key_exists($row['config_key'], self::$values)) {
                        $value = $row['config_value'] ?? '';
                        self::$values[$row['config_key']] = is_scalar($value) ? (string) $value : '';
                    }
                }
            }
        } catch (\Throwable $e) {
            // 読めないときは既定値で動く
        }
        return self::$values;
    }
}
