<?php

declare(strict_types=1);
require dirname(__DIR__) . '/vendor/autoload.php';

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Encryption\Algorithm\ContentEncryption\A256GCM;
use Jose\Component\Encryption\Algorithm\KeyEncryption\RSAOAEP256;
use Jose\Component\Encryption\JWEBuilder;
use Jose\Component\Encryption\JWEDecrypter;
use Jose\Component\Encryption\Serializer\CompactSerializer;
use Jose\Component\KeyManagement\JWKFactory;
use Shortlink\Crypto;
use Shortlink\HttpError;

function check(bool $condition, string $name): void
{
    if (!$condition) {
        throw new RuntimeException('FAILED ' . $name);
    }
}
function rejects(callable $callback, string $code): void
{
    try {
        $callback();
    } catch (HttpError $error) {
        check($error->businessCode === $code, $code);
        return;
    }
    throw new RuntimeException('Expected rejection ' . $code);
}
$directory = dirname(__DIR__, 2) . '/work/crypto-test';
if (!is_dir($directory)) {
    mkdir($directory, 0700, true);
}
$private = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($private, $pem);
file_put_contents($directory . '/test-key.pem', $pem);
chmod($directory . '/test-key.pem', 0600);
$now = time();
$clock = static function () use (&$now): int {
    return $now;
};
$pdo = new PDO('sqlite:' . $directory . '/test-' . bin2hex(random_bytes(5)) . '.sqlite', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$config = [
    'app' => [
        'project' => 'shortlink-platform',
        'env' => 'test',
        'base_url' => 'http://127.0.0.1:18860',
        'secure_cookie' => false,
    ],
    'crypto' => [
        'active_kid' => 'test-key',
        'keys' => ['test-key' => ['private_key_file' => $directory . '/test-key.pem']],
    ],
];
$crypto = new Crypto($pdo, $config, $clock);
$crypto->initializeSchema();
$bootstrap = $crypto->bootstrap(null);
$clientKey = JWKFactory::createRSAKey(2048);
$algorithms = new AlgorithmManager([new RSAOAEP256(), new A256GCM()]);
$serializer = new CompactSerializer();
$envelope = static function (array $changes = []) use ($bootstrap, $clientKey, &$now): array {
    return array_replace(
        [
            'v' => 1,
            'project' => 'shortlink-platform',
            'env' => 'test',
            'method' => 'POST',
            'target' => '/api/links/create',
            'issuedAt' => $now,
            'expiresAt' => $now + 60,
            'requestId' => bin2hex(random_bytes(16)),
            'operationId' => bin2hex(random_bytes(16)),
            'sessionBinding' => $bootstrap['sessionBinding'],
            'csrfToken' => $bootstrap['csrfToken'],
            'responseKey' => ['kid' => 'client-response-key', 'jwk' => $clientKey->toPublic()->all()],
            'data' => ['title' => '中文🚀', 'targetUrl' => 'https://example.com'],
        ],
        $changes,
    );
};
$encrypt = static function (array $request, array $headerChanges = []) use (
    $algorithms,
    $serializer,
    $bootstrap,
): string {
    $jwe = new JWEBuilder($algorithms)
        ->create()
        ->withPayload(json_encode($request, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
        ->withSharedProtectedHeader(
            array_replace(
                ['alg' => 'RSA-OAEP-256', 'enc' => 'A256GCM', 'kid' => $bootstrap['kid'], 'typ' => 'h5-request+jwe'],
                $headerChanges,
            ),
        )
        ->addRecipient(new JWK($bootstrap['jwk']))
        ->build();
    return $serializer->serialize($jwe, 0);
};
$request = $envelope();
$compact = $encrypt($request);
$decoded = $crypto->decode($compact, 'links/create', null);
check($decoded['data']['title'] === '中文🚀', 'utf8 request');
$response = $crypto->encode($decoded, ['code' => '0000', 'message' => '成功', 'data' => ['title' => '中文🚀']], 200);
$jwe = $serializer->unserialize($response);
check(new JWEDecrypter($algorithms)->decryptUsingKey($jwe, $clientKey, 0), 'response decryption');
$responsePayload = json_decode($jwe->getPayload(), true);
check(
    $responsePayload['requestId'] === $request['requestId'] && $responsePayload['body']['data']['title'] === '中文🚀',
    'response binding',
);
rejects(fn () => $crypto->decode($compact, 'links/create', null), 'REPLAYED_REQUEST');
rejects(fn () => $crypto->decode($encrypt($envelope(['project' => 'other'])), 'links/create', null), 'INVALID_AUDIENCE');
rejects(fn () => $crypto->decode($encrypt($envelope(['env' => 'prod'])), 'links/create', null), 'INVALID_AUDIENCE');
rejects(fn () => $crypto->decode($encrypt($envelope()), 'users/create', null), 'INVALID_AUDIENCE');
rejects(
    fn () => $crypto->decode(
        $encrypt($envelope(['issuedAt' => $now - 120, 'expiresAt' => $now - 60])),
        'links/create',
        null,
    ),
    'EXPIRED_REQUEST',
);
rejects(
    fn () => $crypto->decode($encrypt($envelope(['expiresAt' => $now + 61])), 'links/create', null),
    'EXPIRED_REQUEST',
);
rejects(
    fn () => $crypto->decode($encrypt($envelope(['sessionBinding' => str_repeat('0', 64)])), 'links/create', null),
    'SESSION_CHANGED',
);
rejects(
    fn () => $crypto->decode($encrypt($envelope(['csrfToken' => str_repeat('0', 64)])), 'links/create', null),
    'SESSION_CHANGED',
);
rejects(fn () => $crypto->decode($encrypt($envelope(), ['typ' => 'other']), 'links/create', null), 'INVALID_ENVELOPE');
rejects(fn () => $crypto->decode('{"data":{}}', 'links/create', null), 'INVALID_ENVELOPE');
$parts = explode('.', $encrypt($envelope()));
$parts[3][0] = $parts[3][0] === 'A' ? 'B' : 'A';
rejects(fn () => $crypto->decode(implode('.', $parts), 'links/create', null), 'INVALID_ENVELOPE');
$calls = 0;
$callback = static function () use (&$calls): array {
    $calls++;
    return ['status' => 200, 'body' => ['code' => '0000', 'message' => '', 'data' => ['id' => 42]]];
};
$op = $envelope();
$first = $crypto->runOperation($op, null, $callback);
$second = $crypto->runOperation($op, null, $callback);
check($calls === 1 && $first === $second, 'idempotent result');
$operationKey = static fn (array $request): string => hash(
    'sha256',
    'shortlink-platform|test|anonymous:' . $request['sessionBinding'] . '|' . $request['operationId'],
);
$readOperation = static function (array $request) use ($pdo, $operationKey): array {
    $statement = $pdo->prepare('SELECT * FROM sl_crypto_operations WHERE operation_key=?');
    $statement->execute([$operationKey($request)]);
    return $statement->fetch(PDO::FETCH_ASSOC);
};
check(str_starts_with($readOperation($op)['response_body'], 'op-cache-v1.'), 'idempotent result sealed');
$oldDigest = hash(
    'sha256',
    'POST|/api/links/create|' .
        json_encode(
            ['targetUrl' => 'https://example.com', 'title' => '中文🚀'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ),
);
check($readOperation($op)['digest'] !== $oldDigest, 'request secrets not stored as fast unkeyed digest');

// 登录CSRF和下载凭证仍支持幂等读取，但不会再作为明文写进缓存表。
foreach (['/api/auth/login' => 'csrfToken', '/api/links/export' => 'downloadToken'] as $target => $field) {
    $credential = bin2hex(random_bytes(32));
    $sensitive = $envelope(['target' => $target]);
    $sensitiveResult = [
        'status' => 200,
        'body' => ['code' => '0000', 'message' => '', 'data' => [$field => $credential]],
    ];
    $returned = $crypto->runOperation($sensitive, null, static fn () => $sensitiveResult);
    check($returned === $sensitiveResult, 'sensitive first result preserved');
    $stored = $readOperation($sensitive)['response_body'];
    check(!str_contains($stored, $credential) && !str_contains($stored, $field), 'sensitive result not plaintext');
    $returned = $crypto->runOperation($sensitive, null, static fn () => throw new RuntimeException('must not repeat'));
    check($returned === $sensitiveResult, 'sensitive retry preserved');
    $status = $crypto->runOperation(
        $envelope(['target' => '/api/operations/status', 'data' => ['operationId' => $sensitive['operationId']]]),
        null,
        static fn () => throw new RuntimeException('status callback must not run'),
    );
    check($status['body']['data']['body'] === $sensitiveResult['body'], 'sealed operation status decoded');
}

// AES-GCM同时验证缓存正文与行身份；损坏不能导致副作用重试。
$protected = $envelope();
$crypto->runOperation($protected, null, $callback);
$protectedRow = $readOperation($protected);
$parts = explode('.', $protectedRow['response_body']);
$parts[3][0] = $parts[3][0] === 'A' ? 'B' : 'A';
$alter = $pdo->prepare('UPDATE sl_crypto_operations SET response_body=? WHERE operation_key=?');
$alter->execute([implode('.', $parts), $operationKey($protected)]);
$beforeCalls = $calls;
rejects(fn () => $crypto->runOperation($protected, null, $callback), 'OPERATION_RESULT_UNAVAILABLE');
check($calls === $beforeCalls, 'tampered cached result never repeats mutation');
$alter->execute([$protectedRow['response_body'], $operationKey($protected)]);
$metadataAlter = $pdo->prepare('UPDATE sl_crypto_operations SET http_status=201 WHERE operation_key=?');
$metadataAlter->execute([$operationKey($protected)]);
rejects(fn () => $crypto->runOperation($protected, null, $callback), 'OPERATION_RESULT_UNAVAILABLE');
$pdo->prepare('UPDATE sl_crypto_operations SET http_status=200 WHERE operation_key=?')->execute([
    $operationKey($protected),
]);

// 上一版本的明文只在原窗口内兼容，维护入口分批封存而不把结果输出。
$legacy = $envelope();
$legacyResult = $crypto->runOperation($legacy, null, $callback);
$legacyPlain = json_encode($legacyResult['body'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
$legacyUpdate = $pdo->prepare('UPDATE sl_crypto_operations SET digest=?,response_body=? WHERE operation_key=?');
$legacyUpdate->execute([$oldDigest, $legacyPlain, $operationKey($legacy)]);
check($crypto->protectLegacyOperations(1) === 1, 'legacy result protected in bounded batch');
check(str_starts_with($readOperation($legacy)['response_body'], 'op-cache-v1.'), 'legacy plaintext removed');
check($readOperation($legacy)['digest'] !== $oldDigest, 'legacy fast digest protected with cache');
check($crypto->runOperation($legacy, null, $callback) === $legacyResult, 'legacy idempotency preserved');
check($crypto->protectLegacyOperations(1) === 0, 'protected migration idempotent');
$onDemand = $envelope();
$onDemandResult = $crypto->runOperation($onDemand, null, $callback);
$legacyUpdate->execute([
    $oldDigest,
    json_encode($onDemandResult['body'], JSON_THROW_ON_ERROR),
    $operationKey($onDemand),
]);
check($crypto->runOperation($onDemand, null, $callback) === $onDemandResult, 'legacy reads preserve result');
check(str_starts_with($readOperation($onDemand)['response_body'], 'op-cache-v1.'), 'legacy reads immediately upgrade');
$protectedDigest = $readOperation($onDemand)['digest'];
$pdo->prepare('UPDATE sl_crypto_operations SET digest=? WHERE operation_key=?')->execute([
    $oldDigest,
    $operationKey($onDemand),
]);
rejects(fn () => $crypto->runOperation($onDemand, null, $callback), 'OPERATION_CONFLICT');
$pdo->prepare('UPDATE sl_crypto_operations SET digest=? WHERE operation_key=?')->execute([
    $protectedDigest,
    $operationKey($onDemand),
]);

// 回调执行耗时不会让封存AAD与创建时刻错位。
$slow = $envelope();
$slowResult = $crypto->runOperation($slow, null, static function () use (&$now): array {
    $now += 2;
    return ['status' => 200, 'body' => ['code' => '0000', 'message' => '', 'data' => ['done' => true]]];
});
check($crypto->runOperation($slow, null, $callback) === $slowResult, 'callback duration preserves sealed identity');
$now -= 2;

$expired = $envelope();
$crypto->runOperation($expired, null, $callback);
$now += Crypto::OPERATION_TTL;
rejects(fn () => $crypto->runOperation($expired, null, $callback), 'OPERATION_EXPIRED');
$expiredStatus = $crypto->runOperation(
    $envelope(['target' => '/api/operations/status', 'data' => ['operationId' => $expired['operationId']]]),
    null,
    $callback,
);
check($expiredStatus['body']['data'] === ['state' => 'expired'], 'expired status hides cached data');
$now -= Crypto::OPERATION_TTL;
$op['data']['title'] = 'changed';
rejects(fn () => $crypto->runOperation($op, null, $callback), 'OPERATION_CONFLICT');
$pending = $envelope();
try {
    $crypto->runOperation($pending, null, fn () => throw new RuntimeException('synthetic crash'));
} catch (RuntimeException) {
}
rejects(fn () => $crypto->runOperation($pending, null, $callback), 'OPERATION_PENDING');
$failed = $crypto->runOperation($envelope(), null, fn () => throw new HttpError(422, 'VALIDATION', '输入无效'));
check($failed['status'] === 422 && $failed['body']['code'] === 'VALIDATION', 'encrypted business error');
// key ring 轮换窗口：当前密钥改变后，尚在窗口内的旧 kid 仍可解密。
$config['crypto']['keys']['new-key'] = ['private_key_file' => $directory . '/test-key.pem'];
$config['crypto']['active_kid'] = 'new-key';
$rotated = new Crypto($pdo, $config, $clock);
$rotated->decode($encrypt($envelope()), 'links/create', null);
check($rotated->runOperation($legacy, null, $callback) === $legacyResult, 'retained key opens sealed old result');
$newKeyOperation = $envelope();
$newKeyResult = $rotated->runOperation($newKeyOperation, null, $callback);
check(
    $rotated->runOperation($newKeyOperation, null, $callback) === $newKeyResult,
    'current key repeated operation preserved',
);
check(
    $readOperation($newKeyOperation)['digest'] !== $readOperation($legacy)['digest'],
    'digest purpose bound to key identifier',
);
$withoutOldKey = $config;
unset($withoutOldKey['crypto']['keys']['test-key']);
$onlyCurrent = new Crypto($pdo, $withoutOldKey, $clock);
rejects(fn () => $onlyCurrent->runOperation($legacy, null, $callback), 'OPERATION_RESULT_UNAVAILABLE');
// 登录后 scope 校验真实 session，匿名 challenge 不能跨越到已登录会话。
$context = [
    'user' => ['id' => 9],
    'session' => ['token_hash' => str_repeat('a', 64), 'csrf_token' => str_repeat('b', 64)],
];
rejects(fn () => $crypto->decode($encrypt($envelope()), 'links/create', $context), 'SESSION_CHANGED');
$_SERVER['HTTP_ORIGIN'] = 'https://unexpected.example';
rejects(fn () => $crypto->bootstrap(null), 'INVALID_ORIGIN');
unset($_SERVER['HTTP_ORIGIN']);
$pathOriginConfig = $config;
$pathOriginConfig['app']['base_url'] = 'http://127.0.0.1:18860/admin/';
$originFromBasePath = new Crypto($pdo, $pathOriginConfig, $clock);
$_SERVER['HTTP_ORIGIN'] = 'http://127.0.0.1:18860';
check($originFromBasePath->bootstrap(null)['project'] === 'shortlink-platform', 'default origin ignores base path');
unset($_SERVER['HTTP_ORIGIN']);
$originConfig = $config;
$originConfig['app']['allowed_origins'] = ['http://127.0.0.1:18860', 'http://127.0.0.1:5173'];
$withDevOrigin = new Crypto($pdo, $originConfig, $clock);
$_SERVER['HTTP_ORIGIN'] = 'http://127.0.0.1:5173';
check($withDevOrigin->bootstrap(null)['project'] === 'shortlink-platform', 'explicit development origin');
$_SERVER['HTTP_ORIGIN'] = 'http://127.0.0.1:5174';
rejects(fn () => $withDevOrigin->bootstrap(null), 'INVALID_ORIGIN');
$_SERVER['HTTP_ORIGIN'] = 'http://127.0.0.1:5173.evil.example';
rejects(fn () => $withDevOrigin->bootstrap(null), 'INVALID_ORIGIN');
$_SERVER['HTTP_ORIGIN'] = 'null';
rejects(fn () => $withDevOrigin->bootstrap(null), 'INVALID_ORIGIN');
unset($_SERVER['HTTP_ORIGIN']);
foreach (
    [
        '*',
        'https://*.example.com',
        'https://example.com/path',
        'https://example.com/',
        'https://user:pass@example.com',
        'https://example.com?x=1',
        'https://example.com#hash',
    ] as $invalidOrigin
) {
    $badConfig = $config;
    $badConfig['app']['allowed_origins'] = [$invalidOrigin];
    try {
        new Crypto($pdo, $badConfig, $clock);
        throw new LogicException('Invalid origin unexpectedly accepted');
    } catch (RuntimeException $error) {
        check(!($error instanceof LogicException), 'invalid origin configuration rejected');
    }
}
echo json_encode([
    'requestResponseJwe' => true,
    'unicode' => true,
    'tamperRejected' => true,
    'replayRejected' => true,
    'timeAudienceSessionCsrf' => true,
    'idempotency' => true,
    'sealedOperationCache' => true,
    'sensitiveCacheNotPlaintext' => true,
    'cacheTamperAndMetadataBinding' => true,
    'legacyCacheUpgrade' => true,
    'operation24HourWindow' => true,
    'keyedRequestDigestAndLegacyUpgrade' => true,
    'pendingNoReplay' => true,
    'businessError' => true,
    'keyRotationWindow' => true,
    'explicitOriginWhitelist' => true,
    'invalidOriginConfigurationRejected' => true,
]),
"\n";
