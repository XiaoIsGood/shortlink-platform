<?php

declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

use Shortlink\{Database, Auth, App, Crypto, HttpError, LinkStatusPage, ExportFiles};

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    $config = shortlink_config();
    $db = new Database($config);
    $auth = new Auth($db, $config);
    $app = new App($db, $auth, $config);
    if ($path === '/health') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status' => 'ok',
            'application' => 'shortlink-platform',
            'environment' => $config['app']['env'],
        ]);
        exit();
    }
    if (str_starts_with($path, '/api/')) {
        header('Cache-Control: no-store');
        $context = $auth->current();
        $crypto = new Crypto($db->pdo, $config);
        if ($path === '/api/bootstrap' && $method === 'GET') {
            $auth->rate('bootstrap:' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown'), 120, 60);
            header('Content-Type: application/json; charset=utf-8');
            $data = $crypto->bootstrap($context);
            $data['publicConfig'] = ['shortBaseUrl' => $config['app']['base_url']];
            echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            exit();
        }
        if ($path === '/api/download' && $method === 'GET') {
            $context = $auth->require($context);
            $token = $_GET['token'] ?? '';
            if (!is_string($token)) {
                throw new HttpError(404, 'FILE_NOT_FOUND', '下载链接无效。');
            }
            $file = $app->consumeDownload($context, $token);
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header(
                'Content-Disposition: attachment; filename="shortlinks.xlsx"; filename*=UTF-8\'\'' .
                    rawurlencode('短链数据-' . date('Ymd-His') . '.xlsx'),
            );
            header('Content-Length: ' . filesize($file));
            // 发送结束或连接中断后都清理一次性临时文件；不删除可恢复备份。
            ignore_user_abort(true);
            try {
                readfile($file);
            } finally {
                if (!ExportFiles::remove($config, $file)) {
                    error_log('shortlink temporary export cleanup failed');
                }
            }
            exit();
        }
        if ($method !== 'POST') {
            throw new HttpError(405, 'METHOD_NOT_ALLOWED', '请求方法不支持。');
        }
        if (!empty($_SERVER['QUERY_STRING'])) {
            throw new HttpError(400, 'QUERY_REJECTED', '业务请求不支持查询参数。');
        }
        $auth->rate('crypto:' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown'), $context ? 120 : 30, 60);
        if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/jose') {
            throw new HttpError(415, 'ENCRYPTION_REQUIRED', '请使用加密请求。');
        }
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 98304) {
            throw new HttpError(413, 'REQUEST_TOO_LARGE', '请求内容过大。');
        }
        $raw = file_get_contents('php://input', false, null, 0, 98305);
        if ($raw === false || strlen($raw) > 98304) {
            throw new HttpError(413, 'REQUEST_TOO_LARGE', '请求内容过大。');
        }
        $action = substr($path, 5);
        $request = $crypto->decode($raw, $action, $context);
        $result = $crypto->runOperation($request, $context, function () use ($app, $action, $request, $context) {
            try {
                return [
                    'body' => [
                        'code' => '0000',
                        'message' => '操作成功',
                        'data' => $app->dispatch($action, $request['data'], $context),
                    ],
                    'status' => 200,
                ];
            } catch (HttpError $error) {
                return [
                    'body' => [
                        'code' => $error->businessCode,
                        'message' => $error->getMessage(),
                        'data' => null,
                    ],
                    'status' => $error->status,
                ];
            } catch (Throwable $error) {
                error_log('shortlink business failure: ' . get_class($error));
                return [
                    'body' => [
                        'code' => 'SERVER_ERROR',
                        'message' => '服务暂时不可用，请稍后重试。',
                        'data' => null,
                    ],
                    'status' => 500,
                ];
            }
        });
        http_response_code($result['status']);
        header('Content-Type: application/jose');
        echo $crypto->encode($request, $result['body'], $result['status']);
        exit();
    }
    if ($path === '/' && in_array($method, ['GET', 'HEAD'], true)) {
        header('Cache-Control: no-store, private');
        header('Location: /admin/', true, 302);
        exit();
    }
    if (in_array($method, ['GET', 'HEAD'], true) && preg_match('~^/([^/]+)\+$~D', $path, $match)) {
        header('Cache-Control: no-store, private');
        header('Location: /admin/links?code=' . rawurlencode(rawurldecode($match[1])), true, 302);
        exit();
    }
    if (preg_match('~^/([^/]+)$~D', $path, $match)) {
        $code = rawurldecode($match[1]);
        $target = $app->redirect($code, $method);
        if ($target !== null) {
            header('Cache-Control: no-store, private');
            header('Location: ' . $target, true, 302);
            exit();
        }
        if (in_array($method, ['GET', 'HEAD'], true) && App::validCode($code, true)) {
            $link = $db->one('SELECT title,target_url,enabled,deleted_at FROM sl_links WHERE code=?', [$code]);
            if ($link && $link['deleted_at'] === null) {
                if (!(bool) $link['enabled']) {
                    LinkStatusPage::send('disabled', $method);
                    exit();
                }
                if (trim((string) $link['target_url']) === '') {
                    LinkStatusPage::send('developing', $method, (string) $link['title']);
                    exit();
                }
            }
        }
    }
    throw new HttpError(404, 'NOT_FOUND', '短链不存在、已停用或已删除。');
} catch (HttpError $error) {
    http_response_code($error->status);
    header('Cache-Control: no-store');
    if (str_starts_with($path, '/api/')) {
        $responseRequest = isset($crypto) ? $crypto->responseRequest() : null;
        if ($responseRequest) {
            header('Content-Type: application/jose');
            echo $crypto->encode(
                $responseRequest,
                [
                    'code' => $error->businessCode,
                    'message' => $error->getMessage(),
                    'data' => null,
                ],
                $error->status,
            );
        } else {
            header('Content-Type: application/json; charset=utf-8');
            echo '{"code":"INVALID_REQUEST","message":"请求无法处理，请刷新页面重试。","data":null}';
        }
    } else {
        LinkStatusPage::send('missing', $method);
    }
} catch (Throwable $error) {
    error_log('shortlink entry failure: ' . get_class($error));
    http_response_code(503);
    header('Cache-Control: no-store');
    if (!str_starts_with($path, '/api/')) {
        LinkStatusPage::send('unavailable', $method);
        exit();
    }
    $body = [
        'code' => 'SERVICE_UNAVAILABLE',
        'message' => '服务暂时不可用，请联系管理员。',
        'data' => null,
    ];
    $responseRequest = isset($crypto) ? $crypto->responseRequest() : null;
    if ($responseRequest) {
        try {
            header('Content-Type: application/jose');
            echo $crypto->encode($responseRequest, $body, 503);
            exit();
        } catch (Throwable $encodeError) {
            error_log('shortlink response encryption unavailable');
        }
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
}
