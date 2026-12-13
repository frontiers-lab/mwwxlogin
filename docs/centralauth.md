# CentralAuth

The extension supports both a single wiki and a CentralAuth wiki farm. This
document covers the farm setup. For the single-wiki case see the README.

## How the mode is selected

`$wgWeChatLoginStore`:

- `auto` (default): `central` when CentralAuth is loaded, `local` otherwise.
- `central`: always use the CentralAuth database.
- `local`: always use the wiki database.

In central mode:

- The mapping tables live in the `virtual-centralauth` database domain.
- `wechatlogin_identity.wli_global_id` stores `globaluser.gu_id`.
- `wechatlogin_identity.wli_user_id` stays `0`; a local user id is wiki-specific
  and must not leak into the shared row.
- A link created on wiki A is found on wiki B because both read the same
  CentralAuth database.

## Installation order

1. Install and configure CentralAuth normally.
2. Load CentralAuth before WeChatLogin (extension load order is not strictly
   required, but this keeps service wiring predictable):

```php
wfLoadExtension( 'CentralAuth' );
wfLoadExtension( 'WeChatLogin' );
```

3. Configure the WeChat apps on every wiki (or in a shared `LocalSettings.php`
   include):

```php
$wgWeChatLoginApps = [
	'website' => [
		'appid' => 'wx...',
		'secret' => '...',
		'type' => 'qrconnect',
	],
];

$wgGroupPermissions['*']['autocreateaccount'] = true;
```

4. Run the schema update with CentralAuth loaded:

```bash
php maintenance/run.php update
```

Run it on every wiki (idempotent). The first run creates the tables in the
central database; subsequent runs see them and skip.

## CentralAuth database

The extension uses the `virtual-centralauth` database domain, which CentralAuth
registers in its `extension.json` (`DatabaseVirtualDomains`). The actual
database is whatever `$wgVirtualDomainsMapping['virtual-centralauth']` (or the
legacy `$wgCentralAuthDatabase`) points to.

- Do not create the tables manually in a wiki database if you use central mode.
  `update.php` creates them in the central database.
- Back up the central database like any other CentralAuth table. The rows are
  personal data (openid/unionid), so treat backups accordingly.
- The tables have no foreign key to `globaluser`, so they survive a global
  account deletion. The next login fails with "account not found"; an admin can
  remove the stale row, or the user can unlink it if they can still log in.

## Account creation

For a WeChat identity that is not linked yet:

1. The extension reserves the identity row (no account owner yet).
2. MediaWiki auto-creates the local account (needs `autocreateaccount`).
3. The extension creates the CentralAuth global account with **no usable
   password** (`CentralAuthUser::register( null, $email )`, where `$email` is
   the account's email address if one is known — not a hard-coded empty
   string).
4. The extension attaches the local account to the global account.
5. CentralAuth's own `autoCreatedAccount` runs and normalises the attachment.

The global account is created after the local account exists. This is
deliberate: if local auto-creation is denied, no orphan global account is left
behind.

The trade-off is that a persistent CentralAuth failure between local creation
and global creation can leave a local account with no global account and no
mapping. An administrator should fix CentralAuth and then attach/remove the
local account manually. The extension will not silently adopt an existing
local name on a later login (that would be an account-takeover risk).

If attaching the local account to the global account (or recording the
mapping) fails, the login is **reported as failed** to the user; it is never
silently treated as a successful login with an unattached or unmapped
account. There is no fallback path that attaches an existing same-name global
account without the ownership check below — every path that attaches, lists
or unlinks links in central mode verifies that the local account is attached
to the global account the identity row points at, and refuses otherwise.

### Why a generated-name collision is fatal

In the legacy `hash`/`nickname` modes the generated username is an HMAC of the
WeChat identity. If a global account with that exact name already exists, the
extension does **not** append a random suffix and create a second account. That
would let a user bypass a CentralAuth lock (the locked account keeps the
original name; the new name gets a fresh, unlocked account). Instead, login
fails with `wechatlogin-error-username-taken` and an administrator must
investigate.

In the default `manual` mode the user chooses the name. A name that already
exists as a global account on **any** wiki is rejected on the form with
`wechatlogin-error-username-taken-manual`; the user picks another name. This is
safe because the name is not derived from the identity, so choosing a different
name is not a way around a lock. The global check also runs when the mapping
store is `local` but CentralAuth is loaded, because CentralAuth can otherwise
attach the new local account to a same-name global account.

`attachCreatedUser()` also verifies ownership before attaching: it accepts a
global account only when this login created it, or when the identity row
already stores that global id (a linked identity logging in on another wiki).
A same-name global account created concurrently on another wiki is refused with
`wechatlogin-error-account-conflict` rather than adopted.

Concurrent first-time creation of the same name on two wikis is a known small
race: the local account may be created before the global account registration
or ownership check fails. The identity then remains unlinked, and the next
login asks for a name again (the name the user just created locally will be
reported as taken). The extension does not create the global account early to
reserve the name, because that would leave an orphan global account if local
auto-creation is denied.

### Locked and suppressed accounts

`WeChatLoginAccountManager::findAccount()` checks:

- `CentralAuthUser::exists()`
- `CentralAuthUser::isLocked()`
- `CentralAuthUser::canAuthenticate()`

A locked or suppressed account cannot log in through WeChat. CentralAuth's
secondary provider also runs its own rename/lock checks during the AuthManager
flow.

## Existing local accounts

When a WeChat identity is linked to an existing local account:

- If the global account does not exist, the link is refused with
  `wechatlogin-error-account-merge-required`. The extension deliberately does
  not create a global account in this case: the local account may have a
  password, and creating a global account with no usable password would
  silently remove that login method. Run `Special:MergeAccount` first; it
  performs the normal password verification and attachment.
- If the global account exists and is already attached, the link is allowed.
- If the global account exists but the local account is **not** attached, the
  link is refused with `wechatlogin-error-account-conflict`. Attaching would
  potentially hand one person's global account to another. Run
  `Special:MergeAccount` first.

WeChat-created accounts are different: they are new, have no local password,
and the extension creates their global account with no usable password on
purpose.

## SUL2 (per-wiki login)

In SUL2, each wiki runs its own `Special:UserLogin`. The WeChat OAuth start and
callback happen on the wiki where the user clicked the button.

Requirements:

- Load the extension on every wiki.
- The WeChat app's authorized callback domain must cover every wiki domain. A
  website app (网站应用) normally allows one authorized callback domain; if your
  wikis use different domains, either:
  - use a single login wiki and link users there, or
  - use SUL3 with a shared login domain.
- The central mapping table makes the link visible on all wikis after login.
- CentralAuth's edge login (`CentralAuthDoEdgeLogin`) is requested by its
  `postAuthentication`, so the other wikis pick up the session on the next
  pageview.

Subdomains under one registered domain usually work, but check the WeChat
console's exact rules for your app type.

## SUL3 (shared login domain)

SUL3 moves the login form to a shared domain. Two consequences:

1. The extension and the WeChat app configuration must be present on the shared
   login domain (not just the content wikis).
2. CentralAuth's shared-domain restrictions may filter local providers and
   special pages. Add WeChatLogin explicitly if needed.

The relevant `$wgCentralAuthSul3SharedDomainRestrictions` keys, as used by
CentralAuth, are:

| Key | Value | Purpose |
| --- | --- | --- |
| `allowedLocalProviders['primaryauth']` | list of provider ids | Local primary providers allowed to run on the shared login domain. Add `WeChatLoginPrimaryAuthenticationProvider`. |
| `allowedSpecialPages` | list of special page names | Special pages allowed on the shared domain. Add `WeChatLogin`. |
| `centralSpecialPagesUnauthenticated` | list of special page names | Central special pages reachable before login. The OAuth callback must be reachable unauthenticated, so add `WeChatLogin` here as well. |

> **Not tested:** this SUL3 setup is a documented configuration recipe, not
> something exercised by this extension's test suite, and the exact key
> names/semantics depend on your CentralAuth version. Verify them against
> the CentralAuth version you deploy (its `extension.json`/config schema and
> `Special:Version`) and test the full login, link and callback flow on a
> staging farm before relying on it.

Example:

```php
$wgCentralAuthEnableSul3 = true;
$wgCentralAuthSharedDomainCallback = 'https://login.example.org/wiki/Special:CentralLogin';

// Be explicit: in SUL3 the OAuth callback must use the shared login domain,
// and $wgServer may still describe the content wiki.
$wgWeChatLoginRedirectUri = 'https://login.example.org/wiki/Special:WeChatLogin/callback';

$wgCentralAuthSul3SharedDomainRestrictions['allowedLocalProviders']['primaryauth'][] =
	'WeChatLoginPrimaryAuthenticationProvider';

$wgCentralAuthSul3SharedDomainRestrictions['allowedSpecialPages'][] = 'WeChatLogin';
// The callback must be reachable before the user is logged in:
$wgCentralAuthSul3SharedDomainRestrictions['centralSpecialPagesUnauthenticated'][] = 'WeChatLogin';
```

The provider id is the key used in `AuthManagerAutoConfig`, which is
`WeChatLoginPrimaryAuthenticationProvider`.

The callback URL is built on the shared domain
(`Special:WeChatLogin/callback`), so the WeChat app's authorized callback domain
must include the shared login domain.

If authentication starts on a content wiki but SUL3 redirects the user to the
shared domain, the OAuth state and callback must also be on the shared domain.
Do not override `$wgWeChatLoginRedirectUri` to a content wiki in that setup.

## CentralAuth renames

The mapping stores `wli_global_id`, not only the username. On login,
`findAccount()` resolves the current name from the global id and updates
`wli_username`. A global rename therefore does not break the link. The manage
page looks up by global id as well.

If a global account is deleted and a new account later takes the same name, the
old mapping still points at the old global id. `resolveGlobalName()` deliberately
does **not** fall back to the stored `wli_username` when the id cannot be
resolved: it returns no account, and the login fails instead of targeting
whoever now owns that name. `wli_username` is a display/last-known-name field
only and is never used to resolve an account. Still, delete stale rows when
deleting a global account (or have the user unlink before deletion) so the
dead mapping does not linger; see the stale-row procedure in
[deployment.md](deployment.md).

## CentralAuth removal

If CentralAuth is removed:

- `auto` switches back to the local store.
- The central tables remain but are no longer read.
- Local tables may not exist (they were never created in central mode). Run
  `update.php` after switching to local mode.
- Existing users have no local mapping; they can log in with their wiki password
  and link WeChat again. Plan a migration if this matters.

## Unionid appearing later, and identity conflicts

If the apps are bound to one Open Platform account only after users have
already linked by `openid`, the unionid is backfilled onto the existing
identity row the next time it is returned, so later logins from either app
resolve to the same account. If, however, the unionid already belongs to one
identity row while the `(appid, openid)` pair belongs to a different one (the
classic result of the same person having created two accounts before the apps
were bound), login fails with an explicit unionid-conflict error. The
extension never merges two existing accounts by itself: an administrator must
decide which account survives and merge the identity rows manually (or with
the maintenance tooling, if provided) — see
[deployment.md](deployment.md). To avoid creating such split identities in
the first place, multi-app deployments should set
`$wgWeChatLoginUnionIdPolicy = 'require';` from the start.

## Checklist

- [ ] CentralAuth installed and working.
- [ ] WeChatLogin loaded on every wiki, including the central/shared login wiki.
- [ ] `$wgWeChatLoginStore` is `auto` or `central`.
- [ ] `$wgGroupPermissions['*']['autocreateaccount'] = true;` (or auto-create
      disabled and users link manually).
- [ ] `update.php` run with CentralAuth loaded.
- [ ] WeChat callback domain covers the login domain(s).
- [ ] SUL3: provider/special page allowed in
      `$wgCentralAuthSul3SharedDomainRestrictions` (keys verified against
      your CentralAuth version; SUL3 is not covered by this extension's
      tests — test login/link/callback on staging).
- [ ] Multiple apps: `$wgWeChatLoginUnionIdPolicy = 'require';`.
- [ ] Central database backed up.
