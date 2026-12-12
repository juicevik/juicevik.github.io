<?php

require_once __DIR__ . '/blog-api/lib.php';

try {
    $posts = blog_published_posts();
} catch (Throwable $error) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Blog sitemap is temporarily unavailable.';
    exit;
}

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
$xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
$entries = [['loc' => 'https://kalyakin.is-a.dev/blog', 'lastmod' => gmdate('Y-m-d')]];
foreach ($posts as $post) {
    $lastmod = !empty($post['updatedAt']) ? substr((string) $post['updatedAt'], 0, 10) : substr((string) $post['publishedAt'], 0, 10);
    $entries[] = [
        'loc' => 'https://kalyakin.is-a.dev/blog/' . rawurlencode((string) $post['slug']),
        'lastmod' => $lastmod,
    ];
}

foreach ($entries as $entry) {
    $xml .= "  <url>\n";
    $xml .= '    <loc>' . htmlspecialchars($entry['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc>\n";
    $xml .= '    <lastmod>' . htmlspecialchars($entry['lastmod'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</lastmod>\n";
    $xml .= "  </url>\n";
}
$xml .= "</urlset>\n";
echo $xml;
