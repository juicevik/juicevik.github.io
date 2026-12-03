<?php

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

$indexPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'index.html';
if (!is_file($indexPath) || !is_readable($indexPath)) {
    http_response_code(503);
    echo 'Сайт временно недоступен.';
    exit;
}

$html = file_get_contents($indexPath);
$html = preg_replace('/<title>.*?<\/title>/is', '<title>Вход в блог - Viktor Kalyakin</title>', $html, 1);
$html = preg_replace('/<meta\s+name="robots"\s+content="[^"]*"\s*\/?\s*>/i', '<meta name="robots" content="noindex, nofollow">', $html, 1);
$html = preg_replace('/<link\s+rel="canonical"[^>]*\/?\s*>/i', '', $html, 1);
echo $html;
