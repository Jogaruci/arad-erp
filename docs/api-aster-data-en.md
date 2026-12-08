# ARAD ERP – API specification for Aster Data (v1)

Status: 08/12/2026 · API version: v1 · Audience: the developer (human or AI) who builds the Aster Data side.

## 0. Summary for the implementer

- **Aster Data** is the local production test system. It knows each finished unit's serial number (PID) and its test data (IMEI, MAC addresses, firmware…).
- **ARAD ERP** is a web application (Laravel, HTTPS). It stores the serial numbers per **work order (WO)**.
- Aster Data has **no static IP**. It is always the **client**: it calls the ERP. The ERP never calls Aster Data.
- The client asks the ERP which work orders are running now (`GET /api/v1/work-orders/active`, every 60 s). This list is how "the ERP sends the WO number and status" to Aster Data.
- The client sends batches of serial numbers with their data to `POST /api/v1/serials`.
- Sending the same serial again to the same WO is **idempotent**: no duplicate is made, only the data is updated. Retrying is always safe.
- Responses are JSON. HTTP `200` means everything was accepted. `207` means it was partly accepted, with a per-serial `errors` list. `4xx`/`5xx` means the whole request failed.

## 1. Connection

| Item | Value |
|---|---|
| Base URL | `https://<erp-domain>/api/v1` (production and test servers have different domains and different tokens) |
| Transport | HTTPS only, TLS certificate from Let's Encrypt (verify it, do not disable verification) |
| Format | JSON, UTF-8 |
| Request headers | `Authorization: Bearer <token>`, `Accept: application/json`, `Content-Type: application/json` |
| Rate limit | 120 requests per minute per token (HTTP 429 above it) |
| Batch size | up to 5000 serials per request (recommended 50–500) |
| Timeouts (client) | connect 10 s, read 60 s |

### Token
- An ERP administrator creates the token in **Administration → API tokens** with the ability `serials.write`.
- The token is shown only once. Aster Data keeps it in its configuration (file or environment variable), never in source code and never in logs.
- Format: an opaque string (e.g. `erp_…`). Do not parse it.
- A revoked token stops working immediately and returns 401.

## 2. Endpoints

### 2.0 `GET /api/v1/ping` – heartbeat (call every 60 s)

The ERP shows a small **"ASTER DATA"** dot to all users. The dot is green if Aster Data contacted the API in the last 3 minutes and grey otherwise. Every authenticated call counts, so serial uploads count too. Aster Data does not always have something to send, so it must call `ping` **every 60 seconds** while it is running.

**200 OK** `{"status": "ok", "time": "2026-12-08T13:40:00+05:30"}`. 401/403 as in section 3 mean the token is wrong, so the dot stays grey.

### 2.1 `GET /api/v1/work-orders/active` – work orders running now (call every 60 s)

Returns every work order that Aster Data should know about **now**. Because Aster Data has no static IP, the ERP cannot push; Aster Data pulls this list. Poll it every 60 s (it also counts as the heartbeat, so a separate `ping` is then optional).

**Which WOs are in the list (decided by the ERP):**
1. Only products whose BOM has **"Aster Data send enable"** ticked (set in ERP: Production → BOM → product page).
2. Only WOs that are **started and not finished**: status `in_production`. A WO appears when production starts and disappears when it is closed (`done`) or `cancelled`.
3. **Linked WOs** (a product WO plus the WOs of its sub-assemblies, e.g. the PCB board): only the **main (top) WO** is an entry in the list. The sub-assembly WOs are never separate entries. A sub-assembly is listed inside the main entry, in `sub_assemblies`, **only if its own BOM also has "Aster Data send enable" ticked**. The set counts as started as soon as the main WO or one of those listed sub-assembly WOs is `in_production` (the board is usually made first), so the main entry may itself still have status `parts_ordered`.
4. A ticked sub-assembly whose main product is **not** ticked is sent as a normal entry of its own.

**200 OK**
```json
{
  "time": "2026-12-08T14:30:00+05:30",
  "count": 2,
  "work_orders": [
    {
      "number": "WO/26-27/0012",
      "status": "parts_ordered",
      "quantity": 200,
      "started_quantity": 0,
      "completed_quantity": 0,
      "due_date": "2026-12-20",
      "priority": 1,
      "started_at": null,
      "serials_skipped": false,
      "serials_count": 0,
      "product": {
        "code": "ARAD-00001234", "part_number": "AG-221-LT4-IN", "name": "Gateway AG-221 LTE",
        "serial_tracking": true, "serial_source": "aster", "serial_prefix": "AG-221-LT4-IN-", "serial_digits": 10
      },
      "sub_assemblies": [
        {
          "number": "WO/26-27/0013",
          "status": "in_production",
          "quantity": 200,
          "started_quantity": 200,
          "completed_quantity": 0,
          "due_date": "2026-12-15",
          "priority": 1,
          "started_at": "2026-12-08T09:12:00+05:30",
          "serials_skipped": false,
          "serials_count": 57,
          "product": {
            "code": "ARAD-00001200", "part_number": "PCB-AG-221-MAIN", "name": "AG-221 main board",
            "serial_tracking": true, "serial_source": "aster", "serial_prefix": null, "serial_digits": null
          },
          "parent_work_order": "WO/26-27/0012"
        }
      ]
    },
    {
      "number": "WO/26-27/0015",
      "status": "in_production",
      "quantity": 50, "started_quantity": 50, "completed_quantity": 10,
      "due_date": null, "priority": 0, "started_at": "2026-12-07T11:00:00+05:30",
      "serials_skipped": false, "serials_count": 10,
      "product": { "code": "ARAD-00001300", "part_number": "AG-110-IN", "name": "Gateway AG-110",
        "serial_tracking": true, "serial_source": "aster", "serial_prefix": "AG-110-IN-", "serial_digits": 10 },
      "sub_assemblies": []
    }
  ]
}
```

| Field | Meaning |
|---|---|
| `work_orders` | Main entries, oldest first. Empty array = nothing to test now. |
| `status` | Main entry: `in_production`, or `draft` / `parts_ordered` when only a sub-assembly has started. Sub-assembly: `draft`, `parts_ordered` or `in_production` (a finished or cancelled sub-assembly is left out). |
| `priority` | `0` normal, `1` urgent, `2` super urgent. |
| `started_at` | When production of this WO started (ISO 8601), `null` if not yet. |
| `sub_assemblies[]` | Same fields as a main entry plus `parent_work_order` (the WO that uses this sub-assembly; for deeper levels it may be another sub-assembly). |
| other fields | As in 2.2. |

**How the client uses it:**
- Keep the last list. A WO **new** in the list = production started → offer it to the operators / test stations. A WO **gone** from the list = finished or cancelled → stop testing for it (serials already sent stay in the ERP).
- Compare `status` with the previous poll to see changes.
- Send serials with `POST /serials` using the number of the WO the unit belongs to: a product's serials to the main WO number, a board's serials to the sub-assembly's own WO number.
- If the list request fails, keep the last list and try again at the next tick.

### 2.2 `GET /api/v1/work-orders?number={WO number}` – check a work order

Use it before a production run. It confirms that the WO exists, shows which product it is, and gives the expected serial format.

The WO number looks like `WO/26-27/0001`. URL-encode it as `WO%2F26-27%2F0001`.

**200 OK**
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
    "name": "Gateway AG-221 LTE",
    "serial_tracking": true,
    "serial_source": "aster",
    "serial_prefix": "AG-221-LT4-IN-",
    "serial_digits": 10
  }
}
```

| Field | Meaning |
|---|---|
| `status` | `draft`, `parts_ordered`, `in_production`, `done`, `cancelled`. Serials are refused only for `cancelled`. |
| `quantity` | Units in the WO. The WO cannot have more serials than this. |
| `serials_count` | Serials already stored for this WO. |
| `serials_skipped` | `true` = this WO uses no serial numbers (e.g. customer's own numbering). Do not send serials. |
| `product.serial_prefix` + `serial_digits` | Expected serial format: the prefix followed by exactly N digits, e.g. `AG-221-LT4-IN-0000000001`. `null` = no fixed format. |

**404** `{"message": "Work order WO/26-27/9999 not found."}`

### 2.3 `POST /api/v1/serials` – send serial numbers of one WO

**Request body**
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

| Field | Type | Required | Rules |
|---|---|---|---|
| `work_order` | string | yes | WO number, max 40 chars, case-insensitive |
| `serials` | array | yes | 1 – 5000 items |
| `serials[].serial` | string | yes* | The product serial number = **PID number** (model + running number). Max 60 chars. Stored in upper case without spaces. Must match the product format if one is set. Unique in the whole company. *May be left out if `attributes.pid` is given. |
| `serials[].attributes` | object | no | Flat `"key": "value"` pairs (string or number values; no nested objects or arrays). Max 50 pairs, key ≤ 40 chars, value ≤ 500 chars. |

**Attribute keys** (use these names; the ERP also accepts the variants in the last column):

| Key | Meaning | Normalised by the ERP | Unique across all units | Also accepted |
|---|---|---|---|---|
| `imei1` | IMEI 1 | digits only | yes | `IMEI`, `IMEI 1`, `imei_1` |
| `imei2` | IMEI 2 (future models) | digits only | yes | `IMEI 2`, `imei_2` |
| `eth_mac1` | Ethernet MAC 1 | `AA:BB:CC:DD:EE:FF` | yes | `MAC`, `ETH MAC 1`, `eth-mac-1` |
| `eth_mac2` | Ethernet MAC 2 (future) | `AA:BB:CC:DD:EE:FF` | yes | `ETH MAC 2` |
| `wifi_mac` | WiFi MAC | `AA:BB:CC:DD:EE:FF` | yes | `WiFi MAC`, `wlan_mac` |
| `internal_serial` | internal SERIAL NUMBER | – | no | `SERIAL NUMBER`, `sn` |
| `unique_number` | UNIQUE number, e.g. `113044-008410-0850FC-1BA280-A280-00A5` | upper case | yes | `UNIQUE number`, `uid` |
| `pid` | PID number = the serial (only if `serial` is not sent) | upper case | – | `PID number` |
| `pcb_number` | PCB number | – | no | `PCB`, `pcb_no` |
| `model` | Model | – | no | |
| `firmware_version` | Firmware version | – | no | `FW`, `firmware` |
| `boot_version` | Boot version | – | no | `boot`, `bootloader` |
| `lan_ip` | LAN IP | – | no | `IP`, `ip_address` |
| `test_date` | Test date/time, ISO 8601 with offset | – | no | `tested_at` |
| `tester_id` | Tester (station / operator) ID | – | no | `tester` |

- Key matching ignores case, spaces and dashes.
- MAC addresses may be sent in any notation (`aabbccddeeff`, `AA-BB-CC-DD-EE-FF`).
- Any other key is stored as sent, converted to lower case with `_` (e.g. `"Battery Voltage"` → `battery_voltage`). New fields can be added without changing the ERP.
- Empty values are ignored.

**Responses**

`200 OK` – every serial accepted:
```json
{ "added": 2, "updated": 0, "errors": [], "work_order": "WO/26-27/0001", "serials_count": 40 }
```

`207 Multi-Status` – some serials refused, the others were saved:
```json
{
  "added": 1,
  "updated": 1,
  "errors": [
    { "serial": "AG-221-LT4-IN-0000000003", "error": "already exists (WO/26-27/0007)" },
    { "serial": "AG-221-LT4-IN-0000000009", "error": "WiFi MAC AA:BB:CC:DD:EE:02 already belongs to AG-221-LT4-IN-0000000007" }
  ],
  "work_order": "WO/26-27/0001",
  "serials_count": 41
}
```

- `added` = new serials stored. `updated` = serials already in this WO whose attributes were updated.
- Possible per-serial `error` texts (for logging and display; do not parse them):
  - `already exists (WO/…)` – the serial belongs to another WO;
  - `must start with <prefix>`, `must end with <N> digits`, `must be <prefix> + <N> digits`, `too long` – wrong format;
  - `twice in this batch` – the same serial appears twice in one request;
  - `<field> <value> already belongs to <serial>` – IMEI, MAC or unique number used by another unit;
  - `more numbers than the WO quantity (N)` – the WO is full.

`422 Unprocessable Entity` – nothing saved; the request itself is wrong:
```json
{ "message": "Work order WO/26-27/9999 not found.", "errors": { "work_order": ["Work order WO/26-27/9999 not found."] } }
```
Other 422 cases: the WO is cancelled, `serials` is empty or larger than 5000, nested attribute values, a serial without both `serial` and `attributes.pid`.

### 2.4 `GET /api/v1/serials/{serial}` – look up one serial

**200 OK**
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
`status`: `in_stock`, `shipped`, `returned`, `scrapped`. `404` if not found.

## 3. Errors and what the client must do

| HTTP | Meaning | Client action |
|---|---|---|
| 200 | all accepted | mark the batch as sent |
| 207 | partly accepted | mark the accepted ones as sent. Keep the refused ones with the error text for an operator. Do not retry them unchanged, because they will fail again. |
| 401 | missing, invalid or revoked token | stop sending, alert the operator (configuration problem) |
| 403 | token lacks `serials.write`, or its user is inactive | stop sending, alert the operator |
| 404 | (GET only) WO or serial not found | show to the operator |
| 422 | request invalid (unknown or cancelled WO, bad format) | do not retry unchanged; alert the operator |
| 429 | rate limit | wait (honour `Retry-After` if present, else 60 s) and retry |
| 500 / 502 / 503 / 504, timeout, network error | server or network problem; **nothing was saved** for a 500 from the ERP | retry later with exponential back-off (e.g. 30 s, 1 min, 2 min … up to 15 min). Resending is safe (idempotent). |

All error bodies have a human-readable `message`.

## 4. Recommended client behaviour

1. **Local queue first.** After each unit passes the test, store its record in a local persistent queue (database table or file) with state `pending`. Never lose a record because the ERP is unreachable.
2. **Send in batches** every 1–5 minutes, or when 100–500 records are pending, grouped by WO: one request per WO.
3. **Handle the response:**
   - 200 → all records `sent`;
   - 207 → the serials listed in `errors` become `rejected` with the error text, all other records of that batch become `sent`;
   - 4xx other than 429 → keep them `pending`, raise an alert, stop retrying until the configuration is fixed;
   - 429/5xx/network → keep them `pending`, retry with back-off.
4. **Running WOs:** call `GET /work-orders/active` every 60 s and update the local list of WOs (new = started, gone = finished/cancelled).
5. **Optional check** before a run: `GET /work-orders?number=…` shows the product, the serial format and whether serials are skipped. Then wrong serials can be refused locally.
6. **Updating data** (e.g. a re-test with new firmware): send the same serial to the same WO again. The ERP updates the attributes.
7. **Heartbeat:** call `GET /api/v1/ping` every 60 s while the program runs (not needed if `work-orders/active` is already polled every 60 s, which counts too). Use a separate timer, independent of the upload queue. If it fails, just try again at the next tick.
8. **Never log the token.** Log request IDs, the WO, counts and errors.

## 5. Examples

### curl
```bash
curl -sS -X POST "https://erp.example.in/api/v1/serials" \
  -H "Authorization: Bearer $ARAD_ERP_TOKEN" \
  -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"work_order":"WO/26-27/0001","serials":[{"serial":"AG-221-LT4-IN-0000000001","attributes":{"eth_mac1":"AA:BB:CC:DD:EE:01","imei1":"356938035643809","firmware_version":"1.4.2","test_date":"2026-12-07T10:15:00+05:30","tester_id":"T05"}}]}'
```

### Python (requests) – reference client
```python
import os, time, requests

BASE = os.environ["ARAD_ERP_URL"].rstrip("/") + "/api/v1"     # e.g. https://erp.example.in
HEADERS = {
    "Authorization": f"Bearer {os.environ['ARAD_ERP_TOKEN']}",
    "Accept": "application/json",
    "Content-Type": "application/json",
}

def send_batch(work_order: str, units: list[dict]) -> dict:
    """units: [{"serial": "...", "attributes": {...}}, ...] (max 5000).
    Returns {"sent": [...serials], "rejected": {serial: error}} or raises for retry."""
    r = requests.post(f"{BASE}/serials", json={"work_order": work_order, "serials": units},
                      headers=HEADERS, timeout=(10, 60))
    if r.status_code in (200, 207):
        body = r.json()
        rejected = {e["serial"]: e["error"] for e in body.get("errors", [])}
        sent = [u.get("serial") or u["attributes"].get("pid") for u in units]
        return {"sent": [s for s in sent if s.upper() not in rejected], "rejected": rejected}
    if r.status_code == 429:
        time.sleep(int(r.headers.get("Retry-After", 60)))
        raise RetryLater("rate limited")
    if r.status_code >= 500:
        raise RetryLater(f"server error {r.status_code}")
    # 401 / 403 / 422: configuration or data problem, do not retry blindly
    raise OperatorAlert(f"{r.status_code}: {r.json().get('message')}")

def active_work_orders() -> dict[str, dict]:
    """Main WOs and their sub-assemblies by WO number. Call every 60 s."""
    r = requests.get(f"{BASE}/work-orders/active", headers=HEADERS, timeout=(10, 60))
    r.raise_for_status()
    out = {}
    for wo in r.json()["work_orders"]:
        out[wo["number"]] = wo
        for sub in wo["sub_assemblies"]:
            out[sub["number"]] = sub
    return out

# poll loop (sketch)
# known = {}
# while True:
#     try:
#         now = active_work_orders()
#         for n in now.keys() - known.keys(): on_started(now[n])
#         for n in known.keys() - now.keys(): on_finished(n)
#         for n in now.keys() & known.keys():
#             if now[n]["status"] != known[n]["status"]: on_status(now[n])
#         known = now
#     except requests.RequestException:
#         pass                      # keep the last list, try again next tick
#     time.sleep(60)

class RetryLater(Exception): ...
class OperatorAlert(Exception): ...
```

## 6. Acceptance tests (run against the **test** ERP first)

1. `GET /work-orders?number=<existing WO>` → 200 with product data. Unknown WO → 404.
2. `POST` 2 new serials → 200, `added: 2`.
3. `POST` the same 2 serials again with a changed `firmware_version` → 200, `updated: 2`, `added: 0`.
4. `POST` a serial with a wrong prefix (if the product has a format) → 207 with an error for that serial.
5. `POST` a serial whose `eth_mac1` belongs to another serial → 207 with a uniqueness error.
6. Wrong token → 401. Cancelled WO → 422.
7. Turn off the network during sending → records stay `pending` and are sent after reconnect, without duplicates.
8. `GET /serials/<serial>` → 200 with the stored attributes.
9. `GET /work-orders/active`:
   - a product with "Aster Data send enable" ticked, WO started → the WO is in the list; WO closed → it disappears;
   - the same product with the box not ticked → never in the list;
   - linked WOs, both BOMs ticked, the board WO started → one entry (the main WO) with the board in `sub_assemblies`;
   - linked WOs, only the main BOM ticked → one entry, `sub_assemblies` empty.
10. `GET /ping` every 60 s → the "ASTER DATA" dot under the ERP logo turns green within a minute. After you stop the program it turns grey within about 3–4 minutes.
