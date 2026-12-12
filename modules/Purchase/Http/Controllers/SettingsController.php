<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use App\Core\Support\Settings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Purchase settings: defaults printed on purchase orders, terms and conditions templates, default GST rate of vendor invoices. */
final class SettingsController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('purchase/Settings', [
            'settings' => [
                'po_default_terms' => (string) Settings::get('purchase', 'po.default_terms', ''),
                'po_default_tax_note' => (string) Settings::get('purchase', 'po.default_tax_note', 'Exclusive'),
                'invoice_default_gst_rate' => (string) Settings::get('purchase', 'invoice.default_gst_rate', 18),
                'terms_templates' => self::termsTemplates(),
            ],
        ]);
    }

    /** Ready-made terms and conditions to put on a PO. @return list<array{name: string, text: string}> */
    public static function termsTemplates(): array
    {
        $list = Settings::get('purchase', 'po.terms_templates', []);

        return is_array($list) ? array_values(array_filter($list, fn ($t) => is_array($t) && isset($t['name'], $t['text']))) : [];
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'po_default_terms' => ['nullable', 'string', 'max:500'],
            'po_default_tax_note' => ['nullable', 'string', 'max:100'],
            'invoice_default_gst_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'terms_templates' => ['array', 'max:100'],
            'terms_templates.*.name' => ['required', 'string', 'max:100'],
            'terms_templates.*.text' => ['required', 'string', 'max:20000'],
        ], ['terms_templates.*.name.required' => 'Every template needs a name.', 'terms_templates.*.text.required' => 'Every template needs a text.']);
        $user = (int) $request->user()->id;
        Settings::put('purchase', 'po.default_terms', trim((string) ($data['po_default_terms'] ?? '')), $user);
        Settings::put('purchase', 'po.default_tax_note', trim((string) ($data['po_default_tax_note'] ?? '')) ?: 'Exclusive', $user);
        Settings::put('purchase', 'invoice.default_gst_rate', (float) $data['invoice_default_gst_rate'], $user);
        Settings::put('purchase', 'po.terms_templates', array_map(fn ($t) => ['name' => trim($t['name']), 'text' => trim($t['text'])], $data['terms_templates'] ?? []), $user);

        return back()->with('success', 'Purchase settings saved.');
    }
}
