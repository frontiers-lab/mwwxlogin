# Configuration

All settings are read through `WeChatLoginConfig`. They are defined in
`extension.json` and can be overridden in `LocalSettings.php` after
`wfLoadExtension( 'WeChatLogin' )`.

**Misconfiguration is logged, not silent.** Whenever a value is skipped,
normalised or clamped (unknown enum value, invalid app, unknown `label`
message key, duplicate `appid`, out-of-range number, non-HTTPS redirect URI,
multiple apps with the `prefer` unionid policy, …), a warning is written to
the `WeChatLogin` log channel naming the setting/app key and the offending
value (never the secret). If a button is missing or a setting seems ignored,
check that log first — see [deployment.md](deployment.md) for how to capture
it. The per-key sections below describe each fallback.

## `$wgWeChatLoginApps`

Type: `array<string,array>`, default `[]`.

The core setting. Each key is a stable app key used in URLs and form field
names. Each value supports:

| Key | Required | Meaning |
| --- | --- | --- |
| `appid` | yes | WeChat AppID. |
| `secret` | yes | WeChat AppSecret. Never commit this. |
| `type` | no | `qrconnect` (website app, desktop QR) or `oauth2` (official account, inside WeChat). Aliases: `web`, `website`, `pc`, `qr` -> `qrconnect`; `mp`, `official`, `mobile`, `oauth` -> `oauth2`. Default `qrconnect`. |
| `scope` | no | For `qrconnect`, forced to `snsapi_login`. For `oauth2`, `snsapi_userinfo` (default) or `snsapi_base`. |
| `label` | no | **Message key** for the button label. Default depends on `type`: a scan-to-log-in label for `qrconnect`, a log-in-inside-WeChat label for `oauth2`. |
| `redirect_uri` | no | Per-app callback override. Must match the WeChat console exactly. Use HTTPS (see below). |
| `lang` | no | Language for userinfo requests. Default `$wgWeChatLoginLanguage`. Not a QR-page language setting. |

`appid` and `secret` are trimmed of surrounding whitespace, so a stray space
or newline from copy-pasting does not silently break authentication. An app
missing `appid` or `secret`, or with an unknown type, is skipped **with a
warning in the log**. Configuring the same `appid` under two app keys is a
configuration error and is likewise warned about — the two entries would
share one `(appid, openid)` mapping space; use one entry per WeChat app. An
unknown `scope` for `oauth2` is normalised to `snsapi_userinfo` with a
warning (check the log if you meant `snsapi_base`). If no valid app remains,
the login form has no WeChat button and `Special:WeChatLogin` shows a
configuration error.

### Single website app

```php
$wgWeChatLoginApps = [
	'website' => [
		'appid' => 'wx0123456789abcdef',
		'secret' => 'YOUR_WEBSITE_APP_SECRET',
		'type' => 'qrconnect',
	],
];
```

### Website app + official account

```php
$wgWeChatLoginApps = [
	'website' => [
		'appid' => 'wx_website_appid',
		'secret' => 'website_secret',
		'type' => 'qrconnect',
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

If both apps are bound to the same WeChat Open Platform account, the same
person gets the same `unionid` and therefore one wiki account. Without
unionid, the two apps create separate identities — which is why multi-app
deployments should set `$wgWeChatLoginUnionIdPolicy = 'require';` (the
extension warns in the log when several apps run with `prefer`).

### Custom button labels

`label` is a message key, not free text. Add a system message in the wiki, for
example `MediaWiki:Wechatlogin-button-official`, or leave it unset for the
per-type default. If the key does not resolve to an existing message, the
extension logs a warning and falls back to the per-type default label instead
of showing a missing-message marker on the button. Note the manage page's
link buttons use binding wording by app type; a custom `label` is for the
login/chooser buttons.

## `$wgWeChatLoginStore`

Type: `string`, default `'auto'`.

- `auto`: central when CentralAuth is installed, local otherwise.
- `local`: use the wiki database even if CentralAuth is installed.
- `central`: use `virtual-centralauth`; requires CentralAuth and its virtual
  domain. If CentralAuth is not installed, login, link, unlink and the manage
  page all fail with `wechatlogin-error-centralauth-missing` (the manage page
  does not misleadingly show "no links"), and `update.php` creates local
  tables with a warning.

An unrecognised store value is normalised to `auto` with a log warning.

Changing this after users have linked accounts requires a migration. The
extension does not migrate rows between databases automatically.

Do not set `local` on a wiki that is part of a CentralAuth farm unless you have
a specific reason. Accounts created from a local mapping are not global, so
CentralAuth password login for those accounts will not work as expected. Use
`auto` or `central` for a farm.

## `$wgWeChatLoginAutoCreate`

Type: `bool`, default `true`.

When true, an unlinked WeChat identity gets a new wiki account. When false,
only existing links can log in; users must log in with a wiki account first and
use `Special:WeChatLogin/manage` to link.

Automatic creation also requires:

```php
$wgGroupPermissions['*']['autocreateaccount'] = true;
```

If the right is missing, MediaWiki refuses the local account creation and the
login fails with a permission error. The identity reservation is cleaned up.

**Default-on risk:** with the default `true` plus the `autocreateaccount`
grant, any WeChat user can create an account even if public registration is
closed, and registration-form CAPTCHA/throttling may not cover this
AuthManager auto-creation path (depends on your MediaWiki/extensions —
verify on your wiki; not tested by this extension). Set this to `false` for
strict "link first" deployments. Use a real PHP boolean; unrecognised values
are warned about and fall back to the default rather than being truthiness-
coerced (the string `'false'` does not mean true). The same boolean parsing
applies to the other boolean settings below.

## `$wgWeChatLoginUsernameMode`

Type: `string`, default `'manual'`.

- `manual` (default): when an unlinked WeChat identity logs in and
  `$wgWeChatLoginAutoCreate` is true, the user must choose a wiki username
  before the account is created. The field is prefilled with the sanitised
  WeChat nickname when that is already a usable username; the user can edit or
  replace it.
- `hash`: legacy `<prefix><24 hex>`, for example `Wx4f2c9a0b1d3e5f70a1b2c3d4`.
- `nickname`: legacy `<sanitized nickname> <16 hex>`, for example
  `Alice 4f2c9a0b1d3e5f70`.

In `manual` mode the chosen name is validated with MediaWiki's own rules
(`UserNameUtils::getCanonical()` with `RIGOR_USABLE`, then `isCreatable()`):

- length, title characters, IP-like names, reserved names and temp-user
  reservations;
- `$wgInvalidUsernameCharacters` and the 235-byte limit;
- an existing local account;
- an existing CentralAuth global account on any wiki. This check also runs when
  the mapping store is `local` but CentralAuth is loaded.

A name that is invalid or already taken by a local/global account is a
**recoverable error**: the user stays on the form, sees the reason and can try
another name. A collision is never resolved by silently generating a different
name.

Checks performed later by AuthManager itself (AntiSpoof, TitleBlacklist,
CentralAuth's attachment checks) cannot return to the username form; they fail
the login, and the user must start the WeChat login again. Likewise, if the name
is taken between the form submission and account creation, the login is aborted
with `wechatlogin-error-username-race` rather than attaching the WeChat identity
to the other account.

`manual` mode deliberately gives up the anti-pre-registration property of the
HMAC suffix: names are chosen by users and can be squatted like any normal wiki
username. If that matters to you, keep `hash` or `nickname`; those modes still
use the HMAC suffix and still treat a generated-name collision as fatal (this
avoids bypassing a CentralAuth lock by creating a suffixed account).

The username is chosen when the account is created. Later WeChat nickname
changes are stored in the mapping table for display but do not rename the wiki
account. Renaming requires `Special:RenameUser` (or the equivalent maintenance
script).

An unrecognised mode value is normalised to `manual` with a log warning. In
`nickname` mode, if no usable nickname is available (for example
`snsapi_base`, which makes no userinfo call), the generated name degrades to
the hash-style form. The legacy modes require a non-empty `$wgSecretKey`:
if it is empty they fail closed (no predictable username is generated, no
account is created) and log a warning; `manual` mode does not derive names
from the secret.

In `manual` and legacy modes alike, the account is created **without a usable
password**. The user can set one later at `Special:ChangePassword` (MediaWiki
1.43 does not ask for the old password when changing it from a logged-in
session), and can set an email at `Special:ChangeEmail` (also no password
required). On wikis with `$wgEmailConfirmToEdit = true`, the user must set and
confirm an email before editing.

## `$wgWeChatLoginUsernamePrefix`

Type: `string`, default `'Wx'`.

Prefix for hash-mode usernames. Ignored by `manual` and `nickname` modes. If
the prefix makes the name unusable, the extension falls back to `Wx` and logs
a warning.

## `$wgWeChatLoginUnionIdPolicy`

Type: `string`, default `'prefer'`.

- `prefer`: use `unionid` when WeChat returns it.
- `require`: fail if WeChat does not return a unionid. Use this when you rely on
  one identity across multiple apps.
- `ignore`: never store or match on unionid; use `(appid, openid)` only.

The value is trimmed and lower-cased before matching, so `'REQUIRE'` works;
a genuinely unrecognised value falls back to `prefer` **with a log warning**
(check the log — a typo here silently weakening `require` to `prefer` is
exactly what the warning exists to catch).

Unionid is returned by the token endpoint and/or the userinfo endpoint when the
apps are bound to the same WeChat Open Platform account. With more than one
app configured, `prefer` triggers a configuration warning: a login without a
unionid falls back to the per-app `openid` identity and can create a second
account for the same person. Multi-app deployments should use `require`.
Even under `prefer`, if the userinfo request fails and no unionid is
available, an unlinked identity is not auto-created (fail-closed); an
already-linked `(appid, openid)` identity can still log in. When a unionid
appears later for an `openid`-linked identity it is backfilled; if it
conflicts with a different existing identity, login fails explicitly and an
administrator must merge the identities (see [deployment.md](deployment.md)).

## `$wgWeChatLoginAllowLink` / `$wgWeChatLoginAllowUnlink`

Type: `bool`, defaults `true`.

Controls whether logged-in users see the link/unlink controls on
`Special:WeChatLogin/manage`. Disabling link does not remove existing links;
disabling unlink only hides the control (the POST endpoint also refuses).
Both starting a link and unlinking are POSTs with a CSRF token from the
manage page; there is no GET link-start URL to bookmark.

## `$wgWeChatLoginUseNicknameAsRealName`

Type: `bool`, default `false`.

When a new account is created, copy the WeChat nickname into the wiki real-name
field. This happens **only at account creation**: later logins never overwrite
a real name the user has set, and never refill one the user has cleared.
Nicknames are user-controlled; leave this off if the real-name field is used
for identity verification.

## `$wgWeChatLoginRedirectUri`

Type: `string`, default `''`.

Global callback override. When empty, the extension uses:

```
Special:WeChatLogin/callback
```

on the current wiki (canonical URL). The value must match the redirect URI
registered in the WeChat console exactly, including scheme, host, path and
trailing slash. Per-app `redirect_uri` overrides this global value.

Use an `https://` URL in production: the callback carries the authorization
`code`, and an `http://` redirect URI sends it in clear text. A non-HTTPS
override (other than a local development host) is warned about in the log;
WeChat's own callback-domain rules normally require HTTPS as well.

In a multi-wiki CentralAuth farm, the callback must be on the same
wiki/session domain as the login start. SUL3 handles this by doing the login on
the shared domain; see [centralauth.md](centralauth.md).

## `$wgWeChatLoginStateTtl`

Type: `int`, default `600`, clamped to 60-3600.

How long a started OAuth flow remains valid. A user who scans the QR code after
this expires must start again. Out-of-range values are clamped, with a log
warning.

## `$wgWeChatLoginHttpTimeout`

Type: `int`, default `10`, clamped to 1-60.

Timeout for the token and userinfo requests. The connect timeout is capped at
5 seconds. Out-of-range values are clamped, with a log warning.

## `$wgWeChatLoginLanguage`

Type: `string`, default `'zh_CN'`.

Language passed to the userinfo endpoint. Per-app `lang` overrides it. This
does not localise the QR authorize page. An unrecognised language value is
warned about in the log and falls back to the default.

## Complete example

```php
wfLoadExtension( 'WeChatLogin' );

$wgWeChatLoginApps = [
	'website' => [
		'appid' => getenv( 'WECHAT_APPID' ),
		'secret' => getenv( 'WECHAT_SECRET' ),
		'type' => 'qrconnect',
	],
];

$wgWeChatLoginStore = 'auto';
$wgWeChatLoginAutoCreate = true;
$wgWeChatLoginUsernameMode = 'manual';
$wgWeChatLoginUsernamePrefix = 'Wx';
$wgWeChatLoginUnionIdPolicy = 'prefer';
$wgWeChatLoginAllowLink = true;
$wgWeChatLoginAllowUnlink = true;
$wgWeChatLoginUseNicknameAsRealName = false;
$wgWeChatLoginStateTtl = 600;
$wgWeChatLoginHttpTimeout = 10;
$wgWeChatLoginLanguage = 'zh_CN';

// Required for automatic account creation.
$wgGroupPermissions['*']['autocreateaccount'] = true;
```

Do not put real secrets in a public repository. Using environment variables (as
above) keeps them out of the file, provided the web server passes them to PHP.
