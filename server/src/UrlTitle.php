<?php

declare(strict_types=1);

namespace Shortlink;

/** 受限的公开网页标题读取器，不连接私网、继承代理或自动跟随重定向。 */
final class UrlTitle
{
    private const MAX_BYTES = 262144;
    private const MAX_REDIRECTS = 3;

    public function fetch(string $url): string
    {
        if (!function_exists('curl_init') || !class_exists(\DOMDocument::class)) {
            throw new HttpError(503, 'TITLE_UNAVAILABLE', '当前环境暂不支持自动获取标题，请手动填写。');
        }
        $deadline = microtime(true) + 8;
        for ($redirect = 0; $redirect <= self::MAX_REDIRECTS; $redirect++) {
            $target = self::inspectUrl($url);
            $addresses = $this->resolvePublicAddresses($target['host']);
            $remaining = (int) (($deadline - microtime(true)) * 1000);
            if ($remaining <= 0) {
                throw new HttpError(422, 'TITLE_TIMEOUT', '获取标题超时，请稍后重试或手动填写。');
            }
            $response = $this->request($target, $addresses[0], $remaining);
            if (in_array($response['status'], [301, 302, 303, 307, 308], true)) {
                if ($redirect === self::MAX_REDIRECTS || $response['location'] === '') {
                    throw new HttpError(
                        422,
                        'TITLE_REDIRECT_LIMIT',
                        '目标网页跳转过多或跳转地址无效，请手动填写标题。',
                    );
                }
                $url = self::redirectUrl($target['url'], $response['location']);
                continue;
            }
            if ($response['status'] < 200 || $response['status'] >= 300) {
                throw new HttpError(422, 'TITLE_FETCH_FAILED', '目标网页暂时无法读取，请手动填写标题。');
            }
            if (!preg_match('~^(?:text/html|application/xhtml\+xml)(?:\s*;|$)~i', $response['contentType'])) {
                throw new HttpError(422, 'TITLE_NOT_HTML', '目标不是可读取标题的网页，请手动填写标题。');
            }
            return self::extractTitle($response['body'], $response['contentType']);
        }
        throw new HttpError(422, 'TITLE_FETCH_FAILED', '未能读取网页标题，请手动填写。');
    }

    /** 将 URL 规范为唯一 authority，防止 cURL 与业务校验解释不一致。 */
    public static function inspectUrl(string $url): array
    {
        if (strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw self::invalidUrl();
        }
        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            throw self::invalidUrl();
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower(rtrim(trim($parts['host'] ?? '', '[]'), '.'));
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if (!in_array($scheme, ['http', 'https'], true) || $port !== ($scheme === 'https' ? 443 : 80) || $host === '') {
            throw self::invalidUrl();
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!self::isPublicAddress($host)) {
                throw self::blockedUrl();
            }
        } elseif (
            !str_contains($host, '.') ||
            !preg_match(
                '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',
                $host,
            ) ||
            preg_match('/\.(?:localhost|local|internal|home|lan|test|invalid|example|onion)$/D', $host)
        ) {
            throw self::blockedUrl();
        }
        $authority = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $path = $parts['path'] ?? '/';
        if ($path === '') {
            $path = '/';
        }
        $normalized = $scheme . '://' . $authority . $path;
        if (isset($parts['query'])) {
            $normalized .= '?' . $parts['query'];
        }
        return [
            'url' => $normalized,
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
        ];
    }

    public static function isPublicAddress(string $address): bool
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 4) {
            $ranges = [
                '0.0.0.0/8',
                '10.0.0.0/8',
                '100.64.0.0/10',
                '127.0.0.0/8',
                '169.254.0.0/16',
                '172.16.0.0/12',
                '192.0.0.0/24',
                '192.0.2.0/24',
                '192.88.99.0/24',
                '192.168.0.0/16',
                '198.18.0.0/15',
                '198.51.100.0/24',
                '203.0.113.0/24',
                '224.0.0.0/4',
                '240.0.0.0/4',
            ];
        } else {
            if (!self::inRange($packed, '2000::/3')) {
                return false;
            }
            $ranges = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];
        }
        foreach ($ranges as $range) {
            if (self::inRange($packed, $range)) {
                return false;
            }
        }
        return true;
    }

    private static function inRange(string $address, string $range): bool
    {
        [$network, $bits] = explode('/', $range);
        $packed = inet_pton($network);
        if ($packed === false || strlen($packed) !== strlen($address)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($address, 0, $bytes) !== substr($packed, 0, $bytes)) {
            return false;
        }
        return $bits % 8 === 0 || ((ord($address[$bytes]) ^ ord($packed[$bytes])) & (255 << (8 - ($bits % 8)))) === 0;
    }

    private function resolvePublicAddresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($records ?: [] as $record) {
            $address = $record['ip'] ?? ($record['ipv6'] ?? null);
            if ($address === null) {
                continue;
            }
            // 混合公私网 DNS 同样拒绝；每一次重定向都重新解析并检查。
            if (!self::isPublicAddress($address)) {
                throw self::blockedUrl();
            }
            $addresses[] = $address;
        }
        if ($addresses === []) {
            throw new HttpError(422, 'TITLE_DNS_FAILED', '目标域名暂时无法解析，请手动填写标题。');
        }
        // IPv4 优先，避免仅配置 IPv4 的服务器无谓等待 IPv6 超时。
        usort($addresses, fn ($left, $right) => strlen(inet_pton($left)) <=> strlen(inet_pton($right)));
        return array_values(array_unique($addresses));
    }

    private function request(array $target, string $address, int $remaining): array
    {
        $body = '';
        $headers = [];
        $headerBytes = 0;
        $oversized = false;
        $handle = curl_init($target['url']);
        if ($handle === false) {
            throw new HttpError(503, 'TITLE_UNAVAILABLE', '自动获取标题暂时不可用，请手动填写。');
        }
        try {
            $pinned = str_contains($address, ':') ? '[' . $address . ']' : $address;
            curl_setopt_array($handle, [
                CURLOPT_HTTPGET => true,
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_PROXY => '',
                CURLOPT_NOPROXY => '*',
                CURLOPT_CONNECTTIMEOUT_MS => min(2000, $remaining),
                CURLOPT_TIMEOUT_MS => min(5000, $remaining),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_ENCODING => '',
                CURLOPT_HTTPHEADER => [
                    'Accept: text/html,application/xhtml+xml',
                    'Accept-Language: zh-CN,zh;q=0.9,en;q=0.6',
                ],
                CURLOPT_USERAGENT => 'ShortlinkTitle/1.0',
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$oversized): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                        $oversized = true;
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (
                    &$headers,
                    &$headerBytes,
                    &$oversized,
                ): int {
                    $headerBytes += strlen($line);
                    if ($headerBytes > 16384) {
                        $oversized = true;
                        return 0;
                    }
                    if (preg_match('~^HTTP/\S+\s+\d+~i', $line)) {
                        $headers = [];
                    } elseif (str_contains($line, ':')) {
                        [$name, $value] = explode(':', $line, 2);
                        $headers[strtolower(trim($name))] = trim($value);
                    }
                    return strlen($line);
                },
            ]);
            if (!filter_var($target['host'], FILTER_VALIDATE_IP)) {
                curl_setopt($handle, CURLOPT_RESOLVE, [$target['host'] . ':' . $target['port'] . ':' . $pinned]);
            }
            $ok = curl_exec($handle);
            if ($oversized) {
                throw new HttpError(422, 'TITLE_PAGE_TOO_LARGE', '网页内容过大，请手动填写标题。');
            }
            if ($ok === false) {
                throw new HttpError(
                    422,
                    curl_errno($handle) === CURLE_OPERATION_TIMEDOUT ? 'TITLE_TIMEOUT' : 'TITLE_FETCH_FAILED',
                    '未能读取目标网页，请稍后重试或手动填写标题。',
                );
            }
            $connected = (string) curl_getinfo($handle, CURLINFO_PRIMARY_IP);
            if (inet_pton($connected) !== inet_pton($address) || !self::isPublicAddress($connected)) {
                throw self::blockedUrl();
            }
            return [
                'status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                'body' => $body,
                'contentType' => $headers['content-type'] ?? '',
                'location' => $headers['location'] ?? '',
            ];
        } finally {
            curl_close($handle);
        }
    }

    public static function redirectUrl(string $base, string $location): string
    {
        if ($location === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $location)) {
            throw self::invalidUrl();
        }
        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $location)) {
            return self::inspectUrl($location)['url'];
        }
        $parts = parse_url($base);
        if (str_starts_with($location, '//')) {
            return self::inspectUrl($parts['scheme'] . ':' . $location)['url'];
        }
        $authority = $parts['scheme'] . '://' . $parts['host'];
        $relative = parse_url($location);
        if ($relative === false) {
            throw self::invalidUrl();
        }
        $path = $relative['path'] ?? '';
        if ($path === '') {
            $path = $parts['path'] ?? '/';
        } elseif (!str_starts_with($path, '/')) {
            $basePath = $parts['path'] ?? '/';
            $path = substr($basePath, 0, (int) strrpos($basePath, '/') + 1) . $path;
        }
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        $path = implode('/', $segments);
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }
        $query = isset($relative['query'])
            ? '?' . $relative['query']
            : (isset($parts['query']) && !isset($relative['path'])
                ? '?' . $parts['query']
                : '');
        return self::inspectUrl($authority . $path . $query)['url'];
    }

    public static function extractTitle(string $body, string $contentType): string
    {
        $charset = null;
        if (preg_match('/charset\s*=\s*["\']?([^\s;"\'>]+)/i', $contentType, $match)) {
            $charset = $match[1];
        } elseif (preg_match('/<meta\b[^>]*charset\s*=\s*["\']?([^\s;"\'>]+)/i', substr($body, 0, 8192), $match)) {
            $charset = $match[1];
        }
        try {
            if ($charset !== null && strcasecmp($charset, 'utf-8') !== 0) {
                $body = mb_convert_encoding($body, 'UTF-8', $charset);
            } elseif (!mb_check_encoding($body, 'UTF-8')) {
                $detected = mb_detect_encoding($body, ['GB18030', 'BIG-5', 'Windows-1252'], true);
                $body = mb_convert_encoding($body, 'UTF-8', $detected ?: 'Windows-1252');
            }
            if (!mb_check_encoding($body, 'UTF-8')) {
                $body = mb_convert_encoding($body, 'UTF-8', 'UTF-8');
            }
        } catch (\ValueError $error) {
            throw new HttpError(422, 'TITLE_ENCODING_FAILED', '网页编码暂时无法识别，请手动填写标题。');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            // 已转换到 UTF-8 后移除旧声明，避免 libxml 再次按原字符集解码。
            $body =
                preg_replace_callback(
                    '/<meta\b[^>]*>/i',
                    static fn ($match) => preg_match('/charset\s*=/i', $match[0]) ? '' : $match[0],
                    $body,
                ) ?? $body;
            $document = new \DOMDocument();
            $document->loadHTML('<?xml encoding="UTF-8">' . $body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $node = $document->getElementsByTagName('title')->item(0);
            if (!$node) {
                throw new HttpError(422, 'TITLE_NOT_FOUND', '网页未提供标题，请手动填写。');
            }
            $title = trim(preg_replace('/[\p{Z}\s\x{0000}-\x{001F}\x{007F}]+/u', ' ', $node->textContent) ?? '');
            if ($title === '') {
                throw new HttpError(422, 'TITLE_NOT_FOUND', '网页未提供标题，请手动填写。');
            }
            return mb_strcut($title, 0, 500, 'UTF-8');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function invalidUrl(): HttpError
    {
        return new HttpError(422, 'TITLE_INVALID_URL', '请使用不含账号密码的公开 http 或 https 网址，且采用默认端口。');
    }

    private static function blockedUrl(): HttpError
    {
        return new HttpError(422, 'TITLE_URL_BLOCKED', '此网址不支持自动读取标题，请手动填写。');
    }
}
