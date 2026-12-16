<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Zone\ZoneRepository;

/**
 * Administration de la zone de chalandise : zones de service (rayon ou codes
 * postaux), règles tarifaires (refus/supplément/remise) et affectation des
 * techniciens couvrants. Pilote les tables lues par ZoneResolver
 * (src/Availability) — la logique de résolution n'est pas modifiée ici.
 */
final class ZoneController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly ZoneRepository $zones,
    ) {
    }

    /**
     * GET /admin/zones — une carte par zone, et le test d'un code postal.
     */
    public function index(Request $request): Response
    {
        $test = preg_replace('/\D/', '', $request->string('cp')) ?? '';
        $test = strlen($test) === 4 ? $test : '';

        return $this->view->render('admin/zones/index', [
            'zones' => $this->zones->overview(),
            'test' => $test,
            'test_zones' => $test !== '' ? $this->zones->zonesForPostal($test) : [],
            'test_place' => $test !== '' ? ($this->zones->withLocalities([$test])[0]['name'] ?? null) : null,
            'flash' => $this->session->pullFlash('zone_ok'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /**
     * GET /admin/zones/nouvelle — formulaire de création.
     */
    public function createForm(Request $request): Response
    {
        return $this->renderForm(null);
    }

    /**
     * POST /admin/zones — création.
     */
    public function create(Request $request): Response
    {
        if ($request->string('name') === '') {
            $this->session->flash('zone_error', 'Le nom de la zone est requis.');

            return Response::redirect('/admin/zones/nouvelle');
        }

        $error = $this->validateTravel($request);
        if ($error !== null) {
            $this->session->flash('zone_error', $error);

            return Response::redirect('/admin/zones/nouvelle');
        }
        $id = $this->zones->create($this->fromRequest($request, null));
        $this->saveRelations($id, $request);

        $this->session->flash('zone_ok', 'Zone créée.');

        return Response::redirect('/admin/zones/' . $id);
    }

    /**
     * GET /admin/zones/{id} — fiche éditable + sous-ressources.
     */
    public function edit(Request $request): Response
    {
        $zone = $this->requireZone($request);

        return $this->renderForm($zone);
    }

    /**
     * POST /admin/zones/{id} — mise à jour de la fiche + codes postaux.
     */
    public function update(Request $request): Response
    {
        $zone = $this->requireZone($request);
        $id = (int) $zone['id'];

        $error = $request->string('name') === '' ? 'Le nom de la zone est obligatoire.' : $this->validateTravel($request);
        if ($error !== null) {
            $this->session->flash('zone_error', $error);

            return Response::redirect('/admin/zones/' . $id);
        }
        $this->zones->update($id, $this->fromRequest($request, $zone));
        $this->saveRelations($id, $request);

        $this->session->flash('zone_ok', 'Zone enregistrée.');

        return Response::redirect('/admin/zones/' . $id);
    }

    /**
     * POST /admin/zones/{id}/supprimer
     */
    public function delete(Request $request): Response
    {
        $zone = $this->requireZone($request);
        $this->zones->delete((int) $zone['id']);
        $this->session->flash('zone_ok', 'Zone supprimée.');

        return Response::redirect('/admin/zones');
    }

    /**
     * POST /admin/zones/{id}/regle — ajoute une règle tarifaire.
     */
    public function addModifier(Request $request): Response
    {
        $zone = $this->requireZone($request);
        $type = $request->string('modifier_type');
        $calcType = $request->string('calc_type');
        $label = $request->string('label');

        if (!in_array($type, ['refuse', 'surcharge', 'discount'], true)) {
            $this->session->flash('zone_ok', 'Type de règle invalide.');

            return Response::redirect('/admin/zones/' . (int) $zone['id']);
        }

        // Le refus n'a pas de montant ; supplément/remise en centimes ou points de base.
        $calcValue = $type === 'refuse' ? null : $this->eurosOrPercentToValue($request->string('calc_value'), $calcType);

        $this->zones->addModifier((int) $zone['id'], $type, $type === 'refuse' ? null : $calcType, $calcValue, $label);
        $this->session->flash('zone_ok', 'Règle ajoutée.');

        return Response::redirect('/admin/zones/' . (int) $zone['id']);
    }

    /**
     * POST /admin/zones/{id}/regle/{modifierId}/supprimer
     */
    public function deleteModifier(Request $request): Response
    {
        $zone = $this->requireZone($request);
        $this->zones->deleteModifier((int) $request->attribute('modifierId'), (int) $zone['id']);
        $this->session->flash('zone_ok', 'Règle supprimée.');

        return Response::redirect('/admin/zones/' . (int) $zone['id']);
    }

    /**
     * POST /admin/zones/{id}/techniciens — synchronise les techniciens couvrants.
     */
    public function syncTechnicians(Request $request): Response
    {
        $zone = $this->requireZone($request);
        $technicianIds = array_map('intval', $request->array('technicians'));
        $this->zones->syncTechnicians((int) $zone['id'], $technicianIds);
        $this->session->flash('zone_ok', 'Techniciens mis à jour.');

        return Response::redirect('/admin/zones/' . (int) $zone['id']);
    }

    // --- Helpers ---------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function requireZone(Request $request): array
    {
        $zone = $this->zones->find((int) $request->attribute('id'));
        if ($zone === null) {
            throw new NotFoundException('Zone introuvable.');
        }

        return $zone;
    }

    /**
     * @param array<string, mixed>|null $current
     * @return array<string, mixed>
     */
    private function fromRequest(Request $request, ?array $current): array
    {
        return [
            'name' => $request->string('name'),
            'priority' => $request->has('priority') ? $request->int('priority', 100) : (int) ($current['priority'] ?? 100),
            'is_active' => $current === null ? true : $request->bool('is_active'),
        ];
    }

    private function validateTravel(Request $request): ?string
    {
        if ($request->string('travel') === 'surcharge') {
            $amount = str_replace(',', '.', $request->string('travel_amount'));
            if (!is_numeric($amount) || (float) $amount <= 0) {
                return 'Indiquez le montant du supplément de déplacement (par exemple 15).';
            }
        }

        return null;
    }

    /**
     * Codes postaux, règle de déplacement et techniciens.
     */
    private function saveRelations(int $id, Request $request): void
    {
        $this->zones->syncPostalCodes($id, $this->splitPostalCodes($request->string('postal_codes')));
        $travel = $request->string('travel');
        if (in_array($travel, ['free', 'surcharge', 'refuse'], true)) {
            $amount = (int) round((float) str_replace(',', '.', $request->string('travel_amount')) * 100);
            $this->zones->setTravelRule($id, $travel, $amount);
        }
        $this->zones->syncTechnicians($id, array_map('intval', $request->array('technicians')));
    }

    /**
     * Découpe la saisie libre (un code par ligne ou séparé par des virgules).
     *
     * @return list<string>
     */
    private function splitPostalCodes(string $raw): array
    {
        $parts = preg_split('/[\r\n,;]+/', $raw) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            // Plage « 4000-4999 » : tous les codes postaux connus entre les deux.
            if (preg_match('/^(\d{4})\s*[-–à]+\s*(\d{4})$/u', $part, $m) === 1 && $m[1] <= $m[2]) {
                $known = $this->zones->knownPostalCodesBetween($m[1], $m[2]);
                if ($known === []) {
                    $known = array_map('strval', range((int) $m[1], (int) $m[2]));
                }
                array_push($out, ...$known);
                continue;
            }
            $out[] = $part;
        }

        return array_values(array_unique($out));
    }

    /**
     * Convertit une saisie euros (calc_type=fixed) en centimes, ou un nombre
     * de points de base (calc_type=percent) tel quel.
     */
    private function eurosOrPercentToValue(string $raw, string $calcType): int
    {
        $normalized = str_replace(',', '.', $raw);
        if (!is_numeric($normalized)) {
            return 0;
        }

        return $calcType === 'percent'
            ? (int) round((float) $normalized * 100) // ex. 10 % → 1000 points de base
            : (int) round((float) $normalized * 100); // ex. 15 € → 1500 centimes
    }

    /**
     * @param array<string, mixed>|null $zone
     */
    private function renderForm(?array $zone): Response
    {
        $zoneId = $zone !== null ? (int) $zone['id'] : 0;

        return $this->view->render('admin/zones/edit', [
            'csrf' => $this->csrf->field(),
            'zone' => $zone,
            'postal_codes' => $zoneId > 0 ? $this->zones->postalCodesFor($zoneId) : [],
            'postal_preview' => $zoneId > 0 ? $this->zones->withLocalities(array_slice($this->zones->postalCodesFor($zoneId), 0, 12)) : [],
            'modifiers' => $zoneId > 0 ? $this->zones->modifiersFor($zoneId) : [],
            'technicians' => $this->zones->activeTechnicians(),
            'zone_technician_ids' => $zoneId > 0 ? $this->zones->technicianIdsFor($zoneId) : [],
            'error' => $this->session->pullFlash('zone_error'),
            'flash' => $this->session->pullFlash('zone_ok'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }
}
