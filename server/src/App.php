<?php

declare(strict_types=1);

namespace Shortlink;

final class App
{
    public function __construct(public Database $db, public Auth $auth, public array $config)
    {
    }

    public function now(): string
    {
        return new \DateTimeImmutable('@' . $this->auth->now())
            ->setTimezone(new \DateTimeZone('Asia/Shanghai'))
            ->format('Y-m-d H:i:s');
    }

    public function dispatch(string $action, array $data, ?array $context): mixed
    {
        try {
            if ($action === 'auth/login') {
                $username = $this->string($data, 'username', 64);
                $password = $this->string($data, 'password', 128);
                $this->auth->rateLogin($username);
                return $this->db->transaction(function () use ($username, $password, $action) {
                    $result = $this->auth->login($username, $password, true, false);
                    $this->audit(
                        null,
                        $action,
                        'user',
                        $result['user']['id'],
                        'success',
                        '登录成功',
                        null,
                        $result['user']['username'],
                    );
                    unset($result['token'], $result['sessionId']);
                    return $result;
                });
            }
            $context = $this->auth->require($context);
            return match ($action) {
                'auth/me' => [
                    'user' => $this->auth->publicUser($context['user']),
                    'csrfToken' => $context['session']['csrf_token'],
                ],
                'auth/logout' => $this->logout($context),
                'auth/password' => $this->changePassword($context, $data),
                'links/list' => $this->listLinks($context, $data),
                'links/title' => $this->fetchTitle($context, $data),
                'links/create' => $this->createLink($context, $data),
                'links/update' => $this->updateLink($context, $data),
                'links/status' => $this->updateLinkStatus($context, $data),
                'links/detail' => $this->detail($context, $data),
                'links/delete' => $this->deleteLink($context, $data),
                'links/restore' => $this->restoreLink($context, $data),
                'links/transfer' => $this->transferLink($context, $data),
                'links/export' => $this->exportLinks($context, $data),
                'users/list' => $this->listUsers($context, $data),
                'users/create' => $this->createUser($context, $data),
                'users/update' => $this->updateUser($context, $data),
                'users/reset-password' => $this->resetUserPassword($context, $data),
                'logs/list' => $this->listLogs($context, $data),
                default => throw new HttpError(404, 'ENDPOINT_NOT_FOUND', '接口不存在。'),
            };
        } catch (HttpError $error) {
            if (
                in_array(
                    $action,
                    [
                        'auth/login',
                        'auth/password',
                        'links/create',
                        'links/update',
                        'links/status',
                        'links/delete',
                        'links/restore',
                        'links/transfer',
                        'links/export',
                        'users/create',
                        'users/update',
                        'users/reset-password',
                    ],
                    true,
                )
            ) {
                $safeId =
                    isset($data['id']) &&
                    (is_int($data['id']) || (is_string($data['id']) && preg_match('/^[0-9]{1,18}$/D', $data['id'])))
                        ? (string) $data['id']
                        : null;
                $this->audit($context, $action, explode('/', $action)[0], $safeId, 'failed', $error->businessCode);
            }
            throw $error;
        }
    }

    private function string(array $data, string $key, int $max, bool $required = true): string
    {
        $value = $data[$key] ?? '';
        if (!is_string($value) || ($required && trim($value) === '') || strlen($value) > $max) {
            throw new HttpError(422, 'INVALID_INPUT', '请检查输入内容。');
        }
        return $value;
    }

    private function id(array $data, string $key = 'id'): int
    {
        $value = $data[$key] ?? null;
        if ((!is_int($value) && !(is_string($value) && ctype_digit($value))) || (int) $value < 1) {
            throw new HttpError(422, 'INVALID_ID', '记录编号无效。');
        }
        return (int) $value;
    }

    private function bool(array $data, string $key, bool $default = true): int
    {
        if (!array_key_exists($key, $data)) {
            return (int) $default;
        }
        if (!is_bool($data[$key]) && !in_array($data[$key], [0, 1], true)) {
            throw new HttpError(422, 'INVALID_INPUT', '状态值无效。');
        }
        return (int) $data[$key];
    }

    private function target(array $data): string
    {
        $url = trim($this->string($data, 'targetUrl', 4096, false));
        if ($url === '') {
            return '';
        }
        $parts = parse_url($url);
        if (
            !filter_var($url, FILTER_VALIDATE_URL) ||
            !is_array($parts) ||
            !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) ||
            isset($parts['user']) ||
            isset($parts['pass']) ||
            preg_match('/[\x00-\x20\x7f]/', $url)
        ) {
            throw new HttpError(422, 'INVALID_URL', '请输入有效的 http 或 https 网址，不含账号密码或空白字符。');
        }
        return $url;
    }

    private function fetchTitle(array $context, array $data): array
    {
        $this->auth->rate('title:' . $context['user']['id'], 20, 60);
        $url = $this->target($data);
        if ($url === '') {
            throw new HttpError(422, 'INVALID_URL', '请先填写需要获取标题的目标网址。');
        }
        return ['title' => new UrlTitle()->fetch($url)];
    }

    private function row(array $context, int $id, bool $lock = false): array
    {
        $sql =
            'SELECT l.*,u.display_name AS owner_name,COALESCE((SELECT d.clicks FROM sl_daily_clicks d WHERE d.link_id=l.id AND d.date=?),0) AS today_clicks FROM sl_links l JOIN sl_users u ON u.id=l.owner_id WHERE l.id=?';
        $params = [substr($this->now(), 0, 10), $id];
        if ($context['user']['role'] !== 'admin') {
            $sql .= ' AND l.owner_id=?';
            $params[] = $context['user']['id'];
        }
        $row = $this->db->one($sql . ($lock ? $this->db->lock() : ''), $params);
        if (!$row) {
            throw new HttpError(404, 'LINK_NOT_FOUND', '短链不存在或无权访问。');
        }
        return $row;
    }

    public function link(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'code' => $row['code'],
            'title' => $row['title'],
            'targetUrl' => $row['target_url'],
            'shortUrl' => rtrim($this->config['app']['base_url'], '/') . '/' . rawurlencode($row['code']),
            'clicks' => (int) $row['clicks'],
            'todayClicks' => (int) ($row['today_clicks'] ?? 0),
            'enabled' => (bool) $row['enabled'],
            'deletedAt' => $row['deleted_at'],
            'ownerId' => (int) $row['owner_id'],
            'ownerName' => $row['owner_name'] ?? '',
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
        ];
    }

    private function pagination(array $data): array
    {
        $page = max(1, min(1000000, (int) ($data['page'] ?? 1)));
        $size = max(1, min(100, (int) ($data['pageSize'] ?? 20)));
        return [$page, $size];
    }

    private function filters(array $context, array $data): array
    {
        $where = ['1=1'];
        $params = [];
        if ($context['user']['role'] !== 'admin') {
            $where[] = 'l.owner_id=?';
            $params[] = $context['user']['id'];
        } elseif (isset($data['ownerId']) && $data['ownerId'] !== '' && $data['ownerId'] !== null) {
            $where[] = 'l.owner_id=?';
            $params[] = $this->id($data, 'ownerId');
        }
        $status = $data['status'] ?? 'all';
        if (!in_array($status, ['all', 'active', 'disabled', 'trash'], true)) {
            throw new HttpError(422, 'INVALID_FILTER', '筛选状态无效。');
        }
        $where[] = $status === 'trash' ? 'l.deleted_at IS NOT NULL' : 'l.deleted_at IS NULL';
        if ($status === 'active') {
            $where[] = 'l.enabled=1';
        } elseif ($status === 'disabled') {
            $where[] = 'l.enabled=0';
        }
        $search = trim($this->string($data, 'search', 300, false));
        if ($search !== '') {
            // MySQL 显式按 UTF-8 字符匹配，兼容中文、emoji 和转义符；标题及网址忽略大小写。
            $code = $this->db->driver === 'mysql' ? 'CONVERT(l.code USING utf8mb4) COLLATE utf8mb4_bin' : 'l.code';
            $title = $this->db->driver === 'mysql' ? 'LOWER(l.title) COLLATE utf8mb4_bin' : 'l.title';
            $url = $this->db->driver === 'mysql' ? 'LOWER(l.target_url) COLLATE utf8mb4_bin' : 'l.target_url';
            $textPattern = $this->db->driver === 'mysql' ? 'LOWER(CONVERT(? USING utf8mb4))' : '?';
            $where[] = "($code LIKE ? ESCAPE '!' OR $title LIKE $textPattern ESCAPE '!' OR $url LIKE $textPattern ESCAPE '!')";
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            array_push($params, $like, $like, $like);
        }
        return [implode(' AND ', $where), $params];
    }

    public function listLinks(array $context, array $data): array
    {
        [$page, $size] = $this->pagination($data);
        [$where, $params] = $this->filters($context, $data);
        $sort = match ($data['sort'] ?? 'created_at') {
            'clicks' => 'l.clicks',
            'today_clicks' => 'COALESCE(d.clicks,0)',
            default => 'l.created_at',
        };
        $order = ($data['order'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
        $total = (int) $this->db->one('SELECT COUNT(*) AS n FROM sl_links l WHERE ' . $where, $params)['n'];
        $rows = $this->db->all(
            "SELECT l.*,u.display_name AS owner_name,COALESCE(d.clicks,0) AS today_clicks FROM sl_links l JOIN sl_users u ON u.id=l.owner_id LEFT JOIN sl_daily_clicks d ON d.link_id=l.id AND d.date=? WHERE $where ORDER BY $sort $order,l.id $order LIMIT " .
                (int) $size .
                ' OFFSET ' .
                ($page - 1) * $size,
            [substr($this->now(), 0, 10), ...$params],
        );
        $summary = $this->db->one(
            'SELECT COUNT(*) AS n,COALESCE(SUM(l.clicks),0) AS clicks FROM sl_links l WHERE ' . $where,
            $params,
        );
        $today = $this->db->one(
            'SELECT COALESCE(SUM(d.clicks),0) AS clicks FROM sl_daily_clicks d JOIN sl_links l ON l.id=d.link_id WHERE ' .
                $where .
                ' AND d.date=?',
            [...$params, substr($this->now(), 0, 10)],
        );
        return [
            'items' => array_map($this->link(...), $rows),
            'total' => $total,
            'page' => $page,
            'pageSize' => $size,
            'summary' => [
                'links' => (int) $summary['n'],
                'clicks' => (int) $summary['clicks'],
                'todayClicks' => (int) $today['clicks'],
            ],
        ];
    }

    public static function validCode(string $code, bool $legacy = false): bool
    {
        if (!preg_match($legacy ? '/^[A-Za-z0-9_-]{1,200}$/D' : '/^[A-Za-z0-9_-]{3,32}$/D', $code)) {
            return false;
        }
        return !in_array(
            strtolower($code),
            [
                'admin',
                'api',
                'health',
                'assets',
                'favicon',
                'favicon.ico',
                'robots.txt',
                '.well-known',
                'index.php',
                'server',
                'storage',
            ],
            true,
        );
    }

    private function createLink(array $context, array $data): array
    {
        $title = trim($this->string($data, 'title', 500, false));
        $url = $this->target($data);
        $mode = $data['mode'] ?? 'random';
        if (!in_array($mode, ['random', 'custom'], true)) {
            throw new HttpError(422, 'INVALID_MODE', '短码生成方式无效。');
        }
        $custom = $mode === 'custom' ? $this->string($data, 'code', 32) : '';
        if ($mode === 'custom' && !self::validCode($custom)) {
            throw new HttpError(
                422,
                'INVALID_CODE',
                '自定义短码需为 3–32 位字母、数字、短横线或下划线，且不能使用系统保留名称。',
            );
        }
        return $this->db->transaction(function () use ($context, $title, $url, $mode, $custom) {
            $alphabet = 'abcdefghijklmnopqrstuvwxyz';
            for ($attempt = 0; $attempt < 12; $attempt++) {
                $code = $custom;
                if ($mode === 'random') {
                    for ($i = 0; $i < 5; $i++) {
                        $code .= $alphabet[random_int(0, 25)];
                    }
                }
                if (!self::validCode($code)) {
                    if ($attempt === 11) {
                        throw new HttpError(503, 'CODE_BUSY', '暂时无法分配短码，请稍后重试。');
                    }
                    continue;
                }
                try {
                    $this->db->run(
                        'INSERT INTO sl_links(code,title,target_url,owner_id,clicks,enabled,deleted_at,created_at,updated_at) VALUES(?,?,?,?,0,1,NULL,?,?)',
                        [$code, $title, $url, $context['user']['id'], $this->now(), $this->now()],
                    );
                    break;
                } catch (\PDOException $error) {
                    if (!in_array((string) $error->getCode(), ['23000', '23505'], true)) {
                        throw $error;
                    }
                    if ($mode === 'custom') {
                        throw new HttpError(409, 'CODE_TAKEN', '这个短码已被占用，请换一个。');
                    }
                    if ($attempt === 11) {
                        throw new HttpError(503, 'CODE_BUSY', '暂时无法分配短码，请稍后重试。');
                    }
                }
            }
            $id = $this->db->id();
            $this->audit($context, 'links/create', 'link', $id, 'success', '创建短链');
            return $this->link($this->row($context, $id));
        });
    }

    private function updateLink(array $context, array $data): array
    {
        $id = $this->id($data);
        $title = trim($this->string($data, 'title', 500, false));
        $url = $this->target($data);
        if (array_key_exists('enabled', $data) && !is_bool($data['enabled'])) {
            throw new HttpError(422, 'INVALID_INPUT', '状态值无效。');
        }
        $enabled = array_key_exists('enabled', $data) ? (int) $data['enabled'] : null;
        return $this->db->transaction(function () use ($context, $id, $title, $url, $enabled) {
            $row = $this->row($context, $id, true);
            if ($row['deleted_at']) {
                throw new HttpError(409, 'LINK_DELETED', '请先恢复回收站中的短链。');
            }
            $this->db->run('UPDATE sl_links SET title=?,target_url=?,enabled=?,updated_at=? WHERE id=?', [
                $title,
                $url,
                $enabled ?? (int) $row['enabled'],
                $this->now(),
                $id,
            ]);
            $this->audit($context, 'links/update', 'link', $id, 'success', '更新标题、目标网址或启用状态');
            return $this->link($this->row($context, $id));
        });
    }

    private function updateLinkStatus(array $context, array $data): array
    {
        $id = $this->id($data);
        if (!array_key_exists('enabled', $data) || !is_bool($data['enabled'])) {
            throw new HttpError(422, 'INVALID_INPUT', '请指定有效的启用状态。');
        }
        $enabled = (int) $data['enabled'];
        return $this->db->transaction(function () use ($context, $id, $enabled) {
            $row = $this->row($context, $id, true);
            if ($row['deleted_at']) {
                throw new HttpError(409, 'LINK_DELETED', '请先恢复回收站中的短链。');
            }
            $this->db->run('UPDATE sl_links SET enabled=?,updated_at=? WHERE id=?', [$enabled, $this->now(), $id]);
            $this->audit($context, 'links/status', 'link', $id, 'success', $enabled ? '启用短链' : '禁用短链');
            return $this->link($this->row($context, $id));
        });
    }

    private function detail(array $context, array $data): array
    {
        if (array_key_exists('code', $data)) {
            $code = $this->string($data, 'code', 200);
            if (!self::validCode($code, true)) {
                throw new HttpError(404, 'LINK_NOT_FOUND', '短链不存在或无权访问。');
            }
            $sql =
                'SELECT l.*,u.display_name AS owner_name FROM sl_links l JOIN sl_users u ON u.id=l.owner_id WHERE l.code=?';
            $params = [$code];
            if ($context['user']['role'] !== 'admin') {
                $sql .= ' AND l.owner_id=?';
                $params[] = $context['user']['id'];
            }
            $row = $this->db->one($sql, $params);
            if (!$row) {
                throw new HttpError(404, 'LINK_NOT_FOUND', '短链不存在或无权访问。');
            }
        } else {
            $row = $this->row($context, $this->id($data));
        }
        $daily = $this->db->all('SELECT date,clicks FROM sl_daily_clicks WHERE link_id=? ORDER BY date DESC LIMIT 30', [
            $row['id'],
        ]);
        $row['today_clicks'] = 0;
        foreach ($daily as $day) {
            if ($day['date'] === substr($this->now(), 0, 10)) {
                $row['today_clicks'] = $day['clicks'];
                break;
            }
        }
        return [
            'link' => $this->link($row),
            'dailyClicks' => array_map(
                fn ($r) => ['date' => $r['date'], 'clicks' => (int) $r['clicks']],
                array_reverse($daily),
            ),
        ];
    }

    private function storage(string $kind): string
    {
        $base = rtrim($this->config['app']['storage_dir'], DIRECTORY_SEPARATOR . '/\\');
        $dir = $base . DIRECTORY_SEPARATOR . $kind;
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new HttpError(503, 'STORAGE_UNAVAILABLE', '安全存储不可用，请联系管理员。');
        }
        return $dir;
    }

    private function deleteLink(array $context, array $data): array
    {
        $id = $this->id($data);
        $this->row($context, $id);
        $this->auth->verifyPassword($context, $data['password'] ?? null);
        return $this->db->transaction(function () use ($context, $id) {
            $row = $this->row($context, $id, true);
            if ($row['deleted_at']) {
                throw new HttpError(409, 'ALREADY_DELETED', '短链已在回收站中。');
            }
            $backup = [
                'version' => 1,
                'project' => $this->config['app']['project'] ?? 'shortlink-platform',
                'resource' => 'link',
                'environment' => $this->config['app']['env'],
                'actorId' => (int) $context['user']['id'],
                'createdAt' => $this->now(),
                'link' => $row,
                'dailyClicks' => $this->db->all('SELECT * FROM sl_daily_clicks WHERE link_id=?', [$id]),
            ];
            $ref = 'link-' . $id . '-' . bin2hex(random_bytes(12)) . '.json';
            $path = $this->storage('backups') . DIRECTORY_SEPARATOR . $ref;
            $json = json_encode($backup, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (
                file_put_contents($path, $json, LOCK_EX) !== strlen($json) ||
                !hash_equals(hash('sha256', $json), hash_file('sha256', $path))
            ) {
                throw new HttpError(503, 'BACKUP_FAILED', '备份未成功，未执行删除。');
            }
            @chmod($path, 0600);
            $this->db->run('UPDATE sl_links SET deleted_at=?,updated_at=? WHERE id=?', [
                $this->now(),
                $this->now(),
                $id,
            ]);
            $this->audit($context, 'links/delete', 'link', $id, 'success', '移入回收站', $ref);
            return ['id' => $id, 'backupRef' => $ref];
        });
    }

    private function restoreLink(array $context, array $data): array
    {
        $id = $this->id($data);
        return $this->db->transaction(function () use ($context, $id) {
            $row = $this->row($context, $id, true);
            if (!$row['deleted_at']) {
                throw new HttpError(409, 'NOT_DELETED', '短链不在回收站中。');
            }
            $this->db->run('UPDATE sl_links SET deleted_at=NULL,updated_at=? WHERE id=?', [$this->now(), $id]);
            $this->audit($context, 'links/restore', 'link', $id, 'success', '从回收站恢复');
            return $this->link($this->row($context, $id));
        });
    }

    private function transferLink(array $context, array $data): array
    {
        $this->auth->admin($context);
        $id = $this->id($data);
        $owner = $this->id($data, 'ownerId');
        return $this->db->transaction(function () use ($context, $id, $owner) {
            $previous = $this->row($context, $id, true);
            $next = $this->db->one('SELECT id,display_name FROM sl_users WHERE id=? AND enabled=1', [$owner]);
            if (!$next) {
                throw new HttpError(422, 'INVALID_OWNER', '接收账号不存在或已停用。');
            }
            $this->db->run('UPDATE sl_links SET owner_id=?,updated_at=? WHERE id=?', [$owner, $this->now(), $id]);
            $this->audit(
                $context,
                'links/transfer',
                'link',
                $id,
                'success',
                '短链归属由 ' .
                    $previous['owner_name'] .
                    ' (#' .
                    $previous['owner_id'] .
                    ') 转交至 ' .
                    $next['display_name'] .
                    ' (#' .
                    $owner .
                    ')',
            );
            return $this->link($this->row($context, $id));
        });
    }

    private function logout(array $context): array
    {
        $this->auth->logout($context);
        return ['loggedOut' => true];
    }

    private function changePassword(array $context, array $data): array
    {
        $this->auth->verifyPassword($context, $data['currentPassword'] ?? null);
        $password = $this->string($data, 'newPassword', 128);
        $this->auth->password($password);
        return $this->db->transaction(function () use ($context, $password) {
            $this->db->run('UPDATE sl_users SET password_hash=?,updated_at=? WHERE id=?', [
                $this->auth->hashPassword($password),
                $this->now(),
                $context['user']['id'],
            ]);
            $this->auth->revoke((int) $context['user']['id']);
            $this->audit(
                $context,
                'auth/password',
                'user',
                $context['user']['id'],
                'success',
                '修改密码并撤销所有会话',
            );
            return ['reauthenticate' => true];
        });
    }

    private function listUsers(array $context, array $data): array
    {
        $this->auth->admin($context);
        [$page, $size] = $this->pagination($data);
        $search = trim($this->string($data, 'search', 100, false));
        $where = '1=1';
        $params = [];
        if ($search !== '') {
            $where = "username LIKE ? ESCAPE '!' OR display_name LIKE ? ESCAPE '!'";
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            $params = [$like, $like];
        }
        $rows = $this->db->all(
            'SELECT * FROM sl_users WHERE ' .
                $where .
                ' ORDER BY id ASC LIMIT ' .
                $size .
                ' OFFSET ' .
                ($page - 1) * $size,
            $params,
        );
        $total = (int) $this->db->one('SELECT COUNT(*) AS n FROM sl_users WHERE ' . $where, $params)['n'];
        return [
            'items' => array_map($this->auth->publicUser(...), $rows),
            'total' => $total,
        ];
    }

    private function createUser(array $context, array $data): array
    {
        $this->auth->admin($context);
        $username = strtolower(trim($this->string($data, 'username', 64)));
        $name = trim($this->string($data, 'displayName', 160));
        $password = $this->string($data, 'password', 128);
        $this->auth->password($password);
        if (!preg_match('/^[a-z][a-z0-9_.-]{2,31}$/D', $username)) {
            throw new HttpError(
                422,
                'INVALID_USERNAME',
                '账号需以字母开头，包含 3–32 位小写字母、数字、点、下划线或短横线。',
            );
        }
        return $this->db->transaction(function () use ($context, $username, $name, $password) {
            try {
                $this->db->run(
                    'INSERT INTO sl_users(username,display_name,password_hash,role,enabled,created_at,updated_at) VALUES(?,?,?,\'member\',1,?,?)',
                    [$username, $name, $this->auth->hashPassword($password), $this->now(), $this->now()],
                );
            } catch (\PDOException $error) {
                if ((string) $error->getCode() === '23000') {
                    throw new HttpError(409, 'USERNAME_TAKEN', '该账号已存在。');
                }
                throw $error;
            }
            $id = $this->db->id();
            $this->audit($context, 'users/create', 'user', $id, 'success', '创建子账号');
            return $this->auth->publicUser($this->db->one('SELECT * FROM sl_users WHERE id=?', [$id]));
        });
    }

    private function member(array $context, int $id): array
    {
        $this->auth->admin($context);
        $user = $this->db->one('SELECT * FROM sl_users WHERE id=? AND role=\'member\'', [$id]);
        if (!$user) {
            throw new HttpError(404, 'USER_NOT_FOUND', '子账号不存在。');
        }
        return $user;
    }

    private function updateUser(array $context, array $data): array
    {
        $id = $this->id($data);
        $this->member($context, $id);
        $name = trim($this->string($data, 'displayName', 160));
        $enabled = $this->bool($data, 'enabled');
        return $this->db->transaction(function () use ($context, $id, $name, $enabled) {
            $this->db->run('UPDATE sl_users SET display_name=?,enabled=?,updated_at=? WHERE id=?', [
                $name,
                $enabled,
                $this->now(),
                $id,
            ]);
            if (!$enabled) {
                $this->auth->revoke($id);
            }
            $this->audit(
                $context,
                'users/update',
                'user',
                $id,
                'success',
                $enabled ? '更新/启用子账号' : '禁用子账号并撤销会话',
            );
            return $this->auth->publicUser($this->db->one('SELECT * FROM sl_users WHERE id=?', [$id]));
        });
    }

    private function resetUserPassword(array $context, array $data): array
    {
        $id = $this->id($data);
        $this->member($context, $id);
        $password = $this->string($data, 'password', 128);
        $this->auth->password($password);
        return $this->db->transaction(function () use ($context, $id, $password) {
            $this->db->run('UPDATE sl_users SET password_hash=?,updated_at=? WHERE id=?', [
                $this->auth->hashPassword($password),
                $this->now(),
                $id,
            ]);
            $this->auth->revoke($id);
            $this->audit($context, 'users/reset-password', 'user', $id, 'success', '重置密码并撤销会话');
            return ['id' => $id];
        });
    }

    public function audit(
        ?array $context,
        string $action,
        string $resource,
        int|string|null $id,
        string $result,
        string $detail,
        ?string $backup = null,
        ?string $actorName = null,
    ): void {
        $this->db->run(
            'INSERT INTO sl_audit_logs(actor_id,actor_name,action,resource,target_id,result,detail,backup_ref,created_at) VALUES(?,?,?,?,?,?,?,?,?)',
            [
                $context['user']['id'] ?? null,
                $actorName ?? ($context['user']['username'] ?? '未登录'),
                $action,
                $resource,
                $id === null ? null : (string) $id,
                $result,
                $detail,
                $backup,
                $this->now(),
            ],
        );
    }

    private function listLogs(array $context, array $data): array
    {
        $this->auth->admin($context);
        [$page, $size] = $this->pagination($data);
        $where = ['1=1'];
        $params = [];
        foreach (['action', 'result'] as $key) {
            $value = $this->string($data, $key, 80, false);
            if ($value !== '') {
                $where[] = $key . '=?';
                $params[] = $value;
            }
        }
        $dates = [];
        foreach (['dateFrom', 'dateTo'] as $key) {
            $value = $this->string($data, $key, 10, false);
            if ($value === '') {
                continue;
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('Asia/Shanghai'));
            if (!$date || $date->format('Y-m-d') !== $value) {
                throw new HttpError(422, 'INVALID_DATE', '请选择有效的日期。');
            }
            $dates[$key] = $date;
        }
        if (isset($dates['dateFrom'], $dates['dateTo']) && $dates['dateFrom'] > $dates['dateTo']) {
            throw new HttpError(422, 'INVALID_DATE_RANGE', '开始日期不能晚于结束日期。');
        }
        if (isset($dates['dateFrom'])) {
            $where[] = 'created_at>=?';
            $params[] = $dates['dateFrom']->format('Y-m-d H:i:s');
        }
        if (isset($dates['dateTo'])) {
            $where[] = 'created_at<?';
            $params[] = $dates['dateTo']->modify('+1 day')->format('Y-m-d H:i:s');
        }
        $search = trim($this->string($data, 'search', 160, false));
        if ($search !== '') {
            $where[] = "(actor_name LIKE ? ESCAPE '!' OR detail LIKE ? ESCAPE '!')";
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $sql = implode(' AND ', $where);
        $total = (int) $this->db->one('SELECT COUNT(*) AS n FROM sl_audit_logs WHERE ' . $sql, $params)['n'];
        $rows = $this->db->all(
            'SELECT * FROM sl_audit_logs WHERE ' .
                $sql .
                ' ORDER BY id DESC LIMIT ' .
                $size .
                ' OFFSET ' .
                ($page - 1) * $size,
            $params,
        );
        return [
            'items' => array_map(
                fn ($r) => [
                    'id' => (int) $r['id'],
                    'actorName' => $r['actor_name'],
                    'action' => $r['action'],
                    'resource' => $r['resource'],
                    'targetId' => $r['target_id'],
                    'result' => $r['result'],
                    'detail' => $r['detail'],
                    'backupRef' => $r['backup_ref'],
                    'createdAt' => $r['created_at'],
                ],
                $rows,
            ),
            'total' => $total,
        ];
    }

    private function exportLinks(array $context, array $data): array
    {
        [$where, $params] = $this->filters($context, $data);
        $rows = $this->db->all(
            'SELECT l.*,u.display_name AS owner_name FROM sl_links l JOIN sl_users u ON u.id=l.owner_id WHERE ' .
                $where .
                ' ORDER BY l.id DESC LIMIT 50001',
            $params,
        );
        if (count($rows) > 50000) {
            throw new HttpError(422, 'EXPORT_TOO_LARGE', '导出范围超过 50000 条，请缩小筛选范围。');
        }
        $path = $this->storage('exports') . DIRECTORY_SEPARATOR . bin2hex(random_bytes(20)) . '.xlsx';
        try {
            Xlsx::write(
                $path,
                ['短码', '短链', '标题', '目标网址', '点击次数', '状态', '所属账号', '创建时间'],
                array_map(
                    fn ($r) => [
                        $r['code'],
                        rtrim($this->config['app']['base_url'], '/') . '/' . rawurlencode($r['code']),
                        $r['title'],
                        $r['target_url'],
                        (int) $r['clicks'],
                        $r['deleted_at'] ? '回收站' : ($r['enabled'] ? '启用' : '停用'),
                        $r['owner_name'],
                        $r['created_at'],
                    ],
                    $rows,
                ),
            );
            $scope = json_encode(array_map(fn ($r) => (int) $r['id'], $rows), JSON_THROW_ON_ERROR);
            $token = bin2hex(random_bytes(32));
            $this->db->transaction(function () use ($context, $token, $path, $rows, $scope) {
                $this->db->run(
                    'INSERT INTO sl_downloads(token_hash,user_id,session_id,file_path,scope_json,expires_at,used_at,created_at) VALUES(?,?,?,?,?,?,NULL,?)',
                    [
                        hash('sha256', $token),
                        $context['user']['id'],
                        $context['session']['id'],
                        $path,
                        $scope,
                        $this->auth->now() + 300,
                        $this->now(),
                    ],
                );
                $this->audit($context, 'links/export', 'link', null, 'success', '导出短链 ' . count($rows) . ' 条');
            });
        } catch (\Throwable $error) {
            ExportFiles::remove($this->config, $path);
            throw $error;
        }
        return ['downloadToken' => $token];
    }

    public function consumeDownload(array $context, string $token): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
            throw new HttpError(404, 'FILE_NOT_FOUND', '下载链接无效或已过期。');
        }
        return $this->db->transaction(function () use ($context, $token) {
            $row = $this->db->one(
                'SELECT * FROM sl_downloads WHERE token_hash=? AND user_id=? AND session_id=? AND used_at IS NULL AND expires_at>?' .
                    $this->db->lock(),
                [hash('sha256', $token), $context['user']['id'], $context['session']['id'], $this->auth->now()],
            );
            if (!$row || !ExportFiles::isManaged($this->config, $row['file_path']) || !is_file($row['file_path'])) {
                throw new HttpError(404, 'FILE_NOT_FOUND', '下载链接无效或已过期。');
            }
            $scope = json_decode($row['scope_json'] ?? 'null', true);
            if (!is_array($scope)) {
                throw new HttpError(403, 'EXPORT_SCOPE_CHANGED', '导出权限已变化，请重新导出。');
            }
            if ($context['user']['role'] !== 'admin') {
                foreach (array_chunk($scope, 500) as $ids) {
                    if (!$ids) {
                        continue;
                    }
                    $found = $this->db->all(
                        'SELECT id,owner_id FROM sl_links WHERE id IN (' .
                            implode(',', array_fill(0, count($ids), '?')) .
                            ')' .
                            $this->db->lock(),
                        $ids,
                    );
                    if (
                        count($found) !== count($ids) ||
                        array_filter($found, fn ($link) => (int) $link['owner_id'] !== (int) $context['user']['id'])
                    ) {
                        throw new HttpError(403, 'EXPORT_SCOPE_CHANGED', '部分短链的归属已变化，请重新导出。');
                    }
                }
            }
            $changed = $this->db->run('UPDATE sl_downloads SET used_at=? WHERE id=? AND used_at IS NULL', [
                $this->auth->now(),
                $row['id'],
            ]);
            if ($changed->rowCount() !== 1) {
                throw new HttpError(404, 'FILE_NOT_FOUND', '下载链接已使用。');
            }
            return $row['file_path'];
        });
    }

    public function redirect(string $code, string $method): ?string
    {
        if (!in_array($method, ['GET', 'HEAD'], true) || !self::validCode($code, true)) {
            return null;
        }
        return $this->db->transaction(function () use ($code, $method) {
            $row = $this->db->one(
                'SELECT * FROM sl_links WHERE code=? AND enabled=1 AND deleted_at IS NULL' . $this->db->lock(),
                [$code],
            );
            if (!$row || trim($row['target_url']) === '') {
                return null;
            }
            if ($method === 'GET') {
                $this->db->run('UPDATE sl_links SET clicks=clicks+1 WHERE id=?', [$row['id']]);
                $sql =
                    $this->db->driver === 'mysql'
                        ? 'INSERT INTO sl_daily_clicks(link_id,date,clicks) VALUES(?,?,1) ON DUPLICATE KEY UPDATE clicks=clicks+1'
                        : 'INSERT INTO sl_daily_clicks(link_id,date,clicks) VALUES(?,?,1) ON CONFLICT(link_id,date) DO UPDATE SET clicks=clicks+1';
                $this->db->run($sql, [$row['id'], substr($this->now(), 0, 10)]);
            }
            return $row['target_url'];
        });
    }
}
