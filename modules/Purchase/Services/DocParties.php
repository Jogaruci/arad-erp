<?php

declare(strict_types=1);

namespace Modules\Purchase\Services;

use App\Core\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Who is on a printed RFQ / PO:
 *  - Recipient (vendor): ATTN name, phone, e-mail – default: the vendor's primary contact;
 *  - Ship to: an editable block – default: our delivery address, for a service our main address;
 *    its ATTN is the person issuing the document – default: name, phone (HR record) and e-mail of who made it.
 * Empty columns mean "the default"; the forms show the defaults, so saving stores them.
 */
final class DocParties
{
    public const FIELDS = ['attn_name', 'attn_phone', 'attn_email', 'ship_to', 'ship_attn_name', 'ship_attn_phone', 'ship_attn_email'];

    /** @return array{name: string, phone: string, email: string} */
    public static function person(int $userId): array
    {
        $u = DB::table('users as u')->leftJoin('hr_employees as e', 'e.user_id', '=', 'u.id')->where('u.id', $userId)
            ->first(['u.name', 'u.email', 'e.phone', 'e.email as work_email']);

        return ['name' => trim((string) ($u->name ?? '')), 'phone' => trim((string) ($u->phone ?? '')),
            'email' => trim((string) (($u->work_email ?? '') ?: ($u->email ?? '')))];
    }

    /** "Ship to" block by default: line 1 (bold) name, then the address and GSTIN. */
    public static function defaultShipTo(bool $service): string
    {
        $c = Settings::company();
        $name = $service ? $c['name'] : (($c['delivery_name'] ?? '') ?: $c['name']);
        $address = $service ? $c['address'] : (($c['delivery_address'] ?? '') ?: $c['address']);
        $gstin = $service ? $c['gstin'] : (($c['delivery_gstin'] ?? '') ?: $c['gstin']);

        return trim($name . "\n" . trim((string) $address) . ($gstin !== '' ? "\n\nGSTIN " . $gstin : ''));
    }

    /**
     * Values to show / print: the saved ones or the defaults.
     *
     * @param object $doc pur_rfqs / pur_pos row (supplier_id, custom_kind, the FIELDS)
     * @return array<string, string>
     */
    public static function effective(object $doc, int $issuerId): array
    {
        $contact = $doc->supplier_id ? DB::table('pur_vendor_contacts')->where('supplier_id', $doc->supplier_id)
            ->orderByDesc('is_primary')->orderBy('sort')->first(['name', 'phone', 'email']) : null;
        $me = self::person($issuerId);
        $saved = fn (string $f) => trim((string) ($doc->{$f} ?? ''));
        // a group that was never saved (all empty) takes the defaults
        $attnSaved = $saved('attn_name') !== '' || $saved('attn_phone') !== '' || $saved('attn_email') !== '';
        $shipSaved = $saved('ship_attn_name') !== '' || $saved('ship_attn_phone') !== '' || $saved('ship_attn_email') !== '';

        return [
            'attn_name' => $attnSaved ? $saved('attn_name') : trim((string) ($contact->name ?? '')),
            'attn_phone' => $attnSaved ? $saved('attn_phone') : trim((string) ($contact->phone ?? '')),
            'attn_email' => $attnSaved ? $saved('attn_email') : trim((string) ($contact->email ?? '')),
            'ship_to' => $saved('ship_to') !== '' ? $saved('ship_to') : self::defaultShipTo(($doc->custom_kind ?? null) === 'service'),
            'ship_attn_name' => $shipSaved ? $saved('ship_attn_name') : $me['name'],
            'ship_attn_phone' => $shipSaved ? $saved('ship_attn_phone') : $me['phone'],
            'ship_attn_email' => $shipSaved ? $saved('ship_attn_email') : $me['email'],
        ];
    }

    /** Ready "Ship to" blocks for the form buttons. @return array{main: string, delivery: string} */
    public static function shipOptions(): array
    {
        return ['main' => self::defaultShipTo(true), 'delivery' => self::defaultShipTo(false)];
    }

    /** New RFQ / PO: the person issuing it. @return array<string, ?string> */
    public static function forNew(int $userId): array
    {
        $me = self::person($userId);

        return ['ship_attn_name' => $me['name'] ?: null, 'ship_attn_phone' => $me['phone'] ?: null, 'ship_attn_email' => $me['email'] ?: null];
    }

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'attn_name' => ['nullable', 'string', 'max:150'], 'attn_phone' => ['nullable', 'string', 'max:60'], 'attn_email' => ['nullable', 'string', 'max:150'],
            'ship_to' => ['nullable', 'string', 'max:1000'],
            'ship_attn_name' => ['nullable', 'string', 'max:150'], 'ship_attn_phone' => ['nullable', 'string', 'max:60'], 'ship_attn_email' => ['nullable', 'string', 'max:150'],
        ];
    }

    /** @return array<string, ?string> */
    public static function fromInput(array $data): array
    {
        $out = [];
        foreach (self::FIELDS as $f) {
            $v = trim((string) ($data[$f] ?? ''));
            $out[$f] = $v !== '' ? $v : null;
        }

        return $out;
    }

    /** For DocumentHtml / DocumentPdf. @return array{attn: list<string>, ship_text: string, ship_attn: list<string>} */
    public static function print(array $p): array
    {
        $lines = fn (string $n, string $ph, string $em) => array_values(array_filter([
            'ATTN: ' . $n, $ph !== '' ? 'Phone: ' . $ph : '', $em !== '' ? 'Email: ' . $em : '',
        ], fn ($l) => $l !== ''));

        return [
            'attn' => $lines($p['attn_name'], $p['attn_phone'], $p['attn_email']),
            'ship_text' => $p['ship_to'],
            'ship_attn' => $lines($p['ship_attn_name'], $p['ship_attn_phone'], $p['ship_attn_email']),
        ];
    }
}
