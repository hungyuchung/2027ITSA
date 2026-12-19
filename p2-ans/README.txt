team053 題目二：適性化 AI 學習網站
================================
入口：team053-2.html（學生端）；teacher.html（教師後台，帳號 teacher / 密碼 password2027Q#）

【安裝】
1. 將 p2-ans 資料夾放到 XAMPP htdocs 下，啟動 Apache + MySQL。
2. phpMyAdmin 匯入 team053-2.sql（建立資料庫 team053_q2 與教師帳號）。
3. 設定 AI 環境變數（擇一）：
   (a) 系統環境變數 AI_API_KEY / AI_BASE_URL / AI_MODEL（設定後重啟 Apache）
   (b) 複製 .env.example 為 .env 並填值（.env 已由 .htaccess 禁止外部存取）
   AI_BASE_URL 範例：https://api.openai.com/v1（程式會呼叫 {AI_BASE_URL}/chat/completions）
4. 開啟 http://localhost/p2-ans/teacher.html 登入並上傳 PDF 教材。

【架構】
- api.php：所有後端 API（教師登入/權限、教材上傳解析、出題、作答、反思、問答、結束、儀表板）
- inc/core.php：環境變數、PDO 資料庫、OpenAI 相容 AI 呼叫（金鑰只在後端）
- student.js / teacher.js：前端；libs/：本地 Bootstrap、Chart.js、pdf.js（不使用 CDN）
- uploads/：上傳的 PDF（每次上傳獨立版本）
- 所有 AI 呼叫（影像文字辨識、教材章節解析、出題、觀念提示、反思判讀、教材問答）皆由後端發起。

【規則實作重點】
- 答案在題目結案前不會傳到前端；首答錯→AI 提示保留原題；再錯→公布正解+原文引用並降級；
  重試答對→維持；首答對→反思（AI 判讀）通過升級，追加引導一次仍未通過則維持。第一題中等。
- 每個動作即時寫入 MariaDB（questions、events），回合數於每個學生動作 +1；
  req_id 防重送，重複結束只回傳原回報，不重複計數。
- 表現等級依首次正確率：專業≥80%、普通60%~<80%、需加強<60%、無作答為尚未評估。
