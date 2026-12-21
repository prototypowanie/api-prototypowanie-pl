#!/usr/bin/env python3
# SPDX-License-Identifier: Apache-2.0
"""Enqueue periodic payment fleet verification & Plesk domain/TLS self-healing tasks into CoTutorial inbox."""

from __future__ import annotations

import argparse
import datetime as dt
import json
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

INBOX_DIR = Path("/home/tom/github/cotutorial/cotutorial/.subactor/recovery/cotutorial/inbox")
ROUTER_REPO = Path("/home/tom/github/prototypowanie/api-prototypowanie-pl")
COTUTORIAL_PY = "/home/tom/.local/share/cotutorial/venv/bin/python3"


def run_live_probe() -> int:
    for country, expected_region in (("PL", "PL"), ("DE", "EU"), ("US", "GLOBAL")):
        url = f"https://api.prototypowanie.pl/api.php?op=route&country={country}&mode=subscription"
        with urllib.request.urlopen(url, timeout=15) as resp:
            assert resp.status == 200, (country, resp.status)
            data = json.loads(resp.read().decode("utf-8"))
        assert data.get("ok") is True and (data.get("route") or {}).get("region") == expected_region, (country, data)

    try:
        urllib.request.urlopen("https://api.prototypowanie.pl/api.php?op=intents/status&id=unauth", timeout=15)
        raise AssertionError("api.prototypowanie.pl intents/status unexpectedly open without HMAC")
    except urllib.error.HTTPError as exc:
        assert exc.code == 401, f"expected 401, got {exc.code}"

    # Verify PersonAuth public PKCE clients are never rejected with 401 invalid_client
    for cid, redir in (
        ("pay-idcard-pl", "https://pay.idcard.pl/auth-callback.php"),
        ("pay-onitok-com", "https://pay.onitok.com/auth-callback.php"),
    ):
        body = urllib.parse.urlencode(
            {
                "grant_type": "authorization_code",
                "client_id": cid,
                "code": "probe_nonexistent",
                "redirect_uri": redir,
                "code_verifier": "a" * 43,
            }
        ).encode("utf-8")
        req = urllib.request.Request(
            "https://personauth.com/oauth/token",
            data=body,
            headers={"Accept": "application/json"},
            method="POST",
        )
        try:
            with urllib.request.urlopen(req, timeout=15) as resp:
                raise AssertionError(f"unexpected {resp.status} for dummy PKCE probe {cid}")
        except urllib.error.HTTPError as exc:
            payload = json.loads(exc.read().decode("utf-8"))
            assert exc.code == 400 and payload.get("error") == "invalid_grant", (cid, exc.code, payload)

    with urllib.request.urlopen("https://get.onitok.com/api.php?op=healthz", timeout=15) as resp:
        assert resp.status == 200, resp.status

    try:
        urllib.request.urlopen("https://get.onitok.com/api.php?op=releases", timeout=15)
        raise AssertionError("get.onitok.com releases unexpectedly open without login")
    except urllib.error.HTTPError as exc:
        assert exc.code == 401, f"expected 401, got {exc.code}"

    print("LIVE_PROBE_OK router=PL/EU/GLOBAL intents=401 pkce=400/invalid_grant get.onitok.com/healthz=200 releases=401")
    return 0


def enqueue_tasks() -> int:
    INBOX_DIR.mkdir(parents=True, exist_ok=True)
    now = dt.datetime.now(dt.timezone.utc)
    slot_hour = (now.hour // 2) * 2
    slot = f"{now.strftime('%Y%m%d')}-{slot_hour:02d}"

    tasks = [
        {
            "queue": "live:pay-fleet",
            "title": f"Pay router unit & HTTP smoke tests ({slot})",
            "kind": "shell",
            "priority": 30,
            "max_attempts": 2,
            "dedupe_key": f"pay-router-tests-{slot}",
            "payload": {
                "command": f"make -C {ROUTER_REPO} test",
                "cwd": str(ROUTER_REPO),
                "timeout": 60,
            },
        },
        {
            "queue": "live:pay-fleet",
            "title": f"Plesk domain, CloudflareDNS & Let's Encrypt self-heal ({slot})",
            "kind": "shell",
            "priority": 40,
            "max_attempts": 2,
            "dedupe_key": f"plesk-domain-tls-selfheal-{slot}",
            "payload": {
                "command": (
                    f"{COTUTORIAL_PY} {ROUTER_REPO / 'tools/ensure_plesk_domain_tls.py'} "
                    f"--registry {ROUTER_REPO / 'config/channels.registry.json'} --min-days 21 --apply"
                ),
                "cwd": str(ROUTER_REPO),
                "timeout": 300,
            },
        },
        {
            "queue": "live:pay-fleet",
            "title": f"Live geo-routing & get.onitok.com 401 gate probe ({slot})",
            "kind": "shell",
            "priority": 50,
            "max_attempts": 2,
            "dedupe_key": f"pay-fleet-live-probe-{slot}",
            "payload": {
                "command": f"/usr/bin/python3 {Path(__file__).resolve()} --run-live-probe",
                "cwd": str(ROUTER_REPO),
                "timeout": 60,
            },
        },
    ]

    out_path = INBOX_DIR / f"pay-fleet-{slot}-{int(now.timestamp())}.json"
    out_path.write_text(json.dumps(tasks, indent=2) + "\n", encoding="utf-8")
    print(json.dumps({"ok": True, "slot": slot, "inbox_file": str(out_path), "tasks": len(tasks)}))
    return 0


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--run-live-probe", action="store_true", help="Run live HTTP probe checks and exit")
    args = parser.parse_args()
    if args.run_live_probe:
        return run_live_probe()
    return enqueue_tasks()


if __name__ == "__main__":
    raise SystemExit(main())
