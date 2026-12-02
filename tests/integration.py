#!/usr/bin/env python3
"""Exercise a temporary HTTPS FreshRSS installation. No existing account is used.

python3 tests/integration.py --freshrss /path/to/upstream/git/checkout --frankenphp /path/to/frankenphp
Requires FreshRSS tag 1.31.0, OpenSSL and network access to ChatGPT's public CIMD metadata.
"""

import argparse
import base64
from contextlib import contextmanager
import hashlib
from html.parser import HTMLParser
from http.cookiejar import CookieJar
import json
import os
from pathlib import Path
import re
import secrets
import socket
import sqlite3
import ssl
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

from reader import reader_checks, reader_rows


PROJECT = Path(__file__).resolve().parents[1]
CLIENT = "https://chatgpt.com/oauth/client.json"
CALLBACK = "https://chatgpt.com/connector_platform_oauth_redirect"
UPSTREAM = "1.31.0"


class Forms(HTMLParser):
    def __init__(self, html):
        super().__init__()
        self.forms = []
        self.current = None
        self.feed(html.decode())

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "form":
            self.current = (attrs.get("action", ""), {})
            self.forms.append(self.current)
        if self.current is not None and tag == "input" and "name" in attrs:
            self.current[1][attrs["name"]] = attrs.get("value", "")

    def handle_endtag(self, tag):
        if tag == "form":
            self.current = None

    def containing(self, field):
        for action, fields in self.forms:
            if field in fields:
                return action, fields
        raise AssertionError(f"Could not find expected form field {field}")


class LocalRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if urllib.parse.urlsplit(newurl).netloc != urllib.parse.urlsplit(req.full_url).netloc:
            return None  # capture the OAuth callback, never send the test code off-site
        return super().redirect_request(req, fp, code, msg, headers, newurl)


class Http:
    def __init__(self, ca):
        self.opener = urllib.request.build_opener(
            urllib.request.ProxyHandler({}),
            LocalRedirect(),
            urllib.request.HTTPCookieProcessor(CookieJar()),
            urllib.request.HTTPSHandler(context=ssl.create_default_context(cafile=str(ca))),
        )

    def request(self, url, *, form=None, message=None, token=None, expected=200):
        headers = {}
        data = None
        if message is not None:
            data = json.dumps(message).encode()
            headers.update(
                {
                    "Content-Type": "application/json",
                    "Accept": "application/json, text/event-stream",
                    "MCP-Protocol-Version": "2025-11-25",
                }
            )
        if token:
            headers["Authorization"] = "Bearer " + token
        if form is not None:
            data = urllib.parse.urlencode(form).encode()
        try:
            response = self.opener.open(urllib.request.Request(url, data, headers), timeout=15)
        except urllib.error.HTTPError as e:
            response = e
        with response:
            body = response.read()
            allowed = expected if isinstance(expected, tuple) else (expected,)
            if response.code not in allowed:
                error = ""
                if response.headers.get("Content-Type", "").startswith("application/json"):
                    error = " " + str(json.loads(body).get("error", ""))[:100]
                raise AssertionError(
                    f"{urllib.parse.urlsplit(url).path}: HTTP {response.code}, expected {expected}{error}"
                )
            return response.geturl(), response.headers, body


def run(*args, **kwargs):
    return subprocess.run([str(x) for x in args], check=True, **kwargs)


def login(http, page, html, password):
    if not any("passwordPlain" in fields for _, fields in Forms(html).forms):
        title = re.search(rb"<title>(.*?)</title>", html, re.I | re.S)
        raise AssertionError(
            "FreshRSS login form missing on "
            + urllib.parse.urlsplit(page).path
            + ", title="
            + (title.group(1).decode() if title else repr(html[:160]))
        )
    action, fields = Forms(html).containing("passwordPlain")
    fields.update({"username": "alice", "passwordPlain": password})
    return http.request(urllib.parse.urljoin(page, action), form=fields)


def fixture_rows(owner, entry_id):
    if owner == "Alice":
        yield from reader_rows()
    insert_feed = (
        "INSERT INTO feed(id,category,url,name,cache_nbEntries,cache_nbUnreads) VALUES(11,1,?,?,2,1)"
    )
    yield insert_feed, ("https://example.org/feed/" + owner, owner + " feed")
    now = int(time.time())
    for offset, read in enumerate((0, 1)):
        title = owner + (" read fixture" if read else " unread fixture")
        insert_entry = (
            "INSERT INTO entry(id,guid,id_feed,title,content,link,date,is_read) VALUES(?,?,11,?,?,?,?,?)"
        )
        yield (
            insert_entry,
            (
                entry_id + offset,
                title,
                title,
                "<p>" + title + " body</p>",
                "https://example.org/articles/" + str(entry_id + offset),
                now,
                read,
            ),
        )


def fixture_db(appdir, user, owner, entry_id):
    db = appdir / "data" / "users" / user / "db.sqlite"
    with sqlite3.connect(db) as conn:
        for statement, values in fixture_rows(owner, entry_id):
            conn.execute(statement, values)
    return db


def free_port():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


@contextmanager
def https_site(work, server, port, docroot, proxied):
    cert = work / "tls.crt"
    key = work / "tls.key"
    run(
        "openssl",
        "req",
        "-x509",
        "-newkey",
        "rsa:2048",
        "-nodes",
        "-days",
        "1",
        "-subj",
        "/CN=localhost",
        "-addext",
        "subjectAltName=DNS:localhost",
        "-keyout",
        key,
        "-out",
        cert,
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )
    cfg = work / "Caddyfile"
    app_site = f'root * "{docroot}"\n    php_server'
    private_listener = ""
    public_handler = app_site
    if proxied:
        backend_port = free_port()
        # The reverse proxy already serves the entire existing site before installation.
        public_handler = f"reverse_proxy 127.0.0.1:{backend_port}"
        private_listener = f"http://:{backend_port} {{\n    bind 127.0.0.1\n    {app_site}\n}}\n"
    cfg.write_text(f'''{{
    admin off
    persist_config off
    auto_https disable_redirects
    skip_install_trust
    frankenphp
}}
https://localhost:{port} {{
    bind 127.0.0.1
    tls "{cert}" "{key}"
    {public_handler}
}}
{private_listener}
''')
    env = dict(os.environ, XDG_CONFIG_HOME=str(work / "config"), XDG_DATA_HOME=str(work / "data"))
    with open(work / "caddy.log", "w+") as log:
        proc = subprocess.Popen([server, "run", "--config", cfg], cwd=work, env=env, stdout=log, stderr=log)
        try:
            for _ in range(100):
                if proc.poll() is not None:
                    raise RuntimeError(
                        "FreshRSS HTTPS test host failed to start: " + (work / "caddy.log").read_text()[-700:]
                    )
                try:
                    with socket.create_connection(("127.0.0.1", port), 0.2):
                        break
                except OSError:
                    time.sleep(0.1)
            yield cert
        finally:
            proc.terminate()
            proc.wait(10)


def exercise(base, http, browser, password, get_read_state, article_id, foreign_id, recreate=None):
    endpoint = base + "/api/misc.php?ext=FreshRSSMCP"
    init = {
        "jsonrpc": "2.0",
        "id": 1,
        "method": "initialize",
        "params": {
            "capabilities": {},
            "protocolVersion": "2025-11-25",
            "clientInfo": {"name": "integration-test", "version": "1"},
        },
    }
    _, headers, _ = http.request(endpoint, message=init, expected=401)
    meta_url = re.search(r'resource_metadata="([^"]+)"', headers["WWW-Authenticate"]).group(1)
    resource = json.loads(http.request(meta_url)[2])
    assert resource["resource"] == endpoint
    issuer = resource["authorization_servers"][0]
    parts = urllib.parse.urlsplit(issuer)
    discovery = f"{parts.scheme}://{parts.netloc}/.well-known/oauth-authorization-server{parts.path}"
    meta = json.loads(http.request(discovery)[2])
    assert meta["issuer"] == issuer and meta["client_id_metadata_document_supported"] is True
    assert "none" in meta["token_endpoint_auth_methods_supported"]
    verifier = secrets.token_urlsafe(48)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
    scope = " ".join(resource["scopes_supported"]) + " offline_access"
    state = secrets.token_urlsafe(24)
    qs = urllib.parse.urlencode(
        {
            "client_id": CLIENT,
            "redirect_uri": CALLBACK,
            "response_type": "code",
            "resource": endpoint,
            "scope": scope,
            "state": state,
            "code_challenge": challenge,
            "code_challenge_method": "S256",
        }
    )
    auth = meta["authorization_endpoint"]
    assert not urllib.parse.urlsplit(auth).query, "OAuth clients must be able to append their query to the advertised endpoint"
    url = auth + "?" + qs
    page, _, html = browser.request(url)
    page, _, html = login(browser, page, html, password)
    action, fields = Forms(html).containing("pending")
    fields["decision"] = "allow"
    _, headers, _ = browser.request(urllib.parse.urljoin(page, action), form=fields, expected=(302, 303))
    callback = headers["Location"]
    assert callback.split("?")[0] == CALLBACK
    query = urllib.parse.parse_qs(urllib.parse.urlsplit(callback).query)
    assert query["state"] == [state] and query["iss"] == [issuer]
    grant = {
        "grant_type": "authorization_code",
        "client_id": CLIENT,
        "redirect_uri": CALLBACK,
        "resource": endpoint,
        "code_verifier": verifier,
        "code": query["code"][0],
    }
    tokens = json.loads(http.request(meta["token_endpoint"], form=grant)[2])
    access = tokens["access_token"]
    assert (
        json.loads(http.request(endpoint, message=init, token=access)[2])["result"]["protocolVersion"]
        == "2025-11-25"
    )
    for offered, negotiated in (("2025-06-18", "2025-06-18"), ("2025-03-26", "2025-11-25")):
        request = {**init, "params": {**init["params"], "protocolVersion": offered}}
        assert json.loads(http.request(endpoint, message=request, token=access)[2])["result"]["protocolVersion"] == negotiated

    def rpc(method, params=None):
        message = {"jsonrpc": "2.0", "method": method, "id": 3, "params": params or {}}
        return json.loads(http.request(endpoint, message=message, token=access)[2])["result"]

    tools = rpc("tools/list")["tools"]
    assert {"list_feeds", "search", "fetch"} <= {tool["name"] for tool in tools}
    assert all(tool["annotations"]["readOnlyHint"] for tool in tools)

    def call(name, args):
        return rpc("tools/call", {"name": name, "arguments": args})

    unread = json.dumps(call("search", {"unread_only": True, "limit": 3}))
    assert "Alice unread fixture" in unread and "Alice read fixture" not in unread and "Bob" not in unread
    article = json.dumps(call("fetch", {"id": str(article_id)}))
    assert "Alice unread fixture body" in article and f"https://example.org/articles/{article_id}" in article
    inaccessible = call("fetch", {"id": str(foreign_id)})
    assert inaccessible.get("isError") is True and "Bob unread fixture" not in json.dumps(inaccessible)
    assert get_read_state() == 0
    reader_checks(call)
    if recreate is not None:
        recreate()
        assert json.loads(http.request(discovery)[2]) == meta
        assert "Alice feed" in json.dumps(call("list_feeds", {}))
    refresh = {
        "grant_type": "refresh_token",
        "resource": endpoint,
        "client_id": CLIENT,
        "refresh_token": tokens["refresh_token"],
    }
    access = json.loads(http.request(meta["token_endpoint"], form=refresh)[2])["access_token"]
    assert "Alice feed" in json.dumps(call("list_feeds", {}))
    revoke_page = base + "/i/?c=mcpReader&a=account"
    page, _, html = browser.request(revoke_page)
    if any("passwordPlain" in fields for _, fields in Forms(html).forms):
        page, _, html = login(browser, page, html, password)
    action, fields = next(
        (action, fields) for action, fields in Forms(html).forms if "revoke" in action.lower()
    )
    browser.request(urllib.parse.urljoin(page, action), form=fields)
    http.request(endpoint, message=init, token=access, expected=401)
    http.request(meta["token_endpoint"], form=grant, expected=400)


def check(args, prefix):
    with tempfile.TemporaryDirectory(prefix="freshrss-mcp-e2e-") as tmp:
        work = Path(tmp)
        app = work / "FreshRSS"
        run(
            "git",
            "clone",
            "--quiet",
            "--no-local",
            "--depth",
            "1",
            "--branch",
            UPSTREAM,
            Path(args.freshrss).resolve().as_uri(),
            app,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
        directory = app / "p"
        if prefix:
            directory = work / "www"
            directory.mkdir()
            (directory / prefix).symlink_to(app / "p", target_is_directory=True)
        port = free_port()
        base = f"https://localhost:{port}" + ("/" + prefix if prefix else "")
        server = str(Path(args.frankenphp).resolve())
        php = [server, "php-cli"]
        password = secrets.token_urlsafe(24)
        run(
            *php,
            app / "cli/do-install.php",
            "--default-user=alice",
            "--db-type=sqlite",
            "--auth-type=form",
            "--api-enabled=true",
            "--base-url=" + base,
            stdout=subprocess.DEVNULL,
        )
        for user in ("alice", "bob"):
            run(
                *php,
                app / "cli/create-user.php",
                "--user=" + user,
                "--password=" + password,
                "--no-default-feeds",
                stdout=subprocess.DEVNULL,
            )
        first_id = int(time.time() * 1000000)
        alice_db = fixture_db(app, "alice", "Alice", first_id)
        fixture_db(app, "bob", "Bob", first_id + 10)
        with https_site(work, server, port, directory, proxied=bool(prefix)) as ca:
            admin, http, browser = (Http(ca) for _ in range(3))
            page, _, html = admin.request(base + "/i/?c=auth&a=login")
            login(admin, page, html, password)
            server_config = (work / "Caddyfile").read_bytes()
            run(
                *php,
                PROJECT / "install.php",
                "--freshrss=" + str(app),
                "--url=" + base,
                "--web-root=" + str(directory),
            )
            # Use the same extension-enable POST as FreshRSS' configuration page.
            page, _, html = admin.request(base + "/i/?c=extension&a=index")
            _, fields = Forms(html).containing("_csrf")
            admin.request(
                base + "/i/?c=extension&a=enable", form={"_csrf": fields["_csrf"], "e": "FreshRSSMCP"}
            )

            def get_read_state():
                with sqlite3.connect(alice_db) as conn:
                    return conn.execute("SELECT is_read FROM entry WHERE id=?", (first_id,)).fetchone()[0]

            exercise(base, http, browser, password, get_read_state, first_id, first_id + 10)
            assert (work / "Caddyfile").read_bytes() == server_config
        topology = "existing HTTPS reverse proxy" if prefix else "direct HTTPS origin"
        print(
            "PASS",
            "/" + prefix,
            topology,
            "login, discovery, consent, isolated unread, refresh, revoke",
            flush=True,
        )


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--freshrss", required=True, help="FreshRSS source Git checkout with tag 1.31.0")
    parser.add_argument("--frankenphp", required=True, help="Official FrankenPHP executable")
    parser.add_argument("--layout", choices=["both", "root", "subpath"], default="both")
    args = parser.parse_args()
    for prefix in {"both": ("", "rss"), "root": ("",), "subpath": ("rss",)}[args.layout]:
        check(args, prefix)
