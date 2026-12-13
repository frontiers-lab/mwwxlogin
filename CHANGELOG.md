# Changelog

## 1.0.0

Initial release.

- MediaWiki 1.43+ `AuthManager` primary provider with a WeChat redirect flow.
- Website app QR login (`qrconnect` / `snsapi_login`).
- Official account OAuth (`oauth2` / `snsapi_userinfo` / `snsapi_base`).
- Multiple apps, unionid-based identity unification.
- Local and CentralAuth-backed mapping stores.
- Automatic account creation with HMAC-derived usernames.
- Account linking/unlinking UI at `Special:WeChatLogin/manage`.
- CentralAuth global account creation without a usable password, local attach,
  and lock/suppression checks.
- MySQL/MariaDB, PostgreSQL and SQLite schemas.
- English, Simplified Chinese and Traditional Chinese messages.
