<?php

declare(strict_types=1);

namespace Modules\Hr\Support;

/**
 * ID card and business card designs: default layouts, the list of placeholders, and cleaning of what the editor sends.
 * Positions and sizes are in millimetres from the top-left corner of the card, font sizes in points.
 */
final class CardDesign
{
    public const KINDS = ['id_card' => 'ID card', 'business_card' => 'Business card'];
    public const TYPES = ['text', 'icon', 'qr', 'photo', 'logo', 'barcode', 'rect'];
    public const ICONS = ['phone', 'cellphone', 'email', 'email-outline', 'at', 'web', 'map-marker', 'domain', 'account', 'card-account-details', 'whatsapp', 'linkedin'];
    public const FONTS = ['poppins', 'helvetica'];
    public const WEIGHTS = ['light', 'regular', 'medium', 'bold'];

    /** Placeholder => description (for the editor). */
    public const PLACEHOLDERS = [
        'name' => 'Full name', 'first_name' => 'First name', 'middle_name' => 'Middle name', 'last_name' => 'Last name',
        'code' => 'Employee code', 'username' => 'Username', 'position' => 'Position', 'department' => 'Department',
        'phone' => 'Phone', 'alt_phone' => 'Alternative phone', 'email' => 'Work e-mail', 'blood_group' => 'Blood group',
        'emergency_name' => 'Emergency contact', 'emergency_phone' => 'Emergency phone', 'join_date' => 'Joining date',
        'birth_date' => 'Date of birth', 'location' => 'Work location', 'valid_till' => 'Valid till (card)',
        'company' => 'Company (card settings)', 'address' => 'Address (card settings)', 'website' => 'Website (card settings)',
        'company_phone' => 'Company phone (card settings)', 'company_email' => 'Company e-mail (card settings)',
    ];

    /** @return array{width: float, height: float} */
    public static function size(string $kind): array
    {
        return $kind === 'id_card' ? ['width' => 54.0, 'height' => 85.6] : ['width' => 88.9, 'height' => 50.8];
    }

    /** @param array<string, string> $company @return array<string, mixed> */
    public static function defaults(string $kind, array $company): array
    {
        $address = trim((string) preg_replace('/\s*\R\s*/', "\n", (string) ($company['address'] ?? '')));
        $base = [
            'company' => (string) ($company['name'] ?? ''),
            'address' => $address,
            'website' => preg_replace('#^https?://#i', '', (string) ($company['website'] ?? '')),
            'phone' => (string) ($company['phone'] ?? ''),
            'email' => (string) ($company['email'] ?? ''),
            'valid_years' => 2,
            'qr' => ['mode' => 'vcard', 'text' => ''],
        ];
        $teal = '#0e7c86';
        $ink = '#0f172a';
        $grey = '#475569';
        $t = fn (string $id, float $x, float $y, float $w, float $h, string $text, float $size, string $weight = 'regular', string $color = '#0f172a', string $align = 'left', array $more = []) => [
            'id' => $id, 'type' => 'text', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'text' => $text, 'font' => 'poppins', 'weight' => $weight,
            'size' => $size, 'color' => $color, 'align' => $align, 'upper' => false, 'line_height' => 1.25, 'fit' => true, 'spacing' => 0] + $more;
        $icon = fn (string $id, float $x, float $y, string $icon, string $when) => ['id' => $id, 'type' => 'icon', 'x' => $x, 'y' => $y, 'w' => 2.6, 'h' => 2.6, 'icon' => $icon, 'color' => $teal, 'when' => $when];

        if ($kind === 'business_card') {
            return $base + [
                'front' => ['bg_color' => '#ffffff', 'elements' => [
                    ['id' => 'logo', 'type' => 'logo', 'x' => 64.0, 'y' => 4.0, 'w' => 20.0, 'h' => 9.0, 'align' => 'right'],
                    $t('company', 6, 5, 52, 4, '{company}', 6.5, 'medium', $grey),
                    $t('name', 6, 15.5, 55, 7, '{name}', 14, 'bold', $ink, 'left', ['upper' => true]),
                    $t('position', 6, 22.6, 55, 4, '{position} · {department}', 7.5, 'regular', $teal),
                    ['id' => 'line', 'type' => 'rect', 'x' => 6.0, 'y' => 27.6, 'w' => 52.0, 'h' => 0.35, 'fill' => $teal, 'stroke' => null, 'stroke_width' => 0, 'radius' => 0],
                    $icon('i_phone', 6, 29.9, 'phone', 'phone'),
                    $t('phone', 10, 29.6, 48, 3.4, '{phone}', 7),
                    $icon('i_mail', 6, 33.9, 'at', 'email'),
                    $t('email', 10, 33.6, 48, 3.4, '{email}', 7),
                    $icon('i_addr', 6, 37.9, 'map-marker', 'address'),
                    $t('address', 10, 37.6, 48, 6.4, '{address}', 6.5, 'regular', $ink, 'left', ['fit' => true]),
                    $t('website', 10, 44.4, 48, 3.4, '{website}', 7, 'medium', $teal),
                    ['id' => 'qr', 'type' => 'qr', 'x' => 63.5, 'y' => 25.0, 'w' => 20.0, 'h' => 20.0, 'color' => $ink, 'fill' => null],
                ]],
                'back' => ['bg_color' => $teal, 'elements' => [
                    $t('b_company', 6, 19, 76.9, 7, '{company}', 13, 'bold', '#ffffff', 'center', ['upper' => true, 'spacing' => 0.6]),
                    $t('b_web', 6, 28, 76.9, 4, '{website}', 7.5, 'regular', '#e2f3f4', 'center', ['spacing' => 0.4]),
                ]],
            ];
        }

        return $base + [
            'front' => ['bg_color' => '#ffffff', 'elements' => [
                ['id' => 'band', 'type' => 'rect', 'x' => 0.0, 'y' => 0.0, 'w' => 54.0, 'h' => 21.0, 'fill' => $teal, 'stroke' => null, 'stroke_width' => 0, 'radius' => 0],
                $t('company', 3, 3.2, 48, 8, '{company}', 7.5, 'bold', '#ffffff', 'center', ['upper' => true]),
                ['id' => 'photo', 'type' => 'photo', 'x' => 14.0, 'y' => 13.0, 'w' => 26.0, 'h' => 26.0, 'shape' => 'circle', 'radius' => 0, 'stroke' => '#ffffff', 'stroke_width' => 1.0],
                $t('name', 3, 41.5, 48, 6, '{name}', 11, 'bold', $ink, 'center'),
                $t('position', 3, 47.8, 48, 4, '{position}', 7.5, 'medium', $teal, 'center'),
                $t('department', 3, 51.6, 48, 3.6, '{department}', 6.5, 'regular', $grey, 'center'),
                $t('code', 3, 57, 48, 3.6, 'ID: {code}', 7, 'medium', $ink, 'center'),
                $t('blood', 3, 60.8, 48, 3.6, 'Blood group: {blood_group}', 6.5, 'regular', $grey, 'center'),
                $t('valid', 3, 64.6, 48, 3.6, 'Valid till: {valid_till}', 6.5, 'regular', $grey, 'center'),
                ['id' => 'barcode', 'type' => 'barcode', 'x' => 10.0, 'y' => 70.0, 'w' => 34.0, 'h' => 8.0, 'text' => '{code}', 'color' => '#000000'],
                ['id' => 'foot', 'type' => 'rect', 'x' => 0.0, 'y' => 82.6, 'w' => 54.0, 'h' => 3.0, 'fill' => $teal, 'stroke' => null, 'stroke_width' => 0, 'radius' => 0],
            ]],
            'back' => ['bg_color' => '#ffffff', 'elements' => [
                $t('b_found', 3, 6, 48, 4, 'If found, please return to:', 6.5, 'regular', $grey, 'center'),
                $t('b_company', 3, 10.5, 48, 4.5, '{company}', 7.5, 'bold', $ink, 'center'),
                $t('b_address', 4, 15.5, 46, 12, '{address}', 6.5, 'regular', $ink, 'center'),
                $t('b_phone', 3, 28, 48, 3.6, 'Phone: {company_phone}', 6.5, 'regular', $ink, 'center'),
                $t('b_em', 3, 36, 48, 4, 'In emergency contact', 7, 'bold', $teal, 'center', ['when' => 'emergency_phone']),
                $t('b_emname', 3, 40.4, 48, 3.6, '{emergency_name}', 7, 'medium', $ink, 'center'),
                $t('b_emphone', 3, 44.2, 48, 3.6, '{emergency_phone}', 7, 'regular', $ink, 'center'),
                ['id' => 'qr', 'type' => 'qr', 'x' => 17.0, 'y' => 52.0, 'w' => 20.0, 'h' => 20.0, 'color' => $ink, 'fill' => null],
                $t('b_web', 3, 76, 48, 3.6, '{website}', 6.5, 'medium', $teal, 'center'),
            ]],
        ];
    }

    /**
     * Cleans the settings sent by the editor (unknown keys dropped, numbers clamped).
     * @param array<string, mixed> $in @return array<string, mixed>
     */
    public static function sanitize(array $in, float $width, float $height): array
    {
        $str = fn ($v, int $max = 500) => mb_substr(trim((string) $v), 0, $max);
        $out = [
            'company' => $str($in['company'] ?? '', 200),
            'address' => mb_substr(str_replace("\r", '', (string) ($in['address'] ?? '')), 0, 500),
            'website' => $str($in['website'] ?? '', 200),
            'phone' => $str($in['phone'] ?? '', 60),
            'email' => $str($in['email'] ?? '', 200),
            'valid_years' => max(0, min(10, (int) ($in['valid_years'] ?? 2))),
            'qr' => [
                'mode' => ($in['qr']['mode'] ?? 'vcard') === 'text' ? 'text' : 'vcard',
                'text' => mb_substr((string) ($in['qr']['text'] ?? ''), 0, 1000),
            ],
        ];
        foreach (['front', 'back'] as $side) {
            $s = (array) ($in[$side] ?? []);
            $els = [];
            foreach (array_slice((array) ($s['elements'] ?? []), 0, 80) as $i => $el) {
                $el = self::element((array) $el, $width, $height, $i);
                if ($el !== null) {
                    $els[] = $el;
                }
            }
            $out[$side] = ['bg_color' => self::color($s['bg_color'] ?? '#ffffff') ?? '#ffffff', 'elements' => $els];
        }

        return $out;
    }

    /** @param array<string, mixed> $e @return array<string, mixed>|null */
    private static function element(array $e, float $width, float $height, int $i): ?array
    {
        $type = (string) ($e['type'] ?? '');
        if (! in_array($type, self::TYPES, true)) {
            return null;
        }
        $num = fn ($v, float $min, float $max, float $def) => is_numeric($v) ? round(max($min, min($max, (float) $v)), 2) : $def;
        $out = [
            'id' => preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($e['id'] ?? '')) ?: 'el' . $i,
            'type' => $type,
            'x' => $num($e['x'] ?? 0, -$width, $width * 2, 0),
            'y' => $num($e['y'] ?? 0, -$height, $height * 2, 0),
            'w' => $num($e['w'] ?? 10, 0.1, $width * 2, 10),
            'h' => $num($e['h'] ?? 5, 0.1, $height * 2, 5),
        ];
        $when = (string) ($e['when'] ?? '');
        if ($when !== '' && isset(self::PLACEHOLDERS[$when])) {
            $out['when'] = $when;
        }
        switch ($type) {
            case 'text':
                $out += [
                    'text' => mb_substr((string) ($e['text'] ?? ''), 0, 500),
                    'font' => in_array($e['font'] ?? '', self::FONTS, true) ? $e['font'] : 'poppins',
                    'weight' => in_array($e['weight'] ?? '', self::WEIGHTS, true) ? $e['weight'] : 'regular',
                    'size' => $num($e['size'] ?? 8, 3, 72, 8),
                    'color' => self::color($e['color'] ?? null) ?? '#000000',
                    'align' => in_array($e['align'] ?? '', ['left', 'center', 'right'], true) ? $e['align'] : 'left',
                    'upper' => (bool) ($e['upper'] ?? false),
                    'line_height' => $num($e['line_height'] ?? 1.25, 0.8, 3, 1.25),
                    'fit' => (bool) ($e['fit'] ?? true),
                    'spacing' => $num($e['spacing'] ?? 0, -2, 10, 0),
                ];
                break;
            case 'icon':
                $out += ['icon' => in_array($e['icon'] ?? '', self::ICONS, true) ? $e['icon'] : 'phone', 'color' => self::color($e['color'] ?? null) ?? '#000000'];
                break;
            case 'qr':
                $out += ['color' => self::color($e['color'] ?? null) ?? '#000000', 'fill' => self::color($e['fill'] ?? null)];
                break;
            case 'barcode':
                $out += ['text' => mb_substr((string) ($e['text'] ?? '{code}'), 0, 60), 'color' => self::color($e['color'] ?? null) ?? '#000000'];
                break;
            case 'photo':
                $out += [
                    'shape' => in_array($e['shape'] ?? '', ['rect', 'round', 'circle'], true) ? $e['shape'] : 'rect',
                    'radius' => $num($e['radius'] ?? 0, 0, 50, 0),
                    'stroke' => self::color($e['stroke'] ?? null),
                    'stroke_width' => $num($e['stroke_width'] ?? 0, 0, 5, 0),
                ];
                break;
            case 'logo':
                $out += ['align' => in_array($e['align'] ?? '', ['left', 'center', 'right'], true) ? $e['align'] : 'center'];
                break;
            case 'rect':
                $out += [
                    'fill' => self::color($e['fill'] ?? null),
                    'stroke' => self::color($e['stroke'] ?? null),
                    'stroke_width' => $num($e['stroke_width'] ?? 0, 0, 5, 0),
                    'radius' => $num($e['radius'] ?? 0, 0, 50, 0),
                    'shape' => ($e['shape'] ?? '') === 'ellipse' ? 'ellipse' : 'rect',
                ];
                break;
        }

        return $out;
    }

    public static function color(mixed $v): ?string
    {
        $v = trim((string) $v);

        return preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : (preg_match('/^#[0-9a-fA-F]{3}$/', $v) ? strtolower('#' . $v[1] . $v[1] . $v[2] . $v[2] . $v[3] . $v[3]) : null);
    }

    /**
     * Fills the placeholders. Returns null when the text has placeholders and all of them are empty (the element is skipped).
     * Separators left at the ends or doubled by empty values (" · ", " | ", ", ", " - ") are removed.
     * @param array<string, string> $data
     */
    public static function fill(string $text, array $data): ?string
    {
        $found = 0;
        $filled = 0;
        $out = preg_replace_callback('/\{([a-z_]+)\}/', function ($m) use ($data, &$found, &$filled) {
            if (! array_key_exists($m[1], $data)) {
                return $m[0];
            }
            $found++;
            $v = trim((string) $data[$m[1]]);
            if ($v !== '') {
                $filled++;
            }

            return $v;
        }, $text) ?? $text;
        if ($found > 0 && $filled === 0) {
            return null;
        }
        $lines = [];
        foreach (explode("\n", $out) as $line) {
            $sep = '(?:\s+[·|•–-]\s+|\s*,\s+)';
            $line = (string) preg_replace("/^(?:{$sep})+|(?:{$sep})+$/u", '', $line);
            $line = (string) preg_replace("/({$sep})(?:{$sep})+/u", '$1', $line);
            $line = trim((string) preg_replace('/^[·|•,–-]\s*|\s*[·|•,–-]$/u', '', trim($line)));
            if ($line !== '' || $found === 0) {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }
}
