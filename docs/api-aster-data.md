# ARAD ERP – API dla Aster Data (numery seryjne)

Wersja API: **v1** · stan na 08/12/2026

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

## 1a. Heartbeat – `GET /api/v1/ping` co 60 s

W ERP pod logo jest kropka **ASTER DATA**, widoczna dla wszystkich. Jest zielona, gdy Aster Data łączyła się z API w ciągu ostatnich 3 minut, a szara w przeciwnym razie. Liczy się każde zapytanie z poprawnym tokenem. Aster Data nie zawsze ma co wysyłać, więc powinna wywoływać `GET /api/v1/ping` co 60 sekund, dopóki działa. Odpowiedź: `{"status":"ok","time":"…"}`.

## 1b. Aktywne zlecenia – `GET /api/v1/work-orders/active` co 60 s

ERP nie może sam wysłać danych do Aster Data (brak stałego adresu), więc Aster Data pobiera co 60 s listę zleceń, które są teraz w produkcji. To zapytanie też zapala kropkę ASTER DATA.

Zasady listy:
- tylko produkty, które mają w BOM zaznaczone **„Aster Data send enable”**;
- tylko WO wystartowane i niezakończone (`in_production`): WO pojawia się po starcie, znika po zamknięciu lub anulowaniu;
- połączone WO (produkt + podzespół, np. płytka): na liście jest tylko **główne WO**; podzespół jest pokazany w środku, w `sub_assemblies`, tylko jeśli jego BOM też ma zaznaczone „Aster Data send enable”. Zestaw liczy się jako wystartowany, gdy wystartowało główne WO albo taki podzespół;
- zaznaczony podzespół, którego produkt główny nie jest zaznaczony, jest wysyłany jako osobne WO.

Odpowiedź: `{"time": "…", "count": N, "work_orders": [ {…pola jak w punkcie 2…, "started_quantity", "priority", "started_at", "sub_assemblies": [ {…, "parent_work_order": "WO/…"} ] } ]}`. Pełny opis w wersji angielskiej (ARAD-ERP-API-for-Aster-Data.md).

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
    {
      "serial": "AG-221-LT4-IN-0000000001",
      "attributes": {
        "imei1": "356938035643809",
        "eth_mac1": "AA:BB:CC:DD:EE:01",
        "wifi_mac": "AA:BB:CC:DD:EE:02",
        "internal_serial": "X0012345",
        "unique_number": "113044-008410-0850FC-1BA280-A280-00A5",
        "pcb_number": "PCB-221-004512",
        "model": "AG-221-LT4-IN",
        "firmware_version": "1.4.2",
        "boot_version": "0.9.1",
        "lan_ip": "192.168.1.10",
        "test_date": "2026-12-07T10:15:00+05:30",
        "tester_id": "T05"
      }
    }
  ]
}
```

Zasady:

- do **5000** numerów w jednym zapytaniu;
- `serial` = **PID number**, czyli właściwy numer seryjny produktu (model + kolejny numer). Zamiast `serial` można wysłać `attributes.pid` – ERP potraktuje go jako numer seryjny;
- `attributes` to proste pary „nazwa”: „wartość” (nazwa do 40 znaków, wartość do 500), maks. 50 par – lista pól poniżej (3a);
- numer jest zapisywany wielkimi literami, bez spacji;
- numer musi pasować do formatu produktu (prefiks + liczba cyfr), jeśli jest ustawiony;
- liczba numerów WO nie może przekroczyć ilości WO;
- numer jest unikalny w całej firmie;
- **ponowne wysłanie tego samego numeru do tego samego WO nie tworzy duplikatu**, tylko uzupełnia lub nadpisuje `attributes`. Można więc bezpiecznie ponawiać wysyłkę po błędzie sieci.

### 3a. Pola `attributes`

| Klucz | Pole | Uwagi |
|---|---|---|
| `imei1` | IMEI 1 | zapisywane same cyfry; **unikalne** |
| `imei2` | IMEI 2 | przyszłe modele; **unikalne** |
| `eth_mac1` | ETH MAC 1 | zapis `AA:BB:CC:DD:EE:FF`; **unikalne** |
| `eth_mac2` | ETH MAC 2 | przyszłe modele; **unikalne** |
| `wifi_mac` | WiFi MAC | zapis `AA:BB:CC:DD:EE:FF`; **unikalne** |
| `internal_serial` | SERIAL NUMBER (wewnętrzny) | |
| `unique_number` | UNIQUE number | np. `113044-008410-0850FC-1BA280-A280-00A5`, wielkie litery; **unikalne** |
| `pcb_number` | PCB number | |
| `model` | Model | |
| `firmware_version` | Firmware version | |
| `boot_version` | Boot version | |
| `lan_ip` | LAN IP | |
| `test_date` | Test date | najlepiej ISO 8601, np. `2026-12-07T10:15:00+05:30` |
| `tester_id` | Tester ID | |

- Nazwy są rozpoznawane elastycznie: wielkość liter, spacje i myślniki nie mają znaczenia (`"ETH MAC 1"`, `"eth-mac-1"` → `eth_mac1`; `"IMEI"` → `imei1`; `"FW"` → `firmware_version`; `"SERIAL NUMBER"` → `internal_serial`; `"PID number"` → `pid`).
- MAC może przyjść w dowolnym zapisie (`aabbccddeeff`, `AA-BB-…`) – ERP zapisze `AA:BB:CC:DD:EE:FF`.
- Inne pola, spoza listy, są zapisywane tak jak przyszły (klucz zamieniony na małe litery z `_`). Można więc dodać nowe pole bez zmian w ERP.
- Puste wartości są pomijane.
- **Unikalność:** jeśli IMEI, MAC albo unique number jest już przypisany do innego numeru seryjnego, ten numer zostanie odrzucony z błędem, np. `"WiFi MAC AA:BB:CC:DD:EE:02 already belongs to AG-221-LT4-IN-0000000007"`.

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
  "attributes": { "imei1": "356938035643809", "eth_mac1": "AA:BB:CC:DD:EE:01", "firmware_version": "1.4.2" },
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
  -d '{"work_order":"WO/26-27/0001","serials":[{"serial":"AG-221-LT4-IN-0000000001","attributes":{"eth_mac1":"AA:BB:CC:DD:EE:01","imei1":"356938035643809"}}]}'
```

## 6. Zalecenia dla Aster Data

1. Wysyłaj numery partiami (np. co kilka minut albo po każdej palecie), nie pojedynczo.
2. Zapisuj lokalnie, co zostało przyjęte (`added`/`updated`), i ponawiaj tylko odrzucone po poprawieniu albo całość po błędzie 5xx / sieci.
3. Przed rozpoczęciem serii możesz sprawdzić WO (`GET /work-orders`), czy jest właściwy produkt i format numeru.
