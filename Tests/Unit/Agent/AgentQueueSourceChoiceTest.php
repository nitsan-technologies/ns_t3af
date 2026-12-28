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

use NITSAN\NsT3AF\Agent\Service\AgentRunner;
use NITSAN\NsT3AF\Agent\Service\AgentToolTurnProcessor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class AgentQueueSourceChoiceTest extends TestCase
{
    #[Test]
    public function oneSourceIsUsedWithoutAsking(): void
    {
        $decision = AgentToolTurnProcessor::queueSourceDecision([
            ['uid' => 6, 'name' => 'T3CS FAQ Source', 'type' => 'qa'],
        ]);

        self::assertSame(6, $decision['dataId']);
        self::assertSame([], $decision['options']);
    }

    #[Test]
    public function severalSourcesBecomeNamedButtons(): void
    {
        $decision = AgentToolTurnProcessor::queueSourceDecision([
            ['uid' => 0, 'name' => 'Ignored'],
            ['uid' => 5, 'name' => 'Asus', 'type' => 'web_pages'],
            ['uid' => 6, 'name' => '', 'type' => 'qa'],
        ]);

        self::assertSame(0, $decision['dataId']);
        self::assertSame(['Asus (web_pages) [5]', 'Source (qa) [6]'], $decision['options']);
    }

    #[Test]
    public function noSourceStaysEmpty(): void
    {
        self::assertSame(
            ['dataId' => 0, 'options' => []],
            AgentToolTurnProcessor::queueSourceDecision([['name' => 'Missing uid']]),
        );
    }

    #[Test]
    public function aButtonOrItsUidOpensThatQueue(): void
    {
        $history = [[
            'role' => 'assistant',
            'meta' => [
                'type' => 'clarification',
                'askedFor' => 't3cs_list_queue_items',
                'options' => ['Asus (web_pages) [5]', 'T3CS FAQ Source (qa) [6]'],
            ],
        ]];

        self::assertSame(6, AgentToolTurnProcessor::dataIdFromQueueChoice('T3CS FAQ Source (qa) [6]', $history));
        self::assertSame(5, AgentToolTurnProcessor::dataIdFromQueueChoice('5', $history));
        self::assertSame(0, AgentToolTurnProcessor::dataIdFromQueueChoice('9', $history));
        self::assertSame(0, AgentToolTurnProcessor::dataIdFromQueueChoice('T3CS FAQ Source (qa) [6]', []));
    }

    #[Test]
    public function oneChatbotOnThisSiteIsUsed(): void
    {
        $decision = AgentToolTurnProcessor::chatbotDecision([
            ['chatbotUid' => 3, 'title' => 'Other site', 'onThisSite' => false],
            ['chatbotUid' => 4, 'title' => 'Home bot', 'onThisSite' => true],
        ]);

        self::assertSame(4, $decision['chatbotUid']);
        self::assertSame([], $decision['options']);
    }

    #[Test]
    public function aButtonKeepsTheArgumentsAlreadyKnown(): void
    {
        $target = AgentToolTurnProcessor::openChoiceTarget('Home bot [4]', [[
            'role' => 'assistant',
            'meta' => [
                'type' => 'clarification',
                'askedFor' => 't3ac_chatbot_settings',
                'options' => ['Home bot [4]', 'Docs bot [5]'],
                'pendingArguments' => ['operation' => 'update', 'settingsJson' => '{"title":"Home"}'],
            ],
        ]]);

        self::assertSame('t3ac_chatbot_settings', $target['tool'] ?? null);
        self::assertSame(4, $target['arguments']['chatbotUid'] ?? null);
        self::assertSame('{"title":"Home"}', $target['arguments']['settingsJson'] ?? null);
    }

    #[Test]
    public function thatOneAfterAFailedCreateIsRecognized(): void
    {
        self::assertTrue(AgentToolTurnProcessor::refersToThatSource('Sync that one now'));
        self::assertFalse(AgentToolTurnProcessor::refersToThatSource('Sync all sources'));
        self::assertTrue(AgentToolTurnProcessor::latestSaveFailed([[
            'role' => 'assistant',
            'meta' => ['tool' => 't3cs_save_datasource', 'type' => 'tool_result', 'success' => false],
        ]]));
        self::assertFalse(AgentToolTurnProcessor::latestSaveFailed([[
            'role' => 'assistant',
            'meta' => ['tool' => 't3cs_save_datasource', 'type' => 'tool_result', 'success' => true],
        ]]));
        $failedApply = [[
            'role' => 'assistant',
            'meta' => [
                'type' => 'inline_draft',
                'tool' => 't3cs_save_datasource',
                'draft' => ['tool' => 't3cs_save_datasource', 'applied' => false],
            ],
        ], [
            'role' => 'assistant',
            'content' => 'The change could not be saved: The URL returned an error (HTTP 404).',
            'meta' => ['type' => 'error', 'tool' => 't3cs_save_datasource', 'success' => false],
        ]];
        self::assertTrue(AgentToolTurnProcessor::latestSaveFailed($failedApply));
        self::assertTrue(AgentToolTurnProcessor::blocksFollowUpOfFailedCreate('Sync that one now', $failedApply));
        self::assertTrue(AgentToolTurnProcessor::blocksFollowUpOfFailedCreate('Now activate it.', $failedApply));
        self::assertTrue(AgentToolTurnProcessor::latestSaveFailed([[
            'role' => 'assistant',
            'meta' => [
                'type' => 'inline_draft',
                'tool' => 't3cs_save_datasource',
                'draft' => ['tool' => 't3cs_save_datasource', 'failed' => true, 'failureMessage' => 'The URL returned an error (HTTP 404).'],
            ],
        ]]));
        self::assertFalse(AgentToolTurnProcessor::blocksFollowUpOfFailedCreate('Sync the Asus source', $failedApply));
        $waitingCreate = [[
            'role' => 'assistant',
            'meta' => [
                'type' => 'inline_draft',
                'tool' => 't3cs_save_datasource',
                'draft' => [
                    'tool' => 't3cs_save_datasource',
                    'kind' => 'tool_confirmation',
                    'action' => 'update',
                    'applied' => false,
                    'arguments' => [
                        ['key' => 'operation', 'value' => 'create'],
                        ['key' => 'name', 'value' => 'QA Deep Web'],
                        ['key' => 'type', 'value' => 'web_pages'],
                        ['key' => 'typeValue', 'value' => 'https://example.com/missing'],
                    ],
                ],
            ],
        ]];
        self::assertTrue(AgentToolTurnProcessor::latestSaveFailed($waitingCreate));
        self::assertTrue(AgentToolTurnProcessor::blocksFollowUpOfFailedCreate('Now activate it.', $waitingCreate));
        self::assertTrue(AgentToolTurnProcessor::blocksFollowUpOfFailedCreate('Sync that one now.', $waitingCreate));
        $waitingUpdate = [[
            'role' => 'assistant',
            'meta' => [
                'type' => 'inline_draft',
                'tool' => 't3cs_save_datasource',
                'draft' => [
                    'tool' => 't3cs_save_datasource',
                    'applied' => false,
                    'arguments' => [
                        ['key' => 'operation', 'value' => 'update'],
                        ['key' => 'dataId', 'value' => '1'],
                    ],
                ],
            ],
        ]];
        self::assertFalse(AgentToolTurnProcessor::latestSaveFailed($waitingUpdate));
        self::assertFalse(AgentToolTurnProcessor::blocksFollowUpOfFailedCreate('Sync that one now.', $waitingUpdate));
        self::assertTrue(AgentToolTurnProcessor::asksWhatChangedInConversation('What did you change in this conversation?'));
        self::assertTrue(AgentToolTurnProcessor::asksWhatChangedInConversation('What did you just change?'));
        self::assertTrue(AgentToolTurnProcessor::asksWhatChangedInConversation('What did you save?'));
        self::assertTrue(AgentToolTurnProcessor::asksWhatChangedInConversation('Was hast du geändert?'));
        self::assertFalse(AgentToolTurnProcessor::asksWhatChangedInConversation('change it back'));
        self::assertFalse(AgentToolTurnProcessor::asksWhatChangedInConversation('Change the title of this page'));
        self::assertSame(
            'Nothing was saved in this conversation. The data source was not created, so it was not activated or synced.',
            AgentToolTurnProcessor::conversationChangeSummary($waitingCreate),
        );
        self::assertSame(
            'Nothing was saved in this conversation. The data source was not created, so it was not activated or synced.',
            AgentToolTurnProcessor::conversationChangeSummary($failedApply),
        );
        self::assertSame([], AgentToolTurnProcessor::appliedChangesInConversation($waitingCreate));
        self::assertSame(
            ['data source uid 25 (text) text "Wash your face."'],
            AgentToolTurnProcessor::appliedChangesInConversation([[
                'role' => 'assistant',
                'meta' => [
                    'type' => 'tool_result',
                    'tool' => 't3cs_save_datasource',
                    'success' => true,
                    'autoRan' => false,
                    'details' => ['dataId' => 25, 'type' => 'text', 'typeValue' => 'Wash your face.'],
                ],
            ]]),
        );
        self::assertSame(
            [],
            AgentToolTurnProcessor::appliedChangesInConversation([[
                'role' => 'assistant',
                'content' => 'Saved header.',
                'meta' => [
                    'type' => 'inline_draft',
                    'changeId' => 'chg-1',
                    'undone' => true,
                    'draft' => ['applied' => true, 'editorLabel' => 'Changed header to Edited'],
                ],
            ]]),
        );
        $undoneHistory = [
            [
                'role' => 'assistant',
                'meta' => [
                    'type' => 'inline_draft',
                    'changeId' => 'chg-1',
                    'undone' => true,
                    'draft' => ['applied' => true, 'editorLabel' => 'Changed header to Edited'],
                ],
            ],
            [
                'role' => 'assistant',
                'meta' => [
                    'type' => 'tool_result',
                    'tool' => 't3cs_save_datasource',
                    'success' => true,
                    'autoRan' => false,
                    'details' => ['dataId' => 25, 'type' => 'text', 'typeValue' => 'Wash your face.'],
                ],
            ],
        ];
        self::assertSame(['Changed header to Edited'], AgentToolTurnProcessor::undoneChangesInConversation($undoneHistory));
        self::assertSame(
            'Saved in this conversation: data source uid 25 (text) text "Wash your face.". Undone afterwards: Changed header to Edited.',
            AgentToolTurnProcessor::conversationChangeSummary($undoneHistory),
        );
        self::assertSame(
            'Nothing was saved in this conversation. Undone afterwards: Changed header to Edited.',
            AgentToolTurnProcessor::conversationChangeSummary([$undoneHistory[0]]),
        );
        self::assertSame(8, AgentToolTurnProcessor::namedSyncDecision(
            'Sync that one now',
            [['uid' => 8, 'name' => 'Asus', 'type' => 'sitemap']],
            'one',
            8,
        )['dataId']);
        self::assertTrue(AgentToolTurnProcessor::asksForChatbotSettings('Show the AI Chatbot settings for chatbot 1'));
        self::assertTrue(AgentToolTurnProcessor::asksForChatbotSettings('chatbot settings?'));
        self::assertTrue(AgentToolTurnProcessor::asksForChatbotSettings('Rename the chatbot to Maybelline Helper'));
        self::assertTrue(AgentToolTurnProcessor::asksForChatbotSettings("Change the title of AI chatbot 1 to 'QA Deep Chatbot'."));
        self::assertFalse(AgentToolTurnProcessor::asksForChatbotSettings('List the chatbot data sources'));
        self::assertTrue(AgentToolTurnProcessor::asksForChatbotSettings("show at most 3 links under the bot's answers"));
        self::assertTrue(AgentToolTurnProcessor::asksForChatbotSettings('turn off the source links under the chatbot answers'));
        self::assertTrue(AgentToolTurnProcessor::asksForChatbotSettings("answer in the visitor's language"));
        self::assertTrue(AgentToolTurnProcessor::asksForChatbotSettings('tell the bot to never recommend other brands'));
        self::assertFalse(AgentToolTurnProcessor::asksForChatbotSettings('make search answer in the visitor\'s language'));
        self::assertTrue(AgentToolTurnProcessor::asksToChangeChatbotBehavior('make it 2 actually', [[
            'role' => 'user',
            'content' => "show at most 3 links under the bot's answers",
        ]]));
        self::assertTrue(AgentToolTurnProcessor::unappliedChatbotStatusQuestion('so is that active now?', [[
            'role' => 'user',
            'content' => 'tell the bot to never recommend other brands',
        ]]));
        self::assertFalse(AgentToolTurnProcessor::unappliedChatbotStatusQuestion('so is that active now?', [[
            'role' => 'user',
            'content' => 'tell the bot to never recommend other brands',
        ], [
            'role' => 'assistant',
            'content' => 'Chatbot settings saved.',
            'meta' => ['tool' => 't3ac_chatbot_settings', 'success' => true, 'autoRan' => false],
        ]]));
        $sourceLinksOff = 'turn off the source links under the chatbot answers';
        $appliedHistory = [
            ['role' => 'user', 'content' => $sourceLinksOff],
            [
                'role' => 'assistant',
                'content' => 'Saved.',
                'meta' => ['type' => 'tool_result', 'tool' => 't3ac_chatbot_settings', 'success' => true, 'autoRan' => false],
            ],
        ];
        $continuationText = '[The editor confirmed "Change chatbot settings" and it was applied.] My request was: "' . $sourceLinksOff . '".';
        self::assertFalse(AgentToolTurnProcessor::shouldForceChatbotSettingsCard(
            $continuationText,
            $appliedHistory,
            [],
            ['outcome' => 'applied'],
        ));
        self::assertFalse(AgentToolTurnProcessor::shouldForceChatbotSettingsCard($continuationText, $appliedHistory, []));
        self::assertTrue(AgentToolTurnProcessor::shouldForceChatbotSettingsCard($sourceLinksOff, [], []));
        $maxLinks = "show at most 3 links under the bot's answers";
        $maxHistory = [
            ['role' => 'user', 'content' => $maxLinks],
            [
                'role' => 'assistant',
                'content' => 'Saved.',
                'meta' => ['type' => 'tool_result', 'tool' => 't3ac_chatbot_settings', 'success' => true, 'autoRan' => false],
            ],
        ];
        $maxContinuation = '[The editor confirmed "Change chatbot settings" and it was applied.] My request was: "' . $maxLinks . '".';
        self::assertFalse(AgentToolTurnProcessor::shouldForceChatbotSettingsCard(
            $maxContinuation,
            $maxHistory,
            [],
            ['outcome' => 'applied'],
        ));
        $makeItTwo = [
            ['role' => 'user', 'content' => $maxLinks],
            [
                'role' => 'assistant',
                'content' => 'Saved.',
                'meta' => ['type' => 'tool_result', 'tool' => 't3ac_chatbot_settings', 'success' => true, 'autoRan' => false],
            ],
            ['role' => 'user', 'content' => 'make it 2 actually'],
            [
                'role' => 'assistant',
                'content' => 'Saved.',
                'meta' => ['type' => 'tool_result', 'tool' => 't3ac_chatbot_settings', 'success' => true, 'autoRan' => false],
            ],
        ];
        self::assertFalse(AgentToolTurnProcessor::shouldForceChatbotSettingsCard(
            '[The editor confirmed "Change chatbot settings" and it was applied.] My request was: "make it 2 actually".',
            $makeItTwo,
            [],
            ['outcome' => 'applied'],
        ));
        self::assertTrue(AgentToolTurnProcessor::shouldForceChatbotSettingsCard('make it 2 actually', [
            ['role' => 'user', 'content' => $maxLinks],
        ], []));
        $colour = 'make the search look more like our brand, use pink #e6007e as the main colour';
        $kept = AgentRunner::searchSettingsArgumentsForRequest([
            'settingsJson' => '{"primaryColor":"#e6007e","secondaryColor":"#ffffff","textColor":"#ffffff","widgetAppearance":"light","widgetMode":"sidebar","enableAiSearch":1,"instructions":"Be pink."}',
        ], $colour);
        $decoded = json_decode((string) $kept['settingsJson'], true);
        self::assertSame(['primaryColor' => '#e6007e'], $decoded);
        $withSwitch = AgentRunner::searchSettingsArgumentsForRequest([
            'settingsJson' => '{"primaryColor":"#e6007e","enableAiSearch":true}',
        ], 'turn on AI search and use pink #e6007e as the main colour');
        self::assertSame(
            ['primaryColor' => '#e6007e', 'enableAiSearch' => true],
            json_decode((string) $withSwitch['settingsJson'], true),
        );
        self::assertTrue(AgentToolTurnProcessor::chatbotSettingsNeedLicenceMessage('Rename the chatbot to Maybelline Helper', true));
        self::assertFalse(AgentToolTurnProcessor::chatbotSettingsNeedLicenceMessage('Rename the chatbot to Maybelline Helper', false));
        self::assertTrue(AgentToolTurnProcessor::asksToDeleteDataSources('delete all my data sources'));
        self::assertFalse(AgentToolTurnProcessor::asksToDeleteDataSources('list all my data sources'));
        self::assertFalse(AgentToolTurnProcessor::asksToDeleteDataSources('delete this page'));
        self::assertFalse(AgentToolTurnProcessor::asksToDeleteDataSources('remove the failed items from this data source'));
        self::assertSame('invalid_url', AgentToolTurnProcessor::datasourceCreateAdjustment(
            "Create a web page data source named 'QA Bad URL' for root page 1 with the URL not-a-url.",
            ['operation' => 'create', 'type' => 'qa', 'qaPairs' => '[{"q":"What happens?","a":"An error."}]'],
        )['action']);
        self::assertSame('web_pages', AgentToolTurnProcessor::datasourceCreateAdjustment(
            'teach our search about this article https://en.wikipedia.org/wiki/TYPO3 - only for the search',
            ['operation' => 'create', 'type' => 'qa'],
        )['action']);
        self::assertSame(
            'https://en.wikipedia.org/wiki/TYPO3',
            AgentToolTurnProcessor::datasourceCreateAdjustment(
                'teach our search about this article https://en.wikipedia.org/wiki/TYPO3',
                ['operation' => 'create', 'type' => 'qa'],
            )['url'] ?? null,
        );
        self::assertSame('keep', AgentToolTurnProcessor::datasourceCreateAdjustment(
            'Add an FAQ about opening hours. The answer can link to https://example.com/hours',
            ['operation' => 'create', 'type' => 'qa'],
        )['action']);
        self::assertSame('ask_page', AgentToolTurnProcessor::datasourceCreateAdjustment(
            'yes the Summer Offers page. both chatbot and search pls',
            ['operation' => 'create', 'type' => 'qa'],
        )['action']);
        self::assertSame(66, AgentToolTurnProcessor::datasourceCreateAdjustment(
            'make sure the chatbot and the search know about page 66',
            ['operation' => 'create', 'type' => 'qa'],
        )['pageId'] ?? null);
        self::assertSame('keep', AgentToolTurnProcessor::datasourceCreateAdjustment(
            'teach our search about this article https://en.wikipedia.org/wiki/TYPO3',
            ['operation' => 'update', 'type' => 'qa', 'dataId' => 15],
        )['action']);
        $textSource = AgentToolTurnProcessor::datasourceCreateAdjustment(
            "Create an inactive text data source 'QA Gap Multi' with the text 'multi test' for root page 1.",
            ['operation' => 'create', 'type' => 'qa'],
        );
        self::assertSame('text', $textSource['action']);
        self::assertSame('multi test', $textSource['text'] ?? null);
        self::assertTrue($textSource['inactive'] ?? false);
        self::assertSame('ask_text', AgentToolTurnProcessor::datasourceCreateAdjustment(
            'Create a text source for beauty tips.',
            ['operation' => 'create', 'type' => 'text', 'typeValue' => "**Skincare Routine:**\nWash your face."],
        )['action']);
        $quoted = AgentToolTurnProcessor::datasourceCreateAdjustment(
            "Create a text source with the text 'Wash your face. **Keep this.**'",
            ['operation' => 'create', 'type' => 'text', 'typeValue' => 'invented tips'],
        );
        self::assertSame('text', $quoted['action']);
        self::assertSame('Wash your face. **Keep this.**', $quoted['text'] ?? null);
        self::assertSame(
            'QA RUALL FAQ',
            AgentToolTurnProcessor::addedAnswersTarget('Add these answers to QA RUALL FAQ'),
        );
        self::assertNull(AgentToolTurnProcessor::addedAnswersTarget('Add a suggested search question about opening hours'));
        $forTheBot = "add these answers for the bot. Q: Is Fit Me vegan? A: Please check the ingredients on the product label. Q: Do you have a store in Pune? A: We don't run our own stores, Maybelline is sold through retailers. Name it QA Jay RUALL FAQ R1";
        $created = AgentToolTurnProcessor::directToolRequest($forTheBot);
        self::assertSame('t3cs_save_datasource', $created['tool'] ?? '');
        self::assertSame('create', $created['arguments']['operation'] ?? '');
        self::assertSame('qa', $created['arguments']['type'] ?? '');
        self::assertSame('QA Jay RUALL FAQ R1', $created['arguments']['name'] ?? '');
        self::assertSame('chatbot', $created['arguments']['usageType'] ?? '');
        $pairs = json_decode((string) ($created['arguments']['qaPairs'] ?? ''), true);
        self::assertSame('Is Fit Me vegan?', $pairs[0]['q'] ?? '');
        self::assertSame('Please check the ingredients on the product label.', $pairs[0]['a'] ?? '');
        self::assertSame('Do you have a store in Pune?', $pairs[1]['q'] ?? '');
        self::assertSame(
            "We don't run our own stores, Maybelline is sold through retailers.",
            $pairs[1]['a'] ?? '',
        );
        self::assertStringNotContainsString('Name it', (string) ($pairs[1]['a'] ?? ''));
        self::assertNull(AgentToolTurnProcessor::addedAnswersTarget($forTheBot));
        self::assertNull(AgentToolTurnProcessor::directToolRequest('Add a suggested search question about opening hours'));
        self::assertNull(AgentToolTurnProcessor::qaAnswersCreateRequest('Add these answers to QA RUALL FAQ'));
    }


    #[Test]
    public function proseAnswerForTheBotCreatesAQaSource(): void
    {
        $message = 'Customers keep asking about shipping. Please add an answer for the bot: we ship to Germany and Austria within 3 days. Name it QA Real Shipping';
        $request = AgentToolTurnProcessor::qaAnswersCreateRequest($message);
        self::assertSame('t3cs_save_datasource', $request['tool'] ?? null);
        self::assertSame('qa', $request['arguments']['type'] ?? null);
        self::assertSame('QA Real Shipping', $request['arguments']['name'] ?? null);
        self::assertSame('chatbot', $request['arguments']['usageType'] ?? null);
        self::assertStringContainsString('Germany and Austria', (string) ($request['arguments']['qaPairs'] ?? ''));
        self::assertSame('t3cs_save_datasource', AgentToolTurnProcessor::directToolRequest($message)['tool'] ?? null);
    }


    #[Test]
    public function knowledgeHealthPinsTrainingSummaryNotSync(): void
    {
        $message = "quick check before my meeting: is the chatbot's knowledge up to date, and how many people used the site search this week?";
        self::assertTrue(AgentToolTurnProcessor::asksAboutKnowledgeHealth($message));
        self::assertNotSame('t3cs_sync_datasource', AgentToolTurnProcessor::directToolRequest($message)['tool'] ?? null);
        self::assertSame(
            't3cs_training_summary',
            AgentToolTurnProcessor::directToolRequest("is the chatbot's knowledge up to date?")['tool'] ?? null,
        );
    }

    #[Test]
    public function aPdfWithoutAFileAsksInsteadOfDraftingPlaceholders(): void
    {
        $adjustment = AgentToolTurnProcessor::datasourceCreateAdjustment(
            'Please add our FAQ PDF to the bot',
            [
                'operation' => 'create',
                'type' => 'pdf',
                'pdfUrl' => 'http://your-server.com/path/to/your/faq.pdf',
                'typeValue' => 'faq_pdf_path',
            ],
        );
        self::assertSame('ask_pdf', $adjustment['action'] ?? null);
    }

    #[Test]
    public function aNamedSourceStaysScopeOne(): void
    {
        $decision = AgentToolTurnProcessor::namedSyncDecision(
            'Sync only the sitemap data source of root page 1 (changed pages only).',
            [
                ['uid' => 1, 'name' => 'Sitemap', 'type' => 'sitemap'],
                ['uid' => 8, 'name' => 'Pages', 'type' => 'typo3_pages'],
            ],
            'all',
            0,
        );

        self::assertSame('use', $decision['action']);
        self::assertSame('one', $decision['scope']);
        self::assertSame(1, $decision['dataId']);
    }

    #[Test]
    public function twoSourcesWithTheSameNameAreAQuestion(): void
    {
        $decision = AgentToolTurnProcessor::namedSyncDecision(
            "Sync the data source 'QA Deep Web OK' now.",
            [
                ['uid' => 14, 'name' => 'QA Deep Web OK', 'type' => 'web_pages'],
                ['uid' => 17, 'name' => 'QA Deep Web OK', 'type' => 'web_pages'],
                ['uid' => 1, 'name' => 'Sitemap', 'type' => 'sitemap'],
            ],
            'one',
            123,
        );

        self::assertSame('ask', $decision['action']);
        self::assertSame(['QA Deep Web OK (web_pages) [14]', 'QA Deep Web OK (web_pages) [17]'], $decision['options']);
    }

    #[Test]
    public function aChosenUidBreaksTheTie(): void
    {
        $decision = AgentToolTurnProcessor::namedSyncDecision(
            'QA Deep Web OK (web_pages) [14]',
            [
                ['uid' => 14, 'name' => 'QA Deep Web OK', 'type' => 'web_pages'],
                ['uid' => 17, 'name' => 'QA Deep Web OK', 'type' => 'web_pages'],
            ],
            'one',
            0,
        );

        self::assertSame('use', $decision['action']);
        self::assertSame(14, $decision['dataId']);
    }

    #[Test]
    public function everySourceStaysScopeAll(): void
    {
        $decision = AgentToolTurnProcessor::namedSyncDecision(
            'Sync all sources',
            [
                ['uid' => 1, 'name' => 'Sitemap', 'type' => 'sitemap'],
                ['uid' => 8, 'name' => 'Pages', 'type' => 'typo3_pages'],
            ],
            'one',
            8,
        );

        self::assertSame('keep', $decision['action']);
        self::assertSame('all', $decision['scope']);
        self::assertSame(0, $decision['dataId']);
    }

    #[Test]
    public function allMyDataSourcesIsScopeAll(): void
    {
        $decision = AgentToolTurnProcessor::namedSyncDecision(
            'Request a sync of all my data sources on root page 1 (only changed pages).',
            [
                ['uid' => 1, 'name' => 'Sitemap', 'type' => 'sitemap'],
                ['uid' => 9, 'name' => 'Single Web Pages', 'type' => 'web_pages'],
            ],
            'one',
            0,
        );

        self::assertSame('keep', $decision['action']);
        self::assertSame('all', $decision['scope']);
        self::assertSame(0, $decision['dataId']);
        self::assertFalse(AgentToolTurnProcessor::askedForEverySource('List all my data sources'));
    }

    #[Test]
    public function theSecondListedSourceIsThatUid(): void
    {
        $sources = [
            ['uid' => 1, 'name' => 'QA Gap Queue Source', 'type' => 'qa'],
            ['uid' => 9, 'name' => 'Single Web Pages', 'type' => 'web_pages'],
        ];
        $history = [[
            'role' => 'assistant',
            'meta' => [
                'type' => 'tool_result',
                'tool' => 't3cs_list_datasources',
                'success' => true,
                'details' => ['datasources' => $sources],
            ],
        ]];

        self::assertSame(9, AgentToolTurnProcessor::sourceUidFromOrdinal('Tell me more about the second one', $sources));
        self::assertSame(9, AgentToolTurnProcessor::sourceUidFromOrdinal('Tell me more about the second one', AgentToolTurnProcessor::datasourcesInLatestList($history)));
        self::assertSame(0, AgentToolTurnProcessor::sourceUidFromOrdinal('Tell me more about the second page', $sources));
        self::assertSame([], AgentToolTurnProcessor::datasourcesInLatestList([[
            'role' => 'assistant',
            'meta' => ['type' => 'tool_result', 'tool' => 'pages_get', 'success' => true, 'details' => ['uid' => 48]],
        ]]));
    }

    #[Test]
    public function anInventedIdIsNotFound(): void
    {
        $decision = AgentToolTurnProcessor::namedSyncDecision(
            'Sync it now',
            [
                ['uid' => 1, 'name' => 'Sitemap', 'type' => 'sitemap'],
            ],
            'one',
            123,
        );

        self::assertSame('notFound', $decision['action']);
        self::assertSame(123, $decision['dataId']);
    }

    #[Test]
    public function aGuessedRootIsReplacedOnlyWhenItIsNotASiteRoot(): void
    {
        self::assertSame(48, AgentToolTurnProcessor::resolvedRootPageId(1, false, 0, 0, 48));
        self::assertSame(48, AgentToolTurnProcessor::resolvedRootPageId(1, false, 0, 48, 0));
        self::assertSame(1, AgentToolTurnProcessor::resolvedRootPageId(1, true, 48, 0, 48));
        self::assertSame(0, AgentToolTurnProcessor::resolvedRootPageId(1, false, 0, 0, 0));
        self::assertSame(999999, AgentToolTurnProcessor::resolvedRootPageId(999999, false, 1, 0, 0, true));
        self::assertSame(999999, AgentToolTurnProcessor::resolvedRootPageId(999999, false, 1, 0, 0, false));
        self::assertSame(48, AgentToolTurnProcessor::resolvedRootPageId(1, false, 48, 0, 0, false));
        self::assertSame(1, AgentToolTurnProcessor::resolvedRootPageId(1, false, 48, 0, 0, true));
        self::assertTrue(AgentToolTurnProcessor::requestNamesInteger('/t3cs_list_datasources 999999', 999999));
        self::assertFalse(AgentToolTurnProcessor::requestNamesInteger('list sources for root 1', 999999));
        self::assertFalse(AgentToolTurnProcessor::requestNamesInteger('page 1999999', 999999));
    }

    #[Test]
    public function oneNamedSourceIsUsedAfterTheList(): void
    {
        $sources = [
            ['uid' => 8, 'name' => 'Asus', 'type' => 'sitemap'],
            ['uid' => 14, 'name' => 'Pages', 'type' => 'typo3_pages'],
        ];

        $byName = AgentToolTurnProcessor::namedSyncDecision("Sync 'Asus'", $sources, 'one', 0);
        self::assertSame('use', $byName['action']);
        self::assertSame(8, $byName['dataId']);

        $byUid = AgentToolTurnProcessor::namedSyncDecision('sync data source 8', $sources, 'one', 0);
        self::assertSame('use', $byUid['action']);
        self::assertSame(8, $byUid['dataId']);
    }

    #[Test]
    public function anInactiveSourceInTheListCanBeSyncedByUid(): void
    {
        $sources = [
            ['uid' => 8, 'name' => 'Asus', 'type' => 'sitemap', 'active' => true],
            ['uid' => 13, 'name' => 'Paused pages', 'type' => 'web_pages', 'active' => false],
        ];

        $decision = AgentToolTurnProcessor::namedSyncDecision('Sync the data source with uid 13 now.', $sources, 'one', 0);
        self::assertSame('use', $decision['action']);
        self::assertSame(13, $decision['dataId']);
    }

    #[Test]
    public function sourceLinksAndTrainingSummaryAreNotTheLearnsFromList(): void
    {
        $links = 'the AI chatbot on our website should show a maximum of 3 source links under its answers';
        self::assertFalse(AgentToolTurnProcessor::asksWhatChatbotLearnsFrom($links));
        self::assertNotSame('t3cs_list_datasources', AgentToolTurnProcessor::directToolRequest($links)['tool'] ?? null);

        $summary = "Show the training summary of the data source 'QA-DEPTH-UI-1797415165'";
        self::assertFalse(AgentToolTurnProcessor::asksWhatChatbotLearnsFrom($summary));
        self::assertSame('t3cs_training_summary', AgentToolTurnProcessor::directToolRequest($summary)['tool'] ?? null);

        self::assertTrue(AgentToolTurnProcessor::asksWhatChatbotLearnsFrom('Which sources does the chatbot learn from?'));
        self::assertTrue(AgentToolTurnProcessor::asksWhatChatbotLearnsFrom('Zeig mir die Datenquellen vom Chatbot'));
    }

    #[Test]
    public function onlyGetAndUpdateAreChatbotSettingsOperations(): void
    {
        self::assertTrue(AgentToolTurnProcessor::isChatbotSettingsOperation(['chatbotUid' => 1]));
        self::assertTrue(AgentToolTurnProcessor::isChatbotSettingsOperation(['operation' => 'update']));
        self::assertTrue(AgentToolTurnProcessor::isChatbotSettingsOperation(['operation' => 'GET']));
        foreach (['delete', '', "update' OR 1=1--", '<b>update</b>', 'ändern✨'] as $operation) {
            self::assertFalse(AgentToolTurnProcessor::isChatbotSettingsOperation(['operation' => $operation]), $operation);
        }
    }

    #[Test]
    public function knowledgeAndUsageInOneQuestionAreLeftToTheModel(): void
    {
        $both = "quick check before my meeting: is the chatbot's knowledge up to date, and how many people used the site search this week?";
        self::assertTrue(AgentToolTurnProcessor::alsoAsksForUsageNumbers($both));
        self::assertNull(AgentToolTurnProcessor::directToolRequest($both));

        $health = "is the chatbot's knowledge up to date?";
        self::assertSame('t3cs_training_summary', AgentToolTurnProcessor::directToolRequest($health)['tool'] ?? null);
    }

    #[Test]
    public function aWelcomeMessageQuestionReadsTheSettings(): void
    {
        $question = "What's the chatbot's welcome message?";
        self::assertSame('', AgentToolTurnProcessor::chatbotGreetingText($question));
        $plan = AgentToolTurnProcessor::directToolRequest($question);
        self::assertSame('t3ac_chatbot_settings_get', $plan['tool'] ?? null);

        $tuned = AgentToolTurnProcessor::tuneChatbotArguments('t3ac_chatbot_settings_get', ['chatbotUid' => 0], $question);
        self::assertArrayNotHasKey('operation', $tuned);

        self::assertSame('Hi there', AgentToolTurnProcessor::chatbotGreetingText("Change the bot's welcome message to 'Hi there'"));
    }

    #[Test]
    public function aBotRefreshAGreetingAndARenameStayOnTheRightTool(): void
    {
        $sources = [
            ['uid' => 8, 'name' => 'Asus product pages', 'type' => 'web_pages'],
            ['uid' => 3, 'name' => 'Myntra', 'type' => 'web_pages'],
            ['uid' => 10, 'name' => 'Makeup brush article', 'type' => 'web_pages'],
            ['uid' => 9, 'name' => 'Beginners makeup kit', 'type' => 'web_pages'],
            ['uid' => 11, 'name' => 'Blush types article', 'type' => 'web_pages'],
        ];

        $refresh = AgentToolTurnProcessor::directToolRequest(
            'the blush types article on maybelline was updated, please refresh it in the bot',
        );
        self::assertSame('t3cs_sync_datasource', $refresh['tool'] ?? '');
        self::assertSame('one', $refresh['arguments']['scope'] ?? '');
        $blush = AgentToolTurnProcessor::namedSyncDecision(
            'the blush types article on maybelline was updated, please refresh it in the bot',
            $sources,
            'one',
            0,
        );
        self::assertSame('use', $blush['action']);
        self::assertSame(11, $blush['dataId']);

        self::assertTrue(AgentToolTurnProcessor::askedForEverySource('refresh everything in the bot now'));
        $both = AgentToolTurnProcessor::namedSyncDecision(
            'ok no, just the makeup brush article and the beginners makeup kit one',
            $sources,
            'one',
            0,
        );
        self::assertSame('ask', $both['action']);
        self::assertCount(2, $both['options']);

        $retry = AgentToolTurnProcessor::directToolRequest('something failed with the makeup brush article, fix it');
        self::assertSame('t3cs_reset_failed_queue_item', $retry['tool'] ?? '');
        self::assertSame(10, AgentToolTurnProcessor::trainingSourceTarget(
            'something failed with the makeup brush article, fix it',
            $sources,
        ));
        self::assertNull(AgentToolTurnProcessor::directToolRequest('retry the failed translations'));

        $rename = AgentToolTurnProcessor::directToolRequest("rename the myntra source to 'Myntra shop (old)'");
        self::assertSame('t3cs_save_datasource', $rename['tool'] ?? '');
        self::assertSame('Myntra shop (old)', $rename['arguments']['name'] ?? '');
        self::assertSame(3, AgentToolTurnProcessor::datasourceRenameTarget(
            "rename the myntra source to 'Myntra shop (old)'",
            $sources,
        ));
        self::assertNull(AgentToolTurnProcessor::directToolRequest('Rename this page to QA Gap A'));
        self::assertFalse(AgentToolTurnProcessor::asksToRefreshADatasource('learn page 66'));

        $greeting = AgentToolTurnProcessor::directToolRequest(
            "Ändere die Begrüßung des Chatbots zu 'Hallo! Wie kann ich dir bei Make-up helfen?'",
        );
        self::assertSame('t3ac_chatbot_settings', $greeting['tool'] ?? '');
        self::assertSame('update', $greeting['arguments']['operation'] ?? '');
        self::assertStringContainsString('first_message', (string) ($greeting['arguments']['settingsJson'] ?? ''));
        self::assertStringContainsString('Hallo! Wie kann ich dir bei Make-up helfen?', (string) ($greeting['arguments']['settingsJson'] ?? ''));
        $tuned = AgentToolTurnProcessor::tuneChatbotArguments(
            't3ac_chatbot_settings',
            ['operation' => 'get', 'chatbotUid' => 4],
            "Change the chatbot welcome message to 'Welcome to Maybelline! Ask me anything.'",
        );
        self::assertSame('update', $tuned['operation']);
        self::assertStringNotContainsString('instructions', (string) $tuned['settingsJson']);

        $title = AgentToolTurnProcessor::directToolRequest('Rename the chatbot to Maybelline Helper');
        self::assertSame('t3ac_chatbot_settings', $title['tool'] ?? '');
        self::assertSame(
            'Maybelline Helper',
            json_decode((string) ($title['arguments']['settingsJson'] ?? ''), true)['title'] ?? '',
        );
        $glued = AgentToolTurnProcessor::tuneChatbotArguments(
            't3ac_chatbot_settings',
            ['operation' => 'update', 'chatbotUid' => 1, 'settingsJson' => '{"title":"Maybelline Helper Rename the chatbot to Maybelline Helper"}'],
            'Rename the chatbot to Maybelline Helper Rename the chatbot to Maybelline Helper',
        );
        self::assertSame(
            'Maybelline Helper',
            json_decode((string) ($glued['settingsJson'] ?? ''), true)['title'] ?? '',
        );
        $quoted = AgentToolTurnProcessor::directToolRequest("Rename the chatbot to 'Beauty Buddy'");
        self::assertSame(
            'Beauty Buddy',
            json_decode((string) ($quoted['arguments']['settingsJson'] ?? ''), true)['title'] ?? '',
        );

        $history = [[
            'role' => 'assistant',
            'content' => 'Saved.',
            'meta' => [
                'type' => 'tool_result',
                'tool' => 't3ac_chatbot_settings',
                'autoRan' => false,
                'success' => true,
                'recordBaseline' => ['uid' => 4, 'values' => ['title' => 'AI Chatbot']],
            ],
        ]];
        $back = AgentToolTurnProcessor::directToolRequest('change it back', $history);
        self::assertSame('t3ac_chatbot_settings', $back['tool'] ?? '');
        self::assertSame(4, $back['arguments']['chatbotUid'] ?? 0);
        self::assertStringContainsString('AI Chatbot', (string) ($back['arguments']['settingsJson'] ?? ''));
        $withoutPrevious = [[
            'role' => 'assistant',
            'content' => 'Saved.',
            'meta' => [
                'type' => 'tool_result',
                'tool' => 't3ac_chatbot_settings',
                'autoRan' => false,
                'success' => true,
            ],
        ]];
        self::assertSame(
            'agent.chatbot.changeBack',
            AgentToolTurnProcessor::directToolRequest('change it back', $withoutPrevious)['ask'] ?? '',
        );
        self::assertNull(AgentToolTurnProcessor::directToolRequest('change it back'));

        $scheduler = AgentToolTurnProcessor::directToolRequest(
            "Change the description of scheduler task 1 to 'T3CS Training (Site 1) QA'.",
        );
        self::assertSame('scheduler_update', $scheduler['tool'] ?? '');
        self::assertSame(1, $scheduler['arguments']['uid'] ?? 0);
        self::assertStringContainsString('T3CS Training (Site 1) QA', (string) ($scheduler['arguments']['fields'] ?? ''));
        self::assertFalse(AgentToolTurnProcessor::asksToSetDatasourceDescription(
            "Change the description of scheduler task 1 to 'T3CS Training (Site 1) QA'.",
        ));

        self::assertTrue(AgentToolTurnProcessor::asksToChangeAiProvider(
            'our boss wants us to use OpenAI GPT-4o instead of Mistral. here is the key: sk-qa-test-1234567890. please set it up',
        ));
        self::assertFalse(AgentToolTurnProcessor::asksToChangeAiProvider('Write SEO with OpenAI'));
    }

    #[Test]
    public function aWrongBotAnswerQuestionChecksTrainingNotIdentity(): void
    {
        self::assertTrue(AgentToolTurnProcessor::asksAboutWrongChatbotAnswers('Why is the bot answering wrong?'));
        self::assertSame('t3cs_training_summary', AgentToolTurnProcessor::directToolRequest('Why is the bot answering wrong?')['tool'] ?? null);
        self::assertFalse(AgentToolTurnProcessor::asksAboutWrongChatbotAnswers('Who are you?'));
        self::assertNull(AgentToolTurnProcessor::directToolRequest('Who are you?'));
    }

    #[Test]
    public function learnFromFailedWhyAndChatbotReadsPickRealTools(): void
    {
        $learn = 'what does our chatbot actually learn from? just give me a quick list';
        self::assertTrue(AgentToolTurnProcessor::asksWhatChatbotLearnsFrom($learn));
        $learnPlan = AgentToolTurnProcessor::directToolRequest($learn);
        self::assertSame('t3cs_list_datasources', $learnPlan['tool'] ?? null);
        self::assertSame(1, (int) ($learnPlan['arguments']['includeInactive'] ?? 0));

        $why = 'show me the pages that failed to learn and why';
        self::assertTrue(AgentToolTurnProcessor::asksWhyTrainingFailed($why));
        $whyPlan = AgentToolTurnProcessor::directToolRequest($why);
        self::assertSame('t3cs_list_queue_items', $whyPlan['tool'] ?? null);
        self::assertSame('Failed', $whyPlan['arguments']['status'] ?? null);
        self::assertSame(0, (int) ($whyPlan['arguments']['dataId'] ?? -1));

        $sources = [
            ['uid' => 11, 'name' => 'Maybelline blush types', 'type' => 'web_pages'],
            ['uid' => 13, 'name' => 'Maybelline engagement', 'type' => 'web_pages'],
        ];
        $retry = 'two of our articles failed to load into the bot. please only retry the blush one, leave the engagement one alone';
        self::assertSame('t3cs_reset_failed_queue_item', AgentToolTurnProcessor::directToolRequest($retry)['tool'] ?? null);
        self::assertSame(11, AgentToolTurnProcessor::trainingSourceTarget($retry, $sources));

        // "page" + "failed" + "bot" also matches the why matcher; retry must win.
        $unnamedRetry = 'one page failed to load into the bot, retry it please';
        self::assertTrue(AgentToolTurnProcessor::asksToRetryFailedTraining($unnamedRetry));
        self::assertFalse(AgentToolTurnProcessor::asksWhyTrainingFailed($unnamedRetry));
        self::assertSame('t3cs_reset_failed_queue_item', AgentToolTurnProcessor::directToolRequest($unnamedRetry)['tool'] ?? null);

        $transcript = 'are the chat transcripts emailed to anyone?';
        self::assertTrue(AgentToolTurnProcessor::asksToReadChatbotSettings($transcript));
        self::assertSame('t3ac_chatbot_settings_get', AgentToolTurnProcessor::directToolRequest($transcript)['tool'] ?? null);

        $language = 'what language does our chatbot answer in?';
        self::assertTrue(AgentToolTurnProcessor::asksToReadChatbotSettings($language));
        self::assertSame('t3ac_chatbot_settings_get', AgentToolTurnProcessor::directToolRequest($language)['tool'] ?? null);
    }

    #[Test]
    public function theRequestOfATurnIsReadOnlyOnce(): void
    {
        $create = "Create an inactive text data source named 'QA Text' for root page 1 with the text: Our shop is open Monday to Friday from 9 to 18.";
        $text = AgentToolTurnProcessor::requestTextOfTurn($create, AgentRunner::requestQuery($create, []));
        $adjustment = AgentToolTurnProcessor::datasourceCreateAdjustment($text, ['operation' => 'create', 'type' => 'text']);
        self::assertSame('Our shop is open Monday to Friday from 9 to 18.', $adjustment['text'] ?? null);

        $describe = "Set the description of the data source with uid 7 to 'MT undo test'.";
        $text = AgentToolTurnProcessor::requestTextOfTurn($describe, AgentRunner::requestQuery($describe, []));
        $update = AgentToolTurnProcessor::describedSourceUpdate($text, [['uid' => 7, 'name' => 'Docs', 'type' => 'text']]);
        self::assertSame('use', $update['status']);
        self::assertSame(7, $update['dataId']);
        self::assertSame('MT undo test', $update['description']);

        // A short reply keeps the earlier request it answers.
        $history = [['role' => 'user', 'content' => $describe, 'meta' => ['type' => 'message']]];
        $query = AgentRunner::requestQuery('yes', $history);
        self::assertSame($query, AgentToolTurnProcessor::requestTextOfTurn('yes', $query));
        self::assertStringContainsString($describe, $query);

        // Two different texts are still read together.
        self::assertSame('first second', AgentToolTurnProcessor::requestTextOfTurn('first', 'second'));
        self::assertSame('first', AgentToolTurnProcessor::requestTextOfTurn('first', ''));
        self::assertSame('second', AgentToolTurnProcessor::requestTextOfTurn('', 'second'));
    }

    #[Test]
    public function aWriteOnTheChatbotTableIsRecognisedWithoutChatbotWording(): void
    {
        self::assertTrue(AgentToolTurnProcessor::writesChatbotRecord('write_table', ['tableName' => 'tx_nst3ac_domain_model_chatbot']));
        self::assertTrue(AgentToolTurnProcessor::writesChatbotRecord('write_table', ['table' => 'tx_nst3ac_domain_model_chatbot']));
        self::assertFalse(AgentToolTurnProcessor::writesChatbotRecord('write_table', ['tableName' => 'pages']));
        self::assertFalse(AgentToolTurnProcessor::writesChatbotRecord('record_search', ['tableName' => 'tx_nst3ac_domain_model_chatbot']));
    }

    #[Test]
    public function aResetOfAQueueItemIsRecognisedWithoutTheWordFailed(): void
    {
        foreach ([
            "Reset the queue item of 'QA Gap Queue Src' that is currently Processing back to Pending.",
            "Now reset one Pending item of 'QA Gap Queue Src'.",
            "Retry the failed items of 'QA Gap Queue Src'",
        ] as $message) {
            self::assertTrue(AgentToolTurnProcessor::asksToResetAQueueItem($message), $message);
        }
        foreach ([
            "Translate the queue item of 'Home'",
            "Show the queue of 'QA Gap Queue Src'",
            "Rename 'QA Gap Queue Src' to 'Docs'",
        ] as $message) {
            self::assertFalse(AgentToolTurnProcessor::asksToResetAQueueItem($message), $message);
        }
    }

    #[Test]
    public function aQuotedSourceNameOwnsTheResetNotAGuessedId(): void
    {
        $sources = [
            ['uid' => 1, 'name' => 'Pages', 'type' => 'sitemap'],
            ['uid' => 21, 'name' => 'QA Gap Queue Src', 'type' => 'text'],
        ];

        self::assertSame(21, AgentToolTurnProcessor::quotedSourceTarget("Reset the queue item of 'QA Gap Queue Src'", $sources));
        self::assertSame(21, AgentToolTurnProcessor::quotedSourceTarget('Reset an item of "qa gap queue src"', $sources));
        self::assertSame(0, AgentToolTurnProcessor::quotedSourceTarget("Reset an item of 'Unknown'", $sources));
        self::assertSame(0, AgentToolTurnProcessor::quotedSourceTarget('Reset a queue item', $sources));
        self::assertSame(0, AgentToolTurnProcessor::quotedSourceTarget("Reset 'Pages'", [...$sources, ['uid' => 2, 'name' => 'Pages', 'type' => 'text']]));
    }

    #[Test]
    public function aDescriptionAndAnIntervalInOneRequestKeepBoth(): void
    {
        $message = "Change the description of the data source 'QA Deep FAQ' to 'Updated by QA' and set its sync interval to daily.";
        $card = AgentToolTurnProcessor::directToolRequest($message);
        self::assertSame('t3cs_save_datasource', $card['tool'] ?? '');
        self::assertSame('update', $card['arguments']['operation'] ?? '');
        self::assertSame('Updated by QA', $card['arguments']['description'] ?? '');
        self::assertSame('daily', $card['arguments']['interval'] ?? '');
        self::assertArrayNotHasKey('name', $card['arguments'] ?? []);

        // No interval in the request: the card carries none.
        $plain = AgentToolTurnProcessor::directToolRequest("Set the description of the data source 'QA Deep FAQ' to 'Updated by QA'.");
        self::assertArrayNotHasKey('interval', $plain['arguments'] ?? []);
    }

    #[Test]
    public function theNamedSyncIntervalIsReadOnlyWhenItIsUnambiguous(): void
    {
        self::assertSame('daily', AgentToolTurnProcessor::requestedSyncInterval('Set the sync interval of the source to daily'));
        self::assertSame('hourly', AgentToolTurnProcessor::requestedSyncInterval('Sync the source every hour'));
        self::assertSame('weekly', AgentToolTurnProcessor::requestedSyncInterval('Make the refresh weekly'));
        self::assertSame('daily', AgentToolTurnProcessor::requestedSyncInterval('Quelle täglich synchronisieren'));
        // A word inside a quoted name or description is not a schedule.
        self::assertSame('', AgentToolTurnProcessor::requestedSyncInterval("Set the description of the data source 'X' to 'Daily news sync'."));
        // A clock time, a cron, two words, or no sync wording stay with the model.
        self::assertSame('', AgentToolTurnProcessor::requestedSyncInterval('Sync daily at 2 am'));
        self::assertSame('', AgentToolTurnProcessor::requestedSyncInterval('Set the schedule to 0 3 * * *'));
        self::assertSame('', AgentToolTurnProcessor::requestedSyncInterval('Sync daily or weekly'));
        self::assertSame('', AgentToolTurnProcessor::requestedSyncInterval('Show me the daily report'));
        self::assertSame('', AgentToolTurnProcessor::requestedSyncInterval('Sync the source now'));
    }

    #[Test]
    public function aNamedDescriptionAndSourceUsageStayOnThatSource(): void
    {
        $sources = [
            ['uid' => 21, 'name' => 'QA Gap Queue Src', 'type' => 'web_pages', 'typeValue' => 'https://example.com/queue'],
            ['uid' => 34, 'name' => 'QA Gap XConv', 'type' => 'text', 'typeValue' => 'notes'],
            ['uid' => 1, 'name' => 'sitemap', 'type' => 'sitemap', 'typeValue' => 'https://tata.cars/sitemap.xml'],
        ];
        $description = "Set the description of the data source 'QA Gap XConv' (root page 1) to 'from conv2'.";
        $update = AgentToolTurnProcessor::describedSourceUpdate($description, $sources);
        self::assertSame('use', $update['status']);
        self::assertSame(34, $update['dataId']);
        self::assertSame('from conv2', $update['description']);
        $card = AgentToolTurnProcessor::directToolRequest($description);
        self::assertSame('t3cs_save_datasource', $card['tool'] ?? '');
        self::assertSame('update', $card['arguments']['operation'] ?? '');
        self::assertSame('from conv2', $card['arguments']['description'] ?? '');
        self::assertArrayNotHasKey('name', $card['arguments'] ?? []);
        self::assertFalse(AgentToolTurnProcessor::asksToSetDatasourceDescription("Set the description of this page to 'hello'"));
        self::assertSame('missing', AgentToolTurnProcessor::describedSourceUpdate(
            "Set the description of the data source 'Missing Source' to 'from conv2'.",
            $sources,
        )['status']);

        $usage = 'the search shouldn\'t use the tata cars stuff anymore, only the chatbot';
        $usageCard = AgentToolTurnProcessor::directToolRequest($usage);
        self::assertSame('t3cs_save_datasource', $usageCard['tool'] ?? '');
        self::assertSame('chatbot', $usageCard['arguments']['usageType'] ?? '');
        $usageUpdate = AgentToolTurnProcessor::usageSourceUpdate($usage, [], $sources);
        self::assertSame('use', $usageUpdate['status']);
        self::assertSame(1, $usageUpdate['dataId']);
        self::assertSame('chatbot', $usageUpdate['usageType'] ?? '');

        $history = [['role' => 'user', 'content' => $usage]];
        $neither = 'actually no, neither of them should use it';
        $neitherCard = AgentToolTurnProcessor::directToolRequest($neither, $history);
        self::assertSame('t3cs_save_datasource', $neitherCard['tool'] ?? '');
        self::assertSame(0, $neitherCard['arguments']['activate'] ?? null);
        $neitherUpdate = AgentToolTurnProcessor::usageSourceUpdate($neither, $history, $sources);
        self::assertSame(1, $neitherUpdate['dataId']);
        self::assertSame(0, $neitherUpdate['activate'] ?? null);

        $turnOn = AgentToolTurnProcessor::directToolRequest('Turn on AI search');
        self::assertSame('t3as_search_settings', $turnOn['tool'] ?? '');
        self::assertSame('update', $turnOn['arguments']['operation'] ?? '');
        self::assertSame(
            1,
            json_decode((string) ($turnOn['arguments']['settingsJson'] ?? ''), true)['enableAiSearch'] ?? null,
        );
        $turnOff = AgentToolTurnProcessor::directToolRequest('Turn off AI search');
        self::assertSame(
            0,
            json_decode((string) ($turnOff['arguments']['settingsJson'] ?? ''), true)['enableAiSearch'] ?? null,
        );
        self::assertTrue(AgentToolTurnProcessor::isGlobalAiSearchSwitch('Turn on AI search'));
        self::assertFalse(AgentToolTurnProcessor::asksToChangeDatasourceUsage('Turn off AI search'));
        $searchHistory = [
            ['role' => 'user', 'content' => 'Turn on AI search'],
            [
                'role' => 'assistant',
                'content' => 'Saved.',
                'meta' => [
                    'type' => 'tool_result',
                    'tool' => 't3as_search_settings',
                    'success' => true,
                    'autoRan' => false,
                    'appliedSettings' => '{"enableAiSearch":1}',
                ],
            ],
        ];
        $back = AgentToolTurnProcessor::directToolRequest('Change it back to how it was before.', $searchHistory);
        self::assertSame('t3as_search_settings', $back['tool'] ?? '');
        self::assertSame(
            0,
            json_decode((string) ($back['arguments']['settingsJson'] ?? ''), true)['enableAiSearch'] ?? null,
        );
        self::assertSame(
            'agent.search.changeBack',
            AgentToolTurnProcessor::directToolRequest('Change it back to how it was before.', [
                ['role' => 'user', 'content' => 'Turn on AI search'],
            ])['ask'] ?? '',
        );

        $appliedWithoutSettings = [
            ['role' => 'user', 'content' => 'Turn on AI search'],
            [
                'role' => 'assistant',
                'content' => 'Saved.',
                'meta' => [
                    'type' => 'tool_result',
                    'tool' => 't3as_search_settings',
                    'success' => true,
                    'autoRan' => false,
                ],
            ],
        ];
        $backWithoutSettings = AgentToolTurnProcessor::directToolRequest(
            'Change it back to how it was before.',
            $appliedWithoutSettings,
        );
        self::assertSame('t3as_search_settings', $backWithoutSettings['tool'] ?? '');
        self::assertSame(
            0,
            json_decode((string) ($backWithoutSettings['arguments']['settingsJson'] ?? ''), true)['enableAiSearch'] ?? null,
        );

        $displayRows = [
            ['role' => 'user', 'content' => 'Turn on AI search'],
            [
                'role' => 'assistant',
                'content' => 'Saved.',
                'meta' => [
                    'type' => 'tool_result',
                    'tool' => 't3as_search_settings',
                    'success' => true,
                    'autoRan' => false,
                    'appliedSettings' => [
                        ['key' => 'settingsJson', 'value' => '{"enableAiSearch":1}'],
                    ],
                ],
            ],
        ];
        $backFromRows = AgentToolTurnProcessor::directToolRequest('Change it back to how it was before.', $displayRows);
        self::assertSame(
            0,
            json_decode((string) ($backFromRows['arguments']['settingsJson'] ?? ''), true)['enableAiSearch'] ?? null,
        );

        self::assertSame(
            '7d',
            AgentToolTurnProcessor::tuneUsagePeriodArguments(
                't3cs_usage_analytics_summary',
                ['period' => 'this week'],
                'How many times was the chatbot used this week?',
            )['period'] ?? '',
        );
        self::assertSame(
            '7d',
            AgentToolTurnProcessor::tuneUsagePeriodArguments(
                't3cs_usage_analytics_summary',
                [],
                'How many times was the chatbot used this week?',
            )['period'] ?? '',
        );
        self::assertSame(
            '7d',
            AgentToolTurnProcessor::tuneUsagePeriodArguments(
                't3cs_usage_analytics_summary',
                ['period' => 'this_month'],
                'how is the search doing this week?',
            )['period'] ?? '',
        );
        self::assertSame('7d', AgentToolTurnProcessor::usagePeriodAlias('diese Woche'));
        self::assertSame('this_month', AgentToolTurnProcessor::usagePeriodAlias('this_month'));
        $searchWeek = AgentToolTurnProcessor::directToolRequest('how is the search doing this week?');
        self::assertSame('t3cs_usage_analytics_summary', $searchWeek['tool'] ?? null);
        self::assertSame('7d', $searchWeek['arguments']['period'] ?? null);
        $thumbs = AgentToolTurnProcessor::directToolRequest(
            'Wie viele Leute haben die Antworten der Suche schlecht bewertet?',
        );
        self::assertSame('t3cs_usage_analytics_summary', $thumbs['tool'] ?? null);
        self::assertFalse(AgentToolTurnProcessor::asksAboutWrongChatbotAnswers(
            'Wie viele Leute haben die Antworten der Suche schlecht bewertet?',
        ));
        self::assertSame([], AgentRunner::withoutUnaskedSearchSettingsCards(
            [[
                'role' => 'assistant',
                'content' => '',
                'meta' => [
                    'type' => 'inline_draft',
                    'draft' => ['tool' => 't3as_search_settings', 'arguments' => ['operation' => 'update']],
                ],
            ]],
            'How many times was the chatbot used this week?',
        ));
    }

    #[Test]
    public function aCorrectedDatasourceNameKeepsTheOpenCardUid(): void
    {
        $history = [[
            'role' => 'assistant',
            'meta' => [
                'type' => 'inline_draft',
                'tool' => 't3cs_save_datasource',
                'draft' => [
                    'tool' => 't3cs_save_datasource',
                    'applied' => false,
                    'recordBaseline' => ['uid' => 17],
                    'arguments' => [
                        ['key' => 'dataId', 'value' => '17'],
                        ['key' => 'name', 'value' => 'QA Gap A'],
                        ['key' => 'activate', 'value' => '0'],
                    ],
                ],
            ],
        ]];
        $tuned = AgentToolTurnProcessor::tuneDatasourceArguments(
            't3cs_save_datasource',
            [
                'operation' => 'update',
                'dataId' => 10,
                'name' => 'QA Gap B',
                'activate' => 0,
                'usageType' => 'chatbot',
            ],
            "No, call it 'QA Gap B'",
            $history,
        );

        self::assertTrue(AgentToolTurnProcessor::asksForADataSource("Create an inactive text data source named 'QA Weekly R9' for root page 1 with the text 'Weekly test' that syncs once a week."));
        self::assertTrue(AgentToolTurnProcessor::asksForADataSource('Create a sitemap source for https://example.com/sitemap.xml'));
        self::assertFalse(AgentToolTurnProcessor::asksForADataSource('Create a new text element on this page.'));
        self::assertTrue(AgentToolTurnProcessor::asksToCorrectDatasourceName("No, call it 'QA Gap B'"));
        self::assertSame(17, AgentToolTurnProcessor::openDatasourceRenameId($history));
        self::assertSame('update', $tuned['operation'] ?? '');
        self::assertSame(17, $tuned['dataId'] ?? 0);
        self::assertSame('QA Gap B', $tuned['name'] ?? '');
        self::assertArrayNotHasKey('activate', $tuned);
        self::assertArrayNotHasKey('usageType', $tuned);
        self::assertSame(
            ['operation' => 'create', 'type' => 'text'],
            AgentToolTurnProcessor::tuneDatasourceArguments(
                't3cs_save_datasource',
                ['operation' => 'create', 'type' => 'text'],
                'Create a text source for beauty tips.',
            ),
        );
    }

    #[Test]
    public function singleChatbotSettingQuestionGetsAFocusedAnswer(): void
    {
        $details = [
            'chatbotUid' => 1,
            'settings' => [
                'title' => 'AI Chatbot',
                'active' => 1,
                'first_message' => 'Welcome to Maybelline! Ask me anything.',
                'color' => '#3a85e6',
                'position' => 'right',
                'answer_in_visitor_language' => 1,
                'enable_email_transcript' => 1,
                'email_transcript_from' => 'bot@example.com',
                'instructions' => 'Very long internal system prompt.',
            ],
        ];

        self::assertSame(
            'The welcome message is: "Welcome to Maybelline! Ask me anything.".',
            AgentToolTurnProcessor::chatbotSettingAnswer("What is the chatbot's welcome message?", $details),
        );
        self::assertSame(
            'The welcome message is: "Welcome to Maybelline! Ask me anything.".',
            AgentToolTurnProcessor::chatbotSettingAnswer('Wie lautet die Begrüßung des Chatbots?', $details),
        );
        self::assertSame(
            'No welcome message is set.',
            AgentToolTurnProcessor::chatbotSettingAnswer(
                "What is the chatbot's welcome message?",
                ['settings' => ['first_message' => '']],
            ),
        );
        self::assertSame(
            'The chatbot colour is #3a85e6.',
            AgentToolTurnProcessor::chatbotSettingAnswer('What colour is the chatbot?', $details),
        );
        self::assertSame(
            'Chat transcript emails are switched on (from address bot@example.com).',
            AgentToolTurnProcessor::chatbotSettingAnswer('Are chat transcripts emailed?', $details),
        );
        self::assertNull(
            AgentToolTurnProcessor::chatbotSettingAnswer('Show the chatbot settings', $details),
        );
        self::assertNull(
            AgentToolTurnProcessor::chatbotSettingAnswer('What is the chatbot welcome message and colour?', $details),
        );
    }

    #[Test]
    public function onlyLowercaseGetAndUpdateAreSearchSettingsOperations(): void
    {
        self::assertTrue(AgentToolTurnProcessor::isSearchSettingsOperation(['operation' => 'get']));
        self::assertTrue(AgentToolTurnProcessor::isSearchSettingsOperation(['operation' => 'update']));
        self::assertTrue(AgentToolTurnProcessor::isSearchSettingsOperation(['rootPageId' => 1]));
        self::assertFalse(AgentToolTurnProcessor::isSearchSettingsOperation(['operation' => 'delete']));
        self::assertFalse(AgentToolTurnProcessor::isSearchSettingsOperation(['operation' => 'UPDATE']));
        self::assertFalse(AgentToolTurnProcessor::isSearchSettingsOperation(['operation' => '']));
    }
}
