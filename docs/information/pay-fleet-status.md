# Status floty płatności i dystrybucji (`prototypowanie/api-prototypowanie-pl`)

## Podsumowanie architektury

Centralny router [`https://api.prototypowanie.pl`](https://api.prototypowanie.pl) agreguje żądania płatności jednorazowych oraz subskrypcji ze wszystkich kanałów `pay-[domena]-com`, stosując podpisane żądania HMAC (`X-Channel-Id`, `X-Router-Timestamp`, `X-Router-Signature`) oraz logowanie użytkowników przez PersonAuth OIDC PKCE (`https://personauth.com`).

- **Geo-routing (`GeoRouter.php`):**
  - `PL` -> podmiot `prototypowanie.pl (Polska)`, `PLN`, `23%` VAT (`2300 bps`).
  - `EU` -> `EUR`, `0%` Reverse Charge z poprawnym VAT-UE albo `23%` bez VAT-UE.
  - `GLOBAL` -> `USD`, `0%` eksport.
- **Buforowane wyszukiwanie firm (`CompanyLookupRouter.php` + `CompanyCacheStore.php`):**
  - Kolejka adapterów: MF Wykaz VAT -> GUS BIR1 -> CEIDG v3 -> EU VIES -> KRS API, z SQLite WAL i circuit breakerem.
  - Endpoint `GET /api.php?op=company/providers` zwraca zagregowaną telemetrię cache (`cache_stats`: `entries_total`, `total_cache_hits`, `fresh_entries`, `stale_entries`, `last_lookup_at`) bez ujawniania PII podatników.

## Flota kanałów (`config/channels.registry.json`, 65 wpisów)

| Host / Hosting | Kanały `pay.*` i usługi współdzielone | Bramka autoryzacji |
| --- | --- | --- |
| `plesk` (`217.160.250.222`) | `pay.onitok.com`, `pay.oqlos.com`, `pay.lockerless.com`, `pay.oqllm.com`, `pay.cotermin.com`, `pay.personauth.com`, `pay.cotutorial.com`, `pay.twinerd.com`, `pay.dockuri.com`, `pay.prototypowanie.pl`, `pay.heyasa.com`, `pay.tellmesh.com`, `pay.digitname.com`, `pay.kvmouse.com`, `pay.meshmos.com`, `pay.multigit.com`, `pay.onmykey.com`, `pay.taskinity.com`, `pay.markpact.com`, `pay.pagevm.com`, `pay.broadcaster.pl`, `pay.biomatyk.pl`, `pay.quadarms.com`, `pay.2usbc.com`, `pay.telemonit.pl`, `pay.wellmanifest.com`, `pay.uripot.com`, `pay.szybkawycena.pl`, `pay.streamware.pl`, `pay.deployment.pl`, `pay.estymacja.pl`, `pay.gitops.pl`, `pay.publishing.pl`, `pay.rutyny.pl`, `pay.anonimizacja.pl`, `pay.biomatyka.pl`, `pay.hejasa.com`, `pay.svgdoc.com` + `api.prototypowanie.pl` + `admin.prototypowanie.pl` + `get.onitok.com` + `user.onitok.com` | PersonAuth PKCE (root `401` dla kanałów `pay.*`; `get.onitok.com` ma publiczny landing `200` i chronione API wydań `.deb` `401`) |
| `subactor` (`87.106.87.183`) | `pay.subactor.com`, `pay.founder.pl`, `pay.clikvm.com`, `pay.broxeen.com`, `pay.semcod.com`, `pay.mask.services`, `pay.exef.pl`, `pay.urirun.com`, `pay.nonflow.com`, `pay.ifuri.com`, `pay.detax.pl`, `pay.persony.pl`, `pay.idcard.pl`, `pay.prototypowy.pl`, `pay.coru.dev`, `pay.automatyzacjaprocesow.pl`, `pay.autonomicznosc.pl`, `pay.maskuj.pl`, `pay.prototyp3d.pl`, `pay.dorywcze.pl`, `pay.teleoperator.pl`, `pay.sub.actor`, `pay.obslugabiurowa.pl`, `pay.cybermysz.pl`, `pay.kvmat.com` | PersonAuth PKCE (root `401`) |
| `external` (`31.70.143.182`) | `pay.clonerd.com` | Legacy `200` (bez sekretu HMAC routera; w trakcie wyrównania) |

**Zablokowane zewnętrznym DNS (poza strefami Plesk/Cloudflare):**
- `pay.pro-llama.com` (brak rekordu `A`, zewnętrzny rejestrator)

## Samonaprawa domen i certyfikatów TLS

Narzędzie [`tools/ensure_plesk_domain_tls.py`](../../tools/ensure_plesk_domain_tls.py) wykorzystuje [`cotutorial.plesk_panel`](https://github.com/cotutorial/cotutorial) oraz `lockerless exec` (bez jawnych kluczy), z automatycznym wyszukiwaniem ścieżki `cotutorial` dla zewnętrznych środowisk `pytest` (`PLF-006`):

1. **Fast-path (`fast_check_target`):** weryfikuje publiczny DNS (`1.1.1.1`) i ważność certyfikatu TLS bez wywoływania API Pleska, eliminując ryzyko `PLS-HTTP-429`.
2. **Pełny provisioning (`--apply` / niezgodność):** tworzy brakującą domenę główną (`POST /api/v2/domains`) lub subdomenę (`ensure_subdomain` z obsługą `PLS-HTTP-409` oraz nadpisaniem wildcarda `code 1007` w DNS), synchronizuje strefę przez `cloudflaredns` (`import -> readd_subdomain_a -> autosync_enable -> export`) dla domen delegowanych do Cloudflare albo bezpośrednio przez autorytatywny BIND Pleska (`_wait_direct_plesk_dns`) dla stref na `ns1/ns2.<domena>`, czyści lokalny cache (`resolvectl flush-caches`) i wystawia certyfikat Let's Encrypt z odczekaniem przeładowania nginx.

## Pętla autonomiczna (`cotutorial`, `koru`, `willman`, `subactor`)

- **`cotutorial-pay-fleet-watch.timer`**: cykliczny watchdog HTTP + TLS + Lockerless co 15 min dla 66 domen / 133 sensorów (log UriBus w `.subactor/recovery/cotutorial-watch-fleet.jsonl`).
- **`cotutorial-pay-fleet-enqueue.timer` + `cotutorial-queue-loop.service`**: kolejka `live:pay-fleet` uruchamiająca co 2h testy routera, samonaprawę DNS/TLS (`ensure_plesk_domain_tls.py --registry ... --apply`) i sondy LIVE.
- **`koru-lane-pay-router.service`**: ciągły tor `koru` (`--autopilot-ide opencode`) z bramkami `regix.yaml`, `testql-scenarios/router-health.yaml` i `wup.yaml`.
- **`willman-hub.service` / `subactor-supervisor.service` / `subactor-hostguard.timer`**: orkiestracja wieloprojektowa i ochrona zasobów hosta.
