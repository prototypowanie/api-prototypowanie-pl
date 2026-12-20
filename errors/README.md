# Katalog błędów `prototypowanie/api-prototypowanie-pl`

| Kod HTTP | Znaczenie | Działanie |
| --- | --- | --- |
| `401` / `403` HMAC | Brak lub błędny nagłówek `X-Router-Signature` / stary timestamp | Sprawdź `channel_secret` w `api.config.php` i `channel.config.php` |
| `409` Mismatch | Ponowiona intencja z inną kwotą lub walutą | Utwórz nowe `external_order_id` |
| `422` Validation | Błędne kwoty netto/VAT/brutto lub próba anulowania jednorazowej płatności | Zweryfikuj payload `intents/create` |
| `403` Webhook | Błędny podpis `Stripe-Signature` lub `P24 sign` | Zweryfikuj `webhook_secret` / `crc` w `api.config.php` |
