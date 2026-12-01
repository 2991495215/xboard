# Google 登录

后台入口：系统管理 → 第三方授权。默认关闭。

1. 在 Google Cloud 创建专用的 **Web application** OAuth 客户端。测试环境使用另一个客户端。
2. 在服务端设置 `GOOGLE_LOGIN_ORIGINS`、`GOOGLE_LOGIN_CLIENT_ID` 和 `GOOGLE_LOGIN_CLIENT_SECRET`。多个 HTTPS 入口用英文逗号分隔，不加路径或末尾斜杠。旧的 `GOOGLE_LOGIN_ORIGIN` 可以继续用于单域名环境。
3. 在同一个 Google Web 客户端登记后台列表显示的所有回调地址。每个入口使用自己的 `/api/v1/passport/google/callback`。关闭各入口回调路径的 CDN 缓存，并让访问日志省略回调的查询参数。
4. 部署 XBoard 及配套 EZ_THEME 构建，运行数据库迁移。在隔离环境确认真实绑定、登录、已绑定账号解绑和密码登录，然后在后台开启。

Google 登录只显示在配置的入口，授权后回到发起域名。用户绑定一次即可在各入口独立登录。开启服务端设置 google_enrollment_enabled 后，首次登录可创建本站账户；邮箱已注册的普通用户需先验证原密码。管理员和员工只能用现有登录方式。

首次开户沿用原注册服务的开关、邀请码、邮件限制、人机验证和 IP 限额。当前自动开户支持 Turnstile；配置其他验证码时使用原注册页面。Google 能证明归属的已验证 Gmail 或 Workspace 邮箱免本站邮件验证码；外部邮箱需要验证。自动创建账户使用随机密码，用户可通过找回密码设置本站密码。

关闭开关会停止新的 Google 登录和绑定，并保留已有绑定。用户仍可以解绑。解绑会撤销这个账号通过 Google 签发的本站会话，保留密码登录会话。服务端不持久保存 Google ID token、访问令牌或刷新令牌。

回归验证：使用隔离 SQLite 与缓存运行 `tests/GoogleAuthorizationSmoke.php`。后台浏览器验证使用 `tests/admin-google-authorization.mjs`，传入用 `admin-patch.php apply` 生成的临时静态目录。EZ_THEME 的生产包浏览器回归包含授权的 UI 模拟流程。

联调时使用同样的隔离 SQLite 环境运行 `node tests/google-authorization-browser.mjs <admin-dist> <theme-dist> php tests/GoogleAuthorizationSmoke.php --browser`。浏览器加载两套真实构建，并访问同一个本地 PHP 测试进程。Google 授权页及签发的身份是测试替身。
