<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Purchase\Services\CustomOrder;

/**
 * "New custom request / RFQ / PO": goods or services described in text (permission purchase.request.custom).
 * A custom request lands at once in the RFQ list as a custom RFQ; a custom PO needs the right to create POs.
 */
final class CustomController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly CustomOrder $custom)
    {
    }

    public function store(Request $request, string $type): RedirectResponse
    {
        $user = $request->user();
        $isPo = $type === 'po';
        abort_if($isPo && ! ($user->can('purchase.po.create') && $user->can('purchase.price.view')), 403);
        $vendorRule = [$isPo ? 'required' : 'nullable', 'integer', Rule::exists('inv_suppliers', 'id')->whereNull('deleted_at')];
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(CustomOrder::KINDS))],
            'supplier_id' => $vendorRule,
            'needed_by' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:2000'],
            'currency_code' => ['nullable', Rule::exists('currencies', 'code')],
        ] + CustomOrder::lineRules($isPo), [
            'supplier_id.required' => 'Choose the vendor.',
            'lines.required' => 'Describe what is to be ordered.',
            'lines.*.description.required' => 'Every line needs a description.',
            'lines.*.unit_price.required' => 'Every line needs a price.',
        ]);
        $supplier = isset($data['supplier_id']) ? (int) $data['supplier_id'] : null;
        $note = ($data['note'] ?? '') !== '' ? $data['note'] : null;

        if ($type === 'request') {
            [$reqId, $rfqId] = $this->guardWrite(fn () => $this->custom->createRequest($data['kind'], $supplier, $data['lines'], $note, $data['needed_by'] ?? null, (int) $user->id));
            $req = DB::table('pur_requests')->where('id', $reqId)->value('number');
            $rfq = DB::table('pur_rfqs')->where('id', $rfqId)->value('number');

            return back()->with('success', "Custom request {$req} saved – it is in the RFQ list as {$rfq}" . ($supplier ? '.' : ' (the vendor is chosen there).'));
        }
        if ($type === 'rfq') {
            $id = $this->guardWrite(fn () => $this->custom->createRfq($data['kind'], $supplier, $data['lines'], $note, (int) $user->id));
            $rfq = DB::table('pur_rfqs')->where('id', $id)->first(['uuid', 'number']);

            return redirect()->route('purchase.rfqs.show', $rfq->uuid)->with('success', "Custom RFQ {$rfq->number} created.");
        }
        $id = $this->guardWrite(fn () => $this->custom->createPo($data['kind'], (int) $supplier, $data['lines'], $note, $data['currency_code'] ?? null,
            $data['needed_by'] ?? null, (int) $user->id));
        $po = DB::table('pur_pos')->where('id', $id)->first(['uuid', 'number']);

        return redirect()->route('purchase.pos.show', $po->uuid)->with('success', "Custom PO {$po->number} created (draft).");
    }
}
