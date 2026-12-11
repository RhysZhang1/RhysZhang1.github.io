<?php
/**
 * 文章与动态数据 API
 *   GET ?action=posts              — 自动扫描 posts/*.md 与 posts/en/*.md 返回元数据列表
 *   GET ?action=timeline&lang=zh|en — 自动合并里程碑与文章发布记录返回动态列表
 */

require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/content.php';

sendSecurityHeaders();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');

$action = $_GET['action'] ?? '';

if ($action === 'posts') {
    echo json_encode(
        ['ok' => true, 'posts' => loadAllPostsForApi()],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

if ($action === 'timeline') {
    $lang = ($_GET['lang'] ?? 'zh') === 'en' ? 'en' : 'zh';
    echo json_encode(
        ['ok' => true, 'items' => loadTimeline($lang)],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => 'invalid_action'], JSON_UNESCAPED_UNICODE);
