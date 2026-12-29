<?php

declare(strict_types=1);

namespace Keepnew\Rug;

use Keepnew\Support\Clock;
use Keepnew\Support\Money;
use Keepnew\Tech\Ui;

/**
 * La fiche d'un client du suivi des tapis : où il en est (4 étapes), la seule
 * chose à faire maintenant, et l'historique (événements et messages mêlés).
 */
final class RugSheet
{
    private const MESSAGES = [
        'rug_received' => 'demande reçue', 'rug_pickup_time' => 'heure de passage', 'rug_collected' => 'tapis reçus',
        'rug_ready' => 'tapis prêts', 'rug_return_reminder' => 'choisir la date (rappel)', 'rug_return_time' => 'heure de passage',
    ];

    public function __construct(
        private readonly RugFollowUp $follow,
        private readonly RugSettings $settings,
    ) {
    }

    /** « 2 tapis · on va chez le client » @param array<string, mixed> $o */
    public static function summary(array $o): string
    {
        return count($o['rugs']) . ' tapis · ' . (!empty($o['visit_booking_id']) && $o['home'] && $o['pickup'] === null && RugFollowUp::in($o, ['to_collect']) !== []
            ? 'pris pendant le rendez-vous'
            : ($o['home'] ? 'on va chez le client' : 'le client vient à l\'atelier'));
    }

    /**
     * Les 4 étapes, avec leur date.
     *
     * @param array<string, mixed> $o
     * @param list<array<string, mixed>> $events
     * @return list<array{label:string, sub:string, state:string}>
     */
    public function steps(array $o, array $events): array
    {
        $keys = array_keys(RugFollowUp::STEPS);
        $step = RugFollowUp::stepOf($o);
        $now = $step === null ? 4 : (int) array_search($step, $keys, true);
        $when = static function (string ...$kinds) use ($events): string {
            foreach ($events as $e) { // du plus récent au plus ancien
                if (in_array($e['kind'], $kinds, true)) {
                    return RugWords::short(RugWords::dayOf((string) $e['created_at']));
                }
            }

            return '';
        };
        $collected = array_filter(array_column($o['rugs'], 'collected_at'));
        $received = $collected !== [] ? RugWords::short(RugWords::dayOf((string) min($collected))) : '';
        $labels = [
            [$now > 0 ? 'Reçus' : 'À recevoir', $received],
            ['Atelier', $when('deposited') ?: $received],
            ['Partenaire', $when('back') !== '' ? 'revenus ' . $when('back') : ($when('partner') === '' && RugFollowUp::in($o, ['control']) === [] ? 'pas nécessaire' : '')],
            [$o['status'] === 'returned' ? 'Rendus' : 'À rendre', $o['returned_at'] !== null ? RugWords::short(RugWords::dayOf((string) $o['returned_at'])) : ''],
        ];
        $out = [];
        foreach ($labels as $i => [$label, $sub]) {
            $state = $i < $now ? 'done' : ($i === $now ? 'now' : 'next');
            if ($state === 'now') {
                $sub = $this->nowSub($o, $i);
            } elseif ($state === 'next') {
                $sub = '';
            }
            $out[] = ['label' => $label, 'sub' => $sub, 'state' => $o['status'] === 'cancelled' ? 'next' : $state];
        }

        return $out;
    }

    /** @param array<string, mixed> $o */
    private function nowSub(array $o, int $i): string
    {
        $today = $this->follow->today();
        if ($i === 0 || $i === 3) {
            $stop = $o[$i === 0 ? 'pickup' : 'return'];
            $on = $stop['tour_date'] ?? $o[($i === 0 ? 'dropoff' : 'return') . '_on'];
            if ($on !== null) {
                return $on < $today ? 'prévu ' . RugWords::short((string) $on) : RugWords::soon((string) $on, $today);
            }

            return $i === 3 && RugFollowUp::in($o, ['control']) !== [] ? 'à contrôler'
                : ($i === 0 && !empty($o['visit_booking_id']) && $o['visit_start'] !== null && $o['not_taken_at'] === null
                    ? RugWords::soon(RugWords::dayOf((string) $o['visit_start']), $today) : 'sans date');
        }
        if ($i === 1) {
            return RugFollowUp::in($o, ['taken']) !== [] ? 'en camionnette' : 'en attente';
        }
        $back = array_filter(array_map(fn (array $r): ?string => $this->follow->backOn($r['expected_return'] !== null ? (string) $r['expected_return'] : null), RugFollowUp::in($o, ['partner'])));

        return $back !== [] ? 'retour ' . (RugWords::near(max($back), $today) ?? RugWords::short(max($back))) : 'parti';
    }

    /**
     * Le prochain pas : une phrase, un détail, un ou deux boutons.
     * `go` : ask (fenêtre), link (page), post (enregistré tout de suite).
     *
     * @param array<string, mixed> $o
     * @return array{title:string, sub:string, amount:?int, tone:string, actions:list<array<string, mixed>>}
     */
    public function next(array $o): array
    {
        $today = $this->follow->today();
        $base = '/admin/tapis/commande/' . $o['id'];
        $box = static fn (string $title, string $sub, array $actions = [], ?int $amount = null, string $tone = ''): array => compact('title', 'sub', 'actions', 'amount', 'tone');
        $ask = static fn (string $label, string $what, bool $primary = false): array => ['label' => $label, 'go' => 'ask', 'href' => $base . '/' . $what, 'primary' => $primary];
        $link = static fn (string $label, string $href, bool $primary = false): array => ['label' => $label, 'go' => 'link', 'href' => $href, 'primary' => $primary];
        $post = static fn (string $label, string $href, array $fields = [], bool $primary = false): array => ['label' => $label, 'go' => 'post', 'href' => $href, 'fields' => $fields, 'primary' => $primary];

        if ($o['status'] === 'cancelled') {
            return $box('Demande annulée', 'Rien à faire.', [], null, 'off');
        }
        if ($o['status'] === 'returned') {
            return $box('Tapis rendus' . ($o['returned_at'] !== null ? ' ' . RugWords::date(RugWords::dayOf((string) $o['returned_at']), $today, true) : ''), '', [], null, 'done');
        }

        $bad = RugFollowUp::problems($o);
        if ($bad !== []) {
            $r = $bad[0];
            $rug = '/admin/tapis/tapis/' . (int) $r['id'] . '/';
            $sub = trim((string) $r['number']) . (count($bad) > 1 ? ' · et ' . (count($bad) - 1) . ' autre' . (count($bad) > 2 ? 's' : '') . ' tapis avec un problème' : '');

            return $box('Problème : ' . trim((string) $r['anomaly']), $sub, in_array($r['status'], ['control', 'ready'], true) ? [
                $post('Réglé, prêt à rendre', $rug . 'regler', [], true),
                $post('Le renvoyer au partenaire', $rug . 'renvoyer'),
            ] : [$post('Problème réglé', $rug . 'anomalie', ['anomaly' => ''], true)], null, 'alert');
        }

        $in = RugFollowUp::in($o, ['to_collect']);
        if ($o['absent_status'] === 'pending') {
            $fee = Ui::eur($this->settings->int('rug.absent_fee_cents', 2500));

            return $box('Client absent' . ($o['absent_at'] !== null ? ' ' . RugWords::date(RugWords::dayOf((string) $o['absent_at']), $today) : ''),
                'Facturer ' . $fee . ' de déplacement ? Ils s\'ajoutent au montant à encaisser. Il faudra ensuite rappeler le client pour une nouvelle date.', [
                    $post('Facturer ' . $fee, $base . '/absence', ['decision' => 'bill'], true),
                    $post('Ne pas facturer', $base . '/absence', ['decision' => 'waive']),
                ], null, 'alert');
        }

        if ($in !== []) {
            return $this->nextIn($o, count($in), $today, $box, $ask, $link);
        }

        $van = RugFollowUp::in($o, ['taken']);
        if ($van !== []) {
            $who = trim((string) ($van[0]['van'] ?? ''));

            return $box($who !== '' ? 'Dans la camionnette de ' . $who : 'Dans une camionnette',
                ucfirst(RugWords::since((string) $van[0]['taken_at'], $today)) . ', à déposer à l\'atelier',
                [$post('Déposé à l\'atelier', $base . '/deposer', [], true)]);
        }
        $here = RugFollowUp::in($o, ['atelier']);
        if ($here !== []) {
            $p = $this->follow->passageOn($today);

            return $box('À l\'atelier, en attente du partenaire', 'Le partenaire passe ' . RugWords::soon($p, $today), [$link('Ouvrir le passage', '/admin/tapis/partenaire', $p === $today)]);
        }
        $away = RugFollowUp::in($o, ['partner']);
        if ($away !== []) {
            $left = min(array_map(static fn (array $r): string => (string) ($r['departure_date'] ?? $today), $away));
            $back = array_filter(array_map(fn (array $r): ?string => $this->follow->backOn($r['expected_return'] !== null ? (string) $r['expected_return'] : null), $away));
            $on = $back !== [] ? max($back) : null;

            return $box('Chez le partenaire', 'Parti' . (count($away) > 1 ? 's' : '') . ' ' . RugWords::date($left, $today)
                . ($on !== null ? ($on < $today ? ', attendu' . (count($away) > 1 ? 's' : '') . ' depuis ' : ', retour ') . ($on < $today ? RugWords::date($on, $today) : RugWords::soon($on, $today)) : ''),
                [$link('Ouvrir le passage', '/admin/tapis/partenaire', $on !== null && $on <= $today)], null, $on !== null && $on < $today ? 'alert' : '');
        }
        if (RugFollowUp::in($o, ['control']) !== []) {
            return $box('À contrôler', 'Revenu' . (count($o['rugs']) > 1 ? 's' : '') . ' du partenaire. Le client est prévenu dès que tout est OK.', [
                $post('Tout est OK', $base . '/controler', [], true),
                $ask('Signaler un problème', 'probleme'),
            ]);
        }

        return $this->nextOut($o, $today, $box, $ask);
    }

    /** @param array<string, mixed> $o @return array<string, mixed> */
    private function nextIn(array $o, int $n, string $today, callable $box, callable $ask, callable $link): array
    {
        $them = $n > 1 ? 'les' : 'le';
        $stop = $o['pickup'];
        if ($stop !== null) {
            $date = (string) $stop['tour_date'];
            $tour = (trim((string) $stop['tech']) !== '' ? 'Tournée de ' . $stop['tech'] : 'Technicien à choisir')
                . ($stop['eta'] !== null ? ', vers ' . RugWords::clock((string) $stop['eta']) : ', ' . RugWords::span((string) $stop['window_from'], (string) $stop['window_to']));
            if ($date < $today) {
                return $box('Passage prévu ' . RugWords::date($date, $today) . ', pas encodé', $tour, [$ask('Encoder les tapis', 'arrivee', true), $ask('Changer la date', 'date')], null, 'alert');
            }

            return $box('On va ' . $them . ' chercher ' . self::lower(RugWords::day($date, $today)), $tour, [$ask('Changer la date', 'date', $date > $today), $ask('Encoder les tapis', 'arrivee', $date === $today)]);
        }
        if ($o['dropoff_on'] !== null && !$o['home']) {
            $on = (string) $o['dropoff_on'];
            $at = 'À l\'atelier, ' . RugWords::between((string) $o['dropoff_from'], (string) $o['dropoff_to']);

            return $on < $today
                ? $box('Client pas venu ' . RugWords::date($on, $today), $o['phone'] !== '' ? 'À rappeler au ' . $o['phone'] : 'À rappeler', [$ask('Choisir une date', 'date', true), $ask('Client arrivé', 'arrivee')], null, 'alert')
                : $box('Le client ' . $them . ' apporte ' . self::lower(RugWords::day($on, $today)), $at, [$ask('Client arrivé', 'arrivee', true), $ask('Changer la date', 'date')]);
        }
        if (!empty($o['visit_booking_id']) && $o['not_taken_at'] === null && $o['visit_status'] !== 'completed') {
            $actions = $o['visit_job'] !== null ? [$link('Ouvrir le rendez-vous', '/admin/job/' . (int) $o['visit_job'], true)] : [];
            if ($o['visit_start'] === null) {
                return $box('On ' . $them . ' prend pendant le rendez-vous', 'Rendez-vous pas encore planifié', [...$actions, $ask('Encoder les tapis', 'arrivee')]);
            }
            $at = Clock::toDisplay(new \DateTimeImmutable($o['visit_start'] . ' UTC'));

            return $box('On ' . $them . ' prend pendant le rendez-vous', RugWords::day($at->format('Y-m-d'), $today) . ' vers ' . RugWords::clock($at->format('H:i'))
                . (trim((string) $o['visit_tech']) !== '' ? ', ' . $o['visit_tech'] : ''), [...$actions, $ask('Encoder les tapis', 'arrivee')]);
        }
        $why = trim((string) ($o['not_taken_reason'] ?? ''));

        return $box('Date à choisir : appeler le client', $o['not_taken_at'] !== null
            ? 'Pas emporté' . ($n > 1 ? 's' : '') . ' pendant le rendez-vous' . ($why !== '' ? ' : « ' . $why . ' »' : '')
            : ($o['home'] ? 'On va chercher ' . $n . ' tapis' . (trim((string) $o['city']) !== '' ? ' à ' . $o['city'] : '') : 'Le client apporte ' . $n . ' tapis à l\'atelier'),
            [$ask('Choisir une date', 'date', true), $ask($o['home'] ? 'Encoder les tapis' : 'Client arrivé', 'arrivee')], null, 'alert');
    }

    /** @param array<string, mixed> $o @return array<string, mixed> */
    private function nextOut(array $o, string $today, callable $box, callable $ask): array
    {
        $them = count($o['rugs']) > 1 ? 'les' : 'le';
        $stop = $o['return'];
        if ($stop !== null) {
            $date = (string) $stop['tour_date'];
            $tour = (trim((string) $stop['tech']) !== '' ? 'Tournée de ' . $stop['tech'] : 'Technicien à choisir')
                . ($stop['eta'] !== null ? ', vers ' . RugWords::clock((string) $stop['eta']) : ', ' . RugWords::span((string) $stop['window_from'], (string) $stop['window_to']));

            return $date < $today
                ? $box('Passage prévu ' . RugWords::date($date, $today) . ', pas encodé', $tour, [$ask('Rendre et encaisser', 'rendre', true), $ask('Changer la date', 'date')], $o['due'], 'alert')
                : $box('On ' . $them . ' rapporte ' . self::lower(RugWords::day($date, $today)), $tour, [$ask('Rendre et encaisser', 'rendre', true), $ask('Changer la date', 'date')], $o['due']);
        }
        if (!$o['home'] && $o['return_on'] !== null) {
            $on = (string) $o['return_on'];

            return $on < $today
                ? $box('Client pas venu ' . RugWords::date($on, $today), $o['phone'] !== '' ? 'À rappeler au ' . $o['phone'] : 'À rappeler', [$ask('Rendre et encaisser', 'rendre', true), $ask('Choisir une date', 'date')], $o['due'], 'alert')
                : $box('Le client vient ' . $them . ' chercher ' . self::lower(RugWords::day($on, $today)), 'À l\'atelier, ' . RugWords::between((string) $o['return_from'], (string) $o['return_to']), [$ask('Rendre et encaisser', 'rendre', true), $ask('Changer la date', 'date')], $o['due']);
        }
        $sent = $o['ready_notified_at'] !== null;

        return $box($o['recall'] ? 'Date à choisir : appeler le client' : 'Prêt' . (count($o['rugs']) > 1 ? 's' : '') . ' : le client choisit la date',
            $o['recall'] ? ($o['home'] ? 'Pour lui rapporter ses tapis' : 'Pour venir chercher ses tapis')
                : ($sent ? 'Message envoyé ' . RugWords::soonPast(RugWords::dayOf((string) $o['ready_notified_at']), $today) : 'Pas encore prévenu'),
            [$ask('Rendre et encaisser', 'rendre', !$o['recall']), $ask('Choisir une date', 'date', $o['recall'])], $o['due'], $o['recall'] ? 'alert' : '');
    }

    /** « Demain, mardi 12 » au milieu d'une phrase. */
    private static function lower(string $s): string
    {
        return mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }

    /**
     * Événements et messages au client, du plus récent au plus ancien.
     *
     * @param list<array<string, mixed>> $events
     * @param list<array<string, mixed>> $log
     * @return list<array{at:string, day:string, text:string, who:string, bad:bool}>
     */
    public static function history(array $events, array $log): array
    {
        $out = [];
        foreach ($events as $i => $e) {
            $text = RugWords::event((string) ($e['note'] ?? ''));
            if (trim($text) === '') {
                continue;
            }
            $number = trim((string) ($e['rug_number'] ?? ''));
            $out[] = [
                'at' => $e['created_at'] . sprintf('%06d', 999999 - $i), 'day' => RugWords::short(RugWords::dayOf((string) $e['created_at'])),
                'text' => $text . ($number !== '' && !str_contains($text, $number) ? ' · ' . $number : ''),
                'who' => trim((string) ($e['user_name'] ?? '')) ?: trim((string) ($e['tech_name'] ?? '')), 'bad' => false,
            ];
        }
        foreach ($log as $m) {
            $at = (string) ($m['sent_at'] ?? $m['scheduled_at'] ?? '');
            if ($at === '') {
                continue;
            }
            $what = ($m['channel'] === 'sms' ? 'SMS' : 'E-mail') . ' « ' . (self::MESSAGES[$m['event_key']] ?? (string) $m['event_key']) . ' »';
            $why = trim((string) ($m['error'] ?? ''));
            $out[] = [
                'at' => $at . '0', 'day' => RugWords::short(RugWords::dayOf($at)), 'who' => '',
                'text' => $what . match ($m['status']) {
                    'sent' => ' envoyé',
                    'pending' => ' prévu',
                    'failed' => ' : échec' . ($why !== '' ? ' (' . $why . ')' : ''),
                    default => ' pas envoyé' . ($why !== '' ? ' (' . $why . ')' : ''),
                },
                'bad' => $m['status'] === 'failed',
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($b['at'], $a['at']));

        return $out;
    }

    /**
     * Lignes sous les tapis : minimum, remise, frais.
     *
     * @param array<string, mixed> $detail RugService::priceDetail()
     * @param array<string, mixed> $order
     * @return list<array{0:string, 1:string}>
     */
    public static function priceLines(array $detail, array $order): array
    {
        $out = [];
        $multi = (int) ($detail['multi'] ?? 0);
        $coupon = (int) ($detail['coupon'] ?? 0);
        if ($multi > 0) {
            $out[] = ['Remise prestations suivantes', '− ' . Ui::eur($multi)];
        }
        if ($detail['minimum'] > 0) {
            $out[] = ['Complément au minimum de commande', '+ ' . Ui::eur((int) $detail['minimum'])];
        }
        if ($detail['discount'] > 0) {
            $out[] = ['Remise atelier', '− ' . Ui::eur((int) $detail['discount'])];
        }
        if ($coupon > 0) {
            $out[] = ['Code promo', '− ' . Ui::eur($coupon)];
        }
        if ($detail['fee'] > 0) {
            $out[] = ['Déplacement (client absent)', '+ ' . Ui::eur((int) $detail['fee'])];
        }
        $was = (int) ($order['announced_cents'] ?? 0);
        if ($was > 0 && $was !== (int) $detail['total']) {
            $out[] = ['Prix annoncé à la demande', Money::format($was)];
        }

        return $out;
    }
}
