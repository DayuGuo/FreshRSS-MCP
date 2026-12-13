# FreshRSS-MCP

[English](README.md) · 简体中文

在 ChatGPT、Claude、Grok、Codex、Cursor 或其他 MCP 客户端里阅读自己的 FreshRSS。你可以查看未读文章、搜索星标收藏，也可以阅读正文并获取原文链接。扩展沿用现有 FreshRSS 域名，阅读后会保留文章原有的已读状态。

## 在 VPS 上安装

需要可通过公网 HTTPS 访问的 FreshRSS 1.31.x、一个 FreshRSS 登录账号，以及启用 cURL 的 PHP 8.2 或更新版本。官方 Docker 镜像已包含所需的 PHP 环境。

```sh
git clone --branch v0.2.1 --depth 1 https://github.com/DayuGuo/FreshRSS-MCP.git
cd FreshRSS-MCP
```

按部署方式选择一条命令，把示例网址换成自己的 FreshRSS 基址。若装在 `/rss` 等子目录下，请保留子目录，去掉末尾的 `/i/`。

**官方 Docker 镜像** — 把 `freshrss` 换成容器名。

```sh
sh install-docker.sh freshrss https://rss.example.org
```

**普通 PHP 安装** — 把 `/var/www/FreshRSS` 换成实际安装目录。

```sh
php install.php --freshrss=/var/www/FreshRSS --url=https://rss.example.org
```

## 连接 ChatGPT

1. 管理员在 FreshRSS 的 **管理 → 身份验证** 中启用 API 访问，再到 **配置 → 扩展** 启用 **FreshRSSMCP**。
2. 在 FreshRSS 配置菜单打开 **连接 MCP**，点击 **检查连接**。通过后复制完整的 MCP 地址，包括问号及其后面的内容。
3. 在 ChatGPT 打开 **Plugins → + → Add custom MCP server**，名称填 `FreshRSS`，粘贴地址，选择 **OAuth**。如果提示选择客户端注册方式，选 **CIMD**，客户端 ID 和密钥留空。创建并安装插件后，点击连接，在 FreshRSS 登录并允许读取。[ChatGPT 接入说明与账号要求](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt)
4. 新开一个聊天，选择 `@FreshRSS`，试着问「列出我最近三篇未读文章，附上原文链接。」

## 连接其他客户端

使用同一个 MCP 地址。登录只有两种方式：公开客户端的客户元数据文档（CIMD）加 PKCE，或者个人访问令牌。没有动态客户注册，也没有客户端密钥。对话框里如果出现自动注册，不要选。

在 **连接 MCP** 页点击 **创建个人访问令牌**，页面会显示一次 `frmcp_…`，90 天后过期。不要把令牌粘贴到聊天里。在自己的终端里把它导出为环境变量 `FRESHRSS_MCP_TOKEN`。

**Claude（网页和桌面）。** 打开连接器目录，选择 **Add**，再选 **Add custom connector**。粘贴地址，登录方式选 **OAuth**，客户端选 **Claude’s OAuth client (CIMD)** 或 **Use Claude’s published identity**。然后连接，并在 FreshRSS 里允许读取。站点须是公网 HTTPS，端口为 443。

**Claude Code。**

```sh
claude mcp add --transport http --scope user freshrss 'MCP_URL'
claude mcp login freshrss
```

用这条登录时，不要再加 `Authorization` 头。

**Grok。** 打开 [grok.com/connectors](https://grok.com/connectors)，选择 **New Connector**，再选 **Custom**，粘贴地址。如果要填写令牌，用个人访问令牌。只能动态注册 OAuth 客户端的对话框连不上；改在 API 的远程 MCP 工具里把令牌填进 `authorization`。

**Codex。** `codex mcp add freshrss --url 'MCP_URL'` 会在 `~/.codex/config.toml` 写下 `[mcp_servers.freshrss]`。在这张表里加一行。右边是变量名，不是令牌。

```toml
bearer_token_env_var = "FRESHRSS_MCP_TOKEN"
```

**Cursor。** 在 `~/.cursor/mcp.json` 的 `mcpServers` 里加入下面这项，不要覆盖已有的服务器。Cursor 常见的 OAuth 会做动态注册，本服务不提供。

```json
"freshrss": {
  "url": "MCP_URL",
  "headers": { "Authorization": "Bearer ${env:FRESHRSS_MCP_TOKEN}" }
}
```

**其他客户端。** 向 MCP 地址 POST JSON-RPC（Streamable HTTP）。没有单独的 SSE 地址。用 CIMD 和 PKCE（`S256`，范围 `freshrss.read`）登录，或在 `Authorization: Bearer` 里带上个人访问令牌。

## 部署提示

- **复用现有域名。** 如果安装器显示的发现文档地址能返回 JSON，就无需改动反向代理。如果返回网页或 404，请把生成的 JSON 发布到该地址。即使 FreshRSS 装在 `/rss`，`/.well-known/` 也从域名根路径开始。PHP 安装时可用 `--web-root=/path/to/domain/document-root` 指定该域名的公开目录。
- **Docker 的网站根目录。** 安装器把发现文档写到容器内的 `/var/www/FreshRSS/p`。如果该域名的根目录是容器里的另一个路径，运行 `WEB_ROOT=/那个路径 sh install-docker.sh 容器名 https://rss.example.org`。
- **重建 Docker 容器。** 保留 `extensions` 和 `data` 数据卷。若未单独持久化发现文档，重建后再运行一次安装命令。
- **升级。** 在原项目目录依次运行 `git fetch origin tag v0.2.1` 和 `git switch --detach v0.2.1`，再执行原安装命令。安装器仍会清理 0.1.0 留下的临时目录。如果通过只读挂载提供发现文档，也要更新挂载源文件。
