# ARAD ERP – API dla Aster Data (numery seryjne)

Wersja API: **v1** · stan na 06/12/2026

Aster Data łączy się z ERP i wysyła numery seryjne wyprodukowanych sztuk razem z dodatkowymi danymi (MAC, IMEI…). Połączenie zawsze otwiera Aster Data, więc nie potrzebuje stałego adresu IP.

## 1. Dostęp

| Co | Wartość |
|---|---|
| Adres | `https://<domena-erp>/api/v1` |
| Protokół | HTTPS, JSON (UTF-8) |
| Uwierzytelnienie | nagłówek `Authorization: Bearer <token>` |
| Nagłówki | `Accept: application/json`, `Content-Type: application/json` |
| Limit | 120 zapytań na minutę |

Token zakłada administrator w ERP: **Administration → API tokens**, uprawnienie „serials.write”. Token jest pokazany tylko raz, przechowuj go w konfiguracji Aster Data, nie w kodzie. Wycofany token przestaje działać natychmiast.

## 2. Sprawdzenie zlecenia (WO)

`GET /api/v1/work-orders?number=WO/26-27/0001`

Odpowiedź 200:

```json
{
  "number": "WO/26-27/0001",
  "status": "in_production",
  "quantity": 100,
  "completed_quantity": 40,
  "due_date": "2026-12-20",
  "serials_skipped": false,
  "serials_count": 38,
  "product": {
    "code": "ARAD-00001234",
    "part_number": "AG-221-LT4-IN",
    "name": "…",
    "serial_tracking": true,
    "serial_source": "aster",
    "serial_prefix": "AG-221-LT4-IN-",
    "serial_digits": 10
  }
}
```

404, gdy takiego WO nie ma. Statusy WO: `draft`, `parts_ordered`, `in_production`, `done`, `cancelled`.

## 3. Wysłanie numerów seryjnych

`POST /api/v1/serials`

```json
{
  "work_order": "WO/26-27/0001",
  "serials": [
    { "serial": "AG-221-LT4-IN-0000000001", "attributes": { "MAC": "AA:BB:CC:DD:EE:01", "IMEI": "356938035643809", "FW": "1.4.2" } },
    { "serial": "AG-221-LT4-IN-0000000002", "attributes": { "MAC": "AA:BB:CC:DD:EE:02", "IMEI": "356938035643810", "FW": "1.4.2" } }
  ]
}
```

Zasady:

- do **5000** numerów w jednym zapytaniu;
- `attributes` to proste pary „nazwa”: „wartość” (nazwa do 40 znaków, wartość do 500), maks. 50 par. Docelowa lista pól zostanie ustalona;
- numer jest zapisywany wielkimi literami, bez spacji;
- numer musi pasować do formatu produktu (prefiks + liczba cyfr), jeśli jest ustawiony;
- liczba numerów WO nie może przekroczyć ilości WO;
- numer jest unikalny w całej firmie;
- **ponowne wysłanie tego samego numeru do tego samego WO nie tworzy duplikatu**, tylko uzupełnia lub nadpisuje `attributes`. Można więc bezpiecznie ponawiać wysyłkę po błędzie sieci.

Odpowiedź **200** (wszystko przyjęte) albo **207** (część odrzucona):

```json
{
  "added": 1,
  "updated": 1,
  "errors": [
    { "serial": "AG-221-LT4-IN-0000000003", "error": "already exists (WO/26-27/0007)" }
  ],
  "work_order": "WO/26-27/0001",
  "serials_count": 40
}
```

Inne odpowiedzi:

| Kod | Znaczenie |
|---|---|
| 401 | brak tokenu albo token nieważny / wycofany |
| 403 | token bez uprawnienia `serials.write` albo nieaktywny użytkownik tokenu |
| 422 | błędne dane (np. WO nie istnieje albo jest anulowane); szczegóły w `errors` |
| 429 | za dużo zapytań – poczekaj i ponów |
| 500 | błąd serwera – nic nie zostało zapisane, ponów później |

## 4. Sprawdzenie numeru

`GET /api/v1/serials/AG-221-LT4-IN-0000000001`

```json
{
  "serial": "AG-221-LT4-IN-0000000001",
  "status": "in_stock",
  "attributes": { "MAC": "AA:BB:CC:DD:EE:01" },
  "produced_at": "2026-12-06 10:15:00+05:30",
  "shipped_at": null,
  "part_number": "AG-221-LT4-IN",
  "work_order": "WO/26-27/0001"
}
```

Statusy numeru: `in_stock`, `shipped`, `returned`, `scrapped`.

## 5. Przykład (curl)

```bash
curl -X POST https://erp.example.com/api/v1/serials \
  -H "Authorization: Bearer erp_xxxxxxxx" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"work_order":"WO/26-27/0001","serials":[{"serial":"AG-221-LT4-IN-0000000001","attributes":{"MAC":"AA:BB:CC:DD:EE:01"}}]}'
```

## 6. Zalecenia dla Aster Data

1. Wysyłaj numery partiami (np. co kilka minut albo po każdej palecie), nie pojedynczo.
2. Zapisuj lokalnie, co zostało przyjęte (`added`/`updated`), i ponawiaj tylko odrzucone po poprawieniu albo całość po błędzie 5xx / sieci.
3. Przed rozpoczęciem serii możesz sprawdzić WO (`GET /work-orders`), czy jest właściwy produkt i format numeru.
