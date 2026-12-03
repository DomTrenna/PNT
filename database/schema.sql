-- Controle de Ponto — esquema MySQL 8+ (também compatível com MariaDB 10.5+)
-- Importe com:  mysql -u USUARIO -p NOME_DO_BANCO < database/schema.sql
-- (em hospedagem compartilhada, use o "Importar" do phpMyAdmin)

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS users (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  nickname            VARCHAR(40)  NOT NULL COMMENT 'como o usuário digitou',
  nickname_normalized VARCHAR(40)  NOT NULL COMMENT 'minúsculas; base da unicidade',
  recovery_code_hash  VARCHAR(255) NOT NULL COMMENT 'hash (password_hash) do código de recuperação',
  status              ENUM('active','blocked') NOT NULL DEFAULT 'active',
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at       DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_nickname_normalized (nickname_normalized)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- A collation *_unicode_ci também ignora acentos: "José" e "jose" contam como o mesmo nickname.

CREATE TABLE IF NOT EXISTS user_devices (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id      BIGINT UNSIGNED NOT NULL,
  selector     CHAR(16) NOT NULL,
  token_hash   CHAR(64) NOT NULL COMMENT 'SHA-256 do validador guardado no cookie',
  created_at   DATETIME NOT NULL,
  last_used_at DATETIME NOT NULL,
  expires_at   DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_user_devices_selector (selector),
  KEY idx_user_devices_user (user_id),
  CONSTRAINT fk_user_devices_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS time_records (
  id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     BIGINT UNSIGNED NOT NULL,
  work_date   DATE     NOT NULL COMMENT 'data da entrada (início do ciclo)',
  entry_time  DATETIME NOT NULL,
  lunch_start DATETIME NULL,
  lunch_end   DATETIME NULL,
  exit_time   DATETIME NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_time_records_user_date (user_id, work_date),   -- uma jornada por usuário/dia; atende também as consultas por usuário e data
  KEY idx_time_records_date (work_date),
  CONSTRAINT fk_time_records_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  -- Última linha de defesa: a ordem cronológica é garantida também pelo banco.
  CONSTRAINT chk_time_records_sequence CHECK (
        (lunch_start IS NULL OR lunch_start >= entry_time)
    AND (lunch_end   IS NULL OR (lunch_start IS NOT NULL AND lunch_end >= lunch_start))
    AND (exit_time   IS NULL OR (lunch_end   IS NOT NULL AND exit_time >= lunch_end))
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rate_limits (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  action     VARCHAR(40) NOT NULL,
  key_hash   CHAR(64)    NOT NULL,
  created_at DATETIME    NOT NULL,
  PRIMARY KEY (id),
  KEY idx_rate_limits_lookup (action, key_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Auditoria (cadastros, logins, marcações). Sem FK de propósito: o histórico sobrevive a exclusões.
CREATE TABLE IF NOT EXISTS audit_log (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id    BIGINT UNSIGNED NULL,
  event      VARCHAR(40)  NOT NULL,
  details    VARCHAR(255) NULL,
  ip_hash    CHAR(64)     NOT NULL,
  created_at DATETIME     NOT NULL,
  PRIMARY KEY (id),
  KEY idx_audit_user_date (user_id, created_at),
  KEY idx_audit_event_date (event, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
