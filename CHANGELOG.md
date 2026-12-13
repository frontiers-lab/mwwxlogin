# Changelog

## 1.2.0 — 2026-12-13

Security and correctness fixes from a full audit; several behaviours change,
so read the upgrade notes in `docs/deployment.md` and
`docs/configuration.md`.

- CentralAuth ownership (invariant 4) is now enforced on every path: the
  fallback that attached an existing same-name global account without an
  ownership check is removed, and link listing/unlinking verify attachment.
  If attaching (or recording the mapping) fails, the login fails visibly
  instead of silently succeeding with an unattached account.
- Unionid handling: a unionid that appears after an identity was linked by
  `openid` is backfilled; if the unionid and the `(appid, openid)` pair
  belong to two different identities, login fails with an explicit conflict
  error and administrator merge guidance instead of guessing.
- Multi-app deployments with `$wgWeChatLoginUnionIdPolicy = 'prefer'` now get
  a configuration warning (use `require`). If the userinfo request fails and
  no unionid is available, an unlinked identity is not auto-created even
  under `prefer` (fail-closed).
- Configuration errors are no longer silent: skipped/normalised apps and
  settings (unknown type/scope/mode/policy, duplicate `appid`, unknown
  `label` message key, clamped numbers, non-HTTPS redirect URI, …) log a
  warning on the `WeChatLogin` channel. `appid`/`secret` are trimmed, the
  unionid policy is case-insensitive, boolean settings are parsed strictly,
  and an unknown `label` falls back to the per-type default.
- Empty `$wgSecretKey` now fails closed in the legacy `hash`/`nickname`
  username modes instead of deriving predictable names from a known constant.
- Starting a link is now POST + CSRF token from
  `Special:WeChatLogin/manage` (a bare GET no longer starts the flow), like
  unlinking. Error pages offer a return link to the login/manage page.
- Button labels differ by app type by default (scan vs. inside-WeChat),
  presentation is scene-aware, link buttons use binding wording, and button
  colours meet WCAG AA contrast.
- WeChat API errors are split for users: configuration-class errcodes say
  "site configuration problem, contact an administrator"; retry-class ones
  say to start again or wait. A failed userinfo request (incl. `48001`) is
  documented and handled per unionid policy instead of being silently
  swallowed.
- Nickname-as-real-name now applies only at account creation and never
  overwrites/refills the field on later logins. The WeChat avatar is not
  stored or displayed.
- Documentation corrected and expanded (CentralAuth renames, replica
  fallback, SUL3 keys, logging setup, deployment checklist, disable/
  uninstall, manual SQL for admin unlink/stale rows/identity merge/store
  migration, AutoCreate default-on risk).
- Tests/CI expanded: StateManager, Store and Client coverage, and CI installs
  CentralAuth and SQLite and runs the PHP 8.1 floor.

## 1.1.0 — date not recorded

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

## 1.0.0 — date not recorded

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
