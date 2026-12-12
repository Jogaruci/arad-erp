<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Custom orders: goods or services described in text, not Inventory items.
 *
 *  - Custom request (Requests): saved and at once a custom RFQ (draft) in the RFQ list, vendor now or later.
 *  - Custom RFQ: directly in the RFQ list.
 *  - Custom PO: directly in the PO list (vendor needed).
 *
 * Never in the Production Deficit; goods are received without stock, a service is marked as done.
 */
final class CustomOrder
{
    public const KINDS = ['goods' => 'Goods', 'service' => 'Service'];

    public function __construct(private readonly PoService $po)
    {
    }

    /**
     * @param list<array{description: string, quantity?: mixed, unit?: ?string, unit_price?: mixed}> $lines
     */
    public function createRfq(string $kind, ?int $supplierId, array $lines, ?string $notes, int $userId): int
    {
        $currency = $supplierId ? DB::table('inv_suppliers')->where('id', $supplierId)->value('currency_code') : null;
        $id = (int) DB::table('pur_rfqs')->insertGetId([
            'supplier_id' => $supplierId,
            'custom_kind' => $kind,
            'currency_code' => $currency ?: (string) config('erp.default_currency', 'INR'),
            'notes' => $notes,
            'created_by' => $userId,
            'issued_by' => PoService::issuer($userId) ?: null,
        ]);
        foreach (array_values($lines) as $i => $l) {
            DB::table('pur_rfq_lines')->insert([
                'rfq_id' => $id, 'description' => trim((string) $l['description']), 'unit' => self::unit($l['unit'] ?? null),
                'quantity' => self::qty($l['quantity'] ?? null), 'sort' => ($i + 1) * 10,
            ]);
        }

        return $id;
    }

    /** @return array{0: int, 1: int} request id, RFQ id */
    public function createRequest(string $kind, ?int $supplierId, array $lines, ?string $note, ?string $neededBy, int $userId): array
    {
        $rfqId = $this->createRfq($kind, $supplierId, $lines, $note, $userId);
        $requestId = (int) DB::table('pur_requests')->insertGetId([
            'item_id' => null,
            'custom_kind' => $kind,
            'rfq_id' => $rfqId,
            'quantity' => 1,
            'needed_by' => $neededBy,
            'note' => $note,
            'requested_by' => $userId,
        ]);

        return [$requestId, $rfqId];
    }

    public function createPo(string $kind, int $supplierId, array $lines, ?string $notes, ?string $currency, ?string $dueDate, int $userId): int
    {
        $poId = $this->po->createDraft($supplierId, $currency, $userId, null, $kind);
        $header = array_filter(['notes' => $notes, 'due_date' => $dueDate], fn ($v) => $v !== null && $v !== '');
        if ($header !== []) {
            DB::table('pur_pos')->where('id', $poId)->update($header);
        }
        foreach (array_values($lines) as $i => $l) {
            DB::table('pur_po_lines')->insert([
                'po_id' => $poId, 'description' => trim((string) $l['description']), 'unit' => self::unit($l['unit'] ?? null),
                'hsn_code' => ($h = trim((string) ($l['hsn_code'] ?? ''))) !== '' ? mb_substr($h, 0, 20) : null,
                'quantity' => self::qty($l['quantity'] ?? null), 'unit_price' => (string) ($l['unit_price'] ?? 0), 'sort' => ($i + 1) * 10,
            ]);
        }

        return $poId;
    }

    /** Validation rules of the lines (with prices for a PO). @return array<string, mixed> */
    public static function lineRules(bool $prices): array
    {
        return [
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.description' => ['required', 'string', 'max:1000'],
            'lines.*.quantity' => ['nullable', 'numeric', 'gt:0', 'max:99999999'],
            'lines.*.unit' => ['nullable', 'string', 'max:20'],
        ] + ($prices ? ['lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999999'], 'lines.*.hsn_code' => ['nullable', 'string', 'max:20']] : []);
    }

    /** Custom requests whose RFQ became a PO are done. */
    public static function closeRequests(int $rfqId, int $userId): void
    {
        DB::table('pur_requests')->where('rfq_id', $rfqId)->where('status', 'open')
            ->update(['status' => 'closed', 'closed_by' => $userId, 'closed_at' => now(), 'updated_at' => now()]);
    }

    public static function requireVendor(object $rfq): void
    {
        if ($rfq->supplier_id === null) {
            throw ValidationException::withMessages(['general' => 'Choose the vendor of this custom RFQ first.']);
        }
    }

    private static function qty(mixed $q): string
    {
        return is_numeric($q) && (float) $q > 0 ? sprintf('%.4F', (float) $q) : '1';
    }

    private static function unit(mixed $u): ?string
    {
        $u = trim((string) $u);

        return $u === '' ? null : mb_substr($u, 0, 20);
    }
}
