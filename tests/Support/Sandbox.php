<?php

declare(strict_types=1);

namespace Keepnew\Tests\Support;

use Keepnew\Core\Database;

/**
 * Base de test avec sa propre équipe, ses prestations et son atelier.
 *
 * Le test ne dépend d'aucune donnée déjà en base (démo, base neuve de la CI) et
 * ne laisse rien derrière lui. À appeler : sandbox() au début, closeSandbox()
 * dans tearDown().
 *
 * L'équipe, du lundi au vendredi :
 *  - karim : route 8-17, compétence « sièges » ;
 *  - lucas : route 8:30-17:30, compétence « sièges » ;
 *  - sofia : atelier 8-17, compétence « sièges » ;
 *  - elena, nadia : route 8-17, sans la compétence ;
 *  - ancien : n'est plus actif.
 */
trait Sandbox
{
    private ?SandboxPdo $sandboxPdo = null;

    /** @var array<string, int> prénom => id du technicien */
    private array $tech = [];

    /** @var array<string, int> prénom => id du compte (karim, lucas, elena) */
    private array $user = [];

    /** Prestation à domicile, 1 h 30, sans compétence. */
    private int $sofa = 0;

    /** Prestation à domicile ou à l'atelier, 1 h 30, compétence « sièges ». */
    private int $seats = 0;

    private int $location = 0;
    private int $bay = 0;

    private function sandbox(): Database
    {
        $dsn = getenv('KN_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('KN_TEST_DSN non défini : test d\'intégration ignoré.');
        }
        try {
            $this->sandboxPdo = new SandboxPdo($dsn, getenv('KN_TEST_USER') ?: 'root', getenv('KN_TEST_PASSWORD') ?: '', [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
        } catch (\PDOException $e) {
            self::markTestSkipped('Base indisponible : ' . $e->getMessage());
        }
        $this->sandboxPdo->open();
        $db = new Database($this->sandboxPdo);
        $this->seedSandbox($db);

        return $db;
    }

    private function closeSandbox(): void
    {
        $this->sandboxPdo?->close();
        $this->sandboxPdo = null;
    }

    private function seedSandbox(Database $db): void
    {
        // Seuls l'équipe et l'atelier du test comptent.
        $db->run('UPDATE technicians SET is_active = 0');
        $db->run('UPDATE locations SET is_active = 0');
        $key = 'test-' . bin2hex(random_bytes(4));

        $skill = $db->insert('skills', ['code' => $key, 'label' => 'Sièges']);
        $this->location = $db->insert('locations', ['name' => 'Atelier Visé', 'slug' => $key, 'postal_code' => '4600', 'city' => 'Visé', 'lat' => 50.738, 'lng' => 5.7007]);
        $this->bay = $db->insert('workshop_bays', ['location_id' => $this->location, 'name' => 'Poste 1']);
        $db->insert('workshop_bays', ['location_id' => $this->location, 'name' => 'Poste 2']);

        foreach ([
            'karim' => ['08:00', '17:00', 'onsite', true], 'lucas' => ['08:30', '17:30', 'onsite', true],
            'sofia' => ['08:00', '17:00', 'workshop', true], 'elena' => ['08:00', '17:00', 'onsite', false],
            'nadia' => ['08:00', '17:00', 'onsite', false], 'ancien' => ['08:00', '17:00', 'onsite', false],
        ] as $name => [$from, $to, $mode, $skilled]) {
            $first = ucfirst($name);
            if (in_array($name, ['karim', 'lucas', 'elena'], true)) {
                $this->user[$name] = $db->insert('users', ['email' => $name . '-' . $key . '@example.test', 'password_hash' => '-', 'first_name' => $first, 'last_name' => 'Test', 'role' => 'technician']);
            }
            $id = $this->tech[$name] = $db->insert('technicians', [
                'user_id' => $this->user[$name] ?? null, 'first_name' => $first, 'last_name' => 'Test', 'is_active' => $name === 'ancien' ? 0 : 1,
            ]);
            for ($day = 1; $day <= 5; $day++) {
                $db->insert('technician_availability', ['technician_id' => $id, 'weekday' => $day, 'start_time' => $from, 'end_time' => $to, 'mode' => $mode]);
            }
            if ($skilled) {
                $db->insert('technician_skills', ['technician_id' => $id, 'skill_id' => $skill]);
            }
        }

        $category = $db->insert('service_categories', ['name' => 'Test', 'slug' => $key]);
        foreach (['sofa' => ['onsite'], 'seats' => ['onsite', 'workshop']] as $prop => $modes) {
            $this->{$prop} = $db->insert('services', ['category_id' => $category, 'name' => 'Prestation ' . $prop, 'slug' => $key . '-' . $prop, 'base_price_cents' => 11000, 'base_duration_min' => 90]);
            foreach ($modes as $mode) {
                $db->insert('service_delivery_modes', ['service_id' => $this->{$prop}, 'mode' => $mode, 'price_cents' => 11000, 'active_duration_min' => 90, 'occupancy_duration_min' => 90]);
            }
        }
        $db->insert('service_skills', ['service_id' => $this->seats, 'skill_id' => $skill]);
    }
}
