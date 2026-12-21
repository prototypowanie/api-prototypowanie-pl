#!/usr/bin/env python3
# SPDX-License-Identifier: Apache-2.0
"""Read-only fleet audit comparing local pay-* channel repositories, api.prototypowanie.pl central offers,
and live channel endpoints (/api.php?op=healthz and /api.php?op=catalog)."""

from __future__ import annotations

import argparse
import concurrent.futures
import json
import pathlib
import ssl
import urllib.error
import urllib.request
from typing import Any, Dict, List


def _detect_github_root(root: pathlib.Path) -> pathlib.Path:
    for idx in (1, 3):
        if len(root.parents) > idx:
            cand = root.parents[idx]
            if (cand / "personauth").is_dir() or (cand / "prototypowanie").is_dir():
                return cand
    return root.parents[1]


ROOT = pathlib.Path(__file__).resolve().parents[1]
GITHUB_ROOT = _detect_github_root(ROOT)
REGISTRY_PATH = ROOT / "config" / "channels.registry.json"


def inspect_local_repo(ch: Dict[str, Any], github_root: pathlib.Path) -> Dict[str, Any]:
    org = str(ch.get("org") or "")
    repo = str(ch.get("repo") or "")
    cid = str(ch.get("channel_id") or "")
    domain = str(ch.get("domain") or "")
    candidates = [
        github_root / org / repo,
        github_root / "onitok-com" / "user" if cid == "pay-onitok-com" else github_root / org / repo,
    ]
    repo_dir = next((p for p in candidates if p.is_dir()), None)
    if repo_dir is None:
        return {
            "channel_id": cid,
            "domain": domain,
            "repo": f"{org}/{repo}",
            "local_repo_found": False,
            "has_live_offers_fetch": False,
            "has_catalog_endpoint": False,
            "has_checkout_url": False,
        }
    files = list((repo_dir / "app").rglob("*.php")) if (repo_dir / "app").is_dir() else []
    txt = "\n".join(f.read_text(encoding="utf-8", errors="ignore") for f in files)
    return {
        "channel_id": cid,
        "domain": domain,
        "repo": f"{org}/{repo}",
        "local_repo_found": True,
        "has_live_offers_fetch": ("offers/channel" in txt or "fetchLivePlans" in txt),
        "has_catalog_endpoint": ("op === 'catalog'" in txt or 'op === "catalog"' in txt or "op=catalog" in txt),
        "has_checkout_url": ("checkout_url" in txt),
    }


def fetch_json(url: str, timeout: float = 6.0) -> tuple[int, Any]:
    ctx = ssl.create_default_context()
    req = urllib.request.Request(url, headers={"Accept": "application/json", "User-Agent": "FleetPriceAudit/1.0"})
    try:
        with urllib.request.urlopen(req, timeout=timeout, context=ctx) as resp:
            raw = resp.read().decode("utf-8", errors="replace")
            return resp.status, json.loads(raw) if raw.strip() else None
    except urllib.error.HTTPError as exc:
        return exc.code, None
    except Exception:
        return 0, None


def fetch_head_status(url: str, timeout: float = 6.0) -> int:
    ctx = ssl.create_default_context()
    req = urllib.request.Request(url, method="HEAD", headers={"User-Agent": "FleetPriceAudit/1.0"})
    try:
        with urllib.request.urlopen(req, timeout=timeout, context=ctx) as resp:
            return resp.status
    except urllib.error.HTTPError as exc:
        return exc.code
    except Exception:
        return 0


def probe_parent_live_prices(domain: str, timeout: float = 6.0) -> tuple[int, bool]:
    if not domain:
        return 0, False
    ctx = ssl.create_default_context()
    req = urllib.request.Request(f"https://{domain}/", headers={"User-Agent": "FleetPriceAudit/1.0"})
    try:
        with urllib.request.urlopen(req, timeout=timeout, context=ctx) as resp:
            html = resp.read(250000).decode("utf-8", errors="ignore")
            wired = ("live-prices.js" in html) or ("data-offer-price=" in html)
            return resp.status, wired
    except urllib.error.HTTPError as exc:
        return exc.code, False
    except Exception:
        return 0, False


def audit_channel(ch: Dict[str, Any], central_by_id: Dict[str, Any], probe_live: bool, github_root: pathlib.Path, include_parents: bool = False) -> Dict[str, Any]:
    row = inspect_local_repo(ch, github_root)
    cid = row["channel_id"]
    domain = row["domain"]
    parent_domain = str(ch.get("parent_domain") or "")
    row["parent_domain"] = parent_domain
    central = central_by_id.get(cid)
    row["in_central_offers"] = central is not None
    row["central_sha256"] = (central or {}).get("plans_sha256", "")
    row["central_plans_count"] = len((central or {}).get("plans") or [])

    if not probe_live or not domain:
        return row

    h_code, _ = fetch_json(f"https://{domain}/api.php?op=healthz")
    cat_code, cat_json = fetch_json(f"https://{domain}/api.php?op=catalog")
    row["live_healthz"] = h_code
    row["live_catalog_http"] = cat_code
    if cat_code == 200 and isinstance(cat_json, dict) and isinstance(cat_json.get("plans"), list):
        row["live_source"] = cat_json.get("source", "")
        row["live_sha256"] = cat_json.get("plans_sha256", "")
        row["live_matches_central"] = (
            row["live_source"] == "api.prototypowanie.pl"
            and bool(row["central_sha256"])
            and row["live_sha256"] == row["central_sha256"]
        )
    else:
        row["live_source"] = None
        row["live_sha256"] = None
        row["live_matches_central"] = False

    if include_parents and parent_domain:
        p_http, p_wired = probe_parent_live_prices(parent_domain)
        row["parent_http"] = p_http
        row["parent_live_prices_wired"] = p_wired
    return row


def main() -> int:
    parser = argparse.ArgumentParser(description="Audit fleet repositories & live central offer propagation.")
    parser.add_argument("--no-live", action="store_true", help="Skip HTTPS probes and audit local repos only")
    parser.add_argument("--include-parents", action="store_true", help="Probe parent SaaS homepages for live-prices.js / data-offer-price")
    parser.add_argument("--json", action="store_true", help="Emit JSON output")
    parser.add_argument("--github-root", type=pathlib.Path, default=GITHUB_ROOT, help="Override GitHub orgs root directory")
    args = parser.parse_args()
    github_root = args.github_root.resolve()

    reg = json.loads(REGISTRY_PATH.read_text(encoding="utf-8"))
    channels = reg.get("channels", [])

    central_by_id: Dict[str, Any] = {}
    offers_code, offers_json = (0, None)
    client_js_code = 0
    live_prices_js_code = 0
    if not args.no_live:
        offers_code, offers_json = fetch_json("https://api.prototypowanie.pl/api.php?op=offers/list")
        if offers_code == 200 and isinstance(offers_json, dict):
            for c in offers_json.get("channels", []):
                if isinstance(c, dict) and c.get("channel_id"):
                    central_by_id[str(c["channel_id"])] = c
        client_js_code = fetch_head_status("https://api.prototypowanie.pl/client/payment-form.js")
        live_prices_js_code = fetch_head_status("https://api.prototypowanie.pl/client/live-prices.js")

    rows: List[Dict[str, Any]] = []
    with concurrent.futures.ThreadPoolExecutor(max_workers=12) as ex:
        futs = [ex.submit(audit_channel, ch, central_by_id, not args.no_live, github_root, args.include_parents) for ch in channels]
        for fut in futs:
            rows.append(fut.result())

    live_connected = [r["channel_id"] for r in rows if r.get("has_live_offers_fetch") and r.get("has_catalog_endpoint")]
    live_matched = [r["channel_id"] for r in rows if r.get("live_matches_central")]
    checkout_ready = [r["channel_id"] for r in rows if r.get("has_checkout_url")]
    needs_rollout = [r["channel_id"] for r in rows if not r.get("has_live_offers_fetch")]
    empty_central = [cid for cid, c in central_by_id.items() if not (c.get("plans") or [])]
    parent_wired = sorted({r["parent_domain"] for r in rows if r.get("parent_live_prices_wired") and r.get("parent_domain")})

    summary = {
        "total_registry_channels": len(channels),
        "central_offers_http": offers_code,
        "central_offers_count": len(central_by_id),
        "central_empty_channels": empty_central,
        "central_client_js_http": client_js_code,
        "central_live_prices_js_http": live_prices_js_code,
        "local_repos_found": sum(1 for r in rows if r.get("local_repo_found")),
        "local_live_pricing_connected_count": len(live_connected),
        "local_live_pricing_connected": live_connected,
        "local_checkout_url_count": len(checkout_ready),
        "local_needs_rollout_count": len(needs_rollout),
        "online_live_matched_count": len(live_matched),
        "online_live_matched": live_matched,
        "parent_live_prices_wired_count": len(parent_wired),
        "parent_live_prices_wired": parent_wired,
        "channels": rows,
    }
    if args.json:
        print(json.dumps(summary, indent=2, ensure_ascii=False))
    else:
        print(
            f"FLEET_AUDIT total={summary['total_registry_channels']} "
            f"central_offers={offers_code}/{summary['central_offers_count']} client_js={client_js_code} "
            f"connected_repos={len(live_connected)} online_matched={len(live_matched)} ({live_matched}) "
            f"needs_rollout={len(needs_rollout)}"
        )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
