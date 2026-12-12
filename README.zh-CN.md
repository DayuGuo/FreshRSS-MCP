# FreshRSS-MCP

[English](README.md) · 简体中文

在 ChatGPT、Claude、Grok、Codex、Cursor 或其他 MCP 客户端里阅读自己的 FreshRSS。你可以查看未读文章、搜索星标收藏，也可以阅读正文并获取原文链接。扩展沿用现有 FreshRSS 域名，阅读后会保留文章原有的已读状态。

## 让代理帮你安装

可以把安装交给一个代理。先下载一个文件，再把它放进代理的技能目录，或整份粘贴到对话里。

```sh
curl -fsSL -o SKILL.md https://raw.githubusercontent.com/DayuGuo/FreshRSS-MCP/v0.2.0/SKILL.md
```

- Claude Code：保存为 `~/.claude/skills/freshrss-mcp/SKILL.md`
- Codex：保存为 `~/.agents/skills/freshrss-mcp/SKILL.md`
- 其他聊天：打开文件，把全文粘贴进对话，并说「请按这份技能安装 FreshRSS-MCP 并完成连接。」

这个文件属于 `v0.2.0`。如果下载提示标签不存在，请等该版本发布后再安装。不要从 `main` 分支安装。

## 在 VPS 上安装

需要可通过公网 HTTPS 访问的 FreshRSS 1.31.x、一个 FreshRSS 登录账号，以及启用 cURL 的 PHP 8.2 或更新版本。官方 Docker 镜像已包含所需的 PHP 环境。

```sh
git clone --branch v0.2.0 --depth 1 https://github.com/DayuGuo/FreshRSS-MCP.git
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

Claude、Claude Code、Grok、Codex、Cursor 以及其他远程 MCP 客户端使用同一个地址。各客户端的步骤写在 `SKILL.md`。不会打开 FreshRSS 登录页的客户端，使用 **连接 MCP** 页面上的个人访问令牌。不要把令牌粘贴到聊天里。

## 部署提示

- **复用现有域名。** 如果安装器显示的发现文档地址能返回 JSON，就无需改动反向代理。如果返回网页或 404，请把生成的 JSON 发布到该地址。即使 FreshRSS 装在 `/rss`，`/.well-known/` 也从域名根路径开始。PHP 安装时可用 `--web-root=/path/to/domain/document-root` 指定该域名的公开目录。
- **Docker 的网站根目录。** 安装器把发现文档写到容器内的 `/var/www/FreshRSS/p`。如果该域名的根目录是容器里的另一个路径，运行 `WEB_ROOT=/那个路径 sh install-docker.sh 容器名 https://rss.example.org`。
- **重建 Docker 容器。** 保留 `extensions` 和 `data` 数据卷。若未单独持久化发现文档，重建后再运行一次安装命令。
- **升级。** 在原项目目录依次运行 `git fetch origin tag v0.2.0` 和 `git switch --detach v0.2.0`，再执行原安装命令。安装器仍会清理 0.1.0 留下的临时目录。如果通过只读挂载提供发现文档，也要更新挂载源文件。
