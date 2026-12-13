-- WeChat login mapping tables (SQLite).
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
-- BLOB columns are unbounded in SQLite, so the byte limits are CHECK
-- constraints. length() counts characters for text values, so the CAST AS
-- BLOB forces byte semantics (like MySQL VARBINARY) however the value was
-- stored. The CHECKs only apply to freshly created tables; adding them to
-- an existing SQLite table would require a table rebuild, so existing
-- installs rely on the code-side length checks instead.

CREATE TABLE IF NOT EXISTS /*_*/wechatlogin_identity (
  wli_id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
  wli_user_id INTEGER NOT NULL DEFAULT 0,
  wli_global_id INTEGER NOT NULL DEFAULT 0,
  wli_username BLOB NOT NULL DEFAULT '',
  wli_unionid BLOB DEFAULT NULL,
  wli_created BLOB NOT NULL,
  wli_updated BLOB NOT NULL,
  CONSTRAINT wli_username_len CHECK (length(CAST(wli_username AS BLOB)) <= 255),
  CONSTRAINT wli_unionid_len CHECK (wli_unionid IS NULL OR length(CAST(wli_unionid AS BLOB)) <= 128)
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
  wla_updated BLOB NOT NULL,
  CONSTRAINT wla_appid_len CHECK (length(CAST(wla_appid AS BLOB)) <= 64),
  CONSTRAINT wla_openid_len CHECK (length(CAST(wla_openid AS BLOB)) <= 128),
  CONSTRAINT wla_nickname_len CHECK (length(CAST(wla_nickname AS BLOB)) <= 255)
);

CREATE UNIQUE INDEX IF NOT EXISTS /*i*/wla_app_openid
  ON /*_*/wechatlogin_app (wla_appid, wla_openid);
CREATE INDEX IF NOT EXISTS /*i*/wla_identity
  ON /*_*/wechatlogin_app (wla_identity_id);
