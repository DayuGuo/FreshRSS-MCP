"""Run isolated installer regressions with: python3 tests/installer.py [PHP command ...]."""
import json
import os
from pathlib import Path
import shutil
import stat
import subprocess
import sys
import tempfile

PROJECT = Path(__file__).resolve().parents[1]
PHP = sys.argv[1:] or ["php"]
NAME = "xExtension-FreshRSSMCP"


def legacy_document(base):
    api = base + "/api/misc.php?ext=FreshRSSMCP"
    return json.dumps({
        "issuer": base + "/freshrss-mcp.json",
        "authorization_endpoint": base + "/i/?c=mcpReader&a=authorize",
        "token_endpoint": api + "&route=token",
        "revocation_endpoint": api + "&route=revoke",
        "response_types_supported": ["code"],
        "grant_types_supported": ["authorization_code", "refresh_token"],
        "code_challenge_methods_supported": ["S256"],
        "scopes_supported": ["freshrss.read", "offline_access"],
        "token_endpoint_auth_methods_supported": ["none"],
        "revocation_endpoint_auth_methods_supported": ["none"],
        "authorization_response_iss_parameter_supported": True,
        "client_id_metadata_document_supported": True,
    }, indent=4) + "\n"


def check(root):
    public, extensions = root / "p", root / "extensions"
    (public / "api").mkdir(parents=True)
    (public / "api/misc.php").touch()
    extensions.mkdir()
    (root / "constants.php").write_text("""<?php
const FRESHRSS_VERSION = '1.31.0';
define('THIRDPARTY_EXTENSIONS_PATH', __DIR__ . '/extensions');
define('DATA_PATH', __DIR__ . '/data');
""")
    known = public / ".well-known"
    known.mkdir(mode=0o751)
    marker = known / "unrelated.json"
    marker.write_text("keep")
    active = extensions / NAME
    work = extensions / ".freshrss-mcp-install"
    discovery = known / "oauth-authorization-server/rss/freshrss-mcp.json"
    base = "https://rss.example.org/rss"

    def install(url=base, success=True):
        result = subprocess.run([*PHP, PROJECT / "install.php", f"--freshrss={root}", f"--url={url}"],
                                text=True, capture_output=True, umask=0o077)
        assert (result.returncode == 0) == success, result.stdout + result.stderr

    # Independent fixtures for 0.1.0, including an interrupted first install.
    legacy = extensions / ".freshrss-mcp-stage-0123456789ab"
    shutil.copytree(PROJECT / NAME, legacy)
    old = "https://WRONG.example.org:443/rss"
    (legacy / "site.json").write_text(json.dumps({"public_url": old}))
    meta = json.loads((legacy / "metadata.json").read_text())
    meta["version"] = "0.1.0"
    (legacy / "metadata.json").write_text(json.dumps(meta))
    discovery.parent.mkdir(parents=True)
    discovery.write_text(legacy_document(old))
    unrelated = extensions / ".freshrss-mcp-stage-ffffffffffff"
    unrelated.mkdir()
    (unrelated / "keep").touch()
    install()
    assert (unrelated / "keep").exists() and not legacy.exists()
    target = json.loads(discovery.read_text())
    assert target["authorization_endpoint"] == base + "/i/index.php" and "?" not in target["authorization_endpoint"]
    assert stat.S_IMODE(active.stat().st_mode) == stat.S_IMODE((active / "lib").stat().st_mode) == 0o755
    assert stat.S_IMODE(known.stat().st_mode) == 0o751
    assert not (work / "metadata.json").exists() and marker.read_text() == "keep"

    # A 0.1.0 upgrade interrupted between renames restores the old configured installation.
    previous = extensions / ".freshrss-mcp-previous"
    active.rename(previous)
    (previous / "site.json").write_text(json.dumps({"public_url": old}))
    discovery.write_text(legacy_document(old))
    install()
    assert (active / "site.json").exists() and not previous.exists()

    # The published files can be corrected when still owned; modified files are preserved.
    new = "https://other.example.org/rss"
    discovery.write_text(discovery.read_text() + " ")
    previous = (active / "site.json").read_bytes()
    install(new, success=False)
    assert discovery.read_text().endswith(" ") and (active / "site.json").read_bytes() == previous
    discovery.write_text(discovery.read_text()[:-1])
    install(new)
    assert json.loads(discovery.read_text())["issuer"] == new + "/freshrss-mcp.json"
    assert json.loads((active / "site.json").read_text())["public_url"] == new

    # Interrupted exchange: restore previous while handling a partially copied next stage.
    active.rename(work / "previous")
    (work / "next").mkdir()
    (work / "next/incomplete").touch()
    install(new)
    assert (active / "extension.php").exists() and not (work / "previous").exists()
    assert not (work / "next").exists()

    # A process can also stop during non-atomic backup cleanup after successful activation.
    (work / "previous").mkdir()
    (work / "previous/last-file").touch()
    install(new)
    assert not (work / "previous").exists()

    # A fresh subpath creates traversable public parents despite the installer's 0077 umask.
    install("https://other.example.org/deeper/sub")
    new_parent = known / "oauth-authorization-server/deeper/sub"
    assert (new_parent / "freshrss-mcp.json").is_file()
    assert all(stat.S_IMODE(d.stat().st_mode) == 0o755 for d in (new_parent, new_parent.parent))


with tempfile.TemporaryDirectory(prefix="freshrss-mcp-install-regression-") as temp:
    previous_umask = os.umask(0o022)
    try:
        check(Path(temp))
    finally:
        os.umask(previous_umask)
print("PASS installer upgrade, interrupted recovery, managed metadata and restrictive umask")
