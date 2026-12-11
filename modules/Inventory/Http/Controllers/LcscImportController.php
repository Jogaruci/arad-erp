<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Inventory\Import\LcscCart;
use RuntimeException;

/** Inventory Settings -> LCSC import: cart export (CSV) -> catalogue numbers, links, manufacturer, package, RoHS, USD price. */
final class LcscImportController extends Controller
{
    use HandlesDatabaseWrites;

    public function __construct(private readonly LcscCart $cart)
    {
    }

    public function index(Request $request): Response
    {
        return Inertia::render('inventory/import/Lcsc', [
            'supplier' => DB::table('inv_suppliers')->where('id', LcscCart::supplierId(false))->value('name'),
            'canPrice' => $this->canPrice($request),
            'canApprove' => $request->user()->can('finance.price.manage'),
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $file = $this->file($request);
        try {
            $approve = $request->boolean('approve') && $request->user()->can('finance.price.manage');
            $result = $this->cart->analyse($file->getRealPath(), LcscCart::supplierId(false), $this->canPrice($request), $approve, $this->choices($request));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        return response()->json($result + ['fileName' => $file->getClientOriginalName()]);
    }

    public function apply(Request $request): JsonResponse
    {
        $file = $this->file($request);
        $withPrice = $this->canPrice($request);
        // approving prices is a Finance right
        $approve = $request->boolean('approve') && $request->user()->can('finance.price.manage');
        $userId = (int) $request->user()->id;
        $choices = $this->choices($request);
        $done = $this->guardWrite(function () use ($file, $withPrice, $userId, $approve, $choices): array {
            $supplierId = LcscCart::supplierId(true);
            try {
                $analysis = $this->cart->analyse($file->getRealPath(), $supplierId, $withPrice, $approve, $choices);
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages(['file' => $e->getMessage()]);
            }

            return $this->cart->apply($analysis['rows'], $supplierId, $withPrice, $file->getClientOriginalName(), $userId, $approve)
                + ['approved' => $approve ? 1 : 0];
        });

        return response()->json(['done' => $done]);
    }

    private function file(Request $request): \Illuminate\Http\UploadedFile
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:csv,txt']]);

        return $request->file('file');
    }

    /** The items the user chose for lines with several items of the same part number: JSON {line: uuid | "skip"}. */
    private function choices(Request $request): array
    {
        $c = json_decode((string) $request->input('choices', '{}'), true);

        return is_array($c) ? array_filter($c, fn ($v) => is_string($v)) : [];
    }

    /** prices only for who may enter them */
    private function canPrice(Request $request): bool
    {
        return $request->user()->can('inventory.price.edit') || $request->user()->can('finance.price.manage');
    }
}
