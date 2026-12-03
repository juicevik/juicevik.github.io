<?php

require_once __DIR__ . '/lib.php';

try {
    $posts = blog_published_posts();
} catch (Throwable $error) {
    blog_json_response(['error' => 'Блог временно недоступен.'], 503);
}

$slug = isset($_GET['slug']) ? (string) $_GET['slug'] : '';
if ($slug !== '') {
    if (!blog_slug_is_valid($slug)) blog_json_response(['error' => 'Статья не найдена.'], 404);
    foreach ($posts as $post) {
        if (hash_equals((string) $post['slug'], $slug)) {
            blog_json_response(['post' => $post]);
        }
    }
    blog_json_response(['error' => 'Статья не найдена.'], 404);
}

blog_json_response(['posts' => array_map(function ($post) {
    unset($post['bodyHtml'], $post['seoTitle'], $post['seoDescription']);
    return $post;
}, $posts)]);
