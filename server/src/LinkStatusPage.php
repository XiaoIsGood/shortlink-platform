<?php

declare(strict_types=1);

namespace Shortlink;

/** 不依赖管理端资源的公开短链状态页。 */
final class LinkStatusPage
{
    public static function send(string $state, string $method = 'GET', string $projectTitle = ''): void
    {
        http_response_code(
            match ($state) {
                'developing' => 200,
                'disabled' => 410,
                'unavailable' => 503,
                default => 404,
            },
        );
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, private');
        header(
            'Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'; img-src data:; base-uri \'none\'; frame-ancestors \'none\'; form-action \'none\'',
        );
        header('X-Robots-Tag: noindex, nofollow');
        if ($method !== 'HEAD') {
            echo self::render($state, $projectTitle);
        }
    }

    public static function render(string $state, string $projectTitle = ''): string
    {
        $copy = match ($state) {
            'developing' => [
                'badge' => '美好正在发生',
                'heading' => '项目正在开发中',
                'description' => '我们正在认真准备，新的体验即将与您见面。',
                'hint' => '请稍后再来看看，感谢您的期待。',
                'icon' => 'developing',
            ],
            'disabled' => [
                'badge' => '暂时休息一下',
                'heading' => '这个链接已暂停开放',
                'description' => '内容暂时无法访问，请稍后再试。',
                'hint' => '您也可以向分享者获取最新链接。',
                'icon' => 'disabled',
            ],
            'unavailable' => [
                'badge' => '稍后再见',
                'heading' => '暂时无法打开页面',
                'description' => '服务正在恢复中，请稍后再试。',
                'hint' => '感谢您的耐心，期待很快与您重逢。',
                'icon' => 'disabled',
            ],
            default => [
                'badge' => '换个入口试试',
                'heading' => '没有找到这个链接',
                'description' => '这个地址可能有误，或内容已被移走。',
                'hint' => '请检查链接，或向分享者确认。',
                'icon' => 'missing',
            ],
        };
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $heading = $escape($copy['heading']);
        $badge = $escape($copy['badge']);
        $description = $escape($copy['description']);
        $hint = $escape($copy['hint']);
        $title = trim($projectTitle);
        $project =
            $state === 'developing' && $title !== '' ? '<p class="project-title">' . $escape($title) . '</p>' : '';
        $art = self::illustration($copy['icon']);

        return <<<HTML
        <!doctype html>
        <html lang="zh-CN">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="color-scheme" content="light">
            <title>{$heading} · 短链工作台</title>
            <style>
                :root{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",sans-serif;color:#173d38;background:#f3f8f6;font-synthesis:none}
                *{box-sizing:border-box}
                body{margin:0;min-width:280px;min-height:100vh;min-height:100svh;display:flex;flex-direction:column;position:relative;overflow-x:hidden;background:radial-gradient(ellipse at 12% 12%,#d9eee5 0,transparent 42%),radial-gradient(ellipse at 90% 92%,#e2eee9 0,transparent 38%),#f3f8f6}
                body::before{content:"";position:fixed;inset:0;pointer-events:none;background-image:radial-gradient(#8db8a7 0.7px,transparent 0.7px);background-size:23px 23px;opacity:.16}
                main{width:100%;flex:1;display:grid;place-items:center;padding:40px 24px 36px;position:relative;z-index:1}
                .status-card{width:min(584px,100%);text-align:center;padding:38px 40px 35px;border:1px solid #fff;border-radius:27px;background:#ffffffed;box-shadow:0 24px 70px #244e3d0d,0 2px 8px #244e3d04;position:relative;overflow:hidden}
                .status-card::after{content:"";position:absolute;left:35px;right:35px;top:0;height:3px;background:linear-gradient(90deg,transparent,#a9d8c8,transparent);border-radius:0 0 4px 4px}
                .status-badge{display:inline-flex;align-items:center;gap:7px;font-size:11px;letter-spacing:1px;color:#478e7a;background:#edf7f2;border:1px solid #e0eee7;border-radius:30px;padding:6px 12px}
                .status-dot{width:5px;height:5px;border-radius:50%;background:#50a68d;box-shadow:0 0 0 3px #50a68d12}
                .illustration{width:230px;max-width:100%;height:auto;display:block;margin:17px auto 10px}
                h1{font-size:29px;line-height:1.45;font-weight:700;letter-spacing:-.8px;margin:4px 0 14px;color:#173d38}
                .project-title{font-size:12px;line-height:1.7;color:#087f72;background:#f3f8f6;border-radius:7px;display:table;max-width:100%;padding:6px 12px;margin:0 auto 15px;overflow-wrap:anywhere}
                .description{font-size:13px;line-height:1.9;color:#7c938c;margin:0}
                .card-footer{font-size:11px;line-height:1.8;color:#9aaaa4;border-top:1px solid #edf2ef;margin-top:27px;padding-top:20px}
                .page-footer{position:relative;z-index:1;text-align:center;padding:0 20px 24px;font-size:10px;letter-spacing:1px;color:#9aafa5}
                @media(max-width:600px){main{padding:32px 18px 28px}.status-card{padding:31px 21px 27px;border-radius:22px}.illustration{width:206px;margin:18px auto 12px}h1{font-size:25px;letter-spacing:-.5px}.description{font-size:12px}.card-footer{font-size:10px;margin-top:24px;padding-top:19px}.page-footer{font-size:9px;padding-bottom:22px}}
                @media(max-height:650px) and (min-width:601px){.status-card{padding-top:25px;padding-bottom:25px}.illustration{width:180px;margin:10px auto 4px}.page-footer{padding-bottom:18px}}
            </style>
        </head>
        <body>
            <main>
                <section class="status-card" aria-labelledby="status-heading">
                    <span class="status-badge"><span class="status-dot" aria-hidden="true"></span>{$badge}</span>
                    {$art}
                    <h1 id="status-heading">{$heading}</h1>
                    {$project}
                    <p class="description">{$description}</p>
                    <div class="card-footer">{$hint}</div>
                </section>
            </main>
            <footer class="page-footer">每一次连接，都值得期待。</footer>
        </body>
        </html>
        HTML;
    }

    private static function illustration(string $state): string
    {
        $symbol = match ($state) {
            'developing'
                => '<rect x="85" y="98" width="70" height="8" rx="4" fill="#e6f1eb"/><rect x="85" y="98" width="43" height="8" rx="4" fill="#72b69e"/><path d="m107 79 8 8 17-19" fill="none" stroke="#388f79" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round"/>',
            'disabled'
                => '<rect x="105" y="69" width="9" height="29" rx="4.5" fill="#69a88f"/><rect x="125" y="69" width="9" height="29" rx="4.5" fill="#69a88f"/><path d="M99 112h41" stroke="#dcebe3" stroke-width="5" stroke-linecap="round"/>',
            default
            => '<circle cx="116" cy="81" r="15" fill="#edf7f1" stroke="#69a88f" stroke-width="3"/><path d="m127 92 15 15" stroke="#69a88f" stroke-width="5" stroke-linecap="round"/><path d="M111 81h10" stroke="#91bba8" stroke-width="2.5" stroke-linecap="round"/>',
        };

        return '<svg class="illustration" viewBox="0 0 240 176" fill="none" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">' .
            '<ellipse cx="120" cy="145" rx="79" ry="10" fill="#edf4ef"/><circle cx="120" cy="80" r="66" fill="#f0f7f3"/>' .
            '<circle cx="190" cy="44" r="5" fill="#d4e9df"/><circle cx="46" cy="119" r="4" fill="#d4e9df"/><path d="M48 47v8m-4-4h8M195 107v8m-4-4h8" stroke="#b4d4c5" stroke-width="1.5" stroke-linecap="round"/>' .
            '<rect x="60" y="43" width="120" height="94" rx="12" fill="white" stroke="#bfd9cc" stroke-width="1.4"/><path d="M61 65h118" stroke="#e4eee8" stroke-width="1.4"/>' .
            '<circle cx="72" cy="54" r="2" fill="#b3d2c1"/><circle cx="79" cy="54" r="2" fill="#d0e1d7"/><circle cx="86" cy="54" r="2" fill="#e0ebe4"/>' .
            $symbol .
            '<rect x="167" y="117" width="31" height="27" rx="8" fill="#e3f2e9" stroke="#bfdcc9"/><path d="m176 130 5 5 8-10" stroke="#5a9e83" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>' .
            '</svg>';
    }
}
