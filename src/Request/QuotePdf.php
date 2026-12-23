<?php

declare(strict_types=1);

namespace Keepnew\Request;

use Keepnew\Core\Database;
use Keepnew\Customer\BillingProfile;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\Pdf;

/**
 * Le PDF d'un devis (A4), sur la mise en page de la facture complète :
 * prestataire, « Devis DEV / … », client, objet, lignes TVAC, totaux, mot
 * pour le client, lien d'acceptation en ligne.
 */
final class QuotePdf
{
    private const INK = [27, 42, 74];
    private const MUTED = [92, 100, 121];
    private const LINE = [228, 222, 207];
    private const PAPER = [247, 244, 236];
    private const GREEN = [30, 107, 60];
    private const GREEN_BG = [234, 245, 238];
    private const RED = [176, 40, 40];

    public function __construct(
        private readonly Database $db,
        private readonly QuoteService $quotes,
        private readonly RequestService $requests,
        private readonly string $publicUrl,
    ) {
    }

    /** Adresse de la page du devis : https://reservation…/d/{token}. */
    public function acceptUrl(array $quote): string
    {
        return rtrim($this->publicUrl, '/') . '/d/' . $quote['token'];
    }

    public static function fileName(array $quote): string
    {
        $n = (string) ($quote['number'] ?? '');

        return ($n !== '' ? 'Devis-' . preg_replace('/[^A-Za-z0-9]+/', '-', str_replace(' / ', '-', $n)) : 'Devis-brouillon') . '.pdf';
    }

    /** @return array{name: string, content: string}|null */
    public function render(int $quoteId): ?array
    {
        $q = $this->quotes->find($quoteId);
        if ($q === null) {
            return null;
        }
        $r = $this->requests->find((int) $q['request_id']);
        if ($r === null) {
            return null;
        }

        return ['name' => self::fileName($q), 'content' => $this->compose($q, $r)];
    }

    /**
     * @param array<string, mixed> $q
     * @param array<string, mixed> $r
     */
    private function compose(array $q, array $r): string
    {
        $co = [];
        foreach ($this->db->select("SELECT `key`, `value` FROM settings WHERE `key` LIKE 'company.%'") as $s) {
            $co[substr((string) $s['key'], 8)] = trim((string) $s['value']);
        }
        $draft = $q['status'] === 'draft';
        $number = $draft ? 'BROUILLON' : (string) $q['number'];
        $date = $q['sent_at'] !== null ? DateFmt::eu($q['sent_at']) : DateFmt::eu(Clock::nowUtc()->format('Y-m-d'));
        $valid = $q['valid_until'] !== null
            ? DateFmt::eu($q['valid_until'])
            : DateFmt::eu(Clock::toDisplay(Clock::nowUtc())->modify('+' . $this->quotes->validDays() . ' days')->format('Y-m-d'));

        $pdf = new Pdf();
        $pdf->addPage();
        $L = 50.0;
        $R = 545.0;

        $pdf->text($L, 70, $co['name'] ?? 'Keepnew SRL', 'helv-b', 18, self::INK);
        $y = 88.0;
        foreach ($this->companyLines($co) as $line) {
            $pdf->text($L, $y, $line, 'helv', 9.5, self::MUTED);
            $y += 13;
        }
        if ($draft) {
            $pdf->text($L, 40, 'BROUILLON — PAS ENCORE ENVOYÉ', 'helv-b', 9, self::RED);
        }

        $pdf->text($R, 72, 'DEVIS', 'helv-b', 20, self::INK, 'R');
        $my = 94.0;
        foreach ([['Numéro', $number], ['Date', $date], ['Valable jusqu\'au', $valid]] as [$k, $v]) {
            $pdf->text($R - 100, $my, $k, 'helv', 9.5, self::MUTED, 'R');
            $pdf->text($R, $my, $v, 'helv-b', 9.5, self::INK, 'R');
            $my += 14;
        }

        // Pour
        $name = RequestService::customerName($r);
        $to = [];
        if (!empty($r['street'])) {
            $to[] = trim($r['street'] . ' ' . ($r['number'] ?? ''));
            $to[] = trim(($r['postal_code'] ?? '') . ' ' . ($r['address_city'] ?? ''));
        } elseif (!empty($r['city'])) {
            $to[] = (string) $r['city'];
        }
        if (!empty($r['vat_number'])) {
            $to[] = 'TVA ' . BillingProfile::formatVat((string) $r['vat_number']);
        }
        $boxY = max($y, $my) + 22;
        $boxH = 40 + 13 * count($to);
        $pdf->rect($L, $boxY, 250, $boxH, null, self::LINE, 8);
        $pdf->text($L + 14, $boxY + 18, 'POUR', 'helv', 8, self::MUTED);
        $pdf->text($L + 14, $boxY + 33, $name, 'helv-b', 10.5, self::INK);
        $ty = $boxY + 47;
        foreach ($to as $line) {
            $pdf->text($L + 14, $ty, $line, 'helv', 9.5, self::INK);
            $ty += 13;
        }

        // Objet
        $obj = [(string) $r['title']];
        $place = RequestService::place($r);
        if ($place !== '') {
            $obj[] = 'Lieu : ' . $place;
        }
        if ((int) $q['duration_min'] > 0) {
            $obj[] = 'Durée prévue : ' . self::duration((int) $q['duration_min']);
        }
        $ox = 320.0;
        $pdf->text($ox, $boxY + 18, 'OBJET', 'helv', 8, self::MUTED);
        $oy = $boxY + 33;
        foreach ($obj as $i => $line) {
            foreach ($pdf->wrap($line, $R - $ox, $i === 0 ? 'helv-b' : 'helv', $i === 0 ? 10.5 : 9.5) as $w) {
                $pdf->text($ox, $oy, $w, $i === 0 ? 'helv-b' : 'helv', $i === 0 ? 10.5 : 9.5, self::INK);
                $oy += 13;
            }
        }

        // Lignes : une liste, ou une par formule quand le client a le choix.
        $sum = QuoteService::summary($q, $this->quotes->vatBp());
        $tax = $sum['ht'] ? 'HTVA' : 'TVAC';
        $y = max($boxY + $boxH, $oy) + 34;
        $header = function (float $y) use ($pdf, $L, $R, $tax): float {
            $pdf->text($L, $y, 'DESCRIPTION', 'helv-b', 8, self::MUTED);
            $pdf->text(350, $y, 'QTÉ', 'helv-b', 8, self::MUTED, 'R');
            $pdf->text(450, $y, 'PRIX ' . $tax, 'helv-b', 8, self::MUTED, 'R');
            $pdf->text($R, $y, 'TOTAL ' . $tax, 'helv-b', 8, self::MUTED, 'R');
            $pdf->line($L, $y + 7, $R, $y + 7, 1.5, self::INK);

            return $y + 24;
        };
        $sets = array_values(array_filter($sum['options'], static fn (array $o): bool => $sum['chosen'] === null || $o['no'] === $sum['chosen']));
        if (count($sets) > 1) {
            $pdf->text($L, $y, 'Deux formules au choix : vous choisissez la vôtre en acceptant le devis.', 'helv-b', 10, self::GREEN);
            $y += 22;
        }
        foreach ($sets as $n => $o) {
            if ($n > 0) {
                $y += 26;
            }
            if ($y > 620) {
                $pdf->addPage();
                $y = 70;
            }
            if ($o['no'] !== null) {
                $title = ($sum['chosen'] !== null ? 'Formule choisie : ' : 'Formule ' . $o['no'] . ' : ') . $o['label'] . ($o['recommended'] && $sum['chosen'] === null ? ' (conseillée)' : '');
                $pdf->text($L, $y, $title, 'helv-b', 11.5, self::INK);
                $y += 20;
            }
            $y = $header($y);
            foreach ($o['lines'] as $l) {
                $wrapped = $pdf->wrap((string) $l['label'], 260, 'helv', 10);
                if ($y + 14 * count($wrapped) > 700) {
                    $pdf->addPage();
                    $y = $header(70);
                }
                $free = (int) $l['total_cents'] === 0;
                $pdf->text(350, $y, QuoteService::qty($l['quantity']), 'helv', 10, self::INK, 'R');
                $pdf->text(450, $y, $free ? 'Offert' : self::eur((int) $l['unit_price_cents']), 'helv', 10, self::INK, 'R');
                $pdf->text($R, $y, $free ? 'Offert' : self::eur((int) $l['total_cents']), 'helv', 10, self::INK, 'R');
                foreach ($wrapped as $i => $w) {
                    $pdf->text($L, $y + 14 * $i, $w, 'helv', 10, self::INK);
                }
                $y += 14 * count($wrapped) - 14 + 10;
                $pdf->line($L, $y, $R, $y, 0.5, self::LINE);
                $y += 18;
            }

            if ($y > 640) {
                $pdf->addPage();
                $y = 70;
            }
            $tx = 345.0;
            $y += 4;
            $pdf->text($tx, $y, 'Total HTVA', $sum['ht'] ? 'helv-b' : 'helv', $sum['ht'] ? 12 : 10, self::INK);
            $pdf->text($R, $y, self::eur($o['subtotal']), $sum['ht'] ? 'helv-b' : 'helv', $sum['ht'] ? 12 : 10, self::INK, 'R');
            $y += 17;
            $pdf->text($tx, $y, 'TVA 21 %', 'helv', 10, self::INK);
            $pdf->text($R, $y, self::eur($o['vat']), 'helv', 10, self::INK, 'R');
            $y += 10;
            $pdf->line($tx, $y, $R, $y, 1.5, self::INK);
            $y += 20;
            $pdf->text($tx, $y, 'Total TVAC', $sum['ht'] ? 'helv' : 'helv-b', $sum['ht'] ? 10.5 : 13, self::INK);
            $pdf->text($R, $y, self::eur($o['total']), $sum['ht'] ? 'helv' : 'helv-b', $sum['ht'] ? 10.5 : 13, self::INK, 'R');
        }

        $note = trim((string) ($q['note'] ?? ''));
        if ($note !== '') {
            $y += 30;
            foreach ($pdf->wrap($note, $R - $L, 'helv', 10) as $w) {
                $pdf->text($L, $y, $w, 'helv', 10, self::INK);
                $y += 14;
            }
        }

        // Acceptation en ligne
        $y += 24;
        if ($y > 720) {
            $pdf->addPage();
            $y = 70;
        }
        $url = $draft ? '' : $this->acceptUrl($q);
        $lines = [count($sets) > 1 ? 'Choisir sa formule et accepter ce devis en ligne' : 'Accepter ce devis en ligne', $url !== '' ? $url : 'Le lien d\'acceptation figure dans l\'e-mail d\'envoi.',
            'Paiement après la prestation : cash, QR code ou virement. Date à convenir ensemble par téléphone.'];
        $h = 22 + 14 * 3;
        $pdf->rect($L, $y, $R - $L, $h, self::GREEN_BG, null, 8);
        $pdf->text($L + 14, $y + 18, $lines[0], 'helv-b', 10, self::GREEN);
        $pdf->text($L + 14, $y + 32, $lines[1], 'helv', 9.5, self::INK);
        $pdf->text($L + 14, $y + 46, $lines[2], 'helv', 9, self::MUTED);

        $foot = implode(' · ', array_filter([$co['name'] ?? '', !empty($co['vat']) ? 'TVA ' . $co['vat'] : '', 'Devis soumis à nos conditions générales']));
        $pdf->line($L, 790, $R, 790, 0.5, self::LINE);
        $pdf->text(($L + $R) / 2, 805, $foot, 'helv', 8, self::MUTED, 'C');

        return $pdf->output('Devis ' . $number);
    }

    /** @param array<string, string> $co @return list<string> */
    private function companyLines(array $co): array
    {
        $lines = [];
        foreach (preg_split('/\R|\\\\n/u', $co['address'] ?? '') ?: [] as $l) {
            if (trim($l) !== '') {
                $lines[] = trim($l);
            }
        }
        if (!empty($co['vat'])) {
            $lines[] = 'TVA ' . $co['vat'];
        }
        $contact = implode(' · ', array_filter([$co['phone'] ?? '', $co['email'] ?? '']));
        if ($contact !== '') {
            $lines[] = $contact;
        }

        return $lines;
    }

    public static function duration(int $min): string
    {
        if ($min < 60) {
            return $min . ' min';
        }
        $h = intdiv($min, 60);
        $m = $min % 60;

        return $h . ' h' . ($m > 0 ? ' ' . sprintf('%02d', $m) : '');
    }

    private static function eur(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ') . ' €';
    }
}
