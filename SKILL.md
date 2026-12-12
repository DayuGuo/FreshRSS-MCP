---
name: freshrss-mcp
description: Install the FreshRSS-MCP extension on a FreshRSS site the user already runs, then connect that remote MCP server to ChatGPT, Claude, Claude Code, Grok, Codex, Cursor, or another agent. Use when the user wants an agent to read their FreshRSS subscriptions or unread articles, or asks to install or configure FreshRSS-MCP.
---

# Install FreshRSS-MCP and connect an agent

Speak to the user in their language. If they write Chinese, use 简体中文.

This file is the whole procedure. Follow it even when an older README paragraph or `DESIGN.md` still mentions only ChatGPT. Do the steps in order. Stop when a check fails and fix that failure before continuing.

FreshRSS-MCP is a system extension installed into an existing FreshRSS site. It is not a standalone server and it is not a Cloudflare app. It answers MCP on the site’s existing HTTPS address and reads that user’s subscriptions and articles without changing their read state.

## Rules for secrets

Never ask the user to paste a FreshRSS password, API password, OAuth code, refresh token, or personal access token into this chat. Never put one of those values in a command you run, a commit, a log, a screenshot, or a file inside a git checkout.

The installer prints public URLs. Those are safe to paste back. A token is not.

A personal access token is created in the FreshRSS page **Connect MCP** (简体中文界面是 **连接 MCP**) and shown once. The user copies it from that page into their own password manager or into a prompt on their own computer. You do not need to see it.

When a client config needs the token:

- If the user can type into their own terminal, they should run the block below there. Run it yourself only when that terminal does not record hidden input. A tool that captures the session anyway must not be used for this step.

  ```sh
  read -rs FRESHRSS_MCP_TOKEN
  echo
  umask 077
  mkdir -p "$HOME/.config"
  printf '%s' "$FRESHRSS_MCP_TOKEN" > "$HOME/.config/freshrss-mcp-token"
  unset FRESHRSS_MCP_TOKEN
  chmod 600 "$HOME/.config/freshrss-mcp-token"
  ```

  Later shells can load it with `export FRESHRSS_MCP_TOKEN="$(cat "$HOME/.config/freshrss-mcp-token")"`. Confirm with `test -n "$FRESHRSS_MCP_TOKEN" && echo set`. Do not `echo` the variable.

- If you cannot run commands there, give the user the exact commands with the placeholder `$FRESHRSS_MCP_TOKEN` and tell them to run those commands in their own terminal.

The FreshRSS server and the computer that runs the agent are often different machines. Installing the extension uses the server. Writing `~/.codex/config.toml`, `~/.cursor/mcp.json`, or `claude mcp add` uses the user’s computer. Do not confuse the two.

## Two ways to run each command

**You have a shell on that machine.** Run the command yourself. Show the user the public output (paths, HTTP status, JSON). Do not print secrets.

**You do not.** Print the exact command with their real container name, paths, and URL already substituted. Ask them to run it and paste back only the public output. Wait for that output before the next step.

Decide this at the start. `docker ps` or a readable FreshRSS directory means you are on the server, or can reach it. A cloud chat that cannot see their host is the second case. Say which case you are in.

## 0. Pin this release

Install only git tag `v0.2.0` of `https://github.com/DayuGuo/FreshRSS-MCP`.

```sh
git clone --branch v0.2.0 --depth 1 https://github.com/DayuGuo/FreshRSS-MCP.git
cd FreshRSS-MCP
git rev-parse --short HEAD
git status --short
```

`git status --short` must be empty. If the clone fails because tag `v0.2.0` does not exist, stop. Tell the user the maintainer still has to publish that tag. Do not clone `main` or another branch, and do not invent a newer tag.

## 1. Check prerequisites

Collect these facts first. If any required item is missing, stop and say what to change.

| Need | How to check | Required |
|---|---|---|
| FreshRSS 1.31 or newer | About page, or `php -r 'require "/var/www/FreshRSS/constants.php"; echo FRESHRSS_VERSION, "\n";'` (Docker: `docker exec CONTAINER php -r 'require "/var/www/FreshRSS/constants.php"; echo FRESHRSS_VERSION, "\n";'`) | Yes |
| Public HTTPS URL | The address the user already opens in a browser. Include a subdirectory such as `/rss`. Omit a trailing `/i/`. Scheme must be `https` | Yes |
| TCP port 443 | Claude, ChatGPT, and Grok call the site from the public internet and Claude refuses any port other than 443 | Yes for those clients |
| Trusted certificate | A public CA. A self-signed or private CA fails those clients | Yes for those clients |
| PHP 8.2 or newer, with curl | On a PHP install: `php -r 'echo PHP_VERSION, " ", (extension_loaded("curl") ? "curl" : "no-curl"), "\n";'` For Docker, run that same command with `docker exec CONTAINER`. The host itself does not need PHP. The official image already has it | Yes |
| A shell that can run `php install.php` | SSH, a hosting terminal, or Docker on the host. FTP or a file manager alone cannot finish install | Yes |
| A named FreshRSS account | Anonymous or “no login” mode cannot authorize | Yes |
| Outbound HTTPS from the server | The server must fetch client metadata such as `https://chatgpt.com/oauth/client.json` during OAuth. Personal tokens still work if outbound HTTPS is blocked | Only for OAuth |
| An administrator | Someone who can open Administration and Configuration | Yes |

Ask how FreshRSS is installed:

- **Official Docker image** (`linuxserver` and other images are not this script’s default path). You need the container name (`docker ps`) and the public base URL.
- **PHP on a server you control.** You need the FreshRSS directory (the one that contains `p/api/misc.php` and `constants.php`) and, if FreshRSS is not the hostname root, the hostname’s document root.
- **Shared hosting.** Supported only when the host lets you run `php install.php` against that directory and the installer can write the extension directory and the document root. If the user has only FTP or a file manager, stop. Copying the extension folder by hand does not write `site.json` or the OAuth discovery file, so the extension cannot start.

Also ask which agent they want to connect. If they pasted this file into that agent, the answer is this chat’s product.

FreshRSS that is only on a private network, or that sits behind a second login wall, can still be used by an agent on that same network. ChatGPT, Claude, and the Grok website cannot reach it.

## 2. Install the extension

Run this from the `FreshRSS-MCP` directory created above. Replace the example URL with the user’s base URL.

### Official Docker image

```sh
sh install-docker.sh CONTAINER https://rss.example.org
```

`CONTAINER` is the name from `docker ps`, not the image name. The script copies this release into the container and runs its PHP.

If the public hostname’s document root inside the container is not `/var/www/FreshRSS/p`, set it:

```sh
WEB_ROOT=/path/inside/container sh install-docker.sh CONTAINER https://rss.example.org
```

A reverse proxy that serves `/.well-known/` from a different container or host is the bare-server case below: the discovery file has to be published on that hostname root, not only inside the FreshRSS container.

### PHP on the server

```sh
php install.php --freshrss=/var/www/FreshRSS --url=https://rss.example.org
```

When FreshRSS lives under a prefix, keep the prefix in `--url` and set `--web-root` to the hostname’s document root. `/.well-known/` always starts at the hostname, even when the site is `/rss`:

```sh
php install.php --freshrss=/var/www/FreshRSS --url=https://example.org/rss --web-root=/var/www/html
```

Omit `--url` only when FreshRSS already has `base_url` in its system config and that value is the public HTTPS address.

### After the installer

Keep the three lines it prints:

- `OAuth discovery file:` a filesystem path
- `Public discovery URL:` an `https://…/.well-known/oauth-authorization-server…` URL
- `MCP URL:` an `https://…/api/misc.php?ext=FreshRSSMCP` URL

The MCP URL includes `?ext=FreshRSSMCP`. Clients must use that exact string. Do not drop the query, and do not add `/i/` back onto the base URL.

If the installer exits non-zero, show the user its error and stop. Do not keep going with a half-written extension.

## 3. Turn it on in FreshRSS

The user does this in a browser, while logged in as an administrator. Tell them the clicks; do not ask for their password.

1. **Administration → Authentication** (简体中文：**管理 → 身份验证**). Enable API access, the same option mobile apps use. Save.
2. **Configuration → Extensions** (简体中文：**配置 → 扩展**). Enable the system extension **FreshRSSMCP**. Save or refresh if the list was open before install.
3. Open the settings menu (the same menu as display and reading options, not Administration). Choose **Connect MCP** (简体中文：**连接 MCP**). Click **Check connection** / **检查连接**. It should report that this browser reached the protected endpoint and both discovery documents.

If the extension is missing, the installer did not write into the extension directory FreshRSS is using. On Docker, that directory must be the persisted `extensions` volume. Fix the path and run the installer again before continuing.

If **Check connection** fails, do not reinstall yet. Run the curls in the next section and fix the address they name. A missing discovery document looks like a failed check even when the extension itself is installed.

## 4. Verify from the network

Set `MCP_URL` and `DISCOVERY_URL` to the two URLs the installer printed. Run this from a machine that uses the public internet, not only from inside the container. No `Authorization` header.

```sh
curl -sS -D - -o /tmp/freshrss-mcp-init.txt --max-redirs 0 \
  -X POST \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  --data '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"setup-check","version":"0"}}}' \
  "$MCP_URL"
```

Success here is **HTTP 401**, with a `WWW-Authenticate` header that contains `resource_metadata=` and `freshrss.read`. A 200 without that header means the extension is not the thing answering this URL. A certificate error, a timeout, or an HTML login page means the proxy or firewall is in the way.

Copy the `resource_metadata` URL out of that header and fetch it, then fetch the discovery URL:

```sh
curl -fsS --max-redirs 0 "$RESOURCE_METADATA_URL"
curl -fsS --max-redirs 0 "$DISCOVERY_URL"
```

Both bodies must be JSON, not HTML.

- The resource document’s `resource` field must equal `MCP_URL` exactly.
- Its `authorization_servers` must include the issuer printed at install (the base URL plus `/freshrss-mcp.json`).
- The discovery document’s `issuer` must be that same issuer.
- It must include `"client_id_metadata_document_supported": true` and `"none"` inside `token_endpoint_auth_methods_supported`.
- It must list `authorization_endpoint`, `token_endpoint`, and `code_challenge_methods_supported` containing `S256`.
- It must **not** list a `registration_endpoint`. This server does not implement dynamic client registration.

If the discovery URL returns 404 or the FreshRSS HTML page, the file exists at the filesystem path the installer printed, but the hostname is not serving it. Publish that file at the public discovery URL. For a PHP install, rerun with the correct `--web-root`. For Docker, rerun with `WEB_ROOT` when the document root is inside the container; otherwise copy the file to the proxy that owns the hostname root. Then run the curls again.

If the server can curl itself but the user’s laptop cannot, the site is not actually public. Say so. Hairpin NAT can also make the server fail to curl its own public name; a success from the user’s laptop is the one that counts for ChatGPT, Claude, and Grok.

Delete `/tmp/freshrss-mcp-init.txt` when you are done. It should only contain the JSON error `unauthorized`.

## 5. Choose how the agent signs in

Two methods, both read-only:

- **OAuth.** The user signs in to FreshRSS in a browser and clicks **Allow reading**. The extension accepts a public client that proves itself with PKCE and a Client ID Metadata Document (an `https://` URL). There is no client secret and no dynamic registration endpoint. Use this for ChatGPT, Claude on the web and desktop, and Claude Code.
- **Personal access token.** On **Connect MCP**, the user clicks **Create a personal access token**. The page shows `frmcp_…` once. It expires after 90 days, it is tied to that FreshRSS user, and creating another one replaces it. **Revoke connected apps and tokens** on the same page revokes it. Use this for Codex, Cursor, the Grok API, and any other client that can send `Authorization: Bearer`.

The consent page names the host of the client and the host that will receive the browser afterwards. The user should refuse the prompt if that host is not the agent they just started. A loopback host (`127.0.0.1` or `localhost`) means a program on the computer they are using.

If outbound HTTPS from the server is blocked, OAuth cannot load the client document. Use a personal token instead.

## 6. Connect the agent

Use the section that matches the product. The MCP URL is the installer line `MCP URL`, unchanged.

### ChatGPT

Checked against the OpenAI Help Center article “Connecting custom MCP servers in ChatGPT” (`https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt`) and the Plugins authentication guide (`https://developers.openai.com/plugins/build/auth`). The current article does **not** ask you to turn Developer Mode on first. If an older screen still has a Developer Mode switch, turn it on and then use the same form.

1. Open **Plugins**.
2. Select **+**, then **Add custom MCP server**.
3. Name it `FreshRSS`. Paste the MCP URL under **Connection**.
4. Choose **OAuth**. If it asks how the client is registered, choose **CIMD**. Leave the client ID and secret empty. Do not choose dynamic registration: this server has no registration endpoint.
5. Read the risk warning, confirm it, then **Create as a plugin**. Connect, and approve reading on the FreshRSS page. The consent host should be `chatgpt.com`.
6. In a new chat, select `@FreshRSS` and ask: “List my three newest unread articles with their original links.”

### Claude on the web and Claude Desktop

Checked against `https://claude.com/docs/connectors/custom/add-unlisted`, `https://support.claude.com/en/articles/11175166-get-started-with-custom-connectors-using-remote-mcp`, and `https://claude.com/docs/connectors/building/authentication`.

Claude calls the server from Anthropic’s network, including when the user is in Claude Desktop. The URL must be public HTTPS on port 443. A Free plan can add one custom connector. On Team and Enterprise, an Owner adds the connector; members then connect with their own FreshRSS account, which is what you want, because a shared token would make every member read one FreshRSS user.

**OAuth, preferred.** Each person approves their own FreshRSS account.

1. Open the Connectors directory.
2. On a Free, Pro, Max, or Ultra plan: select **Add**, then **Add custom connector**. On Team or Enterprise organization settings: select **Add** or **Add connector**. If it asks for a type, choose **Web**.
3. Paste the MCP URL. Continue.
4. Name it `FreshRSS` if a name field is shown.
5. For sign-in, choose **OAuth** or **Sign in now**. Keep a choice marked **Detected** unless it is dynamic registration.
6. For the OAuth client, choose **Claude’s OAuth client (CIMD)** or **Use Claude’s published identity**. Do **not** choose **Automatic registration (DCR)** or **Register automatically**.
7. Add the connector, then **Connect**, and approve reading on FreshRSS. The consent host should be `claude.ai`.
8. In a chat, use **+** and enable the connector under **Connectors** or **Plugins**. Ask for the three newest unread articles and their original links.

**Personal token, only if OAuth cannot finish.** On the same dialog, choose **API key**, or **No sign-in** and add a request header. Claude stores the header and does not show it again.

- Where **Send as** offers `Authorization: Bearer`, enter the token alone, without typing `Bearer` again.
- Where the dialog says it sends the header value exactly as typed, the `Authorization` value must be `Bearer`, a space, then the token.

On Team and Enterprise that header is shared by the organization. Prefer OAuth when each person has their own FreshRSS account.

### Claude Code

Checked against `https://code.claude.com/docs/en/mcp`. Prefer OAuth so the access token never appears on a command line.

On the user’s computer, in any directory:

```sh
claude mcp add --transport http --scope user freshrss 'MCP_URL'
claude mcp login freshrss
```

`--scope user` stores it for all projects. Do not pass `--header Authorization` when using OAuth. If you do, Claude Code uses the header and does not fall back to OAuth.

`claude mcp list` should show the server. **Needs authentication** means the login is not finished. **Failed to connect** means the URL or TLS check failed; run `claude mcp get freshrss` and read the issue line. It redacts credentials.

If there is no local browser, run `claude mcp login freshrss --no-browser` in the user’s own terminal (`ssh -t` if they are remote). That command prints a URL and then asks them to paste the final redirect URL. The redirect contains an authorization code. They paste it into that terminal prompt, not into this chat.

Inside a session, `/mcp` can start the same sign-in. Then ask Claude Code to list the three newest unread articles with their original links.

Use a personal token only when OAuth fails. The user runs this in their own terminal, with `FRESHRSS_MCP_TOKEN` already set, so the value is not typed into this chat:

```sh
claude mcp add --transport http --scope user freshrss 'MCP_URL' \
  --header "Authorization: Bearer $FRESHRSS_MCP_TOKEN"
```

A header and OAuth must not both be configured. Remove the server first with `claude mcp remove freshrss --scope user` if you are switching.

### Grok

Checked against `https://docs.grok.com/grok/connectors` and `https://docs.grok.com/developers/tools/remote-mcp`. The website and the API are different.

**Website.** Open `https://grok.com/connectors`. Select **New Connector**, then **Custom**. Paste the MCP URL and finish the authentication the dialog asks for. A related page, Connector management (`https://docs.grok.com/grok/connector-management`), documents **+ Add Connector**, then **Other**. Use whichever of those two the screen shows. The server must be reachable from the public internet. Grok documents Streaming HTTP, which is what this extension speaks.

- If a browser opens FreshRSS, approve it only when the consent host is one you expect for Grok.
- If it asks for a token or an `Authorization` header, use a personal access token. Follow the same Bearer rule as Claude: include the `Bearer ` prefix only when the field is sent exactly as typed.
- If it stops because it cannot register an OAuth client, Grok is trying dynamic client registration. This server does not implement that. Use the API below, or another client in this file, with a personal token.

**API.** In the xAI SDK or the OpenAI-compatible Responses API, add a remote MCP tool with `server_url` set to the MCP URL, `server_label` set to `freshrss`, and `authorization` set to the personal token. The user puts the token in their own environment or secret store. Do not put it in the chat, and do not commit it. `allowed_tools` may be `list_feeds`, `search`, and `fetch`.

### Codex CLI

Checked against `https://developers.openai.com/learn/docs-mcp` (`codex mcp add NAME --url URL`) and the configuration reference at `https://learn.chatgpt.com/docs/config-file/config-reference` (`mcp_servers.<id>.url`, `mcp_servers.<id>.bearer_token_env_var`). The config file is `$CODEX_HOME/config.toml`, which is `~/.codex/config.toml` unless `CODEX_HOME` is set.

On the user’s computer:

```sh
codex mcp add freshrss --url 'MCP_URL'
```

`codex mcp add` already writes the `[mcp_servers.freshrss]` table and its `url`. Add one line under that existing table. Do not paste a second copy of the table:

```toml
bearer_token_env_var = "FRESHRSS_MCP_TOKEN"
```

The value is the **name** of an environment variable, not the token. You may not write the token into the file. The user exports `FRESHRSS_MCP_TOKEN` in the shell that starts Codex, from the mode-0600 file created above. `codex mcp list` should show the server.

If they leave the bearer out, Codex can try OAuth (`auth` defaults to `oauth` after a bearer token). That works when Codex presents a public client-metadata URL. If the login instead tries to register a client and fails, add `bearer_token_env_var` as above.

### Cursor

Checked against `https://cursor.com/docs/mcp`. Cursor’s documented OAuth path is dynamic client registration, or a client ID the provider gives you in advance. This server has neither, so connect with a bearer header. The desktop app reads `~/.cursor/mcp.json` for every project, or `.cursor/mcp.json` inside one project. Hosted cloud agents do not read `~/.cursor/mcp.json`; add the same URL in the cloud agent’s MCP settings.

If `~/.cursor/mcp.json` or the project `.cursor/mcp.json` already exists, add the `freshrss` entry inside its `mcpServers` object. Do not replace the file. If the file does not exist, create it as `{ "mcpServers": { …this entry… } }`.

```json
"freshrss": {
  "url": "MCP_URL",
  "headers": {
    "Authorization": "Bearer ${env:FRESHRSS_MCP_TOKEN}"
  }
}
```

`${env:FRESHRSS_MCP_TOKEN}` is the documented interpolation for `headers`. The token stays in the environment. Do not paste it into `mcp.json`. If this file is inside a project that is committed, the `${env:…}` form is what keeps the token out of git.

Enable or disable the server from **Customize** in the sidebar. Then ask for the three newest unread articles and their original links.

Do not add an `auth` block unless a later Cursor version sends a client-metadata URL and the FreshRSS consent page appears on its own. If registration fails, remove `auth` and keep the header.

### Any other remote MCP client

This server speaks Streamable HTTP on one URL. The client POSTs a JSON-RPC body and gets one JSON object back. It does not offer the older standalone SSE transport. Point the client at `MCP_URL`. Send `Accept: application/json, text/event-stream` and `Content-Type: application/json`. Protocol revisions `2025-11-25` and `2025-06-18` are accepted.

Authentication, in the order to try:

1. OAuth 2.1 authorization code with PKCE `S256`, as a public client (`token_endpoint_auth_method` `none`), identified by a Client ID Metadata Document. The server fetches that `https://` URL, requires the document’s `client_id` to equal the URL, and allows only redirect URIs listed there. `https` redirects must match exactly, and redirects to a private or loopback address are refused except `http://127.0.0.1`, `http://localhost`, and `http://[::1]`, which may use any port because native apps pick the port at runtime. Scope `freshrss.read`. Add `offline_access` when the client needs a refresh token. There is no client secret and no registration endpoint.
2. A personal access token in `Authorization: Bearer frmcp_…`.

An unauthenticated POST returns 401 and a `WWW-Authenticate` header whose `resource_metadata` parameter is the protected-resource document. Clients that ignore that header and only look for `/.well-known/oauth-protected-resource` need to be told the metadata URL from the header. The authorization-server document is the public discovery URL from the installer.

A browser `Origin` other than this FreshRSS site or `https://chatgpt.com` is rejected with `origin_not_allowed`. Clients that call the server from their own backend should omit `Origin`.

Tools: `list_feeds`, `search`, `fetch`. All are read-only. `search` with `unread_only` true lists unread articles. `fetch` reads the saved text and the original link and does not mark the article read.

## 7. Confirm it works

In the agent that was just connected, ask: “List my three newest unread articles with their original links.”

- Titles and links should match what that user sees in FreshRSS. The articles should stay unread.
- Zero unread articles is a real result, not a broken connection. Ask instead for the three newest saved articles.
- `unauthorized`, a sign-in loop, or “needs authentication” means the OAuth approval or the bearer token did not stick. Repeat only that client’s section. Do not reinstall until the curl check in section 4 has failed.
- A consent error that the client metadata could not be loaded means the FreshRSS server cannot fetch the client’s `https` document. Restore outbound HTTPS, or switch that client to a personal token.

## Install again later

Keep the `extensions` and `data` volumes. The discovery file under the web root is not in those volumes. After a container is recreated, run the same install command unless that file is stored somewhere else and mounted back.

To upgrade, in the clone:

```sh
git fetch origin tag v0.2.0
git switch --detach v0.2.0
```

Then repeat the install command from section 2. Do not switch to `main`.
