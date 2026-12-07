<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use App\Core\Support\Settings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Purchase settings: defaults printed on purchase orders, default GST rate of vendor invoices. */
final class SettingsController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('purchase/Settings', [
            'settings' => [
                'po_default_terms' => (string) Settings::get('purchase', 'po.default_terms', ''),
                'po_default_tax_note' => (string) Settings::get('purchase', 'po.default_tax_note', 'Exclusive'),
                'invoice_default_gst_rate' => (string) Settings::get('purchase', 'invoice.default_gst_rate', 18),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'po_default_terms' => ['nullable', 'string', 'max:500'],
            'po_default_tax_note' => ['nullable', 'string', 'max:100'],
            'invoice_default_gst_rate' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);
        $user = (int) $request->user()->id;
        Settings::put('purchase', 'po.default_terms', trim((string) ($data['po_default_terms'] ?? '')), $user);
        Settings::put('purchase', 'po.default_tax_note', trim((string) ($data['po_default_tax_note'] ?? '')) ?: 'Exclusive', $user);
        Settings::put('purchase', 'invoice.default_gst_rate', (float) $data['invoice_default_gst_rate'], $user);

        return back()->with('success', 'Purchase settings saved.');
    }
}
