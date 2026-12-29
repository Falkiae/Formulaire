<?php

declare(strict_types=1);

namespace Keepnew\Tests\Tech;

use Keepnew\Tech\EndDocument;
use Keepnew\Tech\TechController;
use Keepnew\Tech\Ui;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Ticket ou facture à la fin d'une prestation : la règle, et ce qui manque. */
final class EndDocumentTest extends TestCase
{
    private const EMPTY = [
        'wants_invoice' => '', 'bill_kind' => 'particulier', 'bill_company' => '', 'bill_vat' => '', 'bill_first' => '', 'bill_last' => '',
        'bill_street' => '', 'bill_number' => '', 'bill_postal' => '', 'bill_city' => '', 'bill_email' => '', 'client_email' => '', 'no_email' => '',
    ];
    private const ADDRESS = ['bill_street' => 'Rue Haute', 'bill_number' => '3', 'bill_postal' => '4600', 'bill_city' => 'Visé'];

    /** @return array<string, array{int, string, string, bool, bool}> */
    public static function documents(): array
    {
        return [
            'particulier sous 250 €' => [24999, 'qr', '', false, false],
            'pile 250 €' => [25000, 'qr', '', false, true],
            'facture demandée' => [9000, 'cash', '1', false, true],
            'sur facture' => [9000, 'invoice', '', false, true],
            'client entreprise' => [9000, 'transfer', '', true, true],
        ];
    }

    #[DataProvider('documents')]
    public function testTicketOrInvoice(int $total, string $method, string $wants, bool $company, bool $full): void
    {
        self::assertSame($full, EndDocument::isFull(['wants_invoice' => $wants] + self::EMPTY, ['threshold' => 25000, 'is_company' => $company], $total, $method));
    }

    public function testSomeServicesAlwaysGiveAnInvoice(): void
    {
        $view = ['threshold' => 25000, 'is_company' => false];
        self::assertTrue(EndDocument::isFull(self::EMPTY, $view + ['always' => 'Nettoyage de terrasse'], 9000, 'cash'));
        self::assertFalse(EndDocument::isFull(self::EMPTY, $view + ['always' => null], 9000, 'cash'));
    }

    public function testTicketNeedsAnEmailOrAnExplicitNo(): void
    {
        self::assertNull(EndDocument::missing(self::EMPTY, ['email' => 'a@example.test'], false));
        self::assertNotNull(EndDocument::missing(self::EMPTY, ['email' => ''], false));
        self::assertNotNull(EndDocument::missing(['client_email' => 'pas un mail'] + self::EMPTY, ['email' => ''], false));
        self::assertNull(EndDocument::missing(['client_email' => 'b@example.test'] + self::EMPTY, ['email' => ''], false));
        self::assertNull(EndDocument::missing(['no_email' => '1'] + self::EMPTY, ['email' => ''], false));
    }

    public function testInvoiceNeedsNameAndFullAddress(): void
    {
        $view = ['email' => ''];
        $person = ['bill_last' => 'Exemple'] + self::ADDRESS + self::EMPTY;
        self::assertNull(EndDocument::missing($person, $view, true));
        self::assertStringContainsString('le numéro', (string) EndDocument::missing(['bill_number' => ''] + $person, $view, true));
        self::assertStringContainsString('nom', (string) EndDocument::missing(['bill_last' => ''] + $person, $view, true));

        $company = ['bill_kind' => 'entreprise', 'bill_company' => 'Exemple SRL', 'bill_vat' => 'BE 0417.497.106'] + self::ADDRESS + self::EMPTY;
        self::assertNull(EndDocument::missing($company, $view, true));
        self::assertStringContainsString('TVA', (string) EndDocument::missing(['bill_vat' => ''] + $company, $view, true));
        self::assertStringContainsString('invalide', (string) EndDocument::missing(['bill_vat' => 'BE 0417.497.107'] + $company, $view, true));
    }

    public function testEmailIsMasked(): void
    {
        self::assertSame('f•••@example.test', EndDocument::mask('fabien@example.test'));
        self::assertSame('', EndDocument::mask(''));
    }

    public function testCurrentStopIsTheRunningOneThenTheNextOne(): void
    {
        $s = static fn (string $type, string $status, bool $locked = false): array => ['type' => $type, 'status' => $status, 'locked' => $locked];
        $list = [$s('dom', 'completed'), $s('tap', 'planned', true), $s('atl', 'scheduled'), $s('dom', 'in_progress')];
        self::assertSame($list[3], TechController::currentStop($list));
        self::assertSame($list[2], TechController::currentStop(array_slice($list, 0, 3)));
        self::assertNull(TechController::currentStop([$list[0]]));
    }

    public function testAmountsAreShort(): void
    {
        self::assertSame('110 €', str_replace("\u{00A0}", ' ', Ui::eur(11000)));
        self::assertSame('111,10 €', str_replace("\u{00A0}", ' ', Ui::eur(11110)));
    }
}
