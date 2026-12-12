> 现行安装与连接步骤在仓库根目录的 [SKILL.md](SKILL.md)。下文是 2026-12-02 的设计草案；其中只写 ChatGPT 的安装界面已被 SKILL.md 取代。

# FreshRSS MCP for ChatGPT 网页版

设计草案 · 2026-12-02

0.1.0 的实际安装步骤和验证记录见 [README](README.md)。首版通过站点原有 `api/misc.php?ext=FreshRSSMCP` 入口接收请求，安装器发布 RFC 8414 静态发现文档。为支持自包含的 PHP 安装包，首版实现了面向 ChatGPT 的 OAuth 子集。以下保留初始设计与验收目标。

## 使用体验

首版做成 FreshRSS 的 PHP 系统扩展。管理员在现有 VPS 安装一次，读者用自己的 FreshRSS 账号授权。完成连接后，在 ChatGPT 里说「把今天未读的文章按主题整理，每条给我原文链接」，就能读到自己订阅的内容。

### 管理员安装一次

1. 从项目 Releases 下载打包好的扩展，依赖已包含在内。普通 PHP 安装将扩展目录放入 FreshRSS 的第三方扩展目录。官方 Docker 安装将同一个目录放入持久化的扩展卷。安装页按这两种情况各给一个可复制的安装示例。自定义扩展目录和 Compose 服务名按实际值填写。
2. 在 FreshRSS「配置 → 扩展」启用 **ChatGPT 阅读助手**。设置页自动识别站点的公开地址和安装子路径，供管理员核对。如果实例关闭了 API，页面给出对应设置入口，说明启用后对现有实例的影响。
3. 点击 **检查连接**。通过后页面显示 **复制 MCP 地址**，例如 `https://rss.example.org/api/misc.php/ChatGPTReader`。站点安装在 `/rss/` 时，生成的地址自动包含这个前缀。如果现有 Web 服务器未发布 OAuth 发现文档，向导显示本实例所需的精确路径和配置片段。管理员应用后，在原页面重试。

### 每位读者连接一次

1. 在有权添加自定义 MCP 的 ChatGPT 网页账号中，打开 **Plugins → + → Add custom MCP server**，名称填 FreshRSS，粘贴扩展给出的地址，选择 OAuth。扩展使用 ChatGPT 发布的客户端身份，客户端 ID、密钥均免填。
2. 按 ChatGPT 提示创建、安装并连接。浏览器回到自己的 FreshRSS。已有有效登录会话时直接显示授权页，否则先登录。授权页明确写出站点、账号和「允许 ChatGPT 读取订阅、分类和文章」，由本人确认。
3. 回到聊天，发送 **列出我最近三篇未读文章，附来源和原文链接**。工具调用返回真实数据，扩展才记录首次读取成功。未读为零时显示真实空结果，并可改查最近三篇已收录文章。个人设置提供撤销授权入口。

界面词可能随 ChatGPT 更新。工作区权限由 ChatGPT 管理。整个流程无需 OpenAI API Key，也无需把 FreshRSS 密码或 API 密码填进 ChatGPT。[ChatGPT 官方接入说明](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt) · [OpenAI 授权文档](https://developers.openai.com/plugins/build/auth)

## 首版功能

首版只读。摘要和问答由用户正在使用的 ChatGPT 完成。VPS 负责按条件找到文章，并返回 FreshRSS 实际保存的内容。

| 用户想做什么 | MCP 工具 | 返回内容 |
|---|---|---|
| 看订了哪些源，哪些还有未读 | `list_feeds` | 分类、订阅名、订阅 ID 和未读数 |
| 找今天的未读、最近的收藏，或查一个关键词 | `search` | 按当前用户、分类、订阅源、时间、已读或星标状态筛选，有关键词时使用 FreshRSS 搜索。返回文章 ID、标题、来源、日期、短摘录、原文链接和下一页游标 |
| 读一篇或比较几篇文章 | `fetch` | 按文章 ID 读取当前账号已保存的正文及原文链接。有内容上限，返回截断标记。源只提供摘要时，如实返回现有文字 |

按需读取，翻页有上限。读取正文保留文章原有的已读或未读状态。遇到无结果、账号失效、文章已过保留期等情况，给出可区分的结果。日期范围明确使用的时区及时间字段，避免把「今天收录」和「今天发表」混为一谈。返回正文前清理 HTML；仅传递形成答案所需的数据和文章出处。

## 服务怎样工作

```text
ChatGPT 网页 ── HTTPS / MCP ──→ VPS 上的 FreshRSS 扩展 ──→ 当前用户的订阅与文章
用户浏览器 ── 登录并同意 ─────→ 同一站点的 FreshRSS 授权页
```

- **复用 FreshRSS。** 系统扩展从官方扩展 API 入口接收 MCP 请求，通过扩展控制器显示登录后的授权页。每次工具调用从有效授权确定 FreshRSS 用户，再在该用户上下文执行查询。客户端提供的文章 ID 仍须通过用户范围校验。支持多位读者各自连接；关闭公共阅读模式或开启匿名阅读都不改变此权限边界。[扩展入口源码](https://github.com/FreshRSS/FreshRSS/blob/1.31.0/p/api/misc.php) · [扩展开发文档](https://freshrss.github.io/FreshRSS/en/developers/03_Backend/05_Extensions.html)
- **连接 ChatGPT。** 使用 Streamable HTTP 和 OAuth 授权码流程，采用 PKCE S256、客户端身份元数据（CIMD）和精确回调校验。授权响应按 RFC 9207 返回签发者，访问令牌绑定本站 MCP 地址、用户和只读权限。支持刷新及撤销。由经过维护的协议库处理授权和令牌流程，安装包预装依赖。[OpenAI 授权文档](https://developers.openai.com/plugins/build/auth)
- **发布发现文档。** 在未授权响应中通告资源元数据地址。为本站扩展分配专用 issuer，按标准发布授权服务器元数据。安装器优先复用现有站点能够提供的标准路径，无法直达时生成仅针对该路径的 Web 服务器配置。站点使用子目录时按完整公网地址生成。保留现有域名的其他 OAuth 服务和证书验证路径。能否省略代理改动，以目标环境和 ChatGPT 实际握手为准。[MCP 授权规范](https://modelcontextprotocol.io/specification/latest/basic/authorization) · [FreshRSS 推荐的 Web 服务器配置](https://freshrss.github.io/FreshRSS/en/admins/10_ServerConfig.html)
- **持久化授权。** 授权状态、令牌摘要和安装密钥保存在 Web 根目录以外、仅服务可读写的持久化数据目录，按账号隔离。使用事务保证授权码单次兑换和刷新令牌轮换。升级只替换扩展代码，Docker 重建复用数据卷。日志仅记录成功时间和故障类别，便于区分连接问题和数据问题。

## 首版范围与验证

先面向 FreshRSS 1.31.x 的官方 Docker 镜像和普通 PHP 安装，在已有公网 HTTPS 的站点上验证。用户已能管理其 FreshRSS 实例。若现有 FreshRSS 仅限内网或整站受额外代理登录保护，需要单独规划可供 ChatGPT 访问的受保护入口。社区扩展已证明可在站内列订阅、查未读和检索文章；ChatGPT 网页端的 OAuth 连接仍需在本项目验证。[FreshRSS 扩展安装文档](https://freshrss.github.io/FreshRSS/en/admins/15_extensions.html) · [社区 PHP 扩展](https://github.com/samteezy/freshrss-mcp-extension)

| 验收场景 | 通过条件 |
|---|---|
| 第一次安装 | 在 Docker 和普通 PHP 各从干净环境走通；覆盖域名根路径和子目录。若必须加代理规则，向导准确给出所缺规则，重试成功 |
| ChatGPT 网页连接 | 真实账号粘贴地址，首次登录同意后能列出并读到一篇与 FreshRSS 页面一致的文章；显示原文链接，未读状态保留 |
| 长期使用 | 访问令牌过期后能刷新；VPS 或容器重启、扩展升级后同一连接仍可读取 |
| 用户隔离与撤销 | 两个 FreshRSS 用户各自只读取自己的文章；匿名访问、跨用户文章 ID、撤销后的访问和刷新均被拒绝 |
| 故障提示 | 能区分 API 未启用、HTTPS 或子路径配置错误、OAuth 发现失败、用户尚未授权，以及账号确实没有未读文章 |

只有在目标站点不允许安装扩展时，才考虑第二种发布形态：同 VPS 运行独立服务，通过 FreshRSS 的 Google Reader 兼容 API 访问数据。它需要额外配置 FreshRSS API 凭据和公网路由，首版集中维护原生扩展这一条安装路径。[FreshRSS 客户端 API](https://freshrss.github.io/FreshRSS/en/users/06_Mobile_access.html)
