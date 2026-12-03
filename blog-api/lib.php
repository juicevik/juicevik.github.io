<?php

function blog_private_config()
{
    static $config;
    if (is_array($config)) {
        return $config;
    }

    $documentRoot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), DIRECTORY_SEPARATOR);
    if ($documentRoot === '') {
        throw new RuntimeException('Blog configuration is unavailable.');
    }

    $privateDirectory = $documentRoot . DIRECTORY_SEPARATOR . 'blog-private';
    $configPath = $privateDirectory . DIRECTORY_SEPARATOR . 'config.php';
    if (!is_file($configPath) || !is_readable($configPath)) {
        throw new RuntimeException('Blog configuration is unavailable.');
    }

    $loaded = require $configPath;
    if (!is_array($loaded) || empty($loaded['admin_password_hash']) || !is_string($loaded['admin_password_hash'])) {
        throw new RuntimeException('Blog configuration is unavailable.');
    }

    if (!is_dir($privateDirectory) && !@mkdir($privateDirectory, 0700, true) && !is_dir($privateDirectory)) {
        throw new RuntimeException('Blog storage is unavailable.');
    }

    if (!is_writable($privateDirectory)) {
        throw new RuntimeException('Blog storage is unavailable.');
    }

    $config = [
        'directory' => $privateDirectory,
        'admin_password_hash' => $loaded['admin_password_hash'],
    ];
    return $config;
}

function blog_send_security_headers()
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
}

function blog_json_response($payload, $statusCode = 200)
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    blog_send_security_headers();
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function blog_with_store($callback)
{
    $config = blog_private_config();
    $directory = $config['directory'];
    $storePath = $directory . DIRECTORY_SEPARATOR . 'articles.json';
    $lockPath = $directory . DIRECTORY_SEPARATOR . 'articles.lock';
    $lock = @fopen($lockPath, 'c+');
    if (!$lock || !flock($lock, LOCK_EX)) {
        if (is_resource($lock)) fclose($lock);
        throw new RuntimeException('Blog storage is unavailable.');
    }

    try {
        if (!is_file($storePath)) {
            $written = @file_put_contents($storePath, "[]\n", LOCK_EX);
            if ($written === false) throw new RuntimeException('Blog storage is unavailable.');
        }

        $raw = @file_get_contents($storePath);
        $posts = $raw === false ? null : json_decode($raw, true);
        if (!is_array($posts) || json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('Blog storage is unavailable.');
        }

        $result = $callback($posts);
        if (!is_array($result) || !array_key_exists('result', $result)) {
            throw new RuntimeException('Blog storage is unavailable.');
        }

        if (!empty($result['write'])) {
            $encoded = json_encode($result['posts'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($encoded === false) throw new RuntimeException('Blog storage is unavailable.');
            $temporaryPath = @tempnam($directory, '.articles-');
            if ($temporaryPath === false) throw new RuntimeException('Blog storage is unavailable.');
            $written = @file_put_contents($temporaryPath, $encoded . "\n", LOCK_EX);
            if ($written === false || !@rename($temporaryPath, $storePath)) {
                @unlink($temporaryPath);
                throw new RuntimeException('Blog storage is unavailable.');
            }
        }

        return $result['result'];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function blog_read_all_posts()
{
    return blog_with_store(function ($posts) {
        return ['result' => $posts, 'write' => false];
    });
}

function blog_published_posts()
{
    $posts = array_values(array_filter(blog_read_all_posts(), function ($post) {
        return is_array($post) && ($post['status'] ?? '') === 'published';
    }));
    usort($posts, function ($left, $right) {
        return strcmp((string) ($right['publishedAt'] ?? ''), (string) ($left['publishedAt'] ?? ''));
    });
    return array_map('blog_public_post', $posts);
}

function blog_public_post($post)
{
    return [
        'id' => (string) ($post['id'] ?? ''),
        'title' => (string) ($post['title'] ?? ''),
        'slug' => (string) ($post['slug'] ?? ''),
        'excerpt' => (string) ($post['excerpt'] ?? ''),
        'bodyHtml' => blog_sanitize_html((string) ($post['bodyHtml'] ?? '')),
        'seoTitle' => (string) ($post['seoTitle'] ?? ''),
        'seoDescription' => (string) ($post['seoDescription'] ?? ''),
        'publishedAt' => (string) ($post['publishedAt'] ?? ''),
        'updatedAt' => (string) ($post['updatedAt'] ?? ''),
    ];
}

function blog_sanitize_html($html)
{
    $html = blog_char_substr((string) $html, 250000);
    if (!class_exists('DOMDocument')) {
        return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    $previousErrors = libxml_use_internal_errors(true);
    $document = new DOMDocument('1.0', 'UTF-8');
    $document->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body><div id="blog-root">' . $html . '</div></body></html>', LIBXML_NONET | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previousErrors);

    $body = $document->getElementsByTagName('body')->item(0);
    $container = $body ? $body->getElementsByTagName('div')->item(0) : null;
    if (!$container) return '';

    blog_clean_html_children($container);
    $output = '';
    foreach ($container->childNodes as $child) {
        $output .= $document->saveHTML($child);
    }
    return $output;
}

function blog_clean_html_children($parent)
{
    $allowed = ['a', 'blockquote', 'br', 'code', 'em', 'h2', 'h3', 'h4', 'hr', 'i', 'li', 'ol', 'p', 'pre', 'strong', 'ul'];
    $dropWithContent = ['audio', 'embed', 'iframe', 'object', 'script', 'style', 'svg', 'template', 'video'];
    $children = [];
    foreach ($parent->childNodes as $child) $children[] = $child;

    foreach ($children as $child) {
        if ($child->nodeType === XML_COMMENT_NODE) {
            $parent->removeChild($child);
            continue;
        }
        if ($child->nodeType !== XML_ELEMENT_NODE) continue;

        $tag = strtolower($child->nodeName);
        if (in_array($tag, $dropWithContent, true)) {
            $parent->removeChild($child);
            continue;
        }

        blog_clean_html_children($child);
        if (!in_array($tag, $allowed, true)) {
            while ($child->firstChild) $parent->insertBefore($child->firstChild, $child);
            $parent->removeChild($child);
            continue;
        }

        $href = $tag === 'a' ? trim((string) $child->getAttribute('href')) : '';
        $title = $tag === 'a' ? trim((string) $child->getAttribute('title')) : '';
        while ($child->attributes->length > 0) {
            $child->removeAttributeNode($child->attributes->item(0));
        }

        if ($tag === 'a') {
            if ($href !== '' && blog_is_safe_href($href)) {
                $child->setAttribute('href', $href);
                if (preg_match('/^https?:\/\//i', $href)) {
                    $child->setAttribute('target', '_blank');
                    $child->setAttribute('rel', 'noopener noreferrer');
                }
            }
            if ($title !== '') $child->setAttribute('title', substr($title, 0, 180));
        }
    }
}

function blog_is_safe_href($href)
{
    if ($href === '' || preg_match('/[\x00-\x20]/', $href) || strpos($href, '//') === 0) return false;
    if ($href[0] === '/' || $href[0] === '#') return true;
    $parts = parse_url($href);
    if (!is_array($parts) || empty($parts['scheme'])) return true;
    return in_array(strtolower($parts['scheme']), ['http', 'https', 'mailto'], true);
}

function blog_slug_is_valid($slug)
{
    return is_string($slug) && strlen($slug) <= 240 && preg_match('/^[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*$/u', $slug) === 1;
}

function blog_plain_text($value, $maxLength = 320)
{
    $text = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/u', ' ', trim($text));
    return blog_char_substr($text, $maxLength);
}

function blog_char_length($text)
{
    $text = (string) $text;
    if (function_exists('mb_strlen')) return mb_strlen($text, 'UTF-8');
    if (preg_match_all('/./us', $text, $characters) === false) return strlen($text);
    return count($characters[0]);
}

function blog_char_substr($text, $maximum)
{
    $text = (string) $text;
    if (function_exists('mb_substr')) return mb_substr($text, 0, $maximum, 'UTF-8');
    if (preg_match('/^.{0,' . (int) $maximum . '}/us', $text, $match)) return $match[0];
    return substr($text, 0, $maximum);
}

function blog_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
