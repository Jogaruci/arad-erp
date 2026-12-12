<?php

declare(strict_types=1);

namespace App\Core\Support;

use RuntimeException;
use ZipArchive;

/**
 * Small XLSX writer (one sheet, a few styles) for formatted exports that open in
 * Excel, LibreOffice / OpenOffice and Google Sheets. No external package.
 *
 * Styles: 'title', 'label', 'value', 'head', 'cell', 'num', 'muted', 'money', 'money_grey', 'money_total', 'cell_grey', 'label_total',
 * 'wrap' (text on several lines, no border), 'input' (empty bordered cell with a light fill, for the other side to fill in),
 * 'thead' / 'tcell' / 'tnum': table with dark (80 %) borders, centred vertically and aligned left (parts lists of BOM / WO).
 */
final class SimpleXlsx
{
    private const STYLE = ['default' => 0, 'title' => 1, 'label' => 2, 'value' => 3, 'head' => 4, 'cell' => 5, 'num' => 6, 'muted' => 7, 'money' => 8, 'money_grey' => 9, 'money_total' => 10, 'cell_grey' => 11, 'label_total' => 12, 'wrap' => 13, 'input' => 14, 'thead' => 15, 'tcell' => 16, 'tnum' => 17];

    /** @var list<array{cells: list<array{0: mixed, 1: string}>, height: ?float}> */
    private array $rows = [];
    /** @var list<string> */
    private array $merges = [];
    private ?int $headerRow = null;
    private string $orientation = 'landscape';
    private bool $freezeHeader = true;

    /** @param list<float> $widths column widths in characters */
    public function __construct(private readonly string $sheetName, private readonly array $widths)
    {
    }

    /** @param list<mixed> $values @param string|list<string> $style */
    public function row(array $values, string|array $style = 'default', ?float $height = null): int
    {
        $cells = [];
        foreach ($values as $i => $v) {
            $cells[] = [$v, is_array($style) ? ($style[$i] ?? 'default') : $style];
        }
        $this->rows[] = ['cells' => $cells, 'height' => $height];

        return count($this->rows);
    }

    /** the table header row: repeated on every printed page */
    public function header(array $values, string $style = 'head'): int
    {
        $this->headerRow = $this->row($values, $style, 22);

        return $this->headerRow;
    }

    /** portrait page (documents like an RFQ); no frozen header rows */
    public function portrait(): self
    {
        $this->orientation = 'portrait';
        $this->freezeHeader = false;

        return $this;
    }

    public function merge(string $range): void
    {
        $this->merges[] = $range;
    }

    public function save(string $path): void
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot write the XLSX file.');
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $name = htmlspecialchars(mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $this->sheetName) ?? 'Sheet1', 0, 31), ENT_XML1);
        $printTitles = $this->headerRow ? '<definedNames><definedName name="_xlnm.Print_Titles" localSheetId="0">\'' . $name . '\'!$'
            . $this->headerRow . ':$' . $this->headerRow . '</definedName></definedNames>' : '';
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . $name . '" sheetId="1" r:id="rId1"/></sheets>' . $printTitles . '</workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/styles.xml', $this->styles());
        $zip->addFromString('xl/worksheets/sheet1.xml', $this->sheet());
        $zip->close();
    }

    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="2"><numFmt numFmtId="164" formatCode="#,##0.####"/><numFmt numFmtId="165" formatCode="#,##0.00"/></numFmts>'
            . '<fonts count="6">'
            . '<font><sz val="10"/><name val="Arial"/></font>'
            . '<font><b/><sz val="16"/><name val="Arial"/></font>'
            . '<font><b/><sz val="10"/><name val="Arial"/></font>'
            . '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Arial"/></font>'
            . '<font><sz val="9"/><color rgb="FF666666"/><name val="Arial"/></font>'
            . '<font><sz val="10"/><color rgb="FF999999"/><name val="Arial"/></font>'
            . '</fonts>'
            . '<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF107F80"/><bgColor indexed="64"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFF8DC"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="3"><border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left style="thin"><color rgb="FF999999"/></left><right style="thin"><color rgb="FF999999"/></right>'
            . '<top style="thin"><color rgb="FF999999"/></top><bottom style="thin"><color rgb="FF999999"/></bottom><diagonal/></border>'
            . '<border><left style="thin"><color rgb="FF333333"/></left><right style="thin"><color rgb="FF333333"/></right>'
            . '<top style="thin"><color rgb="FF333333"/></top><bottom style="thin"><color rgb="FF333333"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="18">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                                       // default
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                      // title
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                      // label
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment horizontal="left"/></xf>'                // value
            . '<xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">'
            . '<alignment vertical="center" wrapText="1"/></xf>'                                                                                     // head
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>' // cell
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1">'
            . '<alignment horizontal="right" vertical="top"/></xf>'                                                                                  // num
            . '<xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                                      // muted
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'                         // money
            . '<xf numFmtId="165" fontId="5" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1"/>'          // money_grey
            . '<xf numFmtId="165" fontId="2" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyBorder="1"/>'          // money_total
            . '<xf numFmtId="0" fontId="5" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>' // cell_grey
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1"/>'                                  // label_total
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'   // wrap
            . '<xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>' // input
            . '<xf numFmtId="0" fontId="3" fillId="2" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1">'
            . '<alignment horizontal="left" vertical="center" wrapText="1"/></xf>'                                                                  // thead
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="2" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>' // tcell
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="2" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1">'
            . '<alignment horizontal="left" vertical="center"/></xf>'                                                                              // tnum
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private function sheet(): string
    {
        $cols = '';
        foreach ($this->widths as $i => $w) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        $rows = '';
        foreach ($this->rows as $r => $row) {
            $n = $r + 1;
            $rows .= '<row r="' . $n . '"' . ($row['height'] ? ' ht="' . $row['height'] . '" customHeight="1"' : '') . '>';
            foreach ($row['cells'] as $c => [$value, $style]) {
                $ref = self::col($c) . $n;
                $s = self::STYLE[$style] ?? 0;
                if ($value === null || $value === '') {
                    $rows .= '<c r="' . $ref . '" s="' . $s . '"/>';
                } elseif (is_int($value) || is_float($value) || (($style === 'num' || $style === 'tnum') && is_numeric($value))) {
                    $rows .= '<c r="' . $ref . '" s="' . $s . '"><v>' . (0 + $value) . '</v></c>';
                } else {
                    $text = htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $rows .= '<c r="' . $ref . '" s="' . $s . '" t="inlineStr"><is><t xml:space="preserve">' . $text . '</t></is></c>';
                }
            }
            $rows .= '</row>';
        }
        $merges = $this->merges ? '<mergeCells count="' . count($this->merges) . '">'
            . implode('', array_map(fn ($m) => '<mergeCell ref="' . $m . '"/>', $this->merges)) . '</mergeCells>' : '';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . ($this->headerRow && $this->freezeHeader ? '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . $this->headerRow . '" topLeftCell="A' . ($this->headerRow + 1)
                . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>' : '')
            . '<cols>' . $cols . '</cols><sheetData>' . $rows . '</sheetData>' . $merges
            . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
            . '<pageSetup paperSize="9" orientation="' . $this->orientation . '" fitToWidth="1" fitToHeight="0"/>'
            . '<headerFooter><oddFooter>&amp;L&amp;8' . htmlspecialchars($this->sheetName, ENT_XML1) . '&amp;R&amp;8Page &amp;P / &amp;N</oddFooter></headerFooter>'
            . '</worksheet>';
    }

    private static function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }

        return $s;
    }
}
