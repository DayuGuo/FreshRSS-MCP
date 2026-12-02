# FreshRSS-MCP

[English](README.md) · 简体中文

在 ChatGPT 网页版阅读自己的 FreshRSS。你可以查看未读文章、搜索星标收藏，也可以阅读正文并获取原文链接。扩展沿用现有 FreshRSS 域名，阅读后会保留文章原有的已读状态。

## 在 VPS 上安装

需要可通过公网 HTTPS 访问的 FreshRSS 1.31.x、一个 FreshRSS 登录账号，以及启用 cURL 的 PHP 8.2 或更新版本。官方 Docker 镜像已包含所需的 PHP 环境。

```sh
git clone --branch v0.1.1 --depth 1 https://github.com/DayuGuo/FreshRSS-MCP.git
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
2. 在 FreshRSS 配置菜单打开 **连接 ChatGPT**，点击 **检查连接**。通过后复制完整的 MCP 地址，包括问号及其后面的内容。
3. 在 ChatGPT 打开 **Plugins → + → Add custom MCP server**，名称填 `FreshRSS`，粘贴地址，选择 **OAuth**。如果提示选择客户端注册方式，选 **CIMD**，客户端 ID 和密钥留空。创建并安装插件后，点击连接，在 FreshRSS 登录并允许读取。[ChatGPT 接入说明与账号要求](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt)
4. 新开一个聊天，选择 `@FreshRSS`，试着问「列出我最近三篇未读文章，附上原文链接。」

## 部署提示

- **复用现有域名。** 如果安装器显示的发现文档地址能返回 JSON，就无需改动反向代理。如果返回网页或 404，请把生成的 JSON 发布到该地址。即使 FreshRSS 装在 `/rss`，`/.well-known/` 也从域名根路径开始。PHP 安装时可用 `--web-root=/path/to/domain/document-root` 指定该域名的公开目录。
- **重建 Docker 容器。** 保留 `extensions` 和 `data` 数据卷。若未单独持久化发现文档，重建后再运行一次安装命令。
- **从 v0.1.0 升级。** 在原项目目录依次运行 `git fetch origin tag v0.1.1` 和 `git switch --detach v0.1.1`，再执行原安装命令。如果通过只读挂载提供发现文档，也要更新挂载源文件。
