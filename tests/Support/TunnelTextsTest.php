<?php

declare(strict_types=1);

namespace Keepnew\Tests\Support;

use Keepnew\Support\TunnelTexts;
use PHPUnit\Framework\TestCase;

final class TunnelTextsTest extends TestCase
{
    public function testOnlyRealChangesAreStored(): void
    {
        $saved = TunnelTexts::overrides([
            'where' => ['title' => TunnelTexts::DEFAULTS['where']['title'], 'subtitle' => '  '],
            'done' => ['message_prefix' => 'Votre demande', 'message_suffix' => 'est enregistrée !'],
            'slot' => ['workshop_slot_prefix' => 'Dépose'],
            'inconnu' => ['x' => 'y'],
        ]);

        // Texte inchangé (aux espaces près), vide ou inconnu : rien n'est stocké.
        self::assertSame([
            'done' => ['message_suffix' => ' est enregistrée !'],
            'slot' => ['workshop_slot_prefix' => 'Dépose '],
        ], $saved);
    }

    public function testEveryDefaultHasAStepAndAKey(): void
    {
        foreach (TunnelTexts::DEFAULTS as $step => $keys) {
            self::assertIsArray($keys, $step);
            foreach ($keys as $key => $text) {
                self::assertIsString($text, "$step.$key");
            }
        }
        self::assertSame('Bonjour ! Où pouvons-nous intervenir ?', TunnelTexts::DEFAULTS['where']['title']);
    }

    public function testOldDefaultsStoredByTheOldEditorAreIgnored(): void
    {
        $texts = TunnelTexts::merge([
            'cart' => ['title' => 'Votre devis '],
            'where' => ['title' => 'Où souhaitez-vous être nettoyé ?'],
            'recap' => ['title' => 'Mon récapitulatif'],
        ]);

        self::assertSame('Votre panier', $texts['cart']['title']);
        self::assertSame(TunnelTexts::DEFAULTS['where']['title'], $texts['where']['title']);
        self::assertSame('Mon récapitulatif', $texts['recap']['title']); // vrai choix de l'équipe : gardé
    }

    public function testEveryRetiredTextPointsToAnExistingDifferentDefault(): void
    {
        foreach (TunnelTexts::RETIRED as $step => $keys) {
            foreach ($keys as $key => $olds) {
                self::assertArrayHasKey($key, TunnelTexts::DEFAULTS[$step] ?? [], "$step.$key");
                self::assertNotContains(trim(TunnelTexts::DEFAULTS[$step][$key]), $olds, "$step.$key");
            }
        }
    }
}
