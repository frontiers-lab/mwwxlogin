-- WeChat login mapping tables (MySQL/MariaDB).
--
-- The identity table is one row per WeChat person. When the WeChat apps are
-- bound to the same Open Platform account, unionid identifies the person;
-- otherwise each (appid, openid) pair gets its own identity.
--
-- In CentralAuth mode this file is applied to the virtual-centralauth
-- database instead of the local wiki database.

CREATE TABLE IF NOT EXISTS /*_*/wechatlogin_identity (
  wli_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  wli_user_id INT UNSIGNED NOT NULL DEFAULT 0,
  wli_global_id INT UNSIGNED NOT NULL DEFAULT 0,
  wli_username VARBINARY(255) NOT NULL DEFAULT '',
  wli_unionid VARBINARY(128) DEFAULT NULL,
  wli_created BINARY(14) NOT NULL,
  wli_updated BINARY(14) NOT NULL,
  PRIMARY KEY (wli_id),
  UNIQUE INDEX /*i*/wli_unionid (wli_unionid),
  INDEX /*i*/wli_user_id (wli_user_id),
  INDEX /*i*/wli_global_id (wli_global_id),
  INDEX /*i*/wli_username (wli_username)
) /*$wgDBTableOptions*/;

CREATE TABLE IF NOT EXISTS /*_*/wechatlogin_app (
  wla_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  wla_identity_id INT UNSIGNED NOT NULL DEFAULT 0,
  wla_appid VARBINARY(64) NOT NULL DEFAULT '',
  wla_openid VARBINARY(128) NOT NULL DEFAULT '',
  wla_nickname VARBINARY(255) NOT NULL DEFAULT '',
  wla_created BINARY(14) NOT NULL,
  wla_updated BINARY(14) NOT NULL,
  PRIMARY KEY (wla_id),
  UNIQUE INDEX /*i*/wla_app_openid (wla_appid, wla_openid),
  INDEX /*i*/wla_identity (wla_identity_id)
) /*$wgDBTableOptions*/;
