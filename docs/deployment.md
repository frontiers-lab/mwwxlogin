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
   With the default `manual` username mode, verify the choose-a-username step:
   an invalid name and a taken name stay on the form with an error, a free
   name creates the account.
8. Check `Special:WeChatLogin/manage` for linking/unlinking (both start as
   POSTs from that page; there is no GET link-start URL).
9. Verify the unhappy paths, not just the happy path:
   - cancel/decline the authorization on the WeChat side and confirm you land
     on an error page with a working return link (the exact callback shape
     for a cancelled authorization depends on the app type — confirm it with
     your app);
   - unlink, then log in with WeChat again and confirm the behaviour matches
     your `AutoCreate` setting (new account vs. refused);
   - open the wiki **inside the WeChat browser** and confirm the
     official-account button is the one presented as usable there, and check
     the desktop browser presents the QR (website app) button;
   - if you closed public registration, confirm whether CAPTCHA/throttling
     actually intercept a WeChat auto-creation on your wiki (see the README
     warning) or set `$wgWeChatLoginAutoCreate = false;`.
10. Check the `WeChatLogin` log channel for warnings (see Monitoring) —
    configuration problems are logged there, so a clean log after a test
    login is part of the checklist.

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

Log channel: `WeChatLogin`. Capture it to a file with MediaWiki's debug log
groups, for example:

```php
$wgDebugLogGroups['WeChatLogin'] = '/var/log/mediawiki/wechatlogin.log';
```

(Adjust the path; the web server user must be able to write it. If you use a
PSR-3/Monolog setup instead, route the `WeChatLogin` channel there. The log
contains openid fingerprints and usernames, not secrets/codes/tokens, but
treat it as personal data and rotate it like other MediaWiki logs.)

Levels: **configuration problems are warnings** (skipped/normalised apps and
settings, duplicate `appid`, unknown `label` key, multi-app `prefer` unionid
policy, empty `$wgSecretKey` in a legacy username mode, non-HTTPS redirect
URI, clamped numbers); **ordinary business failures are info** (rejected
logins, unionid conflicts, attach failures) so they are visible without
enabling debug logging.

Useful lines (search by these phrases/keys; exact wording may vary by
version):

- configuration warnings naming the setting/app key and offending value;
- `WeChat login accepted` with `user`, `appid`, `fingerprint`, `new`;
- `WeChat login rejected ...` with a reason/message key;
- `WeChat API returned an error` with `errcode`/`errmsg`;
- unionid backfill and unionid-conflict lines;
- `WeChatLogin store error ...` with an exception;
- CentralAuth attach failures.

Do not enable verbose HTTP debug logging in production unless necessary; the
client deliberately avoids logging the token URL, but other components may log
request metadata.

## Replica fallback and revocation delay

Reads prefer the primary database. Only when the primary is read-only or
unavailable does lookup/listing fall back to a replica. In that window,
replication lag means a just-unlinked identity or a just-locked account may
still appear valid to a replica read — revocation is therefore not
instantaneous while the primary is unavailable. This is an availability
trade-off, not a guarantee; if you need hard revocation during a primary
outage, disable the extension (below) until the primary is back.

## Disabling / uninstalling

- **Disable:** remove (or comment out) `wfLoadExtension( 'WeChatLogin' );`
  (and its configuration) on every wiki, then purge caches. The login buttons
  and `Special:WeChatLogin` disappear. **Warn users first:** accounts created
  through WeChat have no usable password unless the user set one, so disabling
  the extension can lock those users out. Give them time to set a password
  (`Special:ChangePassword`) and email (`Special:ChangeEmail`) beforehand.
- **Data left behind:** disabling does not touch the tables. The
  `wechatlogin_identity` / `wechatlogin_app` rows (openid/unionid/nickname —
  personal data) remain in the local wiki database or, in central mode, in
  the CentralAuth database. Wiki/global accounts themselves are unaffected.
- **Re-enable:** load the extension again with the same store mode; existing
  links work again as long as the tables were left in place.
- **Full removal:** after a backup and after confirming no user still depends
  on WeChat login, drop the two tables in the correct database (central mode:
  the `virtual-centralauth` database, not a wiki database), remove the
  configuration and any `$wgDebugLogGroups['WeChatLogin']` entry, and rotate
  the WeChat app secret in the WeChat console if it may have been exposed.
  Dropping the tables is irreversible for the bindings: users would have to
  link again from scratch.

## Operational tasks

> Two maintenance scripts cover the common cases; prefer them over
> hand-written SQL:
>
> - Merge two identity rows (unionid conflict):
>   `php maintenance/run.php WeChatLogin:mergeIdentities --from=<id> --to=<id> [--dry-run]`
> - Delete stale unlinked reservations:
>   `php maintenance/run.php WeChatLogin:cleanupReservations [--max-age-days=7] [--dry-run]`
>
> The manual procedures below remain the fallback for everything else.
>
> Manual SQL ground rules: work in the **correct database** (local wiki DB
> vs. the `virtual-centralauth` DB), mind your table prefix, take a backup
> first, wrap multi-row changes in a transaction, and re-check with a
> `SELECT` before committing. There are no foreign keys, so delete
> `wechatlogin_app` rows before their `wechatlogin_identity` row.

### Remove a link for a user (administrator unlink)

Ask the user to use `Special:WeChatLogin/manage` where possible. As an admin,
identify the identity first — do not delete by username alone, as
`wli_username` is only the last-known name:

```sql
SELECT wli_id, wli_user_id, wli_global_id, wli_username, wli_unionid
FROM wechatlogin_identity
WHERE wli_username = '<canonical username>';
SELECT wla_id, wla_appid, wla_openid, wla_nickname
FROM wechatlogin_app WHERE wla_identity_id = <wli_id>;
```

Confirm the owner id (`wli_user_id` locally, `wli_global_id` centrally) is the
intended account, then, in one transaction:

```sql
DELETE FROM wechatlogin_app WHERE wla_identity_id = <wli_id>;
DELETE FROM wechatlogin_identity WHERE wli_id = <wli_id>;
```

Deleting the identity row removes the link; it does not delete the wiki
account or the WeChat account. Afterwards that WeChat identity is unlinked:
with `AutoCreate` on, its next login creates a **new** account (in `manual`
mode the old username is taken by the original account), so tell the user
beforehand.

### Remove stale rows

A row whose local/global account no longer exists makes login fail with
"account not found" (the stored username is never used as a fallback). First
find reservations and orphans:

```sql
-- Reservations / ownerless rows:
SELECT wli_id, wli_user_id, wli_global_id, wli_username, wli_unionid, wli_created
FROM wechatlogin_identity
WHERE wli_user_id = 0 AND wli_global_id = 0;
```

Rows with both ids `0` are reservations. They are normally cleaned up by the
login failure path, and a reservation older than the staleness window is
reused by a later login, so only delete one manually if it is clearly old
(check `wli_created`), no login is in progress, and it is blocking someone.
Delete its app rows first, as above.

For rows whose owner account was deleted, verify the owner id really no
longer exists (local `user` table / CentralAuth `globaluser`), confirm with
the account owner/admin that the link should go, then delete app rows +
identity row in one transaction as above. Do not "repair" such a row by
pointing it at a new account that happens to have the same name — that is
exactly the takeover the extension refuses to do automatically.

### Merge two identities after a unionid conflict

When login reports a unionid conflict, the unionid belongs to identity A
while the `(appid, openid)` pair belongs to identity B — usually the same
person created two accounts before the apps were bound to one Open Platform
account. The extension will not merge them; decide manually:

1. Identify both rows (by `wli_unionid` and by the app row) and both wiki
   accounts. Verify out-of-band that they are the same person, and pick the
   **surviving account** (normally the one with the password, edit history
   and, in central mode, the attached global account). Account merging itself
   (edits, etc.) is out of scope here — this procedure only merges the
   WeChat bindings; use your normal account-merge process for the rest.
2. Back up both tables. In one transaction:
   - repoint B's app rows to A:
     `UPDATE wechatlogin_app SET wla_identity_id = <A> WHERE wla_identity_id = <B>;`
     — but first check for a `(appid, openid)` that would then duplicate an
     existing row under A, and for two different openids of the **same** app
     ending up under one identity (that means two different WeChat accounts;
     only keep both if you have verified they belong to the same person,
     otherwise delete the erroneous app row instead of repointing it);
   - ensure the unionid sits on the surviving identity (set
     `wli_unionid` on A if it is the one missing it, clearing it from B
     first to satisfy the unique index);
   - delete identity B.
3. Have the user log in from **each** app and confirm both land on the
   surviving account; check the `WeChatLogin` log for further conflicts.
4. Set `$wgWeChatLoginUnionIdPolicy = 'require';` so new split identities
   stop being created.

### Change store mode (local <-> central migration)

Changing `local` <-> `central` does not migrate rows. To preserve links, plan
a maintenance window:

1. Announce downtime for WeChat login; back up both the wiki database and the
   CentralAuth database.
2. Export `wechatlogin_identity` and `wechatlogin_app` from the old store.
3. Switch `$wgWeChatLoginStore`, run `php maintenance/run.php update` so the
   tables are created in the new store, and import the rows there.
4. Rewrite the owner ids: local -> central means filling `wli_global_id` from
   each local account's CentralAuth global id and zeroing `wli_user_id`;
   central -> local is the reverse, per wiki. Accounts with no counterpart
   (unmerged local accounts, or global accounts not attached on this wiki)
   cannot be migrated as-is — list them beforehand and decide case by case
   (merge first, or drop the link and let the user re-link). Never guess an
   owner by username.
5. Verify row counts, the unique indexes (`wli_unionid`,
   `(wla_appid, wla_openid)`), and that no row has both owner ids `0` except
   genuine in-flight reservations; then test login, link, unlink and manage
   on each wiki before reopening.
6. Keep the old tables untouched until the new store is proven, then remove
   them as personal data you no longer need.

## Security review points

- Automatic account creation is on by default; with `autocreateaccount`
  granted, closed public registration does not by itself stop WeChat
  sign-ups, and registration CAPTCHA/throttling coverage must be verified.
- Multi-app deployments use `$wgWeChatLoginUnionIdPolicy = 'require';`
  (`prefer` only warns in the log).
- The app secret is server-side only.
- State is random, one-time and session-bound.
- Mapping uniqueness is enforced by indexes.
- A generated-name collision is fatal; no automatic second account. In
  `manual` mode the user retries with another name.
- A chosen name taken between validation and account creation aborts the login
  via the `AuthManagerVerifyAuthentication` hook instead of logging into the
  other account.
- CentralAuth attach is refused for an existing global account that is not
  attached locally, on every path (login attach, link, list, unlink); an
  attach failure fails the login visibly instead of succeeding silently.
- Link start and unlink are POST + CSRF token from the manage page.
- The extension creates global accounts without a usable password.
- No code/token/secret logging.

See `AGENTS.md` for the invariants maintainers must preserve.
