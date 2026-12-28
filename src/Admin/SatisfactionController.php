<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Review\Face;
use Keepnew\Review\SatisfactionService;

/**
 * Au bureau : carte « Satisfaction » de la fiche, et « C'est réglé » de la page
 * Aujourd'hui.
 */
final class SatisfactionController
{
    public function __construct(
        private readonly Session $session,
        private readonly SatisfactionService $satisfaction,
    ) {
    }

    /**
     * POST /admin/satisfaction/{booking} — `face` : top, ok ou ko ; ou `do` :
     * regle, envoyer, arreter.
     */
    public function update(Request $request): Response
    {
        $bookingId = (int) $request->attribute('booking');
        $before = $this->satisfaction->officeCard($bookingId);
        if ($before === null) {
            throw new NotFoundException('Prestation introuvable.');
        }
        $userId = $this->session->userId();
        $face = $request->string('face');
        $do = $request->string('do');
        $error = null;
        $message = '';

        if (isset(Face::LABELS[$face])) {
            if ($before['face'] !== $face) {
                $this->satisfaction->rate($bookingId, $face, $userId);
            }
            $message = 'Client noté « ' . Face::LABELS[$face] . ' ». Demande d\'avis : ' . $this->satisfaction->officeCard($bookingId)['review'] . '.';
        } elseif ($before['face'] === null) {
            $error = 'Choisissez d\'abord un visage.';
        } elseif ($do === 'regle') {
            $this->satisfaction->resolve($bookingId, $userId);
            $message = 'Souci réglé. Si le client est finalement ravi, changez le visage dans la fiche : la demande d\'avis part.';
        } elseif ($do === 'arreter') {
            $this->satisfaction->block($bookingId);
            $message = 'La demande d\'avis ne partira pas.';
        } elseif ($do === 'envoyer') {
            // Le bouton n'est proposé que si l'envoi a un sens : page restée
            // ouverte, double clic… ne renvoient rien.
            $sent = $before['send'] !== null && $this->satisfaction->sendNow($bookingId);
            $after = $this->satisfaction->officeCard($bookingId)['review'];
            if ($sent) {
                $message = 'Demande d\'avis envoyée au client.';
            } else {
                $error = 'Rien n\'est parti. Demande d\'avis : ' . $after . '.';
            }
        } else {
            $error = 'Action inconnue.';
        }

        $home = $request->string('retour') === 'accueil';
        if ($error !== null) {
            $this->session->flash($home ? 'home_error' : 'job_error', $error);
        } else {
            $this->session->flash($home ? 'home_ok' : 'job_ok', $message);
        }

        // Panneau du planning : la fiche seule, à jour.
        return Response::redirect($home ? '/admin/accueil' : '/admin/job/' . $request->int('job') . ($request->bool('ajax') ? '?partial=1' : ''));
    }
}
