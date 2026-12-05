<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Illuminate\Support\Facades\DB;
use Modules\Inventory\Support\QrCode;

/**
 * Item labels 100 x 25 mm (TSC TE210):
 *   line 1 small, line 2 big, line 3 small, QR code with the part number on the right.
 * Each line is a list of tokens (fields, attributes, fixed text) joined by spaces.
 * The QR code is printed only when the part number is used in one of the lines.
 * Too long lines are shrunk to fit in the browser (data-fit, see label-fit script).
 */
final class LabelService
{
    /** fields that can be put on a label */
    public const FIELDS = [
        'name' => 'Name',
        'code' => 'ARAD code',
        'part_number' => 'Part Number',
        'manufacturer' => 'Manufacturer',
        'package' => 'Package',
        'mounting' => 'Mounting',
        'packing' => 'Packing',
        'pack_quantity' => 'Qty / package',
        'category' => 'Category',
        'rohs' => 'RoHS',
        'description' => 'Description',
    ];

    public const MAX_PER_LINE = 5;

    /** used when no category up the tree has its own layout */
    public const DEFAULT_LINES = [
        [['t' => 'field', 'k' => 'name']],
        [['t' => 'field', 'k' => 'part_number']],
        [['t' => 'field', 'k' => 'code']],
    ];

    // geometry in mm, taken from the sample sticker
    private const W = 100;
    private const H = 25;
    private const X = 3.2;
    private const TEXT_END_WITH_QR = 75.2;
    private const TEXT_END_NO_QR = 97;
    private const LINES = [
        ['y' => 6.25, 'size' => 4.3],
        ['y' => 15.9, 'size' => 8.5],
        ['y' => 22.7, 'size' => 4.3],
    ];
    private const QR_X = 76.7;
    private const QR_Y = 1.7;
    private const QR_SIZE = 21.6;

    public function __construct(
        private readonly CategorySchema $schemas,
        private readonly ItemAttributes $attributes,
    ) {
    }

    /** @return array{lines: list<list<array<string,string>>>, from_category_id: ?int, from_category: ?string} */
    public function layoutFor(int $categoryId): array
    {
        $row = DB::table('inv_category_labels as l')
            ->join('inv_categories as c', 'c.id', '=', 'l.category_id')
            ->whereRaw('(SELECT path FROM inv_categories WHERE id = ?) <@ c.path', [$categoryId])
            ->orderByDesc('c.depth')
            ->first(['l.lines', 'c.id', 'c.name']);

        return $row
            ? ['lines' => json_decode((string) $row->lines, true), 'from_category_id' => (int) $row->id, 'from_category' => $row->name]
            : ['lines' => self::DEFAULT_LINES, 'from_category_id' => null, 'from_category' => null];
    }

    /** Tokens to choose from in a category: fields + its attributes. @return list<array{t:string,k:string,label:string}> */
    public function catalog(int $categoryId): array
    {
        $result = [];
        foreach (self::FIELDS as $key => $label) {
            $result[] = ['t' => 'field', 'k' => $key, 'label' => $label];
        }
        foreach ($this->schemas->for($categoryId)['attributes'] as $a) {
            $result[] = ['t' => 'attr', 'k' => (string) $a['code'], 'label' => (string) $a['name']];
        }

        return $result;
    }

    /**
     * @param list<list<array<string,string>>> $lines
     * @return list<list<array<string,string>>>
     */
    public static function clean(array $lines): array
    {
        $result = [];
        for ($i = 0; $i < 3; $i++) {
            $line = [];
            foreach (array_slice((array) ($lines[$i] ?? []), 0, self::MAX_PER_LINE) as $token) {
                $t = (string) ($token['t'] ?? '');
                if ($t === 'text') {
                    $v = mb_substr(trim((string) ($token['v'] ?? '')), 0, 60);
                    if ($v !== '') {
                        $line[] = ['t' => 'text', 'v' => $v];
                    }
                } elseif (in_array($t, ['field', 'attr'], true) && preg_match('/^[a-z][a-z0-9_]{0,63}$/', (string) ($token['k'] ?? ''))) {
                    if ($t === 'field' && ! isset(self::FIELDS[$token['k']])) {
                        continue;
                    }
                    $line[] = ['t' => $t, 'k' => (string) $token['k']];
                }
            }
            $result[] = $line;
        }

        return $result;
    }

    /** Values of an item for all tokens. @return array{field: array<string,?string>, attr: array<string,?string>} */
    public function values(int $itemId): array
    {
        $item = DB::table('inv_items as i')
            ->join('inv_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('inv_manufacturers as m', 'm.id', '=', 'i.manufacturer_id')
            ->leftJoin('inv_packages as p', 'p.id', '=', 'i.package_id')
            ->leftJoin('inv_mounting_types as mt', 'mt.id', '=', 'i.mounting_type_id')
            ->leftJoin('inv_packing_types as pt', 'pt.id', '=', 'i.packing_type_id')
            ->where('i.id', $itemId)
            ->first([
                'i.category_id', 'i.name', 'i.code', 'i.part_number', 'i.pack_quantity', 'i.rohs', 'i.description', 'i.unit_code',
                'm.name as manufacturer', 'p.name as package', 'mt.name as mounting', 'pt.name as packing', 'c.name as category',
            ]);
        abort_if($item === null, 404);

        $qty = $item->pack_quantity !== null ? rtrim(rtrim((string) $item->pack_quantity, '0'), '.') : null;
        $fields = [
            'name' => $item->name,
            'code' => $item->code,
            'part_number' => $item->part_number,
            'manufacturer' => $item->manufacturer,
            'package' => $item->package,
            'mounting' => $item->mounting,
            'packing' => $item->packing,
            'pack_quantity' => $qty !== null ? $qty . ' ' . $item->unit_code : null,
            'category' => $item->category,
            'rohs' => $item->rohs === 'yes' ? 'RoHS' : null,
            'description' => $item->description,
        ];

        $stored = $this->attributes->load($itemId);
        $attrs = [];
        foreach ($this->schemas->for((int) $item->category_id)['attributes'] as $a) {
            $attrs[(string) $a['code']] = $this->attributes->display($a, $stored[$a['id']] ?? null);
        }

        return ['field' => $fields, 'attr' => $attrs, 'category_id' => (int) $item->category_id];
    }

    /** SVG of one label (100 x 25 mm). */
    public function svg(array $lines, array $values): string
    {
        $usesPartNumber = false;
        $texts = [];
        foreach ($lines as $line) {
            $parts = [];
            foreach ($line as $token) {
                if ($token['t'] === 'text') {
                    $parts[] = $token['v'];
                    continue;
                }
                if ($token['t'] === 'field' && $token['k'] === 'part_number') {
                    $usesPartNumber = true;
                }
                $v = $values[$token['t']][$token['k']] ?? null;
                if ($v !== null && trim($v) !== '') {
                    $parts[] = trim($v);
                }
            }
            $texts[] = implode(' ', $parts);
        }

        $partNumber = trim((string) ($values['field']['part_number'] ?? ''));
        $matrix = $usesPartNumber && $partNumber !== '' ? QrCode::matrix($partNumber) : null;
        $textEnd = $matrix ? self::TEXT_END_WITH_QR : self::TEXT_END_NO_QR;

        $e = fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $out = '<svg xmlns="http://www.w3.org/2000/svg" class="erp-label" width="' . self::W . 'mm" height="' . self::H . 'mm" viewBox="0 0 ' . self::W . ' ' . self::H . '">';
        $out .= '<rect width="' . self::W . '" height="' . self::H . '" fill="#fff"/>';
        // text never runs into the QR code
        $clip = 'lc' . ($matrix ? 'q' : 'n');
        $out .= '<clipPath id="' . $clip . '"><rect x="0" y="0" width="' . ($textEnd + 0.3) . '" height="' . self::H . '"/></clipPath><g clip-path="url(#' . $clip . ')">';
        foreach (self::LINES as $i => $geo) {
            if (($texts[$i] ?? '') === '') {
                continue;
            }
            $out .= sprintf(
                '<text x="%s" y="%s" font-size="%s" data-fit="%s" font-family="Poppins, Arial, sans-serif" font-weight="500" fill="#000">%s</text>',
                self::X, $geo['y'], $geo['size'], round($textEnd - self::X, 2), $e($texts[$i])
            );
        }
        $out .= '</g>';
        if ($matrix) {
            $n = count($matrix);
            $scale = round(self::QR_SIZE / $n, 5);
            $out .= '<path transform="translate(' . self::QR_X . ' ' . self::QR_Y . ') scale(' . $scale . ')" shape-rendering="crispEdges" fill="#000" d="' . QrCode::svgPath($matrix) . '"/>';
        }

        return $out . '</svg>';
    }

    /** Tokens that have no value for this item ("t:k"), shown greyed in the editor. @return list<string> */
    public static function missing(array $lines, array $values): array
    {
        $result = [];
        foreach ($lines as $line) {
            foreach ($line as $token) {
                if ($token['t'] !== 'text' && trim((string) ($values[$token['t']][$token['k']] ?? '')) === '') {
                    $result[] = $token['t'] . ':' . $token['k'];
                }
            }
        }

        return $result;
    }

    public function svgForItem(int $itemId): string
    {
        $values = $this->values($itemId);

        return $this->svg($this->layoutFor($values['category_id'])['lines'], $values);
    }
}
