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

| Domena | Glue `ns1`/`ns2` -> `217.160.250.222` | Delegacja w `premium.pl` | Propagacja NASK (`.pl`) | TLS Let's Encrypt |
| --- | --- | --- | --- | --- |
| `deployment.pl` | `registrar_verified` (`readback: ns1=True, ns2=True`) | `registrar_verified` (`readback: True`) | `dns_pending` (`ns1/ns2.premium.pl`) | Oczekuje na propagację NASK |
| `estymacja.pl` | `registrar_verified` (`readback: ns1=True, ns2=True`) | `registrar_verified` (`readback: True`) | `dns_pending` (`ns1/ns2.premium.pl`) | Oczekuje na propagację NASK |
| `gitops.pl` | `registrar_verified` (`readback: ns1=True, ns2=True`) | `registrar_verified` (`readback: True`) | `dns_pending` (`ns1/ns2.premium.pl`) | Oczekuje na propagację NASK |
| `publishing.pl` | `registrar_verified` (`readback: ns1=True, ns2=True`) | `registrar_verified` (`readback: True`) | `dns_pending` (`ns1/ns2.premium.pl`) | Oczekuje na propagację NASK |
| `streamware.pl` | `registrar_verified` (`302` HTTP dla obu; `readback` str. 1 ma `ns1=True`) | `registrar_verified` (`readback: True`) | `dns_pending` (`ns1/ns2.premium.pl`) | Oczekuje na propagację NASK (odblokuje `pay.streamware.pl`) |

Po przeładowaniu strefy NASK (`.pl`) wystarczy uruchomić dokończenie emisji TLS:

```bash
for d in deployment.pl estymacja.pl gitops.pl publishing.pl streamware.pl; do
  /home/tom/.local/share/cotutorial/venv/bin/python3 \
    /home/tom/.local/share/cotutorial/venv/bin/heyasa-dns-cutover-5077ef84.py \
    --config "/home/tom/.config/cotutorial/runs/dns-cutover/$d/config.json" \
    --action issue --confirm "issue:$d:217.160.250.222"
done
```
