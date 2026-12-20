# prototypowanie/api-prototypowanie-pl (`https://api.prototypowanie.pl/`)

Centralna brama API płatności i subskrypcji dla firmy **prototypowanie.pl** (Polska) z danowo sterowanym geo-routerem operatorów ([`config/routing.rules.json`](config/routing.rules.json)) oraz rejestrem wszystkich kanałów [`pay-[domena]-com`](config/channels.registry.json).

## Funkcje

- **Geo-Routing płatności (`GeoRouter.php`):** dobiera podmiot rozliczeniowy, walutę, stawkę VAT (PL 23%, VAT-UE 0% Reverse Charge, Eksport poza UE 0%) oraz kolejność operatorów (np. `PL` → Przelewy24/Tpay/PayU/Stripe; `EU`/`GLOBAL` → Stripe/PayPal/B2B Proforma).
- **Obsługa płatności jednorazowych i subskrypcji:** endpointy HMAC `/api.php?op=intents/create`, `intents/status`, `subscriptions/cancel`.
- **Generator kanałów (`tools/scaffold_channel.py`):** generuje spójne, wymagające logowania PersonAuth repozytoria `pay-[domena]-com`.

## Testy

```bash
make test    # walidacja SSOT + składnia PHP + testy geo-routera, subskrypcji i HMAC HTTP
make check   # make test + wellman check
```

## Dokumentacja

- [Spis dokumentacji (`docs/README.md`)](docs/README.md)
- [Katalog błędów (`errors/README.md`)](errors/README.md)
- [SSOT projektu (`ssot/project.ssot.json`)](ssot/project.ssot.json)
