# Audyt `premium.pl` i Plesk `prototypowanie.pl` oraz naprawa PersonAuth PKCE

## 1. Naprawa błędu PersonAuth `HTTP 401 invalid_client` (`pay.idcard.pl` i 21 kanałów)

Podczas callbacku OIDC `https://pay.idcard.pl/auth-callback.php` dostawca `https://personauth.com/oauth/token` zwracał `HTTP 401 invalid_client` (`Błędne uwierzytelnienie klienta.`).

- **Przyczyna źródłowa:** w konfiguracji PersonAuth na serwerze `plesk` (`/var/www/vhosts/personauth.com/private/personauth.config.php`) 22 publiczne klienty PKCE z fal 3–7 miały zapisany klucz `'secret_sha256' => ''`. Ponieważ `Provider.php` sprawdza `isset($client['secret_sha256'])`, pusty ciąg znaków był traktowany jako wymóg uwierzytelnienia klienta poufnego.
- **Wdrożona poprawka:** atomowo usunięto puste klucze `'secret_sha256' => ''` dla wszystkich 22 kanałów PKCE (`FIXED_COUNT=22`, `BROKEN_EMPTY_REMAINING=0`, `PUBLIC_COUNT=58`, `CONFIDENTIAL_COUNT=11`, `TOTAL=69`), bez naruszania 11 klientów poufnych z niepustym hashem.
- **Weryfikacja LIVE:**
  - `POST https://personauth.com/oauth/token` dla **44/44** publicznych klientów PKCE (42 aktywnych kanałów `pay.*` z PKCE + `user-onitok-com` + `get-onitok-com`, w tym `pay-idcard-pl`) zwraca `HTTP 400 invalid_grant` zamiast `401 invalid_client`.
  - Do [enqueue_pay_fleet_tasks.py](../../tools/enqueue_pay_fleet_tasks.py) dodano stałą regresyjną sondę PKCE (`run_live_probe()` -> `LIVE_PROBE_OK router=PL/EU/GLOBAL intents=401 pkce=400/invalid_grant get.onitok.com/healthz=200 releases=401`).

## 2. Stan Pleska `prototypowanie.pl` (`217.160.250.222`)

Audyt 313 rekordów domen/subdomen na hoście `plesk` (`217.160.250.222`):

- **Domena główna `prototypowanie.pl` i jej subdomeny:**
  - Strefa CloudflareDNS w Plesku: `CFStatus=active`, `isSyncEnabled=True`, `lastOperationStatus=2` (eksport poprawny), NS `apollo.ns.cloudflare.com, rita.ns.cloudflare.com`.
  - Publiczne DNS (`1.1.1.1`) i HTTPS dla `prototypowanie.pl` (`301`), `www` (`200`), `api` (`200`, `registered_channels_count: 44`), `pay` (`401`), `1`, `2`, `2025`, `heyasa`, `prezentacja` (`200`) wskazują na `217.160.250.222` z ważnym TLS.
- **Certyfikaty TLS hostowanych domen:** wszystkie **175/175** domen i subdomen na Plesku wskazujących publicznie na `217.160.250.222` posiadają zaufany certyfikat TLS ważny >= 21 dni (`BAD_TLS_217=0`).
- **Naprawa strefy `publishing.pl`:** usunięto nieaktualny rekord `A` dla `www.publishing.pl.` (`82.165.206.162`, ID `6713`) i dodano `CNAME www.publishing.pl -> publishing.pl.` (ID `31227`), dzięki czemu wszystkie 5 stref `premium.pl` przeszły kontrolę autorytatywną `delegation()`.

## 3. Audyt `premium.pl` i cutover w sklonowanej przeglądarce Twinerd (`cotutorial` + CDP `9333`)

Sesję przeglądarki sklonowano poleceniem `cotutorial twinerd clone-browser` i uruchomiono przez `cotutorial twinerd launch-browser` na `DISPLAY=:99` (CDP `127.0.0.1:9333`, noVNC `http://127.0.0.1:37851/vnc.html?autoconnect=true&resize=scale`), logując się przez `cotutorial.curllm_bridge.premium_access` + Lockerless (z zapisem surowego wyniku w `.subactor/recovery/premium-plesk-audit.json`).

Wśród **63** domen na koncie `premium.pl`:

- **10 domen na Plesku `217.160.250.222` z inną delegacją (bez zmian):** 9 na Cloudflare (`anonimizacja.pl`, `broadcaster.pl`, `dozorcy.pl`, `prototyp.com.pl`, `prototyping.pl`, `prototypowanie.pl`, `rutyny.pl`, `szybkawycena.pl`, `teleoperator.pl`) + `codereview.pl` (`ddregistrar.pl`).
- **10 domen na hoście `subactor` (`87.106.87.183`):** wszystkie 10 już delegowane do Cloudflare (`automatyzacjaprocesow.pl`, `autonomicznosc.pl`, `dorywcze.pl`, `founder.pl`, `idcard.pl`, `maskuj.pl`, `persony.pl`, `prototyp3d.pl`, `prototypowy.pl`, `systemyautonomiczne.pl`).
- **38 domen zaparkowanych/giełdowych:** poza Pleskiem i Subactorem (bez zmian).
- **5 domen na Plesku `217.160.250.222` z delegacją `ns1.premium.pl, ns2.premium.pl` (wykonany cutover):**

| Domena | Glue `ns1`/`ns2` -> `217.160.250.222` | Delegacja w `premium.pl` | Propagacja NASK (`.pl`) | TLS Let's Encrypt (apex + `www`) |
| --- | --- | --- | --- | --- |
| `deployment.pl` | `registrar_verified` (`readback: ns1=True, ns2=True`) | `registrar_verified` (`readback: True`) | `dns_confirmed` (`a-dns.pl` & `f-dns.pl`) | LIVE `HTTPS=200` (certyfikat 89 dni, do `Mar 21 2027 GMT`) |
| `estymacja.pl` | `registrar_verified` (`readback: ns1=True, ns2=True`) | `registrar_verified` (`readback: True`) | `dns_confirmed` (`a-dns.pl` & `f-dns.pl`) | Odblokowano w Plesku + SSL wł., LIVE `HTTPS=301/200` (`estymacja.pl`, `www.estymacja.pl`, `logo.estymacja.pl` — 89 dni) |
| `gitops.pl` | `registrar_verified` (`readback: ns1=True, ns2=True`) | `registrar_verified` (`readback: True`) | `dns_confirmed` (`a-dns.pl` & `f-dns.pl`) | Odblokowano w Plesku + wyłączono stary autosync CF, LIVE `HTTPS=200` (89 dni) |
| `publishing.pl` | `registrar_verified` (`readback: ns1=True, ns2=True`) | `registrar_verified` (`readback: True`) | `dns_confirmed` (`a-dns.pl` & `f-dns.pl`) | Naprawiono `www` `CNAME` + LIVE `HTTPS=200` (89 dni) |
| `streamware.pl` | `registrar_verified` (`302` HTTP dla obu) | `registrar_verified` (`readback: True`) | `dns_confirmed` (`a-dns.pl` & `f-dns.pl`) | Wyłączono stary autosync CF + LIVE `HTTPS=200` (89 dni); uruchomiono kanał LIVE **`pay.streamware.pl`** (Wave 8) |

## 4. Domknięcie luk DNS/TLS na hostach `plesk` i `subactor` oraz uruchomienie `pay.streamware.pl`

- **`plesk` (`217.160.250.222`):** wyeksportowano strefy DNS i wystawiono certyfikaty Let's Encrypt dla `uri.digitname.com`, `url.digitname.com` oraz `logo.estymacja.pl`; końcowy audyt bezpośredni całego hosta potwierdził **`BAD_TLS=0`**.
- **`subactor` (`87.106.87.183`):** bezpośrednia weryfikacja przez publiczne IP DNS `1.1.1.1` potwierdziła **`93/93` OK (`BAD_TLS=0`)**, w tym ważne certyfikaty dla `download.mask.services` oraz `status.mask.services` (aż do `Mar 7 2027 GMT`; błędy przy rozwiązywaniu z hosta lokalnego wynikały wyłącznie ze starych wpisów `/etc/hosts` przypiętych do `217.160.250.222`).
- **Wave 8 (`stream-ware/pay-streamware-pl`):** po potwierdzeniu propagacji `streamware.pl` rozszerzono [`ensure_plesk_domain_tls.py`](../../tools/ensure_plesk_domain_tls.py) o bezpośrednią ścieżkę BIND (`_wait_direct_plesk_dns`), utworzono i wdrożono kanał [`https://pay.streamware.pl`](https://pay.streamware.pl) (`healthz=200`, bramka `401`, PKCE `400 invalid_grant`, sparowany HMAC `404`), zintegrowano klienta w `stream-ware/streamware` i zaktualizowano centralny router do **`45` kanałów**.

## 5. Remediacja DNS/TLS (`publishing.pl`, `teleoperator.pl`, `systemyautonomiczne.pl`) i Wave 9 (`10` kanałów LIVE)

- **Usunięcie starego wildcarda `*.publishing.pl.` (`plesk` `217.160.250.222`):** przez API Pleska (`DELETE /dns/records/6717`) usunięto nieaktualny rekord `A *.publishing.pl. -> 82.165.206.162`, odblokowując czyste rekordy subdomen w strefie BIND `publishing.pl`.
- **Naprawa `teleoperator.pl` (`subactor` `87.106.87.183`):** wyeksportowano strefę CloudflareDNS (`87.106.87.183`) i wystawiono przez API Pleska certyfikat Let's Encrypt ważny 89 dni (`Mar 21 2027 GMT`), przywracając `HTTPS 200` dla [`https://teleoperator.pl`](https://teleoperator.pl).
- **Diagnostyka `systemyautonomiczne.pl` (`subactor`):** w NASK domena wskazuje na `addyson.ns.cloudflare.com, roman.ns.cloudflare.com`, lecz autorytatywne serwery Cloudflare zwracają `REFUSED` (strefa nieaktywna lub usunięta z konta Cloudflare) — wymaga aktywacji strefy po stronie Cloudflare lub przełączenia delegacji NS.
- **Wave 9 (`10` nowych kanałów `pay.*` LIVE -> `55` wpisów w rejestrze / `54` kanały `pay.*` + `user.onitok.com`):**
  - `subactor` (`87.106.87.183`, CloudflareDNS): `subactor/pay-coru-dev` (`pay.coru.dev`), `subactor/pay-automatyzacjaprocesow-pl` (`pay.automatyzacjaprocesow.pl`), `subactor/pay-autonomicznosc-pl` (`pay.autonomicznosc.pl`), `subactor/pay-maskuj-pl` (`pay.maskuj.pl`), `prototypowanie/pay-prototyp3d-pl` (`pay.prototyp3d.pl`), `founder-pl/pay-dorywcze-pl` (`pay.dorywcze.pl`).
  - `plesk` (`217.160.250.222`, bezpośredni BIND Pleska): `prototypowanie/pay-deployment-pl` (`pay.deployment.pl`), `prototypowanie/pay-estymacja-pl` (`pay.estymacja.pl`), `prototypowanie/pay-gitops-pl` (`pay.gitops.pl`), `prototypowanie/pay-publishing-pl` (`pay.publishing.pl`).
  - Wszystkie `10` kanałów otrzymały certyfikaty Let's Encrypt (89 dni), rejestrację PersonAuth PKCE bez `secret_sha256` (`10/10` -> `400 invalid_grant`), sparowane sekrety HMAC w routerze (`10/10` -> `404` dla nieistniejącego intentu) oraz weryfikację `healthz=200` / bramka `401`.
- **Integracja kliencka `coru-agent/coru-dev`:** dodano moduł `pay-coru-dev/{channel.json,router.php,test_pay_channel.php}` (przetestowany `PASS`, wypchnięty na `origin/main`) oraz rozszerzono watchdog `cotutorial-pay-fleet-watch.service` do **56 domen / 113 sensorów**.

## 6. Uzgadnianie stref apex CloudflareDNS, Wave 10 (`10` kanałów LIVE -> `65` wpisów) i pełny audyt TLS

- **Rozszerzenie [`tools/ensure_plesk_domain_tls.py`](../../tools/ensure_plesk_domain_tls.py):** dodano funkcję `_reconcile_apex_dns_a`, która podczas importu strefy CloudflareDNS bez `parent_domain` usuwa nieaktualne rekordy `A` dla domeny głównej i zapisuje właściwy adres IP hosta (pokryte testem jednostkowym `test_cloudflaredns_apex_import_reconciles_stale_a_record` w [`test_ensure_plesk_domain_tls.py`](../../tests/test_ensure_plesk_domain_tls.py), `8 passed`).
- **Audyt `mediainspect.com`, `medianon.com`, `videoinspect.com` (`plesk`):** `_reconcile_apex_dns_a` oraz eksport CloudflareDNS poprawnie przełączyły wszystkie 3 rekordy apex `A` z `194.164.49.193` na `217.160.250.222`. Wstępne wywołanie Let's Encrypt HTTP-01 (`sslit`) zatrzymuje się jednak na `www.<domena>` (`2606:50c0:8000-8003::153` — `404`), ponieważ subdomeny `www` i `*` są celowo delegowane przez `CNAME` na GitHub Pages (`mediainspect.github.io.`, `medianon-com.github.io.`, `videoinspect.github.io.`); nie naruszano tych delegacji `CNAME`.
- **Pełny przegląd TLS na obu serwerach:** na `subactor` (`87.106.87.183`) `100/100` żywych hostów ma ważne certyfikaty (`bad=0`); na `plesk` (`217.160.250.222`) `186/186` realnych domen przeszło pomyślnie (jedynie wewnętrzny wpis wildcardowy `_.markpact.com`).
- **Wave 10 (`10` nowych kanałów `pay.*` LIVE -> `65` wpisów w rejestrze / `64` kanały `pay.*` + `user.onitok.com`):**
  - `subactor` (`87.106.87.183`, CloudflareDNS): `subactor/pay-teleoperator-pl` (`pay.teleoperator.pl`), `subactor/pay-sub-actor` (`pay.sub.actor`), `founder-pl/pay-obslugabiurowa-pl` (`pay.obslugabiurowa.pl`), `kvmouse/pay-cybermysz-pl` (`pay.cybermysz.pl`), `kvmouse/pay-kvmat-com` (`pay.kvmat.com`).
  - `plesk` (`217.160.250.222`, CloudflareDNS): `prototypowanie/pay-rutyny-pl` (`pay.rutyny.pl`), `subactor/pay-anonimizacja-pl` (`pay.anonimizacja.pl`), `biomatyk/pay-biomatyka-pl` (`pay.biomatyka.pl`), `heyasa/pay-hejasa-com` (`pay.hejasa.com`), `prototypowanie/pay-svgdoc-com` (`pay.svgdoc.com`).
  - Wszystkie `10` kanałów otrzymały certyfikaty Let's Encrypt na 89 dni (`Mar 21 2027 GMT`), rejestrację PersonAuth PKCE bez `secret_sha256` (`PERSONAUTH_CLIENTS_TOTAL=91`, `10/10` -> `400 invalid_grant`), sparowane sekrety HMAC (`TOTAL=65`, `10/10` -> `404` oraz `5/5` E2E z `subactor`) i weryfikację LIVE (`healthz=200`, bramka `401`).
- **Integracje produktowe (`4` czyste repozytoria):** `twinerd/twinerd-flow` (`pay-twinerd-com`), `uri-twin/uri-twin-core` (`pay-persony-pl`), `subactor/process-envelope` (`pay-subactor-com`) oraz `wellmanifest/offer` (`pay-wellmanifest-com`).
- **Watchdog i audyt pełnej floty:** rozszerzono `cotutorial-pay-fleet-watch.service` do **66 domen / 133 sensorów** (`triggers_fired=0` po odświeżeniu cache DNS), a `cotutorial-pay-fleet-verify.json` potwierdził **`66/66` domen OK** oraz **`63` kanały HMAC**.
