<?php

declare(strict_types=1);

namespace Keepnew\Support;

/**
 * Petit générateur PDF autonome (sans Composer) : texte dans les polices
 * standard du PDF (Helvetica, Courier — rien à embarquer), traits et
 * rectangles. Assez pour une facture ou un ticket, rien de plus.
 *
 * Les coordonnées sont en points (1 mm = 2,8346 pt), comptées depuis le HAUT
 * de la page ; `y` d'un texte est sa ligne de base. Le texte est en UTF-8 et
 * converti en WinAnsi (accents français et « € » compris).
 */
final class Pdf
{
    public const MM = 2.834645669;

    /** Nom PDF de chaque police utilisée. */
    private const FONTS = [
        'helv' => 'Helvetica',
        'helv-b' => 'Helvetica-Bold',
        'mono' => 'Courier',
        'mono-b' => 'Courier-Bold',
    ];

    /** Largeurs (millièmes de cadratin) des 256 codes WinAnsi. */
    private const HELVETICA = [
        0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
        0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 761,
        556, 0, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 0, 611, 0,
        0, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 0, 500, 667,
        278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333,
        400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611,
        667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
        722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
        556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500,
    ];
    private const HELVETICA_BOLD = [
        0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
        0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0,
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 761,
        556, 0, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 0, 611, 0,
        0, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 0, 500, 667,
        278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333,
        400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611,
        722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
        722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
        556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278,
        611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556,
    ];

    /** @var list<array{w: float, h: float, ops: list<string>}> */
    private array $pages = [];

    public function addPage(float $width = 595.28, float $height = 841.89): void
    {
        $this->pages[] = ['w' => $width, 'h' => $height, 'ops' => []];
    }

    /** Ajuste la hauteur de la page en cours (ticket : hauteur connue à la fin). */
    public function setPageHeight(float $height): void
    {
        $this->pages[array_key_last($this->pages)]['h'] = $height;
    }

    public function pageWidth(): float
    {
        return $this->pages[array_key_last($this->pages)]['w'];
    }

    public function pageHeight(): float
    {
        return $this->pages[array_key_last($this->pages)]['h'];
    }

    /**
     * @param array{0: float, 1: float, 2: float} $rgb composantes 0–255
     */
    public function text(float $x, float $y, string $text, string $font = 'helv', float $size = 10, array $rgb = [27, 42, 74], string $align = 'L'): void
    {
        $bytes = self::winAnsi($text);
        if ($align !== 'L') {
            $w = $this->widthOfBytes($bytes, $font, $size);
            $x -= $align === 'R' ? $w : $w / 2;
        }
        $this->op(sprintf(
            "BT %s rg /%s %s Tf 1 0 0 1 %s %s Tm (%s) Tj ET",
            self::color($rgb),
            self::fontRef($font),
            self::n($size),
            self::n($x),
            '{Y:' . self::n($y) . '}',
            self::escape($bytes),
        ));
    }

    public function width(string $text, string $font = 'helv', float $size = 10): float
    {
        return $this->widthOfBytes(self::winAnsi($text), $font, $size);
    }

    /**
     * Coupe un texte en lignes qui tiennent dans `$maxWidth`.
     *
     * @return list<string>
     */
    public function wrap(string $text, float $maxWidth, string $font = 'helv', float $size = 10): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $paragraph) {
            $line = '';
            foreach (preg_split('/\s+/u', trim($paragraph)) ?: [] as $word) {
                if ($word === '') {
                    continue;
                }
                $try = $line === '' ? $word : $line . ' ' . $word;
                if ($line !== '' && $this->width($try, $font, $size) > $maxWidth) {
                    $lines[] = $line;
                    $line = $word;
                } else {
                    $line = $try;
                }
                // Mot plus long que la ligne : coupé net.
                while ($this->width($line, $font, $size) > $maxWidth && mb_strlen($line) > 1) {
                    $cut = mb_strlen($line) - 1;
                    while ($cut > 1 && $this->width(mb_substr($line, 0, $cut), $font, $size) > $maxWidth) {
                        $cut--;
                    }
                    $lines[] = mb_substr($line, 0, $cut);
                    $line = mb_substr($line, $cut);
                }
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * @param array{0: float, 1: float, 2: float} $rgb
     */
    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.5, array $rgb = [228, 222, 207], bool $dashed = false): void
    {
        $this->op(sprintf(
            "q %s RG %s w %s%s {Y:%s} m %s {Y:%s} l S Q",
            self::color($rgb),
            self::n($width),
            $dashed ? '[2 2] 0 d ' : '',
            self::n($x1),
            self::n($y1),
            self::n($x2),
            self::n($y2),
        ));
    }

    /**
     * Rectangle (x, y = coin haut gauche), plein et/ou bordé, coins arrondis.
     *
     * @param array{0: float, 1: float, 2: float}|null $fill
     * @param array{0: float, 1: float, 2: float}|null $stroke
     */
    public function rect(float $x, float $y, float $w, float $h, ?array $fill = null, ?array $stroke = null, float $radius = 0, float $lineWidth = 0.75): void
    {
        $r = min($radius, $w / 2, $h / 2);
        $k = 0.5523 * $r;
        // Chemin en coordonnées « depuis le haut » ; Y converti à la sortie.
        $p = [];
        $p[] = sprintf('%s {Y:%s} m', self::n($x + $r), self::n($y));
        $p[] = sprintf('%s {Y:%s} l', self::n($x + $w - $r), self::n($y));
        if ($r > 0) {
            $p[] = sprintf('%s {Y:%s} %s {Y:%s} %s {Y:%s} c', self::n($x + $w - $r + $k), self::n($y), self::n($x + $w), self::n($y + $r - $k), self::n($x + $w), self::n($y + $r));
        }
        $p[] = sprintf('%s {Y:%s} l', self::n($x + $w), self::n($y + $h - $r));
        if ($r > 0) {
            $p[] = sprintf('%s {Y:%s} %s {Y:%s} %s {Y:%s} c', self::n($x + $w), self::n($y + $h - $r + $k), self::n($x + $w - $r + $k), self::n($y + $h), self::n($x + $w - $r), self::n($y + $h));
        }
        $p[] = sprintf('%s {Y:%s} l', self::n($x + $r), self::n($y + $h));
        if ($r > 0) {
            $p[] = sprintf('%s {Y:%s} %s {Y:%s} %s {Y:%s} c', self::n($x + $r - $k), self::n($y + $h), self::n($x), self::n($y + $h - $r + $k), self::n($x), self::n($y + $h - $r));
        }
        $p[] = sprintf('%s {Y:%s} l', self::n($x), self::n($y + $r));
        if ($r > 0) {
            $p[] = sprintf('%s {Y:%s} %s {Y:%s} %s {Y:%s} c', self::n($x), self::n($y + $r - $k), self::n($x + $r - $k), self::n($y), self::n($x + $r), self::n($y));
        }
        $p[] = 'h';
        $paint = $fill !== null && $stroke !== null ? 'B' : ($fill !== null ? 'f' : 'S');
        $this->op(sprintf(
            'q %s%s%s w %s %s Q',
            $fill !== null ? self::color($fill) . ' rg ' : '',
            $stroke !== null ? self::color($stroke) . ' RG ' : '',
            self::n($lineWidth),
            implode(' ', $p),
            $paint,
        ));
    }

    /** Le document PDF, prêt à servir ou à joindre. */
    public function output(string $title = ''): string
    {
        if ($this->pages === []) {
            $this->addPage();
        }
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $fontIds = [];
        $next = 3;
        foreach (self::FONTS as $key => $base) {
            $fontIds[$key] = $next;
            $objects[$next++] = sprintf('<< /Type /Font /Subtype /Type1 /BaseFont /%s /Encoding /WinAnsiEncoding >>', $base);
        }
        $fontDict = implode(' ', array_map(static fn (string $k, int $id): string => '/' . self::fontRef($k) . ' ' . $id . ' 0 R', array_keys($fontIds), $fontIds));

        $kids = [];
        foreach ($this->pages as $page) {
            $h = $page['h'];
            $content = preg_replace_callback('/\{Y:(-?[0-9.]+)\}/', static fn (array $m): string => self::n($h - (float) $m[1]), implode("\n", $page['ops'])) ?? '';
            $stream = function_exists('gzcompress') ? gzcompress($content, 6) : $content;
            $filter = function_exists('gzcompress') ? ' /Filter /FlateDecode' : '';
            $contentId = $next++;
            $objects[$contentId] = sprintf("<< /Length %d%s >>\nstream\n%s\nendstream", strlen($stream), $filter, $stream);
            $pageId = $next++;
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %s %s] /Resources << /Font << %s >> >> /Contents %d 0 R >>',
                self::n($page['w']),
                self::n($h),
                $fontDict,
                $contentId,
            );
            $kids[] = $pageId . ' 0 R';
        }
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', $kids), count($kids));
        $infoId = $next++;
        $objects[$infoId] = sprintf('<< /Title (%s) /Producer (Keepnew) /CreationDate (D:%s) >>', self::escape(self::winAnsi($title)), gmdate('YmdHis') . 'Z');

        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . ($next) . "\n0000000000 65535 f \n";
        for ($i = 1; $i < $next; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= sprintf("trailer\n<< /Size %d /Root 1 0 R /Info %d 0 R >>\nstartxref\n%d\n%%%%EOF\n", $next, $infoId, $xref);

        return $pdf;
    }

    private function op(string $op): void
    {
        if ($this->pages === []) {
            $this->addPage();
        }
        $this->pages[array_key_last($this->pages)]['ops'][] = $op;
    }

    private function widthOfBytes(string $bytes, string $font, float $size): float
    {
        if (str_starts_with($font, 'mono')) {
            return strlen($bytes) * 600 * $size / 1000;
        }
        $table = $font === 'helv-b' ? self::HELVETICA_BOLD : self::HELVETICA;
        $sum = 0;
        for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
            $sum += $table[ord($bytes[$i])];
        }

        return $sum * $size / 1000;
    }

    public static function winAnsi(string $utf8): string
    {
        $utf8 = strtr($utf8, ['−' => '-', '→' => '->', "\u{00A0}" => ' ', "\u{202F}" => ' ', '’' => "'", '✓' => 'v']);
        $out = @iconv('UTF-8', 'CP1252//TRANSLIT', $utf8);
        if ($out === false) {
            $out = (string) mb_convert_encoding($utf8, 'Windows-1252', 'UTF-8');
        }

        return $out;
    }

    private static function escape(string $bytes): string
    {
        return strtr($bytes, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
    }

    private static function fontRef(string $font): string
    {
        return match ($font) {
            'helv-b' => 'F2',
            'mono' => 'F3',
            'mono-b' => 'F4',
            default => 'F1',
        };
    }

    /**
     * @param array{0: float, 1: float, 2: float} $rgb
     */
    private static function color(array $rgb): string
    {
        return sprintf('%s %s %s', self::n($rgb[0] / 255), self::n($rgb[1] / 255), self::n($rgb[2] / 255));
    }

    private static function n(float $v): string
    {
        $s = rtrim(rtrim(sprintf('%.3F', $v), '0'), '.');

        return $s === '-0' || $s === '' ? '0' : $s;
    }
}
