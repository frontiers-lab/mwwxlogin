-- WeChat login mapping tables (PostgreSQL).

CREATE TABLE IF NOT EXISTS /*_*/wechatlogin_identity (
  wli_id SERIAL NOT NULL,
  wli_user_id INT NOT NULL DEFAULT 0,
  wli_global_id INT NOT NULL DEFAULT 0,
  wli_username TEXT NOT NULL DEFAULT '',
  wli_unionid TEXT DEFAULT NULL,
  wli_created TIMESTAMPTZ NOT NULL,
  wli_updated TIMESTAMPTZ NOT NULL,
  PRIMARY KEY (wli_id)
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
  wla_id SERIAL NOT NULL,
  wla_identity_id INT NOT NULL DEFAULT 0,
  wla_appid TEXT NOT NULL DEFAULT '',
  wla_openid TEXT NOT NULL DEFAULT '',
  wla_nickname TEXT NOT NULL DEFAULT '',
  wla_created TIMESTAMPTZ NOT NULL,
  wla_updated TIMESTAMPTZ NOT NULL,
  PRIMARY KEY (wla_id)
);

CREATE UNIQUE INDEX IF NOT EXISTS /*i*/wla_app_openid
  ON /*_*/wechatlogin_app (wla_appid, wla_openid);
CREATE INDEX IF NOT EXISTS /*i*/wla_identity
  ON /*_*/wechatlogin_app (wla_identity_id);
