<?php

declare(strict_types=1);

namespace Keepnew\Public;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\View;
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugSettings;
use Keepnew\Rug\RugTourService;

/**
 * Page client d'une commande de tapis (/tapis/{jeton}, sans compte) :
 * où en sont les tapis, montant, et choix du retour quand ils sont prêts.
 */
final class RugPageController
{
    public function __construct(
        private readonly View $view,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly RugService $rugs,
        private readonly RugTourService $tours,
        private readonly RugSettings $settings,
    ) {
    }

    /** GET /tapis/{token} */
    public function show(Request $request): Response
    {
        $o = RugService::enabled($this->db) ? $this->rugs->findByToken((string) $request->attribute('token')) : null;
        if ($o === null) {
            return $this->view->render('public/rug', ['o' => null] + $this->contact(), 404);
        }
        $id = (int) $o['id'];
        $rugs = $this->rugs->rugs($id);
        $return = $this->rugs->stop($id, 'return');
        $canChoose = $this->canChoose($o, $rugs, $return);
        $slots = [];
        if ($canChoose) {
            if ($o['mode'] === 'home') {
                $load = $this->rugs->loadOf($id);
                $slots = array_map(static fn (array $t): array => ['value' => 'tour:' . $t['tour_id'], 'label' => $t['label']], $this->tours->openSlots($load['point'], $load['rugs'], $load['m2'], 'return', null, 6));
            } else {
                $slots = array_map(static fn (array $s): array => ['value' => 'slot:' . $s['date'] . '|' . $s['from'] . '|' . $s['to'], 'label' => $s['label']], $this->tours->atelierSlots('pickup', null, 6));
            }
        }

        return $this->view->render('public/rug', [
            'o' => $o,
            'rugs' => $rugs,
            'detail' => $this->rugs->priceDetail($id),
            'return' => $return,
            'pickup' => $this->rugs->stop($id, 'pickup'),
            'can_choose' => $canChoose,
            'slots' => $slots,
            'atelier' => $this->tours->atelier(),
            'token' => (string) $o['manage_token'],
            'csrf' => $this->csrf->field(),
            'msg' => $request->string('msg'),
        ] + $this->contact());
    }

    /** POST /tapis/{token}/retour */
    public function chooseReturn(Request $request): Response
    {
        $o = RugService::enabled($this->db) ? $this->rugs->findByToken((string) $request->attribute('token')) : null;
        if ($o === null) {
            throw new NotFoundException('Lien introuvable.');
        }
        $base = '/tapis/' . $o['manage_token'];
        $id = (int) $o['id'];
        if (!$this->canChoose($o, $this->rugs->rugs($id), $this->rugs->stop($id, 'return'))) {
            return Response::redirect($base);
        }
        $choice = $request->string('choice');
        try {
            if (str_starts_with($choice, 'tour:')) {
                $this->rugs->chooseReturn($id, (int) substr($choice, 5), null);
            } elseif (str_starts_with($choice, 'slot:')) {
                [$date, $from, $to] = array_pad(explode('|', substr($choice, 5)), 3, '');
                $this->rugs->chooseReturn($id, null, ['date' => $date, 'from' => $from, 'to' => $to]);
            } else {
                return Response::redirect($base . '?msg=empty');
            }
        } catch (ValidationException) {
            return Response::redirect($base . '?msg=full');
        }

        return Response::redirect($base . '?msg=ok');
    }

    /** Retour à choisir : tapis tous prêts, rien de prévu encore. */
    private function canChoose(array $o, array $rugs, ?array $return): bool
    {
        if ($o['status'] !== 'open' || $rugs === [] || $o['return_on'] !== null) {
            return false;
        }
        if ($return !== null && $return['status'] === 'planned') {
            return false;
        }
        foreach ($rugs as $r) {
            if ($r['status'] !== 'ready') {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, string> */
    private function contact(): array
    {
        $get = fn (string $k): string => (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $k]) ?? '');

        return ['contact_phone' => $get('company.phone'), 'contact_email' => $get('company.email')];
    }
}
