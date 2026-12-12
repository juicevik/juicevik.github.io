<?php

require_once __DIR__ . '/blog-api/lib.php';

function blog_router_meta($html, $kind, $content)
{
    $content = blog_escape($content);
    $updated = false;
    $html = preg_replace_callback('/<meta\b[^>]*>/i', function ($match) use ($kind, $content, &$updated) {
        $tag = $match[0];
        if (!preg_match('/\b' . preg_quote($kind[0], '/') . '\s*=\s*["\']' . preg_quote($kind[1], '/') . '["\']/i', $tag)) {
            return $tag;
        }
        $updated = true;
        if (preg_match('/\bcontent\s*=\s*(["\']).*?\1/i', $tag)) {
            return preg_replace_callback('/\bcontent\s*=\s*(["\']).*?\1/i', function () use ($content) {
                return 'content="' . $content . '"';
            }, $tag, 1);
        }
        return preg_replace('/\s*\/?>$/', ' content="' . $content . '">', $tag, 1);
    }, $html);
    if (!$updated) {
        $html = preg_replace('/<\/head>/i', '<meta ' . $kind[0] . '="' . blog_escape($kind[1]) . '" content="' . $content . '"></head>', $html, 1);
    }
    return $html;
}

function blog_router_title($html, $title)
{
    $escaped = blog_escape($title);
    return preg_replace_callback('/<title\b[^>]*>.*?<\/title>/is', function () use ($escaped) {
        return '<title>' . $escaped . '</title>';
    }, $html, 1);
}

$indexPath = __DIR__ . DIRECTORY_SEPARATOR . 'index.html';
if (!is_file($indexPath) || !is_readable($indexPath)) {
    http_response_code(503);
    echo 'Сайт временно недоступен.';
    exit;
}

$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/blog'), PHP_URL_PATH) ?: '/blog';
$requestPath = preg_replace('#/+#', '/', $requestPath);
$segments = array_values(array_filter(explode('/', trim($requestPath, '/')), 'strlen'));
$isBlogIndex = count($segments) === 1 && $segments[0] === 'blog';
$slug = $isBlogIndex ? '' : rawurldecode((string) ($segments[1] ?? ''));
$post = null;
$unavailable = false;

if (!$isBlogIndex) {
    if (count($segments) !== 2 || !blog_slug_is_valid($slug)) {
        http_response_code(404);
    } else {
        try {
            foreach (blog_published_posts() as $candidate) {
                if (hash_equals((string) $candidate['slug'], $slug)) {
                    $post = $candidate;
                    break;
                }
            }
            if (!$post) http_response_code(404);
        } catch (Throwable $error) {
            $unavailable = true;
            http_response_code(503);
        }
    }
}

$title = $post
    ? (($post['seoTitle'] ?: $post['title']) . ' - Блог Виктора Калякина')
    : ($isBlogIndex ? 'Блог - Viktor Kalyakin' : ($unavailable ? 'Блог временно недоступен - Viktor Kalyakin' : 'Статья не найдена - Блог Viktor Kalyakin'));
$description = $post
    ? ($post['seoDescription'] ?: $post['excerpt'])
    : ($isBlogIndex ? 'Статьи Виктора Калякина о разработке сайтов, SEO, автоматизации, CMS и веб-технологиях.' : 'Запрошенная статья не найдена в блоге Виктора Калякина.');
$description = blog_plain_text($description, 320);
$canonicalPath = $post ? '/blog/' . rawurlencode((string) $post['slug']) : '/blog';
$canonicalUrl = 'https://kalyakin.is-a.dev' . $canonicalPath;

$html = file_get_contents($indexPath);
$html = blog_router_title($html, $title);
$html = blog_router_meta($html, ['name', 'description'], $description);
$html = blog_router_meta($html, ['name', 'robots'], $post || $isBlogIndex ? 'index, follow' : 'noindex, follow');
$html = blog_router_meta($html, ['property', 'og:title'], $title);
$html = blog_router_meta($html, ['property', 'og:description'], $description);
$html = blog_router_meta($html, ['property', 'og:url'], $canonicalUrl);
$html = blog_router_meta($html, ['property', 'og:type'], $post ? 'article' : 'website');
$html = blog_router_meta($html, ['name', 'twitter:title'], $title);
$html = blog_router_meta($html, ['name', 'twitter:description'], $description);
$html = preg_replace('/<link\s+rel="alternate"[^>]*\/?\s*>/i', '', $html);
$html = preg_replace('/<link\s+rel="canonical"[^>]*\/?\s*>/i', '<link rel="canonical" href="' . blog_escape($canonicalUrl) . '">', $html, 1);
$html = preg_replace('/<\/head>/i', '<link rel="alternate" hreflang="ru" href="' . blog_escape($canonicalUrl) . '"><link rel="alternate" hreflang="x-default" href="' . blog_escape($canonicalUrl) . '"></head>', $html, 1);

if ($post) {
    $structuredData = [
        '@context' => 'https://schema.org',
        '@type' => 'BlogPosting',
        'headline' => $post['title'],
        'description' => $description,
        'datePublished' => $post['publishedAt'],
        'dateModified' => $post['updatedAt'],
        'mainEntityOfPage' => $canonicalUrl,
        'author' => ['@type' => 'Person', 'name' => 'Viktor Kalyakin'],
        'publisher' => ['@type' => 'Person', 'name' => 'Viktor Kalyakin'],
    ];
    $json = json_encode($structuredData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $html = preg_replace('/<\/head>/i', '<script type="application/ld+json">' . $json . '</script></head>', $html, 1);
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: ' . ($post || $isBlogIndex ? 'index, follow' : 'noindex, follow'));
echo $html;
