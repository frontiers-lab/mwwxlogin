-- WeChat login mapping tables (PostgreSQL).
--
-- The identity table is one row per WeChat person. When the WeChat apps are
-- bound to the same Open Platform account, unionid identifies the person;
-- otherwise each (appid, openid) pair gets its own identity.
--
-- In CentralAuth mode this file is applied to the virtual-centralauth
-- database instead of the local wiki database.
--
-- There are deliberately no foreign keys: in central mode these tables live
-- in the CentralAuth database while the user/globaluser rows they reference
-- may live in other databases, so no FK to them is possible; and the
-- app -> identity link is kept FK-free as well so the schema stays identical
-- in local and central mode and reservation cleanup can delete rows in any
-- order. Uniqueness (one account per unionid, one identity per
-- (appid, openid)) is enforced by the unique indexes below, and referential
-- integrity is maintained by WeChatLoginStore.
--
-- Column byte limits match across dialects: username 255, unionid 128,
-- appid 64, openid 128, nickname 255 bytes.
-- TEXT columns are unbounded in PostgreSQL, so the byte limits are CHECK
-- constraints on octet_length() (bytes, like MySQL VARBINARY), not length()
-- (characters). The CHECKs only apply to freshly created tables; existing
-- tables keep working without them (see the upgrade note in the README /
-- Hooks schema updater).

CREATE TABLE IF NOT EXISTS /*_*/wechatlogin_identity (
  wli_id SERIAL NOT NULL,
  wli_user_id INT NOT NULL DEFAULT 0,
  wli_global_id INT NOT NULL DEFAULT 0,
  wli_username TEXT NOT NULL DEFAULT '',
  wli_unionid TEXT DEFAULT NULL,
  wli_created TIMESTAMPTZ NOT NULL,
  wli_updated TIMESTAMPTZ NOT NULL,
  PRIMARY KEY (wli_id),
  CONSTRAINT wli_username_len CHECK (octet_length(wli_username) <= 255),
  CONSTRAINT wli_unionid_len CHECK (wli_unionid IS NULL OR octet_length(wli_unionid) <= 128)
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
  PRIMARY KEY (wla_id),
  CONSTRAINT wla_appid_len CHECK (octet_length(wla_appid) <= 64),
  CONSTRAINT wla_openid_len CHECK (octet_length(wla_openid) <= 128),
  CONSTRAINT wla_nickname_len CHECK (octet_length(wla_nickname) <= 255)
);

CREATE UNIQUE INDEX IF NOT EXISTS /*i*/wla_app_openid
  ON /*_*/wechatlogin_app (wla_appid, wla_openid);
CREATE INDEX IF NOT EXISTS /*i*/wla_identity
  ON /*_*/wechatlogin_app (wla_identity_id);
