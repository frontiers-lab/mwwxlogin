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
   indexes and conflict checks.
4. **Never attach an existing global account silently.** If a CentralAuth global
   account exists for the name but the local account is not attached, explicit
   linking must fail with `wechatlogin-error-account-conflict`. Attaching is
   only allowed when this extension just created the global account or the
   account is already attached.
5. **A username collision is fatal, not a reason to invent a second name.**
   Generating a suffixed name on collision could let a user bypass a
   CentralAuth lock. `prepareNewAccount()` returns
   `wechatlogin-error-username-taken` and the user must contact an admin.
6. **Usernames are HMAC-derived from the identity and `$wgSecretKey`.** The
   suffix makes names unpredictable. Do not replace it with a plain hash,
   timestamp, random value or raw nickname.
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
    fingerprint and error codes only. `WeChatLoginClient` uses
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
  Special/
    SpecialWeChatLogin.php             callback/start/link/unlink/manage
  Hooks/
    WeChatLoginHooks.php               form CSS, schema updates, whitelist, menu
sql/{mysql,postgres,sqlite}/wechatlogin.sql
i18n/{en,qqq,zh-hans,zh-hant}.json
styles/ext.wechatlogin.css
tests/phpunit/                         MediaWikiUnitTestCase tests
tests/manual/smoke.php                 standalone config/client/username checks
docs/                                  longer architecture/setup notes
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
       either accounts->findAccount() or accounts->prepareNewAccount()
       return PASS(username)
  -> AuthManager auto-creates local user
  -> provider->autoCreatedAccount()  (sort 5, before CentralAuth's sort 10)
  -> provider->postAuthentication()
```

`AuthManager` performs the local auto-creation, not this extension. That means
the wiki needs `$wgGroupPermissions['*']['autocreateaccount'] = true;` for
automatic creation. Do not add a direct `User::addToDatabase()` call; it would
bypass permissions, anti-spoof and CentralAuth hooks.

### Link

```
Special:WeChatLogin/link (logged in)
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
`wechatlogin-unlink`. The manage page renders one form per identity.

## Database

Two tables:

- `wechatlogin_identity`: one row per WeChat person. `wli_unionid` is nullable
  and unique; `wli_user_id` (local) or `wli_global_id` (CentralAuth) is the
  owner. `wli_username` is the canonical username at link time.
- `wechatlogin_app`: one row per `(appid, openid)`; unique on the pair, indexed
  by identity. Stores the latest nickname only (profiles are not synced).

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
find . -name '*.php' -type f -print0 | xargs -0 -n1 php -l
python3 -m json.tool extension.json > /dev/null
for f in i18n/*.json; do python3 -m json.tool "$f" > /dev/null; done
```

PHPUnit tests use MediaWiki's test framework. From a MediaWiki checkout with
this extension installed:

```bash
composer phpunit -- --testsuite extensions --filter WeChatLogin
# or:
php tests/phpunit/phpunit.php extensions/WeChatLogin/tests/phpunit
```

The unit tests cover config normalisation, authorize URL construction and
username generation. Database flows need an integration test with a real wiki;
do not claim they pass without running them.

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
