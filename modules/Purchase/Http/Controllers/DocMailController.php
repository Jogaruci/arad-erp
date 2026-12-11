<?php

declare(strict_types=1);

namespace Modules\Purchase\Http\Controllers;

use App\Core\Http\Concerns\HandlesDatabaseWrites;
use App\Core\Support\MailSettings;
use App\Core\Support\Settings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Purchase\Services\DocMail;
use Modules\Purchase\Services\DocumentPdf;
use Throwable;

/** "Send by e-mail" for RFQs and POs (optional – printing / downloading stays as it was), and "Check mail now". */
final class DocMailController extends Controller
{
    use HandlesDatabaseWrites;

    /** Proposed recipients, subject, text and attachments for the dialog. */
    public function compose(Request $request, string $type, string $uuid): JsonResponse
    {
        [$doc, $vendor] = $this->load($request, $type, $uuid);
        $contacts = DB::table('pur_vendor_contacts')->where('supplier_id', $vendor->id)->whereNotNull('email')
            ->orderByDesc('is_primary')->orderBy('sort')->get(['name', 'email', 'role', 'is_primary']);
        $options = $contacts->map(fn ($c) => ['email' => strtolower($c->email), 'label' => trim($c->name . ($c->role ? ' – ' . $c->role : '')), 'primary' => (bool) $c->is_primary])->all();
        if ($vendor->email && ! collect($options)->contains('email', strtolower($vendor->email))) {
            $options[] = ['email' => strtolower($vendor->email), 'label' => 'Vendor e-mail', 'primary' => $options === []];
        }
        $first = $contacts->first();
        $company = (string) (Settings::company()['name'] ?? config('app.name'));
        $user = (string) $request->user()->name;
        $dear = 'Dear ' . ($first?->name ? trim(explode(' ', (string) $first->name)[0]) : 'Sir / Madam') . ',';
        $lines = DB::table($type === 'rfq' ? 'pur_rfq_lines' : 'pur_po_lines')->where($type === 'rfq' ? 'rfq_id' : 'po_id', $doc->id)->count();
        if ($type === 'rfq') {
            $subject = "Request for quotation {$doc->number} – {$company}";
            $body = "{$dear}\n\nplease quote the {$lines} item(s) of the attached request for quotation {$doc->number}: unit price in {$doc->currency_code}, MOQ, package quantity, lead time and shipping cost.\n"
                . "The Excel file has cells for your prices – you can fill it in and send it back.\n\nPlease keep \"{$doc->number}\" in the subject of your reply.\n\nBest regards,\n{$user}\n{$company}";
        } else {
            $subject = "Purchase order {$doc->number} – {$company}";
            $body = "{$dear}\n\nplease find attached our purchase order {$doc->number} ({$lines} item(s)).\nPlease confirm the order, the prices and the delivery date.\n\n"
                . "Please keep \"{$doc->number}\" in the subject of your reply.\n\nBest regards,\n{$user}\n{$company}";
        }
        $sender = MailSettings::sender('purchase');

        return response()->json([
            'options' => array_values($options),
            'to' => array_values(array_map(fn ($o) => $o['email'], array_filter($options, fn ($o) => $o['primary']))) ?: array_slice(array_map(fn ($o) => $o['email'], $options), 0, 1),
            'subject' => $subject,
            'body' => $body,
            'from' => trim($sender['from']['name'] . ' <' . $sender['from']['address'] . '>'),
            'attachments' => $type === 'rfq'
                ? [['key' => 'pdf', 'label' => "{$doc->number}.pdf (the RFQ)", 'on' => true], ['key' => 'xlsx', 'label' => "{$doc->number}.xlsx (for the vendor's prices)", 'on' => true]]
                : [['key' => 'pdf', 'label' => "{$doc->number}.pdf (the PO)", 'on' => true]],
            'markSent' => $type === 'rfq' ? $doc->status === 'draft' : $doc->status === 'approved',
            'mailReady' => ! in_array((string) config('mail.default'), ['log', 'array'], true) || MailSettings::sender('purchase')['mailer'] !== null,
        ]);
    }

    public function send(Request $request, string $type, string $uuid): RedirectResponse
    {
        [$doc, $vendor] = $this->load($request, $type, $uuid);
        $d = $request->validate([
            'to' => ['required', 'array', 'min:1', 'max:10'], 'to.*' => ['email:rfc'],
            'cc' => ['array', 'max:10'], 'cc.*' => ['email:rfc'],
            'subject' => ['required', 'string', 'max:250'],
            'body' => ['required', 'string', 'max:20000'],
            'attachments' => ['array'], 'attachments.*' => ['in:pdf,xlsx'],
            'mark_sent' => ['boolean'],
        ]);
        $files = [];
        $att = $d['attachments'] ?? [];
        $base = preg_replace('/[^A-Za-z0-9_-]+/', '-', $doc->number . ' ' . $vendor->name);
        if (in_array('pdf', $att, true)) {
            $controller = app($type === 'rfq' ? RfqController::class : PoController::class);
            $files[] = ['name' => $base . '.pdf', 'data' => DocumentPdf::render($controller->document($doc)), 'mime' => 'application/pdf'];
        }
        if ($type === 'rfq' && in_array('xlsx', $att, true)) {
            $resp = app(RfqController::class)->export($uuid, 'xlsx');
            $path = $resp->getFile()->getPathname();
            $files[] = ['name' => $base . '.xlsx', 'data' => (string) file_get_contents($path), 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
            @unlink($path);
        }
        try {
            DocMail::send($type, $doc, array_values(array_unique(array_map('strtolower', $d['to']))), array_values(array_unique(array_map('strtolower', $d['cc'] ?? []))),
                $d['subject'], $d['body'], $files, (int) $request->user()->id);
        } catch (Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['general' => 'The e-mail could not be sent: ' . mb_substr($e->getMessage(), 0, 300)]);
        }

        $note = '';
        if (! empty($d['mark_sent'])) {
            if ($type === 'rfq' && $doc->status === 'draft') {
                DB::table('pur_rfqs')->where('id', $doc->id)->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]);
                $note = ' Status: sent.';
            } elseif ($type === 'po' && $doc->status === 'approved') {
                DB::table('pur_pos')->where('id', $doc->id)->update(['status' => 'sent', 'sent_at' => now(), 'updated_at' => now()]);
                DB::table('pur_po_events')->insert(['po_id' => $doc->id, 'event' => 'sent', 'note' => 'E-mailed to ' . implode(', ', $d['to']), 'user_id' => $request->user()->id]);
                $note = ' Status: sent.';
            }
        } elseif ($type === 'po') {
            DB::table('pur_po_events')->insert(['po_id' => $doc->id, 'event' => 'mailed', 'note' => 'E-mailed to ' . implode(', ', $d['to']), 'user_id' => $request->user()->id]);
        }

        return back()->with('success', "{$doc->number} sent to " . implode(', ', $d['to']) . '.' . $note);
    }

    /** "Check mail now" (also runs every 5 minutes by itself). */
    public function check(): RedirectResponse
    {
        $r = DocMail::check();
        if ($r['error'] !== null) {
            return back()->with('error', 'Mailbox: ' . $r['error']);
        }

        return back()->with('success', $r['checked'] ? ($r['new'] > 0 ? "{$r['new']} new vendor e-mail(s) found." : 'No new vendor e-mails.') : 'The mailbox is being checked right now – try again in a minute.');
    }

    /** @return array{object, object} */
    private function load(Request $request, string $type, string $uuid): array
    {
        $u = $request->user();
        if ($type === 'rfq') {
            abort_unless($u->can('purchase.rfq.manage'), 403);
        } else {
            abort_unless($u->can('purchase.po.create') && $u->can('purchase.price.view'), 403);
        }
        $doc = DB::table(DocMail::TABLES[$type])->where('uuid', $uuid)->first();
        abort_if($doc === null, 404);
        if ($type === 'rfq' && $doc->status === 'cancelled') {
            throw ValidationException::withMessages(['general' => 'A cancelled RFQ is not sent.']);
        }
        if ($type === 'po' && ! in_array($doc->status, ['approved', 'sent', 'partial', 'received', 'closed'], true)) {
            throw ValidationException::withMessages(['general' => 'Only an approved purchase order can be sent to the vendor.']);
        }
        if ($doc->supplier_id === null) {
            throw ValidationException::withMessages(['general' => 'Choose the vendor of this custom RFQ first.']);
        }
        $vendor = DB::table('inv_suppliers')->where('id', $doc->supplier_id)->first();

        return [$doc, $vendor];
    }
}
