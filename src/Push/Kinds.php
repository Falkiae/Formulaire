<?php

declare(strict_types=1);

namespace Keepnew\Push;

/** Ce qu'on peut recevoir, et ce que chacun peut couper dans « Mes notifications ». */
final class Kinds
{
    /** Pour qui => rôles de compte. Les techniciens (« tech ») : leur fiche, pas leur rôle. */
    public const ROLES = ['office' => ['admin', 'dispatcher'], 'finance' => ['admin', 'accountant']];

    /** Famille => [pour qui, intitulé, précision]. */
    public const ALL = [
        'booking' => ['office', 'Réservation en ligne', 'Avec le jour et le montant'],
        'request' => ['office', 'Demande de devis ou message', 'Dès qu\'ils arrivent du site'],
        'quote' => ['office', 'Devis accepté', 'En ligne, avec le montant'],
        'callback' => ['office', 'Client à rappeler', '« Un souci » noté par un technicien'],
        'customer' => ['office', 'Changement par le client', 'Rendez-vous déplacé ou annulé en ligne'],
        'receipts' => ['finance', 'Recettes du jour', 'Le soir, à recopier dans Accountable'],
        'planning' => ['tech', 'Rendez-vous qui change', 'Confié, déplacé ou annulé'],
        'tomorrow' => ['tech', 'Programme du lendemain', 'La veille à 18 h'],
        'day_end' => ['tech', 'Journée à terminer', 'Encore pointé, ou clients à noter'],
    ];

    /**
     * Message => [famille, durée de vie en secondes, titre quand il y en a au
     * moins trois d'un coup, page ouverte dans ce cas].
     */
    public const TYPES = [
        'booking' => ['booking', 86400, '%d nouvelles réservations', '/admin/prestations'],
        'request' => ['request', 86400, '%d nouvelles demandes', '/admin/demandes'],
        'quote_ok' => ['quote', 86400, '%d devis acceptés', '/admin/demandes'],
        'callback' => ['callback', 86400, '%d clients à rappeler', '/admin/accueil'],
        'cust_cancel' => ['customer', 86400, '%d rendez-vous annulés par des clients', '/admin/calendrier'],
        'cust_move' => ['customer', 86400, '%d rendez-vous déplacés par des clients', '/admin/calendrier'],
        'cust_pick' => ['customer', 86400, '%d dates choisies par des clients', '/admin/calendrier'],
        'job_new' => ['planning', 86400, '%d nouveaux rendez-vous pour vous', '/tech/agenda'],
        'job_moved' => ['planning', 86400, '%d rendez-vous déplacés', '/tech/agenda'],
        'job_gone' => ['planning', 86400, '%d rendez-vous retirés de votre agenda', '/tech/agenda'],
        // Passé minuit, « demain » ne voudrait plus dire la même chose.
        'tomorrow' => ['tomorrow', 18000, '', ''],
        'day_end' => ['day_end', 7200, '', ''],
        'receipts' => ['receipts', 10800, '', ''],
    ];

    /** Icône de chaque message dans la cloche (Tech\Ui::icon). */
    public const ICONS = [
        'booking' => 'calendar', 'request' => 'mail', 'quote_ok' => 'check-circle', 'callback' => 'phone',
        'cust_cancel' => 'calendar-x', 'cust_move' => 'swap', 'cust_pick' => 'calendar',
        'job_new' => 'calendar', 'job_moved' => 'swap', 'job_gone' => 'calendar-x',
        'tomorrow' => 'list', 'day_end' => 'timer', 'receipts' => 'receipt',
    ];

    /**
     * Les familles proposées à quelqu'un, dans l'ordre d'affichage.
     *
     * @return array{office?:list<string>, tech?:list<string>}
     */
    public static function forUser(string $role, bool $hasTechSheet): array
    {
        $out = [];
        foreach (self::ALL as $kind => [$who]) {
            // À l'écran, le bureau et la comptabilité ne font qu'une liste.
            if ($who === 'tech' ? $hasTechSheet : in_array($role, self::ROLES[$who], true)) {
                $out[$who === 'tech' ? 'tech' : 'office'][] = $kind;
            }
        }

        return $out;
    }
}
