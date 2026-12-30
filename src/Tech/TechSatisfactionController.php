<?php

declare(strict_types=1);

namespace Keepnew\Tech;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Review\Face;
use Keepnew\Review\SatisfactionService;

/**
 * App technicien, « Le client est-il satisfait ? » : un visage à la fin de la
 * prestation (ou plus tard, depuis « Aujourd'hui »). Ce que chaque visage
 * déclenche : SatisfactionService.
 */
final class TechSatisfactionController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly SatisfactionService $satisfaction,
    ) {
    }

    /**
     * POST /tech/job/{id}/satisfaction — `face`, avec ou sans `note` ;
     * `commentaire` : la note seule. `ajax` : renvoie la carte à jour, sinon
     * retour à l'écran d'où vient la réponse.
     */
    public function rate(Request $request): Response
    {
        $userId = $this->session->userId();
        $techId = $userId !== null ? $this->db->scalar('SELECT id FROM technicians WHERE user_id = :u', ['u' => $userId]) : null;
        if ($techId === null) {
            throw new HttpException(403, "Votre compte n'est rattaché à aucune fiche technicien.");
        }
        $job = $this->db->selectOne(
            "SELECT j.id, j.booking_id, c.first_name, c.last_name, c.company_name
               FROM jobs j JOIN bookings b ON b.id = j.booking_id JOIN customers c ON c.id = b.customer_id
              WHERE j.id = :id AND j.technician_id = :t AND j.status = 'completed'",
            ['id' => (int) $request->attribute('id'), 't' => (int) $techId],
        );
        if ($job === null) {
            throw new NotFoundException('Rendez-vous introuvable.');
        }
        $jobId = (int) $job['id'];
        $bookingId = (int) $job['booking_id'];
        $face = $request->string('face');
        $from = $request->string('retour');
        $before = $this->satisfaction->find($bookingId);
        $note = $request->has('note') ? $request->string('note') : null;
        $comment = $request->bool('commentaire');
        $known = $comment ? $before !== null : isset(Face::LABELS[$face]);
        if (!$known || !$this->satisfaction->canRate($bookingId)) {
            $this->session->flash('tech_error', $known ? 'Ce client ne peut plus être noté ici : appelez le bureau.' : 'Choisissez un visage.');

            return $request->bool('ajax') ? Response::html('', 409) : Response::redirect(self::backUrl($from, $jobId));
        }

        $told = $request->bool('raconter');
        // « Un souci » touché une seconde fois : on rouvre les raisons, sans
        // perdre ce qui a déjà été dit au bureau.
        $reopen = !$comment && $face === 'ko' && !$told && ($before['face'] ?? '') === 'ko';
        if ($comment || $reopen) {
            if ($note !== null) {
                $this->satisfaction->comment($bookingId, $note);
            }
        } else {
            $reason = $request->string('reason');
            $this->satisfaction->rate($bookingId, $face, $userId, $told && !isset(SatisfactionService::REASONS[$reason]) ? 'other' : $reason, $note);
        }

        if ($request->bool('ajax')) {
            $card = $this->satisfaction->techCard($bookingId, $jobId, $from);

            return Response::html($this->view->capture('tech/satisfaction', [
                'csrf' => $this->csrf->field(),
                'sat' => $reopen && $card !== null ? ['told' => false] + $card : $card,
            ]));
        }
        if ($from === 'jour' && !$comment && $face !== 'ko') {
            $name = trim((string) $job['company_name']) ?: trim($job['first_name'] . ' ' . $job['last_name']);
            $line = (string) ($this->satisfaction->techCard($bookingId, $jobId, $from)['sent_line'] ?? 'C\'est noté.');
            $this->session->flash('tech_ok', $name . ' : ' . Face::LABELS[$face] . '. ' . $line);

            return Response::redirect('/tech?noter=1#a-noter');
        }

        return Response::redirect(self::backUrl($from, $jobId) . '#avis');
    }

    /** L'écran d'où vient la réponse : « termine », « arret-12 », sinon la fiche. */
    private static function backUrl(string $from, int $jobId): string
    {
        return match (true) {
            $from === 'termine' => '/tech/job/' . $jobId . '/termine',
            preg_match('/^arret-(\d+)$/', $from, $m) === 1 => '/tech/tapis/arret/' . $m[1],
            default => '/tech/job/' . $jobId,
        };
    }
}
