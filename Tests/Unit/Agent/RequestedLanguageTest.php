<?php

declare(strict_types=1);

/*
 * This file is part of the "AI Foundation for TYPO3" (ns_t3af) extension.
 *
 * (c) T3Planet / NITSAN Technologies <support@t3planet.de>
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License, either version 2 of the
 * License, or (at your option) any later version.
 *
 * For the full copyright and license information, please read the LICENSE
 * file that was distributed with this source code.
 */

namespace NITSAN\NsT3AF\Tests\Unit\Agent;

use NITSAN\NsT3AF\Agent\Service\RequestedLanguage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class RequestedLanguageTest extends TestCase
{
    private const SITE = [['id' => 0, 'title' => 'English'], ['id' => 1, 'title' => 'German']];

    /** @var list<array{id: int, title: string, locale: string, iso: string}> */
    private const REGION_SITE = [
        ['id' => 0, 'title' => 'DE', 'locale' => 'de-DE', 'iso' => 'de'],
        ['id' => 1, 'title' => 'UK', 'locale' => 'en-GB', 'iso' => 'en'],
        ['id' => 2, 'title' => 'US', 'locale' => 'en-US', 'iso' => 'en'],
        ['id' => 3, 'title' => 'FR', 'locale' => 'fr-FR', 'iso' => 'fr'],
        ['id' => 4, 'title' => 'AT', 'locale' => 'de-AT', 'iso' => 'de'],
        ['id' => 5, 'title' => 'EN', 'locale' => 'en', 'iso' => 'en'],
    ];

    /**
     * @return iterable<string, array{string, ?string, list<array<string, mixed>>|null}>
     */
    public static function requests(): iterable
    {
        yield 'japanese' => ['Save a glossary term: "TYPO3" stays "TYPO3" in Japanese', 'Japanese', null];
        yield 'klingon' => ['Save the glossary term Page as Qo\'noS in Klingon', 'Klingon', null];
        yield 'french' => ['Translate this page into French', 'French', null];
        yield 'german name' => ['Übersetze diese Seite ins Japanische', 'Japanese', null];
        yield 'german' => ['Translate this page into German', null, null];
        yield 'deutsch' => ['Übersetze diese Seite auf Deutsch', null, null];
        yield 'term in quotes' => ['Save the glossary term "French fries" as "Pommes" in German', null, null];
        yield 'site language beside other' => ['Translate the French page into German', null, null];
        yield 'site language and a missing one' => ['Queue this page for translation into German and Spanish.', 'Spanish', null];
        yield 'missing then site language' => ['Queue this page for translation into Spanish und Deutsch', 'Spanish', null];
        yield 'two missing' => ['Queue this page for translation into French and Spanish.', 'French', null];
        yield 'spanish only' => ['Queue this page for translation into Spanish only.', 'Spanish', null];
        yield 'no language' => ['Translate this page', null, null];
        yield 'english on region titles' => ['Translate the whole blog in english', null, self::REGION_SITE];
        yield 'german on region titles' => ['Translate this page into German', null, self::REGION_SITE];
        yield 'japanese on region titles' => ['Translate this page into Japanese', 'Japanese', self::REGION_SITE];
        yield 'english on EN title only' => ['Translate the whole blog in english', null, [['id' => 5, 'title' => 'EN']]];
    }

    /**
     * @param list<array<string, mixed>>|null $site
     */
    #[Test]
    #[DataProvider('requests')]
    public function namesTheMissingLanguageOnly(string $request, ?string $expected, ?array $site): void
    {
        self::assertSame($expected, RequestedLanguage::unavailable($request, $site ?? self::SITE));
    }

    #[Test]
    public function aButtonLabelIsUnavailableOnlyForALanguageTheSiteLacks(): void
    {
        self::assertTrue(RequestedLanguage::isUnavailableName('Spanish', self::SITE));
        self::assertTrue(RequestedLanguage::isUnavailableName('Französisch', self::SITE));
        self::assertFalse(RequestedLanguage::isUnavailableName('German', self::SITE));
        self::assertFalse(RequestedLanguage::isUnavailableName('Page 2', self::SITE));
        self::assertFalse(RequestedLanguage::isUnavailableName('Spanish', []));
        self::assertFalse(RequestedLanguage::isUnavailableName('English', self::REGION_SITE));
        self::assertFalse(RequestedLanguage::isUnavailableName('EN', self::REGION_SITE));
        self::assertTrue(RequestedLanguage::isUnavailableName('Japanese', self::REGION_SITE));
        self::assertTrue(RequestedLanguage::siteHas('English', self::REGION_SITE));
        self::assertFalse(RequestedLanguage::languageHas(self::REGION_SITE[1], 'Ukrainian'));
        self::assertTrue(RequestedLanguage::languageHas(
            ['id' => 1, 'title' => 'UK', 'navigationTitle' => 'English UK'],
            'English',
        ));
        self::assertFalse(RequestedLanguage::titleInRequest('Translate the blog at once into English', 'AT'));
        self::assertSame(
            ['UK', 'US', 'EN'],
            array_column(RequestedLanguage::selected('Translate the whole blog in english', self::REGION_SITE), 'title'),
        );
        self::assertSame(
            ['UK'],
            array_column(RequestedLanguage::selected("Translate the whole blog in english\nUK", self::REGION_SITE), 'title'),
        );
        self::assertSame(
            ['DE', 'AT'],
            array_column(RequestedLanguage::selected('Translate this page into German', self::REGION_SITE), 'title'),
        );
        self::assertSame([], RequestedLanguage::selected('Translate this page into Japanese', self::REGION_SITE));
    }

    #[Test]
    public function aQueueRequestTurnedIntoARemovalStillGetsTheLanguageCheck(): void
    {
        self::assertTrue(RequestedLanguage::isQueueAddRequestForRemoval('t3ai_mass_translation_queue_remove', 'Queue this page for translation into Spanish only.'));
        self::assertFalse(RequestedLanguage::isQueueAddRequestForRemoval('t3ai_mass_translation_queue_remove', 'Remove page 2 from the translation queue'));
        self::assertFalse(RequestedLanguage::isQueueAddRequestForRemoval('t3ai_mass_translation_queue_add', 'Queue this page for translation into Spanish'));
    }

    #[Test]
    public function withoutSiteLanguagesNothingIsRefused(): void
    {
        self::assertNull(RequestedLanguage::unavailable('Translate into Japanese', []));
    }

    #[Test]
    public function onlyLanguageToolsAreChecked(): void
    {
        self::assertTrue(RequestedLanguage::isLanguageTool('t3ai_translate_page'));
        self::assertFalse(RequestedLanguage::isLanguageTool('write_table'));
    }

    #[Test]
    public function namedInReturnsTheLanguageTheEditorWrote(): void
    {
        self::assertSame('German', RequestedLanguage::namedIn('Create a simplified text version in German'));
        self::assertSame('German', RequestedLanguage::namedIn('Vereinfachten Text auf Deutsch schreiben'));
        self::assertSame('', RequestedLanguage::namedIn('Create a simplified text version'));
        self::assertSame('', RequestedLanguage::namedIn('Save the glossary term "French fries" as "Pommes"'));
    }
}
