<?php

declare(strict_types=1);

namespace Keepnew\Tests\Catalog;

use Keepnew\Admin\CatalogController;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\ExtraRepository;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Http\Api\CatalogApiController;
use Keepnew\Support\ImageUpload;
use PHPUnit\Framework\TestCase;

/**
 * Description et photo des tailles (fiche service) et description des
 * options : enregistrement admin, conservation, duplication, API du formulaire.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class SizeDescriptionPhotoTest extends TestCase
{
    private Database $db;
    private CatalogRepository $catalog;
    private Session $session;
    private string $storage;
    /** @var list<int> */
    private array $services = [];

    protected function setUp(): void
    {
        $dsn = getenv('KN_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('KN_TEST_DSN non défini : test d\'intégration ignoré.');
        }
        $pdo = new \PDO($dsn, getenv('KN_TEST_USER') ?: 'root', getenv('KN_TEST_PASSWORD') ?: '', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $this->db = new Database($pdo);
        $this->catalog = new CatalogRepository($this->db);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.use_only_cookies', '0');
            ini_set('session.cache_limiter', '');
            @session_start();
        }
        $_SESSION = [];
        $this->session = new Session(false);
        $this->storage = sys_get_temp_dir() . '/kn-size-' . bin2hex(random_bytes(4));
        @mkdir($this->storage, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->services as $id) {
            $this->db->run('DELETE FROM services WHERE id = :id', ['id' => $id]);
        }
        if (isset($this->storage) && is_dir($this->storage)) {
            exec('rm -rf ' . escapeshellarg($this->storage));
        }
    }

    public function testSizeDescriptionAndPhotoAreSavedAndServedToTheForm(): void
    {
        [$serviceId, $variants] = $this->copyOfServiceWithSizes();
        $first = $variants[0];

        $body = $this->formFor($serviceId, $variants);
        $body['sizes']['v' . $first['id']]['description'] = 'Clio, Polo, 208…';
        $body['sizes']['n0'] = ['label' => 'Minibus', 'price' => '200', 'duration' => '180', 'description' => 'Jusqu\'à 9 places'];
        $files = [
            'size_image_v' . $first['id'] => $this->png(),
            'size_image_n0' => $this->png(),
        ];
        $this->controller()->saveService(new Request('POST', '/admin/catalogue/service/' . $serviceId, [], $body, ['id' => $serviceId], [], [], null, $files));
        self::assertNull($this->session->pullFlash('catalog_error'));

        $row = $this->variant((int) $first['id']);
        self::assertSame('Clio, Polo, 208…', $row['description']);
        self::assertNotEmpty($row['image_path']);
        self::assertFileExists($this->storage . '/' . $row['image_path']);
        $new = $this->db->selectOne('SELECT * FROM service_variants WHERE service_id = :s AND label = :l', ['s' => $serviceId, 'l' => 'Minibus']);
        self::assertNotNull($new);
        self::assertSame('Jusqu\'à 9 places', $new['description']);
        self::assertNotEmpty($new['image_path']);

        // Le formulaire client reçoit description et photo.
        $api = json_decode((new CatalogApiController($this->catalog, $this->db))
            ->service(new Request('GET', '/api/services/' . $serviceId, [], [], ['id' => $serviceId]))->body(), true);
        $byLabel = array_column($api['variants'], null, 'label');
        self::assertSame('Clio, Polo, 208…', $byLabel[$first['label']]['description']);
        self::assertSame($row['image_path'], $byLabel[$first['label']]['image_path']);
        self::assertSame('Jusqu\'à 9 places', $byLabel['Minibus']['description']);

        // Enregistrer sans toucher : description et photo restent.
        $body = $this->formFor($serviceId, $this->catalog->serviceVariants($serviceId, false));
        $this->controller()->saveService(new Request('POST', '/', [], $body, ['id' => $serviceId]));
        $again = $this->variant((int) $first['id']);
        self::assertSame('Clio, Polo, 208…', $again['description']);
        self::assertSame($row['image_path'], $again['image_path']);

        // L'ancienne route « variante » (sans champ description) ne l'efface pas.
        $this->catalog->updateVariant((int) $first['id'], $serviceId, [
            'label' => $first['label'], 'price_delta_cents' => (int) $first['price_delta_cents'],
            'duration_delta_min' => (int) $first['duration_delta_min'], 'is_active' => 1, 'is_default' => (bool) $first['is_default'],
        ]);
        self::assertSame('Clio, Polo, 208…', $this->variant((int) $first['id'])['description']);

        // La duplication copie description et photo.
        $copy = $this->catalog->duplicateService($serviceId);
        self::assertNotNull($copy);
        $this->services[] = $copy;
        $copied = $this->db->selectOne('SELECT * FROM service_variants WHERE service_id = :s AND label = :l', ['s' => $copy, 'l' => $first['label']]);
        self::assertSame('Clio, Polo, 208…', $copied['description']);
        self::assertSame($row['image_path'], $copied['image_path']);

        // Vider la description et retirer la photo.
        $body = $this->formFor($serviceId, $this->catalog->serviceVariants($serviceId, false));
        $body['sizes']['v' . $first['id']]['description'] = '';
        $body['sizes']['v' . $first['id']]['remove_image'] = '1';
        $this->controller()->saveService(new Request('POST', '/', [], $body, ['id' => $serviceId]));
        $cleared = $this->variant((int) $first['id']);
        self::assertNull($cleared['description']);
        self::assertNull($cleared['image_path']);
    }

    public function testInvalidSizePhotoIsReportedWithoutLosingTheRest(): void
    {
        [$serviceId, $variants] = $this->copyOfServiceWithSizes();
        $first = $variants[0];
        $tmp = tempnam($this->storage, 'txt');
        file_put_contents($tmp, 'pas une image');
        $body = $this->formFor($serviceId, $variants);
        $body['sizes']['v' . $first['id']]['description'] = 'Texte gardé';
        $files = ['size_image_v' . $first['id'] => ['name' => 'x.png', 'type' => 'image/png', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => 13]];
        $this->controller()->saveService(new Request('POST', '/', [], $body, ['id' => $serviceId], [], [], null, $files));

        self::assertStringContainsString($first['label'], (string) $this->session->pullFlash('catalog_error'));
        self::assertSame('Texte gardé', $this->variant((int) $first['id'])['description']);
        self::assertNull($this->variant((int) $first['id'])['image_path']);
    }

    public function testExtraDescriptionIsServedAndKeptOnTheOptionsPage(): void
    {
        [$serviceId] = $this->copyOfServiceWithSizes();
        $extras = new ExtraRepository($this->db);
        $extraId = (int) $this->db->scalar('SELECT extra_id FROM service_extras se JOIN extras e ON e.id = se.extra_id WHERE se.service_id = :s AND se.is_active = 1 AND e.is_active = 1 LIMIT 1', ['s' => $serviceId]);
        if ($extraId === 0) {
            self::markTestSkipped('Aucune option rattachée à ce service dans la base de test.');
        }
        $before = $extras->find($extraId);
        try {
            $this->db->run('UPDATE extras SET description = :d WHERE id = :id', ['d' => 'Supprime les odeurs', 'id' => $extraId]);
            $api = json_decode((new CatalogApiController($this->catalog, $this->db))
                ->service(new Request('GET', '/', [], [], ['id' => $serviceId]))->body(), true);
            $byId = array_column($api['extras'], null, 'id');
            self::assertSame('Supprime les odeurs', $byId[$extraId]['description']);

            // La page Options affiche le champ (sinon l'enregistrement l'effacerait).
            $html = (new View(dirname(__DIR__, 2) . '/views'))->render('admin/catalog/extras', [
                'csrf' => '', 'extras' => $extras->all(), 'vat_rate_bp' => 2100, 'user_name' => 'Test', 'flash' => null,
            ])->body();
            self::assertStringContainsString('name="description" value="Supprime les odeurs"', $html);
        } finally {
            $this->db->run('UPDATE extras SET description = :d WHERE id = :id', ['d' => $before['description'], 'id' => $extraId]);
        }
    }

    // --- Aides --------------------------------------------------------------------

    private function controller(): CatalogController
    {
        return new CatalogController(
            new View(dirname(__DIR__, 2) . '/views'),
            $this->session,
            new Csrf($this->session),
            $this->catalog,
            new ExtraRepository($this->db),
            new ImageUpload($this->storage),
            $this->db,
        );
    }

    /** @return array{0:int, 1:list<array<string, mixed>>} copie masquée d'un service à tailles, domicile + atelier */
    private function copyOfServiceWithSizes(): array
    {
        $source = (int) $this->db->scalar(
            "SELECT s.id FROM services s
              WHERE (SELECT COUNT(*) FROM service_variants v WHERE v.service_id = s.id AND v.is_active = 1) >= 2
                AND (SELECT COUNT(*) FROM service_delivery_modes m WHERE m.service_id = s.id) = 2
              ORDER BY s.id LIMIT 1",
        );
        self::assertGreaterThan(0, $source, 'Il faut un service à tailles, à domicile et à l\'atelier.');
        $id = $this->catalog->duplicateService($source);
        self::assertNotNull($id);
        $this->services[] = $id;
        // La copie est masquée : on la met en ligne pour que l'API la serve.
        $this->db->run('UPDATE services SET is_active = 1 WHERE id = :id', ['id' => $id]);

        return [$id, $this->catalog->serviceVariants($id, false)];
    }

    /**
     * Formulaire de la fiche tel que le navigateur l'envoie, sans rien changer.
     *
     * @param list<array<string, mixed>> $variants
     * @return array<string, mixed>
     */
    private function formFor(int $serviceId, array $variants): array
    {
        $s = $this->catalog->findService($serviceId);
        $onsite = $this->catalog->serviceMode($serviceId, 'onsite');
        $workshop = $this->catalog->serviceMode($serviceId, 'workshop');
        $tvac = static fn (int $ht): string => number_format(round($ht * 1.21 / 100, 2), 2, ',', '');
        $body = [
            'name' => $s['name'],
            'category_id' => (string) $s['category_id'],
            'mode_onsite' => '1',
            'mode_workshop' => '1',
            'price_onsite' => $tvac((int) $onsite['price_cents']),
            'duration_onsite' => (string) $onsite['active_duration_min'],
            'price_workshop' => $tvac((int) $workshop['price_cents']),
            'duration_workshop' => (string) $workshop['active_duration_min'],
            'booking_mode' => $s['booking_mode'],
            'is_active' => '1',
            'sizes' => [],
        ];
        foreach ($variants as $v) {
            $body['sizes']['v' . $v['id']] = [
                'id' => (string) $v['id'],
                'label' => $v['label'],
                'description' => (string) ($v['description'] ?? ''),
                'price' => $tvac((int) $onsite['price_cents'] + (int) $v['price_delta_cents']),
                'duration' => (string) ((int) $onsite['active_duration_min'] + (int) $v['duration_delta_min']),
            ];
            if ((int) $v['is_default'] === 1) {
                $body['size_default'] = 'v' . $v['id'];
            }
        }

        return $body;
    }

    /** @return array<string, mixed> */
    private function variant(int $id): array
    {
        return $this->db->selectOne('SELECT * FROM service_variants WHERE id = :id', ['id' => $id]);
    }

    /** @return array{name:string, type:string, tmp_name:string, error:int, size:int} */
    private function png(): array
    {
        $img = imagecreatetruecolor(40, 30);
        imagefill($img, 0, 0, imagecolorallocate($img, 30, 60, 90));
        $tmp = tempnam($this->storage, 'png');
        imagepng($img, $tmp);

        return ['name' => 'photo.png', 'type' => 'image/png', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($tmp)];
    }
}
