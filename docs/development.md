# Development

## Layout

See `AGENTS.md` for the file map and the invariants. This file covers practical
workflows.

## Requirements

- MediaWiki 1.43+ checkout (for PHPUnit and integration testing).
- PHP 8.1+ with the extensions MediaWiki requires.
- Optional: a local MySQL/MariaDB, PostgreSQL or SQLite database for integration
  tests.

## Syntax and JSON checks

These work without a MediaWiki checkout:

```bash
php tests/manual/smoke.php
php tests/lint/check-i18n.php
find . -name '*.php' -type f -print0 | xargs -0 -n1 php -l
python3 -m json.tool extension.json > /dev/null
for f in i18n/*.json; do python3 -m json.tool "$f" > /dev/null; done
```

## Unit tests

From a MediaWiki checkout with the extension installed:

```bash
php tests/phpunit/phpunit.php extensions/WeChatLogin/tests/phpunit
```

or:

```bash
composer phpunit -- --testsuite extensions --filter WeChatLogin
```

The tests use `MediaWikiUnitTestCase`, `HashConfig`, mock `UserNameUtils`, and
`NullLogger`. They cover:

- config normalisation and validation warnings (type aliases, invalid/duplicate
  apps, store mode, clamps, manual username mode, label fallback, boolean and
  unionid-policy parsing)
- authorize URL construction for both app types, and the client's
  token/userinfo error handling (including userinfo-failure behaviour)
- hash/nickname username generation and sanitisation, including the
  empty-`$wgSecretKey` fail-closed path
- manual username validation, canonicalisation, the username form request, and
  the username-stage lifetime across recoverable errors
- state manager behaviour (one-time consumption, TTL, callback hand-off)
- store behaviour (identity lookup, reservation, unionid backfill/conflict,
  unlink) against a test database

CI additionally installs CentralAuth, runs a SQLite job, and runs the PHP 8.1
floor (the declared minimum), not only a newer PHP. Even so, a full
CentralAuth farm (SUL2/SUL3) and the live WeChat endpoints are **not**
covered: those need a real wiki farm and a real (or faithfully mocked) WeChat
app, and the SUL3 recipe in `docs/centralauth.md` is untested. Do not claim
otherwise.

## Manual test with a real wiki

1. Install MediaWiki 1.43 in a disposable directory.
2. Symlink this extension into `extensions/WeChatLogin`.
3. Configure a test WeChat app (or point the authorize/token base URLs at a
   local fake; see below).
4. Run `php maintenance/run.php update`.
5. Create a test user and try:
   - login from `Special:UserLogin`
   - direct `Special:WeChatLogin/start`
   - a new WeChat identity: the username form appears; submit an invalid name,
     a reserved name, an existing name, then a free name
   - a linked WeChat identity: no username form
   - link from `Special:WeChatLogin/manage` (POST with token; a bare GET to
     the link URL must not start the flow)
   - unlink (POST with token)
   - cancel the authorization on the WeChat side; the error page offers a
     return link
   - open the wiki inside the WeChat browser and on desktop; check the
     per-type button labels/scene presentation
   - a second login with the same WeChat identity
   - a different WeChat identity
6. Check the `WeChatLogin` log channel.

### Mocking WeChat

`WeChatLoginClient` has hard-coded endpoint constants. For an integration test,
either:

- point DNS/hosts at a local server and use a fake TLS certificate, or
- temporarily make the endpoint base URLs configurable (do not ship that
  change unless you also document the security implications), or
- test `exchangeCode()` by calling it through a subclass that overrides
  `requestJson()` (it is private; make the class test-friendly first).

The current test suite deliberately avoids network calls.

## Adding a config option

1. `extension.json` -> `config` entry with `value` and `description`.
2. `WeChatLoginConfig` -> a typed accessor (normalise/validate there).
3. `README.md` table + `docs/configuration.md`.
4. Tests in `WeChatLoginConfigTest`.
5. `i18n/qqq.json` if the option surfaces a message.

## Adding an app type

1. Accept aliases in `WeChatLoginConfig` and store a `TYPE_*` constant.
2. Update `WeChatLoginClient::getAuthorizeUrl()` (and `exchangeCode()` if the
   token/userinfo contract differs).
3. Add a URL test in `WeChatLoginClientTest`.
4. Update `docs/wechat-api.md` and the README setup instructions.
5. Decide what `scope` means for the new type and whether userinfo is called.

## Changing the schema

Never edit the existing `CREATE TABLE` in place on a live database. Instead:

1. Add `sql/<backend>/patch-<name>.sql` with `ALTER TABLE` / `CREATE INDEX`.
2. Register an update in `WeChatLoginHooks::onLoadExtensionSchemaUpdates()`:
   - local: `$updater->addExtensionUpdate( [ 'addTable', ... ] )` /
     `addExtensionField` / `addExtensionIndex` / a static callback.
   - central: `$updater->addExtensionUpdateOnVirtualDomain( [ 'virtual-centralauth', ... ] )`.
3. Keep it idempotent (`IF NOT EXISTS`, or check `fieldExists`).
4. Test on MySQL/MariaDB, PostgreSQL and SQLite if you can.
5. Document the migration in `CHANGELOG.md` and `docs/deployment.md`.

The store never assumes a column exists silently; a missing table/column shows
up as `wechatlogin-error-database` and is logged with the exception.

## Debugging

- `Special:WeChatLogin/callback` errors are user-facing; the technical detail is
  in the `WeChatLogin` log.
- To see the authorize URL without a real WeChat app, use
  `WeChatLoginClient::getAuthorizeUrl()` in a unit test.
- To inspect the mapping tables:

```sql
SELECT * FROM wechatlogin_identity;
SELECT * FROM wechatlogin_app;
```

In central mode run these against the `virtual-centralauth` database.

- To check which store the extension selected:

```php
$services = MediaWikiServices::getInstance();
$config = $services->get( 'WeChatLogin.Config' );
var_dump( $config->getStoreMode(), $config->isCentralStore() );
```

## Common mistakes

- Forgetting `$wgGroupPermissions['*']['autocreateaccount'] = true;` — local
  auto-creation fails with a permission error.
- Registering the wrong callback URL in the WeChat console.
- Using a website app's AppID with an official account flow (or vice versa).
- Expecting unionid without binding the apps to the same Open Platform account.
- Editing the central table while the wiki is configured for local store (or
  the opposite).
- Adding a message key only to `en.json`; `qqq.json` and the Chinese files need
  it too. `php tests/lint/check-i18n.php` catches this.
- Creating a second username on collision. Do not do this; see `AGENTS.md`. In
  manual mode the user retries with another name; in generated modes a
  collision is fatal.
- Removing or weakening the `AuthManagerVerifyAuthentication` check. Without
  it, a name taken between validation and account creation would log the
  WeChat user into the other account.

## Release checklist

- [ ] `php -l` clean.
- [ ] `php tests/lint/check-i18n.php` passes.
- [ ] JSON valid.
- [ ] CI green (`.github/workflows/ci.yml`).
- [ ] PHPUnit unit tests pass in a MediaWiki 1.43 checkout.
- [ ] Manual login tested in local mode.
- [ ] Manual login tested with CentralAuth (at least SUL2).
- [ ] `update.php` tested on a fresh database.
- [ ] Docs updated (`README.md`, `AGENTS.md`, `docs/*`).
- [ ] No secrets in the diff.
