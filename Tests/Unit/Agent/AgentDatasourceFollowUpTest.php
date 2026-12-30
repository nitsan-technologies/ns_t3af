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

use NITSAN\NsT3AF\Agent\Service\AgentToolTurnProcessor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Follow-ups on a named data source: sync by name, deactivate, rename.
 */
final class AgentDatasourceFollowUpTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private const SOURCES = [
        ['uid' => 3, 'name' => 'QA Retest Source', 'type' => 'web_pages'],
        ['uid' => 4, 'name' => 'QA Gap Renamed', 'type' => 'text'],
    ];

    #[Test]
    public function aQuotedNameThatAppearsTwiceIsOneSource(): void
    {
        $message = "Sync the data source 'QA Retest Source' now.";

        // The turn joins the user message and the request query, so the name is in the text twice.
        $decision = AgentToolTurnProcessor::namedSyncDecision($message . ' ' . $message, self::SOURCES, 'one', 0);

        self::assertSame('use', $decision['action']);
        self::assertSame(3, $decision['dataId']);
        self::assertSame([], $decision['options']);
    }

    #[Test]
    public function twoSourcesWithTheSameNameAreStillAQuestion(): void
    {
        $sources = [
            ['uid' => 3, 'name' => 'Shop', 'type' => 'web_pages'],
            ['uid' => 9, 'name' => 'Shop', 'type' => 'text'],
        ];

        $decision = AgentToolTurnProcessor::namedSyncDecision("Sync the data source 'Shop'.", $sources, 'one', 0);

        self::assertSame('ask', $decision['action']);
        self::assertCount(2, $decision['options']);
    }

    #[Test]
    public function deactivatingASourceIsAUsageChange(): void
    {
        foreach ([
            'Deactivate the data source with uid 3.',
            "Switch off the data source called 'QA Retest Source'.",
            'Disable the data source 3',
            'Turn off the datasource QA Retest Source',
            'Deaktiviere die Datenquelle 3',
        ] as $message) {
            self::assertTrue(AgentToolTurnProcessor::asksToChangeDatasourceUsage($message), $message);
            $plan = AgentToolTurnProcessor::directToolRequest($message);
            self::assertSame('t3cs_save_datasource', $plan['tool'] ?? '', $message);
            self::assertSame('update', $plan['arguments']['operation'] ?? '', $message);
            self::assertSame(0, $plan['arguments']['activate'] ?? null, $message);
        }
    }

    #[Test]
    public function aNamedUidIsKeptOnTheDeactivateCard(): void
    {
        $plan = AgentToolTurnProcessor::directToolRequest('Deactivate the data source with uid 3.');

        self::assertSame(3, $plan['arguments']['dataId'] ?? null);
    }

    #[Test]
    public function otherSwitchesAndCreatesAreNotADataSourceDeactivation(): void
    {
        foreach ([
            'Turn off AI search',
            'Disable AI search',
            'Switch off the chatbot',
            'Create a text data source called Offers, inactive',
            'Add a new data source and disable the old one tomorrow',
            'Disable the sync of the data source 3',
            'Switch off the scheduler task',
            'Deactivate the Mass SEO feature',
        ] as $message) {
            self::assertFalse(AgentToolTurnProcessor::asksToChangeDatasourceUsage($message), $message);
        }
    }

    #[Test]
    public function aUidInTheSentenceIsRead(): void
    {
        self::assertSame(17, AgentToolTurnProcessor::explicitDatasourceUid('Deactivate the data source with uid 17.'));
        self::assertSame(17, AgentToolTurnProcessor::explicitDatasourceUid('Sync data id 17 now'));
        self::assertSame(8, AgentToolTurnProcessor::explicitDatasourceUid('Sync data source 8'));
        self::assertSame(0, AgentToolTurnProcessor::explicitDatasourceUid("Switch off the data source called 'QA'."));
        self::assertSame(0, AgentToolTurnProcessor::explicitDatasourceUid('Translate page 66'));
    }

    #[Test]
    public function renameByUidUsesThatSource(): void
    {
        self::assertSame(3, AgentToolTurnProcessor::datasourceRenameTarget(
            "Rename the data source with uid 3 to 'QA X'.",
            self::SOURCES,
        ));
    }

    #[Test]
    public function renameByQuotedNameKeepsTheOldNameAndIgnoresTheNewOne(): void
    {
        $message = "Rename the data source 'QA Retest Source' to 'QA Y'.";

        self::assertSame(3, AgentToolTurnProcessor::datasourceRenameTarget($message, self::SOURCES));
        self::assertSame('QA Y', AgentToolTurnProcessor::renamedDatasourceName($message));
        $plan = AgentToolTurnProcessor::directToolRequest($message);
        self::assertSame('QA Y', $plan['arguments']['name'] ?? '');
    }

    #[Test]
    public function renameStillIgnoresTheNewNameWhenOnlyItIsQuoted(): void
    {
        $sources = [
            ['uid' => 3, 'name' => 'Myntra', 'type' => 'web_pages'],
            ['uid' => 4, 'name' => 'Asus', 'type' => 'text'],
        ];
        $message = "rename the myntra source to 'Myntra shop (old)'";

        self::assertSame(3, AgentToolTurnProcessor::datasourceRenameTarget($message, $sources));
        self::assertSame('Myntra shop (old)', AgentToolTurnProcessor::renamedDatasourceName($message));
    }

    #[Test]
    public function aSourceThatWasSwitchedOffIsStillAKnownSourceForUsage(): void
    {
        $sources = [
            ['uid' => 3, 'name' => 'QA Retest Source', 'type' => 'web_pages', 'isActive' => false, 'isHidden' => true],
        ];

        $update = AgentToolTurnProcessor::usageSourceUpdate("Switch off the data source called 'QA Retest Source'.", [], $sources);

        self::assertSame('use', $update['status']);
        self::assertSame(3, $update['dataId']);
        self::assertSame(0, $update['activate'] ?? null);
    }

    #[Test]
    public function aDescriptionByUidUsesTheOnlyQuoteAsTheDescription(): void
    {
        $message = "Set the description of the data source with uid 13 to 'MT undo test'.";

        self::assertSame('MT undo test', AgentToolTurnProcessor::datasourceDescriptionText($message));
        self::assertSame('', AgentToolTurnProcessor::datasourceDescriptionName($message));
        $update = AgentToolTurnProcessor::describedSourceUpdate($message, self::SOURCES);
        self::assertSame('use', $update['status']);
        self::assertSame(13, $update['dataId']);
        self::assertSame('MT undo test', $update['description']);
    }

    #[Test]
    public function aDescriptionByQuotedNameStillNeedsTwoQuotes(): void
    {
        $named = "Set the description of the data source 'QA Gap Renamed' to 'Opening hours'.";
        self::assertSame('Opening hours', AgentToolTurnProcessor::datasourceDescriptionText($named));
        self::assertSame(4, AgentToolTurnProcessor::describedSourceUpdate($named, self::SOURCES)['dataId']);
        self::assertSame('', AgentToolTurnProcessor::datasourceDescriptionText("Set the description of 'QA Gap Renamed'."));
    }

    #[Test]
    public function aTextAfterAColonIsTheTextOfTheSource(): void
    {
        self::assertSame(
            'Our shop is open Monday to Friday from 9 to 18.',
            AgentToolTurnProcessor::textBodyInRequest('Create a data source called QA text with the text: Our shop is open Monday to Friday from 9 to 18.'),
        );
        self::assertSame('Wash your face.', AgentToolTurnProcessor::textBodyInRequest("Create a text source with the text 'Wash your face.'"));
        self::assertSame('Hello', AgentToolTurnProcessor::textBodyInRequest('Add a text source with the text: "Hello"'));
        self::assertSame('', AgentToolTurnProcessor::textBodyInRequest('Create a text data source'));
    }
}
