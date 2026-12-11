<?php
/**
 * 统一文章与动态加载器 — 从 Markdown Front-Matter 自动读取元数据
 *
 * 约定：
 *   - 中文原文置于 posts/<id>.md（文件名即文章 ID，仅允许字母/数字/连字符）
 *   - 英文译文置于 posts/en/<id>.md（存在且未标记 draft/reserved 时在英文版展示）
 *   - 顶部 YAML Front-Matter 字段：
 *       title:   文章标题（缺省时取正文首个 # 标题或文件名）
 *       summary: 一两句话的简介（兼容 description；缺省时取首段正文）
 *       date:    YYYY-MM-DD（缺省时取文件修改时间）
 *       tags:    [标签1, 标签2] 或多行 YAML 列表
 *       type:    article（默认普通文章）或 titan-hymns 等特殊交互类型
 *       atlas:   特殊类型配套 JSON 文件名（如 titan-hymns.json）
 *       draft:   true 时跳过不发布
 *       timeline: false 时不自动生成动态条目
 *       order:   同日期文章的排序权重（越小越靠前）
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Direct access not permitted');
}

/**
 * 解析 YAML 风格单值标量。
 */
function parseFrontMatterScalar(string $raw): string
{
    $v = trim($raw);
    $len = strlen($v);
    if ($len >= 2 && $v[0] === '"' && $v[$len - 1] === '"') {
        $decoded = json_decode($v, true);
        if (is_string($decoded)) {
            return $decoded;
        }
        $inner = substr($v, 1, -1);
        return strtr($inner, ['\\"' => '"', '\\\\' => '\\', '\\n' => "\n", '\\r' => "\r", '\\t' => "\t"]);
    }
    if ($len >= 2 && $v[0] === "'" && $v[$len - 1] === "'") {
        return str_replace("''", "'", substr($v, 1, -1));
    }
    return $v;
}

/**
 * 解析行内数组：[a, b, "c, d"]。
 */
function parseFrontMatterInlineArray(string $raw): array
{
    $inner = trim(substr(trim($raw), 1, -1));
    if ($inner === '') {
        return [];
    }
    $items = [];
    $buf = '';
    $quote = null;
    $len = strlen($inner);
    for ($i = 0; $i < $len; $i++) {
        $ch = $inner[$i];
        if ($quote !== null) {
            if ($quote === '"' && $ch === '\\' && $i + 1 < $len) {
                $buf .= $ch . $inner[$i + 1];
                $i++;
                continue;
            }
            if ($quote === "'" && $ch === "'" && $i + 1 < $len && $inner[$i + 1] === "'") {
                $buf .= "''";
                $i++;
                continue;
            }
            $buf .= $ch;
            if ($ch === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($ch === '"' || $ch === "'") {
            $quote = $ch;
            $buf .= $ch;
            continue;
        }
        if ($ch === ',') {
            $val = trim(parseFrontMatterScalar($buf));
            if ($val !== '') {
                $items[] = $val;
            }
            $buf = '';
            continue;
        }
        $buf .= $ch;
    }
    $last = trim(parseFrontMatterScalar($buf));
    if ($last !== '') {
        $items[] = $last;
    }
    return $items;
}

/**
 * 解析 Markdown 文件顶部的 YAML Front-Matter 与正文。
 *
 * @return array{meta: array<string, mixed>, body: string}
 */
function parseFrontMatter(string $raw): array
{
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
    if (!preg_match('/\A---\r?\n(.*?)\r?\n---(?:\r?\n|\z)(.*)\z/s', $text, $m)) {
        return ['meta' => [], 'body' => $text];
    }

    $yaml = $m[1];
    $body = $m[2];
    $meta = [];
    $currentListKey = null;

    foreach (preg_split('/\r?\n/', $yaml) as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        if ($currentListKey !== null && preg_match('/^\s*-\s+(.+)$/', $line, $lm)) {
            $item = trim(parseFrontMatterScalar($lm[1]));
            if ($item !== '') {
                $meta[$currentListKey][] = $item;
            }
            continue;
        }
        $currentListKey = null;

        if (!preg_match('/^([A-Za-z0-9_-]+)\s*:\s*(.*)$/', $line, $kv)) {
            continue;
        }
        $key = $kv[1];
        $valRaw = trim($kv[2]);

        if ($valRaw === '') {
            $meta[$key] = [];
            $currentListKey = $key;
            continue;
        }
        if ($valRaw[0] === '[' && str_ends_with($valRaw, ']')) {
            $meta[$key] = parseFrontMatterInlineArray($valRaw);
            continue;
        }
        $lower = strtolower($valRaw);
        if ($lower === 'true') {
            $meta[$key] = true;
            continue;
        }
        if ($lower === 'false') {
            $meta[$key] = false;
            continue;
        }
        if (preg_match('/^-?\d+$/', $valRaw)) {
            $meta[$key] = (int) $valRaw;
            continue;
        }
        $meta[$key] = parseFrontMatterScalar($valRaw);
    }

    return ['meta' => $meta, 'body' => $body];
}

/**
 * 统计 Markdown 正文字数（中文按汉字计，英文按词计）。
 */
function countMarkdownWords(string $body): int
{
    $clean = preg_replace('/```[\s\S]*?```/', ' ', $body) ?? $body;
    $clean = preg_replace('/<[^>]+>/', ' ', $clean) ?? $clean;
    $clean = preg_replace('/!\[[^\]]*\]\([^)]*\)/', ' ', $clean) ?? $clean;
    $clean = preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $clean) ?? $clean;
    $clean = preg_replace('/[#*`~\[\]()>|_-]+/', ' ', $clean) ?? $clean;

    $cjkCount = preg_match_all('/\p{Han}/u', $clean);
    $noCjk = preg_replace('/\p{Han}+/u', ' ', $clean) ?? $clean;
    $latinCount = preg_match_all('/[A-Za-z0-9]+(?:[\'’-][A-Za-z0-9]+)*/', $noCjk);

    return (int) $cjkCount + (int) $latinCount;
}

function extractFallbackTitle(string $body, string $fallbackId): string
{
    if (preg_match('/^\s*#\s+(.+)$/m', $body, $m)) {
        return trim($m[1]);
    }
    return $fallbackId;
}

function extractFallbackSummary(string $body): string
{
    $lines = preg_split('/\r?\n/', $body) ?: [];
    $para = [];
    $inFence = false;

    foreach ($lines as $line) {
        $t = trim($line);
        if (str_starts_with($t, '```')) {
            $inFence = !$inFence;
            continue;
        }
        if ($inFence) {
            continue;
        }
        if ($t === '') {
            if (!empty($para)) {
                break;
            }
            continue;
        }
        if (preg_match('/^(#{1,6}\s|---|===|\*\*\*)/', $t)) {
            if (!empty($para)) {
                break;
            }
            continue;
        }
        $t = preg_replace('/^\s*>\s?/', '', $t) ?? $t;
        $para[] = $t;
    }

    $text = implode(' ', $para);
    $text = preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $text) ?? $text;
    $text = preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $text) ?? $text;
    $text = preg_replace('/[*_`~]+/', '', $text) ?? $text;
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

    if ($text === '') {
        return '';
    }
    if (mb_strlen($text, 'UTF-8') > 120) {
        return mb_substr($text, 0, 117, 'UTF-8') . '…';
    }
    return $text;
}

function normalizeTagsList(mixed $rawTags): array
{
    if (is_string($rawTags)) {
        $rawTags = array_map('trim', explode(',', $rawTags));
    }
    if (!is_array($rawTags)) {
        return [];
    }
    $out = [];
    foreach ($rawTags as $t) {
        $s = trim((string) $t);
        if ($s !== '') {
            $out[] = $s;
        }
    }
    return array_values(array_unique($out));
}

function normalizePostDate(mixed $rawDate, int $mtime): string
{
    $s = trim((string) $rawDate);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        return $s;
    }
    return date('Y-m-d', $mtime);
}

/**
 * 扫描并加载全部已发布文章（含英文译文状态）。
 * 同一请求内通过静态缓存复用。
 *
 * @return array<int, array<string, mixed>>
 */
function loadAllPosts(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $postsDir = __DIR__ . '/../../posts';
    $enDir    = $postsDir . '/en';
    $posts    = [];

    $entries = @scandir($postsDir);
    if ($entries === false) {
        $cache = [];
        return $cache;
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
            continue;
        }
        if (strcasecmp($entry, 'README.md') === 0 || !str_ends_with(strtolower($entry), '.md')) {
            continue;
        }
        $id = substr($entry, 0, -3);
        if (!preg_match('/^[a-zA-Z0-9-]{1,100}$/', $id)) {
            continue;
        }
        $fullPath = $postsDir . '/' . $entry;
        if (!is_file($fullPath) || !is_readable($fullPath)) {
            continue;
        }
        $raw = @file_get_contents($fullPath);
        if ($raw === false) {
            continue;
        }

        $parsed = parseFrontMatter($raw);
        $meta   = $parsed['meta'];
        $body   = $parsed['body'];
        if (($meta['draft'] ?? false) === true) {
            continue;
        }

        $mtime   = (int) (@filemtime($fullPath) ?: time());
        $title   = trim((string) ($meta['title'] ?? ''));
        if ($title === '') {
            $title = extractFallbackTitle($body, $id);
        }
        $summary = trim((string) ($meta['summary'] ?? ($meta['description'] ?? '')));
        if ($summary === '') {
            $summary = extractFallbackSummary($body);
        }
        $date = normalizePostDate($meta['date'] ?? '', $mtime);
        $tags = normalizeTagsList($meta['tags'] ?? []);
        $type = trim((string) ($meta['type'] ?? 'article'));
        if ($type === '') {
            $type = 'article';
        }
        $atlas = isset($meta['atlas']) ? trim((string) $meta['atlas']) : null;
        if ($atlas === '') {
            $atlas = null;
        }

        $enData = null;
        $hasEn  = false;
        $enPath = $enDir . '/' . $entry;
        if (is_file($enPath) && is_readable($enPath)) {
            $enRaw = @file_get_contents($enPath);
            if ($enRaw !== false) {
                $enParsed = parseFrontMatter($enRaw);
                $enMeta   = $enParsed['meta'];
                $enBody   = $enParsed['body'];
                $enStatus = strtolower(trim((string) ($enMeta['status'] ?? '')));
                if (($enMeta['draft'] ?? false) !== true && $enStatus !== 'reserved') {
                    $hasEn     = true;
                    $enTitle   = trim((string) ($enMeta['title'] ?? ''));
                    if ($enTitle === '') {
                        $enTitle = extractFallbackTitle($enBody, $title);
                    }
                    $enSummary = trim((string) ($enMeta['summary'] ?? ($enMeta['description'] ?? '')));
                    if ($enSummary === '') {
                        $enSummary = extractFallbackSummary($enBody);
                    }
                    $enDate = '';
                    if (!empty($enMeta['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string) $enMeta['date']))) {
                        $enDate = trim((string) $enMeta['date']);
                    }
                    $enData = [
                        'title'         => $enTitle,
                        'summary'       => $enSummary,
                        'tags'          => normalizeTagsList($enMeta['tags'] ?? []),
                        'date'          => $enDate !== '' ? $enDate : $date,
                        'wordCount'     => countMarkdownWords($enBody),
                        'filename'      => $entry,
                        'timelineTitle' => isset($enMeta['timeline_title']) ? trim((string) $enMeta['timeline_title']) : null,
                        'timelineDesc'  => isset($enMeta['timeline_desc']) ? trim((string) $enMeta['timeline_desc']) : null,
                    ];
                }
            }
        }

        $posts[] = [
            'id'            => $id,
            'filename'      => $entry,
            'title'         => $title,
            'summary'       => $summary,
            'date'          => $date,
            'tags'          => $tags,
            'type'          => $type,
            'atlas'         => $atlas,
            'wordCount'     => countMarkdownWords($body),
            'hasEn'         => $hasEn,
            'en'            => $enData,
            'timeline'      => ($meta['timeline'] ?? true) !== false,
            'timelineTitle' => isset($meta['timeline_title']) ? trim((string) $meta['timeline_title']) : null,
            'timelineDesc'  => isset($meta['timeline_desc']) ? trim((string) $meta['timeline_desc']) : null,
            'order'         => isset($meta['order']) ? (int) $meta['order'] : 9999,
            '_mtime'        => $mtime,
        ];
    }

    usort($posts, static function (array $a, array $b): int {
        $d = strcmp($b['date'], $a['date']);
        if ($d !== 0) return $d;
        $o = $a['order'] <=> $b['order'];
        if ($o !== 0) return $o;
        $m = $b['_mtime'] <=> $a['_mtime'];
        if ($m !== 0) return $m;
        return strcmp($a['id'], $b['id']);
    });

    $cache = $posts;
    return $cache;
}

/**
 * 供前端 JSON API 返回的精简文章数组。
 */
function loadAllPostsForApi(): array
{
    return array_map(static function (array $p): array {
        $en = null;
        if ($p['hasEn'] && is_array($p['en'])) {
            $en = [
                'title'     => $p['en']['title'],
                'summary'   => $p['en']['summary'],
                'tags'      => $p['en']['tags'],
                'date'      => $p['en']['date'],
                'wordCount' => $p['en']['wordCount'],
                'filename'  => $p['en']['filename'],
            ];
        }
        return [
            'id'        => $p['id'],
            'filename'  => $p['filename'],
            'title'     => $p['title'],
            'summary'   => $p['summary'],
            'date'      => $p['date'],
            'tags'      => $p['tags'],
            'wordCount' => $p['wordCount'],
            'type'      => $p['type'],
            'atlas'     => $p['atlas'],
            'hasEn'     => $p['hasEn'],
            'en'        => $en,
        ];
    }, loadAllPosts());
}

function findPostById(string $id): ?array
{
    if ($id === '' || !preg_match('/^[a-zA-Z0-9-]{1,100}$/', $id)) {
        return null;
    }
    foreach (loadAllPosts() as $post) {
        if ($post['id'] === $id) {
            return $post;
        }
    }
    return null;
}

/**
 * 合并手工里程碑（data/timeline*.json）与文章自动生成的动态条目。
 * 英文模式只包含拥有英文译文的文章。
 */
function loadTimeline(string $lang = 'zh'): array
{
    $isEn = ($lang === 'en');
    $manualFile = __DIR__ . '/../../data/' . ($isEn ? 'timeline.en.json' : 'timeline.json');
    $manualItems = [];

    if (is_file($manualFile) && is_readable($manualFile)) {
        $decoded = json_decode((string) file_get_contents($manualFile), true);
        if (is_array($decoded)) {
            foreach ($decoded as $idx => $entry) {
                if (!is_array($entry) || ($entry['type'] ?? '') === 'post') {
                    continue;
                }
                $manualItems[] = [
                    'date'        => (string) ($entry['date'] ?? ''),
                    'title'       => (string) ($entry['title'] ?? ''),
                    'description' => (string) ($entry['description'] ?? ''),
                    'type'        => (string) ($entry['type'] ?? 'milestone'),
                    'link'        => $entry['link'] ?? null,
                    '_isPost'     => 0,
                    '_order'      => (int) $idx,
                ];
            }
        }
    }

    $postItems = [];
    foreach (loadAllPosts() as $idx => $p) {
        if ($p['timeline'] === false) {
            continue;
        }
        if ($isEn) {
            if (!$p['hasEn'] || !is_array($p['en'])) {
                continue;
            }
            $en = $p['en'];
            $postItems[] = [
                'date'        => $en['date'] ?: $p['date'],
                'title'       => !empty($en['timelineTitle']) ? $en['timelineTitle'] : ('Published "' . $en['title'] . '"'),
                'description' => !empty($en['timelineDesc']) ? $en['timelineDesc'] : $en['summary'],
                'type'        => 'post',
                'link'        => '#post/' . $p['id'],
                '_isPost'     => 1,
                '_order'      => (int) $idx,
            ];
        } else {
            $postItems[] = [
                'date'        => $p['date'],
                'title'       => !empty($p['timelineTitle']) ? $p['timelineTitle'] : ('发布了新文章《' . $p['title'] . '》'),
                'description' => !empty($p['timelineDesc']) ? $p['timelineDesc'] : $p['summary'],
                'type'        => 'post',
                'link'        => '#post/' . $p['id'],
                '_isPost'     => 1,
                '_order'      => (int) $idx,
            ];
        }
    }

    $merged = array_merge($manualItems, $postItems);
    usort($merged, static function (array $a, array $b): int {
        $d = strcmp($b['date'], $a['date']);
        if ($d !== 0) return $d;
        $p = $a['_isPost'] <=> $b['_isPost'];
        if ($p !== 0) return $p;
        return $a['_order'] <=> $b['_order'];
    });

    return array_map(static function (array $it): array {
        return [
            'date'        => $it['date'],
            'title'       => $it['title'],
            'description' => $it['description'],
            'type'        => $it['type'],
            'link'        => $it['link'],
        ];
    }, $merged);
}
