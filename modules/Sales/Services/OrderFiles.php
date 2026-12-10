<?php

declare(strict_types=1);

namespace Modules\Sales\Services;

use Illuminate\Support\Facades\DB;

/**
 * Files of sales orders for production (instructions, drawings, special documents).
 * Shown in the sales order, in Production → Sales Orders and in the work order made from the order.
 */
final class OrderFiles
{
    /**
     * @param  list<int>  $orderIds
     * @return array<int, list<array{uuid: string, name: string, mime: string, size: int, added: string, late: bool, by: ?string}>> order id => files
     */
    public static function list(array $orderIds): array
    {
        if ($orderIds === [] || ! DB::selectOne("SELECT to_regclass('sal_order_files') IS NOT NULL AS ok")->ok) {
            return [];
        }
        $tz = new \DateTimeZone((string) (Crm\CrmSettings::get()['timezone'] ?? 'Asia/Kolkata'));
        $out = [];
        foreach (DB::table('sal_order_files as l')->join('files as f', 'f.id', '=', 'l.file_id')->leftJoin('users as u', 'u.id', '=', 'l.created_by')
            ->whereIn('l.order_id', $orderIds)->orderBy('l.sort')->orderBy('l.created_at')
            ->get(['l.order_id', 'f.uuid', 'f.original_name', 'f.mime_type', 'f.size_bytes', 'l.created_at', 'l.late', 'u.name as by']) as $r) {
            $out[(int) $r->order_id][] = [
                'uuid' => $r->uuid, 'name' => $r->original_name, 'mime' => $r->mime_type, 'size' => (int) $r->size_bytes,
                'added' => (new \DateTimeImmutable((string) $r->created_at))->setTimezone($tz)->format('d.m.Y H:i'),
                'late' => (bool) $r->late, 'by' => $r->by,
            ];
        }

        return $out;
    }
}
