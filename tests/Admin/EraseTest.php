<?php

declare(strict_types=1);

namespace Keepnew\Tests\Admin;

use Keepnew\Admin\EraseService;
use Keepnew\Admin\FinanceService;
use Keepnew\Brevo\BrevoClient;
use Keepnew\Brevo\BrevoSync;
use Keepnew\Brevo\ContactProfile;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Support\SchemaStatus;
use Keepnew\Tests\Invoice\InvoicingTestCase;

/**
 * Suppression définitive : rien ne reste, sauf les documents numérotés et
 * leur paiement. Chaque test se joue dans une transaction annulée à la fin.
 */
final class EraseTest extends InvoicingTestCase
{
    private EraseService $erase;
    private InvoicePdf $pdf;
    /** @var list<string> appels à la fausse API Brevo */
    private array $calls = [];
    private BrevoSync $brevo;

    protected function setUp(): void
    {
        parent::setUp();
        // Comme en production : de vraies requêtes préparées.
        $this->db->pdo()->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
        $this->pdf = new InvoicePdf($this->db);
        foreach (['brevo.sync_enabled' => '1', 'notifications.test_mode' => '0'] as $k => $v) {
            $this->db->run('INSERT INTO settings (`key`, value) VALUES (:k, :v) ON DUPLICATE KEY UPDATE value = VALUES(value)', ['k' => $k, 'v' => $v]);
        }
        $this->db->run("UPDATE brevo_sync_queue SET status = 'done' WHERE status = 'queued'");
        $client = new BrevoClient('xkeysib-test', function (string $method, string $url): array {
            $this->calls[] = $method . ' ' . substr($url, strlen(BrevoClient::BASE));

            return [404, '{"code":"document_not_found"}'];
        });
        $this->brevo = new BrevoSync($this->db, $client, new ContactProfile($this->db), 'https://booking.test/webhooks/brevo/k');
        $this->erase = new EraseService($this->db, $this->pdf, $this->tours, $this->brevo);
    }

    private function job(int $booking, string $start = '+3 days', string $status = 'scheduled'): int
    {
        return $this->db->insert('jobs', ['booking_id' => $booking, 'mode' => 'onsite', 'status' => $status, 'scheduled_start' => gmdate('Y-m-d 08:00:00', strtotime($start)), 'scheduled_end' => gmdate('Y-m-d 09:30:00', strtotime($start))]);
    }

    private function customerOf(int $booking): int
    {
        return (int) $this->db->scalar('SELECT customer_id FROM bookings WHERE id = :b', ['b' => $booking]);
    }

    private function rows(string $table, string $where, array $p = []): int
    {
        return (int) $this->db->scalar("SELECT COUNT(*) FROM {$table} WHERE {$where}", $p);
    }

    /**
     * Partout où ce texte est encore écrit dans la base.
     *
     * @return list<string> « table.colonne »
     */
    private function traces(string $needle): array
    {
        $out = [];
        foreach ($this->db->select(
            "SELECT c.TABLE_NAME AS t, c.COLUMN_NAME AS c FROM information_schema.COLUMNS c JOIN information_schema.TABLES b ON b.TABLE_SCHEMA = c.TABLE_SCHEMA AND b.TABLE_NAME = c.TABLE_NAME
              WHERE c.TABLE_SCHEMA = DATABASE() AND b.TABLE_TYPE = 'BASE TABLE' AND c.DATA_TYPE IN ('varchar', 'char', 'text', 'mediumtext', 'longtext', 'json')",
        ) as $r) {
            if ($this->db->scalar("SELECT 1 FROM `{$r['t']}` WHERE `{$r['c']}` LIKE :n LIMIT 1", ['n' => '%' . $needle . '%']) !== null) {
                $out[] = $r['t'] . '.' . $r['c'];
            }
        }
        sort($out);

        return $out;
    }

    /** Une prestation avec un peu de tout autour d'elle. */
    private function fullBooking(string $tag, string $method = 'transfer', string $status = 'confirmed'): array
    {
        $email = "client-{$tag}@example.test";
        $b = $this->booking(9000, $method, ['email' => $email, 'status' => $status]);
        $c = $this->customerOf($b);
        $this->db->run('UPDATE customers SET last_name = :t WHERE id = :c', ['t' => $tag, 'c' => $c]);
        $j = $this->job($b);
        $cart = $this->db->insert('carts', ['token' => bin2hex(random_bytes(20)), 'email' => $email, 'customer_id' => $c, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400)]);
        $this->db->run('UPDATE bookings SET source_cart_id = :k, notes = :n WHERE id = :b', ['k' => $cart, 'n' => "note {$tag}", 'b' => $b]);
        $this->db->insert('booking_photos', ['booking_id' => $b, 'job_id' => $j, 'kind' => 'before', 'file_path' => "bookings/{$tag}.jpg"]);
        $this->db->insert('notifications_log', ['booking_id' => $b, 'event_key' => 'booking_confirmed', 'channel' => 'email', 'recipient' => $email, 'status' => 'sent']);
        $this->db->insert('notifications_log', ['booking_id' => $b, 'event_key' => 'reminder', 'channel' => 'email', 'recipient' => $email, 'status' => 'queued', 'scheduled_at' => gmdate('Y-m-d H:i:s', time() + 86400)]);
        $this->db->insert('short_links', ['code' => substr($tag, 0, 8) . random_int(10, 99), 'kind' => 'manage', 'booking_id' => $b]);
        $this->db->insert('consents', ['customer_id' => $c, 'booking_id' => $b, 'consent_type' => 'terms', 'granted' => 1]);
        $this->db->insert('customer_notes', ['customer_id' => $c, 'body' => "fiche {$tag}"]);
        foreach (['booking' => $b, 'job' => $j, 'customer' => $c] as $type => $id) {
            $this->db->insert('audit_log', ['action' => 'test', 'entity_type' => $type, 'entity_id' => $id, 'new_values' => json_encode(['who' => $tag])]);
        }

        return ['b' => $b, 'c' => $c, 'j' => $j, 'email' => $email, 'cart' => $cart];
    }

    public function testBookingLeavesNothing(): void
    {
        $tag = 'x' . bin2hex(random_bytes(5));
        $x = $this->fullBooking($tag);
        $card = $this->erase->bookingCard($x['b']);
        self::assertNull($card['block']);
        self::assertStringStartsWith('Supprimer la prestation de Zoé', $card['title']);
        self::assertSame(['with_customer'], array_column($card['checks'], 0), 'rien d\'autre à son nom : la fiche peut partir aussi');

        $promo = $this->db->insert('coupons', ['code' => strtoupper($tag), 'discount_type' => 'percent', 'discount_value' => 10, 'redeemed_count' => 1]);
        $this->db->insert('coupon_redemptions', ['coupon_id' => $promo, 'booking_id' => $x['b'], 'customer_id' => $x['c'], 'email' => $x['email'], 'discount_cents' => 900]);

        $this->erase->eraseBooking($x['b']);

        self::assertSame(0, (int) $this->db->scalar('SELECT redeemed_count FROM coupons WHERE id = :p', ['p' => $promo]), 'le code promo redevient disponible');
        foreach (['bookings' => 'id', 'jobs' => 'booking_id', 'booking_items' => 'booking_id', 'booking_photos' => 'booking_id', 'payments' => 'booking_id', 'notifications_log' => 'booking_id', 'short_links' => 'booking_id', 'consents' => 'booking_id'] as $t => $col) {
            self::assertSame(0, $this->rows($t, "{$col} = :b", ['b' => $x['b']]), $t);
        }
        self::assertSame(0, $this->rows('carts', 'id = :k', ['k' => $x['cart']]));
        self::assertSame(0, $this->rows('audit_log', "(entity_type = 'booking' AND entity_id = :b) OR (entity_type = 'job' AND entity_id = :j)", ['b' => $x['b'], 'j' => $x['j']]));
        self::assertSame(1, $this->rows('customers', 'id = :c AND anonymized_at IS NULL', ['c' => $x['c']]), 'la fiche client reste');
        self::assertNull($this->erase->bookingCard($x['b']));
    }

    public function testCustomerLeavesNoTraceAnywhere(): void
    {
        $tag = 'y' . bin2hex(random_bytes(5));
        $x = $this->fullBooking($tag);
        $r = $this->db->insert('requests', ['customer_id' => $x['c'], 'kind' => 'quote', 'title' => "Terrasse {$tag}", 'status' => 'quote_sent']);
        $q = $this->db->insert('quotes', ['request_id' => $r, 'number' => 'DEV-' . $tag, 'token' => bin2hex(random_bytes(24)), 'status' => 'sent', 'sent_at' => gmdate('Y-m-d H:i:s')]);
        $this->db->insert('quote_lines', ['quote_id' => $q, 'label' => $tag]);
        $this->db->insert('request_events', ['request_id' => $r, 'kind' => 'received', 'note' => $tag]);
        $this->brevo->enqueueContact($x['c']);
        // Kilomètres corrigés vers chez ce client, et vers chez un autre.
        $travel = SchemaStatus::hasColumn($this->db, 'travel_fixes', 'from_key');
        if ($travel) {
            $tech = (int) ($this->db->scalar('SELECT MIN(id) FROM technicians') ?? 0) ?: $this->db->insert('technicians', ['first_name' => 'Karim', 'last_name' => 'Test']);
            $home = $this->db->insert('addresses', ['customer_id' => $x['c'], 'street' => 'Rue ' . $tag, 'postal_code' => '4000', 'city' => 'Liège']);
            foreach ([['home', 'a' . $home], ['a' . $home, 'a999999999'], ['a999999999', 'home']] as [$from, $to]) {
                $this->db->insert('travel_fixes', ['technician_id' => $tech, 'work_date' => '2031-03-04', 'from_key' => $from, 'to_key' => $to, 'km' => 12.5, 'updated_at' => '2031-03-05 08:00:00']);
            }
        }
        // E-mail de bienvenue (Réglages → Lancement), rattaché au client.
        $this->db->insert('launch_recipients', ['customer_id' => $x['c'], 'status' => 'sent', 'detail' => $tag]);
        $this->db->insert('notifications_log', ['customer_id' => $x['c'], 'event_key' => 'launch_booking', 'channel' => 'email', 'recipient' => 'autre@exemple.be', 'error' => $tag, 'status' => 'sent']);
        self::assertNotSame([], $this->traces($tag));

        $card = $this->erase->customerCard($x['c']);
        self::assertNull($card['block']);
        self::assertStringStartsWith('1 prestation, dont 1 à venir', $card['points'][0]);
        self::assertContains('1 demande, devis compris', $card['points']);
        self::assertContains('Son contact dans Brevo', $card['points']);
        self::assertStringContainsString('annulez d\'abord le rendez-vous du', implode(' ', $card['notes']));

        $this->erase->eraseCustomer($x['c']);

        self::assertSame(['brevo_sync_queue.email'], $this->traces($tag), 'seul reste l\'ordre d\'effacer le contact chez Brevo');
        self::assertSame(0, $this->rows('customers', 'id = :c', ['c' => $x['c']]));

        // Contact absent de Brevo (404) : c'est fait, et l'adresse quitte la file.
        $this->brevo->process();
        self::assertSame(['DELETE /contacts/' . rawurlencode($x['email'])], $this->calls);
        self::assertSame([], $this->traces($tag));
        if ($travel) {
            self::assertSame(['a999999999'], array_column($this->db->select("SELECT from_key FROM travel_fixes WHERE work_date = '2031-03-04'"), 'from_key'), 'seuls ses trajets partent');
        }
    }

    public function testBrevoContactStaysWhenAnotherCustomerHasTheSameAddress(): void
    {
        $x = $this->fullBooking('z' . bin2hex(random_bytes(5)));
        $twin = $this->db->insert('customers', ['type' => 'b2c', 'first_name' => 'Léo', 'email' => $x['email']]);
        (new \Keepnew\Customer\CustomerDirectory($this->db))->keepApart([$x['c'], $twin], null);
        $this->erase->eraseCustomer($x['c']);
        self::assertSame(0, $this->rows('brevo_sync_queue', "kind = 'delete' AND email = :e", ['e' => $x['email']]));
        self::assertSame(0, $this->rows('customer_distinct', 'customer_a_id = :a OR customer_b_id = :b', ['a' => $x['c'], 'b' => $x['c']]), '« Laisser séparées » part avec la fiche');
    }

    public function testTicketAndPaymentStay(): void
    {
        $tag = 'w' . bin2hex(random_bytes(5));
        $x = $this->fullBooking($tag, 'cash', 'completed');
        $this->db->run("UPDATE jobs SET status = 'completed' WHERE id = :j", ['j' => $x['j']]);
        $this->dispatcher->settle($x['b']);
        $i = $this->db->selectOne('SELECT * FROM invoices WHERE booking_id = :b', ['b' => $x['b']]);
        self::assertSame('simplified', $i['invoice_type']);
        $before = $this->pdf->data((int) $i['id']);

        $card = $this->erase->bookingCard($x['b']);
        self::assertSame('Le ticket ' . $i['number'] . ' reste dans Finances', $card['locks'][0][0]);
        $this->erase->eraseCustomer($x['c']);

        // Le PDF dit la même chose qu'avant.
        $after = $this->pdf->data((int) $i['id']);
        foreach (['customer_name', 'customer_contact', 'address_lines', 'vat', 'service_date', 'reference', 'paid', 'lines'] as $k) {
            self::assertEquals($before[$k], $after[$k], $k);
        }
        self::assertNotSame('', $after['reference']);
        self::assertSame(1, $this->rows('payments', "invoice_id = :i AND booking_id IS NULL AND status = 'paid' AND method = 'cash'", ['i' => (int) $i['id']]));
        $row = (new FinanceService($this->db))->invoices((string) $i['number'], 'toutes', 10, 0)['rows'][0];
        self::assertSame(['paid', 'cash', null, 1], [$row['pay_state'], $row['paid_method'], $row['customer_id'], (int) $row['alone']]);

        // Du client, il ne reste que ce qui est imprimé sur le ticket.
        self::assertSame(['invoices.bill_name'], array_values(array_diff($this->traces($tag), ['brevo_sync_queue.email'])));
        self::assertTrue(EraseService::isErased((string) $this->db->scalar('SELECT email FROM customers WHERE id = :c', ['c' => $x['c']])));
        self::assertNull($this->erase->customerCard($x['c']));

        // Émis par erreur : une note de crédit reste possible, avec les mêmes mentions.
        $nc = (new InvoiceService($this->db))->creditNote((int) $i['id'], 'Émise par erreur');
        self::assertSame($after['reference'], $this->pdf->data((int) $nc['id'])['reference']);
    }

    public function testMoneyWithoutDocumentBlocks(): void
    {
        $x = $this->fullBooking('v' . bin2hex(random_bytes(5)), 'cash');
        $card = $this->erase->bookingCard($x['b']);
        self::assertStringEndsWith('notés reçus en cash, sans ticket ni facture', $card['block']['title']);
        self::assertSame((string) $x['j'], $card['block']['fix']);
        self::assertNotNull($this->erase->customerCard($x['c'])['block']);
        try {
            $this->erase->eraseBooking($x['b']);
            self::fail('la suppression doit être refusée');
        } catch (\DomainException) {
            self::assertSame(1, $this->rows('bookings', 'id = :b', ['b' => $x['b']]));
        }
        // Le paiement est corrigé : plus rien ne retient la prestation.
        $this->db->run("UPDATE payments SET status = 'pending', paid_at = NULL WHERE booking_id = :b", ['b' => $x['b']]);
        $this->erase->eraseBooking($x['b']);
        self::assertSame(0, $this->rows('bookings', 'id = :b', ['b' => $x['b']]));
    }

    public function testDraftInvoiceGoesAway(): void
    {
        $x = $this->fullBooking('u' . bin2hex(random_bytes(5)), 'transfer', 'completed');
        $draft = (new InvoiceService($this->db))->draftFromBooking($x['b']);
        $this->erase->eraseBooking($x['b']);
        self::assertSame(0, $this->rows('invoices', 'id = :i', ['i' => (int) $draft['id']]));
        self::assertSame(0, $this->rows('invoice_lines', 'invoice_id = :i', ['i' => (int) $draft['id']]));
    }

    public function testOriginRequestGoesBackOrAway(): void
    {
        foreach ([false, true] as $with) {
            $x = $this->fullBooking('t' . bin2hex(random_bytes(5)));
            $r = $this->db->insert('requests', ['customer_id' => $x['c'], 'kind' => 'quote', 'title' => 'Terrasse', 'status' => 'scheduled', 'booking_id' => $x['b']]);
            self::assertSame(['with_request', 'with_customer'], array_column($this->erase->bookingCard($x['b'])['checks'], 0));
            $this->erase->eraseBooking($x['b'], [], $with);
            $row = $this->db->selectOne('SELECT status, booking_id FROM requests WHERE id = :r', ['r' => $r]);
            self::assertSame($with ? null : ['status' => 'to_schedule', 'booking_id' => null], $row);
        }
    }

    public function testRugsHeldBlockThenOrderLeavesNothing(): void
    {
        $o = $this->newOrder();
        $this->db->run("UPDATE rugs SET status = 'atelier' WHERE order_id = :o", ['o' => $o]);
        $c = (int) $this->db->scalar('SELECT customer_id FROM rug_orders WHERE id = :o', ['o' => $o]);
        self::assertSame('1 tapis est encore chez vous', $this->erase->rugCard($o)['block']['title']);
        self::assertSame('1 tapis est encore chez vous', $this->erase->customerCard($c)['block']['title']);
        try {
            $this->erase->eraseRugOrder($o);
            self::fail('un tapis chez nous doit bloquer');
        } catch (\DomainException) {
        }
        $this->db->run("UPDATE rugs SET status = 'to_collect' WHERE order_id = :o", ['o' => $o]);
        self::assertNull($this->erase->rugCard($o)['block']);
        $this->erase->eraseRugOrder($o);
        foreach (['rugs' => 'order_id', 'rug_events' => 'order_id', 'rug_tour_stops' => 'order_id', 'notifications_log' => 'rug_order_id', 'rug_orders' => 'id'] as $t => $col) {
            self::assertSame(0, $this->rows($t, "{$col} = :o", ['o' => $o]), $t);
        }
    }

    public function testErasedDateOfASeriesDoesNotComeBack(): void
    {
        $x = $this->fullBooking('s' . bin2hex(random_bytes(5)));
        $s = $this->db->insert('booking_series', ['customer_id' => $x['c'], 'status' => 'active', 'every_n' => 1, 'every_unit' => 'month', 'month_mode' => 'nth', 'anchor_date' => '2031-01-14', 'arrival_time' => '09:00', 'end_mode' => 'endless', 'template' => '{}']);
        $ids = [];
        foreach (['2031-01-14', '2031-02-11', '2031-03-11'] as $d) {
            $b = $ids[] = $this->booking(9000, 'transfer', ['status' => 'confirmed']);
            $this->db->run('UPDATE bookings SET customer_id = :c, series_id = :s, series_date = :d WHERE id = :b', ['c' => $x['c'], 's' => $s, 'd' => $d, 'b' => $b]);
            $this->job($b, $d);
        }
        self::assertSame([$ids[1], $ids[2]], $this->erase->followingOf($ids[0]));
        self::assertSame(2, $this->erase->bookingCard($ids[0])['following']);

        $this->erase->eraseBooking($ids[2]);
        self::assertSame('2031-03-11', $this->db->scalar('SELECT dates_until FROM booking_series WHERE id = :s', ['s' => $s]));

        $this->erase->eraseBooking($ids[0], $this->erase->followingOf($ids[0]));
        self::assertSame(0, $this->rows('booking_series', 'id = :s', ['s' => $s]), 'plus aucune date : la série disparaît');
    }
}
