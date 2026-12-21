#!/usr/bin/env python3
# SPDX-License-Identifier: Apache-2.0
"""Self-healing Plesk domain/subdomain, CloudflareDNS sync, and Let's Encrypt TLS helper.

Implements the invariant:
  - If a domain or subdomain is missing on Plesk -> create it via Plesk REST API v2.
  - If public DNS is out of sync with CloudflareDNS -> import, restore record, autosync/enable, export.
  - If TLS certificate is missing, invalid, or expiring -> issue exact-SAN Let's Encrypt cert via Plesk API.

Secrets (PLESK_KEY) are read exclusively from environment (populated via `lockerless exec`)
and never accepted via CLI flags or emitted in output.
"""

from __future__ import annotations

import argparse
import html as html_lib
import importlib.util
import json
import os
import re
import shutil
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple


def _ensure_cotutorial_on_path() -> None:
    """Locate sibling cotutorial source or user venv when running outside cotutorial's venv."""
    if importlib.util.find_spec("cotutorial") is not None:
        return
    candidates: List[Path] = []
    env_src = os.environ.get("COTUTORIAL_SRC", "").strip()
    if env_src:
        candidates.append(Path(env_src))
    candidates.append(Path(__file__).resolve().parents[3] / "cotutorial" / "cotutorial" / "src")
    candidates.extend(sorted((Path.home() / ".local" / "share" / "cotutorial" / "venv" / "lib").glob("python*/site-packages")))
    for cand in candidates:
        if cand.is_dir() and (cand / "cotutorial" / "__init__.py").is_file():
            sys.path.insert(0, str(cand))
            return


_ensure_cotutorial_on_path()

from cotutorial.plesk_panel import (
    PleskClient,
    PleskPanelError,
    ensure_subdomain,
    issue_letsencrypt,
    probe_tls,
    query_delegated_ns,
    query_dns_a,
    redact_plesk_output,
    validate_domain,
    validate_relative_docroot,
)

HOST_PRESETS: Dict[str, Dict[str, str]] = {
    "plesk": {
        "plesk_domain": "prototypowanie.pl",
        "lockerless_name": "plesk-runtime",
        "lockerless_origin": "https://prototypowanie.pl:8443",
        "expected_ip": "217.160.250.222",
    },
    "subactor": {
        "plesk_domain": "subactor.com",
        "lockerless_name": "plesk-subactor-runtime",
        "lockerless_origin": "https://subactor.com:8443",
        "expected_ip": "87.106.87.183",
    },
}

_CSRF_PATTERNS = (
    re.compile(r'<meta[^>]+name=["\']forgery_protection_token["\'][^>]+content=["\']([^"\']+)["\']', re.I),
    re.compile(r'<meta[^>]+content=["\']([^"\']+)["\'][^>]+name=["\']forgery_protection_token["\']', re.I),
)


def _cf_api_request(
    opener: urllib.request.OpenerDirector,
    base_url: str,
    csrf_token: str,
    method: str,
    path: str,
    payload: Optional[Dict[str, Any]] = None,
) -> Tuple[int, Any]:
    url = f"{base_url}/modules/cloudflaredns/index.php{path}"
    headers = {
        "X-Forgery-Protection-Token": csrf_token,
        "X-Requested-With": "XMLHttpRequest",
        "Accept": "application/json",
    }
    data: Optional[bytes] = None
    if payload is not None:
        headers["Content-Type"] = "application/json"
        data = json.dumps(payload).encode("utf-8")
    req = urllib.request.Request(url, data=data, headers=headers, method=method.upper())
    try:
        with opener.open(req, timeout=30.0) as resp:
            raw = resp.read().decode("utf-8", errors="replace")
            return resp.status, json.loads(raw) if raw.strip() else {}
    except urllib.error.HTTPError as exc:
        raw = exc.read().decode("utf-8", errors="replace")
        raise PleskPanelError(
            f"CloudflareDNS API {method} {path} failed HTTP {exc.code}: {raw[:400]}",
            code=f"PLS-CF-HTTP-{exc.code}",
        ) from exc


def _extract_cf_csrf(opener: urllib.request.OpenerDirector, base_url: str) -> str:
    idx_url = f"{base_url}/modules/cloudflaredns/index.php/index/index"
    with opener.open(idx_url, timeout=30.0) as resp:
        body = resp.read().decode("utf-8", errors="replace")
    for pat in _CSRF_PATTERNS:
        m = pat.search(body)
        if m:
            return html_lib.unescape(m.group(1)).strip()
    raise PleskPanelError("Could not extract forgery_protection_token from cloudflaredns UI.", code="PLS-CF-CSRF")


def _ensure_top_level_domain(
    client: PleskClient,
    domain_name: str,
    expected_ip: str,
    *,
    apply: bool,
) -> Dict[str, Any]:
    norm = validate_domain(domain_name)
    existing = client.get_domain(norm)
    if existing is not None:
        return {"domain": norm, "action": "unchanged", "id": existing.get("id")}
    if not apply:
        return {"domain": norm, "action": "would_create", "id": None}
    _, created = client.request_json(
        "POST",
        "/domains",
        {
            "name": norm,
            "description": f"Domain {norm}",
            "hosting_type": "virtual",
            "hosting_settings": {"www_root": "httpdocs"},
            "ipv4": [expected_ip],
        },
    )
    return {"domain": norm, "action": "created", "id": (created or {}).get("id")}


def _ensure_dns_a_record(
    client: PleskClient,
    parent_domain: str,
    subdomain_fqdn: str,
    expected_ip: str,
) -> str:
    parent = validate_domain(parent_domain)
    fqdn = validate_domain(subdomain_fqdn)
    suffix = "." + parent
    rel = fqdn[:-len(suffix)] if fqdn.endswith(suffix) else fqdn
    _, dns_records = client.request_json("GET", f"/dns/records?domain={urllib.parse.quote(parent, safe='')}")
    fqdn_dot = fqdn + "."
    for rec in (dns_records if isinstance(dns_records, list) else []):
        if (
            str(rec.get("type", "")).upper() == "A"
            and str(rec.get("host", "")).lower() in (fqdn, fqdn_dot, rel)
            and str(rec.get("value", "")).strip() == expected_ip
        ):
            return "unchanged"
    client.request_json(
        "POST",
        f"/dns/records?domain={urllib.parse.quote(parent, safe='')}",
        {"type": "A", "host": rel, "value": expected_ip, "ttl": 300},
    )
    return "created"


def _reconcile_apex_dns_a(
    client: PleskClient,
    zone_domain: str,
    expected_ip: str,
) -> str:
    zone = validate_domain(zone_domain)
    zone_dot = zone + "."
    _, dns_records = client.request_json("GET", f"/dns/records?domain={urllib.parse.quote(zone, safe='')}")
    changed = False
    has_expected = False
    for rec in (dns_records if isinstance(dns_records, list) else []):
        if str(rec.get("type", "")).upper() != "A":
            continue
        host_val = str(rec.get("host", "")).strip().lower()
        if host_val not in ("", zone, zone_dot):
            continue
        if str(rec.get("value", "")).strip() == expected_ip:
            has_expected = True
            continue
        rec_id = rec.get("id")
        if rec_id is not None:
            client.request_json("DELETE", f"/dns/records/{int(rec_id)}")
            changed = True
    if not has_expected:
        client.request_json(
            "POST",
            f"/dns/records?domain={urllib.parse.quote(zone, safe='')}",
            {"type": "A", "host": "", "value": expected_ip, "ttl": 300},
        )
        changed = True
    return "reconciled" if changed else "unchanged"


def _ensure_subdomain_idempotent(
    client: PleskClient,
    *,
    subdomain: str,
    parent_domain: str,
    docroot: str,
    expected_ip: str,
    apply: bool,
) -> Dict[str, Any]:
    try:
        return ensure_subdomain(
            client,
            subdomain=subdomain,
            parent_domain=parent_domain,
            docroot=docroot,
            origin_ip=expected_ip,
            ensure_dns=True,
            apply=apply,
        )
    except PleskPanelError as exc:
        if not (apply and exc.code == "PLS-HTTP-409"):
            raise
        msg = str(exc)
        if "resolves to another server" in msg or "1007" in msg:
            _ensure_dns_a_record(client, parent_domain, subdomain, expected_ip)
            _sync_cloudflaredns(
                client,
                zone_domain=parent_domain,
                target_domain=subdomain,
                parent_domain=parent_domain,
                docroot=docroot,
                expected_ip=expected_ip,
                readd_mode="dns_only",
            )
            time.sleep(5.0)
            try:
                return ensure_subdomain(
                    client,
                    subdomain=subdomain,
                    parent_domain=parent_domain,
                    docroot=docroot,
                    origin_ip=expected_ip,
                    ensure_dns=True,
                    apply=True,
                )
            except PleskPanelError as exc2:
                if exc2.code != "PLS-HTTP-409":
                    raise
        return ensure_subdomain(
            client,
            subdomain=subdomain,
            parent_domain=parent_domain,
            docroot=docroot,
            origin_ip=expected_ip,
            ensure_dns=True,
            apply=True,
        )


def _sync_cloudflaredns(
    client: PleskClient,
    *,
    zone_domain: str,
    target_domain: str,
    parent_domain: Optional[str],
    docroot: str,
    expected_ip: str,
    readd_mode: str = "subdomain",
) -> Dict[str, Any]:
    opener = client.open_panel_opener()
    csrf = _extract_cf_csrf(opener, client.base_url)
    _, listed = _cf_api_request(opener, client.base_url, csrf, "GET", "/api/domain")
    items = listed if isinstance(listed, list) else (listed.get("data") if isinstance(listed, dict) else [])
    entry = next(
        (item for item in (items or []) if isinstance(item, dict) and str(item.get("name", "")).lower() == zone_domain),
        None,
    )

    actions: List[str] = []
    needs_import = (
        entry is None
        or not bool(entry.get("isSyncEnabled"))
        or int(entry.get("lastOperationStatus") or 0) != 2
    )
    if needs_import:
        _cf_api_request(opener, client.base_url, csrf, "POST", "/api/domain/import", {"domainNameList": [zone_domain]})
        actions.append("import")
        if parent_domain:
            if readd_mode == "dns_only":
                _ensure_dns_a_record(client, parent_domain, target_domain, expected_ip)
            else:
                _ensure_subdomain_idempotent(
                    client,
                    subdomain=target_domain,
                    parent_domain=parent_domain,
                    docroot=docroot,
                    expected_ip=expected_ip,
                    apply=True,
                )
            actions.append("readd_subdomain_a")
        else:
            _reconcile_apex_dns_a(client, zone_domain, expected_ip)
            actions.append("reconcile_apex_a")
        _cf_api_request(opener, client.base_url, csrf, "PUT", "/api/domain/autosync/enable", {"domainNameList": [zone_domain]})
        actions.append("autosync_enable")

    _cf_api_request(opener, client.base_url, csrf, "POST", "/api/domain/export", {"domainNameList": [zone_domain]})
    actions.append("export")

    ns_list = query_delegated_ns(zone_domain)
    deadline = time.monotonic() + 60.0
    resolved: List[str] = []
    while time.monotonic() < deadline:
        resolved = query_dns_a(target_domain, nameserver="1.1.1.1")
        if expected_ip in resolved:
            break
        if ns_list:
            auth_ips = query_dns_a(target_domain, nameserver=ns_list[0])
            if expected_ip in auth_ips:
                resolved = auth_ips
                break
        time.sleep(3.0)

    if expected_ip in resolved:
        try:
            subprocess.run(["resolvectl", "flush-caches"], capture_output=True, check=False, timeout=5)
        except (FileNotFoundError, subprocess.SubprocessError):
            pass

    return {
        "zone_domain": zone_domain,
        "actions": actions,
        "delegated_ns": ns_list[:2],
        "resolved_a": resolved,
        "dns_synced": expected_ip in resolved,
    }


def _wait_direct_plesk_dns(
    client: PleskClient,
    *,
    zone_domain: str,
    target_domain: str,
    expected_ip: str,
) -> Dict[str, Any]:
    """Ensure an authoritative A record exists in Plesk BIND without invoking CloudflareDNS."""
    rec_action = _ensure_dns_a_record(client, zone_domain, target_domain, expected_ip)
    deadline = time.monotonic() + 30.0
    resolved: List[str] = []
    while time.monotonic() < deadline:
        resolved = query_dns_a(target_domain, nameserver="1.1.1.1")
        if expected_ip in resolved:
            break
        direct = query_dns_a(target_domain, nameserver=expected_ip)
        if expected_ip in direct:
            resolved = direct
        time.sleep(3.0)
    if expected_ip in resolved:
        try:
            subprocess.run(["resolvectl", "flush-caches"], capture_output=True, check=False, timeout=5)
        except (FileNotFoundError, subprocess.SubprocessError):
            pass
    return {
        "zone_domain": zone_domain,
        "mode": "direct_plesk_dns",
        "a_record": rec_action,
        "resolved_a": resolved,
        "dns_synced": expected_ip in resolved,
    }


def _tls_needs_issue(tls_info: Optional[Dict[str, Any]], tls_err: Optional[str], min_days: int) -> bool:
    if tls_err or not tls_info:
        return True
    if not bool(tls_info.get("covers_host")):
        return True
    days = tls_info.get("days_remaining")
    if days is None or int(days) < min_days:
        return True
    return False


def fast_check_target(
    domain: str,
    expected_ip: str,
    min_days: int,
) -> Tuple[bool, List[str], Optional[Dict[str, Any]], Optional[str]]:
    """Verify public DNS A and TLS locally without touching Plesk API."""
    fqdn = validate_domain(domain)
    public_a = query_dns_a(fqdn, nameserver="1.1.1.1")
    tls_info: Optional[Dict[str, Any]] = None
    tls_err: Optional[str] = None
    try:
        tls_info = probe_tls(fqdn)
    except OSError as exc:
        tls_err = str(exc)
    healthy = (expected_ip in public_a) and (not _tls_needs_issue(tls_info, tls_err, min_days))
    return healthy, public_a, tls_info, tls_err


def ensure_single_target(
    client: Optional[PleskClient],
    *,
    domain: str,
    parent: Optional[str],
    docroot: Optional[str],
    expected_ip: str,
    min_days: int,
    apply: bool,
    force_plesk: bool = False,
) -> Dict[str, Any]:
    fqdn = validate_domain(domain)
    parent_dom = validate_domain(parent) if parent else None
    rel_docroot = validate_relative_docroot(docroot or (fqdn if parent_dom else "httpdocs"))
    zone_dom = parent_dom or fqdn

    fast_ok, public_a, tls_before, tls_err = fast_check_target(fqdn, expected_ip, min_days)
    if not force_plesk and fast_ok:
        return redact_plesk_output(
            {
                "ok": True,
                "healthy": True,
                "applied": False,
                "fast_path": True,
                "plesk_api_called": False,
                "domain": fqdn,
                "parent": parent_dom,
                "expected_ip": expected_ip,
                "public_a": public_a,
                "cloudflaredns": None,
                "letsencrypt": None,
                "tls": tls_before,
            }
        )

    if client is None:
        raise PleskPanelError("PleskClient is required when DNS or TLS needs repair or force_plesk is set.", code="PLS-CLIENT-MISSING")

    top_res = _ensure_top_level_domain(client, zone_dom, expected_ip, apply=apply)
    sub_res: Optional[Dict[str, Any]] = None
    if parent_dom:
        sub_res = _ensure_subdomain_idempotent(
            client,
            subdomain=fqdn,
            parent_domain=parent_dom,
            docroot=rel_docroot,
            expected_ip=expected_ip,
            apply=apply,
        )

    cf_res: Optional[Dict[str, Any]] = None
    if expected_ip not in public_a:
        delegated_ns = query_delegated_ns(zone_dom)
        uses_cf = any("cloudflare" in n.lower() for n in delegated_ns)
        if apply:
            if uses_cf:
                cf_res = _sync_cloudflaredns(
                    client,
                    zone_domain=zone_dom,
                    target_domain=fqdn,
                    parent_domain=parent_dom,
                    docroot=rel_docroot,
                    expected_ip=expected_ip,
                )
            else:
                cf_res = _wait_direct_plesk_dns(
                    client,
                    zone_domain=zone_dom,
                    target_domain=fqdn,
                    expected_ip=expected_ip,
                )
            public_a = query_dns_a(fqdn, nameserver="1.1.1.1")
        else:
            cf_res = {
                "zone_domain": zone_dom,
                "action": "would_sync_cloudflaredns" if uses_cf else "would_ensure_direct_plesk_dns",
                "delegated_ns": delegated_ns[:2],
                "public_a": public_a,
            }

    tls_after = tls_before
    le_res: Optional[Dict[str, Any]] = None
    needs_le = _tls_needs_issue(tls_before, tls_err, min_days)
    if needs_le:
        if apply:
            le_res = issue_letsencrypt(client, domain=fqdn, origin_ip=expected_ip, apply=True)
            for _attempt in range(5):
                time.sleep(3.0)
                try:
                    tls_after = probe_tls(fqdn)
                    tls_err = None
                    if not _tls_needs_issue(tls_after, tls_err, min_days):
                        break
                except OSError as exc:
                    tls_after = {"host": fqdn, "error": str(exc)}
                    tls_err = str(exc)
        else:
            le_res = {"action": "would_issue_letsencrypt", "reason": tls_err or "missing_or_expiring"}

    healthy = (expected_ip in public_a) and (not _tls_needs_issue(tls_after, tls_err, min_days))
    return redact_plesk_output(
        {
            "ok": healthy or (not apply),
            "healthy": healthy,
            "applied": apply,
            "fast_path": False,
            "plesk_api_called": True,
            "domain": fqdn,
            "parent": parent_dom,
            "expected_ip": expected_ip,
            "top_domain": top_res,
            "subdomain": sub_res,
            "public_a": public_a,
            "cloudflaredns": cf_res,
            "letsencrypt": le_res,
            "tls": tls_after if tls_after is not None else {"host": fqdn, "error": tls_err},
        }
    )


def ensure_batch_targets(
    client: PleskClient,
    targets: List[Dict[str, Any]],
    *,
    expected_ip: str,
    min_days: int,
    apply: bool,
    force_plesk: bool = False,
    retry_delay: float = 3.0,
) -> Tuple[bool, List[Dict[str, Any]]]:
    """Process batch targets with per-target error isolation and 429/transient retry."""
    results: List[Dict[str, Any]] = []
    ok = True
    for tgt in targets:
        last_exc: Optional[Exception] = None
        res: Optional[Dict[str, Any]] = None
        for attempt in range(2):
            try:
                res = ensure_single_target(
                    client,
                    domain=tgt["domain"],
                    parent=tgt.get("parent"),
                    docroot=tgt.get("docroot"),
                    expected_ip=expected_ip,
                    min_days=min_days,
                    apply=apply,
                    force_plesk=force_plesk,
                )
                last_exc = None
                break
            except Exception as exc:  # noqa: BLE001
                last_exc = exc
                is_transient = isinstance(exc, (OSError, TimeoutError)) or (
                    isinstance(exc, PleskPanelError) and exc.code in ("PLS-HTTP-429", "PLS-HTTP-502", "PLS-HTTP-503")
                )
                if attempt == 0 and is_transient:
                    time.sleep(retry_delay)
                    continue
                break
        if res is None:
            res = redact_plesk_output(
                {
                    "ok": False,
                    "healthy": False,
                    "applied": apply,
                    "domain": tgt.get("domain"),
                    "error": str(last_exc),
                    "error_code": getattr(last_exc, "code", None),
                }
            )
        results.append(res)
        if not res.get("ok"):
            ok = False
    return ok, results


def _run_registry_mode(args: argparse.Namespace) -> int:
    reg_path = Path(args.registry)
    reg = json.loads(reg_path.read_text(encoding="utf-8"))
    by_host: Dict[str, List[Dict[str, Any]]] = {"plesk": [], "subactor": []}
    skipped: List[Dict[str, str]] = []

    for ch in reg.get("channels", []):
        if ch.get("managed") == "portal-client":
            skipped.append({"domain": str(ch.get("domain")), "reason": "portal-client"})
            continue
        phost = str(ch.get("plesk_host") or "plesk").strip().lower()
        if phost == "external":
            skipped.append({"domain": str(ch.get("domain")), "reason": "external"})
            continue
        if phost not in by_host:
            skipped.append({"domain": str(ch.get("domain")), "reason": f"unknown_host:{phost}"})
            continue
        by_host[phost].append(
            {
                "domain": ch["domain"],
                "parent": ch.get("parent_domain"),
                "docroot": ch["domain"],
            }
        )

    # Also ensure critical shared platform endpoints on primary Plesk host
    extra_domains = [
        {"domain": "get.onitok.com", "parent": "onitok.com", "docroot": "get.onitok.com"},
        {"domain": "api.prototypowanie.pl", "parent": "prototypowanie.pl", "docroot": "api.prototypowanie.pl"},
    ]
    seen_plesk = {t["domain"] for t in by_host["plesk"]}
    for ex in extra_domains:
        if ex["domain"] not in seen_plesk:
            by_host["plesk"].append(ex)

    all_results: List[Dict[str, Any]] = []
    all_ok = True

    lockerless_bin = shutil.which("lockerless") or "/home/tom/.local/bin/lockerless"
    for phost, targets in by_host.items():
        if not targets:
            continue
        preset = HOST_PRESETS[phost]
        expected_ip = preset["expected_ip"]

        needs_plesk: List[Dict[str, Any]] = []
        if args.force_plesk:
            needs_plesk = list(targets)
        else:
            for tgt in targets:
                fast_ok, public_a, tls_info, _tls_err = fast_check_target(
                    tgt["domain"], expected_ip, args.min_days
                )
                if fast_ok:
                    all_results.append(
                        redact_plesk_output(
                            {
                                "ok": True,
                                "healthy": True,
                                "applied": False,
                                "fast_path": True,
                                "plesk_api_called": False,
                                "domain": tgt["domain"],
                                "parent": tgt.get("parent"),
                                "expected_ip": expected_ip,
                                "public_a": public_a,
                                "tls": tls_info,
                            }
                        )
                    )
                else:
                    needs_plesk.append(tgt)

        if not needs_plesk:
            continue

        cmd = [
            lockerless_bin,
            "exec",
            "--name",
            preset["lockerless_name"],
            "--origin",
            preset["lockerless_origin"],
            "--field",
            "api_key",
            "--as",
            "PLESK_KEY",
            "--",
            sys.executable,
            str(Path(__file__).resolve()),
            "--plesk-host",
            phost,
            "--batch-stdin",
            "--min-days",
            str(args.min_days),
        ]
        if args.apply:
            cmd.append("--apply")
        if args.force_plesk:
            cmd.append("--force-plesk")

        proc = subprocess.run(
            cmd,
            input=json.dumps(needs_plesk),
            text=True,
            capture_output=True,
            timeout=600,
            check=False,
        )
        if proc.stdout.strip():
            try:
                parsed = json.loads(proc.stdout)
                if isinstance(parsed, dict) and isinstance(parsed.get("results"), list):
                    all_results.extend(parsed["results"])
                else:
                    all_results.append(parsed)
            except ValueError:
                all_ok = False
                all_results.append({"plesk_host": phost, "ok": False, "stdout": proc.stdout[-1000:]})
        if proc.returncode != 0:
            all_ok = False
            if proc.stderr.strip():
                all_results.append({"plesk_host": phost, "ok": False, "stderr": proc.stderr[-1000:]})

    summary = {
        "ok": all_ok,
        "applied": bool(args.apply),
        "checked_count": len(all_results),
        "healthy_count": sum(1 for r in all_results if r.get("healthy") is True),
        "fast_path_count": sum(1 for r in all_results if r.get("fast_path") is True),
        "skipped": skipped,
        "results": all_results,
    }
    print(json.dumps(redact_plesk_output(summary), indent=2, ensure_ascii=False))
    return 0 if all_ok else 1


def main() -> int:
    parser = argparse.ArgumentParser(description="Ensure Plesk domain/subdomain, CloudflareDNS sync, and Let's Encrypt TLS.")
    parser.add_argument("--plesk-host", choices=sorted(HOST_PRESETS.keys()), default="plesk")
    parser.add_argument("--domain", help="Single target FQDN to ensure/check")
    parser.add_argument("--parent", help="Parent domain on Plesk if target is a subdomain")
    parser.add_argument("--docroot", help="Relative docroot inside parent vhost (defaults to subdomain FQDN)")
    parser.add_argument("--expected-ip", help="Override expected IPv4 address")
    parser.add_argument("--min-days", type=int, default=21, help="Re-issue cert if remaining days < min-days")
    parser.add_argument("--apply", action="store_true", help="Apply missing domain, DNS sync, and Let's Encrypt cert")
    parser.add_argument("--force-plesk", action="store_true", help="Bypass fast-path and query Plesk API even when DNS+TLS are healthy")
    parser.add_argument("--registry", help="Audit/heal all managed channels in channels.registry.json via Lockerless")
    parser.add_argument("--batch-stdin", action="store_true", help="Read JSON array of {domain,parent,docroot} from stdin")
    args = parser.parse_args()

    if args.registry:
        return _run_registry_mode(args)

    preset = HOST_PRESETS[args.plesk_host]
    expected_ip = args.expected_ip or preset["expected_ip"]

    if args.batch_stdin:
        client = PleskClient(preset["plesk_domain"])
        targets = json.loads(sys.stdin.read() or "[]")
        ok, results = ensure_batch_targets(
            client,
            targets,
            expected_ip=expected_ip,
            min_days=args.min_days,
            apply=bool(args.apply),
            force_plesk=bool(args.force_plesk),
        )
        print(json.dumps({"ok": ok, "plesk_host": args.plesk_host, "results": results}, indent=2, ensure_ascii=False))
        return 0 if ok else 1

    if not args.domain:
        parser.error("Provide --domain, --registry, or --batch-stdin.")

    client = PleskClient(preset["plesk_domain"])
    res = ensure_single_target(
        client,
        domain=args.domain,
        parent=args.parent,
        docroot=args.docroot,
        expected_ip=expected_ip,
        min_days=args.min_days,
        apply=bool(args.apply),
        force_plesk=bool(args.force_plesk),
    )
    print(json.dumps(res, indent=2, ensure_ascii=False))
    return 0 if res.get("ok") else 1


if __name__ == "__main__":
    raise SystemExit(main())
