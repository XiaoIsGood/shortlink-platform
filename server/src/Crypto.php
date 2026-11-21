<?php

declare(strict_types=1);

namespace Shortlink;

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Encryption\Algorithm\ContentEncryption\A256GCM;
use Jose\Component\Encryption\Algorithm\KeyEncryption\RSAOAEP256;
use Jose\Component\Encryption\JWEBuilder;
use Jose\Component\Encryption\JWEDecrypter;
use Jose\Component\Encryption\Serializer\CompactSerializer;
use Jose\Component\KeyManagement\JWKFactory;
use PDO;
use PDOException;

/** 标准 Compact JWE 适配器，业务鉴权仍由 Auth/App 执行。 */
final class Crypto
{
    public const OPERATION_TTL = 86400;
    private const CACHE_PREFIX = 'op-cache-v1.';

    private AlgorithmManager $algorithms;
    private CompactSerializer $serializer;
    private array $keys = [];
    private array $cacheKeys = [];
    private array $digestKeys = [];
    private string $activeKid;
    private string $project;
    private string $environment;
    private string $anonymousCookie;
    private array $allowedOrigins;
    private ?array $responseRequest = null;

    public function __construct(private PDO $pdo, private array $config, private ?\Closure $clock = null)
    {
        $this->algorithms = new AlgorithmManager([new RSAOAEP256(), new A256GCM()]);
        $this->serializer = new CompactSerializer();
        $this->activeKid = (string) ($config['crypto']['active_kid'] ?? '');
        $this->project = (string) ($config['app']['project'] ?? 'shortlink-platform');
        $this->environment = (string) ($config['app']['env'] ?? 'prod');
        $this->anonymousCookie = ($config['app']['cookie_name'] ?? 'shortlink_session') . '_challenge';
        $base = parse_url((string) ($config['app']['base_url'] ?? ''));
        $baseOrigin = is_array($base)
            ? ($base['scheme'] ?? 'https') .
                '://' .
                ($base['host'] ?? '') .
                (isset($base['port']) ? ':' . $base['port'] : '')
            : '';
        $origins = $config['app']['allowed_origins'] ?? [$baseOrigin];
        if (!is_array($origins) || !array_is_list($origins) || $origins === []) {
            throw new \RuntimeException('API 来源白名单配置无效。');
        }
        foreach ($origins as $origin) {
            $parsed = is_string($origin) ? parse_url($origin) : false;
            if (
                !is_string($origin) ||
                !filter_var($origin, FILTER_VALIDATE_URL) ||
                !is_array($parsed) ||
                !in_array($parsed['scheme'] ?? '', ['https', 'http'], true) ||
                !isset($parsed['host']) ||
                str_contains($parsed['host'], '*') ||
                array_diff(array_keys($parsed), ['scheme', 'host', 'port']) ||
                $origin !==
                    $parsed['scheme'] . '://' . $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : '')
            ) {
                throw new \RuntimeException('API 来源白名单必须是完整且不带路径的精确 origin。');
            }
        }
        $this->allowedOrigins = $origins;
        foreach ($config['crypto']['keys'] ?? [] as $kid => $entry) {
            if (!is_string($kid) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $kid) || !is_array($entry)) {
                throw new \RuntimeException('JWE 密钥配置无效。');
            }
            if (isset($entry['not_after']) && (int) $entry['not_after'] < $this->now()) {
                continue;
            }
            $file = $entry['private_key_file'] ?? '';
            if (!is_string($file) || !is_file($file)) {
                throw new \RuntimeException('缺少受保护的 JWE 私钥文件。');
            }
            $realFile = realpath($file);
            foreach (
                [dirname(__DIR__) . '/public', dirname(__DIR__, 2) . '/dist', dirname(__DIR__, 2) . '/public'] as $webRoot
            ) {
                $realRoot = realpath($webRoot);
                if (
                    $realFile &&
                    $realRoot &&
                    str_starts_with(
                        strtolower(str_replace('\\', '/', $realFile)),
                        strtolower(str_replace('\\', '/', $realRoot)) . '/',
                    )
                ) {
                    throw new \RuntimeException('JWE 私钥必须保存在网站公开目录之外。');
                }
            }
            $key = JWKFactory::createFromKeyFile($file, null, ['kid' => $kid, 'use' => 'enc', 'alg' => 'RSA-OAEP-256']);
            if ($key->get('kty') !== 'RSA' || !$key->has('d') || strlen(self::decode64($key->get('n'))) < 256) {
                throw new \RuntimeException('JWE 需要至少 2048 位 RSA 私钥。');
            }
            $this->keys[$kid] = $key;
            $this->cacheKeys[$kid] = hash_hkdf(
                'sha256',
                self::decode64($key->get('d')),
                32,
                'shortlink-operation-cache-v1|' . $this->project . '|' . $this->environment . '|' . $kid,
            );
            $this->digestKeys[$kid] = hash_hkdf(
                'sha256',
                self::decode64($key->get('d')),
                32,
                'shortlink-operation-digest-v1|' . $this->project . '|' . $this->environment . '|' . $kid,
            );
        }
        if (!isset($this->keys[$this->activeKid])) {
            throw new \RuntimeException('缺少当前 JWE 密钥，服务未启用。');
        }
    }

    public function now(): int
    {
        return $this->clock ? ($this->clock)() : time();
    }

    public function initializeSchema(): void
    {
        $suffix =
            $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'
                : '';
        foreach (
            [
                'sl_crypto_challenges (cookie_hash VARCHAR(64) PRIMARY KEY, challenge VARCHAR(64) NOT NULL, csrf_token VARCHAR(64) NOT NULL, expires_at BIGINT NOT NULL)',
                'sl_crypto_nonces (nonce_key VARCHAR(64) PRIMARY KEY, expires_at BIGINT NOT NULL)',
                'sl_crypto_operations (operation_key VARCHAR(64) PRIMARY KEY, digest VARCHAR(64) NOT NULL, state VARCHAR(16) NOT NULL, http_status INTEGER NULL, response_body TEXT NULL, created_at BIGINT NOT NULL)',
            ] as $table
        ) {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS ' . $table . $suffix);
        }
    }

    /** 唯一公开发现端点，不返回身份或业务数据。 */
    public function bootstrap(?array $context): array
    {
        $this->assertOrigin();
        $binding = $this->binding($context, true);
        return [
            'protocol' => 'encrypted-json-v1',
            'version' => 1,
            'project' => $this->project,
            'env' => $this->environment,
            'kid' => $this->activeKid,
            'jwk' => $this->keys[$this->activeKid]->toPublic()->all(),
            'serverTime' => $this->now(),
            'expiresAt' => $this->now() + 300,
            'requestLifetime' => 60,
            'sessionBinding' => $binding['binding'],
            'csrfToken' => $binding['csrf'],
            'limits' => ['envelopeBytes' => 98304, 'payloadBytes' => 65536],
        ];
    }

    /** 在解密、响应密钥校验通过后保留请求，允许元数据错误也返回加密错误。 */
    public function responseRequest(): ?array
    {
        return $this->responseRequest;
    }

    public function decode(string $compact, string $action, ?array $context): array
    {
        $this->responseRequest = null;
        $this->assertOrigin();
        if (
            strlen($compact) > 98304 ||
            substr_count($compact, '.') !== 4 ||
            !preg_match('/^[A-Za-z0-9_.-]+$/D', $compact)
        ) {
            throw new HttpError(400, 'INVALID_ENVELOPE', '请求格式无效，请刷新页面重试。');
        }
        try {
            $jwe = $this->serializer->unserialize($compact);
            $header = $jwe->getSharedProtectedHeader();
            if (
                array_diff(array_keys($header), ['alg', 'enc', 'kid', 'typ']) ||
                ($header['alg'] ?? '') !== 'RSA-OAEP-256' ||
                ($header['enc'] ?? '') !== 'A256GCM' ||
                ($header['typ'] ?? '') !== 'h5-request+jwe' ||
                !is_string($header['kid'] ?? null) ||
                !isset($this->keys[$header['kid']])
            ) {
                throw new \RuntimeException('header');
            }
            if (!new JWEDecrypter($this->algorithms)->decryptUsingKey($jwe, $this->keys[$header['kid']], 0)) {
                throw new \RuntimeException('decryption');
            }
            $payload = $jwe->getPayload();
            if (!is_string($payload) || strlen($payload) > 65536) {
                throw new \RuntimeException('payload');
            }
            $request = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($request) || !is_array($request['data'] ?? null)) {
                throw new \RuntimeException('json');
            }
            $this->responseKey($request);
            if (
                !is_string($request['requestId'] ?? null) ||
                !preg_match('/^[A-Za-z0-9_-]{22,80}$/D', $request['requestId'])
            ) {
                throw new \RuntimeException('id');
            }
            $this->responseRequest = $request;
        } catch (\Throwable $error) {
            throw new HttpError(400, 'INVALID_ENVELOPE', '请求校验失败，请刷新页面重试。');
        }
        if (
            ($request['v'] ?? null) !== 1 ||
            ($request['project'] ?? null) !== $this->project ||
            ($request['env'] ?? null) !== $this->environment ||
            ($request['method'] ?? null) !== 'POST' ||
            ($request['target'] ?? null) !== '/api/' . $action ||
            !preg_match('~^[a-z][a-z0-9-]*(?:/[a-z][a-z0-9-]*)*$~D', $action)
        ) {
            throw new HttpError(400, 'INVALID_AUDIENCE', '请求目标不匹配，请刷新页面重试。');
        }
        $issued = $request['issuedAt'] ?? null;
        $expires = $request['expiresAt'] ?? null;
        $now = $this->now();
        if (
            !is_int($issued) ||
            !is_int($expires) ||
            $expires <= $issued ||
            $expires - $issued > 60 ||
            $issued > $now + 10 ||
            $expires < $now - 10 ||
            $issued < $now - 70
        ) {
            throw new HttpError(400, 'EXPIRED_REQUEST', '请求已过期，请刷新页面后重试。');
        }
        if (
            !is_string($request['operationId'] ?? null) ||
            !preg_match('/^[A-Za-z0-9_-]{22,80}$/D', $request['operationId'])
        ) {
            throw new HttpError(400, 'INVALID_OPERATION', '操作标识无效。');
        }
        $binding = $this->binding($context, false);
        if (
            !is_string($request['sessionBinding'] ?? null) ||
            !hash_equals($binding['binding'], $request['sessionBinding']) ||
            !is_string($request['csrfToken'] ?? null) ||
            !hash_equals($binding['csrf'], $request['csrfToken'])
        ) {
            throw new HttpError(401, 'SESSION_CHANGED', '登录状态已变化，请刷新页面后重试。');
        }
        $nonce = hash(
            'sha256',
            $this->project . '|' . $this->environment . '|' . $binding['binding'] . '|' . $request['requestId'],
        );
        try {
            $this->run('INSERT INTO sl_crypto_nonces(nonce_key,expires_at) VALUES(?,?)', [$nonce, $expires + 10]);
        } catch (PDOException $error) {
            if ($this->duplicate($error)) {
                throw new HttpError(409, 'REPLAYED_REQUEST', '该请求已处理，请刷新查看结果。');
            }
            throw $error;
        }
        $this->run('DELETE FROM sl_crypto_nonces WHERE expires_at<?', [$now - 10]);
        $this->run('DELETE FROM sl_crypto_challenges WHERE expires_at<?', [$now - 10]);
        return $request;
    }

    public function encode(array $request, array $body, int $httpStatus): string
    {
        $key = $this->responseKey($request);
        $payload = json_encode(
            [
                'v' => 1,
                'project' => $this->project,
                'env' => $this->environment,
                'requestId' => $request['requestId'],
                'status' => $httpStatus,
                'issuedAt' => $this->now(),
                'expiresAt' => $this->now() + 60,
                'body' => $body,
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        $jwe = new JWEBuilder($this->algorithms)
            ->create()
            ->withPayload($payload)
            ->withSharedProtectedHeader([
                'alg' => 'RSA-OAEP-256',
                'enc' => 'A256GCM',
                'typ' => 'h5-response+jwe',
                'kid' => $request['responseKey']['kid'],
            ])
            ->addRecipient($key)
            ->build();
        return $this->serializer->serialize($jwe, 0);
    }

    /** 不自动重执 pending 操作，避免进程退出后重复副作用；未知结果可查询。 */
    public function runOperation(array $request, ?array $context, callable $callback): array
    {
        $scope = $context ? 'user:' . $context['user']['id'] : 'anonymous:' . $request['sessionBinding'];
        if ($request['target'] === '/api/operations/status') {
            $id = $request['data']['operationId'] ?? '';
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{22,80}$/D', $id)) {
                throw new HttpError(422, 'INVALID_OPERATION', '操作标识无效。');
            }
            $row = $this->one('SELECT * FROM sl_crypto_operations WHERE operation_key=?', [
                $this->operationKey($scope, $id),
            ]);
            $expired = $row && $this->operationExpired($row);
            return [
                'status' => 200,
                'body' => [
                    'code' => '0000',
                    'message' => '',
                    'data' => $expired
                        ? ['state' => 'expired']
                        : ($row
                            ? [
                                'state' => $row['state'],
                                'status' => (int) $row['http_status'],
                                'body' => $row['state'] === 'complete' ? $this->operationBody($row) : null,
                            ]
                            : ['state' => 'unknown']),
                ],
            ];
        }
        // 普通只读查询仍做 nonce 防重放，不永久复制其查询结果。
        if (
            in_array(
                $request['target'],
                [
                    '/api/auth/me',
                    '/api/links/list',
                    '/api/links/detail',
                    '/api/links/title',
                    '/api/users/list',
                    '/api/logs/list',
                ],
                true,
            )
        ) {
            return $callback();
        }
        $key = $this->operationKey($scope, $request['operationId']);
        $requestDigest = hash(
            'sha256',
            $request['method'] .
                '|' .
                $request['target'] .
                '|' .
                json_encode(
                    self::canonical($request['data']),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                ),
        );
        $digest = $this->protectDigest($requestDigest, $this->activeKid);
        $createdAt = $this->now();
        try {
            $this->run('INSERT INTO sl_crypto_operations(operation_key,digest,state,created_at) VALUES(?,?,?,?)', [
                $key,
                $digest,
                'pending',
                $createdAt,
            ]);
        } catch (PDOException $error) {
            if (!$this->duplicate($error)) {
                throw $error;
            }
            $row = $this->one('SELECT * FROM sl_crypto_operations WHERE operation_key=?', [$key]);
            if (!$row) {
                throw new HttpError(409, 'OPERATION_CONFLICT', '操作标识已用于其他内容。');
            }
            if ($this->operationExpired($row)) {
                throw new HttpError(409, 'OPERATION_EXPIRED', '该操作的确认窗口已结束，请核实当前结果后再发起新操作。');
            }
            if (!$this->operationDigestMatches($row, $requestDigest)) {
                throw new HttpError(409, 'OPERATION_CONFLICT', '操作标识已用于其他内容。');
            }
            if ($row['state'] !== 'complete') {
                throw new HttpError(409, 'OPERATION_PENDING', '上次操作结果待确认，请查询状态，不要重复提交。');
            }
            return [
                'status' => (int) $row['http_status'],
                'body' => $this->operationBody($row),
            ];
        }
        try {
            $result = $callback();
        } catch (HttpError $error) {
            $result = [
                'status' => $error->status,
                'body' => ['code' => $error->businessCode, 'message' => $error->getMessage(), 'data' => null],
            ];
        } catch (\Throwable $error) {
            // 没有业务结果时保留 pending，不记录可能含秘密的异常上下文。
            throw $error;
        }
        if (!is_array($result) || !is_array($result['body'] ?? null) || !is_int($result['status'] ?? null)) {
            throw new \RuntimeException('操作返回格式无效。');
        }
        $this->run('UPDATE sl_crypto_operations SET state=?,http_status=?,response_body=? WHERE operation_key=?', [
            'complete',
            $result['status'],
            $this->sealOperationBody($result['body'], [
                'operation_key' => $key,
                'digest' => $digest,
                'http_status' => $result['status'],
                'created_at' => $createdAt,
            ]),
            $key,
        ]);
        return $result;
    }

    /** 维护任务仅封存尚在幂等窗口内的历史明文，不读取或返回业务正文。 */
    public function protectLegacyOperations(int $limit = 500): int
    {
        $limit = max(1, min(1000, $limit));
        $rows = $this->run(
            "SELECT * FROM sl_crypto_operations WHERE state='complete' AND response_body IS NOT NULL AND response_body NOT LIKE ? AND created_at>? ORDER BY created_at LIMIT " .
                $limit,
            [self::CACHE_PREFIX . '%', $this->now() - self::OPERATION_TTL],
        )->fetchAll(PDO::FETCH_ASSOC);
        $count = 0;
        foreach ($rows as $row) {
            $this->operationBody($row);
            $count++;
        }
        return $count;
    }

    private function operationExpired(array $row): bool
    {
        return (int) $row['created_at'] <= $this->now() - self::OPERATION_TTL;
    }

    private function protectDigest(string $digest, string $kid): string
    {
        return hash_hmac('sha256', $digest, $this->digestKeys[$kid]);
    }

    private function operationDigestMatches(array $row, string $requestDigest): bool
    {
        if (is_string($row['response_body']) && str_starts_with($row['response_body'], self::CACHE_PREFIX)) {
            $kid = explode('.', substr($row['response_body'], strlen(self::CACHE_PREFIX)), 2)[0];
            if (!isset($this->digestKeys[$kid])) {
                throw new HttpError(
                    409,
                    'OPERATION_RESULT_UNAVAILABLE',
                    '上次操作已处理，但结果暂时无法读取，请查询当前状态。',
                );
            }
            return hash_equals($row['digest'], $this->protectDigest($requestDigest, $kid));
        }
        if (
            $row['state'] === 'complete' &&
            is_string($row['response_body']) &&
            str_starts_with(ltrim($row['response_body']), '{')
        ) {
            // 仅升级前未封存的完整JSON结果允许旧SHA，升级时同时HMAC摘要。
            return hash_equals($row['digest'], $requestDigest);
        }
        // pending尚无封存kid，只在保留的私钥环内比对HMAC，不回退到快速SHA。
        foreach (array_keys($this->digestKeys) as $kid) {
            if (hash_equals($row['digest'], $this->protectDigest($requestDigest, $kid))) {
                return true;
            }
        }
        return false;
    }

    private function operationAad(array $row): string
    {
        return json_encode(
            [
                'shortlink-operation-cache-v1',
                $this->project,
                $this->environment,
                (string) $row['operation_key'],
                (string) $row['digest'],
                (int) $row['http_status'],
                (int) $row['created_at'],
            ],
            JSON_THROW_ON_ERROR,
        );
    }

    private function sealOperationBody(array $body, array $row): string
    {
        $plain = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $iv = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt(
            $plain,
            'aes-256-gcm',
            $this->cacheKeys[$this->activeKid],
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $this->operationAad($row),
            16,
        );
        if ($encrypted === false) {
            throw new \RuntimeException('操作结果保护失败。');
        }
        return self::CACHE_PREFIX .
            implode('.', [$this->activeKid, self::encode64($iv), self::encode64($tag), self::encode64($encrypted)]);
    }

    private function operationBody(array $row): array
    {
        try {
            $stored = $row['response_body'];
            if (!is_string($stored) || $stored === '') {
                throw new \RuntimeException('missing result');
            }
            if (str_starts_with($stored, self::CACHE_PREFIX)) {
                $parts = explode('.', substr($stored, strlen(self::CACHE_PREFIX)));
                if (count($parts) !== 4 || !isset($this->cacheKeys[$parts[0]])) {
                    throw new \RuntimeException('unknown cache key');
                }
                [$kid, $nonce, $authTag, $ciphertext] = $parts;
                $iv = self::decode64($nonce);
                $tag = self::decode64($authTag);
                if (strlen($iv) !== 12 || strlen($tag) !== 16) {
                    throw new \RuntimeException('invalid cache');
                }
                $plain = openssl_decrypt(
                    self::decode64($ciphertext),
                    'aes-256-gcm',
                    $this->cacheKeys[$kid],
                    OPENSSL_RAW_DATA,
                    $iv,
                    $tag,
                    $this->operationAad($row),
                );
                if ($plain === false) {
                    throw new \RuntimeException('cache authentication');
                }
            } else {
                // 升级前的缓存只在原24小时窗口内兼容，并立即用当前密钥封存。
                if ($this->operationExpired($row)) {
                    throw new \RuntimeException('expired legacy cache');
                }
                $plain = $stored;
            }
            $body = json_decode($plain, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($body) || !is_string($body['code'] ?? null) || !array_key_exists('data', $body)) {
                throw new \RuntimeException('invalid cached body');
            }
            if (!str_starts_with($stored, self::CACHE_PREFIX)) {
                if (!preg_match('/^[a-f0-9]{64}$/D', $row['digest'])) {
                    throw new \RuntimeException('invalid legacy digest');
                }
                $protected = $row;
                $protected['digest'] = $this->protectDigest($row['digest'], $this->activeKid);
                $this->run(
                    "UPDATE sl_crypto_operations SET digest=?,response_body=? WHERE operation_key=? AND state='complete' AND digest=? AND response_body=?",
                    [
                        $protected['digest'],
                        $this->sealOperationBody($body, $protected),
                        $row['operation_key'],
                        $row['digest'],
                        $stored,
                    ],
                );
            }
            return $body;
        } catch (\Throwable $error) {
            // 保留已完成标记，不能因密文损坏或旧密钥移除而重执副作用。
            throw new HttpError(
                409,
                'OPERATION_RESULT_UNAVAILABLE',
                '上次操作已处理，但结果暂时无法读取，请查询当前状态。',
            );
        }
    }

    private function operationKey(string $scope, string $id): string
    {
        return hash('sha256', $this->project . '|' . $this->environment . '|' . $scope . '|' . $id);
    }

    private function binding(?array $context, bool $create): array
    {
        if ($context) {
            return [
                'binding' => hash('sha256', 'session:' . $context['session']['token_hash']),
                'csrf' => $context['session']['csrf_token'],
            ];
        }
        $cookie = $_COOKIE[$this->anonymousCookie] ?? '';
        if (!is_string($cookie) || !preg_match('/^[a-f0-9]{64}$/D', $cookie)) {
            $cookie = '';
        }
        $hash = hash('sha256', $cookie);
        $row =
            $cookie !== ''
                ? $this->one('SELECT * FROM sl_crypto_challenges WHERE cookie_hash=? AND expires_at>?', [
                    $hash,
                    $this->now(),
                ])
                : null;
        if (!$row && $create) {
            $cookie = bin2hex(random_bytes(32));
            $hash = hash('sha256', $cookie);
            $row = [
                'challenge' => bin2hex(random_bytes(32)),
                'csrf_token' => bin2hex(random_bytes(32)),
                'expires_at' => $this->now() + 300,
            ];
            $this->run(
                'INSERT INTO sl_crypto_challenges(cookie_hash,challenge,csrf_token,expires_at) VALUES(?,?,?,?)',
                [$hash, $row['challenge'], $row['csrf_token'], $row['expires_at']],
            );
            $_COOKIE[$this->anonymousCookie] = $cookie;
            if (PHP_SAPI !== 'cli') {
                setcookie($this->anonymousCookie, $cookie, [
                    'expires' => $row['expires_at'],
                    'path' => '/',
                    'secure' => (bool) ($this->config['app']['secure_cookie'] ?? true),
                    'httponly' => true,
                    'samesite' => 'Strict',
                ]);
            }
        }
        if (!$row) {
            throw new HttpError(401, 'CHALLENGE_EXPIRED', '登录挑战已过期，请刷新页面重试。');
        }
        return ['binding' => $row['challenge'], 'csrf' => $row['csrf_token']];
    }

    private function assertOrigin(): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($origin === null) {
            return;
        }
        if (!is_string($origin) || !in_array($origin, $this->allowedOrigins, true)) {
            throw new HttpError(403, 'INVALID_ORIGIN', '请求来源不允许。');
        }
    }

    private function responseKey(array $request): JWK
    {
        $entry = $request['responseKey'] ?? null;
        $jwk = is_array($entry) ? $entry['jwk'] ?? null : null;
        if (
            !is_array($entry) ||
            !is_string($entry['kid'] ?? null) ||
            !preg_match('/^[A-Za-z0-9_-]{16,80}$/D', $entry['kid']) ||
            !is_array($jwk) ||
            ($jwk['kty'] ?? '') !== 'RSA' ||
            !is_string($jwk['n'] ?? null) ||
            !is_string($jwk['e'] ?? null) ||
            isset($jwk['d']) ||
            strlen(self::decode64($jwk['n'])) < 256 ||
            strlen(self::decode64($jwk['n'])) > 512 ||
            $jwk['e'] !== 'AQAB'
        ) {
            throw new \RuntimeException('响应密钥无效。');
        }
        return new JWK([
            'kty' => 'RSA',
            'n' => $jwk['n'],
            'e' => $jwk['e'],
            'use' => 'enc',
            'alg' => 'RSA-OAEP-256',
            'kid' => $entry['kid'],
        ]);
    }

    private static function decode64(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }

    private static function encode64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function canonical(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$entry) {
            if (is_array($entry)) {
                $entry = self::canonical($entry);
            }
        }
        return $value;
    }

    private function duplicate(PDOException $error): bool
    {
        return in_array((string) $error->getCode(), ['23000', '23505'], true);
    }

    private function run(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function one(string $sql, array $params = []): ?array
    {
        return $this->run($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
