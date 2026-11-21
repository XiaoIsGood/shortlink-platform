<?php

declare(strict_types=1);

namespace Shortlink;

final class Auth
{
    public function __construct(private Database $db, private array $config, private ?\Closure $clock = null)
    {
    }

    public function now(): int
    {
        return $this->clock ? ($this->clock)() : time();
    }

    public function cookieName(): string
    {
        return $this->config['app']['cookie_name'] ?? 'shortlink_session';
    }

    public function current(?string $token = null): ?array
    {
        $token ??= $_COOKIE[$this->cookieName()] ?? '';
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }
        $session = $this->db->one(
            'SELECT * FROM sl_sessions WHERE token_hash=? AND revoked_at IS NULL AND expires_at>?',
            [hash('sha256', $token), $this->now()],
        );
        if (!$session) {
            return null;
        }
        $user = $this->db->one('SELECT * FROM sl_users WHERE id=? AND enabled=1', [$session['user_id']]);
        return $user ? ['user' => $user, 'session' => $session] : null;
    }

    public function require(?array $context): array
    {
        if (!$context) {
            throw new HttpError(401, 'UNAUTHENTICATED', '请先登录。');
        }
        return $context;
    }

    public function admin(array $context): void
    {
        if ($context['user']['role'] !== 'admin') {
            throw new HttpError(403, 'FORBIDDEN', '没有此操作权限。');
        }
    }

    public function publicUser(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'username' => $user['username'],
            'displayName' => $user['display_name'],
            'role' => $user['role'],
            'enabled' => (bool) $user['enabled'],
            'createdAt' => $user['created_at'],
        ];
    }

    public function password(string $password): void
    {
        if (
            strlen($password) < 10 ||
            strlen($password) > 128 ||
            str_contains($password, "\0") ||
            !preg_match('/[A-Za-z]/', $password) ||
            !preg_match('/[0-9]/', $password)
        ) {
            throw new HttpError(422, 'INVALID_PASSWORD', '密码需为 10–128 字节，并包含字母和数字。');
        }
        if (!in_array('argon2id', password_algos(), true) && strlen($password) > 72) {
            throw new HttpError(422, 'PASSWORD_TOO_LONG', '当前运行环境密码最多支持 72 字节。');
        }
    }

    public function hashPassword(string $password): string
    {
        $this->password($password);
        return password_hash(
            $password,
            in_array('argon2id', password_algos(), true) ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT,
        );
    }

    public function verifyPassword(array $context, mixed $password): void
    {
        $bucket = 'confirm:' . $context['user']['id'] . ':' . ($_SERVER['REMOTE_ADDR'] ?? 'cli');
        $attempts = $this->db->one('SELECT attempts,window_start FROM sl_rate_limits WHERE bucket=?', [$bucket]);
        if ($attempts && (int) $attempts['window_start'] > $this->now() - 300 && (int) $attempts['attempts'] >= 10) {
            throw new HttpError(429, 'RATE_LIMITED', '操作过于频繁，请稍后重试。');
        }
        if (!is_string($password) || !password_verify($password, $context['user']['password_hash'])) {
            $this->rate($bucket, 10, 300);
            throw new HttpError(422, 'PASSWORD_INCORRECT', '当前密码不正确。');
        }
        // 只累计错误确认；正常连续删除或修改密码不消耗失败额度。
        $this->db->run('DELETE FROM sl_rate_limits WHERE bucket=?', [$bucket]);
    }

    public function rate(string $bucket, int $limit, int $seconds): void
    {
        $now = $this->now();
        // 先尝试原子建立窗口；已存在时按数据库原子条件递增，避免并发读到旧次数放行。
        try {
            $this->db->run('INSERT INTO sl_rate_limits(bucket,attempts,window_start) VALUES(?,1,?)', [$bucket, $now]);
            return;
        } catch (\PDOException $error) {
            if (!in_array((string) $error->getCode(), ['23000', '23505'], true)) {
                throw $error;
            }
        }
        $changed = $this->db->run(
            'UPDATE sl_rate_limits SET attempts=1,window_start=? WHERE bucket=? AND window_start<=?',
            [$now, $bucket, $now - $seconds],
        );
        if ($changed->rowCount() > 0) {
            return;
        }
        $changed = $this->db->run('UPDATE sl_rate_limits SET attempts=attempts+1 WHERE bucket=? AND attempts<?', [
            $bucket,
            $limit,
        ]);
        if ($changed->rowCount() === 0) {
            throw new HttpError(429, 'RATE_LIMITED', '操作过于频繁，请稍后重试。');
        }
    }

    public function login(string $username, string $password, bool $sendCookie = true, bool $applyRate = true): array
    {
        if ($applyRate) {
            $this->rateLogin($username);
        }
        $user = $this->db->one('SELECT * FROM sl_users WHERE username=?', [$username]);
        // 停用账号仍校验同一个密码哈希，避免因跳过昂贵校验暴露账号状态。
        $verified = password_verify(
            $password,
            $user['password_hash'] ?? '$2y$10$123456789012345678901uTjtiyFH9G7f9emGz9lJuNXwFa0jyXNLm',
        );
        $valid = $user && (bool) $user['enabled'] && $verified;
        if (!$valid) {
            throw new HttpError(401, 'LOGIN_FAILED', '账号或密码不正确，或账号已停用。');
        }
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));
        $now = $this->now();
        $this->db->run(
            'INSERT INTO sl_sessions(token_hash,user_id,csrf_token,created_at,expires_at,revoked_at) VALUES(?,?,?,?,?,NULL)',
            [hash('sha256', $token), $user['id'], $csrf, $now, $now + 2592000],
        );
        if ($sendCookie) {
            $this->setCookie($token, $now + 2592000);
        }
        return [
            'user' => $this->publicUser($user),
            'csrfToken' => $csrf,
            'token' => $token,
            'sessionId' => $this->db->id(),
        ];
    }

    public function rateLogin(string $username): void
    {
        $address = $_SERVER['REMOTE_ADDR'] ?? 'cli';
        // 先限制同一来源总量，避免通过不断换用户名制造无限分桶。
        $this->rate('login-ip:' . hash('sha256', $address), 100, 600);
        $this->rate('login:' . hash('sha256', strtolower($username) . ':' . $address), 10, 600);
    }

    public function logout(array $context): void
    {
        $this->db->run('UPDATE sl_sessions SET revoked_at=? WHERE id=?', [$this->now(), $context['session']['id']]);
        $this->setCookie('', 1);
    }

    public function revoke(int $userId): void
    {
        $this->db->run('UPDATE sl_sessions SET revoked_at=? WHERE user_id=? AND revoked_at IS NULL', [
            $this->now(),
            $userId,
        ]);
    }

    private function setCookie(string $token, int $expires): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        setcookie($this->cookieName(), $token, [
            'expires' => $expires,
            'path' => '/',
            'secure' => (bool) ($this->config['app']['secure_cookie'] ?? true),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }
}
