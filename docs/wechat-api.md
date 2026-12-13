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

The extension only uses `openid`, `unionid` and `nickname`. Avatar and
geographic fields are not stored.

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
| `48001` | API unauthorized | The app/account lacks the scope or capability. |
| `50001` | User unauthorized | The user has not authorized the required scope. |
| `-1` | System busy | Retry later. |

The extension logs `errcode`/`errmsg` and shows a generic localized message with
the numeric code. It does not display the raw `errmsg` to users.

## Notes and limitations

- The website app's authorized callback domain and the official account's web
  authorization domain are configured in the WeChat console, not in the
  extension.
- Website apps normally require an ICP-registered domain in mainland China.
- `unionid` is only stable across apps when those apps are bound to the same
  Open Platform account.
- WeChat access tokens expire after about two hours; the extension does not
  store them. It only uses them long enough to fetch the profile.
- WeChat may require an IP whitelist for some official-account APIs. Error
  `40164` means the server IP is missing.
- The extension does not implement refresh-token storage, phone-number
  retrieval, mini-program login or WeChat Work login.

Official documentation is at <https://developers.weixin.qq.com/doc/>. Verify
endpoint and parameter names against the current documentation before changing
the client.
