<?php

declare(strict_types=1);

namespace Modules\Production\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Production\Services\AsterWorkOrders;
use Modules\Production\Services\SerialService;
use Throwable;

/**
 * API v1 for Aster Data (token ability "serials.write").
 *
 *   GET  /api/v1/work-orders/active                  started, unfinished WOs of products with "Aster Data send enable"
 *   GET  /api/v1/work-orders?number=WO/26-27/0001   work order, product, serial format, how many numbers it has
 *   POST /api/v1/serials                            numbers of a work order with extra data (MAC, IMEI, ...)
 *   GET  /api/v1/serials/{serial}                   one number (to check)
 *
 * Sending the same number again for the same WO only updates its data (safe to retry).
 */
final class SerialApiController extends Controller
{
    public function __construct(private readonly SerialService $serials)
    {
    }

    public function active(AsterWorkOrders $aster): JsonResponse
    {
        $list = $aster->active();

        return response()->json(['time' => now()->toIso8601String(), 'count' => count($list), 'work_orders' => $list]);
    }

    public function workOrder(Request $request): JsonResponse
    {
        $number = trim((string) $request->query('number', ''));
        $wo = DB::table('prd_work_orders as w')->join('inv_items as i', 'i.id', '=', 'w.item_id')
            ->whereRaw('upper(w.number) = upper(?)', [$number])
            ->first(['w.id', 'w.number', 'w.status', 'w.quantity', 'w.completed_quantity', 'w.serials_skipped', 'w.due_date',
                'i.code', 'i.part_number', 'i.name', 'i.serial_tracking', 'i.serial_source', 'i.serial_prefix', 'i.serial_digits']);
        if ($wo === null) {
            return response()->json(['message' => "Work order {$number} not found."], 404);
        }

        return response()->json([
            'number' => $wo->number,
            'status' => $wo->status,
            'quantity' => (float) $wo->quantity,
            'completed_quantity' => (float) $wo->completed_quantity,
            'due_date' => $wo->due_date,
            'serials_skipped' => (bool) $wo->serials_skipped,
            'serials_count' => DB::table('prd_serials')->where('wo_id', $wo->id)->count(),
            'product' => [
                'code' => $wo->code, 'part_number' => $wo->part_number, 'name' => $wo->name,
                'serial_tracking' => (bool) $wo->serial_tracking, 'serial_source' => $wo->serial_source,
                'serial_prefix' => $wo->serial_prefix, 'serial_digits' => $wo->serial_digits !== null ? (int) $wo->serial_digits : null,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'work_order' => ['required', 'string', 'max:40'],
            'serials' => ['required', 'array', 'min:1', 'max:' . SerialService::MAX_BATCH],
            'serials.*.serial' => ['nullable', 'string', 'max:60'],
            'serials.*.attributes' => ['nullable', 'array', 'max:50'],
            'serials.*.attributes.*' => ['nullable'],
        ]);
        $wo = DB::table('prd_work_orders')->whereRaw('upper(number) = upper(?)', [trim($data['work_order'])])->first();
        if ($wo === null) {
            throw ValidationException::withMessages(['work_order' => "Work order {$data['work_order']} not found."]);
        }
        if ($wo->status === 'cancelled') {
            throw ValidationException::withMessages(['work_order' => "Work order {$wo->number} is cancelled."]);
        }
        foreach ($data['serials'] as $i => $s) {
            $name = $s['serial'] ?? '#' . ($i + 1);
            foreach ((array) ($s['attributes'] ?? []) as $k => $v) {
                if (is_array($v) || is_object($v) || strlen((string) $k) > 40 || strlen((string) $v) > 500) {
                    throw ValidationException::withMessages(['serials' => "Attributes must be simple \"name\": \"value\" pairs ({$name})."]);
                }
            }
            // the serial number may also come as attributes.pid (PID = product serial number)
            if (trim((string) ($s['serial'] ?? '')) === '' && ! isset($this->serials->normalizeAttributes((array) ($s['attributes'] ?? []))['pid'])) {
                throw ValidationException::withMessages(['serials' => "Serial number (serial or PID) missing in item {$name}."]);
            }
        }

        try {
            $result = DB::transaction(fn () => $this->serials->addToWo($wo, $data['serials'], 'aster', (int) $request->user()->id));
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'Saving failed, nothing was saved. Try again.'], 500);
        }

        return response()->json($result + [
            'work_order' => $wo->number,
            'serials_count' => DB::table('prd_serials')->where('wo_id', $wo->id)->count(),
        ], $result['errors'] ? 207 : 200);
    }

    public function show(string $serial): JsonResponse
    {
        $s = DB::table('prd_serials as s')->join('inv_items as i', 'i.id', '=', 's.item_id')->leftJoin('prd_work_orders as w', 'w.id', '=', 's.wo_id')
            ->whereRaw('upper(s.serial) = ?', [strtoupper(trim($serial))])
            ->first(['s.serial', 's.status', 's.attributes', 's.produced_at', 's.shipped_at', 'i.part_number', 'w.number as work_order']);
        if ($s === null) {
            return response()->json(['message' => 'Serial number not found.'], 404);
        }
        $s->attributes = json_decode((string) $s->attributes, true) ?: (object) [];

        return response()->json($s);
    }
}
