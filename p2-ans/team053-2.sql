-- team053 題目二：適性化 AI 學習網站 資料庫
CREATE DATABASE IF NOT EXISTS team053_q2 DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE team053_q2;

CREATE TABLE IF NOT EXISTS teachers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 帳號 teacher / 密碼 password2027Q#（已雜湊）
INSERT IGNORE INTO teachers (username, password_hash)
VALUES ('teacher', '$2y$10$tGCDdAdPECNtW/LA3buGFeboTDbXoJIBc6DRcyBZzDffNf7Xp.isS');

-- 教材：每次上傳都是獨立版本
CREATE TABLE IF NOT EXISTS materials (
  id INT AUTO_INCREMENT PRIMARY KEY,
  version CHAR(8) NOT NULL UNIQUE,
  title VARCHAR(255) NOT NULL,
  filename VARCHAR(255) NOT NULL,
  stored_path VARCHAR(255) NOT NULL,
  page_count INT NOT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 每頁文字（含影像文字辨識結果）
CREATE TABLE IF NOT EXISTS material_pages (
  material_id INT NOT NULL,
  page_no INT NOT NULL,
  content MEDIUMTEXT NOT NULL,
  PRIMARY KEY (material_id, page_no),
  FOREIGN KEY (material_id) REFERENCES materials(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 學習單元
CREATE TABLE IF NOT EXISTS units (
  id INT AUTO_INCREMENT PRIMARY KEY,
  material_id INT NOT NULL,
  seq INT NOT NULL,
  title VARCHAR(255) NOT NULL,
  page_start INT NOT NULL,
  page_end INT NOT NULL,
  FOREIGN KEY (material_id) REFERENCES materials(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 學習紀錄（每次開始學習建立新的一筆）
CREATE TABLE IF NOT EXISTS learn_sessions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  student_id VARCHAR(50) NOT NULL,
  material_id INT NOT NULL,
  unit_ids VARCHAR(255) NOT NULL,
  unit_titles TEXT NOT NULL,
  page_start INT NOT NULL,
  page_end INT NOT NULL,
  pages_list VARCHAR(255) NOT NULL,
  status ENUM('active','ended') NOT NULL DEFAULT 'active',
  difficulty TINYINT NOT NULL DEFAULT 2,   -- 1 基礎 2 中等 3 進階
  rounds INT NOT NULL DEFAULT 0,
  report MEDIUMTEXT NULL,
  started_at DATETIME NOT NULL,
  ended_at DATETIME NULL,
  INDEX (student_id),
  FOREIGN KEY (material_id) REFERENCES materials(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 逐題紀錄
CREATE TABLE IF NOT EXISTS questions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  seq INT NOT NULL,
  difficulty TINYINT NOT NULL,
  stem TEXT NOT NULL,
  options_json TEXT NOT NULL,
  answer CHAR(1) NOT NULL,
  explanation TEXT NOT NULL,
  cite_page INT NULL,
  cite_quote TEXT NULL,
  state ENUM('await_first','await_retry','await_reflect','await_reflect2','closed') NOT NULL DEFAULT 'await_first',
  first_choice CHAR(1) NULL,
  first_correct TINYINT NULL,
  first_at DATETIME NULL,
  hint TEXT NULL,
  retry_choice CHAR(1) NULL,
  retry_correct TINYINT NULL,
  retry_at DATETIME NULL,
  reflect1 TEXT NULL,
  reflect1_pass TINYINT NULL,
  reflect1_feedback TEXT NULL,
  reflect2 TEXT NULL,
  reflect2_pass TINYINT NULL,
  reflect2_feedback TEXT NULL,
  outcome ENUM('up','keep','down') NULL,
  created_at DATETIME NOT NULL,
  closed_at DATETIME NULL,
  FOREIGN KEY (session_id) REFERENCES learn_sessions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 互動明細（每回合一筆）
CREATE TABLE IF NOT EXISTS events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  session_id INT NOT NULL,
  question_id INT NULL,
  round_no INT NOT NULL,
  action VARCHAR(30) NOT NULL,
  student_text TEXT NULL,
  system_text MEDIUMTEXT NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (session_id) REFERENCES learn_sessions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 防止重送重複計數
CREATE TABLE IF NOT EXISTS requests (
  session_id INT NOT NULL,
  req_id VARCHAR(64) NOT NULL,
  response MEDIUMTEXT NOT NULL,
  PRIMARY KEY (session_id, req_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
