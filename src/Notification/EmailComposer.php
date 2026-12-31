<?php

declare(strict_types=1);

namespace Keepnew\Notification;

/**
 * Compose l'e-mail d'un événement dans le gabarit commun (EmailLayout).
 *
 * Ce que le bureau modifie dans Messages aux clients : l'objet, la phrase
 * d'aperçu, le titre et le texte. Le reste vient des données de la commande
 * et dépend de l'événement : récapitulatif (quand, où, prestation, total),
 * conseils de préparation, bouton, pied de page.
 *
 * Le texte se tape sans HTML : une ligne vide sépare deux paragraphes, une
 * ligne qui commence par « - » devient une puce, **gras** met en gras. Un
 * ancien texte en HTML est repris tel quel.
 */
final class EmailComposer
{
    /** Relances commerciales : lien de désinscription obligatoire. */
    public const MARKETING = ['maintenance_reminder', 'winback'];

    /** @var array{header?:string, button?:string, logo?:string, signature?:string, links?:list<array{label:string, url:string}>} */
    private array $theme = [];

    public function __construct(private readonly TemplateRenderer $renderer)
    {
    }

    /**
     * Apparence commune (EmailAppearance::theme()) : couleurs, logo,
     * signature, liens du pied de page.
     *
     * @param array{header?:string, button?:string, logo?:string, signature?:string, links?:list<array{label:string, url:string}>} $theme
     */
    public function setTheme(array $theme): void
    {
        $this->theme = $theme;
    }

    /**
     * @param array<string, mixed> $tpl modèle (subject, preheader, headline, body)
     * @param array<string, mixed> $ctx contexte de NotificationService
     * @return array{subject:string, html:string}
     */
    public function compose(string $event, array $tpl, array $ctx): array
    {
        $ctx = self::defuse($ctx);
        $subject = self::tidy($this->text((string) ($tpl['subject'] ?? ''), $ctx));
        $headline = self::tidy($this->text((string) ($tpl['headline'] ?? ''), $ctx));
        $pre = self::tidy($this->text((string) ($tpl['preheader'] ?? ''), $ctx));
        $body = (string) ($tpl['body'] ?? '');

        $parts = [
            'brand' => self::e(mb_strtoupper($this->brand($ctx))),
            'preheader' => self::e($pre),
            'overline' => self::e($this->overline($event, $ctx)),
            'headline' => self::e($headline),
            'intro' => $this->bodyHtml($body, $ctx),
            'signature' => self::e(($this->theme['signature'] ?? '') !== '' ? (string) $this->theme['signature'] : 'L\'équipe ' . $this->brand($ctx)),
            'footer' => $this->footer($ctx),
            'theme' => $this->theme,
        ];
        // Demandes, devis, tapis : blocs déjà composés par leur fournisseur.
        $parts = array_merge($parts, isset($ctx['_parts']) && is_array($ctx['_parts']) ? $ctx['_parts'] : $this->eventParts($event, $ctx));
        if (isset($ctx['_overline'])) {
            $parts['overline'] = self::e((string) $ctx['_overline']);
        }
        if (in_array($event, self::MARKETING, true)) {
            $parts['unsubscribe'] = (string) ($ctx['customer']['unsubscribe_url'] ?? '');
        }

        return ['subject' => $subject, 'html' => EmailLayout::render($parts)];
    }

    /**
     * Blocs propres à chaque événement.
     *
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    private function eventParts(string $event, array $ctx): array
    {
        $job = $ctx['job'] ?? [];
        $booking = $ctx['booking'] ?? [];
        $who = (string) ($ctx['technician']['who'] ?? 'notre technicien');
        $tips = array_map(
            static fn (array|string $g): array|string => is_array($g)
                ? ['title' => self::e((string) $g['title']), 'tips' => array_map([self::class, 'e'], $g['tips'])]
                : self::e($g),
            $ctx['_prep_tips'] ?? [],
        );
        $where = self::e((string) ($job['address'] ?? ''));
        $services = self::e((string) ($job['services'] ?? ''));
        $when = self::e(self::ucfirst((string) ($job['when_label'] ?? '')));
        // À domicile, plus de fourchette d'arrivée : l'heure choisie, et un
        // SMS prévient quand le technicien part chez le client.
        $enRoute = ($job['en_route_sms'] ?? false) ? 'Vous recevrez un SMS quand le technicien partira chez vous.' : '';
        $whenRow = $when . ($enRoute !== '' ? '<br><span style="font-weight:400;">' . $enRoute . '</span>' : '');
        $pay = self::e((string) ($booking['total'] ?? '')) . '<br><span style="font-weight:400;">À régler après l\'intervention : cash, QR code ou virement</span>';
        $manage = ['label' => 'Gérer ma réservation', 'url' => (string) ($booking['manage_url'] ?? '')];
        $calendar = ($booking['calendar_url'] ?? '') !== '' ? ['label' => 'Ajouter à mon agenda', 'url' => (string) $booking['calendar_url']] : null;
        $rebook = (string) ($booking['rebook_url'] ?? '');
        $sub = $ctx['subscription'] ?? [];
        $isPassage = ($sub['active'] ?? false) && (int) ($sub['cars'] ?? 0) > 0;
        $included = $isPassage
            ? EmailLayout::included('<b>Inclus dans votre abonnement, rien à payer.</b><br>Solde : '
                . (int) $sub['balance'] . ' &rarr; ' . (int) $sub['balance_after'] . ' après ce passage.')
            : '';
        $portal = ['label' => 'Ouvrir mon espace abonnement', 'url' => (string) ($sub['manage_url'] ?? '')];
        $rugCtx = $ctx['rugs'] ?? [];
        $rugBlock = (int) ($rugCtx['count'] ?? 0) > 0
            ? EmailLayout::rugBox(
                'Vos tapis partent avec nous',
                array_map(static fn (array $l): array => [self::e((string) $l['label']), self::e((string) $l['price'])], (array) ($rugCtx['lines'] ?? [])),
                self::e('Le technicien les emporte pendant le passage (environ 10 minutes de plus). Vous les payez au retour, au prix annoncé (ajusté seulement si un tapis est plus grand).'
                    . ((int) ($rugCtx['multi'] ?? 0) > 0 ? ' Remise de ' . $rugCtx['multi_percent'] . ' % incluse dès la 2e prestation.' : '')),
            )
            : '';

        switch ($event) {
            case 'booking_created':
                return ['blocks' => [EmailLayout::recap([['Demande', $services], ['Où', $where]])]];

            case 'booking_confirmed':
                if ($isPassage) {
                    return [
                        'blocks' => [
                            EmailLayout::recap([['Quand', $when], ['Où', $where], ['Prestation', self::e((string) $sub['cars_label'] . ' · ' . $sub['label'])]]),
                            $included,
                        ],
                        'button' => $portal,
                        'secondary' => $calendar,
                    ];
                }

                return [
                    'blocks' => [
                        EmailLayout::recap([['Quand', $whenRow], ['Où', $where], ['Prestation', $services], ['Total', $pay]]),
                        $rugBlock,
                        EmailLayout::tips('Pour que tout se passe bien', $tips, false),
                    ],
                    'button' => $manage,
                    'secondary' => $calendar,
                ];

            case 'appointment_reminder':
                $card = ($job['is_workshop'] ?? false)
                    ? EmailLayout::personCard('&#10022;', 'Rendez-vous à l\'atelier', $when . '.')
                    : EmailLayout::personCard(
                        self::e(mb_strtoupper(mb_substr($who, 0, 1))),
                        self::e(self::ucfirst($who) . ' viendra chez vous'),
                        $when . '.' . ($enRoute !== '' && !$isPassage ? '<br>' . $enRoute : ''),
                    );

                if ($isPassage) {
                    return [
                        'blocks' => [
                            $card,
                            EmailLayout::recap([['Où', $where], ['Prestation', self::e((string) $sub['cars_label'] . ' · ' . $sub['label'])]]),
                            $included,
                            EmailLayout::tips(self::e('À préparer avant l\'arrivée de ' . $who), $tips, true),
                        ],
                        'button' => $portal,
                        'note' => 'Un imprévu ? Changez la date ou le nombre de voitures en ligne, jusqu\'à 48 h avant.',
                    ];
                }

                return [
                    'blocks' => [
                        $card,
                        EmailLayout::recap([['Où', $where], ['Prestation', $services], ['À régler', $pay]]),
                        $rugBlock,
                        EmailLayout::tips(
                            ($job['is_workshop'] ?? false) ? 'À préparer avant le rendez-vous' : self::e('À préparer avant l\'arrivée de ' . $who),
                            $tips,
                            true,
                        ),
                    ],
                    'button' => $manage,
                    'note' => 'Un imprévu ? Déplacez-le en ligne.',
                ];

            case 'booking_rescheduled':
                return [
                    'blocks' => [EmailLayout::recap([['Nouvelle date', $whenRow], ['Où', $where], ['Prestation', $services]])],
                    'button' => ['label' => 'Voir ou changer la date', 'url' => (string) ($booking['manage_url'] ?? '')],
                    'secondary' => $calendar !== null ? ['label' => 'Mettre à jour mon agenda', 'url' => $calendar['url']] : null,
                ];

            case 'booking_cancelled':
                return [
                    'blocks' => [EmailLayout::recap([['Quand', $when], ['Prestation', $services]], true)],
                    'button' => $rebook !== '' ? ['label' => 'Reprendre rendez-vous', 'url' => $rebook] : null,
                ];

            case 'booking_link':
            case 'booking_link_reminder':
                // Les 3 prochains créneaux libres, un clic pour confirmer ;
                // le bouton ouvre le calendrier complet.
                $slots = $ctx['_slots'] ?? [];

                return [
                    'blocks' => [
                        EmailLayout::recap([['Prestation', $services], ['Où', $where], ['Total', self::e((string) ($booking['total'] ?? ''))]]),
                        EmailLayout::slotChoices(
                            ($job['is_workshop'] ?? false) ? 'Les prochains moments libres à l\'atelier :' : 'Les prochains moments libres près de chez vous :',
                            $slots,
                        ),
                    ],
                    'button' => ['label' => $slots !== [] ? 'Choisir une autre date' : 'Choisir ma date', 'url' => (string) ($booking['schedule_url'] ?? '')],
                ];

            case 'cart_abandoned':
                return [
                    'blocks' => [EmailLayout::recap([
                        ['Prestation', self::e((string) ($ctx['cart']['services'] ?? ''))],
                        ['Total', self::e((string) ($ctx['cart']['total'] ?? ''))],
                    ])],
                    'button' => ['label' => 'Choisir mon créneau', 'url' => (string) ($ctx['cart']['resume_url'] ?? '')],
                ];

            case 'invoice_issued':
                $inv = $ctx['invoice'] ?? [];
                $blocks = [EmailLayout::recap([
                    ['Numéro', self::e((string) ($inv['number'] ?? ''))],
                    ['Montant', self::e((string) ($inv['total'] ?? ''))],
                    ['Paiement', self::e((string) ($inv['payment'] ?? ''))],
                    ['Document', 'PDF joint à cet e-mail'],
                ])];
                if (($inv['kind'] ?? '') === 'ticket') {
                    $blocks[] = EmailLayout::tipBox('Besoin d\'une facture au nom d\'une société ? Répondez à cet e-mail avec le nom, l\'adresse et le numéro de TVA.');
                }

                return ['blocks' => $blocks];

            case 'credit_note_issued':
                $cn = $ctx['credit_note'] ?? [];

                return ['blocks' => [EmailLayout::recap([
                    ['Numéro', self::e((string) ($cn['number'] ?? ''))],
                    ['Montant', self::e((string) ($cn['total'] ?? ''))],
                    ['Annule', self::e((string) ($cn['invoice_number'] ?? ''))],
                    ['Motif', self::e((string) ($cn['reason_text'] ?? ''))],
                    ['Document', 'PDF joint à cet e-mail'],
                ])]];

            case 'subscription_welcome':
                $dates = $sub['dates'] ?? [];
                $shown = array_slice($dates, 0, 12);
                $rest = count($dates) - count($shown);

                return [
                    'blocks' => [
                        EmailLayout::recap([
                            ['Abonnement', self::e((string) ($sub['total_label'] ?? '') . ' · ' . ($sub['label'] ?? ''))],
                            ['Où', self::e((string) ($sub['address'] ?? ''))],
                        ]),
                        EmailLayout::dateList('Vos prochains passages', $shown, $rest > 0 ? self::e('… et ' . $rest . ' autre' . ($rest > 1 ? 's' : '') . ' date' . ($rest > 1 ? 's' : '') . ', visibles dans votre espace.') : ''),
                        ($sub['to_plan'] ?? 0) > 0 ? EmailLayout::tipBox(self::e('Il vous reste ' . $sub['to_plan_label'] . ' sans date : choisissez-la quand vous voulez depuis votre espace.')) : '',
                        EmailLayout::tipBox('<b>Votre espace abonnement</b> : votre solde, vos dates, changer une date ou le nombre de voitures, votre facture. Pas de mot de passe, gardez simplement cet e-mail.'),
                    ],
                    'button' => $portal,
                ];

            case 'subscription_updated':
                $dates = $sub['dates'] ?? [];
                $shown = array_slice($dates, 0, 12);
                $rest = count($dates) - count($shown);

                return [
                    'blocks' => [
                        EmailLayout::dateList('Vos nouvelles dates', $shown, $rest > 0 ? self::e('… et ' . $rest . ' autre' . ($rest > 1 ? 's' : '') . ' date' . ($rest > 1 ? 's' : '') . ', visibles dans votre espace.') : ''),
                    ],
                    'button' => $portal,
                ];

            case 'subscription_usage':
                $next = (string) ($sub['next_label'] ?? '');

                return [
                    'blocks' => [
                        EmailLayout::balance((int) ($sub['balance'] ?? 0), (int) ($sub['total'] ?? 0), self::e(
                            $next !== '' ? 'Prochain passage : ' . $next . '.' : (($sub['balance'] ?? 0) > 0 ? 'Aucun passage planifié : choisissez une date dans votre espace.' : ''),
                        )),
                    ],
                    'button' => $portal,
                ];

            case 'subscription_low':
                return [
                    'blocks' => [
                        EmailLayout::balance((int) ($sub['balance'] ?? 0), (int) ($sub['total'] ?? 0), self::e(
                            ($sub['next_label'] ?? '') !== '' ? 'Prochain passage : ' . $sub['next_label'] . '.' : '',
                        )),
                    ],
                    'button' => ['label' => 'Je renouvelle mon abonnement', 'url' => (string) ($sub['renew_url'] ?? '')],
                    'secondary' => $portal,
                ];

            case 'subscription_ended':
                return [
                    'button' => ['label' => 'Je renouvelle mon abonnement', 'url' => (string) ($sub['renew_url'] ?? '')],
                ];

            case 'review_request':
                $url = (string) ($ctx['review']['url'] ?? '');

                return $url === '' ? [] : [
                    'blocks' => [EmailLayout::stars($url)],
                    'button' => ['label' => 'Laisser un avis sur Google', 'url' => $url],
                ];

            case 'maintenance_reminder':
                $f = $ctx['followup'] ?? [];

                return [
                    'blocks' => [EmailLayout::recap([
                        ['Dernier passage', self::e((string) ($f['last_date'] ?? ''))],
                        ['Prestation', self::e((string) ($f['services'] ?? $job['services'] ?? ''))],
                        ['Où', $where],
                    ])],
                    'button' => $rebook !== '' ? ['label' => 'Reprendre le même rendez-vous', 'url' => (string) ($f['rebook_url'] ?? $rebook)] : null,
                    'note' => 'La prestation est déjà dans le panier, il ne reste qu\'à choisir la date.',
                ];

            case 'winback':
                $o = $ctx['offer'] ?? [];

                return [
                    'blocks' => ($o['text'] ?? '') !== '' ? [EmailLayout::offer(self::e((string) $o['text']), self::e((string) ($o['code'] ?? '')), self::e((string) ($o['until'] ?? '')))] : [],
                    'button' => ['label' => ($o['code'] ?? '') !== '' ? 'Réserver avec l\'offre' : 'Réserver', 'url' => (string) ($ctx['followup']['rebook_url'] ?? $rebook)],
                    'note' => ($o['code'] ?? '') !== '' ? 'Le code est déjà appliqué dans le lien.' : '',
                ];
        }

        return [];
    }

    /** @param array<string, mixed> $ctx */
    private function overline(string $event, array $ctx): string
    {
        return match ($event) {
            'booking_created' => 'Demande reçue',
            'booking_confirmed' => 'Rendez-vous confirmé',
            'appointment_reminder' => match ($ctx['job']['days_until'] ?? null) {
                0 => 'C\'est aujourd\'hui',
                1 => 'C\'est demain',
                2 => 'C\'est après-demain',
                default => 'Votre rendez-vous approche',
            },
            'booking_rescheduled' => 'Nouvelle date',
            'booking_cancelled' => 'Rendez-vous annulé',
            'booking_link' => 'Votre prestation est prête',
            'booking_link_reminder' => 'Petit rappel',
            'cart_abandoned' => 'Votre réservation vous attend',
            'job_completed' => 'Prestation terminée',
            'invoice_issued' => ($ctx['invoice']['kind'] ?? '') === 'ticket' ? 'Ticket TVA' : 'Facture',
            'credit_note_issued' => 'Note de crédit',
            'review_request' => 'Merci pour votre confiance',
            'maintenance_reminder' => 'Entretien conseillé',
            'winback' => 'Une attention pour vous',
            'subscription_welcome', 'subscription_updated' => 'Votre abonnement',
            'subscription_usage' => 'Votre décompte',
            'subscription_low' => 'Bientôt la fin de votre abonnement',
            'subscription_ended' => 'Abonnement terminé',
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $ctx
     * @return list<string>
     */
    private function footer(array $ctx): array
    {
        $company = $ctx['company'] ?? [];
        $phone = trim((string) ($company['phone'] ?? ''));
        $lines = ['Une question ? Répondez simplement à cet e-mail' . ($phone !== '' ? ' ou appelez le ' . self::e($phone) : '') . '.'];
        $bits = [self::e((string) ($company['name'] ?? 'Keepnew'))];
        if (($company['city'] ?? '') !== '') {
            $bits[] = self::e((string) $company['city']);
        }
        if (($company['website'] ?? '') !== '') {
            $bits[] = '<a href="https://' . EmailLayout::attr((string) $company['website']) . '" style="color:' . EmailLayout::MUTED . ';">' . self::e((string) $company['website']) . '</a>';
        }
        if (($ctx['booking']['reference'] ?? '') !== '') {
            $bits[] = 'Réservation ' . self::e((string) $ctx['booking']['reference']);
        }
        $lines[] = implode(' · ', $bits);
        $links = array_map(
            static fn (array $l): string => '<a href="' . EmailLayout::attr($l['url']) . '" style="color:' . EmailLayout::MUTED . ';">' . self::e($l['label']) . '</a>',
            $this->theme['links'] ?? [],
        );
        if ($links !== []) {
            $lines[] = implode(' · ', $links);
        }

        return $lines;
    }

    /**
     * Texte du modèle → HTML du gabarit.
     *
     * @param array<string, mixed> $ctx
     */
    private function bodyHtml(string $body, array $ctx): string
    {
        if (preg_match('/<(p|br|div|a|strong|b|ul|table)\b/i', $body) === 1) {
            // Ancien texte en HTML : repris tel quel (valeurs échappées).
            return '<div style="font-size:16px;line-height:1.55;">' . $this->renderer->render($body, $ctx, true) . '</div>';
        }
        $text = str_replace("\r\n", "\n", $this->text($body, $ctx));
        $html = '';
        foreach (preg_split('/\n\s*\n/', trim($text)) ?: [] as $para) {
            $lines = array_values(array_filter(array_map('trim', explode("\n", $para)), static fn (string $l): bool => $l !== ''));
            if ($lines === []) {
                continue;
            }
            $bullets = array_filter($lines, static fn (string $l): bool => str_starts_with($l, '- '));
            if (count($bullets) === count($lines)) {
                $html .= EmailLayout::bullets(array_map(static fn (string $l): string => self::inline(substr($l, 2)), $lines));
                continue;
            }
            $tidy = self::tidy(implode("\n", $lines));
            if ($tidy === '') {
                continue;
            }
            $html .= EmailLayout::paragraph(nl2br(self::inline($tidy), false));
        }

        return $html;
    }

    /** @param array<string, mixed> $ctx */
    private function text(string $template, array $ctx): string
    {
        return $this->renderer->render($template, $ctx, false);
    }

    /** @param array<string, mixed> $ctx */
    private function brand(array $ctx): string
    {
        $name = trim((string) ($ctx['company']['name'] ?? ''));
        $short = trim((string) preg_replace('/\s+(SRL|SPRL|SA|SC|SCRL|BV|BVBA|NV|ASBL)\.?$/iu', '', $name));

        return $short !== '' ? $short : 'Keepnew';
    }

    /**
     * Gras (**…**), italique (*…*), liens [texte](https://…) et liens nus,
     * sur du texte brut (échappé ici).
     */
    /** Champs saisis par le client : jamais transformés en lien dans un e-mail. */
    private const CUSTOMER_FIELDS = ['first_name', 'last_name', 'company_name', 'customer_name', 'full_name',
        'street', 'number', 'box', 'city', 'line1', 'line2', 'notes'];

    /**
     * Rend inoffensif un lien glissé dans un champ saisi par le client (nom,
     * adresse, remarques) : un espace invisible après « . », « : » et « ] »
     * empêche notre mise en forme comme les messageries d'en faire un lien
     * cliquable. Le texte reste identique à l'œil.
     *
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public static function defuse(array $ctx): array
    {
        foreach ($ctx as $key => $value) {
            if (is_array($value)) {
                $ctx[$key] = self::defuse($value);
            } elseif (is_string($value) && is_string($key) && in_array($key, self::CUSTOMER_FIELDS, true)) {
                $ctx[$key] = (string) preg_replace('/([.:\]\/])(?=\S)/u', "$1\u{200B}", $value);
            }
        }

        return $ctx;
    }

    private static function inline(string $text): string
    {
        $html = self::e($text);
        // Liens nommés d'abord, mis de côté pour ne pas être repris comme
        // liens nus.
        $named = [];
        $html = (string) preg_replace_callback(
            '#\[([^\]\n]+)\]\((https?://[^\s)]+)\)#i',
            static function (array $m) use (&$named): string {
                $named[] = '<a href="' . $m[2] . '" style="color:' . EmailLayout::ROYAL . ';">' . $m[1] . '</a>';

                return "\x01" . (count($named) - 1) . "\x01";
            },
            $html,
        );
        $html = (string) preg_replace('/\*\*(.+?)\*\*/u', '<b>$1</b>', $html);
        $html = (string) preg_replace('/(?<![\*\w])\*(?=\S)([^*\n]+?)(?<=\S)\*(?![\*\w])/u', '<i>$1</i>', $html);
        $html = (string) preg_replace_callback(
            '#\bhttps?://[^\s<\x01]+[^\s<.,;:!?)»\x01]#i',
            static fn (array $m): string => '<a href="' . $m[0] . '" style="color:' . EmailLayout::ROYAL . ';">' . $m[0] . '</a>',
            $html,
        );

        return (string) preg_replace_callback('/\x01(\d+)\x01/', static fn (array $m): string => $named[(int) $m[1]] ?? '', $html);
    }

    /**
     * Nettoie un texte dont une variable était vide : « Merci , c'est » →
     * « Merci, c'est », « À mardi, . » → « À mardi. », « , cela fait » →
     * « Cela fait ».
     */
    public static function tidy(string $text): string
    {
        $text = (string) preg_replace('/[ \t]+,/u', ',', $text);
        $text = (string) preg_replace('/,\s*([.!?])/u', '$1', $text);
        $text = (string) preg_replace('/[ \t]{2,}/u', ' ', $text);
        $text = trim($text);
        if (str_starts_with($text, ',')) {
            $text = self::ucfirst(ltrim($text, ", \t"));
        }

        return $text;
    }

    public static function ucfirst(string $text): string
    {
        return $text === '' ? '' : mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
