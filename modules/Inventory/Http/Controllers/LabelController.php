<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Services\LabelService;

/**
 * Print page with labels 100 x 25 mm. The server (VPS) cannot reach the printer
 * in the office LAN, so the browser prints through the TSC driver
 * (paper size 100 x 25 mm, margins 0, scale 100 %).
 */
final class LabelController extends Controller
{
    public function __construct(private readonly LabelService $labels)
    {
    }

    public function show(Request $request, string $uuid): Response
    {
        $data = $request->validate(['copies' => ['nullable', 'integer', 'min:1', 'max:500']]);
        $item = DB::table('inv_items')->where('uuid', $uuid)->whereNull('deleted_at')->first(['id', 'code', 'name']);
        abort_if($item === null, 404);

        $svg = $this->labels->svgForItem((int) $item->id);
        $copies = (int) ($data['copies'] ?? 1);

        return response(self::page("Label {$item->code}", array_fill(0, $copies, $svg)))
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'no-store');
    }

    /** @param list<string> $svgs */
    public static function page(string $title, array $svgs): string
    {
        $title = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $labels = implode("\n", array_map(fn ($s) => '<div class="page">' . $s . '</div>', $svgs));
        $count = count($svgs);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{$title}</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@500&display=block" rel="stylesheet">
<style>
@page { size: 100mm 25mm; margin: 0; }
html, body { margin: 0; padding: 0; }
.page { width: 100mm; height: 25mm; overflow: hidden; page-break-after: always; break-after: page; }
.page:last-child { page-break-after: auto; break-after: auto; }
.page svg { display: block; }
.bar { font: 14px system-ui, sans-serif; padding: 12px; display: flex; gap: 12px; align-items: center; }
.bar button { font: inherit; padding: 6px 14px; background: #107f80; color: #fff; border: 0; border-radius: 6px; cursor: pointer; }
@media screen {
  body { background: #eee; }
  .page { background: #fff; margin: 0 12px 10px; box-shadow: 0 1px 3px rgba(0,0,0,.25); }
}
@media print { .bar { display: none; } }
</style>
</head>
<body>
<div class="bar"><button type="button" onclick="window.print()">Print</button>
<span>{$count} label(s) · printer TSC TE210 · paper 100 × 25 mm, margins none, scale 100 %</span></div>
{$labels}
<script>
function fitLabels(root) {
  root.querySelectorAll('text[data-fit]').forEach(function (t) {
    var max = parseFloat(t.getAttribute('data-fit'));
    var size = parseFloat(t.getAttribute('font-size')), min = size * 0.6;
    t.removeAttribute('textLength');
    var w = t.getComputedTextLength();
    while (w > max && size > min) { size = Math.max(min, size * 0.95); t.setAttribute('font-size', size); w = t.getComputedTextLength(); }
    if (w > max) { t.setAttribute('textLength', max); t.setAttribute('lengthAdjust', 'spacingAndGlyphs'); }
  });
}
(document.fonts ? document.fonts.ready : Promise.resolve()).then(function () {
  fitLabels(document);
  setTimeout(function () { window.print(); }, 200);
});
</script>
</body>
</html>
HTML;
    }
}
