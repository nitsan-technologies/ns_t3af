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

use NITSAN\NsT3AF\Agent\Service\AgentLanguageResolver;
use NITSAN\NsT3AF\Agent\Service\AgentToolEditorLabelService;
use NITSAN\NsT3AF\Agent\Service\AgentToolResultPresenter;
use NITSAN\NsT3AF\Api\AiOptions;
use NITSAN\NsT3AF\Api\AiResponse;
use NITSAN\NsT3AF\Api\AiServiceInterface;
use NITSAN\NsT3AF\Tests\Unit\Credits\CreditsModeResolverFixtureTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * @internal
 */
final class AgentToolResultPresenterTest extends TestCase
{
    use AgentTranslatorTrait;
    use CreditsModeResolverFixtureTrait;

    protected function tearDown(): void
    {
        $this->releaseAgentTranslator();
    }

    private function createPresenter(?AiServiceInterface $ai = null): AgentToolResultPresenter
    {
        $ai ??= $this->createMock(AiServiceInterface::class);

        $translator = $this->createAgentTranslator();

        return new AgentToolResultPresenter(
            $ai,
            new AgentToolEditorLabelService($translator),
            new AgentLanguageResolver($this->createMock(SiteFinder::class)),
            $translator,
        );
    }

    #[Test]
    public function creditsModeSkipsLlmSummary(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');

        $mode = $this->creditModeResolver(true);

        $translator = $this->createAgentTranslator();
        $presenter = new AgentToolResultPresenter(
            $ai,
            new AgentToolEditorLabelService($translator),
            new AgentLanguageResolver($this->createMock(SiteFinder::class)),
            $translator,
            null,
            $mode,
        );

        $presented = $presenter->present(
            'pages_get',
            ['uid' => 1, 'title' => 'Home'],
            true,
            '',
            1,
            true,
        );

        self::assertNull($presented['llmSummary']);
    }

    #[Test]
    public function agentLoopSkipsTheExtraSummaryCall(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');

        $presented = $this->createPresenter($ai)->present(
            'pages_get',
            json_encode(['uid' => 1, 'pid' => 0, 'title' => 'Home', 'doktype' => 1], JSON_THROW_ON_ERROR),
            true,
            '',
            1,
            false,
        );

        self::assertNull($presented['llmSummary']);
        self::assertStringContainsString('Home', $presented['content']);
    }

    #[Test]
    public function presentDecodesJsonStringAndBuildsPageFacts(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::once())
            ->method('complete')
            ->with(self::isString(), self::isInstanceOf(AiOptions::class))
            ->willReturn(new AiResponse(
                content: 'Home is a visible standard page with uid 1.',
                modelId: 'test',
                providerIdentifier: 'default',
            ));

        $presenter = $this->createPresenter($ai);
        $payload = json_encode([
            'uid' => 1,
            'pid' => 0,
            'title' => 'Home',
            'slug' => '/',
            'doktype' => 1,
            'hidden' => 0,
        ], JSON_THROW_ON_ERROR);

        $presented = $presenter->present('pages_get', $payload, true);

        self::assertTrue($presented['success']);
        self::assertSame('Home is a visible standard page with uid 1.', $presented['content']);
        self::assertSame('Home is a visible standard page with uid 1.', $presented['llmSummary']);
        self::assertStringContainsString('Home', $presented['summary']);
        self::assertSame(
            [
                ['key' => 'title', 'label' => 'Title', 'value' => 'Home'],
                ['key' => 'uid', 'label' => 'UID', 'value' => '1'],
                ['key' => 'pid', 'label' => 'Parent', 'value' => '0'],
                ['key' => 'slug', 'label' => 'Slug', 'value' => '/'],
                ['key' => 'doktype', 'label' => 'Type', 'value' => 'Standard page'],
                ['key' => 'hidden', 'label' => 'Visibility', 'value' => 'Visible'],
            ],
            $presented['facts'],
        );
        self::assertIsArray($presented['details']);
        self::assertSame(1, $presented['details']['uid']);
    }

    #[Test]
    public function presentTreatsPayloadErrorAndNullAsFailureWithoutLlm(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');

        $presenter = $this->createPresenter($ai);

        $errorPresented = $presenter->present(
            'pages_get',
            '{"error":"Page not found"}',
            true,
        );
        self::assertFalse($errorPresented['success']);
        self::assertSame('Page not found', $errorPresented['content']);
        self::assertNull($errorPresented['llmSummary']);
        self::assertSame([], $errorPresented['facts']);

        $nullPresented = $presenter->present('pages_get', 'null', true);
        self::assertFalse($nullPresented['success']);
        self::assertSame('The tool returned no data.', $nullPresented['content']);
    }

    #[Test]
    public function presentRewritesInsufficientPermissionInvokeMessage(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');

        $presenter = $this->createPresenter($ai);
        $presented = $presenter->present(
            't3ai_create_page_simple',
            null,
            false,
            'Insufficient permissions to create a page under parent uid 12.',
        );

        self::assertFalse($presented['success']);
        self::assertSame(
            'You do not have permission to change this page or its content. Ask an administrator for page or content edit rights, then try again.',
            $presented['error'],
        );
        self::assertSame($presented['error'], $presented['content']);
    }

    #[Test]
    public function presentFallsBackWhenLlmFails(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->method('complete')->willThrowException(new \RuntimeException('no provider'));

        $presenter = $this->createPresenter($ai);
        $presented = $presenter->present(
            'pages_get',
            ['uid' => 48, 'title' => 'About', 'slug' => '/about'],
            true,
        );

        self::assertTrue($presented['success']);
        self::assertNull($presented['llmSummary']);
        self::assertStringContainsString('About', $presented['content']);
        self::assertStringContainsString('uid 48', $presented['content']);
    }

    #[Test]
    public function presentSkipsLlmForListResultsWithStructuredFacts(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');

        $presenter = $this->createPresenter($ai);
        $presented = $presenter->present('content_list', [
            ['uid' => 178, 'header' => 'The AI for problem solvers'],
            ['uid' => 179, 'header' => 'Keep thinking with Claude'],
        ], true);

        self::assertTrue($presented['success']);
        self::assertNull($presented['llmSummary']);
        self::assertStringContainsString('Found 2 items', $presented['content']);
        self::assertStringContainsString('The AI for problem solvers', $presented['content']);
        self::assertSame('2', $presented['facts'][0]['value']);
    }

    #[Test]
    public function theToolsOwnSummaryIsShownInsteadOfTheItemCount(): void
    {
        $presented = $this->createPresenter()->present('t3aa_accessibility_issues', [
            'score' => 61,
            'total' => 1,
            'count' => 1,
            'items' => [['title' => 'Links Must Contain Clear and Distinguishable Text', 'occurrences' => 1]],
            'summary' => 'Accessibility score 61/100: 1 issue type(s).',
        ], true);

        self::assertSame('Accessibility score 61/100: 1 issue type(s).', $presented['content']);
    }

    #[Test]
    public function presentBuildsHumanSummaryForMissingAltFileList(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');

        $presenter = $this->createPresenter($ai);
        $presented = $presenter->present('t3aa_list_files_missing_alt_text', [
            'total' => 43,
            'limit' => 50,
            'offset' => 0,
            'items' => [
                ['file_uid' => 12, 'identifier' => '/user_upload/hero.png', 'storage' => 1],
                ['file_uid' => 15, 'identifier' => '/user_upload/team.jpg', 'storage' => 1],
            ],
        ], true);

        self::assertTrue($presented['success']);
        self::assertStringContainsString('43 images missing alt text', $presented['content']);
        self::assertStringContainsString('hero.png', $presented['content']);
        self::assertStringContainsString('generate file metadata', $presented['content']);
        self::assertSame('43', $presented['facts'][0]['value']);
        self::assertSame('Images missing alt text', $presented['facts'][0]['label']);
    }

    #[Test]
    public function presentBuildsGenericFactsForUnknownTools(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->method('complete')->willThrowException(new \RuntimeException('skip'));

        $presenter = $this->createPresenter($ai);
        $presented = $presenter->present(
            'custom_lookup',
            ['name' => 'Acme', 'uid' => 9, 'description' => 'Widget'],
            true,
        );

        self::assertSame(
            [
                ['key' => 'name', 'label' => 'Name', 'value' => 'Acme'],
                ['key' => 'uid', 'label' => 'UID', 'value' => '9'],
                ['key' => 'description', 'label' => 'Description', 'value' => 'Widget'],
            ],
            $presented['facts'],
        );
    }

    #[Test]
    public function trainingQueueListsPathsAndKeepsTheFullListForTheButton(): void
    {
        $items = [];
        for ($uid = 156; $uid <= 161; $uid++) {
            $items[] = [
                'uid' => $uid,
                'path' => '/products/' . $uid,
                'status' => 'Completed',
            ];
        }

        $presented = $this->createPresenter()->present('t3cs_list_queue_items', [
            'count' => 6,
            'items' => $items,
        ], true);

        self::assertStringContainsString('Found 6 items', $presented['content']);
        self::assertStringContainsString('/products/156 (Completed) [#156]', $presented['content']);
        self::assertStringNotContainsString('Open Details', $presented['content']);
        self::assertCount(6, $presented['lines']);
        self::assertSame('/products/161 (Completed) [#161]', $presented['lines'][5]);
    }

    #[Test]
    public function aTruncatedQueueReportsTheRealTotal(): void
    {
        $items = [];
        for ($uid = 1; $uid <= 3; $uid++) {
            $items[] = ['uid' => $uid, 'path' => '/p/' . $uid, 'status' => 'Completed'];
        }

        $presented = $this->createPresenter()->present('t3cs_list_queue_items', [
            'count' => 3,
            'totalMatched' => 706,
            'truncated' => true,
            'items' => $items,
        ], true);

        self::assertStringContainsString('Found 706 items', $presented['content']);
        self::assertStringContainsString('706 items match. The first 3 are shown.', $presented['content']);
        self::assertCount(3, $presented['lines']);
    }

    #[Test]
    public function otherLongListsStillPointAtDetails(): void
    {
        $rows = [];
        for ($uid = 1; $uid <= 6; $uid++) {
            $rows[] = ['uid' => $uid, 'header' => 'Element ' . $uid];
        }

        $presented = $this->createPresenter()->present('content_list', $rows, true);

        self::assertStringContainsString('Open Details for the full list (6 total).', $presented['content']);
        self::assertSame([], $presented['lines']);
    }

    #[Test]
    public function aSyncResultNamesTheScopeFromTheTool(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');

        $one = $this->createPresenter($ai)->present('t3cs_sync_datasource', [
            'success' => true,
            'scope' => 'one',
            'mode' => 'request',
            'name' => 'Sitemap',
            'dataId' => 1,
            'message' => 'Sync requested.',
        ], true);
        $all = $this->createPresenter($ai)->present('t3cs_sync_datasource', [
            'success' => true,
            'scope' => 'all',
            'mode' => 'request',
            'sourcesRequested' => 14,
            'message' => 'Sync requested for all sources.',
        ], true);

        self::assertStringStartsWith('Sync was requested for "Sitemap".', $one['content']);
        self::assertStringStartsWith('Sync was requested for all 14 data sources.', $all['content']);
        self::assertStringContainsString('next scheduler run', $one['content']);
        self::assertStringContainsString('does not know the new content', $all['content']);
    }

    #[Test]
    public function searchSettingsReadListsTheMainFieldsAndSkipsThePassword(): void
    {
        $presented = $this->createPresenter()->present('t3as_search_settings_get', [
            'operation' => 'get',
            'rootPageId' => 1,
            'settings' => [
                'enableAiSearch' => 0,
                'searchEngine' => 'sitecontent',
                'resultStyle' => 'longAnswer',
                'instructions' => '<p>&nbsp;</p>',
                'predefinedQuestions' => 1,
                'questionsLimit' => 5,
                'widgetMode' => 'modal-box',
                'solr_password' => 'secret',
            ],
        ], true);

        self::assertStringContainsString('AI Search is switched off.', $presented['content']);
        self::assertStringContainsString('The search engine is sitecontent.', $presented['content']);
        self::assertStringContainsString('The result style is longAnswer.', $presented['content']);
        self::assertStringContainsString('Instructions are not set.', $presented['content']);
        self::assertStringContainsString('Predefined questions are on, up to 5.', $presented['content']);
        self::assertStringContainsString('The widget mode is modal-box.', $presented['content']);
        self::assertStringNotContainsString('secret', $presented['content']);
        self::assertStringNotContainsString('solr_password', $presented['content']);
        self::assertSame($presented['content'], $presented['summary']);
    }

    #[Test]
    public function usageAnalyticsReadShowsTheCounts(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');
        $presented = $this->createPresenter($ai)->present('t3cs_usage_analytics_summary', [
            'period' => 'custom',
            'totalSearchCount' => 0,
            'totalChatCount' => 4,
            'feedbackPositiveCount' => 1,
            'feedbackNegativeCount' => 0,
        ], true);

        self::assertSame(
            'Usage for custom: 0 searches, 4 chatbot messages, 1 positive and 0 negative feedback.',
            $presented['content'],
        );
        self::assertSame($presented['content'], $presented['summary']);
    }

    #[Test]
    public function usageAnalyticsReadShowsTheDateRange(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');
        $presented = $this->createPresenter($ai)->present('t3cs_usage_analytics_summary', [
            'period' => 'this_month',
            'periodFrom' => '2026-10-01',
            'periodTo' => '2026-10-30',
            'totalSearchCount' => 12,
            'totalChatCount' => 22,
            'feedbackPositiveCount' => 3,
            'feedbackNegativeCount' => 1,
        ], true);

        self::assertSame(
            'Usage from 2026-10-01 to 2026-10-30: 12 searches, 22 chatbot messages, 3 positive and 1 negative feedback.',
            $presented['content'],
        );
        self::assertStringNotContainsString('July', $presented['content']);
        self::assertStringNotContainsString('August', $presented['content']);
    }

    #[Test]
    public function usageAnalyticsReadSplitsSearchAndChatbotFeedback(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');
        $presented = $this->createPresenter($ai)->present('t3cs_usage_analytics_summary', [
            'period' => 'this_month',
            'periodFrom' => '2026-10-01',
            'periodTo' => '2026-10-30',
            'totalSearchCount' => 232,
            'totalChatCount' => 1052,
            'feedbackPositiveCount' => 20,
            'feedbackNegativeCount' => 15,
            'searchFeedbackPositiveCount' => 1,
            'searchFeedbackNegativeCount' => 5,
            'chatbotFeedbackPositiveCount' => 19,
            'chatbotFeedbackNegativeCount' => 13,
        ], true);

        self::assertStringContainsString('15 negative feedback', $presented['content']);
        self::assertStringContainsString('Search feedback: 1 positive, 5 negative', $presented['content']);
        self::assertStringContainsString('Chatbot feedback: 19 positive, 13 negative', $presented['content']);
    }

    #[Test]
    public function chatbotListNamesEachBot(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');
        $presented = $this->createPresenter($ai)->present('t3ac_chatbot_list', [
            'total' => 1,
            'summary' => '1 chatbot(s), 1 on the site of page 1.',
            'items' => [
                [
                    'chatbotUid' => 1,
                    'title' => 'AI Chatbot',
                    'active' => true,
                    'siteRootPageId' => 1,
                    'onThisSite' => true,
                ],
            ],
        ], true);

        self::assertStringContainsString('AI Chatbot (uid 1) – active', $presented['content']);
        self::assertStringContainsString('this site', $presented['content']);
        self::assertSame($presented['content'], $presented['summary']);
    }

    #[Test]
    public function chatbotSettingsReadSkipsLegacyCriticalFields(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');
        $presented = $this->createPresenter($ai)->present('t3ac_chatbot_settings_get', [
            'operation' => 'get',
            'chatbotUid' => 1,
            'settings' => [
                'uid' => 1,
                'title' => 'AI Chatbot',
                'active' => 1,
                'first_message' => 'Hi, how can I help you?',
                'color' => '#1a73e8',
                'position' => 'right',
                'chatbot_language' => '0',
                'chatbot_root_page' => 1,
                'instructions' => '',
                'model' => '',
                'role' => '',
                'root_page' => 0,
            ],
        ], true);

        self::assertStringContainsString('AI Chatbot (uid 1) is active.', $presented['content']);
        self::assertStringContainsString('Welcome message', $presented['content']);
        self::assertStringContainsString('Chat transcripts are not emailed.', $presented['content']);
        self::assertStringNotContainsString('critical', mb_strtolower($presented['content']));
        self::assertStringNotContainsString('model', mb_strtolower($presented['content']));
        self::assertStringNotContainsString('role', mb_strtolower($presented['content']));
        self::assertSame($presented['content'], $presented['summary']);
    }

    #[Test]
    public function chatbotSettingsReadNamesTranscriptsAndVisitorLanguage(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');
        $presented = $this->createPresenter($ai)->present('t3ac_chatbot_settings_get', [
            'operation' => 'get',
            'chatbotUid' => 1,
            'settings' => [
                'uid' => 1,
                'title' => 'AI Chatbot',
                'active' => 1,
                'first_message' => 'Hi',
                'chatbot_language' => '0',
                'answer_in_visitor_language' => 1,
                'enable_email_transcript' => 1,
                'email_transcript_from' => 'support@example.com',
                'instructions' => '',
            ],
        ], true);

        self::assertStringContainsString('visitor\'s language', $presented['content']);
        self::assertStringNotContainsString('Default language id', $presented['content']);
        self::assertStringContainsString('Chat transcript emails are switched on', $presented['content']);
        self::assertStringContainsString('support@example.com', $presented['content']);
        self::assertStringNotContainsString('not emailed', $presented['content']);
    }

    #[Test]
    public function aFailedQueueRowIncludesTheErrorMessage(): void
    {
        $presented = $this->createPresenter()->present('t3cs_list_queue_items', [
            'count' => 1,
            'items' => [[
                'uid' => 42,
                'path' => '/makeup/blush',
                'status' => 'Failed',
                'errorMessage' => 'HTTP 404 while fetching the page',
            ]],
        ], true);

        self::assertStringContainsString('/makeup/blush (Failed) [#42]', $presented['content']);
        self::assertStringContainsString('HTTP 404 while fetching the page', $presented['content']);
    }


    #[Test]
    public function syncImmediateSaysQueuedNotFullyDone(): void
    {
        $presented = $this->createPresenter()->present('t3cs_sync_datasource', [
            'success' => true,
            'scope' => 'one',
            'mode' => 'immediate',
            'name' => 'QA Gap Queue Src',
            'syncStats' => ['queued' => 32],
        ], true);

        self::assertStringContainsString('queued for training', $presented['content']);
        self::assertStringContainsString('32', $presented['content']);
        self::assertStringContainsString('Pending', $presented['content']);
        self::assertStringNotContainsString('fully completed', mb_strtolower($presented['content']));
    }

    #[Test]
    public function schedulerGetFormatsUnixTimestampsAsUtcDatesWithoutLlm(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');

        $presented = $this->createPresenter($ai)->present('scheduler_get', [
            'uid' => 1,
            'description' => 'Indexer',
            'tasktype' => 'TYPO3\\CMS\\Scheduler\\Task\\CachingFrameworkGarbageCollectionTask',
            'disable' => 0,
            'nextexecution' => 1793169000,
            'lastexecution_time' => 1793167623,
            'lastexecution_failure' => '',
        ], true);

        self::assertStringContainsString('Indexer (uid 1) is enabled.', $presented['content']);
        // Same Unix values as the QA ticket; formatted as real UTC (not invented June 2027).
        self::assertStringContainsString('Next run 2026-10-28 06:30:00 UTC.', $presented['content']);
        self::assertStringContainsString('Last run 2026-10-28 06:07:03 UTC.', $presented['content']);
        self::assertStringNotContainsString('2027', $presented['content']);
        self::assertStringNotContainsString('placeholder', mb_strtolower($presented['content']));
        self::assertSame($presented['content'], $presented['summary']);
    }


    #[Test]
    public function datasourceListIsPresentedWithoutLlmAndWithFormattedFacts(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');

        $presented = $this->createPresenter($ai)->present('t3cs_list_datasources', [
            'rootPageId' => 48,
            'count' => 3,
            'datasources' => [
                [
                    'uid' => 9, 'name' => 'Sugar', 'status' => 'completed', 'isActive' => false,
                    'interval' => '*/5 * * * *', 'embeddedChunks' => 3729,
                    'queue' => ['pending' => 0, 'processing' => 0, 'completed' => 566, 'failed' => 0],
                    'crdate' => 1792066272, 'tstamp' => 1797333430,
                ],
                [
                    'uid' => 16, 'name' => 'boat-articles', 'status' => 'completed', 'isActive' => true,
                    'interval' => '0 */1 * * *', 'embeddedChunks' => 606,
                    'queue' => ['pending' => 1, 'processing' => 0, 'completed' => 120, 'failed' => 0],
                    'crdate' => 1797323661, 'tstamp' => 1797324850,
                ],
                [
                    'uid' => 15, 'name' => 'boat-blogs', 'status' => 'completed', 'isActive' => true,
                    'interval' => '0 0 * * 0', 'embeddedChunks' => 1318,
                    'queue' => ['pending' => 0, 'processing' => 0, 'completed' => 6, 'failed' => 0],
                    'crdate' => 1797323661, 'tstamp' => 1797323910,
                ],
            ],
            'inactiveNotShown' => 4,
        ], true);

        $content = $presented['content'];
        self::assertNull($presented['llmSummary']);
        self::assertStringContainsString('3 data source(s) for site root 48: 2 active, 1 inactive.', $content);
        self::assertStringContainsString('- Sugar (uid 9): inactive, status completed, 3729 embedded chunks, queue items: 566 completed, 0 pending, 0 processing, 0 failed, syncs every 5 minutes, last update 2026-12-15 11:17:10 UTC.', $content);
        self::assertStringContainsString('606 embedded chunks, queue items: 120 completed, 1 pending, 0 processing, 0 failed, syncs hourly', $content);
        self::assertStringContainsString('syncs weekly on Sunday at 00:00', $content);
        self::assertStringContainsString('4 switched-off data source(s) are not in this list.', $content);
        self::assertDoesNotMatchRegularExpression('/\b1\d{9}\b/', $content);
    }

    #[Test]
    public function trainingSummaryUsesTheToolsOwnMessageWithoutLlm(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');
        $message = 'Queue is clear. 6775 chunks are trained across 5 active sources. 0 queue items are waiting.';

        $presented = $this->createPresenter($ai)->present('t3cs_training_summary', [
            'rootPageId' => 48,
            'totals' => ['queueCompleted' => 964, 'embeddedChunks' => 6775],
            'message' => $message,
        ], true);

        self::assertSame($message, $presented['content']);
        self::assertNull($presented['llmSummary']);
    }

    #[Test]
    public function predefinedQuestionsAreListedInASentenceWithoutLlm(): void
    {
        $ai = $this->createMock(AiServiceInterface::class);
        $ai->expects(self::never())->method('complete');

        $presented = $this->createPresenter($ai)->present('t3as_list_predefined_questions', [
            'count' => 2,
            'questions' => [
                ['uid' => 1, 'title' => 'TEST'],
                ['uid' => 2, 'title' => 'Is T3AF open source?'],
            ],
        ], true);
        self::assertSame('2 predefined question(s): "TEST" (uid 1), "Is T3AF open source?" (uid 2).', $presented['content']);

        $empty = $this->createPresenter($ai)->present('t3as_list_predefined_questions', [
            'count' => 0,
            'questions' => [],
        ], true);
        self::assertSame('There are no predefined questions yet.', $empty['content']);
    }

}
