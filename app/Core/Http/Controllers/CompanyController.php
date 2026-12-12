<?php

declare(strict_types=1);

namespace App\Core\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\CompanyFields;
use App\Core\Support\Settings;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Company details printed on documents (PO, RFQ, later invoices). */
final class CompanyController extends Controller
{
    use HandlesDatabaseWrites;

    public function edit(): Response
    {
        return Inertia::render('core/Company', ['company' => Settings::companyRaw(), 'labels' => CompanyFields::LABELS, 'accountType' => CompanyFields::ACCOUNT_TYPE]);
    }

    public function update(Request $request): RedirectResponse
    {
        $rules = [];
        foreach (array_keys(CompanyFields::LABELS) as $key) {
            $rules[$key] = ['nullable', 'string', in_array($key, ['address', 'delivery_address', 'document_footer'], true) ? 'max:1000' : 'max:200'];
        }
        $rules['email'][] = 'email';
        $rules['logo'] = ['nullable', 'file', 'mimes:png,jpg,jpeg,webp,svg', 'max:512'];
        $rules['remove_logo'] = ['boolean'];
        $data = $request->validate($rules);

        $company = Settings::companyRaw();
        unset($company['delivery_attn']);   // ATTN is entered on each RFQ / PO
        foreach (array_keys(CompanyFields::LABELS) as $key) {
            $company[$key] = trim((string) ($data[$key] ?? ''));
        }
        if ($request->boolean('remove_logo')) {
            $company['logo'] = '';
        }
        if ($request->hasFile('logo')) {
            $file = $request->file('logo');
            $content = (string) file_get_contents($file->getRealPath());
            $mime = (string) $file->getMimeType();
            if (strtolower($file->getClientOriginalExtension()) === 'svg' || str_contains($mime, 'svg')) {
                // SVG (e.g. the full logo with text): no scripts or event handlers
                if (preg_match('/<script|\son[a-z]+\s*=|javascript:|<foreignObject/i', $content)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['logo' => 'This SVG contains scripts – export it again as a plain SVG.']);
                }
                $mime = 'image/svg+xml';
            }
            $company['logo'] = 'data:' . $mime . ';base64,' . base64_encode($content);
        }

        $this->guardWrite(fn () => Settings::put('core', 'company', $company, (int) $request->user()->id));

        return back()->with('success', 'Company details saved.');
    }
}
