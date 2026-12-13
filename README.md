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
  official account for mobile).
- Automatic account creation, or strict "link first" mode.
- Account linking and unlinking from `Special:WeChatLogin/manage`.
- Local mapping table for a single wiki.
- Shared mapping table in the CentralAuth database for a wiki farm, keyed by
  the CentralAuth global user id.
- Unionid support, so the same person is one account across multiple apps.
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
| `$wgWeChatLoginUnionIdPolicy` | `'prefer'` | `prefer`, `require`, or `ignore`. |
| `$wgWeChatLoginAllowLink` | `true` | Allow logged-in users to link WeChat. |
| `$wgWeChatLoginAllowUnlink` | `true` | Allow logged-in users to remove a link. |
| `$wgWeChatLoginUseNicknameAsRealName` | `false` | Copy the WeChat nickname into the real-name field on creation. |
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
  CentralAuth. Existing global accounts are never silently replaced.
- If a global account exists with the generated name but the local account is
  not attached, explicit linking refuses with a merge-conflict error instead of
  risking an account takeover.

See [docs/centralauth.md](docs/centralauth.md) for the full SUL2/SUL3 setup.

## Account management

- `Special:WeChatLogin/manage` lists the current user's links and lets them
  link or unlink WeChat.
- Logged-in users also get a **WeChat login** item in the personal menu.
- `Special:WeChatLogin/link?app=<key>` starts the linking OAuth flow.
- `Special:WeChatLogin/unlink` is a POST endpoint with a CSRF token.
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

1. The login form shows one "Log in with WeChat" button per configured app.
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
8. `postAuthentication` records the mapping and ensures the local account is
   attached to its CentralAuth global account.

See [docs/architecture.md](docs/architecture.md) for the component diagram and
sequence.

## Security notes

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
  identity keyed by `$wgSecretKey`. That makes generated names unpredictable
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
| `48001` api unauthorized | The official account has not been granted the userinfo scope. Use a website app or request the scope. |
| Login returns "no session" | Cookies are blocked or `$wgCookieSameSite` is too strict for the cross-site callback. Use `lax` for the session cookie. |
| "The login workflow is not in progress" | The session expired or the callback was opened in a different browser. The QR flow must return to the same browser session. |
| Account creation fails with a permission error | Grant `$wgGroupPermissions['*']['autocreateaccount'] = true;` or set `$wgWeChatLoginAutoCreate = false`. |
| Username form says the name is taken | The name exists locally or, with CentralAuth, on another wiki. Ask the user to choose another name; do not work around it by renaming an existing account. |
| CentralAuth conflict | Merge the local account with CentralAuth first (`Special:MergeAccount`); do not force-attach. |
| Tables missing | Run `php maintenance/run.php update` on the wiki, with CentralAuth loaded if using central mode. |

Logs are under the `WeChatLogin` channel. Enable debug logging only temporarily:
the HTTP client is written not to log request URLs that contain the app secret.

## Development

- `AGENTS.md` is the repository guide for other agents and contributors.
- [docs/development.md](docs/development.md) explains the code layout, invariants
  and test commands.
- Run `php -l` on every PHP file, `php tests/lint/check-i18n.php`, and validate
  JSON before committing. CI does the same and runs PHPUnit against MediaWiki
  1.43.
- PHPUnit tests live in `tests/phpunit/` and use MediaWiki's test framework.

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
5. 登录页会出现「使用微信登录」按钮；首次登录的新用户会被要求选择一个
   用户名（默认 `manual` 模式），之后可在 `Special:WeChatLogin/manage`
   管理绑定。已建账号没有密码，可在 `Special:ChangePassword` 设置。

更多细节见 [docs/configuration.md](docs/configuration.md)、
[docs/centralauth.md](docs/centralauth.md) 和
[docs/deployment.md](docs/deployment.md)。
