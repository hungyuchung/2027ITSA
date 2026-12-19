<?php
// 共用：環境變數、資料庫、AI 呼叫、工具函式
date_default_timezone_set('Asia/Taipei');
session_start();

// 讀取環境變數：優先使用系統環境變數，其次為專案根目錄 .env（不提交，請參考 .env.example）
$GLOBALS['__ENV'] = [];
function load_env_file() {
    $f = dirname(__DIR__) . '/.env';
    if (!is_file($f)) $f = dirname(__DIR__) . '/.env.txt'; // Windows 記事本常被存成 .env.txt
    if (!is_file($f)) return;
    $raw = file_get_contents($f);
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);           // 去除 UTF-8 BOM
    if (substr($raw, 0, 2) === "\xFF\xFE") $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE'); // 記事本 Unicode
    foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = array_map('trim', explode('=', $line, 2));
        $GLOBALS['__ENV'][$k] = trim($v, "\"'");
    }
}
load_env_file();
// 優先順序：系統環境變數 > .env 檔
function env($k, $def = '') {
    foreach ([getenv($k), $_SERVER[$k] ?? false, $_ENV[$k] ?? false, $GLOBALS['__ENV'][$k] ?? false] as $v) {
        if ($v !== false && $v !== null && $v !== '') return $v;
    }
    return $def;
}
function db() {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO(
        'mysql:host=' . env('DB_HOST', 'localhost') . ';dbname=' . env('DB_NAME', 'team053_q2') . ';charset=utf8mb4',
        env('DB_USER', 'root'), env('DB_PASS', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pdo->exec("SET time_zone = '+08:00'");
    return $pdo;
}
function q($sql, $p = []) { $s = db()->prepare($sql); $s->execute($p); return $s; }
function now() { return date('Y-m-d H:i:s'); }

function out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail($msg, $code = 400) { out(['ok' => false, 'error' => $msg], $code); }
function input() {
    static $d = null;
    if ($d !== null) return $d;
    $raw = file_get_contents('php://input');
    $j = json_decode($raw, true);
    $d = is_array($j) ? $j : $_POST;
    return $d;
}
function require_teacher() {
    if (empty($_SESSION['teacher'])) fail('未登入或權限不足', 401);
}

// ---------- AI：OpenAI 相容介面，由後端讀取 AI_API_KEY / AI_BASE_URL / AI_MODEL ----------
function ai_chat($messages, $temperature = 0.4, $max_tokens = 1500) {
    $key = env('AI_API_KEY'); $base = rtrim(env('AI_BASE_URL'), '/'); $model = env('AI_MODEL');
    if ($key === '' || $base === '' || $model === '') {
        $f = dirname(__DIR__) . '/.env';
        throw new Exception('AI 環境變數未設定（AI_API_KEY / AI_BASE_URL / AI_MODEL）。' . (is_file($f) ? '已找到 .env 但缺少欄位，請檢查欄位名稱與格式。' : '找不到 ' . $f));
    }
    // AI_BASE_URL 可為 https://xxx/v1 或已含 /chat/completions
    $url = preg_match('#/chat/completions$#', $base) ? $base : $base . '/chat/completions';
    // 思考型模型會先消耗 token，上限至少 4096
    $max_tokens = max(4096, (int)$max_tokens);
    $payload = ['model' => $model, 'messages' => $messages, 'temperature' => $temperature, 'max_tokens' => $max_tokens];
    [$http, $res] = ai_post($url, $key, $payload);
    // 部分新模型（如推理模型）不接受 max_tokens／temperature：自動改用相容參數重試
    if ($http === 400 && preg_match('/max_tokens|temperature|max_completion_tokens/i', (string)$res)) {
        unset($payload['max_tokens'], $payload['temperature']);
        $payload['max_completion_tokens'] = max(4000, $max_tokens * 3);
        [$http, $res] = ai_post($url, $key, $payload);
    }
    $j = json_decode((string)$res, true);
    // 內容為空且因長度截斷：放大上限重試一次
    if ($http < 400 && empty($j['choices'][0]['message']['content']) && ($j['choices'][0]['finish_reason'] ?? '') === 'length') {
        if (isset($payload['max_completion_tokens'])) $payload['max_completion_tokens'] = 16000; else $payload['max_tokens'] = 16000;
        [$http, $res] = ai_post($url, $key, $payload);
        $j = json_decode((string)$res, true);
    }
    if ($http >= 400 || !isset($j['choices'][0]['message']['content'])) {
        throw new Exception('AI 回應錯誤（HTTP ' . $http . '）：' . mb_substr((string)$res, 0, 300));
    }
    $c = $j['choices'][0]['message']['content'];
    if (is_array($c)) $c = implode('', array_map(fn($p) => $p['text'] ?? '', $c));
    return (string)$c;
}
function ai_post($url, $key, $payload) {
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $key];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180, CURLOPT_CONNECTTIMEOUT => 20]);
        $res = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new Exception('AI 連線失敗：' . $err);
        return [$http, $res];
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => 180, 'ignore_errors' => true]]);
    $res = @file_get_contents($url, false, $ctx);
    $http = 0;
    if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) $http = (int)$m[1];
    if ($res === false) throw new Exception('AI 連線失敗');
    return [$http, $res];
}
// 要求 AI 回傳 JSON，並容錯解析
function ai_json($system, $user, $temperature = 0.4, $max_tokens = 1800, $tries = 2) {
    $last = null;
    for ($i = 0; $i < $tries; $i++) {
        $txt = ai_chat([
            ['role' => 'system', 'content' => $system . "\n只輸出一個 JSON 物件，不要輸出任何其他文字或 markdown。"],
            ['role' => 'user', 'content' => $user],
        ], $temperature, $max_tokens);
        $j = parse_json_loose($txt);
        if (is_array($j)) return $j;
        $last = $txt;
    }
    throw new Exception('AI 回傳格式無法解析：' . mb_substr((string)$last, 0, 200));
}
function parse_json_loose($txt) {
    $txt = trim(preg_replace('/^```(?:json)?|```$/m', '', trim($txt)));
    $j = json_decode($txt, true);
    if (is_array($j)) return $j;
    $s = strpos($txt, '{'); $e = strrpos($txt, '}');
    if ($s !== false && $e > $s) { $j = json_decode(substr($txt, $s, $e - $s + 1), true); if (is_array($j)) return $j; }
    return null;
}

// ---------- 共用工具 ----------
function norm_text($s) { return mb_strtolower(preg_replace('/\s+/u', ' ', trim((string)$s))); }
function diff_name($d) { return [1 => '基礎', 2 => '中等', 3 => '進階'][(int)$d] ?? '中等'; }
function level_of($total, $first) {
    if ($total <= 0) return '尚未評估';
    $r = $first / $total * 100;
    if ($r >= 80) return '專業';
    if ($r >= 60) return '普通';
    return '需加強';
}
function rate_text($total, $first) { return $total > 0 ? number_format($first / $total * 100, 1) . '%' : '尚無作答資料'; }

// 取得某次學習所選頁面的教材文字
function session_pages_text($sess) {
    $pages = array_map('intval', explode(',', $sess['pages_list']));
    $rows = q('SELECT page_no, content FROM material_pages WHERE material_id=? ORDER BY page_no', [$sess['material_id']])->fetchAll();
    $out = []; $map = [];
    foreach ($rows as $r) if (in_array((int)$r['page_no'], $pages, true)) { $out[] = "【第 {$r['page_no']} 頁】\n" . $r['content']; $map[(int)$r['page_no']] = $r['content']; }
    return [implode("\n\n", $out), $map];
}

// 計算某次學習的統計
function session_stats($sid) {
    $r = q("SELECT COUNT(first_choice) AS total, COALESCE(SUM(first_correct=1),0) AS first_ok, COALESCE(SUM(retry_correct=1),0) AS retry_ok
            FROM questions WHERE session_id=? AND first_choice IS NOT NULL", [$sid])->fetch();
    return ['total' => (int)$r['total'], 'first_ok' => (int)$r['first_ok'], 'retry_ok' => (int)$r['retry_ok']];
}
