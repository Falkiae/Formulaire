<?php

declare(strict_types=1);

namespace Keepnew\Invoice;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;

/**
 * Les PDF de toutes les factures émises d'un mois (heure belge), dans un ZIP :
 * un dossier par série (« Factures », « Tickets », « Notes de crédit »),
 * chaque PDF tel que le client l'a reçu. Pour le comptable, ou pour ajouter
 * les tickets à la main dans Accountable.
 *
 * Les brouillons et les factures supprimées n'y sont pas ; une facture
 * annulée par une note de crédit y reste (elle a été émise), avec sa note.
 */
final class MonthlyPdfArchive
{
    /** Série → [type en base, dossier dans le ZIP]. */
    public const SERIES = [
        'F' => ['full', 'Factures'],
        'T' => ['simplified', 'Tickets'],
        'NC' => ['credit_note', 'Notes de crédit'],
    ];

    public function __construct(private readonly Database $db, private readonly InvoicePdf $pdf)
    {
    }

    public static function available(): bool
    {
        return class_exists(\ZipArchive::class);
    }

    /**
     * Factures du mois, dans l'ordre des numéros.
     *
     * @return list<array{id:int, invoice_type:string}>
     */
    public function invoices(string $month, string $series = ''): array
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            throw new \InvalidArgumentException('Mois invalide.');
        }
        $from = Clock::fromDisplay($month . '-01 00:00:00');
        $to = Clock::fromDisplay((new \DateTimeImmutable($month . '-01'))->modify('first day of next month')->format('Y-m-d') . ' 00:00:00');
        $params = ['from' => Clock::toUtc($from)->format('Y-m-d H:i:s'), 'to' => Clock::toUtc($to)->format('Y-m-d H:i:s')];
        $where = '';
        if (isset(self::SERIES[$series])) {
            $where = ' AND invoice_type = :t';
            $params['t'] = self::SERIES[$series][0];
        }

        return array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'invoice_type' => (string) $r['invoice_type']],
            $this->db->select(
                "SELECT id, invoice_type FROM invoices
                  WHERE status NOT IN ('draft', 'cancelled') AND number IS NOT NULL
                    AND issued_at >= :from AND issued_at < :to{$where}
                  ORDER BY invoice_type, issued_at, id",
                $params,
            ),
        );
    }

    /**
     * Construit le ZIP dans un fichier temporaire. Null s'il n'y a aucune
     * facture ce mois-là.
     *
     * @return array{path:string, name:string, count:int}|null
     */
    public function build(string $month, string $series = ''): ?array
    {
        if (!self::available()) {
            throw new \RuntimeException('L\'extension PHP « zip » n\'est pas active sur le serveur.');
        }
        $list = $this->invoices($month, $series);
        if ($list === []) {
            return null;
        }
        // Un PDF prend quelques dizaines de millisecondes : un mois chargé
        // dépasse vite les 30 secondes par défaut.
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $path = tempnam(sys_get_temp_dir(), 'kn-pdf-');
        if ($path === false) {
            throw new \RuntimeException('Impossible de créer le fichier temporaire.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Impossible de créer l\'archive.');
        }
        $folders = [];
        foreach (self::SERIES as [$type, $folder]) {
            $folders[$type] = $folder;
        }
        $count = 0;
        foreach ($list as $row) {
            $pdf = $this->pdf->render($row['id']);
            if ($pdf === null) {
                continue;
            }
            // Une seule série demandée : pas de sous-dossier.
            $inner = ($series === '' ? ($folders[$row['invoice_type']] ?? 'Autres') . '/' : '') . $pdf['name'];
            $zip->addFromString($inner, $pdf['content']);
            $count++;
        }
        $zip->close();

        $label = $series !== '' ? '-' . self::slug(self::SERIES[$series][1]) : '';

        return ['path' => $path, 'name' => 'factures' . $label . '-' . $month . '.zip', 'count' => $count];
    }

    private static function slug(string $s): string
    {
        $s = strtr(mb_strtolower($s), ['é' => 'e', 'è' => 'e', 'ê' => 'e', ' ' => '-']);

        return trim((string) preg_replace('/[^a-z0-9-]+/', '', $s), '-');
    }
}
