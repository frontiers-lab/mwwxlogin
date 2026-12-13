# Architecture

## Goals

- One code path for a single wiki and a CentralAuth wiki farm.
- Use MediaWiki's `AuthManager` instead of a parallel login mechanism.
- Never trust anything from the browser except the one-time `code` and the
  random `state`; everything else is resolved server-side.
- Keep the provider small and put storage/account policy in testable services.

## Components

| Component | Responsibility |
| --- | --- |
| `WeChatLoginPrimaryAuthenticationProvider` | AuthManager integration: button request, redirect, continuation, PASS/FAIL, post-login mapping. |
| `WeChatLoginConfig` | Normalises `$wgWeChatLogin*`, selects local/central store, validates apps. |
| `WeChatLoginClient` | Builds authorize URLs and calls the token/userinfo endpoints. |
| `WeChatLoginStateManager` | One-time, session-bound OAuth state and callback payload. |
| `WeChatLoginStore` | SQL for identity/app rows, transactions, local vs CentralAuth database. |
| `WeChatLoginAccountManager` | Username generation, account lookup, CentralAuth global account create/attach, link/unlink policy. |
| `SpecialWeChatLogin` | Callback, direct start, link, unlink and manage UI. |
| `WeChatLoginHooks` | Login form CSS, schema updates, read whitelist, personal menu link. |

Dependency direction:

```
Special / Provider / Hooks
          |
   AccountManager
      /        \
   Store      Config
      |
  DB / CentralAuth DB

Provider -> Client -> WeChat API
Provider -> StateManager -> Session
```

`WeChatLoginStore` and `WeChatLoginAccountManager` do not know about HTTP.
`WeChatLoginClient` does not know about MediaWiki users.

## Login sequence (single wiki)

```
Browser            Special:UserLogin        AuthManager        Provider             Store
  | click button          |                     |                 |                   |
  |---------------------->| beginAuthentication |                 |                   |
  |                       |-------------------->|                 |                   |
  |                       |                     | beginPrimary    |                   |
  |                       |                     |---------------->|                   |
  |                       |                     |                 | stateManager.create|
  |<----------------------|---------------------|<-- REDIRECT ----|                   |
  |                                                                                   |
  |  WeChat authorize / scan / confirm                                                |
  |                                                                                   |
  |----------------------> Special:WeChatLogin/callback?code&state                    |
  |                       | setCallback; continueAuthentication                      |
  |                       |-------------------->|                 |                   |
  |                       |                     | continuePrimary |                   |
  |                       |                     |---------------->|                   |
  |                       |                     |                 | exchangeCode      |
  |                       |                     |                 | findIdentity ---->|
  |                       |                     |                 |<---- null --------|
  |                       |                     |                 | prepareNewAccount |
  |                       |                     |                 | reserveIdentity ->|
  |                       |                     |<-- PASS(user) --|                   |
  |                       |                     | autoCreateUser  |                   |
  |                       |                     | autoCreatedAccount                  |
  |                       |                     |---------------->| attachCreatedUser |
  |                       |                     | postAuthentication                  |
  |<----------------------|---------------------|                 |                   |
  | redirect to returnTo                                                              |
```

## Login sequence (CentralAuth)

The first half is identical. The differences are:

1. `WeChatLoginConfig` selects the central store because CentralAuth is loaded.
2. `WeChatLoginStore` writes to `virtual-centralauth`.
3. `prepareNewAccount` reserves the identity row but does **not** create the
   global account yet.
4. AuthManager auto-creates the local account.
5. `autoCreatedAccount` (our provider, sort 5) calls `attachCreatedUser`:
   - creates the global account with no usable password,
   - attaches the local account,
   - stores `wli_global_id`.
6. CentralAuth's own `autoCreatedAccount` (sort 10) sees the global account and
   attaches/normalises the local name (idempotent).
7. `postAuthentication` ensures the local account is attached and cleans up
   session data.
8. CentralAuth's `postAuthentication` requests an edge login on the next
   pageview, which is how the other wikis pick up the session.

If the local account already exists but the global account exists without an
attachment, explicit linking fails with
`wechatlogin-error-account-conflict`. This is intentional: attaching would hand
one person's global account to another. The user must merge first.

## Account creation policy

`WeChatLoginAccountManager::prepareNewAccount()`:

1. Generate a canonical username:
   - hash mode: `<prefix><24 hex of HMAC-SHA256(identity, SecretKey)>`
   - nickname mode: `<sanitized nickname> <16 hex of the same HMAC>`
2. Check that the name is usable and not already a local/global account. A
   collision is fatal (no suffixing).
3. Reserve the identity row with `wli_user_id = 0`, `wli_global_id = 0`.
4. Return PASS to AuthManager. AuthManager creates the local user.
5. `attachCreatedUser()` writes the local/global owner id.

Why reserve first: two concurrent callbacks for the same WeChat identity would
otherwise both see "no mapping", both create an account, and the second insert
would fail too late. The reservation makes the second login fail with
`wechatlogin-error-in-progress` (or reuse a stale reservation after 60 seconds).

Why no CentralAuth account before local creation: if
`$wgGroupPermissions['*']['autocreateaccount']` is missing, AuthManager refuses
to create the local user. Creating the global account earlier would leave an
orphan that no local account owns.

## Storage model

```
wechatlogin_identity
  wli_id             PK
  wli_user_id        local user id, or 0 in central mode
  wli_global_id      CentralAuth gu_id, or 0 in local mode
  wli_username       canonical username at link time (fallback/display)
  wli_unionid        nullable, unique
  wli_created
  wli_updated

wechatlogin_app
  wla_id             PK
  wla_identity_id    -> wechatlogin_identity.wli_id
  wla_appid
  wla_openid
  wla_nickname       last seen nickname (display only)
  wla_created
  wla_updated
  UNIQUE (wla_appid, wla_openid)
```

Lookup order:

1. If `unionid` is present, find the identity by `wli_unionid`.
2. Otherwise (or if not found), find the app row by `(appid, openid)` and load
   its identity.

This means two apps bound to the same Open Platform account share one identity.
Apps that are not bound (no unionid) produce separate identities.

All login-path reads use the primary database to avoid replication lag right
after a link is created. The manage page may use replicas.

## Transactions and races

- `reserveIdentity`, `rememberApp`, `attachIdentity`, `unlink` and
  `deleteReservation` use `startAtomic( ..., IDatabase::ATOMIC_CANCELABLE )`.
- Inserts use `ignore()` and check `affectedRows()` so a lost race is handled
  without aborting the request with a DB exception.
- `attachIdentity` selects the row `FOR UPDATE` and refuses to change an owner
  from one non-zero id to a different one.
- A unique index on `wli_unionid` and on `(wla_appid, wla_openid)` is the final
  backstop.

## State and callback handling

`WeChatLoginStateManager` stores a map of state => data in the session:

```
state => [
  app      => app key,
  mode     => 'login' | 'link',
  returnTo => local URL,
  user     => local user id for link mode,
  created  => unix time,
]
```

The callback payload (code/error/state) is stored separately under a single
key because only one AuthManager login can be in progress per session.

The provider consumes the state in `continuePrimaryAuthentication`; the special
page consumes it for link mode. Both paths remove it before doing work, so a
replayed callback cannot reuse it. Expired entries are removed lazily.

## Error handling

- WeChat/network errors become `StatusValue` messages and are shown on the
  login/error page. The raw WeChat `errmsg` is logged, not shown.
- A FAIL from the provider is displayed by `SpecialWeChatLogin`; AuthManager's
  login form also knows the message keys via `LoginFormValidErrorMessages`.
- `postAuthentication` sees FAIL and deletes an unlinked reservation. It does
  not delete a reservation that already has a global account (that would orphan
  the global account).
- Database exceptions in the store are caught, logged and converted to
  `wechatlogin-error-database`; the provider catches anything else.

## Logging

Channel: `WeChatLogin`.

Logged:

- appid
- short openid fingerprint (SHA-256 prefix)
- username/global id on success
- WeChat errcode/errmsg
- message key on failure

Never logged:

- app secret
- authorization code
- access token / refresh token
- OAuth state
- raw openid/unionid
