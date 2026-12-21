#!/usr/bin/env python3
# SPDX-License-Identifier: Apache-2.0
"""Mocked unit tests for tools/ensure_plesk_domain_tls.py."""

from __future__ import annotations

import sys
import unittest
from pathlib import Path
from unittest import mock

TOOLS_DIR = Path(__file__).resolve().parent.parent / "tools"
if str(TOOLS_DIR) not in sys.path:
    sys.path.insert(0, str(TOOLS_DIR))

import ensure_plesk_domain_tls as healer  # noqa: E402

PleskPanelError = healer.PleskPanelError


class EnsurePleskDomainTlsTests(unittest.TestCase):
    def test_top_level_domain_dry_run_and_create(self) -> None:
        client = mock.MagicMock()
        client.get_domain.return_value = None

        dry = healer._ensure_top_level_domain(client, "example.com", "217.160.250.222", apply=False)
        self.assertEqual(dry["action"], "would_create")
        client.request_json.assert_not_called()

        client.request_json.return_value = (201, {"id": 77})
        created = healer._ensure_top_level_domain(client, "example.com", "217.160.250.222", apply=True)
        self.assertEqual(created["action"], "created")
        self.assertEqual(created["id"], 77)
        client.request_json.assert_called_once()
        method, path, payload = client.request_json.call_args.args
        self.assertEqual((method, path), ("POST", "/domains"))
        self.assertEqual(payload["ipv4"], ["217.160.250.222"])

    @mock.patch.object(healer, "ensure_subdomain")
    def test_subdomain_409_retries_once_idempotently(self, mock_ensure: mock.Mock) -> None:
        client = mock.MagicMock()
        mock_ensure.side_effect = [
            PleskPanelError("DNS A exists", code="PLS-HTTP-409"),
            {"ok": True, "action": "unchanged"},
        ]

        res = healer._ensure_subdomain_idempotent(
            client,
            subdomain="pay.example.com",
            parent_domain="example.com",
            docroot="pay.example.com",
            expected_ip="87.106.87.183",
            apply=True,
        )
        self.assertTrue(res["ok"])
        self.assertEqual(mock_ensure.call_count, 2)

    @mock.patch.object(healer, "query_dns_a", return_value=["87.106.87.183"])
    @mock.patch.object(healer, "query_delegated_ns", return_value=["hans.ns.cloudflare.com"])
    @mock.patch.object(healer, "_ensure_subdomain_idempotent", return_value={"ok": True})
    @mock.patch.object(healer, "_extract_cf_csrf", return_value="csrf-token")
    @mock.patch.object(healer, "_cf_api_request")
    def test_cloudflaredns_sync_sequence_when_unsynced(
        self,
        mock_cf: mock.Mock,
        _mock_csrf: mock.Mock,
        mock_sub: mock.Mock,
        _mock_ns: mock.Mock,
        _mock_dns: mock.Mock,
    ) -> None:
        client = mock.MagicMock()
        client.base_url = "https://subactor.com:8443"
        mock_cf.side_effect = [
            (200, [{"name": "example.com", "isSyncEnabled": False, "lastOperationStatus": 3}]),
            (201, {}),
            (202, {}),
            (201, {}),
        ]

        res = healer._sync_cloudflaredns(
            client,
            zone_domain="example.com",
            target_domain="pay.example.com",
            parent_domain="example.com",
            docroot="pay.example.com",
            expected_ip="87.106.87.183",
        )
        self.assertTrue(res["dns_synced"])
        self.assertEqual(res["actions"], ["import", "readd_subdomain_a", "autosync_enable", "export"])
        mock_sub.assert_called_once()

    @mock.patch.object(healer.time, "sleep")
    @mock.patch.object(healer, "issue_letsencrypt", return_value={"ok": True, "applied": True})
    @mock.patch.object(healer, "probe_tls")
    @mock.patch.object(healer, "query_dns_a", return_value=["217.160.250.222"])
    @mock.patch.object(healer, "_ensure_subdomain_idempotent", return_value={"ok": True})
    @mock.patch.object(healer, "_ensure_top_level_domain", return_value={"action": "unchanged"})
    def test_ensure_single_target_issues_cert_only_when_needed(
        self,
        _mock_top: mock.Mock,
        _mock_sub: mock.Mock,
        _mock_dns: mock.Mock,
        mock_probe: mock.Mock,
        mock_le: mock.Mock,
        _mock_sleep: mock.Mock,
    ) -> None:
        client = mock.MagicMock()

        # Healthy DNS + TLS with force_plesk=False -> fast-path skips Plesk API completely
        mock_probe.return_value = {"host": "pay.example.com", "covers_host": True, "days_remaining": 60}
        fast = healer.ensure_single_target(
            client,
            domain="pay.example.com",
            parent="example.com",
            docroot="pay.example.com",
            expected_ip="217.160.250.222",
            min_days=21,
            apply=True,
            force_plesk=False,
        )
        self.assertTrue(fast["healthy"])
        self.assertTrue(fast["fast_path"])
        self.assertFalse(fast["plesk_api_called"])
        client.get_domain.assert_not_called()
        mock_le.assert_not_called()

        # Healthy cert with force_plesk=True -> audits Plesk API but skips issue_letsencrypt
        healthy = healer.ensure_single_target(
            client,
            domain="pay.example.com",
            parent="example.com",
            docroot="pay.example.com",
            expected_ip="217.160.250.222",
            min_days=21,
            apply=True,
            force_plesk=True,
        )
        self.assertTrue(healthy["healthy"])
        self.assertFalse(healthy["fast_path"])
        self.assertTrue(healthy["plesk_api_called"])
        mock_le.assert_not_called()

        # Failing TLS probe -> issues Let's Encrypt and re-probes until valid
        mock_probe.side_effect = [
            OSError("self-signed certificate"),
            {"host": "pay.example.com", "covers_host": True, "days_remaining": 89},
        ]
        healed = healer.ensure_single_target(
            client,
            domain="pay.example.com",
            parent="example.com",
            docroot="pay.example.com",
            expected_ip="217.160.250.222",
            min_days=21,
            apply=True,
        )
        self.assertTrue(healed["healthy"])
        self.assertEqual(healed["tls"]["days_remaining"], 89)
        mock_le.assert_called_once()

    @mock.patch.object(healer.time, "sleep")
    @mock.patch.object(healer, "ensure_single_target")
    def test_batch_isolates_errors_and_retries_429(
        self,
        mock_single: mock.Mock,
        mock_sleep: mock.Mock,
    ) -> None:
        client = mock.MagicMock()
        mock_single.side_effect = [
            PleskPanelError("rate limit", code="PLS-HTTP-429"),
            {"ok": True, "healthy": True, "domain": "a.example.com"},
            RuntimeError("unexpected failure"),
        ]
        ok, results = healer.ensure_batch_targets(
            client,
            [{"domain": "a.example.com"}, {"domain": "b.example.com"}],
            expected_ip="217.160.250.222",
            min_days=21,
            apply=True,
            retry_delay=0.01,
        )
        self.assertFalse(ok)
        self.assertEqual(len(results), 2)
        self.assertTrue(results[0]["ok"])
        self.assertFalse(results[1]["ok"])
        self.assertEqual(results[1]["domain"], "b.example.com")
        mock_sleep.assert_called_once()

    @mock.patch.object(healer.time, "sleep")
    @mock.patch.object(healer, "_sync_cloudflaredns", return_value={"dns_synced": True})
    @mock.patch.object(healer, "_ensure_dns_a_record", return_value="created")
    @mock.patch.object(healer, "ensure_subdomain")
    def test_subdomain_1007_resolves_to_another_server_precreates_dns(
        self,
        mock_ensure: mock.Mock,
        mock_dns_rec: mock.Mock,
        mock_cf_sync: mock.Mock,
        _mock_sleep: mock.Mock,
    ) -> None:
        client = mock.MagicMock()
        mock_ensure.side_effect = [
            PleskPanelError("Incorrect name pay.nonflow.com. Cannot use the domain name because it resolves to another server. code 1007", code="PLS-HTTP-409"),
            {"ok": True, "action": "created"},
        ]
        res = healer._ensure_subdomain_idempotent(
            client,
            subdomain="pay.nonflow.com",
            parent_domain="nonflow.com",
            docroot="pay.nonflow.com",
            expected_ip="87.106.87.183",
            apply=True,
        )
        self.assertTrue(res["ok"])
        mock_dns_rec.assert_called_once_with(client, "nonflow.com", "pay.nonflow.com", "87.106.87.183")
        mock_cf_sync.assert_called_once()
        self.assertEqual(mock_cf_sync.call_args.kwargs["readd_mode"], "dns_only")
        self.assertEqual(mock_ensure.call_count, 2)

    @mock.patch.object(healer.time, "sleep")
    @mock.patch.object(healer, "issue_letsencrypt", return_value={"ok": True, "applied": True})
    @mock.patch.object(healer, "probe_tls")
    @mock.patch.object(healer, "_wait_direct_plesk_dns", return_value={"mode": "direct_plesk_dns", "dns_synced": True})
    @mock.patch.object(healer, "_sync_cloudflaredns")
    @mock.patch.object(healer, "query_delegated_ns", return_value=["ns1.streamware.pl", "ns2.streamware.pl"])
    @mock.patch.object(healer, "query_dns_a")
    @mock.patch.object(healer, "_ensure_subdomain_idempotent", return_value={"ok": True})
    @mock.patch.object(healer, "_ensure_top_level_domain", return_value={"action": "unchanged"})
    def test_direct_plesk_ns_skips_cloudflaredns(
        self,
        _mock_top: mock.Mock,
        _mock_sub: mock.Mock,
        mock_dns_a: mock.Mock,
        _mock_ns: mock.Mock,
        mock_cf: mock.Mock,
        mock_direct: mock.Mock,
        mock_probe: mock.Mock,
        mock_le: mock.Mock,
        _mock_sleep: mock.Mock,
    ) -> None:
        client = mock.MagicMock()
        mock_dns_a.side_effect = [[], ["217.160.250.222"]]
        mock_probe.side_effect = [
            OSError("connection refused"),
            {"host": "pay.streamware.pl", "covers_host": True, "days_remaining": 89},
        ]

        res = healer.ensure_single_target(
            client,
            domain="pay.streamware.pl",
            parent="streamware.pl",
            docroot="pay.streamware.pl",
            expected_ip="217.160.250.222",
            min_days=21,
            apply=True,
        )
        self.assertTrue(res["healthy"])
        mock_direct.assert_called_once()
        mock_cf.assert_not_called()
        mock_le.assert_called_once()

    @mock.patch.object(healer, "query_dns_a", return_value=["217.160.250.222"])
    @mock.patch.object(healer, "query_delegated_ns", return_value=["apollo.ns.cloudflare.com"])
    @mock.patch.object(healer, "_extract_cf_csrf", return_value="csrf-token")
    @mock.patch.object(healer, "_cf_api_request")
    def test_cloudflaredns_apex_import_reconciles_stale_a_record(
        self,
        mock_cf: mock.Mock,
        _mock_csrf: mock.Mock,
        _mock_ns: mock.Mock,
        _mock_dns: mock.Mock,
    ) -> None:
        client = mock.MagicMock()
        client.base_url = "https://prototypowanie.pl:8443"
        client.request_json.side_effect = [
            (200, [{"id": 101, "type": "A", "host": "example.com.", "value": "194.164.49.193"}]),
            (200, {"status": "success"}),
            (201, {"id": 102}),
        ]
        mock_cf.side_effect = [
            (200, []),
            (201, {}),
            (202, {}),
            (201, {}),
        ]

        res = healer._sync_cloudflaredns(
            client,
            zone_domain="example.com",
            target_domain="example.com",
            parent_domain=None,
            docroot="httpdocs",
            expected_ip="217.160.250.222",
        )
        self.assertTrue(res["dns_synced"])
        self.assertEqual(res["actions"], ["import", "reconcile_apex_a", "autosync_enable", "export"])
        self.assertEqual(client.request_json.call_args_list[1].args, ("DELETE", "/dns/records/101"))
        self.assertEqual(
            client.request_json.call_args_list[2].args,
            ("POST", "/dns/records?domain=example.com", {"type": "A", "host": "", "value": "217.160.250.222", "ttl": 300}),
        )


if __name__ == "__main__":
    unittest.main()
