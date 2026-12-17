<?php

namespace Acms\Plugins\CloudflareCache\Services\Site;

/**
 * サイト内のブログと、その公開側の URL から、削除の範囲（ホスト名・プレフィックス）を求める
 *
 * - サイト全体: 全ブログのホスト名（重複なし）＋設定の「追加のホスト名」
 * - ブログ単位: ブログのトップの URL のパスが「/」ならホスト名、そうでなければ「ホスト名/パス」のプレフィックス
 *   （同じドメインのサブディレクトリにある子ブログは、ホスト名で消すと他のブログまで消えるため）
 * - プレフィックスは末尾の「/」を付けない。足りずに消し残すより、似た名前のパスまで消すほうを選ぶ
 */
final class SiteMap
{
    /**
     * @var array<int, array{name: string, host: string, path: string}>
     */
    private array $blogs = [];

    /**
     * @param array<int, array{name: string, url: string}> $blogs ブログ ID => 名前・トップの URL
     * @param string[] $extraHosts
     */
    public function __construct(array $blogs, private array $extraHosts = [])
    {
        foreach ($blogs as $blogId => $blog) {
            $host = parse_url($blog['url'], PHP_URL_HOST);
            if (!is_string($host) || $host === '') {
                continue;
            }
            $path = parse_url($blog['url'], PHP_URL_PATH);
            $path = is_string($path) && $path !== '' ? $path : '/';
            $this->blogs[$blogId] = ['name' => $blog['name'], 'host' => strtolower($host), 'path' => $path];
        }
    }

    /**
     * DB のブログの一覧と、本体のリンク生成（acmsLink）から作る
     *
     * @param string[] $extraHosts
     */
    public static function fromDatabase(array $extraHosts): self
    {
        $blogs = [];
        try {
            $sql = \SQL::newSelect('blog');
            $sql->setSelect('blog_id');
            $sql->addSelect('blog_name');
            $sql->setOrder('blog_left', 'ASC');
            $rows = \DB::query($sql->get(dsn()), 'all');
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (!is_array($row) || !is_numeric($row['blog_id'] ?? null)) {
                    continue;
                }
                $blogId = (int) $row['blog_id'];
                $url = acmsLink(['bid' => $blogId], false);
                $name = $row['blog_name'] ?? '';
                if (is_string($url) && $url !== '') {
                    $blogs[$blogId] = ['name' => is_scalar($name) ? (string) $name : '', 'url' => $url];
                }
            }
        } catch (\Throwable $e) {
            // 読めないときはブログなしとして扱う（追加のホスト名だけが対象になる）
        }
        return new self($blogs, $extraHosts);
    }

    /**
     * サイト全体の削除で消すホスト名
     *
     * @return string[]
     */
    public function siteHosts(): array
    {
        $hosts = array_values(array_unique(array_merge(array_column($this->blogs, 'host'), $this->extraHosts)));
        return $hosts;
    }

    public function hostOfBlog(int $blogId): ?string
    {
        return $this->blogs[$blogId]['host'] ?? null;
    }

    /**
     * ブログ単位で消すときの対象
     *
     * @return array{type: 'host'|'prefix', value: string}|null
     */
    public function blogTarget(int $blogId): ?array
    {
        $blog = $this->blogs[$blogId] ?? null;
        if ($blog === null) {
            return null;
        }
        $path = rtrim($blog['path'], '/');
        if ($path === '') {
            return ['type' => 'host', 'value' => $blog['host']];
        }
        return ['type' => 'prefix', 'value' => $blog['host'] . $path];
    }
}
