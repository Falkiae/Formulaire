<?php

declare(strict_types=1);

namespace Keepnew\Support;

/**
 * Petit classeur Excel (.xlsx), sans bibliothèque : feuilles, styles, cellules
 * fusionnées et formules (avec leur valeur, pour les lecteurs qui ne les
 * calculent pas).
 *
 * Une cellule : ['v' => valeur, 'f' => formule sans « = », 's' => style].
 * Un style : bold, italic, size, color, fill, fmt, h (left|center|right), wrap,
 * border.
 */
final class Xlsx
{
    /** @var list<array{name:string, xml:string}> */
    private array $sheets = [];

    /** @var array<string, int> */
    private array $fonts = [];

    /** @var array<string, int> */
    private array $fills = [];

    /** @var array<string, int> */
    private array $formats = [];

    /** @var array<string, int> */
    private array $styles = [];

    /** @var list<string> */
    private array $xfs = [];

    public function __construct()
    {
        $this->fonts['<font><sz val="11"/><name val="Arial"/><family val="2"/></font>'] = 0;
        $this->fills['<fill><patternFill patternType="none"/></fill>'] = 0;
        $this->fills['<fill><patternFill patternType="gray125"/></fill>'] = 1;
        $this->style([]);
    }

    /**
     * @param array<int, float> $widths colonne (1 = A) => largeur
     * @param array<int, array{h?:float, cells:array<int, array{v?:string|int|float|null, f?:string, s?:array<string, mixed>}>}> $rows ligne (1…) => cellules
     * @param list<string> $merges « A1:H1 »
     * @param int $frozen lignes qui restent visibles en haut
     */
    public function sheet(string $name, array $widths, array $rows, array $merges = [], int $frozen = 0): void
    {
        $cols = '';
        ksort($widths);
        foreach ($widths as $i => $w) {
            $cols .= '<col min="' . $i . '" max="' . $i . '" width="' . self::number($w) . '" customWidth="1"/>';
        }
        $data = '';
        ksort($rows);
        foreach ($rows as $r => $row) {
            $data .= '<row r="' . $r . '"' . (isset($row['h']) ? ' ht="' . self::number($row['h']) . '" customHeight="1"' : '') . '>';
            ksort($row['cells']);
            foreach ($row['cells'] as $c => $cell) {
                $data .= $this->cell(self::ref($c, $r), $cell);
            }
            $data .= '</row>';
        }
        $this->sheets[] = [
            'name' => $this->uniqueName($name),
            'xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
                . '<sheetViews><sheetView showGridLines="0" workbookViewId="0"' . ($this->sheets === [] ? ' tabSelected="1"' : '') . '>'
                . ($frozen > 0 ? '<pane ySplit="' . $frozen . '" topLeftCell="A' . ($frozen + 1) . '" activePane="bottomLeft" state="frozen"/>' : '')
                . '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>'
                . ($cols !== '' ? '<cols>' . $cols . '</cols>' : '') . '<sheetData>' . $data . '</sheetData>'
                . ($merges !== [] ? '<mergeCells count="' . count($merges) . '">' . implode('', array_map(static fn (string $m): string => '<mergeCell ref="' . $m . '"/>', $merges)) . '</mergeCells>' : '')
                . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
                . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>',
        ];
    }

    /** Contenu du fichier .xlsx. */
    public function bytes(): string
    {
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $pkg = 'http://schemas.openxmlformats.org/package/2006/';
        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
        $types = $list = $links = '';
        $files = [];
        foreach ($this->sheets as $i => $s) {
            $n = $i + 1;
            $types .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="' . $type . 'worksheet+xml"/>';
            $list .= '<sheet name="' . self::xml($s['name']) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $links .= '<Relationship Id="rId' . $n . '" Type="' . $rel . '/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $files['xl/worksheets/sheet' . $n . '.xml'] = $s['xml'];
        }
        $files = [
            '[Content_Types].xml' => $head . '<Types xmlns="' . $pkg . 'content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="' . $type . 'sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="' . $type . 'styles+xml"/>' . $types . '</Types>',
            '_rels/.rels' => $head . '<Relationships xmlns="' . $pkg . 'relationships"><Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => $head . '<workbook xmlns="' . $main . '" xmlns:r="' . $rel . '"><sheets>' . $list . '</sheets><calcPr calcId="191029" fullCalcOnLoad="1"/></workbook>',
            'xl/_rels/workbook.xml.rels' => $head . '<Relationships xmlns="' . $pkg . 'relationships">' . $links
                . '<Relationship Id="rId' . (count($this->sheets) + 1) . '" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => $this->stylesXml($head, $main),
        ] + $files;

        $path = tempnam(sys_get_temp_dir(), 'kn-xlsx');
        $zip = new \ZipArchive();
        if ($path === false || $zip->open($path, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Impossible de préparer le fichier Excel.');
        }
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    /** (3, 12) → « C12 » */
    public static function ref(int $col, int $row): string
    {
        return self::col($col) . $row;
    }

    public static function col(int $n): string
    {
        $s = '';
        for (; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }

        return $s;
    }

    /** @param array{v?:string|int|float|null, f?:string, s?:array<string, mixed>} $cell */
    private function cell(string $ref, array $cell): string
    {
        $v = $cell['v'] ?? null;
        $open = '<c r="' . $ref . '" s="' . $this->style($cell['s'] ?? []) . '"';
        if (isset($cell['f'])) {
            return $open . '><f>' . self::xml($cell['f']) . '</f>' . ($v !== null ? '<v>' . self::number((float) $v) . '</v>' : '') . '</c>';
        }
        if ($v === null || $v === '') {
            return $open . '/>';
        }
        // Texte écrit comme texte : une adresse qui commence par « = » ne devient pas une formule.
        return is_string($v)
            ? $open . ' t="inlineStr"><is><t xml:space="preserve">' . self::xml($v) . '</t></is></c>'
            : $open . '><v>' . self::number((float) $v) . '</v></c>';
    }

    /** @param array<string, mixed> $s */
    private function style(array $s): int
    {
        $key = (string) json_encode($s);
        if (isset($this->styles[$key])) {
            return $this->styles[$key];
        }
        $font = '<font>' . (!empty($s['bold']) ? '<b/>' : '') . (!empty($s['italic']) ? '<i/>' : '') . '<sz val="' . self::number((float) ($s['size'] ?? 11)) . '"/>'
            . (isset($s['color']) ? '<color rgb="FF' . $s['color'] . '"/>' : '') . '<name val="Arial"/><family val="2"/></font>';
        $fill = isset($s['fill'])
            ? '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $s['fill'] . '"/><bgColor indexed="64"/></patternFill></fill>'
            : '<fill><patternFill patternType="none"/></fill>';
        $this->fonts[$font] ??= count($this->fonts);
        $this->fills[$fill] ??= count($this->fills);
        $fmt = 0;
        if (isset($s['fmt'])) {
            $this->formats[$s['fmt']] ??= 164 + count($this->formats);
            $fmt = $this->formats[$s['fmt']];
        }
        $this->xfs[] = '<xf numFmtId="' . $fmt . '" fontId="' . $this->fonts[$font] . '" fillId="' . $this->fills[$fill] . '" borderId="' . (!empty($s['border']) ? 1 : 0)
            . '" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center"'
            . (isset($s['h']) ? ' horizontal="' . $s['h'] . '"' : '') . (!empty($s['wrap']) ? ' wrapText="1"' : '') . '/></xf>';

        return $this->styles[$key] = count($this->xfs) - 1;
    }

    private function stylesXml(string $head, string $main): string
    {
        $formats = '';
        foreach ($this->formats as $code => $id) {
            $formats .= '<numFmt numFmtId="' . $id . '" formatCode="' . self::xml((string) $code) . '"/>';
        }
        $side = static fn (string $n): string => '<' . $n . ' style="thin"><color rgb="FFD9DCE3"/></' . $n . '>';

        return $head . '<styleSheet xmlns="' . $main . '">'
            . ($formats !== '' ? '<numFmts count="' . count($this->formats) . '">' . $formats . '</numFmts>' : '')
            . '<fonts count="' . count($this->fonts) . '">' . implode('', array_keys($this->fonts)) . '</fonts>'
            . '<fills count="' . count($this->fills) . '">' . implode('', array_keys($this->fills)) . '</fills>'
            . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border>' . $side('left') . $side('right') . $side('top') . $side('bottom') . '<diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($this->xfs) . '">' . implode('', $this->xfs) . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    /** Nom d'onglet accepté par Excel : 31 caractères, sans \ / ? * [ ] :, et jamais deux fois le même. */
    private function uniqueName(string $name): string
    {
        $name = trim((string) preg_replace('/[\\\\\/?*\[\]:]+/u', ' ', $name), " '");
        $base = mb_substr($name !== '' ? $name : 'Feuille', 0, 31);
        $used = array_map(static fn (array $s): string => mb_strtolower($s['name']), $this->sheets);
        for ($out = $base, $i = 2; in_array(mb_strtolower($out), $used, true); $i++) {
            $out = mb_substr($base, 0, 31 - strlen(" ($i)")) . " ($i)";
        }

        return $out;
    }

    private static function number(float $n): string
    {
        return rtrim(rtrim(number_format($n, 6, '.', ''), '0'), '.');
    }

    private static function xml(string $s): string
    {
        // Les caractères de contrôle rendraient le fichier illisible.
        return htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
