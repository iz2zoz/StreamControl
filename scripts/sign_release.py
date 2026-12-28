"""Generate signed manifest for one canonical installer. Never stores the signing key in the repository."""
import base64
import hashlib
import json
import re
import subprocess
import sys
from pathlib import Path

REPO = "iz2zoz/StreamControl"

def sign(installer: Path, version: str, key: Path, output: Path):
    if not re.fullmatch(r"(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})", version):
        raise ValueError("Invalid version")
    if installer.name != f"StreamControl-Agent-{version}-win-x64-setup.exe":
        raise ValueError("Installer filename and version differ")
    size = installer.stat().st_size
    if not 100000 <= size <= 300 * 1024 * 1024:
        raise ValueError("Installer size outside limits")
    with installer.open("rb") as f:
        digest = hashlib.file_digest(f, "sha256").hexdigest()
    payload = json.dumps(dict(schema=1, repository=REPO, version=version,
        url=f"https://github.com/{REPO}/releases/download/v{version}/{installer.name}",
        sha256=digest, size=size), separators=(",", ":"), ensure_ascii=True).encode()
    signature = subprocess.run(["openssl", "dgst", "-sha256", "-sign", str(key)], input=payload, check=True, stdout=subprocess.PIPE).stdout
    output.write_text(json.dumps(dict(payload=base64.b64encode(payload).decode(),
        signature=base64.b64encode(signature).decode()), separators=(",", ":")) + "\n")

if __name__ == "__main__":
    if len(sys.argv) != 5:
        raise SystemExit("usage: sign_release.py INSTALLER VERSION PRIVATE_KEY OUTPUT")
    sign(Path(sys.argv[1]), sys.argv[2], Path(sys.argv[3]), Path(sys.argv[4]))
