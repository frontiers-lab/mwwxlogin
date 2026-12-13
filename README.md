# WeChatLogin

WeChat login for MediaWiki 1.43+, with first-class CentralAuth support and a
single-wiki mode.

The extension authenticates through WeChat's OAuth2 endpoints and integrates
with MediaWiki's `AuthManager`. It never handles WeChat passwords, never sends
the app secret to the browser, and uses a one-time `state` value bound to the
browser session.

## Features

- Website-app QR login (`snsapi_login`, `open.weixin.qq.com/connect/qrconnect`).
- Official-account OAuth inside the WeChat browser (`snsapi_userinfo` or
  `snsapi_base`).
- Multiple WeChat apps at once (for example a website app for desktop and an
  official account for mobile). Default button labels differ by app type
  (scan-to-log-in for a website app, log-in-inside-WeChat for an official
  account) and the button presentation is scene-aware, so users are steered
  to the app that works in the browser they are actually using.
- Automatic account creation, or strict "link first" mode.
- Account linking and unlinking from `Special:WeChatLogin/manage`.
- Local mapping table for a single wiki.
- Shared mapping table in the CentralAuth database for a wiki farm, keyed by
  the CentralAuth global user id.
- Unionid support, so the same person is one account across multiple apps.
  If a unionid only starts being returned after an account was already linked
  by `openid`, it is backfilled onto the existing identity. If the unionid
  and the `(appid, openid)` pair point at two different existing identities,
  login fails with an explicit conflict error instead of silently picking
  one; an administrator must merge the identities (see
  [docs/deployment.md](docs/deployment.md)).
- User-chosen usernames for new accounts (the default), validated against
  MediaWiki's rules and existing local/CentralAuth accounts. Conflicts are
  recoverable: the user stays on the form and picks another name.
- Optional legacy hash (pseudonymous) or nickname-based usernames. Both include
  an HMAC suffix derived from `$wgSecretKey`.
- Works alongside local passwords and CentralAuth password login; it adds a
  primary provider instead of replacing the existing stack.
- No JavaScript SDK and no third-party PHP dependencies.

## Requirements

- MediaWiki **1.43 or later**.
- PHP 8.1 or later (whatever the MediaWiki version supports).
- A WeChat **website app** (网站应用) and/or an **official account** (公众号)
  with the OAuth web authorization capability.
- HTTPS in production. WeChat requires the callback domain to be verified and
  registered.
- Optional: [CentralAuth](https://www.mediawiki.org/wiki/Extension:CentralAuth)
  for a shared login across a wiki farm.

## Installation

Place the directory in `extensions/WeChatLogin` (or symlink it) and add:

```php
wfLoadExtension( 'WeChatLogin' );
```

Run the schema update on every wiki:

```bash
php maintenance/run.php update
```

In CentralAuth mode this creates `wechatlogin_identity` and
`wechatlogin_app` in the `virtual-centralauth` database. In local mode the same
tables are created in the wiki database.

### Required permission for automatic account creation

MediaWiki's `AuthManager` uses the `autocreateaccount` right when it creates a
local account during login. Grant it to anonymous visitors, otherwise WeChat
users without a local account cannot be logged in automatically:

```php
$wgGroupPermissions['*']['autocreateaccount'] = true;
```

If you do not want automatic account creation, set
`$wgWeChatLoginAutoCreate = false;` and link WeChat from an existing account
instead.

> **Warning — automatic creation is on by default.**
> `$wgWeChatLoginAutoCreate` defaults to `true`. Combined with the
> `autocreateaccount` grant above, this means **any WeChat user can create a
> wiki account through this extension even if public registration is closed**
> (`createaccount` denied to `*`). The WeChat flow does not go through the
> normal registration form, so do not assume registration-form controls
> apply: whether CAPTCHA (e.g. ConfirmEdit), account-creation throttling or
> AbuseFilter rules actually intercept an AuthManager auto-creation depends
> on your MediaWiki version and installed extensions — **verify this on your
> own wiki** (this interaction is not tested by this extension). If you rely
> on closed registration, either set `$wgWeChatLoginAutoCreate = false;`
> (strict "link first" mode) or confirm the controls above really cover the
> auto-creation path before going live.

## WeChat console setup

### Website app (desktop QR code)

1. Create a 网站应用 in the WeChat Open Platform console.
2. Copy the **AppID** and **AppSecret**.
3. Set the **授权回调域** (authorized callback domain) to the domain that serves
   the wiki, for example `wiki.example.org`. The callback URL is
   `https://wiki.example.org/wiki/Special:WeChatLogin/callback` (adjust for your
   `$wgScriptPath`).
4. The app must be approved before `snsapi_login` works. Website apps normally
   require an ICP-registered domain in mainland China.

### Official account (inside WeChat)

1. In the 公众号 console, set **网页授权域名** (web authorization domain) to the
   wiki domain.
2. Use the official account's AppID and AppSecret.
3. The callback URL is the same `Special:WeChatLogin/callback`.

### Unionid

If the website app and the official account are bound to the same WeChat Open
Platform account, WeChat returns the same `unionid` for the same person. The
extension then treats both apps as one identity. Without unionid, each
`appid + openid` pair is a separate identity.

## Configuration

Minimal single-app configuration:

```php
wfLoadExtension( 'WeChatLogin' );

$wgWeChatLoginApps = [
	'website' => [
		'appid' => 'wx0123456789abcdef',
		'secret' => 'YOUR_APP_SECRET',
		'type' => 'qrconnect',       // website QR login
		// 'label' => 'wechatlogin-button-label', // optional message key
		// 'redirect_uri' => 'https://wiki.example.org/wiki/Special:WeChatLogin/callback',
	],
];

// Needed for automatic account creation:
$wgGroupPermissions['*']['autocreateaccount'] = true;
```

Website app plus official account:

```php
$wgWeChatLoginApps = [
	'website' => [
		'appid' => 'wx_website_appid',
		'secret' => 'website_secret',
		'type' => 'qrconnect',
		'label' => 'wechatlogin-button-label',
	],
	'official' => [
		'appid' => 'wx_official_appid',
		'secret' => 'official_secret',
		'type' => 'oauth2',
		'scope' => 'snsapi_userinfo',
		'label' => 'wechatlogin-button-official',
	],
];
```

All settings:

| Setting | Default | Meaning |
| --- | --- | --- |
| `$wgWeChatLoginApps` | `[]` | Map of app key to `appid`, `secret`, `type`, optional `scope`, `label`, `redirect_uri`, `lang`. |
| `$wgWeChatLoginStore` | `'auto'` | `auto` (CentralAuth if installed, otherwise local), `local`, or `central`. |
| `$wgWeChatLoginAutoCreate` | `true` | Create a wiki account when the WeChat identity is not linked. |
| `$wgWeChatLoginUsernameMode` | `'manual'` | `manual` (user chooses a username), `hash` (`Wx` + 24 hex) or `nickname` (sanitised nickname + 16 hex). |
| `$wgWeChatLoginUsernamePrefix` | `'Wx'` | Prefix for hash-mode usernames. |
| `$wgWeChatLoginUnionIdPolicy` | `'prefer'` | `prefer`, `require`, or `ignore` (case-insensitive). With more than one app, use `require` — see Security notes. |
| `$wgWeChatLoginAllowLink` | `true` | Allow logged-in users to link WeChat. |
| `$wgWeChatLoginAllowUnlink` | `true` | Allow logged-in users to remove a link. |
| `$wgWeChatLoginUseNicknameAsRealName` | `false` | Copy the WeChat nickname into the real-name field when the account is created. Later logins never overwrite (or refill) the field. |
| `$wgWeChatLoginRedirectUri` | `''` | Override the callback URL for every app. Must match the WeChat console exactly. |
| `$wgWeChatLoginStateTtl` | `600` | OAuth state lifetime in seconds (60-3600). |
| `$wgWeChatLoginHttpTimeout` | `10` | WeChat API timeout in seconds (1-60). |
| `$wgWeChatLoginLanguage` | `'zh_CN'` | Language for userinfo requests. |

See [docs/configuration.md](docs/configuration.md) for examples and details.

## CentralAuth

With `$wgWeChatLoginStore = 'auto'` (the default) and CentralAuth installed, the
mapping tables are created in the CentralAuth database. The identity row stores
the CentralAuth global user id, so a link created on one wiki is visible on
every wiki.

```php
wfLoadExtension( 'CentralAuth' );
wfLoadExtension( 'WeChatLogin' );

// Optional; the default auto-detects CentralAuth.
$wgWeChatLoginStore = 'central';

$wgGroupPermissions['*']['autocreateaccount'] = true;
```

Important points:

- Load the extension on **every** wiki, including the CentralAuth central login
  wiki / shared login domain.
- Run `update.php` on all wikis (one central creation is enough, but running it
  everywhere keeps the update log consistent).
- In SUL2, each wiki's login starts on that wiki, so the callback domain must
  cover each wiki domain. If WeChat only allows one callback domain, use a
  single login wiki (or SUL3 shared domain) and point users there.
- In SUL3, the login happens on the shared login domain. Make sure the
  extension and the WeChat app configuration are present there, and add the
  provider (and the special page, if required) to
  `$wgCentralAuthSul3SharedDomainRestrictions`.
- The extension creates the global account (with no usable password) when the
  local account is first created, then attaches the local account through
  CentralAuth. Existing global accounts are never silently replaced or
  silently attached: if attachment cannot be verified as belonging to this
  login/identity, the login **fails visibly** instead of reporting success
  with an unattached account. The same attached-account verification applies
  to listing and unlinking links in central mode.
- If a global account exists with the generated name but the local account is
  not attached, explicit linking refuses with a merge-conflict error instead of
  risking an account takeover.

See [docs/centralauth.md](docs/centralauth.md) for the full SUL2/SUL3 setup.

## Account management

- `Special:WeChatLogin/manage` lists the current user's links and lets them
  link or unlink WeChat. Link buttons there use binding wording (not the
  login wording) and distinguish the app type/scene.
- Logged-in users also get a **WeChat login** item in the personal menu.
- Starting a link is a **POST with a CSRF token** from the manage page (like
  unlinking). A bare GET to `Special:WeChatLogin/link` no longer starts the
  OAuth flow, so old bookmarks/links to it will not work; always start from
  `Special:WeChatLogin/manage`.
- `Special:WeChatLogin/unlink` is likewise a POST endpoint with a CSRF token.
- If automatic creation is disabled, users must log in with their wiki account
  first, then link WeChat.
- Accounts created by WeChat have no usable password. Users can set one at
  `Special:ChangePassword` and an email at `Special:ChangeEmail` after logging
  in; neither asks for an old password in MediaWiki 1.43. Unlinking the only
  login method can lock the user out; the manage page shows a warning. Set a
  password or keep a second linked account first.
- On wikis with `$wgEmailConfirmToEdit = true`, a new WeChat user must set and
  confirm an email before editing. The manage page links to
  `Special:ChangeEmail` as a reminder.

## Login flow

1. The login form shows one button per configured app, labelled by app type
   by default (website app: scan with WeChat; official account: log in inside
   WeChat), with the presentation adjusted to the current scene (for example
   inside the WeChat browser vs. a desktop browser). A custom per-app `label`
   message key overrides the default label.
2. `WeChatLoginPrimaryAuthenticationProvider` stores a 64-character state in the
   session and redirects to WeChat.
3. WeChat redirects back to `Special:WeChatLogin/callback` with `code` and
   `state`.
4. The callback verifies the state, stores the code briefly in the session, and
   calls `AuthManager::continueAuthentication()`.
5. The provider exchanges the code server-side and resolves `openid`/`unionid`.
   If the identity is not linked yet and automatic creation is enabled, it asks
   the user to choose a username (in `manual` mode) and validates it against
   MediaWiki's rules and existing local/CentralAuth accounts.
6. On the next step the provider reserves the identity and returns PASS.
7. `AuthManager` creates the local account if needed and runs secondary
   providers (blocks, CentralAuth checks, etc.).
8. `postAuthentication` records the mapping and verifies the local account is
   attached to its CentralAuth global account. If attaching the account (or
   recording the mapping) fails, the login is reported as failed — it is not
   silently treated as a success — and the error page offers a way back to
   the login page (or, for link errors, to the manage page).

See [docs/architecture.md](docs/architecture.md) for the component diagram and
sequence.

## Security notes

- **Multiple apps: set `$wgWeChatLoginUnionIdPolicy = 'require';`.** With the
  default `prefer`, a login that returns no unionid (apps not bound to the
  same Open Platform account, or a failed userinfo request) falls back to the
  per-app `openid` identity, which can create a second account for the same
  person — and potentially a fresh account for someone whose first account
  was locked. The extension logs a configuration warning when several apps
  are configured with `prefer`, but the safe setting for a multi-app
  deployment is `require`. As a further guard, if the userinfo request fails
  and no unionid is available, an unlinked identity is not auto-created even
  under `prefer` (fail-closed); the user is asked to retry or contact an
  administrator.
- **Automatic account creation is on by default** and, together with the
  required `autocreateaccount` grant, lets any WeChat user create an account
  even on a wiki with closed public registration. Registration-form CAPTCHA
  and throttling may not cover this path; verify on your wiki or set
  `$wgWeChatLoginAutoCreate = false;`. See the warning under Installation.
- The app secret is only used in server-side requests. The browser only sees
  the public authorize URL.
- The OAuth `state` is random, one-time, session-bound and expires after
  `$wgWeChatLoginStateTtl`.
- Mapping lookups use `unionid` when available, then `(appid, openid)`. Unique
  indexes prevent one WeChat identity from being attached to two accounts.
- New usernames in `manual` mode are chosen by the user and validated against
  MediaWiki's rules, reserved names, local accounts and (when CentralAuth is
  loaded) global accounts. A conflict from these checks keeps the user on the
  form; the extension never invents a second name. If a name is taken between
  validation and account creation, the login is aborted
  (`wechatlogin-error-username-race`) instead of logging into the other
  account; the user must restart the WeChat login.
- The optional `hash`/`nickname` modes still append an HMAC of the WeChat
  identity keyed by `$wgSecretKey`. If `$wgSecretKey` is empty, those modes
  fail closed (no account is created with a predictable name) instead of
  falling back to a known constant; fix `$wgSecretKey` and retry. `manual`
  mode does not derive names from the secret. That makes generated names unpredictable
  and prevents an attacker from pre-registering the name of a target. Manual
  mode deliberately does not have this property: a user-chosen name can be
  squatted like any ordinary wiki username.
- A collision on a generated name is a hard failure, not a reason to create a
  second account. This avoids bypassing a CentralAuth lock by generating a new
  name.
- CentralAuth global accounts created by the extension have no usable password.
- The extension logs a short fingerprint of the openid, not the openid itself.
  It never logs the code, access token, app secret or state.
- Treat `$wgWeChatLoginApps` as a secret. Do not commit it to a public
  repository. See [docs/deployment.md](docs/deployment.md).

## Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| `redirect_uri` parameter error / `10003` | The callback URL in the WeChat console does not exactly match the URL the extension uses. Set `$wgWeChatLoginRedirectUri` or the app's `redirect_uri`. |
| `40029` invalid code | The code expired or was already used. Start the login again. |
| `40163` code been used | Double callback or a replayed tab. Start again. |
| `40164` IP not in whitelist | Add the wiki server's egress IP in the WeChat console (some official-account APIs require it). |
| `40013` invalid appid / `40125` invalid secret | Wrong `appid`/`secret` for the app type. |
| `48001` api unauthorized | Usually the userinfo call is not authorized for this app/account. The token identity may still log in an already-linked account, but without a unionid an unlinked identity will not be auto-created (see Security notes). Grant the scope/capability in the WeChat console, or use `snsapi_base` if you do not need the profile — and note `require` unionid policy needs a unionid source. |
| User sees "site configuration problem, contact an administrator" with a code | Configuration-class WeChat errors (e.g. `40013`/`40125`/`40164`, and `48001` at the token stage) are shown to users as an administrator problem, not as "try again". Check the `WeChatLogin` log for the errcode and fix the app configuration. Retry-class errors (e.g. `40029`/`40163`/`-1`/`45009`) tell the user to start again or wait. |
| Unionid conflict error | The unionid and the `(appid, openid)` pair belong to two different existing identities (typically created before the apps were bound to one Open Platform account). Login is refused rather than guessing. An administrator must merge the identities; see [docs/deployment.md](docs/deployment.md). |
| A configured app has no button / a setting seems ignored | Invalid configuration is skipped or normalised **and logged as a warning** on the `WeChatLogin` channel (missing/duplicate appid, unknown type/scope/mode/policy, unknown `label` message key, clamped numbers, multi-app `prefer`, non-HTTPS redirect URI, …). Check the log first; see [docs/configuration.md](docs/configuration.md) for per-key behaviour. |
| Login returns "no session" | Cookies are blocked or `$wgCookieSameSite` is too strict for the cross-site callback. Use `lax` for the session cookie. |
| "The login workflow is not in progress" | The session expired or the callback was opened in a different browser. The QR flow must return to the same browser session. |
| Account creation fails with a permission error | Grant `$wgGroupPermissions['*']['autocreateaccount'] = true;` or set `$wgWeChatLoginAutoCreate = false`. |
| Username form says the name is taken | The name exists locally or, with CentralAuth, on another wiki. Ask the user to choose another name; do not work around it by renaming an existing account. |
| CentralAuth conflict | Merge the local account with CentralAuth first (`Special:MergeAccount`); do not force-attach. |
| Tables missing | Run `php maintenance/run.php update` on the wiki, with CentralAuth loaded if using central mode. |

Logs are under the `WeChatLogin` channel. To capture them to a file:

```php
$wgDebugLogGroups['WeChatLogin'] = '/var/log/mediawiki/wechatlogin.log';
```

Configuration problems are logged at warning level and ordinary business
failures (rejected logins, conflicts) at info level, so this channel is the
first place to look. Enable broader debug logging only temporarily: the HTTP
client is written not to log request URLs that contain the app secret. See
[docs/deployment.md](docs/deployment.md) for details.

## Development

- `AGENTS.md` is the repository guide for other agents and contributors.
- [docs/development.md](docs/development.md) explains the code layout, invariants
  and test commands.
- Run `php -l` on every PHP file, `php tests/lint/check-i18n.php`, and validate
  JSON before committing. CI does the same and runs PHPUnit against MediaWiki
  1.43.
- PHPUnit tests live in `tests/phpunit/` and use MediaWiki's test framework.

## A note on the extension URL

`extension.json` declares
`https://www.mediawiki.org/wiki/Extension:WeChatLogin` as the extension URL
(shown on `Special:Version`). The existence and contents of that page have
**not been verified**; do not rely on it. The documentation in this
repository (this README and `docs/`) is the canonical documentation.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).

---

## 中文快速开始

1. 把 `WeChatLogin` 放进 MediaWiki 的 `extensions/`，在 `LocalSettings.php` 中：

```php
wfLoadExtension( 'WeChatLogin' );

$wgWeChatLoginApps = [
	'website' => [
		'appid' => '微信网站应用 AppID',
		'secret' => '微信网站应用 AppSecret',
		'type' => 'qrconnect',
	],
];

$wgGroupPermissions['*']['autocreateaccount'] = true;
```

2. 在微信开放平台创建「网站应用」，把「授权回调域」设置为 wiki 的域名；
   公众号则在「网页授权域名」中设置同一域名。
3. 执行 `php maintenance/run.php update`。
4. 如果使用 CentralAuth，扩展会自动把映射表建到 CentralAuth 共享库；
   确保所有 wiki 都加载本扩展，并在所有 wiki 上执行 update。
5. 登录页会按应用类型出现不同文案的按钮（网站应用为扫码登录、公众号为
   微信内登录），并按当前场景（微信内/桌面浏览器）调整呈现；首次登录的新
   用户会被要求选择一个用户名（默认 `manual` 模式），之后可在
   `Special:WeChatLogin/manage` 管理绑定。绑定与解绑都从该管理页以
   POST+令牌方式发起，直接打开 `Special:WeChatLogin/link` 的 GET 链接
   不再启动绑定流程。已建账号没有密码，可在 `Special:ChangePassword`
   设置。出错页会提供返回登录页/管理页的链接。
6. 注意两个默认值的风险：自动建号默认开启，配合上面的
   `autocreateaccount` 授权后，即使站点关闭了公开注册，任何微信用户仍可
   经本扩展建号，且不一定经过注册表单的验证码/节流——请自行在站点上
   确认，或设置 `$wgWeChatLoginAutoCreate = false;` 改为「先绑定」模式。
   配置了多个应用时，请把 `$wgWeChatLoginUnionIdPolicy` 设为 `'require'`，
   否则无 unionid 时可能为同一人建出第二个账号（多应用+`prefer` 会在
   日志中给出配置警告）。
7. 排障先看日志：配置错误记 warning、业务失败记 info，通道为
   `WeChatLogin`。例如在 `LocalSettings.php` 中加
   `$wgDebugLogGroups['WeChatLogin'] = '/var/log/mediawiki/wechatlogin.log';`
   即可落盘查看（路径按服务器实际情况调整）。

更多细节见 [docs/configuration.md](docs/configuration.md)、
[docs/centralauth.md](docs/centralauth.md) 和
[docs/deployment.md](docs/deployment.md)。
