-- Online Compiler - MySQL / MariaDB schema
-- Import with phpMyAdmin (XAMPP) or:  mysql -u root < database/schema.sql

CREATE DATABASE IF NOT EXISTS online_compiler
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE online_compiler;

CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username      VARCHAR(30)  NOT NULL,
  email         VARCHAR(120) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  created_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_login_at TIMESTAMP    NULL DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_username (username),
  UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS programs (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id     INT UNSIGNED NOT NULL,
  title       VARCHAR(100) NOT NULL,
  language    ENUM('c','cpp','java') NOT NULL,
  source_code MEDIUMTEXT   NOT NULL,
  stdin_input TEXT         NULL,
  created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_programs_user (user_id, updated_at),
  CONSTRAINT fk_programs_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS compilations (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id        INT UNSIGNED NOT NULL,
  program_id     INT UNSIGNED NULL,
  language       ENUM('c','cpp','java') NOT NULL,
  source_code    MEDIUMTEXT   NOT NULL,
  stdin_input    TEXT         NULL,
  status         ENUM('success','compile_error','runtime_error','timeout','blocked','rejected','internal_error') NOT NULL,
  output         MEDIUMTEXT   NULL,
  errors         MEDIUMTEXT   NULL,
  lexical_errors  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  syntax_errors   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  semantic_errors SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  exec_time_ms   INT UNSIGNED NULL,
  created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_compilations_user (user_id, created_at),
  CONSTRAINT fk_compilations_user    FOREIGN KEY (user_id)    REFERENCES users (id)    ON DELETE CASCADE,
  CONSTRAINT fk_compilations_program FOREIGN KEY (program_id) REFERENCES programs (id) ON DELETE SET NULL
) ENGINE=InnoDB;
