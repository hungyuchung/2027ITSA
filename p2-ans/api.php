<?php
require __DIR__ . '/inc/core.php';
@set_time_limit(300);

$action = $_GET['action'] ?? '';
// 只有登入／登出需要寫入 session；其餘請求立即釋放 session 鎖，避免 AI 長時間呼叫卡住其他請求
if (!in_array($action, ['login', 'logout'], true)) session_write_close();
$in = input();

try {
    switch ($action) {
        // ================= 教師 =================
        case 'login':
            $u = trim($in['username'] ?? ''); $p = (string)($in['password'] ?? '');
            $t = q('SELECT * FROM teachers WHERE username=?', [$u])->fetch();
            if (!$t || !password_verify($p, $t['password_hash'])) { unset($_SESSION['teacher']); fail('帳號或密碼錯誤', 401); }
            session_regenerate_id(true);
            $_SESSION['teacher'] = $t['username'];
            out(['ok' => true, 'user' => $t['username']]);

        case 'logout':
            $_SESSION = []; session_destroy();
            out(['ok' => true]);

        case 'me':
            out(['ok' => true, 'teacher' => $_SESSION['teacher'] ?? null]);

        case 'ai_test':
            require_teacher();
            $t = microtime(true);
            $r = ai_chat([['role' => 'user', 'content' => '請只回覆：OK']], 0, 20);
            out(['ok' => true, 'reply' => $r, 'model' => env('AI_MODEL'), 'seconds' => round(microtime(true) - $t, 1)]);

        case 'upload':
            require_teacher();
            out(upload_material($in));

        case 'dashboard':
            require_teacher();
            out(dashboard($_GET['material_id'] ?? 'all', trim($_GET['q'] ?? '')));

        case 'student':
            require_teacher();
            out(student_history(trim($_GET['student_id'] ?? ''), $_GET['material_id'] ?? 'all'));

        case 'session_detail':
            require_teacher();
            out(session_detail((int)($_GET['session_id'] ?? 0)));

        // ================= 共用：教材清單（不含教材內文） =================
        case 'materials':
            $ms = q('SELECT id, version, title, filename, page_count, created_at FROM materials ORDER BY id DESC')->fetchAll();
            foreach ($ms as &$m) $m['units'] = q('SELECT id, seq, title, page_start, page_end FROM units WHERE material_id=? ORDER BY seq', [$m['id']])->fetchAll();
            out(['ok' => true, 'materials' => $ms]);

        // ================= 學生 =================
        case 'start':
            out(start_session($in));
        case 'state':
            out(session_state((int)($_GET['session_id'] ?? $in['session_id'] ?? 0)));
        case 'next':
        case 'answer':
        case 'reflect':
        case 'ask':
        case 'end':
            out(student_action($action, $in));

        default:
            fail('未知的操作');
    }
} catch (Throwable $e) {
    fail($e->getMessage(), 500);
}

// =====================================================================
// 教材上傳與解析
// =====================================================================
function upload_material($in) {
    if (empty($_FILES['pdf']) || $_FILES['pdf']['error'] !== UPLOAD_ERR_OK) fail('請選擇 PDF 檔案後重新上傳');
    $f = $_FILES['pdf'];
    $name = basename($f['name']);
    $head = file_get_contents($f['tmp_name'], false, null, 0, 5);
    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf' || $head !== '%PDF-') fail('檔案不是合法的 PDF，請重新上傳');

    $pages = json_decode($_POST['pages'] ?? '[]', true);
    $images = json_decode($_POST['images'] ?? '[]', true);
    if (!is_array($pages) || count($pages) === 0) fail('PDF 解析失敗（讀不到頁面），請重新上傳');
    $pageCount = count($pages);

    // 每頁文字
    $texts = [];
    foreach ($pages as $p) $texts[(int)$p['page']] = trim((string)($p['text'] ?? ''));

    // 含影像的頁面：以 AI 辨識影像中的文字並併入該頁內容
    if (is_array($images)) {
        foreach ($images as $img) {
            $pg = (int)($img['page'] ?? 0);
            $url = (string)($img['dataUrl'] ?? '');
            if (!$pg || strpos($url, 'data:image/') !== 0) continue;
            try {
                $ocr = ai_chat([
                    ['role' => 'system', 'content' => '你是教材影像文字辨識器。請逐字輸出圖片中可見的文字（保留原文語言，不翻譯、不解釋），表格請逐列輸出。'],
                    ['role' => 'user', 'content' => [
                        ['type' => 'text', 'text' => "這是教材第 {$pg} 頁的影像，請輸出其中所有文字。"],
                        ['type' => 'image_url', 'image_url' => ['url' => $url]],
                    ]],
                ], 0, 1500);
                $ocr = trim($ocr);
                if ($ocr !== '') $texts[$pg] = trim(($texts[$pg] ?? '') . "\n[影像文字]\n" . $ocr);
            } catch (Throwable $e) { /* 模型不支援影像時略過，保留文字層 */ }
        }
    }
    $total = 0; foreach ($texts as $t) $total += mb_strlen($t);
    if ($total < 30) fail('PDF 解析失敗（無法取得教材文字），請重新上傳');

    // 以 AI 辨識標題與學習單元
    $doc = '';
    foreach ($texts as $pg => $t) $doc .= "【第 {$pg} 頁】\n" . mb_substr($t, 0, 2500) . "\n\n";
    $sys = "你是教材結構分析助理。依教材實際內容辨識文件標題與主要學習單元及頁序。\n規則：\n"
         . "1. 封面頁、目錄、Questions/問答/謝謝頁不列為學習單元。\n"
         . "2. 每個學習單元是一段連續頁碼 page_start~page_end，單元之間不可重疊，依頁序排列；可依主題合理合併相鄰頁。\n"
         . "3. 所有含教學內容的頁面（包含表格頁、影像文字頁）都必須被某個單元涵蓋。\n"
         . "4. 單元名稱使用繁體中文，可保留英文術語。\n"
         . "輸出格式：{\"title\":\"文件標題\",\"units\":[{\"title\":\"單元名稱\",\"page_start\":2,\"page_end\":3}]}";
    $units = null; $title = ''; $why = '';
    for ($i = 0; $i < 2 && !$units; $i++) {
        try {
            $j = ai_json($sys, "教材共 {$pageCount} 頁，內容如下：\n\n" . $doc, 0.1, 2000, 1);
        } catch (Throwable $e) { $why = $e->getMessage(); continue; }
        $title = trim((string)($j['title'] ?? ($j['document_title'] ?? '')));
        $units = validate_units($j['units'] ?? ($j['chapters'] ?? null), $pageCount);
        if (!$units) $why = 'AI 回傳的單元格式不正確：' . mb_substr(json_encode($j, JSON_UNESCAPED_UNICODE), 0, 200);
    }
    if ($units && $title === '') $title = preg_replace('/\.pdf$/i', '', $name);
    if (!$units) fail("教材解析失敗（無法辨識學習單元），請重新上傳。\n原因：" . $why);

    // 建立獨立版本（不覆蓋舊版本）
    do { $ver = bin2hex(random_bytes(4)); } while (q('SELECT 1 FROM materials WHERE version=?', [$ver])->fetch());
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) mkdir($dir, 0777, true);
    $stored = 'uploads/' . $ver . '.pdf';
    if (!move_uploaded_file($f['tmp_name'], __DIR__ . '/' . $stored)) fail('檔案儲存失敗，請重新上傳');

    $pdo = db(); $pdo->beginTransaction();
    q('INSERT INTO materials (version, title, filename, stored_path, page_count, created_at) VALUES (?,?,?,?,?,?)',
      [$ver, $title, $name, $stored, $pageCount, now()]);
    $mid = (int)$pdo->lastInsertId();
    foreach ($texts as $pg => $t) q('INSERT INTO material_pages (material_id, page_no, content) VALUES (?,?,?)', [$mid, $pg, $t]);
    foreach ($units as $k => $u) q('INSERT INTO units (material_id, seq, title, page_start, page_end) VALUES (?,?,?,?,?)', [$mid, $k + 1, $u['title'], $u['page_start'], $u['page_end']]);
    $pdo->commit();
    return ['ok' => true, 'material' => ['id' => $mid, 'version' => $ver, 'title' => $title, 'page_count' => $pageCount, 'units' => $units]];
}
function validate_units($units, $n) {
    if (!is_array($units) || !count($units)) return null;
    $res = [];
    foreach ($units as $u) {
        if (!is_array($u)) continue;
        $s = (int)($u['page_start'] ?? $u['start'] ?? 0); $e = (int)($u['page_end'] ?? $u['end'] ?? $s); $t = trim((string)($u['title'] ?? $u['name'] ?? ''));
        $s = max(1, min($n, $s)); $e = max($s, min($n, $e));
        if ($t === '' || $s < 1) continue;
        $res[] = ['title' => mb_substr($t, 0, 200), 'page_start' => $s, 'page_end' => $e];
    }
    usort($res, fn($a, $b) => $a['page_start'] <=> $b['page_start']);
    // 修正重疊：後一單元從前一單元結束的下一頁開始
    $out = [];
    foreach ($res as $u) {
        if ($out) { $prev = end($out); if ($u['page_start'] <= $prev['page_end']) $u['page_start'] = $prev['page_end'] + 1; }
        if ($u['page_start'] <= $u['page_end']) $out[] = $u;
    }
    return count($out) ? $out : null;
}

// =====================================================================
// 學生：開始學習
// =====================================================================
function start_session($in) {
    $sid = trim((string)($in['student_id'] ?? ''));
    $mid = (int)($in['material_id'] ?? 0);
    $uids = array_values(array_unique(array_map('intval', (array)($in['unit_ids'] ?? []))));
    if ($sid === '') fail('請輸入學號');
    if (mb_strlen($sid) > 50) fail('學號過長');
    if (!$mid) fail('請選擇教材');
    if (!count($uids)) fail('請至少選擇一個章節');
    $m = q('SELECT * FROM materials WHERE id=?', [$mid])->fetch();
    if (!$m) fail('教材不存在');
    $ph = implode(',', array_fill(0, count($uids), '?'));
    $us = q("SELECT * FROM units WHERE material_id=? AND id IN ($ph) ORDER BY seq", array_merge([$mid], $uids))->fetchAll();
    if (count($us) !== count($uids)) fail('章節與教材不符');
    $pages = [];
    foreach ($us as $u) for ($p = $u['page_start']; $p <= $u['page_end']; $p++) $pages[] = $p;
    $titles = implode('、', array_map(fn($u) => "{$u['title']}（p.{$u['page_start']}-{$u['page_end']}）", $us));
    q('INSERT INTO learn_sessions (student_id, material_id, unit_ids, unit_titles, page_start, page_end, pages_list, status, difficulty, rounds, started_at) VALUES (?,?,?,?,?,?,?,?,2,0,?)',
      [$sid, $mid, implode(',', array_column($us, 'id')), $titles, min($pages), max($pages), implode(',', $pages), 'active', now()]);
    $id = (int)db()->lastInsertId();
    return ['ok' => true, 'session' => public_session(get_session($id))];
}
function get_session($id) {
    $s = q('SELECT s.*, m.title AS material_title, m.version FROM learn_sessions s JOIN materials m ON m.id=s.material_id WHERE s.id=?', [$id])->fetch();
    if (!$s) fail('找不到學習紀錄', 404);
    return $s;
}
function public_session($s) {
    return ['id' => (int)$s['id'], 'student_id' => $s['student_id'], 'material_title' => $s['material_title'], 'version' => $s['version'],
        'units' => $s['unit_titles'], 'page_start' => (int)$s['page_start'], 'page_end' => (int)$s['page_end'], 'status' => $s['status'],
        'difficulty' => diff_name($s['difficulty']), 'rounds' => (int)$s['rounds']];
}
function public_question($qq) {
    if (!$qq) return null;
    $r = ['id' => (int)$qq['id'], 'seq' => (int)$qq['seq'], 'difficulty' => diff_name($qq['difficulty']), 'stem' => $qq['stem'],
          'options' => json_decode($qq['options_json'], true), 'state' => $qq['state'], 'first_choice' => $qq['first_choice']];
    if ($qq['state'] === 'closed') $r['answer'] = $qq['answer']; // 結案後才提供答案
    return $r;
}
function open_question($sid) {
    return q("SELECT * FROM questions WHERE session_id=? AND state<>'closed' ORDER BY id DESC LIMIT 1", [$sid])->fetch();
}
function session_state($id) {
    $s = get_session($id);
    return ['ok' => true, 'session' => public_session($s), 'question' => public_question(open_question($id)), 'report' => $s['report']];
}

// 每個學生動作：鎖定、防重送、計回合
function student_action($action, $in) {
    $id = (int)($in['session_id'] ?? 0);
    $req = substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string)($in['req_id'] ?? '')), 0, 64);
    get_session($id);
    q('SELECT GET_LOCK(?, 180)', ['team053_sess_' . $id]);
    try {
        if ($req !== '') {
            $old = q('SELECT response FROM requests WHERE session_id=? AND req_id=?', [$id, $req])->fetch();
            if ($old) { $r = json_decode($old['response'], true); $r['duplicate'] = true; return $r; }
        }
        $s = get_session($id);
        $text = trim((string)($in['text'] ?? ''));
        if (in_array($action, ['ask', 'reflect'], true) && is_stop_word($text)) $action = 'end';
        if ($s['status'] === 'ended') {
            if ($action === 'end') return ['ok' => true, 'ended' => true, 'report' => $s['report'], 'session' => public_session($s)];
            fail('本次學習已結束');
        }
        switch ($action) {
            case 'next':    $r = act_next($s); break;
            case 'answer':  $r = act_answer($s, $in); break;
            case 'reflect': $r = act_reflect($s, $in, $text); break;
            case 'ask':     $r = act_ask($s, $text); break;
            case 'end':     $r = act_end($s, $text); break;
        }
        $r['ok'] = true;
        $r['session'] = public_session(get_session($id));
        if ($req !== '') q('INSERT IGNORE INTO requests (session_id, req_id, response) VALUES (?,?,?)', [$id, $req, json_encode($r, JSON_UNESCAPED_UNICODE)]);
        return $r;
    } finally {
        q('SELECT RELEASE_LOCK(?)', ['team053_sess_' . $id]);
    }
}
function is_stop_word($t) { return in_array(mb_strtolower(trim($t)), ['結束', '停止', 'stop'], true); }

// 回合 +1 並寫入互動明細（每次互動即時保存）
function bump($s, $qid, $action, $studentText, $systemText) {
    q('UPDATE learn_sessions SET rounds=rounds+1 WHERE id=?', [$s['id']]);
    $round = (int)q('SELECT rounds FROM learn_sessions WHERE id=?', [$s['id']])->fetchColumn();
    q('INSERT INTO events (session_id, question_id, round_no, action, student_text, system_text, created_at) VALUES (?,?,?,?,?,?,?)',
      [$s['id'], $qid, $round, $action, $studentText, $systemText, now()]);
    return $round;
}
function set_difficulty($s, $outcome) {
    $d = (int)$s['difficulty'];
    if ($outcome === 'up') $d = min(3, $d + 1);
    if ($outcome === 'down') $d = max(1, $d - 1);
    q('UPDATE learn_sessions SET difficulty=? WHERE id=?', [$d, $s['id']]);
    return $d;
}
function q_brief($qq) {
    $o = json_decode($qq['options_json'], true);
    $t = "題目：{$qq['stem']}\n";
    foreach ($o as $k => $v) $t .= "({$k}) {$v}\n";
    return $t;
}
function cite_text($qq) {
    if (!$qq['cite_quote']) return '';
    return "\n📖 教材引用（第 {$qq['cite_page']} 頁）：「{$qq['cite_quote']}」";
}
function close_message($qq) {
    $o = json_decode($qq['options_json'], true);
    return "正確答案：({$qq['answer']}) {$o[$qq['answer']]}\n解說：{$qq['explanation']}" . cite_text($qq);
}

// ---------- 出題 ----------
function act_next($s) {
    if (open_question($s['id'])) fail('請先完成目前的題目');
    [$text, $map] = session_pages_text($s);
    $diff = (int)$s['difficulty'];
    $desc = [1 => '基礎：定義辨識（直接考教材中名詞或概念的定義）',
             2 => '中等：概念理解或比較（考概念之間的差異、關係或運作原理）',
             3 => '進階：依教材概念進行情境應用（題幹須描述一個具體情境，要求學生運用教材概念判斷或選擇）'][$diff];
    $prev = q('SELECT stem FROM questions WHERE session_id=? ORDER BY id', [$s['id']])->fetchAll(PDO::FETCH_COLUMN);
    $sys = "你是適性化學習網站的出題導師。只能依據提供的教材內容（僅限所選頁面）出一題四選一單選題。\n"
         . "要求：\n1. 難度：{$desc}。\n2. 題幹、選項、解說使用繁體中文（英文術語可保留）。\n"
         . "3. 只有一個正確答案，且正解必須能由教材內容直接支持；其他三個選項明確錯誤但具誘答性。\n"
         . "4. cite_quote 必須是從教材中『逐字複製』的一小段原文（10~120 字元，保留原文語言，不可翻譯或改寫），且能支持正解；cite_page 為該原文所在頁碼。\n"
         . "5. 不要與先前題目重複。\n"
         . "輸出格式：{\"stem\":\"題幹\",\"options\":{\"A\":\"\",\"B\":\"\",\"C\":\"\",\"D\":\"\"},\"answer\":\"A\",\"explanation\":\"解說\",\"cite_page\":3,\"cite_quote\":\"教材原文\"}";
    $user = "教材主題：{$s['material_title']}\n所選範圍頁面：{$s['pages_list']}\n\n教材內容：\n{$text}\n\n"
          . (count($prev) ? "先前題目（請勿重複）：\n- " . implode("\n- ", $prev) . "\n" : '');
    $best = null;
    for ($i = 0; $i < 3; $i++) {
        $j = ai_json($sys, $user, 0.7, 1800, 2);
        $opts = $j['options'] ?? null;
        $ans = strtoupper(trim((string)($j['answer'] ?? '')));
        if (!is_array($opts) || !in_array($ans, ['A', 'B', 'C', 'D'], true)) continue;
        $o = [];
        foreach (['A', 'B', 'C', 'D'] as $k) { $o[$k] = trim((string)($opts[$k] ?? '')); }
        if (in_array('', $o, true) || trim((string)($j['stem'] ?? '')) === '') continue;
        $cand = ['stem' => trim($j['stem']), 'options' => $o, 'answer' => $ans, 'explanation' => trim((string)($j['explanation'] ?? '')),
                 'cite_page' => (int)($j['cite_page'] ?? 0), 'cite_quote' => trim((string)($j['cite_quote'] ?? ''))];
        // 驗證引用確實存在於所選頁面
        $found = find_quote($cand['cite_quote'], $cand['cite_page'], $map);
        if ($found) { $cand['cite_page'] = $found; $best = $cand; break; }
        if (!$best) { $cand['cite_quote'] = null; $cand['cite_page'] = null; $best = $cand; }
    }
    if (!$best) throw new Exception('AI 出題失敗，請再試一次');
    $seq = (int)q('SELECT COUNT(*) FROM questions WHERE session_id=?', [$s['id']])->fetchColumn() + 1;
    q('INSERT INTO questions (session_id, seq, difficulty, stem, options_json, answer, explanation, cite_page, cite_quote, state, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
      [$s['id'], $seq, $diff, $best['stem'], json_encode($best['options'], JSON_UNESCAPED_UNICODE), $best['answer'], $best['explanation'], $best['cite_page'], $best['cite_quote'], 'await_first', now()]);
    $qid = (int)db()->lastInsertId();
    $qq = q('SELECT * FROM questions WHERE id=?', [$qid])->fetch();
    bump($s, $qid, 'next', $seq === 1 ? '開始第一題' : '繼續下一題', "第 {$seq} 題（" . diff_name($diff) . "）\n" . q_brief($qq));
    return ['question' => public_question($qq), 'message' => "第 {$seq} 題，難度：" . diff_name($diff) . "。請選出正確答案。"];
}
function find_quote($quote, $page, $map) {
    $nq = norm_text($quote);
    if (mb_strlen($nq) < 6) return 0;
    if ($page && isset($map[$page]) && mb_strpos(norm_text($map[$page]), $nq) !== false) return $page;
    foreach ($map as $p => $t) if (mb_strpos(norm_text($t), $nq) !== false) return $p;
    return 0;
}

// ---------- 作答 ----------
function act_answer($s, $in) {
    $qq = q('SELECT * FROM questions WHERE id=? AND session_id=?', [(int)($in['question_id'] ?? 0), $s['id']])->fetch();
    if (!$qq) fail('找不到題目');
    $c = strtoupper(trim((string)($in['choice'] ?? '')));
    if (!in_array($c, ['A', 'B', 'C', 'D'], true)) fail('請選擇 A~D');
    $ok = $c === $qq['answer'];
    $o = json_decode($qq['options_json'], true);

    if ($qq['state'] === 'await_first') {
        if ($ok) {
            q("UPDATE questions SET first_choice=?, first_correct=1, first_at=?, state='await_reflect' WHERE id=?", [$c, now(), $qq['id']]);
            $msg = "答對了！👏 在進入下一題前，請至少指出一個「不適合」的選項，並依教材說明它為什麼不符合題目情境。";
            bump($s, $qq['id'], 'answer_first', "選擇 ({$c})", "首次作答正確。\n" . $msg);
            return ['correct' => true, 'phase' => 'reflect', 'message' => $msg, 'question' => public_question(q('SELECT * FROM questions WHERE id=?', [$qq['id']])->fetch())];
        }
        [$text] = session_pages_text($s);
        $sys = "你是鼓勵學生的學習導師。學生第一次答錯了，請給一段與教材相關的觀念提示或引導問題（繁體中文，80~150字），讓學生重新思考。\n"
             . "嚴格規定：不可說出正確選項的字母，不可直接說出或換句話說正確選項的內容，也不可指出哪個選項是對的；可以點出學生所選選項的觀念盲點。語氣要鼓勵學生再試一次。\n"
             . "輸出格式：{\"hint\":\"提示內容\"}";
        $user = "教材內容：\n{$text}\n\n" . q_brief($qq) . "正確答案（僅供你判斷，絕不可透露）：({$qq['answer']}) {$o[$qq['answer']]}\n學生選擇：({$c}) {$o[$c]}";
        $hint = '';
        for ($i = 0; $i < 2; $i++) {
            $j = ai_json($sys, $user, 0.5, 600, 2);
            $hint = trim((string)($j['hint'] ?? ''));
            if ($hint !== '' && !leaks_answer($hint, $qq['answer'], $o[$qq['answer']])) break;
        }
        if ($hint === '') throw new Exception('AI 提示產生失敗，請再試一次');
        q("UPDATE questions SET first_choice=?, first_correct=0, first_at=?, hint=?, state='await_retry' WHERE id=?", [$c, now(), $hint, $qq['id']]);
        $msg = "這次不太對喔，沒關係！💡 提示：{$hint}\n請再想想，重新作答一次。";
        bump($s, $qq['id'], 'answer_first', "選擇 ({$c})", "首次作答錯誤。\n" . $msg);
        return ['correct' => false, 'phase' => 'retry', 'message' => $msg, 'question' => public_question(q('SELECT * FROM questions WHERE id=?', [$qq['id']])->fetch())];
    }

    if ($qq['state'] === 'await_retry') {
        $outcome = $ok ? 'keep' : 'down';
        q("UPDATE questions SET retry_choice=?, retry_correct=?, retry_at=?, outcome=?, state='closed', closed_at=? WHERE id=?",
          [$c, $ok ? 1 : 0, now(), $outcome, now(), $qq['id']]);
        $d = set_difficulty($s, $outcome);
        $qq = q('SELECT * FROM questions WHERE id=?', [$qq['id']])->fetch();
        $msg = $ok
            ? "很棒！經過提示後你找到正確答案了，這代表你已經釐清觀念 👍\n" . close_message($qq) . "\n下一題維持「" . diff_name($d) . "」難度。"
            : "這題第二次仍未答對，我們一起來看解說。\n" . close_message($qq) . "\n下一題難度調整為「" . diff_name($d) . "」。";
        bump($s, $qq['id'], 'answer_retry', "重試選擇 ({$c})", ($ok ? "重試答對。\n" : "重試仍答錯。\n") . $msg);
        return ['correct' => $ok, 'phase' => 'closed', 'message' => $msg, 'question' => public_question($qq)];
    }
    fail('此題目前不接受作答');
}
function leaks_answer($hint, $letter, $optText) {
    if (preg_match('/(答案|正解|正確選項)[^。]{0,6}[（(]?' . $letter . '[)）]?/u', $hint)) return true;
    if (preg_match('/選項\s*[（(]?' . $letter . '[)）]?\s*(是|才是|為)?(正確|對)/u', $hint)) return true;
    $n = norm_text($optText);
    return mb_strlen($n) >= 6 && mb_strpos(norm_text($hint), $n) !== false;
}

// ---------- 反思 ----------
function act_reflect($s, $in, $text) {
    $qq = q('SELECT * FROM questions WHERE id=? AND session_id=?', [(int)($in['question_id'] ?? 0), $s['id']])->fetch();
    if (!$qq || !in_array($qq['state'], ['await_reflect', 'await_reflect2'], true)) fail('目前不需要反思回覆');
    if ($text === '') fail('請輸入你的理由');
    [$ptext] = session_pages_text($s);
    $o = json_decode($qq['options_json'], true);
    $sys = "你是學習導師，負責判讀學生的反思。學生已首次答對，被要求『至少指出一個不適合的選項，並依教材說明理由』。\n"
         . "判定通過(pass=true)：學生明確指出至少一個錯誤選項，且說明該選項與題目情境不符之處，理由符合教材概念。\n"
         . "判定不通過(pass=false)：僅重述正確答案、表示猜測/不知道、沒有指出錯誤選項、或理由與教材不符。\n"
         . "feedback：若通過，給予肯定並補充一句說明；若不通過，給一段引導（不要直接給出完整答案），請學生再說明一次。使用繁體中文，60~150字。\n"
         . "輸出格式：{\"pass\":true,\"feedback\":\"...\"}";
    $user = "教材內容：\n{$ptext}\n\n" . q_brief($qq) . "正確答案：({$qq['answer']}) {$o[$qq['answer']]}\n學生反思：{$text}";
    $j = ai_json($sys, $user, 0.2, 600, 2);
    $pass = filter_var($j['pass'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $fb = trim((string)($j['feedback'] ?? ''));

    if ($qq['state'] === 'await_reflect') {
        if ($pass) {
            q("UPDATE questions SET reflect1=?, reflect1_pass=1, reflect1_feedback=?, outcome='up', state='closed', closed_at=? WHERE id=?", [$text, $fb, now(), $qq['id']]);
            $d = set_difficulty($s, 'up');
            $qq = q('SELECT * FROM questions WHERE id=?', [$qq['id']])->fetch();
            $msg = "反思通過 ✅ {$fb}\n" . close_message($qq) . "\n下一題難度：" . diff_name($d) . "。";
            bump($s, $qq['id'], 'reflect', $text, $msg);
            return ['pass' => true, 'phase' => 'closed', 'message' => $msg, 'question' => public_question($qq)];
        }
        q("UPDATE questions SET reflect1=?, reflect1_pass=0, reflect1_feedback=?, state='await_reflect2' WHERE id=?", [$text, $fb, $qq['id']]);
        $msg = "🤔 {$fb}\n請再說明一次：哪個選項不適合？依教材，它和題目情境哪裡不符？";
        bump($s, $qq['id'], 'reflect', $text, "反思未通過，追加引導。\n" . $msg);
        return ['pass' => false, 'phase' => 'reflect2', 'message' => $msg, 'question' => public_question(q('SELECT * FROM questions WHERE id=?', [$qq['id']])->fetch())];
    }
    // 追加引導後的第二次反思
    $outcome = $pass ? 'up' : 'keep';
    q("UPDATE questions SET reflect2=?, reflect2_pass=?, reflect2_feedback=?, outcome=?, state='closed', closed_at=? WHERE id=?", [$text, $pass ? 1 : 0, $fb, $outcome, now(), $qq['id']]);
    $d = set_difficulty($s, $outcome);
    $qq = q('SELECT * FROM questions WHERE id=?', [$qq['id']])->fetch();
    $msg = ($pass ? "這次說明清楚了 ✅ {$fb}\n" : "沒關係，我們一起看解說。{$fb}\n") . close_message($qq) . "\n下一題難度：" . diff_name($d) . "。";
    bump($s, $qq['id'], 'reflect', $text, ($pass ? "追加引導後反思通過。\n" : "追加引導後仍未通過。\n") . $msg);
    return ['pass' => $pass, 'phase' => 'closed', 'message' => $msg, 'question' => public_question($qq)];
}

// ---------- 教材問答 ----------
function act_ask($s, $text) {
    if ($text === '') fail('請輸入問題');
    if (open_question($s['id'])) fail('請先完成目前的題目，題目之間才能提問');
    [$ptext] = session_pages_text($s);
    $label = '此內容為補充知識，未包含在講義中';
    $sys = "你是學習導師，依據提供的教材內容回答學生的問題（繁體中文，英文術語可保留，150 字內為宜）。\n"
         . "若回答能由教材支持，請在回答中註明依據頁碼（例如：依第 3 頁）。\n"
         . "若需要使用教材以外的知識，outside 設為 true，並在回答開頭清楚標示「{$label}」。\n"
         . "輸出格式：{\"answer\":\"...\",\"outside\":false}";
    $j = ai_json($sys, "教材內容：\n{$ptext}\n\n學生問題：{$text}", 0.3, 800, 2);
    $ans = trim((string)($j['answer'] ?? ''));
    if ($ans === '') throw new Exception('AI 回答失敗，請再試一次');
    if (filter_var($j['outside'] ?? false, FILTER_VALIDATE_BOOLEAN) && mb_strpos($ans, $label) === false) $ans = "【{$label}】\n" . $ans;
    $msg = $ans . "\n\n還有其他想釐清的嗎？也可以直接按「開始／繼續測驗」。";
    bump($s, null, 'ask', $text, $msg);
    return ['message' => $msg];
}

// ---------- 結束學習與回報 ----------
function act_end($s, $text) {
    q("UPDATE learn_sessions SET status='ended', ended_at=? WHERE id=?", [now(), $s['id']]);
    $round = bump($s, null, 'end', $text !== '' ? $text : '結束學習', '學習已結束，產生學習回報。');
    $report = build_report(get_session($s['id']));
    q('UPDATE learn_sessions SET report=? WHERE id=?', [$report, $s['id']]);
    q('UPDATE events SET system_text=? WHERE session_id=? AND round_no=?', ["學習已結束。\n" . $report, $s['id'], $round]);
    return ['ended' => true, 'report' => $report];
}
function build_report($s) {
    $st = session_stats($s['id']);
    $rate = rate_text($st['total'], $st['first_ok']);
    $lv = level_of($st['total'], $st['first_ok']);
    $retryRate = $st['total'] > 0 ? number_format($st['retry_ok'] / $st['total'] * 100, 1) . '%' : '尚無作答資料';
    return "【適性化 AI 學習回報】\n"
        . "學號：{$s['student_id']}\n"
        . "文件主題：{$s['material_title']}（版本 {$s['version']}）\n"
        . "學習章節範圍：{$s['unit_titles']}，第 {$s['page_start']}–{$s['page_end']} 頁\n"
        . "互動回合數：{$s['rounds']} 回合\n"
        . "答題總數：{$st['total']} 題\n"
        . "首次答對：{$st['first_ok']} 題\n"
        . "重試答對：{$st['retry_ok']} 題\n"
        . "首次正確率：{$rate}\n"
        . "學習表現評估：{$lv}\n"
        . "時間戳記（Asia/Taipei）：" . date('Y-m-d H:i:s') . " (UTC+08:00)";
}

// =====================================================================
// 教師：儀表板與歷程
// =====================================================================
function scope_where($mid, &$params) {
    if ($mid !== 'all' && $mid !== '' && (int)$mid > 0) { $params[] = (int)$mid; return ' AND s.material_id=?'; }
    return '';
}
function dashboard($mid, $search) {
    $p = []; $w = scope_where($mid, $p);
    $rows = q("SELECT s.student_id, s.id, s.status, s.started_at,
                      (SELECT COUNT(first_choice) FROM questions WHERE session_id=s.id AND first_choice IS NOT NULL) AS total,
                      (SELECT COUNT(*) FROM questions WHERE session_id=s.id AND first_correct=1) AS first_ok,
                      (SELECT COUNT(*) FROM questions WHERE session_id=s.id AND retry_correct=1) AS retry_ok
               FROM learn_sessions s WHERE 1=1 $w ORDER BY s.started_at", $p)->fetchAll();
    $stu = []; $tot = ['sessions' => 0, 'ended' => 0, 'total' => 0, 'first_ok' => 0, 'retry_ok' => 0];
    foreach ($rows as $r) {
        $k = $r['student_id'];
        if (!isset($stu[$k])) $stu[$k] = ['student_id' => $k, 'sessions' => 0, 'total' => 0, 'first_ok' => 0, 'retry_ok' => 0, 'last' => ''];
        $stu[$k]['sessions']++; $stu[$k]['total'] += $r['total']; $stu[$k]['first_ok'] += $r['first_ok']; $stu[$k]['retry_ok'] += $r['retry_ok'];
        $stu[$k]['last'] = max($stu[$k]['last'], $r['started_at']);
        $tot['sessions']++; if ($r['status'] === 'ended') $tot['ended']++;
        $tot['total'] += $r['total']; $tot['first_ok'] += $r['first_ok']; $tot['retry_ok'] += $r['retry_ok'];
    }
    $dist = ['專業' => 0, '普通' => 0, '需加強' => 0, '尚未評估' => 0];
    foreach ($stu as &$x) {
        $x['rate'] = rate_text($x['total'], $x['first_ok']);
        $x['level'] = level_of($x['total'], $x['first_ok']);
        $dist[$x['level']]++;
    }
    unset($x);
    $list = array_values(array_filter($stu, fn($x) => $search === '' || mb_stripos($x['student_id'], $search) !== false));
    return ['ok' => true, 'summary' => [
        'students' => count($stu), 'sessions' => $tot['sessions'], 'ended' => $tot['ended'], 'total' => $tot['total'],
        'first_ok' => $tot['first_ok'], 'retry_ok' => $tot['retry_ok'], 'rate' => rate_text($tot['total'], $tot['first_ok'])],
        'distribution' => $dist, 'students' => $list];
}
function student_history($sid, $mid) {
    if ($sid === '') fail('請輸入學號');
    $p = [$sid]; $w = scope_where($mid, $p);
    $ss = q("SELECT s.*, m.title AS material_title, m.version FROM learn_sessions s JOIN materials m ON m.id=s.material_id WHERE s.student_id=? $w ORDER BY s.started_at DESC", $p)->fetchAll();
    $T = 0; $F = 0; $R = 0; $out = [];
    foreach ($ss as $s) {
        $st = session_stats($s['id']);
        $T += $st['total']; $F += $st['first_ok']; $R += $st['retry_ok'];
        $out[] = ['id' => (int)$s['id'], 'material' => $s['material_title'], 'version' => $s['version'], 'units' => $s['unit_titles'],
            'pages' => "{$s['page_start']}–{$s['page_end']}", 'started_at' => $s['started_at'], 'ended_at' => $s['ended_at'],
            'status' => $s['status'] === 'ended' ? '已結束' : '進行中', 'rounds' => (int)$s['rounds'], 'total' => $st['total'],
            'first_ok' => $st['first_ok'], 'retry_ok' => $st['retry_ok'], 'rate' => rate_text($st['total'], $st['first_ok']), 'level' => level_of($st['total'], $st['first_ok'])];
    }
    return ['ok' => true, 'student_id' => $sid, 'found' => count($out) > 0, 'sessions' => $out,
        'cumulative' => ['total' => $T, 'first_ok' => $F, 'retry_ok' => $R, 'rate' => rate_text($T, $F), 'level' => level_of($T, $F)]];
}
function session_detail($id) {
    $s = get_session($id);
    $qs = q('SELECT * FROM questions WHERE session_id=? ORDER BY seq', [$id])->fetchAll();
    foreach ($qs as &$x) { $x['options'] = json_decode($x['options_json'], true); unset($x['options_json']); $x['difficulty_name'] = diff_name($x['difficulty']); }
    unset($x);
    $ev = q('SELECT round_no, action, student_text, system_text, created_at, question_id FROM events WHERE session_id=? ORDER BY round_no', [$id])->fetchAll();
    $st = session_stats($id);
    return ['ok' => true, 'session' => public_session($s) + ['started_at' => $s['started_at'], 'ended_at' => $s['ended_at'], 'report' => $s['report']],
        'stats' => $st + ['rate' => rate_text($st['total'], $st['first_ok']), 'level' => level_of($st['total'], $st['first_ok'])],
        'questions' => $qs, 'events' => $ev];
}
