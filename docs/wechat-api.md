# WeChat OAuth2 endpoints used

The extension implements the server-side authorization-code flow. It does not
use the WeChat JS SDK.

## Website app QR login

Authorize URL:

```
https://open.weixin.qq.com/connect/qrconnect
  ?appid=APPID
  &redirect_uri=URLENCODED_CALLBACK
  &response_type=code
  &scope=snsapi_login
  &state=STATE
  #wechat_redirect
```

The browser shows a QR code. After the user scans and confirms in WeChat, the
same browser is redirected to `redirect_uri?code=...&state=...`.

The `lang` setting (`$wgWeChatLoginLanguage` / per-app `lang`) is the language
for the **userinfo** request (below); do not rely on it to localise the QR
authorize page. Whether any language parameter is sent to the QR endpoint is
an implementation detail of `WeChatLoginClient::getAuthorizeUrl()` — the code
is the source of truth, and WeChat's acceptance of such a parameter on
`qrconnect` has not been verified against a live website app.

## Official account OAuth (inside WeChat)

Authorize URL:

```
https://open.weixin.qq.com/connect/oauth2/authorize
  ?appid=APPID
  &redirect_uri=URLENCODED_CALLBACK
  &response_type=code
  &scope=snsapi_userinfo
  &state=STATE
  #wechat_redirect
```

Use `snsapi_base` for silent authorization (openid only, no profile). The
extension supports both; `snsapi_base` means no nickname and no userinfo call.

## Token exchange

```
GET https://api.weixin.qq.com/sns/oauth2/access_token
  ?appid=APPID
  &secret=APPSECRET
  &code=CODE
  &grant_type=authorization_code
```

Successful response (example):

```json
{
  "access_token": "...",
  "expires_in": 7200,
  "refresh_token": "...",
  "openid": "o...",
  "scope": "snsapi_login",
  "unionid": "u..."
}
```

`unionid` is present when the app is bound to a WeChat Open Platform account
that has other bound apps.

Error response:

```json
{ "errcode": 40029, "errmsg": "invalid code" }
```

## User info

```
GET https://api.weixin.qq.com/sns/userinfo
  ?access_token=ACCESS_TOKEN
  &openid=OPENID
  &lang=zh_CN
```

Response (example):

```json
{
  "openid": "o...",
  "nickname": "Alice",
  "sex": 1,
  "province": "Guangdong",
  "city": "Shenzhen",
  "country": "CN",
  "headimgurl": "http://...",
  "privilege": [],
  "unionid": "u..."
}
```

The extension only uses `openid`, `unionid` and `nickname`. The avatar
(`headimgurl`) and geographic fields are **not stored and not displayed**
anywhere; the avatar URL is not persisted to the database or kept for later
use. The nickname is stored on the app row (last seen value) and, only if
`$wgWeChatLoginUseNicknameAsRealName` is enabled, copied into the real-name
field when the account is created — later logins do not overwrite or refill
that field.

### When the userinfo request fails

A failed userinfo request (including `48001` api unauthorized and `50001`
user unauthorized at this stage) does not by itself abort the login: the
identity from the token response is used and the failure is logged. What
happens next depends on the unionid situation:

- If the token response already carried a `unionid`, login proceeds normally
  (only the nickname is missing, so the manual-mode username field is not
  prefilled).
- If no unionid is available and the policy is `require`, login fails with
  the unionid-required error.
- If no unionid is available and the policy is `prefer`, an already-linked
  `(appid, openid)` identity can still log in, but an **unlinked identity is
  not auto-created** (fail-closed): silently creating an openid-only account
  is how split/duplicate accounts happen. The user is asked to retry or
  contact an administrator.
- Under `ignore`, identity is `(appid, openid)` by design, so login proceeds
  without a nickname.

Note the distinction: `48001` from the **token** exchange is a fatal
configuration-class error; `48001` from **userinfo** follows the path above.

## Error codes

| Code | Meaning | What to do |
| --- | --- | --- |
| `40029` | Invalid authorization code | The code expired or was already used. Start again. |
| `40163` | Code already used | Duplicate callback or replayed tab. Start again. |
| `41008` | Missing code | WeChat did not return a code. Start again. |
| `40013` | Invalid AppID | Check `appid` for the app type. |
| `40125` | Invalid AppSecret | Check `secret`. |
| `40164` | IP not in whitelist | Add the server's egress IP in the WeChat console. |
| `45009` | API frequency limit | Wait and retry. |
| `48001` | API unauthorized | The app/account lacks the scope or capability. At the userinfo stage this degrades as described above; at the token stage it is fatal. Grant the capability in the WeChat console. |
| `50001` | User unauthorized | The user has not authorized the required scope. |
| `-1` | System busy | Retry later. |

The extension logs `errcode`/`errmsg` and shows a localized message with the
numeric code; it does not display the raw `errmsg` to users. The wording is
split by class: configuration-class codes (`40013`, `40125`, `40164`, and
token-stage `48001`) tell the user the site configuration has a problem and
to contact an administrator, while retry-class codes (`40029`, `40163`,
`41008`, `45009`, `-1`) tell the user to start again or wait.

## Notes and limitations

- The website app's authorized callback domain and the official account's web
  authorization domain are configured in the WeChat console, not in the
  extension.
- Website apps normally require an ICP-registered domain in mainland China.
- `unionid` is only stable across apps when those apps are bound to the same
  Open Platform account. When a unionid first appears for an identity
  previously linked by `openid` only, the extension backfills it; if it
  conflicts with a different existing identity, login fails explicitly and an
  administrator must merge the identities (see
  [deployment.md](deployment.md)).
- WeChat access tokens expire after about two hours; the extension does not
  store them. It only uses them long enough to fetch the profile.
- WeChat may require an IP whitelist for some official-account APIs. Error
  `40164` means the server IP is missing.
- The extension does not implement refresh-token storage, phone-number
  retrieval, mini-program login or WeChat Work login.

Official documentation is at <https://developers.weixin.qq.com/doc/>. Verify
endpoint and parameter names against the current documentation before changing
the client.
