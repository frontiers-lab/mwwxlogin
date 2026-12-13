# AGENTS.md — WeChatLogin

This file is the contract for anyone (human or agent) editing this repository.
Read it before changing code. `README.md` is for site administrators; this file
is for maintainers.

## What this extension is

A MediaWiki 1.43+ authentication extension that logs users in through WeChat
OAuth2. It must work in two deployment shapes:

1. **Single wiki** — mappings are stored in the local wiki database.
2. **CentralAuth wiki farm** — mappings are stored in the CentralAuth database,
   keyed by the global user id, so a link is shared by every wiki.

It is a *primary* `AuthManager` provider. It adds a button/redirect flow and
coexists with local password login and CentralAuth. It does not replace
`LocalPasswordPrimaryAuthenticationProvider` or
`CentralAuthPrimaryAuthenticationProvider`.

## Non-negotiable invariants

These are security and correctness invariants. Do not "simplify" them away.

1. **The app secret never leaves the server.** Only `appid`, `redirect_uri`,
   `scope`, `state` and the public authorize URL go to the browser.
2. **State is one-time, random and session-bound.** `WeChatLoginStateManager`
   is the only place that creates/consumes it. Never put the state in a hidden
   form field or a cookie you control.
3. **A WeChat identity maps to at most one wiki account.** `unionid` is unique
   when present; `(appid, openid)` is unique. The store enforces this with
   indexes and conflict checks. A unionid that appears after an identity was
   linked by `openid` is backfilled onto that identity; if the unionid and
   the `(appid, openid)` pair resolve to two different existing identities,
   fail with an explicit conflict error (administrator merge required) —
   never pick one silently and never merge accounts automatically. With
   multiple apps, `prefer` unionid policy logs a configuration warning
   (`require` is the safe setting), and a failed userinfo request with no
   unionid must not auto-create an unlinked identity even under `prefer`
   (fail-closed).
4. **Never attach an existing global account silently.** If a CentralAuth global
   account exists for the name but the local account is not attached, explicit
   linking must fail with `wechatlogin-error-account-conflict`. Attaching is
   only allowed when this extension just created the global account or the
   account is already attached. This is enforced on **every** path — login
   attach, link, link listing and unlink all verify attachment/ownership;
   there is no "ensure attached" fallback that attaches an unverified
   same-name global account. If attaching or recording the mapping fails, the
   login fails visibly; it must never report success with an unattached or
   unmapped account.
5. **A generated username collision is fatal; a user-chosen collision is
   recoverable.** In the legacy `hash`/`nickname` modes, generating a suffixed
   name on collision could let a user bypass a CentralAuth lock, so
   `prepareNewAccount()` returns `wechatlogin-error-username-taken`. In the
   default `manual` mode the user chooses the name; an invalid or taken name is
   reported on the form (`wechatlogin-error-username-invalid` /
   `wechatlogin-error-username-taken-manual`) and the user tries again.
6. **Only generated usernames are HMAC-derived.** In the legacy modes the name
   ends with an HMAC of the identity keyed by `$wgSecretKey`, which makes it
   unpredictable and prevents pre-registration. If `$wgSecretKey` is empty the
   legacy modes fail closed; never fall back to a known constant key. The default `manual` mode uses
   the name the user chose; it deliberately has no anti-squatting property.
   Keep the HMAC code path intact for the legacy modes. Do not replace it with
   a plain hash, timestamp, random value or raw nickname.
7. **Local id and global id are different namespaces.** In CentralAuth mode the
   shared row stores `wli_global_id`; never write a wiki-local user id into the
   shared row (`attachCreatedUser()` passes 0 in central mode). In local mode
   the row stores `wli_user_id`.
8. **The mapping is written only after the account exists.** The account row is
   reserved first (`reserveIdentity`), then attached in `autoCreatedAccount` /
   `postAuthentication`. Never insert a mapping that claims a user id that does
   not exist.
9. **CentralAuth is optional.** All CentralAuth calls go through a class-string
   with `class_exists()` / `method_exists()` guards in
   `WeChatLoginAccountManager`. Never import a CentralAuth class at the top of
   a file that can load without CentralAuth.
10. **No secrets, codes or tokens in logs.** Log `appid`, a short openid
    fingerprint and error codes only. Conversely, misconfiguration must never
    be silent: every skipped/normalised/clamped config value logs a warning
    on the `WeChatLogin` channel (setting/app key and offending value, never
    the secret), and ordinary business failures log at info level. `WeChatLoginClient` uses
    `HttpRequestFactory::create()` (not `get()`) so the URL containing the app
    secret is not logged by the HTTP factory.

## File map

```
extension.json                         registration, services, hooks, config
src/
  WeChatLoginConfig.php                normalises/validates $wgWeChatLogin*
  WeChatLoginClient.php                WeChat OAuth endpoints, JSON/error handling
  WeChatLoginIdentity.php              immutable identity value object
  WeChatLoginRecord.php                mapping row value object
  WeChatLoginStore.php                 SQL, transactions, local/CentralAuth DB
  WeChatLoginAccountManager.php        username generation, CentralAuth glue
  WeChatLoginStateManager.php          session-backed one-time state
  WeChatLoginStatus.php                StatusValue -> Message helper
  ServiceWiring.php                    service definitions
  Auth/
    WeChatLoginPrimaryAuthenticationProvider.php
    WeChatBeginAuthenticationRequest.php
    WeChatContinueAuthenticationRequest.php
    WeChatLoginUsernameRequest.php
  Special/
    SpecialWeChatLogin.php             callback/start/link/unlink/manage
  Hooks/
    WeChatLoginHooks.php               form CSS, schema updates, whitelist, menu
sql/{mysql,postgres,sqlite}/wechatlogin.sql
i18n/{en,qqq,zh-hans,zh-hant}.json
styles/ext.wechatlogin.css
tests/phpunit/                         MediaWikiUnitTestCase tests
tests/manual/smoke.php                 standalone config/client/username checks
tests/lint/check-i18n.php              message-key parity across i18n files
.github/workflows/ci.yml               lint + MediaWiki 1.43 PHPUnit CI
docs/                                  longer architecture/setup notes
maintenance/
  mergeIdentities.php                  admin: merge two identity rows
  cleanupReservations.php              admin: delete stale reservations
```



## Request flows

### Login

```
Special:UserLogin
  -> AuthManager::beginAuthentication()
  -> provider->beginPrimaryAuthentication()
       stateManager->create() ; redirect to WeChat
  -> browser at WeChat
  -> Special:WeChatLogin/callback?code&state
       stateManager->get() (peek)
       stateManager->setCallback()
       AuthManager::continueAuthentication()
  -> provider->continuePrimaryAuthentication()
       stateManager->takeCallback() + consume(state)
       client->exchangeCode()
       store->findIdentity()
       linked -> accounts->findAccount()
       unlinked + manual mode -> return UI(username form)
  -> Special:UserLogin?authAction=login-continue
       user submits a username
  -> provider->continuePrimaryAuthentication()
       accounts->prepareNewAccountWithUsername()
       return PASS(username)
  -> AuthManagerVerifyAuthentication hook (must be a real creation)
  -> AuthManager auto-creates local user
  -> provider->autoCreatedAccount()  (sort 5, before CentralAuth's sort 10)
  -> provider->postAuthentication()
```

`AuthManager` performs the local auto-creation, not this extension. That means
the wiki needs `$wgGroupPermissions['*']['autocreateaccount'] = true;` for
automatic creation. Do not add a direct `User::addToDatabase()` call; it would
bypass permissions, anti-spoof and CentralAuth hooks.

### Link

Starting a link is POST-only with a CSRF token from the manage page (a bare
GET must not start the flow), like unlinking.

```
Special:WeChatLogin/manage (logged in) --POST+token--> Special:WeChatLogin/link
  -> stateManager->create(mode=link, user=<id>)
  -> redirect to WeChat
  -> Special:WeChatLogin/callback
       consume state
       verify current user id == state user id
       client->exchangeCode()
       accounts->linkToUser()
```

### Unlink

`Special:WeChatLogin/unlink` is POST-only and requires an edit token salted with
`wechatlogin-unlink`. The manage page renders one form per identity. In
central mode, listing and unlinking verify the local account is attached to
the global account the identity row points at (invariant 4).

## Database

Two tables:

- `wechatlogin_identity`: one row per WeChat person. `wli_unionid` is nullable
  and unique; `wli_user_id` (local) or `wli_global_id` (CentralAuth) is the
  owner. `wli_username` is the canonical username at link time.
- `wechatlogin_app`: one row per `(appid, openid)`; unique on the pair, indexed
  by identity. Stores the latest nickname only (profiles are not synced; the
  avatar URL is not stored or displayed). Nickname-as-real-name applies only
  at account creation and never overwrites/refills the field on later logins.

The same SQL file creates both tables. In central mode it is applied to the
`virtual-centralauth` domain via
`DatabaseUpdater::addExtensionUpdateOnVirtualDomain()`; in local mode it is
applied to the local database via `addExtensionTable()`.

Schema changes: add a new SQL file for each backend and a new update callback.
Do not edit the existing `CREATE TABLE` in place on a live database; add an
`ALTER TABLE` patch. The update hook must stay idempotent.

## Adding configuration

1. Add the key to `extension.json` under `config` with a `value` and
   `description`.
2. Add a typed accessor on `WeChatLoginConfig`.
3. Document it in `README.md`, `docs/configuration.md` and, if relevant,
   `docs/centralauth.md`.
4. Do not read `$wg...` directly anywhere else. The config object is the single
   source of truth.

## Adding a new app type

1. Normalise the type in `WeChatLoginConfig` (accept the aliases, store
   `WeChatLoginConfig::TYPE_*`).
2. Update `WeChatLoginClient::getAuthorizeUrl()` and, if the token/userinfo
   endpoints differ, `exchangeCode()`.
3. Keep the token exchange server-side.
4. Add tests for URL construction.
5. Update the WeChat setup docs.

## Testing and linting

No local MediaWiki checkout is required to run the syntax checks:

```bash
php tests/manual/smoke.php
php tests/lint/check-i18n.php
find . -name '*.php' -type f -print0 | xargs -0 -n1 php -l
python3 -m json.tool extension.json > /dev/null
for f in i18n/*.json; do python3 -m json.tool "$f" > /dev/null; done
```

`.github/workflows/ci.yml` runs the same checks, then installs MediaWiki 1.43
(with CentralAuth, and a SQLite job; PHP 8.1 floor included) and runs the
extension's PHPUnit tests. Keep it green; do not make it depend on real
WeChat credentials.

PHPUnit tests use MediaWiki's test framework. From a MediaWiki checkout with
this extension installed:

```bash
composer phpunit -- --testsuite extensions --filter WeChatLogin
# or:
php tests/phpunit/phpunit.php extensions/WeChatLogin/tests/phpunit
```

The tests cover config normalisation/validation warnings, authorize URL
construction, client token/userinfo error handling, username generation
(including empty-SecretKey fail-closed), the state manager, and store
behaviour (lookup, reservation, unionid backfill/conflict, unlink) against a
test database. A full CentralAuth farm (SUL2/SUL3) and the live WeChat
endpoints are still not covered; do not claim they pass without running them
on a real farm/app.

## Code style

- MediaWiki coding conventions: tabs, braces on the same line, no closing `?>`,
  one class per file, namespace-per-directory.
- Do not add `declare( strict_types=1 )`; the MediaWiki APIs use permissive
  scalar coercion in places.
- Prefer dependency injection through `ServiceWiring.php`; do not use
  `MediaWikiServices::getInstance()` inside the provider/store except for the
  optional CentralAuth service lookups in `WeChatLoginStore` and
  `WeChatLoginAccountManager` (where a hard constructor dependency would break
  non-CentralAuth installs).
- Keep the provider thin. Business logic belongs in `WeChatLoginAccountManager`
  or `WeChatLoginStore`.
- Never log secrets, authorization codes, access tokens or raw openids.

## Known sharp edges

- **Sort order matters.** The provider has `sort: 5` so it runs before
  CentralAuth's primary provider (`sort: 10`). This makes our button win when a
  browser submits both a button and a stale password field, and lets our
  `autoCreatedAccount` create the global account before CentralAuth's
  `autoCreatedAccount` tries to attach. Do not change the sort without
  re-checking both flows.
- **Canonical usernames.** `UserNameUtils::getCanonical()` is applied to every
  generated name. `postAuthentication` compares the final `User::getName()` with
  the expected canonical name before attaching. Do not remove that check; it
  prevents a concurrent password login from attaching a pending WeChat identity
  to the wrong account.
- **Reservation staleness.** A reservation older than 60 seconds is reused; a
  fresh one returns `wechatlogin-error-in-progress`. This avoids two concurrent
  logins creating two accounts.
- **No global account before local creation.** Creating the CentralAuth account
  early would leave an orphan if `autocreateaccount` is denied. The global
  account is created in `attachCreatedUser()` after the local account exists.
- **SUL3.** On a shared login domain, CentralAuth filters local providers and
  special pages. Add the provider to
  `$wgCentralAuthSul3SharedDomainRestrictions['allowedLocalProviders']['primaryauth']`
  and the special page to `allowedSpecialPages` if needed. See
  `docs/centralauth.md`.
- **Manual username race.** If the chosen name already exists when AuthManager
  reaches `newFromName()`, it skips creation and logs the session into that
  account. The `AuthManagerVerifyAuthentication` hook fails the login when
  `SESSION_IS_NEW` is set but `SESSION_AUTO_CREATED` is not. Do not remove it:
  it is what prevents a WeChat identity from being attached to a concurrently
  registered account with the same name. The hook cannot return to the username
  form; the user restarts the WeChat login.
- **CentralAuth ownership.** `attachCreatedUser()` may attach an existing global
  account only when this login created it (`createGlobalAccount()` succeeded)
  or the identity row's `wli_global_id` already points at it. Do not restore
  the old "attach any existing but unattached global account" behavior (the
  former `ensureLocalAttached` fallback) on any path; with user-chosen names
  that would adopt a same-name account created on another wiki. Attach
  failure must fail the login visibly, and `listLinks`/`unlink` verify
  attachment in central mode.
- **Callback domain.** `redirect_uri` must be on the same wiki/session domain
  as the login start. A cross-domain callback will lose the AuthManager session
  state unless CentralAuth's shared session/SUL3 setup provides it.

## Before committing

- Run the syntax/JSON checks above.
- Update the relevant docs.
- If you added a message key, add it to every `i18n/*.json` file (including
  `qqq.json`).
- If you added a config key, add it to `extension.json`, the config class, the
  README table and `docs/configuration.md`.
- Do not commit real WeChat app secrets. Use placeholders in examples.
