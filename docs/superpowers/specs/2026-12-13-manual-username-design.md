# 微信新账号手动选择用户名（方案 A）设计

- 日期：2026-12-13
- 状态：**已实现并归档**（方案 A 已落地，1.1.0 起为默认 `manual` 模式；本文为历史设计稿，不再更新）
- 阅读注意：本文中的源码行号引用（如 §3 的 `Provider.php:238`、`SpecialWeChatLogin.php:224`）是撰写时的快照，此后代码已多次变更，行号基本已漂移、不可靠；函数名与设计结论仍可参考，现行行为以 `README.md`、`docs/` 与代码为准。
- 范围：MediaWiki 1.43+，本地模式与 CentralAuth 模式
- 相关文件：`src/Auth/WeChatLoginPrimaryAuthenticationProvider.php`、`src/WeChatLoginAccountManager.php`、`src/WeChatLoginConfig.php`、`src/Hooks/WeChatLoginHooks.php`、`extension.json`

## 1. 背景与目标

微信建号目前生成的用户名是 HMAC 派生的（`Wx` + 24 位十六进制，或「昵称 + 16 位十六进制」）。这带来两个问题：

1. 用户以后可能要在普通登录框里用「用户名 + 密码」登录，哈希形式的用户名无法记忆、无法手输。
2. 用户无法控制自己在 wiki 上的显示名。

本次改动让**每一个通过微信新建的账号都必须由用户自己输入用户名**，并在建号前完成完整校验；名字冲突时让用户重填，而不是系统静默换名。

目标：

- 新账号的用户名一律由用户输入，默认配置下不再自动生成。
- 用户名满足 MediaWiki 的全部创建规则，并且本地账号、CentralAuth 全局账号都不冲突。
- 冲突和非法输入是**可恢复错误**：用户停留在表单上，修改后重试。
- 本地模式与 CentralAuth 模式行为一致。
- 建号时不设置密码；用户之后可以在 `Special:ChangePassword` 设置，邮箱可以在 `Special:ChangeEmail` 设置，两者都不需要旧密码（已核对 MediaWiki 1.43 源码）。
- 已绑定用户的登录、`link`/`unlink`/`manage` 流程、关闭自动建号的模式都不变。

## 2. 非目标

- 小程序 `web-view` 登录入口（第二阶段；本设计只保证新增 app 类型时不需要改动本流程）。
- 重命名已有账号（交给 `Special:RenameUser`，文档说明）。
- 在建号表单里同时设置密码或邮箱。
- 修改微信昵称同步到 real name 的现有可选行为。
- 为自动生成的旧用户名做迁移。

## 3. 现状

- `WeChatLoginPrimaryAuthenticationProvider::continuePrimaryAuthentication()` 在 `src/Auth/WeChatLoginPrimaryAuthenticationProvider.php:238` 调用 `prepareNewAccount()`，然后 `newPass($username)`；AuthManager 静默建号。
- `WeChatLoginAccountManager::generateUsername()`（`src/WeChatLoginAccountManager.php:62`）生成 HMAC 用户名；`prepareNewAccount()` 在同名时直接 fatal `wechatlogin-error-username-taken`。
- 回调页 `Special:WeChatLogin/callback` 已经处理 `AuthenticationResponse::UI`：把用户转到 `Special:UserLogin?authAction=login-continue`（`src/Special/SpecialWeChatLogin.php:224`）。
- MediaWiki 1.43 的 primary provider 允许在 `continuePrimaryAuthentication()` 返回 `AuthenticationResponse::newUI( $needs, $message, $type )`；登录页会用这些请求渲染表单，提交后再次调用 `continuePrimaryAuthentication()`（已核对 `AuthManager.php:692-720`、`AuthManagerSpecialPage.php`、`LoginSignupSpecialPage.php:469`）。
- `UsernameAuthenticationRequest` 是核心的「只要一个用户名」请求类，可作为基类复用。
- `AuthManagerVerifyAuthentication` 钩子在成功登录、设置会话用户之前触发（`AuthManager.php:887`），可以中止登录。

## 4. 方案选择

已选 **方案 A：用 AuthManager 自带的 continue 表单**。

- 不新建页面、不维护第二套会话/CSRF 状态。
- 回调页的 UI 重定向逻辑已经存在。
- 表单样式可以在 `AuthChangeFormFields` 钩子里补充。
- 备选方案 B（自建 `Special:WeChatLogin/choose-name`）和 C（接入 `Special:CreateAccount`）已评估并放弃，理由见对话记录：B 重复实现 AuthManager 状态机，C 会把密码/邮箱/注册理由等无关表单拖进来。

## 5. 详细设计

### 5.1 配置

`WeChatLoginConfig` 新增：

```php
public const USERNAME_MANUAL = 'manual';
```

`getUsernameMode()` 的行为改为：

- `manual`（默认）：新账号必须让用户输入用户名。
- `nickname`：旧行为，生成「清理后的昵称 + HMAC 后缀」。
- `hash`：旧行为，生成 `prefix + HMAC`。
- 其他值一律归为 `manual`。

`extension.json` 中 `WeChatLoginUsernameMode` 的默认值从 `hash` 改为 `manual`，描述同步更新。`WeChatLoginUsernamePrefix` 仅对 `hash` 模式生效，保留。

`autoCreate = false` 时仍然不建号、不出现用户名字段，维持现状。

### 5.2 登录数据流（manual 模式）

```
Special:UserLogin 点击微信按钮
  → beginPrimaryAuthentication(): 创建 state，跳转微信
  → 微信授权
  → Special:WeChatLogin/callback?code&state
       stateManager->get() / setCallback()
       AuthManager::continueAuthentication()
  → provider continue #1（带 callback）
       takeCallback() + consume(state)
       exchangeCode() → identity
       findIdentity()
         ├─ 已绑定 → PASS(现有用户名)                       （原逻辑）
         └─ 未绑定 + autoCreate
              ├─ usernameMode != manual → prepareNewAccount()（原逻辑）
              └─ manual:
                   在 AuthManager 认证会话中保存 identity / app / returnTo
                   返回 newUI([WeChatLoginUsernameRequest(预填昵称)])
  → 回调页看到 UI → 跳 Special:UserLogin?authAction=login-continue&returnto=...
  → 用户输入用户名并提交
  → provider continue #2（无 callback，有用户名请求）
       重建 identity；再次 findIdentity()
         ├─ 期间已被绑定 → PASS(现有用户名)
         └─ 未绑定:
              validateChosenUsername()
                ├─ 非法 → newUI(同一表单 + 错误 + 保留输入)
                └─ 合法 → prepareNewAccountWithUsername()
                     ├─ 冲突 → newUI(同一表单 + 错误 + 保留输入)
                     └─ 成功 → 预留 identity → PASS(用户选择的名字)
  → AuthManager: newFromName → autoCreateUser → autoCreatedAccount
  → AuthManagerVerifyAuthentication 钩子
       本次新账号登录必须由本流程真正创建（SESSION_AUTO_CREATED）
       否则 FAIL(wechatlogin-error-username-race)
  → postAuthentication: attach identity（本地 id / 全局 id），清理会话
```

关键点：

- **第 2 阶段不做 OAuth 交换**：code/state 已在第 1 阶段消费，identity 存在 AuthManager 认证会话里。
- **第 2 阶段不依赖 callback**：`takeCallback()` 返回 null 时才进入用户名阶段；因此需要在第 1 阶段结束时设置 `SESSION_USERNAME_STAGE`。
- **未提交表单不会留下预留行**：`reserveIdentity()` 只在第 2 阶段校验通过后调用。
- **returnTo 保留**：启动登录时把原始 `returnto`/`returntoquery` 参数一并与 OAuth state 保存；UI 重定向到登录页时原样带回，建号成功后仍回到用户最初要去的页面。

### 5.3 表单请求类

新增 `src/Auth/WeChatLoginUsernameRequest.php`：

```php
class WeChatLoginUsernameRequest extends AuthenticationRequest {
    private string $prefill = '';

    public function __construct( string $prefill = '' ) {
        $this->prefill = $prefill;
    }

    public function getFieldInfo() {
        $value = is_string( $this->username ) && $this->username !== ''
            ? $this->username
            : $this->prefill;
        $info = [
            'type' => 'string',
            'label' => new Message( 'wechatlogin-username-label' ),
            'help' => new Message( 'wechatlogin-username-help' ),
            // Always present, including as '': stops the login page from
            // filling the field with the browser's last login name.
            'value' => $value,
        ];

        return [ 'username' => $info ];
    }
}
```

- `getUniqueId()` 使用基类的类名即可（每次认证只有一个实例）。
- 预填值来自 `sanitizeNickname( $identity->nickname )`；`snsapi_base` 或昵称为空时预填空字符串。
- 校验失败时用用户刚才提交的值作为新的 `prefill` 重新渲染，避免重输。

`AuthChangeFormFields` 钩子补充 `ACTION_LOGIN_CONTINUE`：

- 当请求里存在 `WeChatLoginUsernameRequest` 时，给 `username` 字段加 `autofocus`、`maxlength`（235）、`cssclass`（`mw-wechatlogin-username`）。
- 核心登录页会把请求字段与默认登录字段合并，默认字段的 `label-raw`/`placeholder-message` 优先，所以钩子必须**直接赋值** `label-message`/`placeholder-message`/`help-message` 并移除 `label-raw`/`label`，不能用 `+=`。
- 请求里的 `value` 始终存在（包括空串），否则 `postProcessFormDescriptor()` 会用浏览器上次登录名填充字段。
- 现有 `ACTION_LOGIN` 的按钮样式逻辑不变。

### 5.4 校验规则

`WeChatLoginAccountManager` 新增：

```php
public function validateChosenUsername( string $raw ): StatusValue
```

**只做语法/规范化校验**，返回 `StatusValue::newGood( $canonical )` 或 fatal `wechatlogin-error-username-invalid`：

1. `trim()`，空串直接拒绝。
2. `UserNameUtils::getCanonical( $raw, UserNameUtils::RIGOR_USABLE )`：处理首字母大写、下划线、`#`、保留名、长度（`$wgMaxNameChars`）、IP/网段、标题解析等。返回 `false` → 非法。
3. `UserNameUtils::isCreatable( $canonical )`：`$wgInvalidUsernameCharacters` 与 235 字节限制。

账号存在性检查在 `prepareNewAccountWithUsername()` 中完成（见 5.5），返回 `wechatlogin-error-username-taken-manual`：

- `isUsernameAvailable( $canonical, $checkCentral )` 先复核 `isUsable()`；
- 本地账号存在（`READ_LATEST`）→ 冲突；
- `$checkCentral` 为 true 时检查 CentralAuth 全局账号，存在 → 冲突（`centralUserByName()` 不可用时保守地视为冲突）；
- `$checkCentral = isCentralStore() || isCentralAuthLoaded()`：即使在 CentralAuth wiki 上把 store 设成 `local`，也必须挡住全局同名账号，否则 CentralAuth 自己的 `autoCreatedAccount()` 可能把新本地账号挂到别人的全局账号上。

AntiSpoof：不在这里重复实现。`AuthManager::autoCreateUser()` 会对所有 provider 调用 `testUserForCreation()`，AntiSpoof、CentralAuth、TitleBlacklist 等 pre-auth provider 因此生效；被拒绝时 AuthManager 返回 FAIL（无法回到用户名表单，见 5.6）。

### 5.5 预留与建号

新增：

```php
public function prepareNewAccountWithUsername(
    WeChatLoginIdentity $identity,
    string $username
): StatusValue
```

行为与 `prepareNewAccount()` 相同，只是用户名由调用方给出、使用可重试的错误键：

- 校验通过后调用 `Store::reserveIdentity( $identity, $canonical )`。
- 复用现有分支：已绑定 → 返回现有账号；60 秒内的并发预留 → `wechatlogin-error-in-progress`；过期预留 → `setReservationUsername()` 后继续。
- 返回 `[ username, identityId, isNew ]`。
- 冲突返回 `wechatlogin-error-username-taken-manual`（而不是旧的“联系管理员”）。

`prepareNewAccount()` 保持原样，用于 `hash`/`nickname` 旧模式，冲突仍是 fatal `wechatlogin-error-username-taken`。两者的预留后逻辑抽成私有方法复用。

预填建议：

```php
public function suggestUsername( WeChatLoginIdentity $identity ): string
```

返回 `sanitizeNickname( $identity->nickname )` 的结果（已去掉标签、控制字符、bidi 覆盖、非法 username 字符）；为空时返回空串。

### 5.6 竞态与安全

**用户名被并发抢注。** 第 2 阶段校验通过后到 AuthManager 真正建号之间仍有窗口。如果此时同名本地账号出现，`AuthManager::continueAuthentication()` 会因为 `$user->isRegistered()` 为真而跳过建号，直接把用户登进那个账号（`AuthManager.php:809`），`autoCreatedAccount` 不会被调用。为防止“微信身份被挂到别人的同名账号上”，增加最后一道闸：

- `autoCreatedAccount()` 已设置 `SESSION_AUTO_CREATED = true`。
- 新增 `AuthManagerVerifyAuthentication` 钩子处理器：
  - 仅处理 `action === ACTION_LOGIN` 且 `primaryId === WeChatLoginPrimaryAuthenticationProvider::ID`；
  - 若 `SESSION_IS_NEW === true` 且 `SESSION_AUTO_CREATED !== true`，把响应改成 `FAIL( wechatlogin-error-username-race )` 并返回 `false`。
- 该钩子在设置会话用户之前执行；返回 `false` 后 AuthManager 会删除认证状态并返回 FAIL（`AuthManager.php:896-905`），登录页回到默认登录表单。这个机制**不能**把用户带回用户名表单，所以被抢注的用户需要重新发起微信登录、再选一个名字。`postAuthentication()` 会删除预留行。
- 同类限制也适用于 AntiSpoof、CentralAuth、TitleBlacklist 等 provider 在 `AuthManager::autoCreateUser()` 中的 `testUserForCreation()` 拒绝：它们发生在我们校验之后，同样会终止整个登录。文档中“留在表单重填”只承诺覆盖我们自己的语法与存在性校验。

**并发预留。** `wechatlogin_identity.wli_username` 不是唯一索引；两个不同微信身份可能同时预留同名。两者的 AuthManager 建号只有一个成功，另一个被上面的钩子拦住并清理预留。不要给 `wli_username` 加唯一索引（CentralAuth 共享表里存在历史数据，且账号名唯一性由 MediaWiki/CentralAuth 负责）。

**登录 CSRF。** 本流程不新增入口，仍然依赖 `WeChatLoginStateManager` 的一次性 state；用户名字段属于 AuthManager 的认证会话，不使用额外表单 token。

**不泄露敏感信息。** 校验失败只返回「用户名不可用/已被占用」，不区分“全局已存在”与“本地已存在”之外的细节；日志只记录规范化后的用户名和错误键，不记录 openid/code。

### 5.7 会话键

Provider 新增/调整：

```php
public const SESSION_IS_NEW = 'WeChatLogin:isNew';          // 改为 public
public const SESSION_AUTO_CREATED = 'WeChatLogin:autoCreated'; // 改为 public
private const SESSION_USERNAME_STAGE = 'WeChatLogin:usernameStage';
```

第 1 阶段写入：`SESSION_IDENTITY`（数组）、`SESSION_RETURN_TO`、`SESSION_USERNAME_STAGE = true`。`SESSION_RETURN_TO` 只作记录；最终跳转使用 OAuth state 里的 `returnToTitle`/`returnToQuery`，由回调页转成登录页的 `returnto`/`returntoquery`。`SESSION_USERNAME_STAGE` 必须在**可恢复的 UI 响应**（非法名、占用名）中保留，只在 PASS、已绑定登录、终态 FAIL 和 `postAuthentication()` 中清除；否则用户第二次提交时会因为“没有 callback 也没有 stage”而得到 `wechatlogin-error-username-workflow`。

`SESSION_IDENTITY` 的数组结构沿用现有 `storePendingLogin()` 的格式（`appId`、`openId`、`unionId`、`nickname`、`avatarUrl`、`language`）。

### 5.8 提示与 i18n

新增消息键（`en`、`qqq`、`zh-hans`、`zh-hant` 四个文件保持一致）：

- `wechatlogin-username-label`：表单字段标签。
- `wechatlogin-username-help`：说明这是 wiki 账号名、以后也用于密码登录、重命名不自动。
- `wechatlogin-username-prompt`：表单上方的说明（微信账号尚未绑定，请选择用户名）。
- `wechatlogin-username-placeholder`：输入框占位符。
- `wechatlogin-error-username-invalid`：用户名不符合规则，请重填。
- `wechatlogin-error-username-taken-manual`：用户名已被占用，请换一个。
- `wechatlogin-error-username-race`：用户名刚被占用，需要重新发起微信登录再选名（钩子使用）。

`LoginFormValidErrorMessages` 钩子加入上述错误键，保证登录页能显示它们。

### 5.9 CentralAuth

- 存在性检查：只要 CentralAuth 已加载（不仅是 central store），第 2 阶段就同时检查全局账号；任何 wiki 上已存在的全局名都会被拒绝。
- 全局账号仍在 `attachCreatedUser()` 中、本地账号创建之后创建（保持既有不变量）。
- **所有权检查**：`attachCreatedUser()` 只允许挂接两种全局账号：
  1. 本次 `createGlobalAccount()` 真正创建的（`$createdHere`）；
  2. identity 行的 `wli_global_id` 已经等于该全局 id 的（已绑定身份在新 wiki 登录）。
  其他“已存在但未挂接”的全局账号一律返回 `wechatlogin-error-account-conflict`，不调用 `attachAndName()`；挂接前还检查 `isLocked()`/`isSuppressed()`。这防止在“用户选名校验通过”和“本地账号创建”之间，另一个 wiki 用同名创建全局账号后被本次登录静默“收养”。
- 已知限制：在两个 wiki 上同时用同一个名字首次建号，可能一个本地账号建成、全局账号创建或所有权校验失败。此时身份未挂接，下次登录会再次进入选名流程；文档记录该限制，不通过提前创建全局账号来规避（会产生孤儿全局账号）。

### 5.10 密码与邮箱

- 建号仍不设置密码。微信账号的本地/全局密码为空（`InvalidPassword`），密码登录在建号后失败，直到用户设置密码。
- 用户登录后可在 `Special:ChangePassword` 设置密码；MediaWiki 1.43 的 `SpecialChangeCredentials` 在 ACTION_CHANGE 下只要求新密码和确认，不要求旧密码。
- `Special:ChangeEmail` 只要求登录和相关权限，不要求密码；`setEmailWithConfirmation()` 发送确认信。`$wgEmailConfirmToEdit = true` 的 wiki 上，用户设置并确认邮箱后即可编辑。
- 在 `Special:WeChatLogin/manage` 增加一条提示：建议设置邮箱（链接到 `Special:ChangeEmail`），避免忘记密码后无法自助找回。该提示只是文本/链接，不改变表单。

## 6. 文件改动清单

新增：

- `src/Auth/WeChatLoginUsernameRequest.php`
- `docs/superpowers/specs/2026-12-13-manual-username-design.md`（本文件）
- `tests/phpunit/WeChatLoginUsernameRequestTest.php`
- `tests/phpunit/WeChatLoginPrimaryAuthenticationProviderTest.php`（会话竞态判断）
- `tests/lint/check-i18n.php`
- `.github/workflows/ci.yml`

修改：

- `src/WeChatLoginConfig.php`：`USERNAME_MANUAL`、`getUsernameMode()` 默认与归一化。
- `src/WeChatLoginAccountManager.php`：`suggestUsername()`、`validateChosenUsername()`、`prepareNewAccountWithUsername()`，抽出预留后逻辑。
- `src/Auth/WeChatLoginPrimaryAuthenticationProvider.php`：第 1 阶段返回 UI、第 2 阶段处理用户名、会话键公开、清理。
- `src/Hooks/WeChatLoginHooks.php`：`AuthManagerVerifyAuthentication`、`AuthChangeFormFields` continue 分支、错误消息白名单、manage 页提示（提示可在 Special 页实现）。
- `src/Special/SpecialWeChatLogin.php`：UI 重定向保留 `returnto`；manage 页提示。
- `extension.json`：默认 `manual`、注册新钩子、配置描述。
- `i18n/en.json`、`i18n/qqq.json`、`i18n/zh-hans.json`、`i18n/zh-hant.json`。
- `styles/ext.wechatlogin.css`：用户名输入框样式（可选）。
- `README.md`、`docs/configuration.md`、`docs/architecture.md`、`docs/centralauth.md`、`docs/development.md`、`AGENTS.md`、`CHANGELOG.md`。
- `tests/phpunit/WeChatLoginConfigTest.php`、`tests/phpunit/WeChatLoginAccountManagerTest.php`。

## 7. 测试

单元测试（`tests/phpunit/`，`MediaWikiUnitTestCase`）：

- `WeChatLoginConfigTest`：默认 `manual`；`hash`/`nickname` 保留；未知值归为 `manual`。
- `WeChatLoginUsernameRequestTest`：字段类型/label/help、预填值、提交值优先于预填、空预填返回显式空值。
- `WeChatLoginAccountManagerTest`：
  - `suggestUsername()` 清理标签/控制字符/非法字符，昵称为空时返回空串。
  - `validateChosenUsername()`：合法名返回 canonical；小写首字母被 ucfirst；保留名、非法字符、IP、空串返回 `wechatlogin-error-username-invalid`。
  - `prepareNewAccountWithUsername()`：成功预留；本地账号存在返回 `wechatlogin-error-username-taken-manual`；冲突时返回可重试错误键；预留后旧逻辑保持不变（用 mock store）。

- `WeChatLoginPrimaryAuthenticationProviderTest`：
  - `isUnexpectedExistingAccount()` 在“新账号但未由本流程创建”时为 true，在自动创建或已绑定登录时为 false。
  - 连续两次提交非法用户名都返回 UI，并且不删除 `SESSION_USERNAME_STAGE`。

集成验证（CI 中运行 MediaWiki 环境）：

- 启用扩展、建库、跑 `--testsuite extensions --filter WeChatLogin`。
- 手工冒烟（文档记录，不作为 CI 必过项）：微信登录新用户 → 出现用户名表单 → 输入非法名 → 表单保留并报错 → 输入合法名 → 建号成功 → 用户页可访问；重复输入同名 → 报错；已绑定用户登录不出现表单。

## 8. CI

`.github/workflows/ci.yml`：

- **lint job**：
  - PHP 8.2 + `php -l` 遍历所有 PHP 文件；
  - `extension.json` 与 `i18n/*.json` 的 JSON 校验；
  - `php tests/lint/check-i18n.php` 检查四个语言文件键集合一致且无空值。
- **phpunit job**（依赖 lint）：
  - MariaDB 10.11 service；
  - checkout `wikimedia/mediawiki` `REL1_43` 到 `mediawiki/`；
  - 把本仓库放到 `mediawiki/extensions/WeChatLogin`；
  - 在 core 里 `composer install`；
  - `php maintenance/run.php install` 安装 wiki（MySQL/MariaDB）；
  - `LocalSettings.php` 追加 `wfLoadExtension( 'WeChatLogin' );`；
  - `php maintenance/run.php update --quick`；
  - `composer phpunit -- --testsuite extensions --filter WeChatLogin`。

CI 不接触真实微信密钥；扩展配置由测试使用占位值。

## 9. 文档更新

- `README.md`：Features、配置表（`WeChatLoginUsernameMode` 默认 `manual`）、登录流程、Security notes（自选名意味着失去 HMAC 防抢注；我们自己的校验冲突可重试，抢注竞态需重启微信登录；重命名需管理员）、中文快速开始。
- `docs/configuration.md`：`manual`/`hash`/`nickname` 三种模式、预填行为、校验规则、密码/邮箱说明。
- `docs/architecture.md`：时序图加入「continue #1 → UI → continue #2」。
- `docs/centralauth.md`：全局名冲突、跨 wiki 同名建号限制。
- `docs/development.md`：新增请求类、钩子、测试。
- `AGENTS.md`：不变量 5/6 更新为“manual 是默认；生成名仍保持 HMAC + 冲突致命；自选名冲突可重试”；文件地图加入新类；已知锐边加入并发抢注与 Verify 钩子。
- `CHANGELOG.md`：行为变更说明。

## 10. 风险与已知限制

1. **自选名失去 HMAC 防抢注**：用户可以抢注喜欢的名字，这是产品要求带来的固有代价；文档明确。
2. **极小概率的同名竞态**：第 2 阶段校验到 AuthManager 建号之间仍有窗口；Verify 钩子保证失败而不是登进别人的账号。
3. **跨 wiki 同名首次建号**：全局账号创建可能失败，身份保持未绑定；下次登录需重新选名。
4. **AntiSpoof 拒绝后需要重新走微信登录**：该检查在 AuthManager 内部发生，无法回到用户名字段；错误信息会显示，用户重试即可。
5. **移动端样式**：表单使用核心登录页 OOUI；只做轻量样式，不做专门重设计。

## 11. 留给实现者的细节

- 具体的 i18n 文案（中文简体/繁体、qqq 文档）。
- 用户名输入框的 CSS 细节。
- 单元测试中 mock `UserNameUtils::isCreatable()` 的返回值组合。
- CI 的缓存与失败重试策略。
