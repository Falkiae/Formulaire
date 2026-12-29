<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Cash\CashService;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Rug\RugFollowUp;
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugSettings;
use Keepnew\Rug\RugTourService;

/**
 * Tapis : les fenêtres qui posent une question (arrivée, date, encaisser,
 * problème…). Lecture seule : chaque fenêtre envoie sa réponse à
 * RugController. Sans JavaScript, la même question s'affiche sur une page.
 */
final class RugDialogController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly RugService $rugs,
        private readonly RugTourService $tours,
        private readonly RugSettings $settings,
        private readonly RugFollowUp $follow,
    ) {
    }

    /** GET /admin/tapis/commande/{id}/arrivee : on mesure les tapis reçus. */
    public function arrival(Request $request): Response
    {
        $o = $this->order($request);
        $rugs = RugFollowUp::in($o, ['to_collect']);

        return $rugs === [] ? $this->over($request, 'Ces tapis sont déjà reçus') : $this->dialog($request, 'arrival', [
            'o' => $o,
            'rugs' => $rugs,
            'price' => $this->rugs->preview($o['id'], []),
        ]);
    }

    /** GET /admin/tapis/commande/{id}/prix : le prix pendant qu'on mesure (JSON). */
    public function price(Request $request): Response
    {
        $o = $this->order($request);
        $in = [];
        foreach ((array) $request->array('rug', []) as $id => $r) {
            $in[(int) $id] = (array) $r;
        }

        return Response::json($this->rugs->preview($o['id'], $in));
    }

    /** GET /admin/tapis/commande/{id}/date : quand on se voit (prendre ou rendre). */
    public function date(Request $request): Response
    {
        $o = $this->order($request);
        if ($o['status'] !== 'open') {
            return $this->over($request, 'Ces tapis sont déjà rendus, ou la demande est annulée');
        }
        $in = count(RugFollowUp::in($o, ['to_collect']));
        $kind = $in > 0 ? 'pickup' : 'return';

        return $this->dialog($request, 'date', [
            'o' => $o,
            'kind' => $kind,
            'count' => $in > 0 ? $in : count($o['rugs']),
            'choices' => $o['home'] ? $this->tourChoices($o, $kind) : $this->slotChoices($o, $kind),
            'today' => $this->follow->today(),
        ]);
    }

    /**
     * Tournées à venir où placer ce client.
     *
     * @param array<string, mixed> $o
     * @return list<array<string, mixed>>
     */
    private function tourChoices(array $o, string $kind): array
    {
        $load = $this->rugs->loadOf($o['id']);
        $now = (int) ($o[$kind]['tour_id'] ?? 0);
        $out = [];
        foreach ($this->tours->upcoming(null, 35) as $t) {
            if (!in_array($t['status'], ['open', 'closed', 'validated'], true) || (int) $t['id'] === $now) {
                continue;
            }
            $id = (int) $t['id'];
            $clients = (int) $t['pickups'] + (int) $t['returns'];
            $fits = $this->tours->fits($id, $load['point'], $load['rugs'], $load['m2'], $kind);
            $out[] = [
                'value' => $id . ($fits && $t['status'] === 'open' ? '' : '!'),
                'date' => (string) $t['tour_date'], 'from' => (string) $t['window_from'], 'to' => (string) $t['window_to'],
                'who' => $t['tech_name'] !== null ? explode(' ', trim((string) $t['tech_name']))[0] : '',
                'clients' => $clients,
                'left' => RugTourService::windowMinutes($t) - ($clients > 0 ? $this->tours->summary($id)['minutes'] : 0),
                'full' => !$fits,
                'sms' => $t['status'] === 'validated',
                'nobody' => false,
            ];
        }

        return $out;
    }

    /**
     * Créneaux de l'atelier.
     *
     * @param array<string, mixed> $o
     * @return list<array<string, mixed>>
     */
    private function slotChoices(array $o, string $kind): array
    {
        $leg = $kind === 'return' ? 'return' : 'dropoff';
        $now = $o[$leg . '_on'] !== null ? $o[$leg . '_on'] . ' ' . substr((string) $o[$leg . '_from'], 0, 5) : '';
        $out = [];
        foreach ($this->tours->atelierSlots($kind === 'return' ? 'pickup' : 'dropoff', null, 12, false) as $s) {
            if ($s['date'] . ' ' . substr($s['from'], 0, 5) !== $now) {
                $out[] = [
                    'value' => $s['date'] . '|' . $s['from'] . '|' . $s['to'],
                    'date' => $s['date'], 'from' => $s['from'], 'to' => $s['to'], 'who' => '', 'clients' => null, 'left' => 0,
                    'full' => false, 'sms' => false, 'nobody' => !$s['covered'],
                ];
            }
        }

        return $out;
    }

    /** GET /admin/tapis/commande/{id}/rendre : rendre et encaisser. */
    public function handBack(Request $request): Response
    {
        $o = $this->order($request);
        if ($o['status'] !== 'open') {
            return $this->over($request, 'Ces tapis sont déjà rendus');
        }
        if (!RugFollowUp::allReady($o)) {
            return $this->over($request, 'Tous les tapis ne sont pas encore prêts', 'Contrôlez-les d\'abord, ou réglez le problème noté sur sa fiche.');
        }

        // Le montant qui sera vraiment encaissé (RugService::handOver).
        $o['due'] = (int) $this->rugs->priceDetail($o['id'])['due'];

        return $this->dialog($request, 'hand_back', [
            'o' => $o,
            'methods' => RugService::METHODS,
            'cash_holders' => CashService::holderChoices($this->db),
            // Un ticket part tout seul ; au-delà du seuil ou pour une
            // entreprise, c'est une facture à relire.
            'ticket' => $o['customer_type'] !== 'b2b' && $o['due'] < InvoiceService::threshold($this->db),
        ]);
    }

    /** GET /admin/tapis/commande/{id}/probleme */
    public function problem(Request $request): Response
    {
        $o = $this->order($request);

        return $this->dialog($request, 'problem', [
            'o' => $o,
            'rugs' => RugFollowUp::in($o, ['taken', 'atelier', 'partner', 'control', 'ready']),
            'rug_id' => $request->int('tapis'),
        ]);
    }

    /** GET /admin/tapis/commande/{id}/annuler */
    public function cancel(Request $request): Response
    {
        $o = $this->order($request);

        return $o['status'] !== 'open'
            ? $this->over($request, 'Cette demande est déjà terminée ou annulée')
            : $this->dialog($request, 'cancel', ['o' => $o, 'held' => count(RugFollowUp::in($o, ['taken', 'atelier', 'partner', 'control', 'ready']))]);
    }

    /** GET /admin/tapis/tapis/{rug}/mesures */
    public function measures(Request $request): Response
    {
        $rug = $this->rug($request);

        return $this->dialog($request, 'measures', ['rug' => $rug, 'o' => $this->follow->order((int) $rug['order_id'])]);
    }

    /** GET /admin/tapis/tapis/{rug}/etape : corriger une erreur de clic. */
    public function step(Request $request): Response
    {
        $rug = $this->rug($request);

        return $this->dialog($request, 'step', ['rug' => $rug, 'o' => $this->follow->order((int) $rug['order_id'])]);
    }

    /** GET /admin/tapis/lot/{id}/facture : la facture du partenaire. */
    public function lotInvoice(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $lot = array_values(array_filter($this->rugs->lots(200), static fn (array $l): bool => (int) $l['id'] === $id))[0] ?? null;
        if ($lot === null) {
            throw new NotFoundException('Passage du partenaire introuvable.');
        }

        return $this->dialog($request, 'lot_invoice', ['lot' => $lot]);
    }

    /** GET /admin/tapis/tournees/ajouter */
    public function addTour(Request $request): Response
    {
        return $this->dialog($request, 'add_tour', [
            'today' => $this->follow->today(),
            'technicians' => $this->db->select("SELECT id, TRIM(CONCAT(first_name, ' ', last_name)) AS name FROM technicians WHERE is_active = 1 ORDER BY first_name"),
        ]);
    }

    // ---------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function order(Request $request): array
    {
        $o = $this->follow->order((int) $request->attribute('id'));
        if ($o === null) {
            throw new NotFoundException('Demande tapis introuvable.');
        }

        return $o;
    }

    /** @return array<string, mixed> */
    private function rug(Request $request): array
    {
        $r = $this->rugs->rug((int) $request->attribute('rug'));
        if ($r === null) {
            throw new NotFoundException('Tapis introuvable.');
        }

        return $r;
    }

    /** Plus rien à demander (fait entre-temps depuis un autre écran). */
    private function over(Request $request, string $title, string $sub = 'Fermez cette fenêtre et rechargez la page.'): Response
    {
        return $this->dialog($request, 'over', ['title' => $title, 'sub' => $sub]);
    }

    /** @param array<string, mixed> $data */
    private function dialog(Request $request, string $name, array $data): Response
    {
        $partial = $request->bool('partial');
        $home = isset($data['o']['id']) ? '/admin/tapis/commande/' . (int) $data['o']['id'] : '/admin/tapis';
        $view = 'admin/rugs/ask/' . $name;

        return $this->view->render($partial ? $view : 'admin/ask', $data + [
            'partial' => $view,
            'script' => '/assets/admin-rug.js',
            'standalone' => !$partial,
            'page' => RugController::back($request->string('back'), $home),
            'csrf' => $this->csrf->field(),
            'user_name' => $this->session->get('user_name'),
        ]);
    }
}
