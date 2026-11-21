<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Shortlink\HttpError;
use Shortlink\UrlTitle;

function titleCheck(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
}

function titleRejects(callable $action, string $businessCode): void
{
    try {
        $action();
    } catch (HttpError $error) {
        titleCheck($error->businessCode === $businessCode, $businessCode);
        titleCheck(!str_contains($error->getMessage(), '127.0.0.1'), 'error does not disclose internal address');
        return;
    }
    throw new RuntimeException('FAIL: expected ' . $businessCode);
}

foreach (
    [
        '127.0.0.1',
        '10.0.0.1',
        '172.16.3.5',
        '192.168.1.1',
        '169.254.169.254',
        '100.100.100.200',
        '100.64.0.1',
        '0.0.0.0',
        '198.18.0.1',
        '203.0.113.1',
        '192.0.2.1',
        '224.1.2.3',
        '255.255.255.255',
        '::1',
        '::',
        '::ffff:8.8.8.8',
        'fc00::1',
        'fe80::1',
        '2001:db8::1',
        '2002:7f00:1::',
        '2001::1',
    ] as $address
) {
    titleCheck(!UrlTitle::isPublicAddress($address), 'private/reserved address blocked');
}
foreach (['8.8.8.8', '1.1.1.1', '223.5.5.5', '2606:4700:4700::1111', '2001:4860:4860::8888'] as $address) {
    titleCheck(UrlTitle::isPublicAddress($address), 'public address allowed');
}
foreach (
    [
        'http://localhost/',
        'http://localhost./',
        'http://127.1/',
        'http://2130706433/',
        'http://0177.0.0.1/',
        'http://internal.test/',
        'http://service.local/',
        'http://metadata.internal/',
    ] as $url
) {
    titleRejects(fn () => UrlTitle::inspectUrl($url), 'TITLE_URL_BLOCKED');
}
foreach (
    [
        'file:///etc/passwd',
        'gopher://example.com/',
        'https://user:pass@example.com/',
        'http://example.com:8080/',
        "https://example.com/\r\nX-Test:yes",
        'https://example.com\\@127.0.0.1/',
    ] as $url
) {
    titleRejects(fn () => UrlTitle::inspectUrl($url), 'TITLE_INVALID_URL');
}
titleRejects(fn () => new UrlTitle()->fetch('http://169.254.169.254/latest/meta-data/'), 'TITLE_URL_BLOCKED');
titleRejects(fn () => UrlTitle::redirectUrl('https://example.com/start', '//127.0.0.1/'), 'TITLE_URL_BLOCKED');
titleRejects(fn () => UrlTitle::redirectUrl('https://example.com/start', 'file:///etc/passwd'), 'TITLE_INVALID_URL');
titleCheck(
    UrlTitle::inspectUrl('HTTPS://Example.COM:443/path?q=a#fragment')['url'] === 'https://example.com/path?q=a',
    'normalized authority',
);
titleCheck(
    UrlTitle::redirectUrl('https://example.com/a/b?q=1', '../landing?x=2') === 'https://example.com/landing?x=2',
    'relative redirect resolution',
);
titleCheck(
    UrlTitle::redirectUrl('https://example.com/a?q=1', '?next=2') === 'https://example.com/a?next=2',
    'query-only redirect',
);
titleCheck(
    UrlTitle::extractTitle(
        '<html><head><title> 中文 &amp; 标题 🚀 </title></head></html>',
        'text/html;charset=UTF-8',
    ) === '中文 & 标题 🚀',
    'UTF8 title entities',
);
$gb = mb_convert_encoding('<meta charset="GB18030"><title>网页中文标题</title>', 'GB18030', 'UTF-8');
titleCheck(UrlTitle::extractTitle($gb, 'text/html') === '网页中文标题', 'HTML declared legacy encoding');
$long = UrlTitle::extractTitle('<title>' . str_repeat('中', 300) . '</title>', 'text/html');
titleCheck(strlen($long) <= 500 && mb_check_encoding($long, 'UTF-8'), 'bounded UTF8 title');
titleRejects(fn () => UrlTitle::extractTitle('<html><body>无标题</body></html>', 'text/html'), 'TITLE_NOT_FOUND');
titleRejects(fn () => UrlTitle::extractTitle('<title> </title>', 'text/html'), 'TITLE_NOT_FOUND');
echo json_encode([
    'ssrfAddressRanges' => true,
    'urlAndRedirectValidation' => true,
    'titleEncodingAndLength' => true,
    'externalRequests' => 0,
]),
"\n";
