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
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $file = $this->file($request);
        try {
            $result = $this->cart->analyse($file->getRealPath(), LcscCart::supplierId(false), $this->canPrice($request));
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        return response()->json($result + ['fileName' => $file->getClientOriginalName()]);
    }

    public function apply(Request $request): JsonResponse
    {
        $file = $this->file($request);
        $withPrice = $this->canPrice($request);
        $userId = (int) $request->user()->id;
        $done = $this->guardWrite(function () use ($file, $withPrice, $userId): array {
            $supplierId = LcscCart::supplierId(true);
            try {
                $analysis = $this->cart->analyse($file->getRealPath(), $supplierId, $withPrice);
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages(['file' => $e->getMessage()]);
            }

            return $this->cart->apply($analysis['rows'], $supplierId, $withPrice, $file->getClientOriginalName(), $userId);
        });

        return response()->json(['done' => $done]);
    }

    private function file(Request $request): \Illuminate\Http\UploadedFile
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'mimes:csv,txt']]);

        return $request->file('file');
    }

    /** prices only for who may enter them */
    private function canPrice(Request $request): bool
    {
        return $request->user()->can('inventory.price.edit') || $request->user()->can('finance.price.manage');
    }
}
