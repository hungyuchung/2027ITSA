// 教師後台（模組化：API／教材／儀表板）
(function () {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  let chart = null;
  let materials = [];

  async function api(action, opt) {
    const r = await fetch('api.php?action=' + action, opt || {});
    let j; try { j = await r.json(); } catch (e) { throw new Error('伺服器回應錯誤'); }
    if (r.status === 401 && action !== 'login') { showLogin(); throw new Error(j.error || '請先登入'); }
    if (!j.ok) throw new Error(j.error || '發生錯誤');
    return j;
  }
  const postJSON = (a, body) => api(a, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });

  // ---------- 登入 ----------
  function showLogin() { $('loginBox').hidden = false; $('admin').hidden = true; $('btnLogout').hidden = true; }
  function showAdmin() { $('loginBox').hidden = true; $('admin').hidden = false; $('btnLogout').hidden = false; loadMaterials(); }
  $('loginForm').addEventListener('submit', async (e) => {
    e.preventDefault(); $('loginMsg').textContent = '';
    try { await postJSON('login', { username: $('u').value.trim(), password: $('p').value }); $('p').value = ''; showAdmin(); }
    catch (err) { $('loginMsg').textContent = err.message; }
  });
  $('btnLogout').addEventListener('click', async () => { await api('logout', { method: 'POST' }); showLogin(); });

  // ---------- 分頁 ----------
  document.querySelectorAll('[data-tab]').forEach(b => b.addEventListener('click', () => {
    document.querySelectorAll('[data-tab]').forEach(x => x.classList.toggle('active', x === b));
    document.querySelectorAll('.tab').forEach(t => t.hidden = t.id !== b.dataset.tab);
    if (b.dataset.tab === 'tabDash') loadDashboard();
  }));

  // ---------- 教材 ----------
  async function loadMaterials() {
    const j = await api('materials');
    materials = j.materials;
    $('matList').innerHTML = materials.length ? materials.map(m => `
      <div class="border rounded p-2 mb-2">
        <div><b>${esc(m.title)}</b> <span class="badge bg-secondary">版本 ${m.version}</span>
          <span class="text-muted small">｜${esc(m.filename)}｜${m.page_count} 頁｜${m.created_at}</span></div>
        <ol class="mb-0 small">${m.units.map(u => `<li>${esc(u.title)}（第 ${u.page_start}–${u.page_end} 頁）</li>`).join('')}</ol>
      </div>`).join('') : '<span class="text-muted">尚未上傳教材</span>';
    $('fMat').innerHTML = '<option value="all">全部教材</option>' + materials.map(m => `<option value="${m.id}">${esc(m.title)}（${m.version}）</option>`).join('');
  }

  // 前端以 pdf.js 擷取每頁文字；含影像的頁面另轉成圖片交由後端 AI 辨識影像文字
  async function extractPdf(file) {
    pdfjsLib.GlobalWorkerOptions.workerSrc = 'libs/pdf.worker.min.js';
    const pdf = await pdfjsLib.getDocument({ data: await file.arrayBuffer() }).promise;
    const pages = [], images = [];
    const imgOps = [pdfjsLib.OPS.paintImageXObject, pdfjsLib.OPS.paintInlineImageXObject, pdfjsLib.OPS.paintJpegXObject, pdfjsLib.OPS.paintImageXObjectRepeat];
    for (let i = 1; i <= pdf.numPages; i++) {
      $('upMsg').textContent = `解析第 ${i}/${pdf.numPages} 頁…`;
      const page = await pdf.getPage(i);
      const tc = await page.getTextContent();
      let text = '';
      tc.items.forEach(it => { text += it.str + (it.hasEOL ? '\n' : ' '); });
      text = text.replace(/[ \t]+/g, ' ').trim();
      pages.push({ page: i, text });
      const ops = await page.getOperatorList();
      if (ops.fnArray.some(f => imgOps.includes(f))) {
        const vp = page.getViewport({ scale: 1.6 });
        const cv = document.createElement('canvas');
        cv.width = vp.width; cv.height = vp.height;
        await page.render({ canvasContext: cv.getContext('2d'), viewport: vp }).promise;
        images.push({ page: i, dataUrl: cv.toDataURL('image/jpeg', 0.8) });
      }
    }
    return { pages, images };
  }
  $('btnUpload').addEventListener('click', async () => {
    const f = $('pdf').files[0];
    const msg = $('upMsg');
    msg.className = 'small mt-2 pre-wrap';
    if (!f) { msg.textContent = '請先選擇 PDF 檔案'; msg.classList.add('text-danger'); return; }
    $('btnUpload').disabled = true;
    try {
      let ex;
      try { ex = await extractPdf(f); } catch (e) { throw new Error('PDF 檔案不合法或無法解析，請重新上傳'); }
      msg.textContent = `已讀取 ${ex.pages.length} 頁（${ex.images.length} 頁含影像），AI 辨識章節中，請稍候…`;
      const fd = new FormData();
      fd.append('pdf', f);
      fd.append('pages', JSON.stringify(ex.pages));
      fd.append('images', JSON.stringify(ex.images));
      const j = await api('upload', { method: 'POST', body: fd });
      const m = j.material;
      msg.classList.add('text-success');
      msg.textContent = `✅ 上傳成功：${m.title}｜版本 ${m.version}｜共 ${m.page_count} 頁，辨識出 ${m.units.length} 個學習單元：\n` +
        m.units.map((u, i) => `${i + 1}. ${u.title}（第 ${u.page_start}–${u.page_end} 頁）`).join('\n');
      $('pdf').value = '';
      loadMaterials();
    } catch (e) { msg.classList.add('text-danger'); msg.textContent = '❌ ' + e.message; }
    $('btnUpload').disabled = false;
  });

  $('btnAiTest').addEventListener('click', async () => {
    const msg = $('upMsg'); msg.className = 'small mt-2 pre-wrap'; msg.textContent = '測試 AI 連線中…';
    try { const j = await api('ai_test'); msg.classList.add('text-success'); msg.textContent = `✅ AI 連線成功（模型 ${j.model}，${j.seconds} 秒）：${j.reply}`; }
    catch (e) { msg.classList.add('text-danger'); msg.textContent = '❌ ' + e.message; }
  });

  // ---------- 儀表板 ----------
  async function loadDashboard() {
    const mid = $('fMat').value || 'all';
    const j = await api('dashboard&material_id=' + encodeURIComponent(mid) + '&q=' + encodeURIComponent($('search').value.trim()));
    const s = j.summary;
    const cards = [['學生人數', s.students], ['學習次數', s.sessions], ['已結束次數', s.ended], ['累計答題', s.total],
      ['首次答對', s.first_ok], ['重試答對', s.retry_ok], ['整體正確率', s.rate]];
    $('stats').innerHTML = cards.map(([l, n]) => `<div class="col-6 col-md"><div class="card stat-card text-center p-2 shadow-sm"><div class="num">${n}</div><div class="lbl">${l}</div></div></div>`).join('');
    const labels = Object.keys(j.distribution), data = Object.values(j.distribution);
    if (chart) chart.destroy();
    chart = new Chart($('chart'), {
      type: 'bar',
      data: { labels, datasets: [{ label: '人數', data, backgroundColor: ['#198754', '#0d6efd', '#dc3545', '#adb5bd'] }] },
      options: { plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
    });
    $('stuBody').innerHTML = j.students.length ? j.students.map(x => `<tr>
      <td>${esc(x.student_id)}</td><td>${x.sessions}</td><td>${x.total}</td><td>${x.first_ok}</td><td>${x.retry_ok}</td>
      <td>${x.rate}</td><td>${badge(x.level)}</td>
      <td><button class="btn btn-sm btn-outline-primary" data-stu="${esc(x.student_id)}">歷程</button></td></tr>`).join('')
      : '<tr><td colspan="8" class="text-center text-muted">查無符合的學號</td></tr>';
  }
  function badge(l) { const c = { '專業': 'success', '普通': 'primary', '需加強': 'danger', '尚未評估': 'secondary' }[l] || 'secondary'; return `<span class="badge bg-${c}">${l}</span>`; }
  $('btnRefresh').addEventListener('click', () => { loadMaterials().then(() => {}); loadDashboard(); });
  $('fMat').addEventListener('change', () => { loadDashboard(); $('histCard').hidden = true; $('detailCard').hidden = true; });
  $('btnSearch').addEventListener('click', async () => {
    await loadDashboard();
    const q = $('search').value.trim();
    if (q) openStudent(q);
  });
  $('search').addEventListener('keydown', e => { if (e.key === 'Enter') $('btnSearch').click(); });
  $('stuBody').addEventListener('click', e => { const b = e.target.closest('[data-stu]'); if (b) openStudent(b.dataset.stu); });

  async function openStudent(sid) {
    const j = await api('student&student_id=' + encodeURIComponent(sid) + '&material_id=' + encodeURIComponent($('fMat').value || 'all'));
    $('histCard').hidden = false; $('detailCard').hidden = true;
    $('histTitle').textContent = `學號 ${sid} 的學習歷程`;
    if (!j.found) { $('histBody').innerHTML = '<div class="text-muted">查無此學號的學習紀錄（若有完全相符的學號才會顯示）。</div>'; return; }
    const c = j.cumulative;
    $('histBody').innerHTML = `<div class="mb-2">累計：作答 <b>${c.total}</b> 題、首次答對 <b>${c.first_ok}</b>、重試答對 <b>${c.retry_ok}</b>、累計首次正確率 <b>${c.rate}</b>、等級 ${badge(c.level)}</div>
      <div class="table-responsive"><table class="table table-sm table-bordered">
      <thead class="table-light"><tr><th>#</th><th>教材（版本）</th><th>章節</th><th>開始時間</th><th>狀態</th><th>回合</th><th>答題</th><th>首次/重試答對</th><th>正確率</th><th>等級</th><th></th></tr></thead>
      <tbody>${j.sessions.map(s => `<tr><td>${s.id}</td><td>${esc(s.material)}（${s.version}）</td><td class="small">${esc(s.units)}</td>
        <td class="small">${s.started_at}${s.ended_at ? '<br>結束 ' + s.ended_at : ''}</td><td>${s.status}</td><td>${s.rounds}</td><td>${s.total}</td>
        <td>${s.first_ok} / ${s.retry_ok}</td><td>${s.rate}</td><td>${badge(s.level)}</td>
        <td><button class="btn btn-sm btn-outline-dark" data-sess="${s.id}">明細</button></td></tr>`).join('')}</tbody></table></div>`;
  }
  $('histBody').addEventListener('click', e => { const b = e.target.closest('[data-sess]'); if (b) openSession(b.dataset.sess); });

  const actName = { next: '出題', answer_first: '首次作答', answer_retry: '重試作答', reflect: '反思', ask: '教材提問', end: '結束學習' };
  async function openSession(id) {
    const j = await api('session_detail&session_id=' + id);
    const s = j.session;
    $('detailCard').hidden = false;
    $('detailTitle').textContent = `學習紀錄 #${s.id} 明細（${s.student_id}）`;
    const qs = j.questions.map(q => `
      <div class="border rounded p-2 mb-2">
        <div><b>第 ${q.seq} 題</b> <span class="badge bg-info text-dark">${q.difficulty_name}</span> <span class="small text-muted">${q.created_at}｜狀態：${q.state}｜結果：${{ up: '升級', keep: '維持', down: '降級' }[q.outcome] || '未結案'}</span></div>
        <div class="mt-1">${esc(q.stem)}</div>
        <ul class="mb-1 small">${Object.entries(q.options).map(([k, v]) => `<li>${k === q.answer ? '✅ ' : ''}(${k}) ${esc(v)}</li>`).join('')}</ul>
        <div class="small">正解：(${q.answer})｜首次作答：${q.first_choice ? `(${q.first_choice}) ${q.first_correct == 1 ? '✔ 正確' : '✘ 錯誤'}｜${q.first_at}` : '尚未作答'}
          ${q.retry_choice ? `｜重試：(${q.retry_choice}) ${q.retry_correct == 1 ? '✔ 正確' : '✘ 錯誤'}｜${q.retry_at}` : ''}</div>
        ${q.hint ? `<div class="small">💡 提示：${esc(q.hint)}</div>` : ''}
        ${q.reflect1 ? `<div class="small">📝 反思一：${esc(q.reflect1)} → AI 判讀：${q.reflect1_pass == 1 ? '通過' : '未通過'}（${esc(q.reflect1_feedback)}）</div>` : ''}
        ${q.reflect2 ? `<div class="small">📝 反思二：${esc(q.reflect2)} → AI 判讀：${q.reflect2_pass == 1 ? '通過' : '未通過'}（${esc(q.reflect2_feedback)}）</div>` : ''}
        <div class="small">📖 解說：${esc(q.explanation)}${q.cite_quote ? `<br>引用第 ${q.cite_page} 頁：「${esc(q.cite_quote)}」` : ''}</div>
      </div>`).join('') || '<div class="text-muted">尚無題目</div>';
    const ev = j.events.map(e => `<tr><td>${e.round_no}</td><td class="small">${e.created_at}</td><td>${actName[e.action] || e.action}</td>
      <td class="small pre-wrap">${esc(e.student_text)}</td><td class="small pre-wrap">${esc(e.system_text)}</td></tr>`).join('');
    $('detailBody').innerHTML = `<div class="small mb-2">教材：${esc(s.material_title)}（${s.version}）｜章節：${esc(s.units)}｜狀態：${s.status === 'ended' ? '已結束' : '進行中'}｜回合：${s.rounds}｜
      答題 ${j.stats.total}、首次答對 ${j.stats.first_ok}、重試答對 ${j.stats.retry_ok}、正確率 ${j.stats.rate}、等級 ${badge(j.stats.level)}</div>
      <h6>逐題明細</h6>${qs}
      <h6 class="mt-3">對話明細（依回合）</h6>
      <div class="table-responsive"><table class="table table-sm table-bordered"><thead class="table-light"><tr><th>回合</th><th>時間</th><th>動作</th><th>學生</th><th>系統／AI 回應</th></tr></thead><tbody>${ev}</tbody></table></div>
      ${s.report ? `<h6>學習回報</h6><pre class="pre-wrap bg-light p-2">${esc(s.report)}</pre>` : ''}`;
    $('detailCard').scrollIntoView({ behavior: 'smooth' });
  }

  // ---------- 啟動 ----------
  api('me').then(j => j.teacher ? showAdmin() : showLogin()).catch(showLogin);
})();
