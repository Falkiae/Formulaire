<?php

declare(strict_types=1);

namespace Keepnew\Public;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\View;
use Keepnew\Notification\NotificationService;
use Keepnew\Request\QuotePdf;
use Keepnew\Request\QuoteService;
use Keepnew\Request\RequestService;

/**
 * Page client d'un devis (/d/{jeton}, sans compte) : lignes et total, PDF,
 * acceptation (avec les CGV), question, refus, jours préférés après accord.
 */
final class QuotePageController
{
    public function __construct(
        private readonly View $view,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly QuoteService $quotes,
        private readonly RequestService $requests,
        private readonly QuotePdf $pdf,
        private readonly NotificationService $notifications,
    ) {
    }

    /** GET /d/{token} */
    public function show(Request $request): Response
    {
        $quote = $this->quote($request);
        if ($quote === null) {
            return $this->view->render('public/quote', ['q' => null] + $this->contact(), 404);
        }
        // Un nouveau devis remplace celui-ci : on montre le plus récent.
        if ($quote['status'] === 'expired') {
            $newer = $this->db->selectOne(
                "SELECT token FROM quotes WHERE request_id = :r AND id > :id AND status IN ('sent','accepted') ORDER BY id DESC LIMIT 1",
                ['r' => (int) $quote['request_id'], 'id' => (int) $quote['id']],
            );
            if ($newer !== null) {
                return Response::redirect('/d/' . $newer['token']);
            }
        }
        $this->quotes->markViewed($quote);
        $req = $this->requests->find((int) $quote['request_id']);

        return $this->view->render('public/quote', [
            'q' => $quote,
            'r' => $req,
            'open' => QuoteService::isOpen($quote),
            'token' => (string) $quote['token'],
            'csrf' => $this->csrf->field(),
            'msg' => $request->string('msg'),
            'cgv_url' => $this->setting('company.cgv_url'),
        ] + $this->contact());
    }

    /** GET /d/{token}/pdf */
    public function download(Request $request): Response
    {
        $quote = $this->quote($request);
        $file = $quote !== null ? $this->pdf->render((int) $quote['id']) : null;
        if ($file === null) {
            return $this->view->render('public/quote', ['q' => null] + $this->contact(), 404);
        }

        return Response::html($file['content'])
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $file['name'] . '"');
    }

    /** POST /d/{token}/accepter */
    public function accept(Request $request): Response
    {
        $quote = $this->quote($request);
        if ($quote === null) {
            return Response::redirect('/');
        }
        if (!$request->bool('cgv')) {
            return $this->back($quote, 'cgv');
        }
        $hasOptions = QuoteService::optionsOf($quote) !== [];
        if ($hasOptions && !in_array($request->int('option'), [1, 2], true)) {
            return $this->back($quote, 'option');
        }
        try {
            $this->quotes->accept($quote, $request->ip(), $this->notifications, $hasOptions ? $request->int('option') : null);
        } catch (ValidationException) {
            return $this->back($quote, 'expired');
        }

        return $this->back($quote, 'accepted');
    }

    /** POST /d/{token}/preference */
    public function preference(Request $request): Response
    {
        $quote = $this->quote($request);
        if ($quote === null || $quote['status'] !== 'accepted') {
            return Response::redirect('/');
        }
        if (trim($request->string('preferred')) === '') {
            return $this->back($quote, 'empty');
        }
        $this->quotes->setPreferredDays($quote, $request->string('preferred'));

        return $this->back($quote, 'pref');
    }

    /** POST /d/{token}/refuser */
    public function refuse(Request $request): Response
    {
        $quote = $this->quote($request);
        if ($quote === null) {
            return Response::redirect('/');
        }
        $this->quotes->refuse($quote, $request->string('reason'));

        return $this->back($quote, 'refused');
    }

    /** POST /d/{token}/question */
    public function question(Request $request): Response
    {
        $quote = $this->quote($request);
        if ($quote === null) {
            return Response::redirect('/');
        }
        try {
            $this->quotes->ask($quote, $request->string('question'));
        } catch (ValidationException) {
            return $this->back($quote, 'empty');
        }

        return $this->back($quote, 'asked');
    }

    // ---------------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function quote(Request $request): ?array
    {
        return $this->quotes->findByToken((string) $request->attribute('token'));
    }

    private function back(array $quote, string $msg): Response
    {
        return Response::redirect('/d/' . $quote['token'] . '?msg=' . $msg);
    }

    private function setting(string $key): string
    {
        return (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? '');
    }

    /** @return array<string, string> */
    private function contact(): array
    {
        return [
            'contact_phone' => $this->setting('company.phone'),
            'contact_email' => $this->setting('company.email'),
        ];
    }
}
