# FreshRSS-MCP

在 ChatGPT 网页版读取自己的 FreshRSS 未读文章、收藏和订阅。扩展安装在已有 FreshRSS 里，使用本站 HTTPS 域名和登录账号。ChatGPT 按需读取，打开一篇文章会保留它原来的已读状态。

## 在 VPS 安装

需要 FreshRSS 1.31.x、PHP 8.2+ 和一个 ChatGPT 可以访问的 HTTPS 站点。使用官方 Docker 镜像时，容器内已经有 PHP。实例需使用具名账号登录，并允许 API 访问。

```sh
git clone --branch v0.1.1 --depth 1 https://github.com/DayuGuo/FreshRSS-MCP.git
cd FreshRSS-MCP
```

**官方 Docker 镜像**：把 `freshrss` 换成容器名，把示例网址换成平时打开 FreshRSS 的公开基址。保留安装子目录，去掉末尾的 `/i/`。

```sh
sh install-docker.sh freshrss https://rss.example.org
```

**普通 PHP 安装**：用有权限写入扩展目录和公开发现文件的账户运行。

```sh
php install.php --freshrss=/var/www/FreshRSS --url=https://rss.example.org
```

如果 FreshRSS 在 `https://example.org/rss`，且同域名的根目录由其他应用提供，指定**整个域名的公开文档根目录**。安装器只写本站扩展专用的 JSON 路径。这种部署的 FreshRSS 静态目录和域名根目录可能位于不同容器，参见下文。

```sh
php install.php --freshrss=/var/www/FreshRSS --url=https://example.org/rss --web-root=/var/www/example.org/public
```

## 在 ChatGPT 连接

1. FreshRSS 管理员打开 **管理 → 身份验证**，启用 API 访问，再到 **配置 → 扩展** 启用系统扩展 **FreshRSSMCP**。无需创建个人 API 密码。
2. 在 FreshRSS 的配置菜单中打开 **连接 ChatGPT**，点击 **检查连接**。通过后复制该页面给出的完整 MCP 地址，包括问号后面的内容。
3. 在支持自定义 MCP 的 ChatGPT 网页账号打开 **Plugins → + → Add custom MCP server**。名称填 `FreshRSS`，粘贴 MCP 地址，选择 **OAuth**；如出现客户端注册方式，选择 **CIMD**，保持客户端 ID 和密钥为空。创建并安装后点击连接，在自己的 FreshRSS 页面登录并允许只读访问。[ChatGPT 官方接入说明](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt)
4. 在聊天里选用 FreshRSS 并发送 **「列出我最近三篇未读文章，附来源和原文链接。」** 如果未读数为零，可以问「列出最近收录的三篇」。撤销连接可在 FreshRSS 的 **连接 ChatGPT** 页面完成。

## 现有域名和反向代理

安装器把扩展放进 FreshRSS 的第三方扩展目录，并将一份**只含公开端点地址和协议能力**的 OAuth 发现文档放进域名的公开目录。例如：

| FreshRSS 公开基址 | 需要公开访问的发现路径 |
|---|---|
| `https://rss.example.org` | `/.well-known/oauth-authorization-server/freshrss-mcp.json` |
| `https://example.org/rss` | `/.well-known/oauth-authorization-server/rss/freshrss-mcp.json` |

如果已有代理把这些请求转给 FreshRSS 的 Web 服务器，或者域名根目录直接提供安装器生成的文件，**无需修改反向代理**。域名根路径和 `/rss/` 子路径均已在真实 FreshRSS 1.31.0 的隔离环境跑通。后者使用安装前就已启用的通用 HTTPS 反向代理，验证过程中保持配置不变。

如果「检查连接」停在 `.well-known` 的地址，先在浏览器打开它。应显示含 `issuer` 的 JSON。若显示 HTML、404 或外层登录页，通常是域名根路径由另一个站点处理，或代理屏蔽了点目录。将安装器生成的 JSON 放到实际提供该 URL 的公开目录即可；如果必须由代理分流，只转发上表中本站对应的那个路径。FreshRSS 的 `data` 目录包含私有数据，应保持在公开文档根目录之外。[OAuth 发现与授权](https://developers.openai.com/plugins/build/auth)

**Docker 更新。** 扩展和授权分别保存在 FreshRSS 的 `extensions` 和 `data` 持久卷。默认镜像的 `p/.well-known` 位于容器可写层，重启时保留，删除并重建容器后需再运行同一条安装命令以恢复公开 JSON。也可以将这一份 JSON 单独持久挂载到安装器显示的位置。已有授权保留在原数据卷，并绑定原来的公开基址。

**从 v0.1.0 升级。** 在原项目目录运行以下两行，再执行原来的 Docker 或 PHP 安装命令。安装器会识别旧版生成的发现文档，更新其中的授权地址。如果你将发现文件单独以只读方式挂载，请同步更新挂载源。更换公开基址后，请在 ChatGPT 中使用新地址重新连接。

```sh
git fetch origin tag v0.1.1
git switch --detach v0.1.1
```

## 可以读取什么

| 工具 | 用途 |
|---|---|
| `list_feeds` | 列出自己的订阅、分类和每个订阅的未读数。 |
| `search` | 按关键词、订阅、分类、星标、未读状态和收录时间筛选，按收录时间倒序分页，附原文链接。 |
| `fetch` | 读取一篇 FreshRSS 已保存的内容。Feed 只提供摘要时返回摘要。正文超过长度上限会明确标记。 |

## 实现和验证范围

扩展使用 Streamable HTTP、OAuth 授权码和 PKCE S256，识别 ChatGPT 官方公布的客户端身份。MCP 支持 `2025-11-25` 和 `2025-06-18` 的 `initialize` 握手。OAuth 是面向这个只读客户端的 PHP 实现。访问令牌有效期为一小时。授权可撤销，刷新令牌按次轮换，私有状态保存在 FreshRSS 数据目录中。

集成测试安装实际 FreshRSS，用两个隔离账号验证网页登录、同意、OAuth 回调和令牌交换、读取未读正文、跨账号隔离及撤销。测试客户端接收 ChatGPT 回调参数而不把测试授权码发送给 ChatGPT；**在自己的站点完成第 4 步，才算验收真实 ChatGPT 网页客户端**。Docker 测试及运行结果见 [GitHub Actions](https://github.com/DayuGuo/FreshRSS-MCP/actions/workflows/integration.yml)。

```sh
php tests/oauth.php
python3 tests/installer.py
python3 tests/docker_integration.py
```
