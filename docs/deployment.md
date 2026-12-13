# Deployment

## Checklist

1. Copy or symlink `WeChatLogin` into `extensions/`.
2. Create the WeChat app(s) and note AppID/AppSecret.
3. Register the callback URL/domain in the WeChat console.
4. Add `wfLoadExtension( 'WeChatLogin' );` and configuration to
   `LocalSettings.php`.
5. Grant `autocreateaccount` to `*` if automatic account creation is wanted.
6. Run `php maintenance/run.php update` on every wiki.
7. Visit `Special:UserLogin`, click the WeChat button, complete the flow.
8. Check `Special:WeChatLogin/manage` for linking/unlinking.
9. Check the `WeChatLogin` log channel for warnings.

## Callback URL

Default:

```
https://<wiki-host><$wgScriptPath>/Special:WeChatLogin/callback
```

For a typical install with `$wgScriptPath = '/wiki'`:

```
https://wiki.example.org/wiki/Special:WeChatLogin/callback
```

The URL must match the WeChat console exactly. If the wiki is behind a reverse
proxy, MediaWiki may not know the public URL; set
`$wgWeChatLoginRedirectUri` (or the per-app `redirect_uri`) to the public URL.

## Secrets

`$wgWeChatLoginApps` contains the app secret. Keep it out of version control.

Options:

- Include a file outside the web root:

```php
require_once '/etc/mediawiki/secrets/wechat.php';
```

- Read environment variables (the web server must pass them to PHP-FPM):

```php
$wgWeChatLoginApps = [
	'website' => [
		'appid' => getenv( 'WECHAT_APPID' ),
		'secret' => getenv( 'WECHAT_SECRET' ),
		'type' => 'qrconnect',
	],
];
```

- Restrict `LocalSettings.php` permissions to the web user.

Do not put secrets in `extension.json`, a wiki page, or a public repository.

## HTTPS and cookies

Production must use HTTPS. WeChat's callback is a top-level cross-site GET, so
the MediaWiki session cookie must be sent on that request.

If logins fail with "login workflow is not in progress" or a missing session:

- Ensure `$wgCookieSecure` matches the scheme.
- Ensure the session cookie is `SameSite=Lax` (the browser default) rather than
  `Strict`.
- In a CentralAuth farm, make sure the CentralAuth cookie domain covers the
  login and callback hosts.

## Upgrade

1. Back up the wiki database and, in central mode, the CentralAuth database.
2. Replace the extension files.
3. Run `php maintenance/run.php update`.
4. Clear caches if you changed configuration:

```bash
php maintenance/run.php purge
```

The extension uses `addExtensionTable` / `addExtensionUpdateOnVirtualDomain`,
so re-running the update is safe.

## Monitoring

Log channel: `WeChatLogin`.

Useful lines:

- `WeChat login accepted` with `user`, `appid`, `fingerprint`, `new`.
- `WeChat login rejected ...` with a reason key.
- `WeChat API returned an error` with `errcode`/`errmsg`.
- `WeChatLogin store error ...` with an exception.
- `CentralAuth attach failed`.

Do not enable verbose HTTP debug logging in production unless necessary; the
client deliberately avoids logging the token URL, but other components may log
request metadata.

## Operational tasks

### Remove a link for a user

Ask the user to use `Special:WeChatLogin/manage`, or as an admin delete the row
from `wechatlogin_identity` (and its `wechatlogin_app` rows) in the correct
database. Deleting the identity row removes the link; it does not delete the
wiki account or the WeChat account.

### Remove stale rows

A row whose local/global account no longer exists makes login fail with
"account not found". Inspect:

```sql
SELECT wli_id, wli_user_id, wli_global_id, wli_username, wli_unionid
FROM wechatlogin_identity
WHERE wli_user_id = 0 AND wli_global_id = 0;
```

Rows with both ids `0` are reservations. They are normally cleaned up by the
login failure path; a very old row can be deleted safely after confirming no
login is in progress.

### Change store mode

Changing `local` <-> `central` does not migrate rows. Export/import the two
tables and rewrite the owner ids if you need to preserve links. Plan this during
a maintenance window.

## Security review points

- The app secret is server-side only.
- State is random, one-time and session-bound.
- Mapping uniqueness is enforced by indexes.
- A generated-name collision is fatal; no automatic second account. In
  `manual` mode the user retries with another name.
- A chosen name taken between validation and account creation aborts the login
  via the `AuthManagerVerifyAuthentication` hook instead of logging into the
  other account.
- CentralAuth attach is refused for an existing global account that is not
  attached locally.
- The extension creates global accounts without a usable password.
- No code/token/secret logging.

See `AGENTS.md` for the invariants maintainers must preserve.
