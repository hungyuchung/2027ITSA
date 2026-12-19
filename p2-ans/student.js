// 學生學習端（模組化：API／UI／流程）
(function () {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const STOP = ['結束', '停止', 'stop'];
  let materials = [];
  let sess = null;      // 目前學習紀錄
  let question = null;  // 目前題目（不含答案）
  let phase = 'pre';    // pre | answer | reflect | ended
  let busy = false;

  // ---------- API ----------
  async function api(action, body, method) {
    const opt = { method: method || (body ? 'POST' : 'GET'), headers: {} };
    if (body) { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
    const url = 'api.php?action=' + action;
    const r = await fetch(url, opt);
    let j; try { j = await r.json(); } catch (e) { throw new Error('伺服器回應錯誤'); }
    if (!j.ok) throw new Error(j.error || '發生錯誤');
    return j;
  }
  const rid = () => Date.now().toString(36) + Math.random().toString(36).slice(2, 10);

  // ---------- 步驟一：選擇範圍 ----------
  async function loadMaterials() {
    try {
      const j = await api('materials');
      materials = j.materials;
      const sel = $('material');
      sel.innerHTML = '<option value="">— 請選擇教材版本 —</option>' + materials.map(m =>
        `<option value="${m.id}">${esc(m.title)}（版本 ${m.version}｜${m.page_count} 頁｜${m.created_at}）</option>`).join('');
      if (!materials.length) sel.innerHTML = '<option value="">目前沒有教師提供的教材</option>';
    } catch (e) { $('setupMsg').textContent = e.message; }
  }
  function renderUnits() {
    const m = materials.find(x => String(x.id) === $('material').value);
    $('unitBox').hidden = !m; $('unitAll').checked = false;
    $('units').innerHTML = m ? m.units.map(u => `
      <label class="list-group-item">
        <input class="form-check-input me-2 unit" type="checkbox" value="${u.id}">
        單元 ${u.seq}：${esc(u.title)} <span class="text-muted small">（第 ${u.page_start}–${u.page_end} 頁）</span>
      </label>`).join('') : '';
    validate();
  }
  function chosen() {
    const m = materials.find(x => String(x.id) === $('material').value);
    const ids = [...document.querySelectorAll('.unit:checked')].map(c => +c.value);
    return { m, ids, units: m ? m.units.filter(u => ids.includes(+u.id)) : [] };
  }
  function validate() {
    const c = chosen();
    const ok = $('sid').value.trim() !== '' && c.m && c.ids.length > 0;
    $('btnCheck').disabled = !ok;
    $('confirmBox').hidden = true;
    const all = document.querySelectorAll('.unit');
    $('unitAll').checked = all.length > 0 && c.ids.length === all.length;
    return ok;
  }
  function showConfirm() {
    if (!validate()) { $('setupMsg').textContent = '請輸入學號並選擇教材與章節'; return; }
    $('setupMsg').textContent = '';
    const c = chosen();
    const pages = c.units.flatMap(u => [u.page_start, u.page_end]);
    $('confirmText').innerHTML = `學號：<b>${esc($('sid').value.trim())}</b><br>教材：<b>${esc(c.m.title)}</b>（版本 <code>${c.m.version}</code>）<br>
      章節：${c.units.map(u => `單元 ${u.seq} ${esc(u.title)}（p.${u.page_start}-${u.page_end}）`).join('、')}<br>
      頁面範圍：第 ${Math.min(...pages)}–${Math.max(...pages)} 頁`;
    $('confirmBox').hidden = false;
  }
  async function start() {
    const c = chosen();
    if (!validate()) return;
    lock(true, $('btnStart'));
    try {
      const j = await api('start', { student_id: $('sid').value.trim(), material_id: c.m.id, unit_ids: c.ids });
      sess = j.session; question = null; phase = 'pre';
      sessionStorage.setItem('team053_sid', sess.id);
      enterLearn();
      $('chat').innerHTML = '';
      bot('已確認學習範圍：' + sess.units + '\n開始前，有沒有想先釐清的地方？可以在下方輸入問題，由 AI 依教材回答；或直接按「開始／繼續測驗」開始第一題（中等難度）。');
    } catch (e) { $('setupMsg').textContent = e.message; }
    lock(false, $('btnStart'));
  }

  // ---------- 步驟二：學習互動 ----------
  function enterLearn() {
    $('setup').hidden = true; $('learn').hidden = false;
    renderInfo(); renderQuestion(); renderPhase();
  }
  function renderInfo() {
    if (!sess) return;
    $('info').innerHTML = `<span>👤 學號：<b>${esc(sess.student_id)}</b></span>
      <span>📘 教材：<b>${esc(sess.material_title)}</b>（${sess.version}）</span>
      <span>📑 範圍：${esc(sess.units)}</span>
      <span>🎯 目前難度：<b>${sess.difficulty}</b></span>
      <span>🔁 互動回合：<b>${sess.rounds}</b></span>`;
  }
  function renderQuestion() {
    if (!question) { $('qCard').hidden = true; return; }
    $('qCard').hidden = false;
    const d = { '基礎': 1, '中等': 2, '進階': 3 }[question.difficulty] || 2;
    $('qTitle').textContent = `第 ${question.seq} 題`;
    $('qDiff').textContent = '難度：' + question.difficulty;
    $('qDiff').className = 'badge diff-' + d;
    $('qStem').textContent = question.stem;
    const canAnswer = ['await_first', 'await_retry'].includes(question.state) && phase !== 'ended';
    $('qOpts').innerHTML = Object.entries(question.options).map(([k, v]) => {
      let cls = 'btn btn-outline-secondary opt-btn';
      if (question.first_choice === k && (question.state === 'await_retry' || (question.state === 'closed' && k !== question.answer))) cls += ' chosen-wrong';
      if (question.answer === k) cls += ' answer';
      return `<button class="${cls}" data-k="${k}" ${canAnswer ? '' : 'disabled'}>(${k}) ${esc(v)}</button>`;
    }).join('');
    $('qState').textContent = {
      await_first: '請選擇答案。', await_retry: '第一次答錯了，請參考提示重新作答（第二次作答）。',
      await_reflect: '請在下方輸入：哪個選項不適合？為什麼？', await_reflect2: '請依導師引導，再說明一次理由。', closed: '本題已完成。'
    }[question.state] || '';
  }
  function renderPhase() {
    const ended = phase === 'ended';
    $('btnNext').hidden = !(phase === 'pre');
    $('btnEnd').disabled = ended || busy;
    $('txt').disabled = ended || busy;
    $('btnSend').disabled = ended || busy;
    $('btnNext').disabled = busy;
    $('hintLine').textContent = ended ? '本次學習已結束。' :
      phase === 'pre' ? '可輸入問題向 AI 導師提問（不計入測驗成績），或按「開始／繼續測驗」。' :
      phase === 'answer' ? '請點選右側選項作答（也可輸入 A～D）。' : '請輸入你的反思理由。';
    renderInfo();
  }
  function setFromQuestion(q) {
    question = q;
    if (!q) { phase = 'pre'; return; }
    if (q.state === 'await_first' || q.state === 'await_retry') phase = 'answer';
    else if (q.state === 'await_reflect' || q.state === 'await_reflect2') phase = 'reflect';
    else phase = 'pre';
  }

  async function act(action, payload, myText) {
    if (busy || !sess) return;
    if (myText) me(myText);
    lock(true);
    const wait = bot('思考中…', 'loading');
    try {
      const j = await api(action, Object.assign({ session_id: sess.id, req_id: rid() }, payload || {}));
      wait.remove();
      sess = j.session;
      if (j.ended) { finish(j.report); return; }
      if (j.question) setFromQuestion(j.question);
      if (j.message) bot(j.message);
      if (j.question && j.question.state === 'closed') {
        phase = 'pre';
        bot('進入下一題之前，有沒有想釐清的地方？可以輸入問題，或直接按「開始／繼續測驗」。');
      }
      renderQuestion();
    } catch (e) { wait.remove(); sysMsg('⚠️ ' + e.message); }
    lock(false);
  }
  function finish(report) {
    phase = 'ended';
    $('report').value = report || '';
    $('reportCard').hidden = false;
    bot('學習已結束，學習回報已產生，可以按「複製回報」。');
    renderQuestion(); lock(false);
  }
  function send() {
    const t = $('txt').value.trim();
    if (!t || busy) return;
    $('txt').value = '';
    if (STOP.includes(t.toLowerCase())) return act('end', { text: t }, t);
    if (phase === 'pre') return act('ask', { text: t }, t);
    if (phase === 'reflect') return act('reflect', { question_id: question.id, text: t }, t);
    if (phase === 'answer') {
      const k = t.toUpperCase().replace(/[()（）\s]/g, '');
      if (['A', 'B', 'C', 'D'].includes(k)) return act('answer', { question_id: question.id, choice: k }, '選擇 (' + k + ')');
      sysMsg('請點選選項作答，或輸入 A～D；輸入「結束」可結束學習。');
    }
  }

  // ---------- UI 工具 ----------
  function add(cls, who, text, extra) {
    const d = document.createElement('div');
    d.className = 'msg ' + cls + (extra ? ' ' + extra : '');
    d.innerHTML = (who ? `<span class="who">${who}</span>` : '') + esc(text);
    $('chat').appendChild(d);
    $('chat').scrollTop = $('chat').scrollHeight;
    return d;
  }
  const bot = (t, x) => add('bot', '🤖 AI 導師', t, x);
  const me = (t) => add('me', '我', t);
  const sysMsg = (t) => add('sys', '', t);
  function lock(b, btn) { busy = b; if (btn) btn.disabled = b; if (sess) renderPhase(); }
  function esc(s) { return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }

  // ---------- 重新整理後還原 ----------
  async function restore() {
    const id = sessionStorage.getItem('team053_sid');
    if (!id) return;
    try {
      const j = await api('state&session_id=' + encodeURIComponent(id));
      sess = j.session;
      if (sess.status === 'ended') { sessionStorage.removeItem('team053_sid'); sess = null; return; }
      setFromQuestion(j.question);
      enterLearn();
      bot('已還原進行中的學習（重新整理不會增加回合數）。' + (question ? '請繼續作答目前題目。' : '可提問或按「開始／繼續測驗」。'));
    } catch (e) { sessionStorage.removeItem('team053_sid'); }
  }

  // ---------- 事件綁定 ----------
  $('sid').addEventListener('input', validate);
  $('material').addEventListener('change', renderUnits);
  $('units').addEventListener('change', validate);
  $('unitAll').addEventListener('change', e => { document.querySelectorAll('.unit').forEach(c => c.checked = e.target.checked); validate(); });
  $('btnCheck').addEventListener('click', showConfirm);
  $('btnBack').addEventListener('click', () => $('confirmBox').hidden = true);
  $('btnStart').addEventListener('click', start);
  $('btnNext').addEventListener('click', () => act('next', {}, '開始／繼續測驗'));
  $('btnEnd').addEventListener('click', () => { if (confirm('確定要結束本次學習並產生回報？')) act('end', { text: '結束學習' }, '結束學習'); });
  $('btnSend').addEventListener('click', send);
  $('txt').addEventListener('keydown', e => { if (e.key === 'Enter' && !e.isComposing) send(); });
  $('qOpts').addEventListener('click', e => {
    const b = e.target.closest('button[data-k]');
    if (b && !b.disabled) act('answer', { question_id: question.id, choice: b.dataset.k }, '選擇 (' + b.dataset.k + ')');
  });
  $('btnCopy').addEventListener('click', async () => {
    const t = $('report').value;
    try { await navigator.clipboard.writeText(t); } catch (e) { $('report').select(); document.execCommand('copy'); }
    $('btnCopy').textContent = '已複製 ✔'; setTimeout(() => $('btnCopy').textContent = '複製回報', 1500);
  });
  $('btnNew').addEventListener('click', () => { sessionStorage.removeItem('team053_sid'); location.reload(); });

  loadMaterials().then(restore);
})();
