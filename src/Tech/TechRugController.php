<?php

declare(strict_types=1);

namespace Keepnew\Tech;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugTourService;

/**
 * App technicien : tournée tapis (enlèvements et retours), réception sur
 * place avec mesures et photos, rendu avec encaissement, client absent.
 */
final class TechRugController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly RugService $rugs,
        private readonly RugTourService $tours,
    ) {
    }

    /** GET /tech/tapis/{id} : la tournée, arrêt par arrêt. */
    public function tour(Request $request): Response
    {
        $tech = $this->technician();
        $tour = $this->tours->find((int) $request->attribute('id'));
        if ($tour === null || ($tour['technician_id'] !== null && (int) $tour['technician_id'] !== (int) $tech['id'])) {
            throw new NotFoundException('Tournée introuvable.');
        }

        return $this->view->render('tech/rug-tour', [
            'tour' => $tour,
            'stops' => $this->tours->stops((int) $tour['id']),
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('tech_ok'),
            'flash_error' => $this->session->pullFlash('tech_error'),
        ]);
    }

    /** GET /tech/tapis/arret/{id} : enlèvement (mesures) ou retour (encaissement). */
    public function stop(Request $request): Response
    {
        $tech = $this->technician();
        $stop = $this->loadStop((int) $request->attribute('id'), (int) $tech['id']);
        $orderId = (int) $stop['order_id'];
        $order = $this->rugs->find($orderId);
        $rugs = $this->rugs->rugs($orderId);
        $photos = [];
        foreach ($rugs as $r) {
            $photos[(int) $r['id']] = $this->rugs->photos((int) $r['id']);
        }

        return $this->view->render('tech/rug-stop', [
            'stop' => $stop,
            'order' => $order,
            'rugs' => $rugs,
            'photos' => $photos,
            'detail' => $this->rugs->priceDetail($orderId),
            'methods' => RugService::METHODS,
            'collected' => $request->string('ok') !== '' ? array_filter(explode(',', $request->string('ok'))) : [],
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('tech_ok'),
            'flash_error' => $this->session->pullFlash('tech_error'),
        ]);
    }

    /** GET /tech/tapis/photo/{id} */
    public function photo(Request $request): Response
    {
        $this->technician();
        $p = $this->rugs->photo((int) $request->attribute('id'));
        $root = dirname(__DIR__, 2) . '/storage/uploads/';
        $path = $p !== null ? realpath($root . $p['path']) : false;
        if ($path === false || !str_starts_with($path, (string) realpath($root) . '/') || !is_file($path)) {
            throw new NotFoundException('Photo introuvable.');
        }

        return Response::html((string) file_get_contents($path))
            ->withHeader('Content-Type', 'image/jpeg')
            ->withHeader('Cache-Control', 'private, max-age=86400');
    }

    /** POST /tech/tapis/arret/{id}/collecter */
    public function collect(Request $request): Response
    {
        $tech = $this->technician();
        $stop = $this->loadStop((int) $request->attribute('id'), (int) $tech['id']);
        if ($stop['kind'] !== 'pickup') {
            throw new NotFoundException('Arrêt introuvable.');
        }
        $rugs = [];
        $photos = [];
        foreach ((array) $request->array('rug', []) as $rid => $in) {
            $rugs[(int) $rid] = (array) $in;
            $f = $request->file('photo_' . (int) $rid);
            if ($f !== null && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name'])) {
                $photos[(int) $rid] = [(string) $f['tmp_name']];
            }
        }
        $extra = [];
        foreach ((array) $request->array('extra', []) as $k => $in) {
            $extra[(int) $k] = (array) $in;
            $f = $request->file('photo_new' . (int) $k);
            if ($f !== null && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name'])) {
                $photos['new' . (int) $k] = [(string) $f['tmp_name']];
            }
        }
        try {
            $r = $this->rugs->collect((int) $stop['order_id'], $rugs, $extra, $photos, $this->session->userId(), (int) $tech['id']);
        } catch (ValidationException $e) {
            $this->session->flash('tech_error', $e->getMessage());

            return Response::redirect('/tech/tapis/arret/' . (int) $stop['id']);
        }
        $this->session->flash('tech_ok', $r['old_total'] !== $r['new_total']
            ? 'Collecté. Le nouveau prix est envoyé au client par e-mail.'
            : 'Collecté. Écrivez les numéros sur les étiquettes.');

        return Response::redirect('/tech/tapis/arret/' . (int) $stop['id'] . '?ok=' . rawurlencode(implode(',', $r['numbers'])));
    }

    /** POST /tech/tapis/arret/{id}/rendre */
    public function giveBack(Request $request): Response
    {
        $tech = $this->technician();
        $stop = $this->loadStop((int) $request->attribute('id'), (int) $tech['id']);
        if ($stop['kind'] !== 'return') {
            throw new NotFoundException('Arrêt introuvable.');
        }
        try {
            $this->rugs->completeReturn((int) $stop['order_id'], $request->string('method'), $this->session->userId(), (int) $tech['id']);
        } catch (ValidationException $e) {
            $this->session->flash('tech_error', $e->getMessage());

            return Response::redirect('/tech/tapis/arret/' . (int) $stop['id']);
        }
        $this->session->flash('tech_ok', 'Tapis rendus à ' . trim($stop['first_name'] . ' ' . $stop['last_name']) . '.');

        return Response::redirect('/tech/tapis/' . (int) $stop['tour_id']);
    }

    /** POST /tech/tapis/arret/{id}/absent */
    public function absent(Request $request): Response
    {
        $tech = $this->technician();
        $stop = $this->loadStop((int) $request->attribute('id'), (int) $tech['id']);
        $this->rugs->markAbsent((int) $stop['id'], $this->session->userId(), (int) $tech['id']);
        $this->session->flash('tech_ok', 'Client absent noté. Le bureau va le rappeler.');

        return Response::redirect('/tech/tapis/' . (int) $stop['tour_id']);
    }

    /** @return array<string, mixed> */
    private function technician(): array
    {
        $userId = $this->session->userId();
        $tech = $userId !== null ? $this->db->selectOne('SELECT * FROM technicians WHERE user_id = :u', ['u' => $userId]) : null;
        if ($tech === null) {
            throw new HttpException(403, "Votre compte n'est rattaché à aucune fiche technicien.");
        }

        return $tech;
    }

    /** @return array<string, mixed> */
    private function loadStop(int $stopId, int $techId): array
    {
        $stop = $this->db->selectOne(
            'SELECT s.*, t.tour_date, t.window_from, t.window_to, t.technician_id AS tour_technician_id,
                    c.first_name, c.last_name, c.company_name, c.phone,
                    a.street, a.number, a.postal_code, a.city, a.lat, a.lng, a.access_notes
               FROM rug_tour_stops s
               JOIN rug_tours t ON t.id = s.tour_id
               JOIN rug_orders o ON o.id = s.order_id
               JOIN customers c ON c.id = o.customer_id
               LEFT JOIN addresses a ON a.id = o.address_id
              WHERE s.id = :id',
            ['id' => $stopId],
        );
        if ($stop === null || ($stop['tour_technician_id'] !== null && (int) $stop['tour_technician_id'] !== $techId)) {
            throw new NotFoundException('Arrêt introuvable.');
        }

        return $stop;
    }
}
