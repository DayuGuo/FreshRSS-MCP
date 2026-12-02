#!/usr/bin/env python3
"""Run the browser/API test against the official FreshRSS Apache image through Caddy.

Requires local Docker, Python 3, OpenSSL, and HTTPS access to ChatGPT's public
client metadata. All containers, networks and volumes use unique test names.
"""

import json
from pathlib import Path
import secrets
import subprocess
import tempfile
import time
import urllib.error

from integration import Forms, Http, PROJECT, UPSTREAM, exercise, fixture_rows, free_port, login, run


def main():
    prefix = "freshrss-mcp-test-" + secrets.token_hex(5)
    app, proxy, network = (prefix + suffix for suffix in ("-app", "-proxy", "-net"))
    volumes = {name: prefix + "-" + name for name in ("data", "extensions", "discovery")}
    destination = "/var/www/FreshRSS"
    password = secrets.token_urlsafe(24)
    port = free_port()
    base = f"https://localhost:{port}"

    def docker(*args, **kwargs):
        return run("docker", *args, **kwargs)

    def execute(*args, user="www-data", **kwargs):
        return docker("exec", "--user", user, app, *args, **kwargs)

    with tempfile.TemporaryDirectory(prefix="freshrss-mcp-docker-") as tmp:
        work = Path(tmp)
        cert = work / "tls.crt"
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
            work / "tls.key",
            "-out",
            cert,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
        cfg = work / "Caddyfile"
        cfg.write_text(f"""{{
    admin off
    auto_https disable_redirects
    skip_install_trust
}}
https://localhost:{port} {{
    tls /test/tls.crt /test/tls.key
    reverse_proxy {app}:80
}}
""")
        original_proxy_config = cfg.read_bytes()
        browser, http, admin = (Http(cert) for _ in range(3))

        def start():
            docker(
                "run",
                "-d",
                "--name",
                app,
                "--network",
                network,
                "-e",
                "ENABLE_ACCESS_LOG=0",
                "-e",
                "FRESHRSS_INSTALL=--db-type sqlite --default-user alice --auth-type form --api-enabled --base-url "
                + base,
                "-e",
                "FRESHRSS_USER=--user alice --no-default-feeds --password " + password,
                "-v",
                volumes["data"] + ":" + destination + "/data",
                "-v",
                volumes["extensions"] + ":" + destination + "/extensions",
                "-v",
                volumes["discovery"] + ":" + destination + "/p/.well-known/oauth-authorization-server",
                "freshrss/freshrss:" + UPSTREAM,
            )

        def ready():
            for _ in range(100):
                try:
                    http.request(base + "/i/?c=auth&a=login")
                    return
                except (AssertionError, urllib.error.URLError):
                    time.sleep(0.3)
            raise RuntimeError(
                "FreshRSS did not serve its login form through the existing HTTPS reverse proxy."
            )

        try:
            docker("network", "create", network)
            for volume in volumes.values():
                docker("volume", "create", volume)
            start()
            docker(
                "run",
                "-d",
                "--name",
                proxy,
                "--network",
                network,
                "-p",
                f"127.0.0.1:{port}:{port}",
                "-v",
                str(work) + ":/test:ro",
                "caddy:2-alpine",
                "caddy",
                "run",
                "--config",
                "/test/Caddyfile",
            )
            ready()
            page, _, html = admin.request(base + "/i/?c=auth&a=login")
            login(admin, page, html, password)
            execute(
                "php",
                "cli/create-user.php",
                "--user=bob",
                "--password=" + secrets.token_urlsafe(24),
                "--no-default-feeds",
            )
            article = int(time.time() * 1_000_000)
            # Add synthetic entries via the fixture database before test users visit their inbox.
            for owner, first in [("Alice", article), ("Bob", article + 10)]:
                username = owner.lower()
                db_path = destination + "/data/users/" + username + "/db.sqlite"
                statement = """
$db = new PDO('sqlite:'.$argv[1]);
$db->beginTransaction();
foreach (json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR) as [$sql, $values]) {
    $db->prepare($sql)->execute($values);
}
$db->commit();"""
                execute("php", "-r", statement, db_path, json.dumps(list(fixture_rows(owner, first))))
            run("sh", PROJECT / "install-docker.sh", app, base)
            _, _, html = admin.request(base + "/i/?c=extension&a=index")
            _, fields = Forms(html).containing("_csrf")
            admin.request(
                base + "/i/?c=extension&a=enable", form={"_csrf": fields["_csrf"], "e": "FreshRSSMCP"}
            )

            def get_read_state():
                q = """
$db = new PDO('sqlite:'.$argv[1]);
$q = $db->prepare('SELECT is_read FROM entry WHERE id=?');
$q->execute([$argv[2]]);
echo $q->fetchColumn();"""
                return int(
                    execute(
                        "php",
                        "-r",
                        q,
                        destination + "/data/users/alice/db.sqlite",
                        str(article),
                        capture_output=True,
                    ).stdout
                )

            def recreate():
                docker("rm", "-f", app)
                start()
                ready()

            exercise(base, http, browser, password, get_read_state, article, article + 10, recreate=recreate)
            assert cfg.read_bytes() == original_proxy_config
            print(
                "PASS: official FreshRSS image, existing HTTPS proxy, consent, unread data, persistent grants after recreation, refresh and revoke"
            )
        finally:
            subprocess.run(["docker", "rm", "-f", app, proxy], capture_output=True)
            subprocess.run(["docker", "network", "rm", network], capture_output=True)
            subprocess.run(["docker", "volume", "rm", *volumes.values()], capture_output=True)


if __name__ == "__main__":
    main()
