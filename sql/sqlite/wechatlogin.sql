-- WeChat login mapping tables (SQLite).

CREATE TABLE IF NOT EXISTS /*_*/wechatlogin_identity (
  wli_id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
  wli_user_id INTEGER NOT NULL DEFAULT 0,
  wli_global_id INTEGER NOT NULL DEFAULT 0,
  wli_username BLOB NOT NULL DEFAULT '',
  wli_unionid BLOB DEFAULT NULL,
  wli_created BLOB NOT NULL,
  wli_updated BLOB NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS /*i*/wli_unionid
  ON /*_*/wechatlogin_identity (wli_unionid);
CREATE INDEX IF NOT EXISTS /*i*/wli_user_id
  ON /*_*/wechatlogin_identity (wli_user_id);
CREATE INDEX IF NOT EXISTS /*i*/wli_global_id
  ON /*_*/wechatlogin_identity (wli_global_id);
CREATE INDEX IF NOT EXISTS /*i*/wli_username
  ON /*_*/wechatlogin_identity (wli_username);

CREATE TABLE IF NOT EXISTS /*_*/wechatlogin_app (
  wla_id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
  wla_identity_id INTEGER NOT NULL DEFAULT 0,
  wla_appid BLOB NOT NULL DEFAULT '',
  wla_openid BLOB NOT NULL DEFAULT '',
  wla_nickname BLOB NOT NULL DEFAULT '',
  wla_created BLOB NOT NULL,
  wla_updated BLOB NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS /*i*/wla_app_openid
  ON /*_*/wechatlogin_app (wla_appid, wla_openid);
CREATE INDEX IF NOT EXISTS /*i*/wla_identity
  ON /*_*/wechatlogin_app (wla_identity_id);
