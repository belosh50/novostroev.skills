#!/usr/bin/python3
"""Deliver immutable main-branch review packets to the installed Bitrix receiver."""
from datetime import datetime, timezone
import json
import os
import re
import subprocess
import sys
from pathlib import Path
from urllib.parse import urlsplit

STATE = Path("/var/lib/novostroev-review-outbox")
REPO = STATE / "repo.git"
REMOTE = "https://github.com/belosh50/novostroev.skills.git"
OUTBOX = "skills/review-generate/outbox/"
RECEIVER = "/var/www/www-root/data/www/novostroev.ru/public_html/current/utils/receive-reviews.php"
LIMIT = 8 * 1024 * 1024


def git(*args):
    return subprocess.check_output(["git", "--git-dir", str(REPO), *args], timeout=90)


def scheduled_state(name, packet, now):
    if "publish_at" not in packet and not name.startswith("daily-"):
        return "due"
    if len(packet["reviews"]) != 1:
        raise ValueError("expected one scheduled review")
    value = packet["publish_at"]
    when = datetime.fromisoformat(value)
    if when.isoformat() != value or not value.endswith("+03:00") or not 8 <= when.hour < 22:
        raise ValueError("invalid Moscow publication time")
    start, end = (8, 12) if when.hour < 12 else (12, 17) if when.hour < 17 else (17, 22)
    slug = urlsplit(packet["reviews"][0]["object"]["url"]).path.rstrip("/").split("/")[-1]
    if name != f"daily-{when.date()}-{start}-{slug}.json":
        raise ValueError("unexpected slot filename")
    if now < when:
        return "waiting"
    if now >= when.replace(hour=end, minute=0, second=0, microsecond=0):
        return "expired"
    return "due"


def deliver(name, blob, receipts):
    receipt = receipts / name
    if receipt.exists():
        if json.loads(receipt.read_text())["blob"] != blob:
            raise ValueError("previously delivered packet was modified")
        return
    if int(git("cat-file", "-s", blob)) > LIMIT:
        raise ValueError("packet exceeds 8 MiB")
    raw = git("cat-file", "blob", blob)
    packet = json.loads(raw)
    rows = packet["reviews"]
    if packet["schema_version"] != 1 or not isinstance(rows, list):
        raise ValueError("invalid packet")
    state = scheduled_state(name, packet, datetime.now(timezone.utc))
    if state == "waiting":
        return
    if state == "expired":
        tmp = receipt.with_suffix(".tmp")
        tmp.write_text(json.dumps({"blob": blob, "status": "expired", "reviews": {}}) + "\n")
        tmp.replace(receipt)
        return
    ids = set()
    for row in rows:
        url = urlsplit(row["object"]["url"])
        if url.scheme != "https" or url.netloc != "novostroev.ru":
            raise ValueError("packet contains a non-production URL")
        if not row["author"].strip() or type(row["stars"]) != int or not 1 <= row["stars"] <= 5:
            raise ValueError("invalid author or stars")
        ids.add(row["id"])
    if len(ids) != len(rows):
        raise ValueError("duplicate UUID")
    response = subprocess.check_output(["/usr/bin/php", RECEIVER], input=raw, timeout=180,
                                       env=dict(os.environ, HTTP_HOST="novostroev.ru"))
    result = json.loads(response)["reviews"]
    if result == [] and not rows:
        result = {}
    if not isinstance(result, dict) or set(result) != ids or not all(
        entry["status"] in ("published", "existing") and int(entry["id"]) > 0
        for entry in result.values()
    ):
        raise ValueError("receiver did not confirm all UUIDs")
    tmp = receipt.with_suffix(".tmp")
    tmp.write_text(json.dumps({"blob": blob, "reviews": result}) + "\n")
    tmp.replace(receipt)
    print("{}: confirmed {} reviews".format(name, len(result)), flush=True)


def main():
    receipts = STATE / "receipts"
    receipts.mkdir(exist_ok=True)
    if not REPO.exists():
        subprocess.run(["git", "init", "--bare", str(REPO)], check=True)
    git("fetch", "--quiet", "--depth=1", "--no-tags", REMOTE, "refs/heads/main")
    failed = False
    for line in git("ls-tree", "-rz", "FETCH_HEAD", "--", OUTBOX).split(b"\0"):
        if not line:
            continue
        meta, path = line.split(b"\t", 1)
        name = os.fsdecode(path)[len(OUTBOX):]
        if not name.endswith(".json"):
            continue
        try:
            mode, kind, blob = meta.decode().split()
            if mode != "100644" or kind != "blob" or not re.fullmatch(r"[a-zA-Z0-9_-]{1,120}\.json", name):
                raise ValueError("invalid outbox entry")
            deliver(name, blob, receipts)
        except (ValueError, KeyError, TypeError, AttributeError, OSError, subprocess.SubprocessError) as exc:
            print("{}: {}".format(name, exc), file=sys.stderr)
            failed = True
    return int(failed)


if __name__ == "__main__":
    sys.exit(main())
