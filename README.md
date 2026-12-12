# FreshRSS-MCP

English · [简体中文](README.zh-CN.md)

Read your FreshRSS feeds from ChatGPT, Claude, Grok, Codex, Cursor, or another MCP client. Ask for unread articles, search your starred items, or open an article with its original link. The extension runs on your existing FreshRSS domain and preserves each article’s read status.

## Install with an agent

An agent can walk through the install with you. Download one file, then give it to the agent as a skill or paste it into the chat.

```sh
curl -fsSL -o SKILL.md https://raw.githubusercontent.com/DayuGuo/FreshRSS-MCP/v0.2.0/SKILL.md
```

- Claude Code: save it as `~/.claude/skills/freshrss-mcp/SKILL.md`
- Codex: save it as `~/.agents/skills/freshrss-mcp/SKILL.md`
- Any other chat: open the file, paste the whole thing into the conversation, and say “Follow this skill to install FreshRSS-MCP and connect it.”

That file is release `v0.2.0`. If the download says the tag does not exist, wait until the release is published. Do not install from the `main` branch.

## Install on your VPS

You need FreshRSS 1.31.x at a public HTTPS address, a FreshRSS user account, and PHP 8.2+ with cURL (included in the official Docker image).

```sh
git clone --branch v0.2.0 --depth 1 https://github.com/DayuGuo/FreshRSS-MCP.git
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

Claude, Claude Code, Grok, Codex, Cursor, and other remote MCP clients use this same address. The steps for each one are in `SKILL.md`. An agent that does not open the FreshRSS sign-in page uses a personal access token from the **Connect MCP** page. Do not paste that token into chat.

## Deployment notes

- **Existing domain.** If the discovery URL printed by the installer returns JSON, your proxy already serves it. If it returns HTML or a 404, publish the generated file at that exact URL. The `/.well-known/` path starts at the domain root even when FreshRSS lives under `/rss`. For PHP installations, use `--web-root=/path/to/domain/document-root` to write it there.
- **Docker document root.** The installer writes the discovery file under `/var/www/FreshRSS/p` inside the container. If the public hostname root is a different directory in that container, run `WEB_ROOT=/that/path sh install-docker.sh CONTAINER https://rss.example.org`.
- **Docker rebuilds.** Keep the `extensions` and `data` volumes. After recreating the container, rerun the installer unless you also persisted the discovery file.
- **Upgrading.** In your clone, run `git fetch origin tag v0.2.0`, then `git switch --detach v0.2.0` and repeat your install command. The installer still removes leftovers from 0.1.0. If the discovery file is mounted read-only, update its source as well.
