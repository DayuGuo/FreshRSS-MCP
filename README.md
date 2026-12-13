# FreshRSS-MCP

English · [简体中文](README.zh-CN.md)

Read your FreshRSS feeds from ChatGPT, Claude, Grok, Codex, Cursor, or another MCP client. Ask for unread articles, search your starred items, or open an article with its original link. The extension runs on your existing FreshRSS domain and preserves each article’s read status.

## Install on your VPS

You need FreshRSS 1.31.x at a public HTTPS address, a FreshRSS user account, and PHP 8.2+ with cURL (included in the official Docker image).

```sh
git clone --branch v0.2.1 --depth 1 https://github.com/DayuGuo/FreshRSS-MCP.git
cd FreshRSS-MCP
```

Choose one command. Replace the example URL with your FreshRSS base URL, including any subdirectory such as `/rss` but omitting the trailing `/i/`.

**Official Docker image** — replace `freshrss` with your container name.

```sh
sh install-docker.sh freshrss https://rss.example.org
```

**PHP installation** — use the path to your FreshRSS installation.

```sh
php install.php --freshrss=/var/www/FreshRSS --url=https://rss.example.org
```

## Connect to ChatGPT

1. In FreshRSS, have an administrator enable API access under **Administration → Authentication** and enable **FreshRSSMCP** under **Configuration → Extensions**.
2. In the FreshRSS settings menu, open **Connect MCP**. Select **Check connection**, then copy the full MCP URL, including the query string.
3. In ChatGPT, open **Plugins → + → Add custom MCP server**. Name it `FreshRSS`, paste the URL and choose **OAuth**. If asked, select **CIMD** and leave the client ID and secret blank. Create and install the plugin, then connect and approve read access in FreshRSS. [ChatGPT setup and account requirements](https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt)
4. In a new chat, select `@FreshRSS` and ask “List my three newest unread articles with their original links.”

## Connect other clients

Use the same MCP URL. Two ways to sign in, and no others: OAuth as a public client with a Client ID Metadata Document (CIMD) and PKCE, or a personal access token. There is no dynamic client registration and no client secret. If a dialog offers automatic registration, do not choose it.

On **Connect MCP**, **Create a personal access token** shows `frmcp_…` once. It expires after 90 days. Do not paste it into chat. Export it as `FRESHRSS_MCP_TOKEN` in your own terminal.

**Claude (web and Desktop).** In the Connectors directory, choose **Add**, then **Add custom connector**. Paste the URL, choose **OAuth**, and for the client choose **Claude’s OAuth client (CIMD)** or **Use Claude’s published identity**. Connect and approve reading in FreshRSS. The site must be public HTTPS on port 443.

**Claude Code.**

```sh
claude mcp add --transport http --scope user freshrss 'MCP_URL'
claude mcp login freshrss
```

Do not pass an `Authorization` header together with this login.

**Grok.** At [grok.com/connectors](https://grok.com/connectors), choose **New Connector**, then **Custom**, and paste the URL. If it asks for a token, use the personal access token. A dialog that can only register an OAuth client dynamically will not connect; pass the token as `authorization` on the API remote MCP tool instead.

**Codex.** `codex mcp add freshrss --url 'MCP_URL'` writes `[mcp_servers.freshrss]` in `~/.codex/config.toml`. Add one line under that table. The value is the variable name, not the token.

```toml
bearer_token_env_var = "FRESHRSS_MCP_TOKEN"
```

**Cursor.** Add this inside `mcpServers` in `~/.cursor/mcp.json`. Do not replace other servers. Cursor’s usual OAuth expects dynamic registration, which this server does not offer.

```json
"freshrss": {
  "url": "MCP_URL",
  "headers": { "Authorization": "Bearer ${env:FRESHRSS_MCP_TOKEN}" }
}
```

**Other clients.** POST JSON-RPC to the MCP URL (Streamable HTTP). There is no separate SSE endpoint. Sign in with CIMD and PKCE (`S256`, scope `freshrss.read`), or send `Authorization: Bearer` and the personal token.

## Deployment notes

- **Existing domain.** If the discovery URL printed by the installer returns JSON, your proxy already serves it. If it returns HTML or a 404, publish the generated file at that exact URL. The `/.well-known/` path starts at the domain root even when FreshRSS lives under `/rss`. For PHP installations, use `--web-root=/path/to/domain/document-root` to write it there.
- **Docker document root.** The installer writes the discovery file under `/var/www/FreshRSS/p` inside the container. If the public hostname root is a different directory in that container, run `WEB_ROOT=/that/path sh install-docker.sh CONTAINER https://rss.example.org`.
- **Docker rebuilds.** Keep the `extensions` and `data` volumes. After recreating the container, rerun the installer unless you also persisted the discovery file.
- **Upgrading.** In your clone, run `git fetch origin tag v0.2.1`, then `git switch --detach v0.2.1` and repeat your install command. The installer still removes leftovers from 0.1.0. If the discovery file is mounted read-only, update its source as well.
