<?php

namespace Acms\Plugins\CloudflareCache\Services\Purge;

/**
 * Cloudflare API（POST /zones/{zone_id}/purge_cache）でキャッシュを削除するクライアント
 *
 * - 認証は API Token（Bearer）。権限は Zone > Cache Purge のみを想定
 * - 結果はログに残す（成功は info、失敗は warning）。API Token はログに出さない
 *   成功を info にしているのは、更新の多いサイトで監査ログが埋もれないようにするため（スタンダードエディションでは info は保存されない）。
 *   失敗は warning で残し、設定画面の「未反映のパージ」でも知らせる
 * - 例外は外へ投げず、失敗は PurgeResult で返す（シャットダウン中・画面表示中に呼ばれるため）
 */
class CloudflareApiClient implements PurgeClientInterface
{
    public const ENDPOINT = 'https://api.cloudflare.com/client/v4/zones/%s/purge_cache';

    private const TIMEOUT_SECONDS = 10;

    /**
     * @var callable(string, array<int, string>, string): array{0: int, 1: string}
     */
    private $transport;

    /**
     * @param callable(string, array<int, string>, string): array{0: int, 1: string}|null $transport
     *   テスト用。URL・ヘッダー・本文を受け取り [HTTP ステータス, 応答本文] を返す。通常は null（curl）
     */
    public function __construct(
        private string $apiToken,
        private string $zoneId,
        ?callable $transport = null
    ) {
        $this->transport = $transport ?? [$this, 'sendWithCurl'];
    }

    public function purgeTags(array $tags): PurgeResult
    {
        return $this->purge('tags', $tags);
    }

    public function purgeHosts(array $hosts): PurgeResult
    {
        return $this->purge('hosts', $hosts);
    }

    public function purgePrefixes(array $prefixes): PurgeResult
    {
        return $this->purge('prefixes', $prefixes);
    }

    public function purgeUrls(array $urls): PurgeResult
    {
        return $this->purge('files', $urls);
    }

    /**
     * @param 'tags'|'hosts'|'prefixes'|'files' $kind
     * @param string[] $items
     */
    private function purge(string $kind, array $items): PurgeResult
    {
        $items = array_values(array_unique(array_filter($items, static fn (string $item): bool => $item !== '')));
        if ($items === []) {
            return PurgeResult::ok(0);
        }
        if (count($items) > self::MAX_ITEMS_PER_REQUEST) {
            return $this->fail($kind, $items, PurgeResult::failure(0, '1 回に指定できるのは ' . self::MAX_ITEMS_PER_REQUEST . ' 件までです'));
        }
        try {
            $body = json_encode([$kind => $items], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            [$status, $response] = ($this->transport)(
                sprintf(self::ENDPOINT, rawurlencode($this->zoneId)),
                [
                    'Authorization: Bearer ' . $this->apiToken,
                    'Content-Type: application/json',
                ],
                $body
            );
        } catch (\Throwable $e) {
            return $this->fail($kind, $items, PurgeResult::failure(0, $e->getMessage()));
        }

        $result = $this->parseResponse($status, $response);
        if (!$result->success) {
            return $this->fail($kind, $items, $result);
        }
        $this->log('info', 'Cloudflare Cache: キャッシュの削除を依頼しました', ['kind' => $kind, 'items' => $items]);
        return $result;
    }

    /**
     * Cloudflare API の応答を解釈する
     */
    public function parseResponse(int $status, string $response): PurgeResult
    {
        $json = json_decode($response, true);
        $success = is_array($json) && ($json['success'] ?? false) === true;
        if ($status >= 200 && $status < 300 && $success) {
            return PurgeResult::ok($status);
        }
        $messages = [];
        if (is_array($json) && is_array($json['errors'] ?? null)) {
            foreach ($json['errors'] as $error) {
                if (is_array($error)) {
                    $code = $error['code'] ?? '';
                    $message = $error['message'] ?? '';
                    $messages[] = trim((is_scalar($code) ? (string) $code : '') . ' ' . (is_scalar($message) ? (string) $message : ''));
                }
            }
        }
        if ($messages === []) {
            $messages[] = $status === 0 ? '接続できませんでした' : 'HTTP ' . $status;
        }
        return PurgeResult::failure($status, implode(' / ', $messages));
    }

    /**
     * @param string[] $items
     */
    private function fail(string $kind, array $items, PurgeResult $result): PurgeResult
    {
        $this->log('warning', 'Cloudflare Cache: キャッシュの削除に失敗しました', [
            'kind' => $kind,
            'items' => $items,
            'status' => $result->status,
            'message' => $result->message,
        ]);
        return $result;
    }

    /**
     * @param array<int, string> $headers
     * @return array{0: int, 1: string}
     */
    public function sendWithCurl(string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return [0, ''];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_SECONDS,
        ]);
        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        // curl_close() は PHP 8.0 以降何もせず、8.5 で非推奨のため呼ばない（ハンドルはスコープを抜けると解放される）
        if (!is_string($response)) {
            throw new \RuntimeException($error !== '' ? $error : 'Cloudflare API に接続できませんでした');
        }
        return [$status, $response];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context): void
    {
        if (!class_exists('AcmsLogger')) {
            return;
        }
        if ($level === 'warning') {
            \AcmsLogger::warning($message, $context);
            return;
        }
        \AcmsLogger::info($message, $context);
    }
}
