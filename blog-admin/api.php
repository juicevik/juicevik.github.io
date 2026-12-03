<?php

require_once dirname(__DIR__) . '/blog-api/lib.php';

header('X-Robots-Tag: noindex, nofollow');

function blog_admin_is_local_request()
{
    return PHP_SAPI === 'cli-server'
        && in_array((string) ($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true);
}

function blog_admin_start_session()
{
    $isLocal = blog_admin_is_local_request();
    if (!$isLocal && strtolower((string) ($_SERVER['HTTPS'] ?? '')) !== 'on' && (string) ($_SERVER['HTTPS'] ?? '') !== '1') {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Для входа требуется защищённое HTTPS-соединение.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', '1800');
    session_name('VK_BLOG_ADMIN');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/blog-admin',
        'secure' => !$isLocal,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    if (!session_start()) {
        blog_json_response(['error' => 'Не удалось создать защищённый сеанс.'], 503);
    }
    if (!isset($_SESSION['blog_csrf'])) {
        $_SESSION['blog_csrf'] = bin2hex(random_bytes(32));
    }
}

function blog_admin_authenticated()
{
    if (empty($_SESSION['blog_authenticated']) || empty($_SESSION['blog_last_seen'])) return false;
    if ((int) $_SESSION['blog_last_seen'] < time() - 1800) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['blog_csrf'] = bin2hex(random_bytes(32));
        return false;
    }
    $_SESSION['blog_last_seen'] = time();
    return true;
}

function blog_admin_require_auth()
{
    if (!blog_admin_authenticated()) blog_json_response(['error' => 'Требуется авторизация.'], 401);
}

function blog_admin_check_csrf($provided)
{
    if (!is_string($provided) || empty($_SESSION['blog_csrf']) || !hash_equals($_SESSION['blog_csrf'], $provided)) {
        blog_json_response(['error' => 'Сеанс формы истёк. Обновите страницу и попробуйте снова.'], 403);
    }
}

function blog_admin_check_origin()
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($origin === '' || $host === '') return false;

    $originParts = parse_url($origin);
    if (!is_array($originParts) || empty($originParts['host'])) return false;
    $scheme = blog_admin_is_local_request() ? 'http' : 'https';
    $originScheme = strtolower((string) ($originParts['scheme'] ?? ''));
    $expectedPort = blog_admin_is_local_request() ? 80 : 443;
    $originPort = (int) ($originParts['port'] ?? $expectedPort);
    $hostParts = parse_url($scheme . '://' . $host);
    if (!is_array($hostParts) || empty($hostParts['host'])) return false;
    $hostPort = (int) ($hostParts['port'] ?? $expectedPort);

    return strtolower((string) $hostParts['host']) === strtolower((string) $originParts['host'])
        && $hostPort === $originPort
        && $originScheme === $scheme;
}

function blog_admin_login_attempt_file($directory)
{
    $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    return $directory . DIRECTORY_SEPARATOR . 'login-' . hash('sha256', $remoteAddress) . '.json';
}

function blog_admin_login_rate_limited($directory, $recordFailure = false)
{
    $path = blog_admin_login_attempt_file($directory);
    $file = @fopen($path, 'c+');
    if (!$file || !flock($file, LOCK_EX)) {
        if (is_resource($file)) fclose($file);
        return true;
    }

    $raw = stream_get_contents($file);
    $state = json_decode($raw ?: '{}', true);
    if (!is_array($state) || empty($state['started']) || (int) $state['started'] < time() - 900) {
        $state = ['started' => time(), 'failures' => 0];
    }

    $limited = (int) $state['failures'] >= 5;
    if ($recordFailure && !$limited) {
        $state['failures'] = (int) $state['failures'] + 1;
        $limited = $state['failures'] >= 5;
        rewind($file);
        ftruncate($file, 0);
        fwrite($file, json_encode($state));
        fflush($file);
    }

    flock($file, LOCK_UN);
    fclose($file);
    return $limited;
}

function blog_admin_clear_login_attempts($directory)
{
    @unlink(blog_admin_login_attempt_file($directory));
}

function blog_admin_validate_post($input)
{
    if (!is_array($input)) blog_json_response(['error' => 'Некорректные данные статьи.'], 400);
    $title = trim((string) ($input['title'] ?? ''));
    $slug = trim((string) ($input['slug'] ?? ''));
    $excerpt = trim((string) ($input['excerpt'] ?? ''));
    $bodyHtml = (string) ($input['bodyHtml'] ?? '');
    $seoTitle = trim((string) ($input['seoTitle'] ?? ''));
    $seoDescription = trim((string) ($input['seoDescription'] ?? ''));
    $status = (string) ($input['status'] ?? 'draft');

    if ($title === '' || blog_char_length($title) > 180) blog_json_response(['error' => 'Укажите заголовок длиной до 180 символов.'], 422);
    if (!blog_slug_is_valid($slug)) blog_json_response(['error' => 'Адрес статьи должен содержать буквы, цифры и дефисы.'], 422);
    if (blog_char_length($excerpt) > 400) blog_json_response(['error' => 'Краткое описание должно быть не длиннее 400 символов.'], 422);
    if (blog_char_length($bodyHtml) > 250000) blog_json_response(['error' => 'Текст статьи слишком большой.'], 413);
    if (blog_char_length($seoTitle) > 180 || blog_char_length($seoDescription) > 320) {
        blog_json_response(['error' => 'SEO-поля превышают допустимую длину.'], 422);
    }
    if (!in_array($status, ['draft', 'published', 'archived'], true)) blog_json_response(['error' => 'Неизвестный статус статьи.'], 422);

    return [
        'title' => $title,
        'slug' => $slug,
        'excerpt' => $excerpt,
        'bodyHtml' => blog_sanitize_html($bodyHtml),
        'seoTitle' => $seoTitle,
        'seoDescription' => $seoDescription,
        'status' => $status,
    ];
}

try {
    $config = blog_private_config();
    blog_read_all_posts();
} catch (Throwable $error) {
    blog_json_response(['error' => 'Хранилище блога пока не настроено.'], 503);
}

blog_send_security_headers();
header('X-Robots-Tag: noindex, nofollow');
blog_admin_start_session();

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'GET') {
    $action = (string) ($_GET['action'] ?? '');
    if ($action === 'session') {
        $authenticated = blog_admin_authenticated();
        blog_json_response([
            'authenticated' => $authenticated,
            'csrfToken' => (string) $_SESSION['blog_csrf'],
        ]);
    }
    if ($action === 'posts') {
        blog_admin_require_auth();
        $posts = blog_read_all_posts();
        usort($posts, function ($left, $right) {
            return strcmp((string) ($right['updatedAt'] ?? ''), (string) ($left['updatedAt'] ?? ''));
        });
        blog_json_response(['posts' => $posts]);
    }
    blog_json_response(['error' => 'Неизвестный запрос.'], 404);
}

if ($method !== 'POST') blog_json_response(['error' => 'Метод не поддерживается.'], 405);
if (!blog_admin_check_origin()) blog_json_response(['error' => 'Запрос отклонён.'], 403);
$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($contentLength > 300000) blog_json_response(['error' => 'Запрос слишком большой.'], 413);
$rawBody = file_get_contents('php://input');
$body = json_decode($rawBody ?: '{}', true);
if (!is_array($body) || json_last_error() !== JSON_ERROR_NONE) blog_json_response(['error' => 'Некорректный JSON.'], 400);

$action = (string) ($body['action'] ?? '');
blog_admin_check_csrf($body['csrfToken'] ?? null);

if ($action === 'login') {
    if (blog_admin_login_rate_limited($config['directory'])) blog_json_response(['error' => 'Слишком много попыток входа. Подождите 15 минут.'], 429);
    $password = (string) ($body['password'] ?? '');
    if ($password === '' || !password_verify($password, $config['admin_password_hash'])) {
        $limited = blog_admin_login_rate_limited($config['directory'], true);
        blog_json_response(['error' => $limited ? 'Слишком много попыток входа. Подождите 15 минут.' : 'Неверный пароль.'], $limited ? 429 : 401);
    }

    blog_admin_clear_login_attempts($config['directory']);
    session_regenerate_id(true);
    $_SESSION = [
        'blog_authenticated' => true,
        'blog_last_seen' => time(),
        'blog_csrf' => bin2hex(random_bytes(32)),
    ];
    blog_json_response(['authenticated' => true, 'csrfToken' => $_SESSION['blog_csrf']]);
}

blog_admin_require_auth();
if ($action === 'logout') {
    blog_admin_check_csrf($body['csrfToken'] ?? null);
    $_SESSION = [];
    session_destroy();
    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => '/blog-admin',
        'secure' => !blog_admin_is_local_request(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    blog_json_response(['ok' => true]);
}

if ($action === 'save') {
    blog_admin_check_csrf($body['csrfToken'] ?? null);
    $input = blog_admin_validate_post($body['post'] ?? null);
    $postId = (string) ($body['post']['id'] ?? '');
    $savedPost = blog_with_store(function ($posts) use ($input, $postId) {
        $now = gmdate('c');
        $existingIndex = null;
        $existing = null;
        foreach ($posts as $index => $post) {
            if (($post['id'] ?? '') === $postId && $postId !== '' && strpos($postId, 'new-') !== 0) {
                $existingIndex = $index;
                $existing = $post;
                break;
            }
            if (($post['slug'] ?? '') === $input['slug'] && ($post['id'] ?? '') !== $postId) {
                blog_json_response(['error' => 'Этот адрес уже занят другой статьёй.'], 409);
            }
        }

        if ($existing && !empty($existing['publishedAt']) && $existing['slug'] !== $input['slug']) {
            blog_json_response(['error' => 'Адрес статьи нельзя менять после первой публикации.'], 409);
        }

        $article = array_merge($existing ?: [], $input, [
            'id' => $existing ? $existing['id'] : bin2hex(random_bytes(12)),
            'createdAt' => $existing['createdAt'] ?? $now,
            'updatedAt' => $now,
            'publishedAt' => $existing['publishedAt'] ?? ($input['status'] === 'published' ? $now : ''),
        ]);

        if ($existingIndex === null) {
            $posts[] = $article;
        } else {
            $posts[$existingIndex] = $article;
        }
        return ['posts' => array_values($posts), 'result' => $article, 'write' => true];
    });
    blog_json_response(['post' => $savedPost]);
}

blog_json_response(['error' => 'Неизвестное действие.'], 404);
