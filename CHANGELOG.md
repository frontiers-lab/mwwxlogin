# Changelog

## 1.1.0

- New accounts created through WeChat now ask the user to choose a wiki
  username (`$wgWeChatLoginUsernameMode = 'manual'`, the new default).
- Usernames are validated against MediaWiki's rules, reserved names, local
  accounts and (with CentralAuth) global accounts. Invalid or taken names are
  recoverable: the user stays on the form and retries.
- Added an `AuthManagerVerifyAuthentication` guard that aborts a login if the
  chosen username was taken between validation and account creation, instead of
  attaching the WeChat identity to the other account. Such a login must be
  restarted; it cannot return to the username form.
- CentralAuth attachment verifies ownership: a global account is attached only
  when this login created it or the identity is already linked to its global
  id. A same-name global account created concurrently is refused with
  `wechatlogin-error-account-conflict`. Global-name checks also run when the
  mapping store is `local` but CentralAuth is loaded.
- The previous HMAC-derived `hash` and `nickname` modes remain available as
  explicit opt-outs. They still treat a generated-name collision as fatal.
- Existing accounts are unaffected; renaming still requires
  `Special:RenameUser`.
- Added an email hint on `Special:WeChatLogin/manage` and documented that
  WeChat-created accounts have no password until the user sets one at
  `Special:ChangePassword`.
- Added CI (PHP lint, JSON/i18n parity, MediaWiki 1.43 PHPUnit).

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
