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

namespace NITSAN\NsT3AF\Agent\Service;

use NITSAN\NsT3AF\Agent\Contract\AgentToolTurnExecutorInterface;
use NITSAN\NsT3AF\Domain\Model\Provider;
use NITSAN\NsT3AF\Domain\Repository\ProviderLookupInterface;
use NITSAN\NsT3AF\Mcp\Dto\PreviewResult;
use NITSAN\NsT3AF\Mcp\Enum\ToolSeverity;
use NITSAN\NsT3AF\Mcp\Exception\NoChangeRequiredException;
use NITSAN\NsT3AF\Mcp\Exception\UnsupportedPlanException;
use NITSAN\NsT3AF\Mcp\Service\Backend\McpPlaygroundService;
use NITSAN\NsT3AF\Mcp\Service\McpModeResolver;
use NITSAN\NsT3AF\Mcp\Service\McpToolIntrospectorService;
use NITSAN\NsT3AF\Mcp\Service\RecordsApply\RecordsApplyFileAccess;
use NITSAN\NsT3AF\Mcp\Tool\Result\ToolPlan;
use NITSAN\NsT3AF\Service\SiteStorageContext;
use NITSAN\NsT3AF\Settings\ExtensionSettingsService;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Shared tool-turn execution for slash/@ fast paths and NL orchestration.
 *
 * @internal
 */
final readonly class AgentToolTurnProcessor implements AgentToolTurnExecutorInterface
{
    /** Characters of a tool response kept in the stored trace. */
    private const TRACE_RESPONSE_CHARS = 1500;

    /** Queue tools whose rows are read for the whole site, so a draft workspace must not add to them. */
    private const SITE_WIDE_QUEUE_TOOLS = [
        't3ai_mass_seo_queue_add',
        't3ai_mass_translation_queue_add',
    ];

    /**
     * A missing id is asked as buttons. The value is the argument the button fills.
     *
     * @var array<string, string>
     */
    private const CHOICE_ARGUMENT = [
        't3cs_list_queue_items' => 'dataId',
        't3cs_reset_failed_queue_item' => 'dataId',
        't3cs_sync_datasource' => 'dataId',
        't3cs_save_datasource' => 'dataId',
        't3ac_chatbot_settings' => 'chatbotUid',
        't3ac_chatbot_settings_get' => 'chatbotUid',
    ];

    /** @var array<string, string> */
    private const SOURCE_QUESTION = [
        't3cs_list_queue_items' => 'agent.queue.whichSource',
        't3cs_reset_failed_queue_item' => 'agent.source.whichReset',
        't3cs_sync_datasource' => 'agent.source.whichSync',
        't3cs_save_datasource' => 'agent.source.whichUpdate',
    ];

    /** Site root is filled only when the tool already takes rootPageId and the caller left it empty. */
    private const ROOT_PAGE_TOOLS = [
        't3cs_list_datasources',
        't3cs_training_summary',
        't3cs_usage_analytics_summary',
        't3cs_sync_datasource',
        't3cs_save_datasource',
        't3as_search_settings',
        't3as_search_settings_get',
        't3as_list_predefined_questions',
        't3as_predefined_questions_create',
    ];

    /**
     * These tables are not versioned. A workspace id on the card does not change the stored row.
     * Versioned tools, including t3as_predefined_questions_create, keep the editor's workspace.
     */
    private const WORKSPACE_EXEMPT_TOOLS = [
        't3cs_list_datasources',
        't3cs_training_summary',
        't3cs_usage_analytics_summary',
        't3cs_sync_datasource',
        't3cs_save_datasource',
        't3as_search_settings',
        't3as_search_settings_get',
    ];

    /** Tools that create pages under a parent page (argument parentPageId). */
    private const PARENT_PAGE_TOOLS = [
        't3ai_create_page_simple',
        't3ai_create_page_advanced',
        't3ai_create_page_structure',
        't3ai_create_blog_simple',
        't3ai_create_blog_advanced',
    ];

    public function __construct(
        private PermittedActionProvider $permittedActionProvider,
        private AgentDemandCounter $demandCounter,
        private AgentEntitlementExplanation $entitlementExplanation,
        private AgentGovernanceGuard $governanceGuard,
        private AgentTurnRepository $turnRepository,
        private AgentDraftService $draftService,
        private AgentDraftSession $draftSession,
        private AgentToolPlanResolver $toolPlanResolver,
        private McpPlaygroundService $playgroundService,
        private AgentToolResultPresenter $toolResultPresenter,
        private AgentSchedulerHandoff $schedulerHandoff,
        private AgentAuditLogger $auditLogger,
        private AgentToolEditorLabelService $editorLabelService,
        private AgentTranslator $translator,
        private McpToolIntrospectorService $toolIntrospector,
        private ?AgentMediaPreviewService $mediaPreviews = null,
        private ?AgentWorkspaceTarget $workspaceTarget = null,
    ) {}

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $body
     * @return array{role: string, content: string, meta: array<string, mixed>}
     */
    public function execute(
        string $toolName,
        array $context,
        array $body,
        BackendUserAuthentication $user,
        string $correlationId,
    ): array {
        $catalog = $this->permittedActionProvider->buildCatalog();
        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        $userMessage = trim((string) ($body['userMessage'] ?? ''));
        $requestText = $userMessage . ' ' . trim((string) ($body['requestQuery'] ?? ''));
        $arguments = self::tuneChatbotArguments($toolName, $arguments, $userMessage !== '' ? $userMessage : $requestText);
        $history = is_array($body['conversationHistory'] ?? null) ? array_values($body['conversationHistory']) : [];
        $arguments = self::tuneDatasourceArguments(
            $toolName,
            $arguments,
            $userMessage !== '' ? $userMessage : $requestText,
            $history,
        );
        $arguments = self::tuneUsagePeriodArguments(
            $toolName,
            $arguments,
            $userMessage !== '' ? $userMessage : $requestText,
        );
        $body['arguments'] = $arguments;
        if (in_array($toolName, ['t3as_predefined_questions_create', 't3as_list_predefined_questions'], true)) {
            $qaCreate = self::qaAnswersCreateRequest($requestText);
            if ($qaCreate !== null) {
                $body['arguments'] = $qaCreate['arguments'];

                return $this->execute('t3cs_save_datasource', $context, $body, $user, $correlationId);
            }
        }
        $syncedAll = $this->forceSyncOfEverySource($toolName, $body, $context, $user, $correlationId);
        if ($syncedAll !== null) {
            return $syncedAll;
        }
        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : $arguments;
        if ($toolName === 't3aa_get_file_metadata') {
            $history = is_array($body['conversationHistory'] ?? null) ? array_values($body['conversationHistory']) : [];
            $arguments = self::withChosenFile($arguments, self::openQuestionMeta($history), trim((string) ($body['userMessage'] ?? '')));
            // A number in the named file ("…_629764.jpeg") is not its uid.
            $arguments = self::withRequestedFileName(
                $arguments,
                trim((string) ($body['requestQuery'] ?? '')),
                null,
                $history,
            );
            $body['arguments'] = $arguments;
            $fileChoice = $this->fileChoiceTurn($arguments, $toolName, $correlationId);
            if ($fileChoice !== null) {
                return $fileChoice;
            }
        }
        $reroutedTool = $this->rerouteWriteTableTool($toolName, $arguments, $catalog);
        if ($reroutedTool !== null) {
            $body['arguments'] = $reroutedTool['arguments'];

            return $this->execute($reroutedTool['tool'], $context, $body, $user, $correlationId);
        }

        $rawTool = $this->findRawTool($toolName);
        if ($rawTool !== null && $this->permittedActionProvider->isHiddenFromAgent($rawTool)) {
            $this->auditLogger->logToolInvocation($correlationId, $toolName, $arguments, false, 0, 'not_available_in_agent');
            $hiddenMessage = $toolName === 't3aa_get_file_for_metadata'
                ? 't3aa_get_file_for_metadata is not available in the AI Agent. Call t3aa_get_file_metadata with the same fileUid; it returns public_url. Do not invent a URL.'
                : $this->translator->translate('agent.turn.notAvailableInAgent', [$toolName]);

            return [
                'role' => 'assistant',
                'content' => $hiddenMessage,
                'meta' => [
                    'type' => 'error',
                    'tool' => $toolName,
                    'correlationId' => $correlationId,
                    'agentHidden' => true,
                ],
            ];
        }

        $tool = $this->findTool($catalog, $toolName);
        if ($tool === null) {
            return [
                'role' => 'assistant',
                'content' => $this->translator->translate('agent.turn.unknownTool', [$toolName]),
                'meta' => ['type' => 'error', 'correlationId' => $correlationId],
            ];
        }

        // Content blocked for the group: the generic record tools must not read the same table.
        $tool = $this->contentTableLock($tool, $arguments, $catalog) ?? $tool;

        if (($tool['executable'] ?? false) !== true) {
            // A refused call is part of the audit trail too: the log shows what the editor tried and was denied.
            $this->auditLogger->logToolInvocation($correlationId, (string) ($tool['name'] ?? $toolName), $arguments, false, 0, 'not_permitted');
            $this->demandCounter->recordActivation(
                (string) ($tool['ownerExtensionKey'] ?? ''),
                (string) ($tool['name'] ?? ''),
                (int) ($user->user['uid'] ?? 0),
            );

            return [
                'role' => 'assistant',
                'content' => $this->entitlementExplanation->buildMessage($tool),
                'meta' => array_merge(
                    $this->entitlementExplanation->buildMeta($tool),
                    ['correlationId' => $correlationId],
                ),
            ];
        }

        $toolCallCount = $this->turnRepository->incrementToolCalls($correlationId);
        $guard = $this->governanceGuard->evaluateTurnGuard($toolCallCount);
        $this->turnRepository->updateGuardState($correlationId, $guard['level']);
        if (!$guard['allowed']) {
            return [
                'role' => 'assistant',
                'content' => (string) $guard['message'],
                'meta' => [
                    'type' => 'turn_guard_abort',
                    'correlationId' => $correlationId,
                    'toolCallCount' => $toolCallCount,
                    'orchestratorPause' => true,
                ],
            ];
        }

        $choiceTurn = $this->choiceTurnBeforeRun($toolName, $body, $context, $catalog, $correlationId, $user);
        if ($choiceTurn !== null) {
            return $choiceTurn;
        }

        if ($toolName === 't3as_search_settings' && !self::isSearchSettingsOperation($body['arguments'] ?? null)) {
            return $this->queueNotice($this->translator->translate('agent.search.operationNotSupported'), $correlationId);
        }
        $searchRead = $this->searchSettingsReadTool($toolName, $body, $catalog);
        if ($searchRead !== null) {
            $tool = $searchRead;
        }
        if ($toolName === 't3ac_chatbot_settings' && !self::isChatbotSettingsOperation($body['arguments'] ?? null)) {
            return $this->queueNotice($this->translator->translate('agent.chatbot.operationNotSupported'), $correlationId);
        }
        $chatbotRead = $this->chatbotSettingsReadTool($toolName, $body, $catalog);
        if ($chatbotRead !== null) {
            $tool = $chatbotRead;
            $toolName = (string) ($tool['name'] ?? $toolName);
        }

        $severity = $this->effectiveSeverity($tool, $body);
        $isDualMode = ($tool['dualMode'] ?? false) === true || ($rawTool['dualMode'] ?? false) === true;
        $isPreviewable = ($tool['previewable'] ?? false) === true || ($rawTool['previewable'] ?? false) === true;

        // Read DualMode: native execute, no suggestions card.
        if ($isDualMode && $severity === ToolSeverity::Read->value) {
            return $this->processNativeReadTurn($tool, $context, $body, $user, $correlationId, $toolCallCount, $guard);
        }

        // Write DualMode + Previewable: native preview → suggestions meta (apply in Phase 5).
        if ($isDualMode && $isPreviewable && ($severity === ToolSeverity::Write->value || $severity === ToolSeverity::Destructive->value)) {
            $previewMessage = $this->processPreviewToolTurn($tool, $context, $body, $severity, $correlationId);
            $this->applyTurnGuardMeta($previewMessage['meta'], $guard['message']);
            $previewMessage['meta']['toolCallCount'] = $toolCallCount;

            return $previewMessage;
        }

        if ($severity === ToolSeverity::Write->value || $severity === ToolSeverity::Destructive->value) {
            $draftMessage = $this->processWriteToolTurn($tool, $context, $body, $severity, $correlationId);
            $draftMessage['meta']['correlationId'] = $correlationId;
            $this->applyTurnGuardMeta($draftMessage['meta'], $guard['message']);

            return $draftMessage;
        }

        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        $arguments = $this->mergeContextArguments(
            $arguments,
            $context,
            (string) ($tool['name'] ?? ''),
            (string) ($body['provider'] ?? ''),
            self::requestTextFromBody($body),
        );

        $result = $this->playgroundService->invoke($tool['name'], $arguments);
        $invokeSuccess = (bool) ($result['success'] ?? false);
        $this->auditLogger->logToolInvocation(
            $correlationId,
            (string) $tool['name'],
            $arguments,
            $invokeSuccess,
            (int) ($result['latencyMs'] ?? 0),
            $invokeSuccess ? null : 'tool_failed',
        );
        $trace = $this->buildToolTrace(
            (string) $tool['name'],
            $arguments,
            $result,
            $invokeSuccess,
            $user,
        );

        $pageId = (int) ($context['pageId'] ?? 0);
        $presented = $this->toolResultPresenter->present(
            (string) $tool['name'],
            $result['result'] ?? null,
            $invokeSuccess,
            (string) ($result['message'] ?? ''),
            $pageId > 0 ? $pageId : null,
            // Inside the agent loop the model reads the data itself; an extra summary call only costs time.
            // With PII masking on, the raw record data must not be sent to the provider for a summary at all.
            ($body['skipLlmSummary'] ?? false) !== true && !$this->governanceGuard->requiresPiiMasking($user),
        );

        $presented = $this->maskPresented($user, $presented);
        $content = (string) $presented['content'];
        $facts = $presented['facts'];
        $details = $presented['details'];

        $meta = [
            'type' => 'tool_result',
            'tool' => $tool['name'],
            'toolCallLabel' => $this->editorLabelService->resolve($tool),
            'autoRan' => $severity === ToolSeverity::Read->value,
            'severity' => $severity,
            'severityLabel' => (string) ($tool['severityLabel'] ?? ''),
            'success' => (bool) $presented['success'],
            'summary' => (string) $presented['summary'],
            'llmSummary' => $presented['llmSummary'],
            'facts' => $facts,
            'error' => $presented['error'],
            'latencyMs' => (int) ($result['latencyMs'] ?? 0),
            'readWithoutConfirmation' => true,
            'correlationId' => $correlationId,
            'toolCallCount' => $toolCallCount,
            'trace' => $trace,
        ];
        $this->applyTurnGuardMeta($meta, $guard['message']);
        if ($details !== null) {
            $meta['details'] = $details;
        }
        if ($presented['previews'] !== []) {
            $meta['previews'] = $presented['previews'];
        }
        $meta = $this->withPresentedLines($meta, $presented);

        $handoff = $this->schedulerHandoff->buildHandoffMeta(
            $tool,
            $arguments,
            $user,
            (bool) $presented['success'],
        );
        if ($handoff !== null) {
            $meta['schedulerHandoff'] = $handoff;
        }

        return [
            'role' => 'assistant',
            'content' => $content,
            'meta' => $meta,
        ];
    }

    /**
     * record_search / record_count on tt_content read what content_list/content_get/content_search read.
     * When the group blocks those, return the locked content tool so the editor gets the group message.
     *
     * @param array<string, mixed> $tool
     * @param array<string, mixed> $arguments
     * @param array{executable: list<array<string, mixed>>, locked: list<array<string, mixed>>} $catalog
     * @return array<string, mixed>|null
     */
    private function contentTableLock(array $tool, array $arguments, array $catalog): ?array
    {
        if (!in_array((string) ($tool['name'] ?? ''), ['record_search', 'record_count'], true)) {
            return null;
        }
        if (strtolower(trim((string) ($arguments['tableName'] ?? ''))) !== 'tt_content') {
            return null;
        }
        foreach ($catalog['locked'] as $locked) {
            if (
                in_array((string) ($locked['name'] ?? ''), ['content_list', 'content_get', 'content_search'], true)
                && (string) ($locked['lockKind'] ?? '') === 'group'
            ) {
                return $locked;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findRawTool(string $toolName): ?array
    {
        foreach ($this->toolIntrospector->listTools() as $tool) {
            if ((string) ($tool['name'] ?? '') === $toolName) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $tool
     * @param array<string, mixed> $context
     * @param array<string, mixed> $body
     * @param array{allowed: bool, level: string, message: string|null} $guard
     * @return array{role: string, content: string, meta: array<string, mixed>}
     */
    private function processNativeReadTurn(
        array $tool,
        array $context,
        array $body,
        BackendUserAuthentication $user,
        string $correlationId,
        int $toolCallCount,
        array $guard,
    ): array {
        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        $arguments = $this->mergeContextArguments(
            $arguments,
            $context,
            (string) ($tool['name'] ?? ''),
            (string) ($body['provider'] ?? ''),
            self::requestTextFromBody($body),
        );

        $result = $this->playgroundService->invokeWithMode(
            (string) $tool['name'],
            $arguments,
            McpModeResolver::MODE_NATIVE,
        );
        $invokeSuccess = (bool) ($result['success'] ?? false);
        $this->auditLogger->logToolInvocation(
            $correlationId,
            (string) $tool['name'],
            $arguments,
            $invokeSuccess,
            (int) ($result['latencyMs'] ?? 0),
            $invokeSuccess ? null : 'tool_failed',
        );

        $pageId = (int) ($context['pageId'] ?? 0);
        $presented = $this->toolResultPresenter->present(
            (string) $tool['name'],
            $result['result'] ?? null,
            $invokeSuccess,
            (string) ($result['message'] ?? ''),
            $pageId > 0 ? $pageId : null,
            // Inside the agent loop the model reads the data itself; an extra summary call only costs time.
            // With PII masking on, the raw record data must not be sent to the provider for a summary at all.
            ($body['skipLlmSummary'] ?? false) !== true && !$this->governanceGuard->requiresPiiMasking($user),
        );

        $presented = $this->maskPresented($user, $presented);

        $meta = [
            'type' => 'tool_result',
            'tool' => $tool['name'],
            'toolCallLabel' => $this->editorLabelService->resolve($tool),
            'autoRan' => true,
            'severity' => ToolSeverity::Read->value,
            'severityLabel' => (string) ($tool['severityLabel'] ?? ''),
            'success' => (bool) $presented['success'],
            'summary' => (string) $presented['summary'],
            'llmSummary' => $presented['llmSummary'],
            'facts' => $presented['facts'],
            'error' => $presented['error'],
            'latencyMs' => (int) ($result['latencyMs'] ?? 0),
            'readWithoutConfirmation' => true,
            'correlationId' => $correlationId,
            'toolCallCount' => $toolCallCount,
            'routingMode' => McpModeResolver::MODE_NATIVE,
        ];
        $this->applyTurnGuardMeta($meta, $guard['message']);
        if ($presented['details'] !== null) {
            $meta['details'] = $presented['details'];
        }
        if ($presented['previews'] !== []) {
            $meta['previews'] = $presented['previews'];
        }
        $meta = $this->withPresentedLines($meta, $presented);

        return [
            'role' => 'assistant',
            'content' => (string) $presented['content'],
            'meta' => $meta,
        ];
    }

    /**
     * A disabled feature already tells the editor what to turn on. The preview-failed
     * wrapper would hide that behind “try again”.
     */
    private static function isFeatureDisabledMessage(string $message): bool
    {
        $lower = mb_strtolower(trim($message));

        return $lower !== '' && (str_contains($lower, 'turned off') || str_contains($lower, 'currently disabled'));
    }

    /**
     * @param array<string, mixed> $tool
     * @param array<string, mixed> $context
     * @param array<string, mixed> $body
     * @return array{role: string, content: string, meta: array<string, mixed>}
     */
    private function processPreviewToolTurn(
        array $tool,
        array $context,
        array $body,
        string $severity,
        string $correlationId,
    ): array {
        $toolName = (string) ($tool['name'] ?? '');
        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        $arguments = $this->mergeContextArguments(
            $arguments,
            $context,
            $toolName,
            (string) ($body['provider'] ?? ''),
            self::requestTextFromBody($body),
        );

        $requestQuery = trim((string) ($body['requestQuery'] ?? ''));
        if ($toolName === 't3aa_update_file_metadata') {
            $fileMetadata = $this->prepareFileMetadataTurn($arguments, $body, $requestQuery, $correlationId);
            if ($fileMetadata['turn'] !== null) {
                return $fileMetadata['turn'];
            }
            $arguments = $fileMetadata['arguments'];
        }
        $arguments = self::seoBatchSubpagesOfOpenPage($arguments, $toolName, $requestQuery);
        $arguments = self::openPageAsParent($arguments, (int) ($context['pageId'] ?? 0), $toolName, $requestQuery);
        $arguments = self::withEditorRequestAsStructurePrompt($arguments, $toolName, $requestQuery);
        $languageTurn = $this->unavailableLanguageTurn($toolName, $context, $requestQuery, $correlationId);
        if ($languageTurn !== null) {
            return $languageTurn;
        }
        $languageTurn = $this->ambiguousLanguageTurn($toolName, $context, trim((string) ($body['userMessage'] ?? '')) . ' ' . $requestQuery, $correlationId);
        if ($languageTurn !== null) {
            return $languageTurn;
        }
        $translateClarify = self::clarifyAmbiguousTranslateContent(
            $toolName,
            $arguments,
            (int) ($context['pageId'] ?? 0),
            $requestQuery,
            $correlationId,
        );
        if ($translateClarify !== null) {
            return $translateClarify;
        }
        $arguments = self::pinTranslateContentToOpenPage(
            $arguments,
            $toolName,
            (int) ($context['pageId'] ?? 0),
            $requestQuery,
        );
        $variants = max(1, min(5, (int) ($arguments['variants'] ?? 3)));
        unset($arguments['variants']);

        $result = $this->playgroundService->preview($toolName, $arguments, $variants);
        // A preview-only switch: saving writes exactly the fields on the card.
        unset($arguments['onlyFields']);
        if (($result['success'] ?? false) !== true || !$result['preview'] instanceof PreviewResult) {
            $failureDetail = AgentPermissionMessage::rewrite(
                (string) ($result['message'] ?? ''),
                $this->translator,
            );
            $this->auditLogger->logToolInvocation($correlationId, $toolName, $arguments, false, 0, mb_substr((string) ($result['message'] ?? ''), 0, 250));

            $content = self::isFeatureDisabledMessage($failureDetail)
                ? $failureDetail
                : $this->translator->translate(
                    'agent.turn.previewFailed',
                    [$this->editorLabelService->resolve($tool) ?: $toolName, $failureDetail],
                );

            return [
                'role' => 'assistant',
                'content' => $content,
                'meta' => [
                    'type' => 'error',
                    'tool' => $toolName,
                    'correlationId' => $correlationId,
                    'orchestratorPause' => true,
                ],
            ];
        }

        $preview = $result['preview'];
        $editorLabel = $this->editorLabelService->resolve($tool);
        $draftId = bin2hex(random_bytes(8));
        $this->draftSession->storeDraft($draftId, [
            'previewResult' => $preview->toArray(),
            'arguments' => $arguments,
            'severity' => $severity,
            'tool' => $toolName,
            'destructiveArmed' => false,
            'createdAt' => time(),
            'flow' => 'agent_preview',
        ]);

        $this->auditLogger->logToolInvocation(
            $correlationId,
            $toolName,
            array_merge($arguments, ['variants' => $variants, '_preview' => true]),
            true,
            (int) ($result['latencyMs'] ?? 0),
            null,
        );

        $summary = $preview->llmSummary !== ''
            ? $preview->llmSummary
            : $this->translator->translate('agent.suggestions.ready', [$editorLabel, (string) count($preview->variants)]);
        $summary .= $this->translationProviderNotice($toolName, $arguments, (string) ($body['requestQuery'] ?? ''));

        return [
            'role' => 'assistant',
            'content' => $summary,
            'meta' => [
                'type' => 'suggestions',
                'tool' => $toolName,
                'editorLabel' => $editorLabel,
                'severity' => $severity,
                'draftId' => $draftId,
                'suggestions' => $preview->toArray(),
                'previews' => $this->previewsForChange($arguments, $preview->target),
                'callCount' => $preview->callCount,
                'generationPath' => $preview->generationPath,
                'correlationId' => $correlationId,
                'latencyMs' => (int) ($result['latencyMs'] ?? 0),
                'orchestratorPause' => true,
            ],
        ];
    }

    /**
     * Before image texts are generated: ask which file when several share the requested name, and ask
     * before replacing texts the image already has. The editor's click on an option answers the question.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $body
     * @return array{arguments: array<string, mixed>, turn: array{role: string, content: string, meta: array<string, mixed>}|null}
     */
    private function prepareFileMetadataTurn(array $arguments, array $body, string $requestQuery, string $correlationId): array
    {
        $history = is_array($body['conversationHistory'] ?? null) ? array_values($body['conversationHistory']) : [];
        $reply = trim((string) ($body['userMessage'] ?? ''));
        $question = self::openQuestionMeta($history);
        $requestQuery = self::namedImageTextRequest($requestQuery, $history);

        $arguments = self::withChosenFile($arguments, $question, $reply);
        $arguments = self::withRequestedFileName($arguments, $requestQuery, null, $history);
        $fileChoice = $this->fileChoiceTurn($arguments, 't3aa_update_file_metadata', $correlationId);
        if ($fileChoice !== null) {
            return ['arguments' => $arguments, 'turn' => $fileChoice];
        }

        $givenByEditor = false;
        foreach (['altText', 'title', 'description'] as $key) {
            $value = trim((string) ($arguments[$key] ?? ''), " \t\n\r\0\x0B\"'“”„«»");
            // Text the model wrote itself is not used: the tool generates it from the image instead.
            if (
                $value === ''
                || !self::writtenInRequest($value, $requestQuery)
                // The file name itself ("photo.jpg") is not a text for the file.
                || preg_match('/^\S+\.[a-z0-9]{2,5}$/iu', $value) === 1
            ) {
                unset($arguments[$key]);
                continue;
            }
            $arguments[$key] = $value;
            $givenByEditor = true;
        }
        if ($givenByEditor) {
            // The card shows the editor's text next to the current one.
            return ['arguments' => $arguments, 'turn' => null];
        }

        $current = $this->currentFileMetadata($arguments);
        if ($current === null) {
            return ['arguments' => $arguments, 'turn' => null];
        }
        $filled = array_keys(array_filter($current['fields'], static fn(string $value): bool => trim($value) !== ''));
        if ($filled === []) {
            return ['arguments' => $arguments, 'turn' => null];
        }

        $asked = is_array($question['fileMetaOverwrite'] ?? null) ? $question['fileMetaOverwrite'] : [];
        if ((int) ($asked['fileUid'] ?? 0) === $current['fileUid'] && (int) ($asked['languageUid'] ?? -1) === $current['languageUid']) {
            $choices = is_array($asked['choices'] ?? null) ? $asked['choices'] : [];
            if (self::sameChoice($reply, (string) ($choices['keep'] ?? ''))) {
                $doneHistory = array_merge($history, [[
                    'role' => 'assistant',
                    'content' => '',
                    'meta' => [
                        'type' => 'suggestions',
                        'tool' => 't3aa_update_file_metadata',
                        'previews' => [['fileUid' => $current['fileUid'], 'name' => $current['fileName']]],
                    ],
                ]]);
                $nextNamed = self::nextRequestedFileName($requestQuery, $doneHistory);
                $nextMissing = self::nextMissingAltFile($doneHistory, $requestQuery);
                // The overwrite card is ask_clarification, so it does not mark the basename done.
                // Recurse with the synthetic suggestions or withRequestedFileName retargets file 1.
                $body['conversationHistory'] = $doneHistory;
                if ($nextNamed !== null) {
                    return $this->prepareFileMetadataTurn(['fileUrl' => $nextNamed], $body, $requestQuery, $correlationId);
                }
                if ($nextMissing !== null) {
                    return $this->prepareFileMetadataTurn(['fileUid' => $nextMissing['fileUid']], $body, $requestQuery, $correlationId);
                }

                return ['arguments' => $arguments, 'turn' => [
                    'role' => 'assistant',
                    'content' => $this->translator->translate('agent.fileMeta.kept', [$current['fileName']]),
                    'meta' => ['type' => 'nl_reply', 'correlationId' => $correlationId, 'orchestratorPause' => true],
                ]];
            }
            if (self::sameChoice($reply, (string) ($choices['fillEmpty'] ?? ''))) {
                $arguments['onlyFields'] = array_values(array_diff(array_keys($current['fields']), $filled));
            }

            // "Regenerate", or an answer in the editor's own words after which the model still prepares the change.
            return ['arguments' => $arguments, 'turn' => null];
        }

        $choices = ['regenerate' => $this->translator->translate('agent.fileMeta.option.regenerate')];
        if (count($filled) < count($current['fields'])) {
            $choices['fillEmpty'] = $this->translator->translate('agent.fileMeta.option.fillEmpty');
        }
        $choices['keep'] = $this->translator->translate('agent.fileMeta.option.keep');

        $lines = [];
        foreach ($current['fields'] as $key => $value) {
            $value = trim($value);
            $lines[] = sprintf(
                '- %s: %s',
                $this->translator->translate('agent.fileMeta.field.' . $key),
                $value !== '' ? mb_strimwidth($value, 0, 160, '…') : $this->translator->translate('agent.fileMeta.field.empty'),
            );
        }
        $languageLabel = self::languageTitle($current['languageUid']);

        return ['arguments' => $arguments, 'turn' => [
            'role' => 'assistant',
            'content' => $this->translator->translate('agent.fileMeta.overwriteQuestion', [
                $current['fileName'],
                $languageLabel !== '' ? ' (' . $languageLabel . ')' : '',
                implode("\n", $lines),
            ]),
            'meta' => [
                'type' => 'clarification',
                'tool' => 'ask_clarification',
                'options' => array_values($choices),
                'contentChoice' => true,
                'askedFor' => 't3aa_update_file_metadata',
                'fileMetaOverwrite' => [
                    'fileUid' => $current['fileUid'],
                    'languageUid' => $current['languageUid'],
                    'fileName' => $current['fileName'],
                    'choices' => $choices,
                ],
                'previews' => isset($this->mediaPreviews) ? $this->mediaPreviews->forRecord('sys_file', $current['fileUid']) : [],
                'correlationId' => $correlationId,
                'orchestratorPause' => true,
            ],
        ]];
    }

    /**
     * The editor's request, read once. requestQuery usually is the user message itself, or ends with it
     * after a short reply; gluing both would repeat every quote and value in the request.
     */
    public static function requestTextOfTurn(string $userMessage, string $requestQuery): string
    {
        $userMessage = trim($userMessage);
        $requestQuery = trim($requestQuery);
        if ($userMessage === '' || $requestQuery === $userMessage || str_ends_with($requestQuery, "\n" . $userMessage)) {
            return $requestQuery;
        }

        return trim($userMessage . ' ' . $requestQuery);
    }

    /**
     * Ask which datasource or chatbot to use when that id is missing. A call that already has the id
     * is left on its current path. Returns a question, or null after filling the only match onto $body.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $context
     * @param array{executable: list<array<string, mixed>>, locked: list<array<string, mixed>>} $catalog
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function choiceTurnBeforeRun(string $toolName, array &$body, array $context, array $catalog, string $correlationId, BackendUserAuthentication $user): ?array
    {
        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        $requestText = self::requestTextOfTurn(
            (string) ($body['userMessage'] ?? ''),
            (string) ($body['requestQuery'] ?? ''),
        );
        if (self::asksToDeleteDataSources($requestText)) {
            return $this->cannotDeleteDataSourcesTurn($correlationId);
        }
        if ($toolName === 't3cs_save_datasource') {
            $history = self::listOfMaps($body['conversationHistory'] ?? null);
            if (self::asksToSetDatasourceDescription($requestText)) {
                $described = $this->pinDescribedDatasource($arguments, $requestText, $context, $correlationId);
                if ($described !== null) {
                    return $described;
                }
                $body['arguments'] = $arguments;
            } elseif (self::asksToChangeDatasourceUsage($requestText, $history)) {
                $usage = $this->pinUsageDatasource($arguments, $requestText, $history, $context, $correlationId);
                if ($usage !== null) {
                    return $usage;
                }
                $body['arguments'] = $arguments;
            }
            $adjusted = $this->applyDatasourceCreateAdjustment($body, $requestText, $correlationId);
            if ($adjusted !== null) {
                return $adjusted;
            }
            $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : $arguments;
            if (self::asksToRenameADatasource($requestText)) {
                $arguments['operation'] = 'update';
                $renamed = self::renamedDatasourceName($requestText);
                if ($renamed !== '') {
                    $arguments['name'] = $renamed;
                }
                $this->pinDatasourceId($arguments, $requestText, $context, true);
                $body['arguments'] = $arguments;
            }
            // The interval the editor named is sent as that word, whatever cron the model wrote.
            $requestedInterval = self::requestedSyncInterval($requestText);
            if ($requestedInterval !== '') {
                $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : $arguments;
                if (trim((string) ($arguments['operation'] ?? '')) !== '') {
                    $arguments['interval'] = $requestedInterval;
                    $body['arguments'] = $arguments;
                }
            }
        }
        if ($toolName === 't3cs_reset_failed_queue_item' && (self::asksToRetryFailedTraining($requestText) || self::asksToResetAQueueItem($requestText))) {
            // A source the editor named in quotes is the one: a guessed data id is replaced.
            $this->pinDatasourceId($arguments, $requestText, $context, false, true);
            $body['arguments'] = $arguments;
        }
        if ($toolName === 't3cs_training_summary' && self::quotedNames($requestText) !== []) {
            $named = $this->datasourceRows($context, true);
            $uid = is_array($named) ? self::quotedSourceTarget($requestText, $named) : 0;
            if ($uid > 0) {
                $arguments['dataId'] = $uid;
                $body['arguments'] = $arguments;
            }
        }
        if ($toolName === 't3as_predefined_questions_create') {
            $answerTarget = self::addedAnswersTarget($requestText);
            if ($answerTarget !== null) {
                return $this->answersBelongOnSourceTurn($correlationId, $answerTarget);
            }
        }
        $detour = $this->chatbotSettingsDetour($toolName, $body, $catalog, $correlationId);
        if ($detour !== null) {
            return $detour;
        }
        $unsaved = $this->unsavedSourceFollowUp($toolName, $arguments, $body, $context, $correlationId);
        if ($unsaved !== null) {
            return $unsaved;
        }
        if ($toolName === 't3cs_sync_datasource') {
            if (self::asksAboutKnowledgeHealth($requestText) || self::asksAboutWrongChatbotAnswers($requestText)) {
                $body['arguments'] = ['rootPageId' => 0, 'dataId' => 0];

                return $this->execute('t3cs_training_summary', $context, $body, $user, $correlationId);
            }
            $named = $this->resolveNamedSync($arguments, $body, $context, $correlationId);
            if ($named !== null) {
                return $named;
            }
            $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : $arguments;
        }

        $sourceQuestion = self::SOURCE_QUESTION[$toolName] ?? null;
        if (
            $toolName === 't3cs_list_queue_items'
            && $this->sourceIdIsMissing($toolName, $arguments)
            && strcasecmp(trim((string) ($arguments['status'] ?? '')), 'Failed') === 0
        ) {
            $resolved = $this->resolveFailedQueueAcrossSources($context, $correlationId, $arguments);
            if ($resolved['turn'] !== null) {
                return $resolved['turn'];
            }
            $arguments['dataId'] = $resolved['dataId'];
            $body['arguments'] = $arguments;

            return null;
        }
        if ($sourceQuestion !== null && $this->sourceIdIsMissing($toolName, $arguments)) {
            $resolved = $this->resolveMissingQueueSource($context, $correlationId, $sourceQuestion, $toolName, $arguments);
            if ($resolved['turn'] !== null) {
                return $resolved['turn'];
            }
            $arguments['dataId'] = $resolved['dataId'];
            if ($toolName === 't3cs_sync_datasource') {
                $arguments['scope'] = 'one';
            }
            if ($toolName === 't3cs_save_datasource' && trim((string) ($arguments['operation'] ?? '')) === '') {
                $arguments['operation'] = 'update';
            }
            $body['arguments'] = $arguments;

            return null;
        }

        if (isset(self::CHOICE_ARGUMENT[$toolName]) && self::CHOICE_ARGUMENT[$toolName] === 'chatbotUid' && (int) ($arguments['chatbotUid'] ?? 0) <= 0) {
            $resolved = $this->resolveMissingChatbot($context, $correlationId, $toolName, $arguments);
            if ($resolved['turn'] !== null) {
                return $resolved['turn'];
            }
            $arguments['chatbotUid'] = $resolved['chatbotUid'];
            $body['arguments'] = $arguments;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function sourceIdIsMissing(string $toolName, array $arguments): bool
    {
        if ((int) ($arguments['dataId'] ?? 0) > 0) {
            return false;
        }
        if ($toolName === 't3cs_sync_datasource' && strtolower(trim((string) ($arguments['scope'] ?? 'one'))) === 'all') {
            return false;
        }
        if ($toolName === 't3cs_save_datasource' && strtolower(trim((string) ($arguments['operation'] ?? 'create'))) !== 'update') {
            return false;
        }

        return true;
    }

    /**
     * The editor pointed at a source that was never saved ("sync that one" after a failed create).
     * A named, existing source is not touched.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $body
     * @param array<string, mixed> $context
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function unsavedSourceFollowUp(string $toolName, array $arguments, array $body, array $context, string $correlationId): ?array
    {
        if (!in_array($toolName, ['t3cs_sync_datasource', 't3cs_save_datasource'], true)) {
            return null;
        }
        $operation = strtolower(trim((string) ($arguments['operation'] ?? '')));
        if ($toolName === 't3cs_save_datasource' && $operation !== 'update') {
            return null;
        }
        $history = self::listOfMaps($body['conversationHistory'] ?? null);
        $text = trim((string) ($body['userMessage'] ?? '')) . ' ' . trim((string) ($body['requestQuery'] ?? ''));
        $scopeAll = $toolName === 't3cs_sync_datasource' && strtolower(trim((string) ($arguments['scope'] ?? 'one'))) === 'all';
        $dataId = (int) ($arguments['dataId'] ?? 0);

        if (self::blocksFollowUpOfFailedCreate($text, $history)) {
            return $this->queueNotice($this->translator->translate('agent.source.notCreated'), $correlationId);
        }
        // Sync scope and a named source are resolved next. An unknown id is checked there,
        // so a quoted name can replace an invented id instead of stopping at "not found".
        if ($toolName === 't3cs_sync_datasource' || $scopeAll) {
            return null;
        }

        return $dataId > 0 ? $this->unknownSourceTurn($dataId, $context, $correlationId, self::blocksFollowUpOfFailedCreate($text, $history)) : null;
    }

    /**
     * "Only the sitemap" stays scope one. Two sources with the same name are a question.
     * An id that is not on this site is not drafted. Scope all stays only when the editor asked for every source.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $body
     * @param array<string, mixed> $context
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function resolveNamedSync(array $arguments, array &$body, array $context, string $correlationId): ?array
    {
        // A switched-off source can still be synced; it is not "not found".
        $sources = $this->datasourceRows($context, true);
        if ($sources === null) {
            return null;
        }
        $text = trim((string) ($body['userMessage'] ?? '')) . ' ' . trim((string) ($body['requestQuery'] ?? ''));
        $history = self::listOfMaps($body['conversationHistory'] ?? null);
        $ordinalUid = self::sourceUidFromOrdinal($text, self::datasourcesInLatestList($history));
        if ($ordinalUid > 0) {
            $arguments['scope'] = 'one';
            $arguments['dataId'] = $ordinalUid;
            $body['arguments'] = $arguments;

            return null;
        }
        $decision = self::namedSyncDecision(
            $text,
            $sources,
            (string) ($arguments['scope'] ?? 'one'),
            (int) ($arguments['dataId'] ?? 0),
        );
        if ($decision['action'] === 'use' || ($decision['action'] === 'keep' && $decision['scope'] === 'all')) {
            $arguments['scope'] = $decision['scope'];
            $arguments['dataId'] = $decision['dataId'];
            $body['arguments'] = $arguments;

            return null;
        }
        if ($decision['action'] === 'ask' && $decision['options'] !== []) {
            $pending = $arguments;
            $pending['scope'] = 'one';
            unset($pending['dataId']);

            return [
                'role' => 'assistant',
                'content' => $this->translator->translate('agent.source.whichSync'),
                'meta' => [
                    'type' => 'clarification',
                    'tool' => 'ask_clarification',
                    'options' => $decision['options'],
                    'contentChoice' => true,
                    'askedFor' => 't3cs_sync_datasource',
                    'pendingArguments' => $pending,
                    'correlationId' => $correlationId,
                    'orchestratorPause' => true,
                ],
            ];
        }
        if ($decision['action'] === 'notFound') {
            return $this->queueNotice(
                $this->translator->translate('agent.source.notFound', [$decision['dataId']]),
                $correlationId,
            );
        }

        return null;
    }

    /**
     * A source that was switched off is saved as hidden and is not in the default list.
     * Follow-ups on a named source (re-activate, rename, describe) ask for those too.
     *
     * @param array<string, mixed> $context
     * @return list<array<string, mixed>>|null null when the list could not be read
     */
    private function datasourceRows(array $context, bool $includeInactive = false): ?array
    {
        $rootPageId = $this->listingRootPageId($context);
        if ($rootPageId <= 0) {
            return null;
        }
        $arguments = ['rootPageId' => $rootPageId];
        if ($includeInactive) {
            $arguments['includeInactive'] = 1;
        }
        $payload = $this->invokePayload('t3cs_list_datasources', $arguments);
        if ($payload === null || (isset($payload['error']) && is_string($payload['error']))) {
            return null;
        }
        $sources = is_array($payload['datasources'] ?? null) ? $payload['datasources'] : [];
        $rows = [];
        foreach ($sources as $source) {
            if (is_array($source) && (int) ($source['uid'] ?? 0) > 0) {
                $rows[] = $source;
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $context
     */
    private function pinDatasourceId(array &$arguments, string $requestText, array $context, bool $rename, bool $quotedNameOwnsIt = false): void
    {
        if (!$rename) {
            // Include inactive sources: failed items often sit on a switched-off source.
            $withInactive = $this->datasourceRows($context, true);
            if (is_array($withInactive)) {
                $preferred = self::trainingSourceTarget($requestText, $withInactive);
                if ($preferred > 0) {
                    $arguments['dataId'] = $preferred;

                    return;
                }
            }
        }
        if ((int) ($arguments['dataId'] ?? 0) > 0) {
            if (!$quotedNameOwnsIt || self::quotedNames($requestText) === []) {
                return;
            }
            $named = $this->datasourceRows($context, true);
            $uid = is_array($named) ? self::quotedSourceTarget($requestText, $named) : 0;
            if ($uid > 0) {
                $arguments['dataId'] = $uid;
            }

            return;
        }
        $rows = $this->datasourceRows($context, $rename);
        if (!is_array($rows)) {
            return;
        }
        $uid = $rename
            ? self::datasourceRenameTarget($requestText, $rows)
            : self::trainingSourceTarget($requestText, $rows);
        if ($uid === 0 && !$rename) {
            $withInactive = $this->datasourceRows($context, true);
            if (is_array($withInactive) && count($withInactive) > count($rows)) {
                $uid = self::trainingSourceTarget($requestText, $withInactive);
            }
        }
        if ($uid > 0) {
            $arguments['dataId'] = $uid;
        }
    }

    /**
     * A quoted source name owns the description update. Another data id is not kept.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $context
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function pinDescribedDatasource(array &$arguments, string $requestText, array $context, string $correlationId): ?array
    {
        $rows = $this->datasourceRows($context, true);
        if ($rows === null) {
            return null;
        }
        $update = self::describedSourceUpdate($requestText, $rows);
        if ($update['status'] === 'missing') {
            $sentence = $this->translator->translate('agent.source.notNamed', [$update['name']]);
            if ($sentence === '' || $sentence === 'agent.source.notNamed') {
                $sentence = 'No data source is named "' . $update['name'] . '".';
            }

            return [
                'role' => 'assistant',
                'content' => $sentence,
                'meta' => ['type' => 'info', 'correlationId' => $correlationId, 'orchestratorPause' => true],
            ];
        }
        if ($update['status'] === 'ask') {
            return $this->sourceChoiceTurn($correlationId, 'agent.source.whichUpdate', 't3cs_save_datasource', $update['ids'], $rows, self::withRequestedInterval([
                'operation' => 'update',
                'description' => $update['description'],
            ], $requestText));
        }
        if ($update['status'] !== 'use') {
            return null;
        }
        $arguments = self::withRequestedInterval([
            'operation' => 'update',
            'dataId' => $update['dataId'],
            'description' => $update['description'],
        ], $requestText);

        return null;
    }

    /**
     * Who may use a source is that source's usage or active flag. AI Search stays as it is.
     *
     * @param array<string, mixed> $arguments
     * @param list<array<string, mixed>> $history
     * @param array<string, mixed> $context
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function pinUsageDatasource(array &$arguments, string $requestText, array $history, array $context, string $correlationId): ?array
    {
        $rows = $this->datasourceRows($context, true);
        if ($rows === null) {
            return null;
        }
        $named = self::explicitDatasourceUid($requestText);
        if ($named > 0) {
            // "uid 3" names the source. Words in the sentence do not override it, and an unknown id is
            // answered by the "not found" check next.
            $arguments = self::withRequestedInterval(array_merge(['operation' => 'update', 'dataId' => $named], self::datasourceUsageFields($requestText)), $requestText);

            return null;
        }
        $update = self::usageSourceUpdate($requestText, $history, $rows);
        $given = (int) ($arguments['dataId'] ?? 0);
        if ($update['status'] === 'ask' && $update['ids'] === [] && $given > 0 && isset(self::knownSources($rows)[$given])) {
            // No word names a source, so the source the model already chose on this site stays.
            $arguments = self::withRequestedInterval(array_merge(['operation' => 'update', 'dataId' => $given], self::datasourceUsageFields($requestText)), $requestText);

            return null;
        }
        if ($update['status'] === 'ask') {
            $pending = ['operation' => 'update'];
            foreach (['usageType', 'activate'] as $field) {
                if (array_key_exists($field, $update)) {
                    $pending[$field] = $update[$field];
                }
            }
            $pending = self::withRequestedInterval($pending, $requestText);
            if ($update['ids'] === []) {
                $arguments = $pending;
                $arguments['dataId'] = 0;

                return null;
            }

            return $this->sourceChoiceTurn($correlationId, 'agent.source.whichUpdate', 't3cs_save_datasource', $update['ids'], $rows, $pending);
        }
        if ($update['status'] !== 'use') {
            return null;
        }
        $arguments = ['operation' => 'update', 'dataId' => $update['dataId']];
        if (array_key_exists('usageType', $update)) {
            $arguments['usageType'] = $update['usageType'];
        }
        if (array_key_exists('activate', $update)) {
            $arguments['activate'] = $update['activate'];
        }
        $arguments = self::withRequestedInterval($arguments, $requestText);

        return null;
    }

    /**
     * @param list<int> $ids
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $pending
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function sourceChoiceTurn(string $correlationId, string $questionKey, string $toolName, array $ids, array $rows, array $pending): ?array
    {
        $known = self::knownSources($rows);
        $options = self::optionLabelsFor($ids, $known);
        if ($options === []) {
            return null;
        }
        $sentence = $this->translator->translate($questionKey);
        if ($sentence === '' || $sentence === $questionKey) {
            $sentence = 'Which data source should I update?';
        }

        return [
            'role' => 'assistant',
            'content' => $sentence,
            'meta' => [
                'type' => 'clarification',
                'tool' => 'ask_clarification',
                'options' => $options,
                'contentChoice' => true,
                'askedFor' => $toolName,
                'pendingArguments' => $pending,
                'correlationId' => $correlationId,
                'orchestratorPause' => true,
            ],
        ];
    }

    /**
     * A positive id that is not one of this site's sources does not become a draft.
     * When the source list cannot be read, the existing path stays.
     *
     * @param array<string, mixed> $context
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function unknownSourceTurn(int $dataId, array $context, string $correlationId, bool $afterFailedCreate): ?array
    {
        if ($dataId <= 0) {
            return null;
        }
        $known = $this->datasourceIds($context);
        if ($known === null || in_array($dataId, $known, true)) {
            return null;
        }
        $message = $afterFailedCreate
            ? $this->translator->translate('agent.source.notCreated')
            : $this->translator->translate('agent.source.notFound', [$dataId]);

        return $this->queueNotice($message, $correlationId);
    }

    /**
     * @param array<string, mixed> $context
     * @return list<int>|null null when the list could not be read
     */
    private function datasourceIds(array $context): ?array
    {
        $rootPageId = $this->listingRootPageId($context);
        if ($rootPageId <= 0) {
            return null;
        }
        // A switched-off source still exists: a follow-up on it is not "not found".
        $payload = $this->invokePayload('t3cs_list_datasources', ['rootPageId' => $rootPageId, 'includeInactive' => 1]);
        if ($payload === null || (isset($payload['error']) && is_string($payload['error']))) {
            return null;
        }
        $sources = is_array($payload['datasources'] ?? null) ? $payload['datasources'] : [];
        $ids = [];
        foreach ($sources as $source) {
            if (is_array($source) && (int) ($source['uid'] ?? 0) > 0) {
                $ids[] = (int) $source['uid'];
            }
        }

        return $ids;
    }

    /**
     * Chatbot settings are not data sources or AI Search settings.
     * A locked chatbot tool answers with its own message, whichever tool was called.
     *
     * @param array<string, mixed> $body
     * @param array{executable: list<array<string, mixed>>, locked: list<array<string, mixed>>} $catalog
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function chatbotSettingsDetour(string $toolName, array $body, array $catalog, string $correlationId): ?array
    {
        $text = trim((string) ($body['userMessage'] ?? '')) . ' ' . trim((string) ($body['requestQuery'] ?? ''));
        $locked = null;
        foreach ($catalog['locked'] as $tool) {
            if ((string) ($tool['name'] ?? '') === 't3ac_chatbot_settings_get') {
                $locked = $tool;
                break;
            }
        }
        if ($locked === null) {
            return null;
        }
        // "Then set the field active of that record to 0." does not name the chatbot; the table does.
        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        $unlicensedRecordWrite = (string) ($locked['lockKind'] ?? '') === 'licence' && self::writesChatbotRecord($toolName, $arguments);
        if (!$unlicensedRecordWrite && !self::chatbotSettingsNeedLicenceMessage($text, true)) {
            return null;
        }

        return [
            'role' => 'assistant',
            'content' => $this->entitlementExplanation->buildMessage($locked),
            'meta' => array_merge(
                $this->entitlementExplanation->buildMeta($locked),
                [
                    'correlationId' => $correlationId,
                    'orchestratorPause' => true,
                    'replacedTool' => $toolName,
                ],
            ),
        ];
    }

    /**
     * @param array<mixed> $arguments
     */
    public static function writesChatbotRecord(string $toolName, array $arguments): bool
    {
        if ($toolName !== 'write_table') {
            return false;
        }
        $table = $arguments['tableName'] ?? $arguments['table'] ?? '';

        return is_string($table) && strtolower(trim($table)) === 'tx_nst3ac_domain_model_chatbot';
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $pendingArguments
     * @return array{turn: array{role: string, content: string, meta: array<string, mixed>}|null, chatbotUid: int}
     */
    private function resolveMissingChatbot(array $context, string $correlationId, string $askedFor, array $pendingArguments): array
    {
        $pageId = (int) ($context['pageId'] ?? 0);
        $payload = $this->invokePayload('t3ac_chatbot_list', $pageId > 0 ? ['pageId' => $pageId] : []);
        if ($payload === null) {
            return ['turn' => $this->queueNotice($this->translator->translate('agent.chatbot.none'), $correlationId), 'chatbotUid' => 0];
        }
        if (isset($payload['error']) && is_string($payload['error']) && trim($payload['error']) !== '') {
            return ['turn' => $this->queueNotice(trim($payload['error']), $correlationId), 'chatbotUid' => 0];
        }
        $items = self::listOfMaps($payload['items'] ?? null);
        $decision = self::chatbotDecision($items);
        if ($decision['chatbotUid'] > 0) {
            return ['turn' => null, 'chatbotUid' => $decision['chatbotUid']];
        }
        if ($decision['options'] === []) {
            return ['turn' => $this->queueNotice($this->translator->translate('agent.chatbot.none'), $correlationId), 'chatbotUid' => 0];
        }

        return [
            'turn' => [
                'role' => 'assistant',
                'content' => $this->translator->translate('agent.chatbot.whichOne'),
                'meta' => [
                    'type' => 'clarification',
                    'tool' => 'ask_clarification',
                    'options' => $decision['options'],
                    'contentChoice' => true,
                    'askedFor' => $askedFor,
                    'pendingArguments' => $pendingArguments,
                    'correlationId' => $correlationId,
                    'orchestratorPause' => true,
                ],
            ],
            'chatbotUid' => 0,
        ];
    }

    /**
     * @return array{role: string, content: string, meta: array<string, mixed>}
     */
    private function cannotDeleteDataSourcesTurn(string $correlationId): array
    {
        $sentence = $this->translator->translate('agent.datasource.cannotDelete');
        if ($sentence === '' || $sentence === 'agent.datasource.cannotDelete') {
            $sentence = 'The agent cannot delete data sources. You can still list them. Remove a data source in the AI Chatbot/Search module, on the Data Sources tab.';
        }

        return [
            'role' => 'assistant',
            'content' => $sentence,
            'meta' => [
                'type' => 'info',
                'correlationId' => $correlationId,
                'orchestratorPause' => true,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>|null
     */
    private function invokePayload(string $toolName, array $arguments): ?array
    {
        $listed = $this->playgroundService->invoke($toolName, $arguments);
        $payload = $listed['result'] ?? null;
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : null;
        }
        if (($listed['success'] ?? false) !== true || !is_array($payload)) {
            return null;
        }

        return $payload;
    }

    /**
     * One chatbot on this site is used at once. Several on this site become buttons.
     * When none are on this site, every chatbot is offered.
     *
     * @param list<array<string, mixed>> $items
     * @return array{chatbotUid: int, options: list<string>}
     */
    public static function chatbotDecision(array $items): array
    {
        $onSite = [];
        $all = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $uid = (int) ($item['chatbotUid'] ?? $item['uid'] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            $label = ($title !== '' ? $title : 'Chatbot') . ' [' . $uid . ']';
            $all[] = $label;
            if (($item['onThisSite'] ?? false) === true) {
                $onSite[] = ['uid' => $uid, 'label' => $label];
            }
        }
        if (count($onSite) === 1) {
            return ['chatbotUid' => $onSite[0]['uid'], 'options' => []];
        }
        if (count($onSite) > 1) {
            return ['chatbotUid' => 0, 'options' => array_column($onSite, 'label')];
        }
        if (count($all) === 1) {
            return ['chatbotUid' => self::uidInBrackets($all[0]), 'options' => []];
        }

        return ['chatbotUid' => 0, 'options' => $all];
    }

    /**
     * The button the editor clicked, including the arguments that were already known.
     *
     * @param list<array<string, mixed>> $history
     * @return array{tool: string, arguments: array<string, mixed>}|null
     */
    public static function openChoiceTarget(string $reply, array $history): ?array
    {
        $question = self::openQuestionMeta($history);
        $tool = (string) ($question['askedFor'] ?? '');
        $argument = self::CHOICE_ARGUMENT[$tool] ?? null;
        if ($argument === null) {
            return null;
        }
        $options = array_values(array_filter(
            is_array($question['options'] ?? null) ? $question['options'] : [],
            'is_string',
        ));
        $uid = self::uidFromChoiceOptions(trim($reply), $options);
        if ($uid <= 0) {
            return null;
        }
        $arguments = is_array($question['pendingArguments'] ?? null) ? $question['pendingArguments'] : [];
        $arguments[$argument] = $uid;
        if ($tool === 't3cs_sync_datasource') {
            $arguments['scope'] = 'one';
        }
        if ($tool === 't3cs_save_datasource' && trim((string) ($arguments['operation'] ?? '')) === '') {
            $arguments['operation'] = 'update';
        }

        return ['tool' => $tool, 'arguments' => $arguments];
    }

    /**
     * @param list<string> $options
     */
    private static function uidFromChoiceOptions(string $reply, array $options): int
    {
        foreach ($options as $option) {
            if (self::sameChoice($reply, $option)) {
                return self::uidInBrackets($option);
            }
        }
        $uid = 0;
        if (preg_match('/\[(\d+)\]\s*$/', $reply, $bracket) === 1) {
            $uid = (int) $bracket[1];
        } elseif (preg_match('/^\d+$/', $reply) === 1) {
            $uid = (int) $reply;
        }
        if ($uid <= 0) {
            return 0;
        }
        foreach ($options as $option) {
            if (self::uidInBrackets($option) === $uid) {
                return $uid;
            }
        }

        return 0;
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    public static function latestSaveFailed(array $history): bool
    {
        for ($i = count($history) - 1; $i >= 0; --$i) {
            $entry = $history[$i];
            if (!is_array($entry)) {
                continue;
            }
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            $draft = is_array($meta['draft'] ?? null) ? $meta['draft'] : [];
            $tool = (string) ($meta['tool'] ?? '');
            if ($tool === '') {
                $tool = (string) ($draft['tool'] ?? '');
            }
            if ($tool !== 't3cs_save_datasource') {
                continue;
            }
            if (($draft['failed'] ?? false) === true) {
                return true;
            }
            if (($meta['success'] ?? true) === false || ($meta['type'] ?? '') === 'error') {
                return true;
            }
            // A create that was never applied (waiting card, or HTTP 404 that stayed retryable)
            // is not in the database. A waiting update of an existing source is not that case.
            if (($meta['type'] ?? '') === 'inline_draft' && self::saveCreateWasNotApplied($draft, $meta)) {
                return true;
            }

            return false;
        }

        return false;
    }

    /**
     * @param array<string, mixed> $draft
     * @param array<string, mixed> $meta
     */
    private static function saveCreateWasNotApplied(array $draft, array $meta): bool
    {
        if (($draft['applied'] ?? false) === true) {
            return false;
        }
        $operation = strtolower(self::saveArgument($draft, $meta, 'operation'));
        if ($operation === 'update') {
            return false;
        }
        if ($operation === 'create') {
            return true;
        }

        return (int) self::saveArgument($draft, $meta, 'dataId') <= 0;
    }

    /**
     * Confirmation cards store display rows ({key, value}); tool-result meta stores a map.
     *
     * @param array<string, mixed> $draft
     * @param array<string, mixed> $meta
     */
    private static function saveArgument(array $draft, array $meta, string $name): string
    {
        $arguments = is_array($draft['arguments'] ?? null) ? $draft['arguments'] : [];
        if (isset($arguments[$name]) && is_scalar($arguments[$name])) {
            return trim((string) $arguments[$name]);
        }
        foreach ($arguments as $row) {
            if (is_array($row) && strtolower((string) ($row['key'] ?? '')) === strtolower($name)) {
                return trim((string) ($row['value'] ?? ''));
            }
        }
        $metaArgs = is_array($meta['arguments'] ?? null) ? $meta['arguments'] : [];
        if (isset($metaArgs[$name]) && is_scalar($metaArgs[$name])) {
            return trim((string) $metaArgs[$name]);
        }

        return '';
    }

    /**
     * "Sync that one" after a create that was not saved must not pick another source.
     *
     * @param list<array<string, mixed>> $history
     */
    public static function blocksFollowUpOfFailedCreate(string $text, array $history): bool
    {
        return self::refersToThatSource($text) && self::latestSaveFailed($history);
    }

    public static function refersToThatSource(string $text): bool
    {
        $text = mb_strtolower($text);
        foreach (['that one', 'that source', 'this one', 'this source', 'activate it', 'sync it', 'sync that', 'diese eine', 'diese quelle', 'die eine'] as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * "What did you change in this conversation?" is a recap, not a new write.
     */
    public static function asksWhatChangedInConversation(string $text): bool
    {
        $text = mb_strtolower(trim($text));
        if ($text === '') {
            return false;
        }

        return preg_match(
            '/(?:'
            . 'what did you (?:\w+\s+){0,3}(?:change|save|apply)'
            . '|what was (?:\w+\s+){0,3}(?:changed|saved|applied)'
            . '|what (?:just )?(?:changed|was saved) in this conversation'
            . '|was hast du (?:\w+\s+){0,3}(?:geändert|geaendert|gespeichert)'
            . '|was wurde (?:\w+\s+){0,3}(?:geändert|geaendert|gespeichert)'
            . ')/u',
            $text,
        ) === 1;
    }

    /**
     * Writes that were actually applied. A waiting or failed card is not listed.
     *
     * @param list<array<string, mixed>> $history
     * @return list<string>
     */
    public static function appliedChangesInConversation(array $history): array
    {
        $saved = [];
        $undoneChangeIds = [];
        foreach ($history as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            if (($meta['undone'] ?? false) === true) {
                $changeId = trim((string) ($meta['changeId'] ?? ''));
                if ($changeId !== '') {
                    $undoneChangeIds[$changeId] = true;
                }
            }
        }
        foreach ($history as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            $type = (string) ($meta['type'] ?? '');
            $draft = is_array($meta['draft'] ?? null) ? $meta['draft'] : [];
            $changeId = trim((string) ($meta['changeId'] ?? $draft['changeId'] ?? ''));
            if (($meta['undone'] ?? false) === true || ($changeId !== '' && isset($undoneChangeIds[$changeId]))) {
                continue;
            }
            if ($type === 'readback_result') {
                $note = trim(AgentPromptBuilder::appliedRecordsNote($meta), ' .');
                if (str_starts_with($note, 'Records: ')) {
                    $saved[] = substr($note, strlen('Records: '));
                }
                continue;
            }
            if ($type === 'tool_result' && ($meta['success'] ?? true) !== false && ($meta['autoRan'] ?? true) === false) {
                $tool = (string) ($meta['tool'] ?? '');
                if ($tool === 't3cs_save_datasource') {
                    $note = AgentPromptBuilder::savedDatasourceNote($meta['details'] ?? null);
                    $saved[] = $note !== '' ? $note : 'a data source';
                    continue;
                }
                if ($tool === 't3cs_sync_datasource') {
                    $details = is_array($meta['details'] ?? null) ? $meta['details'] : [];
                    $dataId = (int) ($details['dataId'] ?? 0);
                    $saved[] = $dataId > 0 ? 'synced data source uid ' . $dataId : 'a data source sync';
                    continue;
                }
                $label = trim((string) ($meta['editorLabel'] ?? $meta['toolCallLabel'] ?? ''));
                $saved[] = $label !== '' ? $label : ($tool !== '' ? $tool : 'a change');
                continue;
            }
            if ($type === 'inline_draft' && ($draft['applied'] ?? false) === true) {
                $label = trim((string) ($draft['editorLabel'] ?? $meta['editorLabel'] ?? ''));
                $saved[] = $label !== '' ? $label : 'a change';
            }
        }

        return array_values(array_unique($saved));
    }

    /**
     * Applied changes that were undone afterwards, by their card label.
     *
     * @param list<array<string, mixed>> $history
     * @return list<string>
     */
    public static function undoneChangesInConversation(array $history): array
    {
        $undone = [];
        foreach ($history as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            if (($meta['undone'] ?? false) !== true) {
                continue;
            }
            $draft = is_array($meta['draft'] ?? null) ? $meta['draft'] : [];
            $label = trim((string) ($draft['editorLabel'] ?? $meta['editorLabel'] ?? $meta['toolCallLabel'] ?? ''));
            $undone[] = $label !== '' ? $label : 'a change';
        }

        return array_values(array_unique($undone));
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    public static function conversationChangeSummary(array $history): string
    {
        $items = self::appliedChangesInConversation($history);
        $undone = self::undoneChangesInConversation($history);
        $undoneNote = $undone !== [] ? ' Undone afterwards: ' . implode('; ', $undone) . '.' : '';
        if ($items !== []) {
            return 'Saved in this conversation: ' . implode('; ', $items) . '.' . $undoneNote;
        }
        if (self::latestSaveFailed($history)) {
            return 'Nothing was saved in this conversation. The data source was not created, so it was not activated or synced.';
        }

        return 'Nothing was saved in this conversation.' . $undoneNote;
    }

    /**
     * A URL request must not become an invented Q&A source. A named TYPO3 page must not either,
     * unless the editor asked for a Q&A or FAQ source.
     *
     * @param array<string, mixed> $arguments
     * @return array{action: string, url?: string, pageId?: int}
     */
    public static function datasourceCreateAdjustment(string $text, array $arguments): array
    {
        $operation = strtolower(trim((string) ($arguments['operation'] ?? 'create')));
        if ($operation !== '' && $operation !== 'create') {
            return ['action' => 'keep'];
        }
        $type = strtolower(trim((string) ($arguments['type'] ?? '')));
        if ((self::asksForTextDataSource($text) || $type === 'text')
            && !self::asksForQaSource($text)
            && self::httpUrlInText($text) === null
            && !self::asksToTrainAPage($text)
        ) {
            $textBody = self::textBodyInRequest($text);
            if ($textBody === '') {
                return ['action' => 'ask_text'];
            }

            return [
                'action' => 'text',
                'text' => $textBody,
                'inactive' => self::asksForInactiveSource($text),
            ];
        }
        // "FAQ PDF" matches the FAQ word for Q&A — still a PDF request when type is pdf or the message says PDF.
        if ($type === 'pdf' || self::asksForPdfSource($text)) {
            $pdfUrl = trim((string) ($arguments['pdfUrl'] ?? $arguments['pdf_url'] ?? ''));
            $pdfTypeValue = trim((string) ($arguments['typeValue'] ?? $arguments['type_value'] ?? ''));
            $namedUrl = self::httpUrlInText($text);
            $hasRealUrl = $namedUrl !== null || ($pdfUrl !== '' && !self::isPlaceholderPdfLocation($pdfUrl));
            $hasRealPath = $pdfTypeValue !== '' && !self::isPlaceholderPdfLocation($pdfTypeValue);
            if (!$hasRealUrl && !$hasRealPath) {
                return ['action' => 'ask_pdf'];
            }
            if (self::isPlaceholderPdfLocation($pdfUrl) || self::isPlaceholderPdfLocation($pdfTypeValue)) {
                return ['action' => 'ask_pdf'];
            }

            return ['action' => 'keep'];
        }
        if (self::asksForQaSource($text)) {
            return ['action' => 'keep'];
        }
        if (self::invalidUrlNamedInText($text)) {
            return ['action' => 'invalid_url'];
        }
        $typeValue = trim((string) ($arguments['typeValue'] ?? $arguments['type_value'] ?? ''));
        if ($type === 'web_pages' && $typeValue !== '' && !self::looksLikeWebAddress($typeValue)) {
            return ['action' => 'invalid_url'];
        }
        $url = self::httpUrlInText($text);
        if ($url !== null && $type === 'qa') {
            return ['action' => 'web_pages', 'url' => $url];
        }
        if ($type === 'qa' && self::asksToTrainAPage($text)) {
            $pageId = self::contentPageIdInText($text);
            if ($pageId > 0) {
                return ['action' => 'typo3_pages', 'pageId' => $pageId];
            }

            return ['action' => 'ask_page'];
        }

        return ['action' => 'keep'];
    }

    /**
     * Answers for a named data source are not a suggested search question.
     * Null when the editor asked for a suggested question. An empty string means the source name was not given.
     */
    public static function addedAnswersTarget(string $text): ?string
    {
        $lower = mb_strtolower($text);
        if (preg_match('/suggested|predefined|vorgeschlag|search question/u', $lower) === 1) {
            return null;
        }
        if (!str_contains($lower, 'add these answers') && !str_contains($lower, 'add the answers') && !str_contains($lower, 'diese antworten')) {
            return null;
        }
        if (self::qaAnswersCreateRequest($text) !== null) {
            return null;
        }
        if (preg_match('/\bto\s+(.+)$/iu', trim($text), $match) === 1) {
            return trim((string) $match[1], " \t.\"'");
        }

        return '';
    }

    /**
     * "Add these answers for the bot" with Q:/A: pairs is a new Q&A source, not a suggested search question.
     *
     * @return array{tool: string, arguments: array<string, mixed>}|null
     */
    public static function qaAnswersCreateRequest(string $text): ?array
    {
        if (preg_match('/suggested|predefined|vorgeschlag|search question/u', mb_strtolower($text)) === 1) {
            return null;
        }
        $name = self::namedDatasourceTitle($text);
        $pairs = self::qaPairsFromQaLines($text);
        if ($pairs === []) {
            $pairs = self::qaPairFromProseBotAnswer($text);
        }
        if ($pairs === []) {
            return null;
        }
        $lower = mb_strtolower($text);
        $forTheBot = str_contains($lower, 'for the bot')
            || str_contains($lower, 'for the chatbot')
            || str_contains($lower, 'für den bot')
            || str_contains($lower, 'fuer den bot')
            || str_contains($lower, 'add these answers')
            || str_contains($lower, 'add the answers')
            || str_contains($lower, 'add an answer')
            || str_contains($lower, 'an answer for the bot')
            || str_contains($lower, 'diese antworten');
        if (!$forTheBot) {
            return null;
        }
        if (preg_match('/\bto\s+(.+)$/iu', trim($text)) === 1 && !preg_match('/\b(?:name it|call it)\b/iu', $lower)) {
            return null;
        }
        $json = json_encode($pairs, JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return null;
        }
        if ($name === '') {
            $name = $pairs[0]['q'];
        }

        return [
            'tool' => 't3cs_save_datasource',
            'arguments' => [
                'operation' => 'create',
                'type' => 'qa',
                'qaPairs' => $json,
                'usageType' => 'chatbot',
                'rootPageId' => 0,
                'name' => $name,
            ],
        ];
    }

    /**
     * @return list<array{q: string, a: string}>
     */
    public static function qaPairsFromQaLines(string $text): array
    {
        $text = self::withoutTrailingDatasourceName($text);
        if (preg_match_all('/Q:\s*(.*?)\s*A:\s*(.*?)(?=\s*Q:|$)/su', $text, $matches, PREG_SET_ORDER) < 1) {
            return [];
        }
        $pairs = [];
        foreach ($matches as $match) {
            $question = trim((string) ($match[1] ?? ''));
            $answer = trim((string) ($match[2] ?? ''));
            if ($question !== '' && $answer !== '') {
                $pairs[] = ['q' => $question, 'a' => $answer];
            }
        }

        return $pairs;
    }

    /**
     * Free-form "add an answer for the bot: …" without Q:/A: lines still belongs on a Q&A source.
     *
     * @return list<array{q: string, a: string}>
     */
    public static function qaPairFromProseBotAnswer(string $text): array
    {
        $stripped = self::withoutTrailingDatasourceName($text);
        if (
            preg_match(
                '/\b(?:add\s+(?:an\s+)?answer|an\s+answer)\s+for\s+the\s+(?:chat)?bot\s*[:\-–]\s*(.+)$/isu',
                $stripped,
                $match,
            ) !== 1
            && preg_match(
                '/\b(?:antwort)\s+für\s+den\s+(?:chat)?bot\s*[:\-–]\s*(.+)$/isu',
                $stripped,
                $match,
            ) !== 1
        ) {
            return [];
        }
        $answer = trim($match[1]);
        $answer = trim($answer, " \t.\"'");
        if ($answer === '' || mb_strlen($answer) < 3) {
            return [];
        }
        $question = 'Customer question';
        if (preg_match('/\basking about\s+([^.,;?!]+)/iu', $text, $about) === 1) {
            $topic = trim((string) $about[1]);
            if ($topic !== '') {
                $question = 'About ' . $topic;
            }
        } elseif (preg_match('/\b(?:how long|when|what|where|do you|can you)[^?\n]{0,80}\?/iu', $text, $asked) === 1) {
            $question = trim((string) $asked[0]);
        }

        return [['q' => $question, 'a' => $answer]];
    }

    public static function withoutTrailingDatasourceName(string $text): string
    {
        $stripped = preg_replace(
            '/\s*\b(?:name it|call it|nenn(?:e)? (?:es|sie))\s+[\'"]?.+?[\'"]?\s*$/iu',
            '',
            trim($text),
        );

        return is_string($stripped) ? trim($stripped) : trim($text);
    }

    public static function namedDatasourceTitle(string $text): string
    {
        if (preg_match('/\b(?:name it|call it|nenn(?:e)? (?:es|sie))\s+[\'"]?(.+?)[\'"]?\s*$/iu', trim($text), $match) === 1) {
            return trim((string) $match[1], " \t.\"'");
        }
        if (preg_match('/\bnamed\s+[\'"]([^\'"]+)[\'"]/iu', $text, $match) === 1) {
            return trim((string) $match[1]);
        }

        return '';
    }

    public static function asksForTextDataSource(string $text): bool
    {
        $text = mb_strtolower($text);

        return str_contains($text, 'text data source')
            || str_contains($text, 'text datasource')
            || str_contains($text, 'text source')
            || str_contains($text, 'textdatenquelle')
            || str_contains($text, 'textquelle');
    }

    public static function asksForPdfSource(string $text): bool
    {
        $text = mb_strtolower($text);

        return preg_match('/\bpdf\b/u', $text) === 1
            && preg_match('/\b(?:add|create|train|learn|for the bot|datenquelle|source)\b/u', $text) === 1;
    }

    public static function isPlaceholderPdfLocation(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        $lower = mb_strtolower($value);

        return preg_match(
            '/your[-_ ]?server|your[-_ ]?website|example\.com|path\/to|faq_pdf_path|placeholder|\/path\/to\//u',
            $lower,
        ) === 1;
    }

    /**
     * A knowledge-base source (text, Q&A, sitemap, PDF, web), not a page content element.
     */
    public static function asksForADataSource(string $text): bool
    {
        if (self::asksForTextDataSource($text) || self::asksForQaSource($text)) {
            return true;
        }
        $lower = mb_strtolower($text);
        if (preg_match('/\b(?:data\s*source|datasource|datenquelle|wissensquelle|knowledge(?:-|\s)?base)\b/u', $lower) === 1) {
            return true;
        }

        return preg_match('/\b(?:sitemap|pdf|web\s*pages?|typo3\s*pages?)\b/u', $lower) === 1
            && preg_match('/\b(?:source|quelle)\b/u', $lower) === 1;
    }

    public static function asksForInactiveSource(string $text): bool
    {
        return preg_match('/\b(inactive|inaktiv)\b/iu', $text) === 1;
    }

    public static function textBodyInRequest(string $text): string
    {
        if (preg_match("/with the text\\s+['\"]([^'\"]+)['\"]/iu", $text, $match) === 1) {
            return trim((string) $match[1]);
        }
        // "with the text: Our shop is open …" has no quotes; the rest of the message is the text.
        if (preg_match('/with the text\s*:\s*(.+)$/isu', $text, $match) === 1) {
            return trim((string) $match[1], " \t\n\r'\"“”");
        }

        return '';
    }

    public static function asksForQaSource(string $text): bool
    {
        $text = mb_strtolower($text);
        foreach (['q&a', 'q & a', 'faq', 'question and answer', 'questions and answers', 'fragen und antworten'] as $phrase) {
            if (str_contains($text, $phrase)) {
                return true;
            }
        }

        return false;
    }

    public static function invalidUrlNamedInText(string $text): bool
    {
        if (preg_match_all('/\burl\s*[:=]?\s*([^\s,;]+)/iu', $text, $matches) < 1) {
            return false;
        }
        foreach ($matches[1] as $token) {
            $token = trim((string) $token, " \t\n\r\0\x0B.\"'");
            if ($token === '') {
                continue;
            }
            $lower = mb_strtolower($token);
            if (!str_starts_with($lower, 'http://') && !str_starts_with($lower, 'https://')) {
                return true;
            }
        }

        return false;
    }

    public static function httpUrlInText(string $text): ?string
    {
        if (preg_match('#https?://[^\s,;\'"<>]+#i', $text, $match) !== 1) {
            return null;
        }

        return rtrim($match[0], '.');
    }

    public static function asksToTrainAPage(string $text): bool
    {
        $text = mb_strtolower($text);
        if (self::asksForQaSource($text) || self::httpUrlInText($text) !== null) {
            return false;
        }
        if (str_contains($text, 'web page') || str_contains($text, 'webseite')) {
            return false;
        }
        $aboutPage = str_contains($text, 'page') || str_contains($text, 'seite');
        $aboutTraining = str_contains($text, 'chatbot') || str_contains($text, 'search') || str_contains($text, 'suche');

        return $aboutPage && $aboutTraining;
    }

    public static function contentPageIdInText(string $text): int
    {
        if (preg_match_all('/\b((?:root\s+)?)(page|seite)\s+(?:id\s+)?(\d+)\b/iu', $text, $matches, PREG_SET_ORDER) < 1) {
            return 0;
        }
        $pageId = 0;
        foreach ($matches as $match) {
            if (trim((string) ($match[1] ?? '')) !== '') {
                continue;
            }
            $pageId = (int) ($match[3] ?? 0);
        }

        return $pageId;
    }

    public static function looksLikeWebAddress(string $value): bool
    {
        $value = trim($value);
        if (str_starts_with($value, 'singlePage:1|')) {
            $value = trim(substr($value, 13));
        }
        if (str_contains($value, '*')) {
            $value = trim(explode('*', $value, 2)[0] ?? '');
            if ($value !== '' && !str_ends_with($value, '/')) {
                $value .= '/';
            }
        }
        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = parse_url($value, PHP_URL_SCHEME);

        return $scheme === 'http' || $scheme === 'https';
    }

    /**
     * @param array<string, mixed> $body
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function applyDatasourceCreateAdjustment(array &$body, string $requestText, string $correlationId): ?array
    {
        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        $adjustment = self::datasourceCreateAdjustment($requestText, $arguments);
        if ($adjustment['action'] === 'invalid_url') {
            return $this->datasourceSentenceTurn($correlationId, 'agent.datasource.invalidUrl', 'That address is not a valid http or https URL. No data source was created.');
        }
        if ($adjustment['action'] === 'ask_page') {
            return $this->datasourceSentenceTurn($correlationId, 'agent.datasource.whichPage', 'Name the page the chatbot and search should learn. It will be added as a TYPO3 pages data source.');
        }
        if ($adjustment['action'] === 'ask_text') {
            return $this->datasourceSentenceTurn($correlationId, 'agent.datasource.whichText', 'What text should this data source contain?');
        }
        if ($adjustment['action'] === 'ask_pdf') {
            return $this->datasourceSentenceTurn(
                $correlationId,
                'agent.datasource.whichPdf',
                'Please send the FAQ PDF as a fileadmin path or an http(s) URL. I will not draft a data source with a placeholder link.',
            );
        }
        if ($adjustment['action'] === 'web_pages') {
            $url = (string) ($adjustment['url'] ?? '');
            $arguments['type'] = 'web_pages';
            $arguments['typeValue'] = $url;
            unset($arguments['qaPairs'], $arguments['qa_pairs']);
            $path = parse_url($url, PHP_URL_PATH);
            if (is_string($path) && $path !== '' && $path !== '/') {
                $arguments['singlePage'] = 1;
            }
            $body['arguments'] = $arguments;
        }
        if ($adjustment['action'] === 'typo3_pages') {
            $arguments['type'] = 'typo3_pages';
            $arguments['typeValue'] = (string) ($adjustment['pageId'] ?? 0);
            unset($arguments['qaPairs'], $arguments['qa_pairs']);
            $body['arguments'] = $arguments;
        }
        if ($adjustment['action'] === 'text') {
            $arguments['type'] = 'text';
            $textBody = trim((string) ($adjustment['text'] ?? ''));
            if ($textBody !== '') {
                $arguments['typeValue'] = $textBody;
            }
            unset($arguments['qaPairs'], $arguments['qa_pairs']);
            if (($adjustment['inactive'] ?? false) === true) {
                $arguments['activate'] = 0;
            }
            $body['arguments'] = $arguments;
        }

        return null;
    }

    /**
     * @return array{role: string, content: string, meta: array<string, mixed>}
     */
    private function answersBelongOnSourceTurn(string $correlationId, string $sourceName): array
    {
        $sourceName = trim($sourceName);
        if ($sourceName !== '') {
            $sentence = $this->translator->translate('agent.datasource.answersOnSource', [$sourceName]);
            $fallback = 'Those answers belong on the Q&A data source ' . $sourceName . '. They were not added as a suggested search question.';
        } else {
            $sentence = $this->translator->translate('agent.datasource.answersOnSourceUnnamed');
            $fallback = 'Those answers belong on the Q&A data source. They were not added as a suggested search question.';
        }
        if ($sentence === '' || str_starts_with($sentence, 'agent.datasource.answersOnSource')) {
            $sentence = $fallback;
        }

        return [
            'role' => 'assistant',
            'content' => $sentence,
            'meta' => [
                'type' => 'info',
                'correlationId' => $correlationId,
                'orchestratorPause' => true,
            ],
        ];
    }

    /**
     * @return array{role: string, content: string, meta: array<string, mixed>}
     */
    private function datasourceSentenceTurn(string $correlationId, string $label, string $fallback): array
    {
        $sentence = $this->translator->translate($label);
        if ($sentence === '' || $sentence === $label) {
            $sentence = $fallback;
        }

        return [
            'role' => 'assistant',
            'content' => $sentence,
            'meta' => [
                'type' => 'info',
                'correlationId' => $correlationId,
                'orchestratorPause' => true,
            ],
        ];
    }

    public static function asksForChatbotSettings(string $text): bool
    {
        $text = mb_strtolower($text);
        if (str_contains($text, 'data source') || str_contains($text, 'datasource') || str_contains($text, 'datenquelle')) {
            return false;
        }

        $aboutChatbot = str_contains($text, 'chatbot');
        $renamesChatbot = $aboutChatbot && (
            str_contains($text, 'rename')
            || str_contains($text, 'umbenennen')
            || str_contains($text, 'title')
            || str_contains($text, 'titel')
        );

        return $renamesChatbot
            || str_contains($text, 'chatbot settings')
            || str_contains($text, 'chatbot configuration')
            || str_contains($text, 'chatbot-einstellungen')
            || str_contains($text, 'chatbot einstellungen')
            || str_contains($text, 'einstellungen des chatbots')
            || str_contains($text, 'einstellungen für den chatbot')
            || self::asksToReadChatbotSettings($text)
            || self::messageChangesChatbotBehavior($text);
    }

    /**
     * Questions about transcripts, answer language, greeting, colours — read via t3ac_chatbot_settings_get.
     */
    public static function asksToReadChatbotSettings(string $text): bool
    {
        $text = mb_strtolower($text);
        if (str_contains($text, 'data source') || str_contains($text, 'datasource') || str_contains($text, 'datenquelle')) {
            return false;
        }
        // "are the chat transcripts emailed?" often has no "chatbot"/"bot" word.
        if (
            preg_match('/\b(?:transcript\w*|transkript\w*)\b/u', $text) === 1
            && preg_match('/\b(?:email(?:ed)?|e-mail|mail(?:ed)?)\b/u', $text) === 1
        ) {
            return true;
        }
        $aboutBot = preg_match('/\b(?:chat-?bots?|bot)\b|\b(?:the|our|my|unser\w*)\s+bot\b/u', $text) === 1;
        if (!$aboutBot) {
            return false;
        }
        if (preg_match('/\b(?:transcript\w*|email(?:ed)?|e-mail|transkript\w*)\b/u', $text) === 1) {
            return true;
        }
        if (preg_match('/\b(?:what|which|welche\w*|in what)\s+language\b|\b(?:answer|antwort\w*)\s+in\b.{0,20}\blanguage\b|\bsprache\b/u', $text) === 1) {
            return true;
        }
        if (preg_match('/\b(?:visitor(?:\'s|s)?|besucher\w*)\s+(?:language|sprache)\b/u', $text) === 1) {
            return true;
        }

        return preg_match('/\b(?:welcome|greeting|begr(?:ü|ue)(?:ß|ss)ung|colour|color|farbe|position)\b/u', $text) === 1;
    }

    /**
     * One short answer when the editor asked about a single chatbot setting (welcome message, colour, position,
     * language, or transcript emails). Returns null for general "show settings" or multi-field questions.
     */
    public static function chatbotSettingAnswer(
        string $message,
        mixed $details,
        ?AgentTranslator $translator = null,
    ): ?string {
        if (!is_array($details) || isset($details['error'])) {
            return null;
        }
        $settings = is_array($details['settings'] ?? null) ? $details['settings'] : $details;
        $text = mb_strtolower($message);

        $topics = [];
        if (preg_match('/\b(?:welcome|greeting|begr(?:ü|ue)(?:ß|ss)ung)\b/u', $text) === 1) {
            $topics[] = 'greeting';
        }
        if (preg_match('/\b(?:colour|color|farbe)\b/u', $text) === 1) {
            $topics[] = 'color';
        }
        if (preg_match('/\bposition\b/u', $text) === 1) {
            $topics[] = 'position';
        }
        if (preg_match('/\b(?:language|sprache)\b/u', $text) === 1) {
            $topics[] = 'language';
        }
        if (preg_match('/\b(?:transcript\w*|transkript\w*|email(?:ed)?|e-mail|mail(?:ed)?)\b/u', $text) === 1) {
            $topics[] = 'transcript';
        }
        if (count($topics) !== 1) {
            return null;
        }

        $say = static function (string $key, string $fallback, int|string ...$args) use ($translator): string {
            $argList = array_values($args);
            if ($translator !== null) {
                $translated = $translator->translate($key, $argList);
                if ($translated !== '' && $translated !== $key) {
                    return $translated;
                }
            }

            return $argList === [] ? $fallback : vsprintf($fallback, $argList);
        };
        $isOn = static fn(mixed $value): bool => $value === true || $value === 1 || $value === '1';

        return match ($topics[0]) {
            'greeting' => (static function () use ($settings, $say): string {
                $greeting = trim(strip_tags((string) ($settings['first_message'] ?? $settings['firstMessage'] ?? '')));

                return $greeting === ''
                    ? $say('agent.chatbot.answer.greetingEmpty', 'No welcome message is set.')
                    : $say('agent.chatbot.answer.greeting', 'The welcome message is: "%1$s".', $greeting);
            })(),
            'color' => (static function () use ($settings, $say): string {
                $color = trim((string) ($settings['color'] ?? ''));

                return $color === ''
                    ? $say('agent.chatbot.answer.colorEmpty', 'No chatbot colour is set.')
                    : $say('agent.chatbot.answer.color', 'The chatbot colour is %1$s.', $color);
            })(),
            'position' => (static function () use ($settings, $say): string {
                $position = trim((string) ($settings['position'] ?? ''));

                return $position === ''
                    ? $say('agent.chatbot.answer.positionEmpty', 'No chatbot position is set.')
                    : $say('agent.chatbot.answer.position', 'The chatbot is shown on the %1$s.', $position);
            })(),
            'language' => (static function () use ($settings, $say, $isOn): string {
                if ($isOn($settings['answer_in_visitor_language'] ?? $settings['answerInVisitorLanguage'] ?? 0)) {
                    return $say('agent.chatbot.answer.languageVisitor', 'The chatbot answers in the visitor\'s language.');
                }
                $language = trim((string) ($settings['chatbot_language'] ?? $settings['chatbotLanguage'] ?? ''));

                return $language !== ''
                    ? $say('agent.chatbot.answer.languageId', 'The chatbot uses default language id %1$s.', $language)
                    : $say('agent.chatbot.answer.languageNotVisitor', 'The chatbot does not automatically switch to the visitor\'s language.');
            })(),
            'transcript' => (static function () use ($settings, $say, $isOn): string {
                if (!$isOn($settings['enable_email_transcript'] ?? $settings['enableEmailTranscript'] ?? 0)) {
                    return $say('agent.chatbot.answer.transcriptOff', 'Chat transcripts are not emailed.');
                }
                $from = trim((string) ($settings['email_transcript_from'] ?? $settings['emailTranscriptFrom'] ?? ''));

                return $from !== ''
                    ? $say('agent.chatbot.answer.transcriptOnFrom', 'Chat transcript emails are switched on (from address %1$s).', $from)
                    : $say('agent.chatbot.answer.transcriptOn', 'Chat transcript emails are switched on.');
            })(),
        };
    }

    /**
     * Links under the website bot, its visitor language, or a rule for that bot.
     * A data-source request is not one of these.
     */
    public static function messageChangesChatbotBehavior(string $text): bool
    {
        $text = mb_strtolower($text);
        if (str_contains($text, 'data source') || str_contains($text, 'datasource') || str_contains($text, 'datenquelle')) {
            return false;
        }
        if (preg_match('/\b(?:source\s+links?|links?\s+under\s+(?:the\s+)?(?:bot|chatbot|answers))\b/u', $text) === 1) {
            return true;
        }
        if (
            preg_match('/\b(?:at most|maximum of|maximum|höchstens|hoechstens|maximal)\s+\d+\s+links?\b/u', $text) === 1
            && (str_contains($text, 'bot') || str_contains($text, 'answer'))
        ) {
            return true;
        }
        if (
            preg_match('/\b(?:visitor(?:\'s|s)?|besucher\w*)\s+(?:language|sprache)\b/u', $text) === 1
            && !str_contains($text, 'search')
            && !str_contains($text, 'suche')
        ) {
            return true;
        }
        if (preg_match('/\b(?:tell|ask)\s+the\s+bot\b|\bdem\s+bot\s+(?:sagen|erklären|erklaeren)\b/u', $text) === 1) {
            return true;
        }

        return preg_match('/\b(?:never|do not|don\'t|nicht)\b.{0,50}\b(?:recommend|empfehl)/u', $text) === 1
            && (str_contains($text, 'bot') || str_contains($text, 'chatbot'));
    }

    /**
     * A chatbot behaviour change, including "make it 2" after a source-link request.
     *
     * @param list<array<string, mixed>> $history
     */
    public static function asksToChangeChatbotBehavior(string $message, array $history): bool
    {
        if (self::messageChangesChatbotBehavior($message)) {
            return true;
        }
        if (!self::historyConcernsChatbotLinks($history)) {
            return false;
        }

        return preg_match('/\b(?:make it|set it to|change it to|mach(?:e)? es)\s+\d+\b/iu', $message) === 1;
    }

    /**
     * "Is that active now?" after a chatbot change that was not saved.
     *
     * @param list<array<string, mixed>> $history
     */
    public static function unappliedChatbotStatusQuestion(string $message, array $history): bool
    {
        if (preg_match('/\b(?:is that|is it|ist das|ist es)\b.{0,40}\b(?:active|aktiv)\b|\bactive now\b|\bjetzt aktiv\b/iu', $message) !== 1) {
            return false;
        }
        if (!self::historyConcernsChatbot($history)) {
            return false;
        }

        return !self::chatbotSettingsWereApplied($history);
    }

    /**
     * @param list<array<string, mixed>> $messages
     */
    /**
     * After Apply of chatbot settings the change is already saved. Do not replace that
     * confirmation with "nothing was saved".
     *
     * @param list<array<string, mixed>> $history
     * @param list<array<string, mixed>> $turnMessages
     * @param array<string, mixed> $continuation
     */
    public static function shouldForceChatbotSettingsCard(
        string $message,
        array $history,
        array $turnMessages,
        array $continuation = [],
    ): bool {
        if (($continuation['outcome'] ?? '') === 'applied') {
            return false;
        }
        if (self::chatbotSettingsWereApplied($history)) {
            return false;
        }

        return self::asksToChangeChatbotBehavior($message, $history)
            && self::chatbotReplyMissesTheCard($turnMessages);
    }

    /**
     * @param array<mixed> $messages
     */
    public static function chatbotReplyMissesTheCard(array $messages): bool
    {
        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            $meta = is_array($message['meta'] ?? null) ? $message['meta'] : [];
            if (($meta['type'] ?? '') === 'clarification') {
                return false;
            }
            $tool = (string) ($meta['tool'] ?? '');
            if ($tool === 't3ac_chatbot_settings' || $tool === 't3ac_chatbot_settings_get' || $tool === 'ask_clarification') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    private static function historyConcernsChatbotLinks(array $history): bool
    {
        foreach (array_slice($history, -6) as $message) {
            if (!is_array($message)) {
                continue;
            }
            $text = mb_strtolower((string) ($message['content'] ?? ''));
            if (str_contains($text, 'source link') || str_contains($text, 'links under') || str_contains($text, 'max source')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    private static function historyConcernsChatbot(array $history): bool
    {
        foreach (array_slice($history, -8) as $message) {
            if (!is_array($message)) {
                continue;
            }
            if (self::messageChangesChatbotBehavior((string) ($message['content'] ?? ''))) {
                return true;
            }
            $tool = (string) (($message['meta']['tool'] ?? ''));
            if ($tool === 't3ac_chatbot_settings' || $tool === 't3ac_chatbot_settings_get') {
                return true;
            }
        }

        return false;
    }

    /**
     * An applied chatbot update after the latest behaviour request.
     *
     * @param list<array<string, mixed>> $history
     */
    public static function chatbotSettingsWereApplied(array $history): bool
    {
        $lastRequest = -1;
        foreach ($history as $index => $message) {
            if (!is_array($message) || ($message['role'] ?? '') !== 'user') {
                continue;
            }
            if (self::messageChangesChatbotBehavior((string) ($message['content'] ?? ''))) {
                $lastRequest = $index;
            }
        }
        foreach ($history as $index => $message) {
            if ($index <= $lastRequest || !is_array($message)) {
                continue;
            }
            $meta = is_array($message['meta'] ?? null) ? $message['meta'] : [];
            if (($meta['tool'] ?? '') !== 't3ac_chatbot_settings') {
                continue;
            }
            if (($meta['success'] ?? false) === true && ($meta['autoRan'] ?? true) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * There is no data-source delete tool. A delete request must not be told it is a permission problem.
     */
    public static function asksToDeleteDataSources(string $text): bool
    {
        $text = mb_strtolower($text);
        $aboutSource = str_contains($text, 'data source')
            || str_contains($text, 'datasource')
            || str_contains($text, 'datenquelle');
        if (!$aboutSource || str_contains($text, 'queue') || str_contains($text, 'failed')) {
            return false;
        }

        foreach (['delete', 'remove', 'löschen', 'loeschen', 'entfern'] as $verb) {
            if (str_contains($text, $verb)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A chatbot-settings question is the licence message when those tools are locked.
     * AI Search settings and the data-source list are not a stand-in.
     */
    public static function chatbotSettingsNeedLicenceMessage(string $text, bool $chatbotToolLocked): bool
    {
        return $chatbotToolLocked
            && (self::asksForChatbotSettings($text) || self::asksAboutChatbotWhileLocked($text));
    }

    /**
     * Only used while the chatbot tools are locked: a question about which chatbots exist, or a change to
     * the chatbot's instructions, look or visibility, is the licence message. The model must not answer it
     * with training data sources, AI Search settings or a menu path. A data-source, usage or AI Search
     * request is not one of these.
     */
    public static function asksAboutChatbotWhileLocked(string $text): bool
    {
        $text = mb_strtolower($text);
        if (preg_match('/\b(?:data\s*sources?|datasources?|datenquellen?|training|usage|analytics|statistic\w*|nutzung|questions?\s+(?:asked|answered)|fragen)\b/u', $text) === 1) {
            return false;
        }
        // "Which AI chatbots are configured", "what bots do I have", "list the chatbots", "Welche Chatbots gibt es".
        if (preg_match('/\b(?:which|what|welche\w*|how\s+many|wie\s+viele)\s+(?:(?:ai|ki)[\s-]*)?(?:chat-?)?bots\b/u', $text) === 1) {
            return true;
        }
        if (preg_match('/\b(?:list|show|zeig\w*)\s+(?:me\s+|us\s+)?(?:all\s+|my\s+|our\s+|the\s+|alle\s+|meine\s+)?(?:(?:ai|ki)[\s-]*)?(?:chat-?)?bots\b/u', $text) === 1) {
            return true;
        }
        // A change to the chatbot itself: it names the bot and a property of it.
        $aboutBot = preg_match('/\b(?:(?:ai|ki)[\s-]*)?chat-?bots?\b|\b(?:the|our|my|den|der|die|unser\w*)\s+bot\b/u', $text) === 1;
        $change = preg_match('/\b(?:change|set|update|hide|show|turn|enable|disable|make|rename|configure|edit|add|[äa]ndere\w*|setze\w*|aktualisier\w*|verstecke\w*|zeige\w*|aktivier\w*|deaktivier\w*)\b/u', $text) === 1;
        $property = preg_match('/\b(?:instructions?|rules?|tone|greeting|welcome|colou?rs?|mobile|desktop|widget|position|language|avatar|title|persona|prompt|style|active|activate|deactivate|enable|disable|anweisung\w*|regel\w*|begr(?:ü|ue)(?:ß|ss)ung|farbe|sprache|mobil\w*|titel|aktiv)\b/u', $text) === 1;

        return $aboutBot && $change && $property;
    }

    /**
     * A refresh, a failed training retry, a data-source rename, a greeting, or a chatbot
     * rename is prepared before the model can search news or open an empty record card.
     *
     * @param list<array<string, mixed>> $history
     * @return array{tool: string, arguments: array<string, mixed>}|array{ask: string}|null
     */
    public static function directToolRequest(string $message, array $history = []): ?array
    {
        if (self::asksToRestoreChatbotSetting($message) && self::latestAppliedTool($history) === 't3ac_chatbot_settings') {
            $previous = self::previousChatbotSetting($history);
            if ($previous === null) {
                return ['ask' => 'agent.chatbot.changeBack'];
            }
            $json = json_encode($previous['settings'], JSON_UNESCAPED_UNICODE);
            if (!is_string($json)) {
                return ['ask' => 'agent.chatbot.changeBack'];
            }

            return [
                'tool' => 't3ac_chatbot_settings',
                'arguments' => [
                    'operation' => 'update',
                    'chatbotUid' => $previous['uid'],
                    'settingsJson' => $json,
                ],
            ];
        }

        if (self::asksToRestoreChatbotSetting($message)
            && (self::latestAppliedTool($history) === 't3as_search_settings' || self::recentGlobalAiSearchSwitch($history))
        ) {
            $previous = self::previousSearchSetting($history);
            if ($previous === null) {
                return ['ask' => 'agent.search.changeBack'];
            }
            $json = json_encode($previous, JSON_UNESCAPED_UNICODE);
            if (!is_string($json)) {
                return ['ask' => 'agent.search.changeBack'];
            }

            return [
                'tool' => 't3as_search_settings',
                'arguments' => [
                    'operation' => 'update',
                    'settingsJson' => $json,
                ],
            ];
        }

        if (self::isGlobalAiSearchSwitch($message)) {
            $json = json_encode(['enableAiSearch' => self::globalAiSearchEnabled($message) ? 1 : 0], JSON_UNESCAPED_UNICODE);
            if (!is_string($json)) {
                return null;
            }

            return [
                'tool' => 't3as_search_settings',
                'arguments' => [
                    'operation' => 'update',
                    'settingsJson' => $json,
                ],
            ];
        }

        $greeting = self::chatbotGreetingText($message);
        $title = self::chatbotRenameTitle($message);
        if (self::asksToChangeGreeting($message) && $greeting === '' && $title === '') {
            return ['ask' => 'agent.chatbot.whichGreeting'];
        }
        if ($greeting !== '' || $title !== '') {
            $settings = [];
            if ($title !== '') {
                $settings['title'] = $title;
            }
            if ($greeting !== '') {
                $settings['first_message'] = $greeting;
            }
            $json = json_encode($settings, JSON_UNESCAPED_UNICODE);
            if (is_string($json)) {
                return [
                    'tool' => 't3ac_chatbot_settings',
                    'arguments' => [
                        'operation' => 'update',
                        'chatbotUid' => 0,
                        'settingsJson' => $json,
                    ],
                ];
            }
        }

        if (self::asksToChangeSchedulerDescription($message)) {
            $description = self::schedulerDescriptionText($message);
            if ($description === '') {
                return ['ask' => 'agent.scheduler.whichDescription'];
            }

            return [
                'tool' => 'scheduler_update',
                'arguments' => [
                    'uid' => self::schedulerTaskUid($message),
                    'fields' => json_encode(['description' => $description], JSON_UNESCAPED_UNICODE),
                ],
            ];
        }

        if (self::asksToReadChatbotSettings($message) && !self::asksWhatChatbotLearnsFrom($message)) {
            return [
                'tool' => 't3ac_chatbot_settings_get',
                'arguments' => ['chatbotUid' => 0],
            ];
        }

        if (self::asksWhatChatbotLearnsFrom($message)) {
            return [
                'tool' => 't3cs_list_datasources',
                'arguments' => ['rootPageId' => 0, 'includeInactive' => 1],
            ];
        }

        if (preg_match('/\b(?:training\s+summary|trainingszusammenfassung)\b/iu', $message) === 1) {
            return [
                'tool' => 't3cs_training_summary',
                'arguments' => ['rootPageId' => 0, 'dataId' => 0],
            ];
        }

        if (self::asksAboutWrongChatbotAnswers($message) || self::asksAboutKnowledgeHealth($message)) {
            if (self::alsoAsksForUsageNumbers($message)) {
                // Training status and usage numbers are two tools; the model answers both.
                return null;
            }

            return [
                'tool' => 't3cs_training_summary',
                'arguments' => ['rootPageId' => 0, 'dataId' => 0],
            ];
        }

        // Retry before "why": "one page failed … retry it" also matches the why matcher (page + failed + bot).
        if (self::asksToRetryFailedTraining($message)) {
            return [
                'tool' => 't3cs_reset_failed_queue_item',
                'arguments' => ['dataId' => 0, 'queueItemUid' => 0],
            ];
        }

        // "Which pages failed and why?" always lists Failed queue items with their stored errorMessage;
        // missing dataId is resolved across failing sources without asking "which source?".
        if (self::asksWhyTrainingFailed($message)) {
            return [
                'tool' => 't3cs_list_queue_items',
                'arguments' => ['dataId' => 0, 'status' => 'Failed'],
            ];
        }

        if (self::asksAboutUsageAnalytics($message)) {
            $period = self::usagePeriodFromMessage($message);
            if ($period === '') {
                $period = '7d';
            }

            return [
                'tool' => 't3cs_usage_analytics_summary',
                'arguments' => ['rootPageId' => 0, 'period' => $period],
            ];
        }

        if (self::asksToSetDatasourceDescription($message)) {
            $description = self::datasourceDescriptionText($message);
            if ($description === '') {
                return ['ask' => 'agent.source.whichDescription'];
            }

            return [
                'tool' => 't3cs_save_datasource',
                'arguments' => self::withRequestedInterval([
                    'operation' => 'update',
                    'dataId' => self::explicitDatasourceUid($message),
                    'description' => $description,
                ], $message),
            ];
        }

        if (self::asksToChangeDatasourceUsage($message, $history)) {
            return [
                'tool' => 't3cs_save_datasource',
                'arguments' => self::withRequestedInterval(array_merge(
                    ['operation' => 'update', 'dataId' => self::explicitDatasourceUid($message)],
                    self::datasourceUsageFields($message),
                ), $message),
            ];
        }

        if (self::asksToRenameADatasource($message)) {
            return [
                'tool' => 't3cs_save_datasource',
                'arguments' => self::withRequestedInterval([
                    'operation' => 'update',
                    'dataId' => self::explicitDatasourceUid($message),
                    'name' => self::renamedDatasourceName($message),
                ], $message),
            ];
        }

        $qaCreate = self::qaAnswersCreateRequest($message);
        if ($qaCreate !== null) {
            return $qaCreate;
        }

        if (!self::asksToRefreshADatasource($message, $history)) {
            return null;
        }

        return [
            'tool' => 't3cs_sync_datasource',
            'arguments' => [
                'scope' => self::asksToRefreshEverySource($message) ? 'all' : 'one',
                'dataId' => 0,
                'mode' => 'request',
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    public static function asksToRefreshADatasource(string $message, array $history = []): bool
    {
        if (self::asksToRenameADatasource($message) || self::asksToRetryFailedTraining($message)) {
            return false;
        }
        if (self::messageRefreshesADatasource($message)) {
            return true;
        }
        if (!self::historyAskedToRefreshEverything($history)) {
            return false;
        }

        return preg_match('/\b(?:just|only|nur)\b/iu', $message) === 1
            || preg_match('/\band\b|\bund\b/iu', $message) === 1;
    }

    public static function asksToRefreshEverySource(string $text): bool
    {
        $text = mb_strtolower($text);
        $refresh = preg_match('/\b(?:refresh|retrain|re-?learn|neu lernen|neu trainieren)\b/u', $text) === 1
            || str_contains($text, 'learn again')
            || str_contains($text, 'alles neu');
        if (!$refresh) {
            return false;
        }

        return preg_match('/\b(?:everything|all|alle|alles)\b/u', $text) === 1;
    }

    /**
     * "What does the chatbot learn from?" must list this site's real data sources, not a generic capability list.
     */
    public static function asksWhatChatbotLearnsFrom(string $message): bool
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(?:ke_search|solr|elasticsearch)\b/u', $text) === 1) {
            return false;
        }
        // A write about one named source is not "what does it learn from?".
        if (
            preg_match(
                '/\b(?:change|set|update|rename|deactivate|disable|activate|enable|sync|retry|reset'
                . '|description|beschreibung|interval|intervall)\b/u',
                $text,
            ) === 1
        ) {
            return false;
        }
        // "show a maximum of 3 source links" is a chatbot setting; "the training summary of the data source" is a summary.
        if (
            self::messageChangesChatbotBehavior($message)
            || preg_match(
                '/\b(?:source\s+links?|quellenlinks?|summary|zusammenfassung|training\s+status|failed|fehlgeschlagen\w*|queue|warteschlange)\b/u',
                $text,
            ) === 1
        ) {
            return false;
        }
        $asksList = preg_match(
            '/\b(?:learn from|lernt von|learns from|know about|weiß über|weiss ueber|wissensquellen?)\b/u',
            $text,
        ) === 1
            || preg_match('/\b(?:which|what|welche\w*|list|show|zeig\w*)\b.{0,40}\b(?:sources?|quellen?|datenquellen?)\b/u', $text) === 1
            || preg_match('/\b(?:sources?|quellen?|datenquellen?)\b.{0,40}\b(?:learn|use[sd]?|lernt|nutzt)\b/u', $text) === 1;

        if (!$asksList) {
            return false;
        }

        return preg_match('/\b(?:bot|chatbot|search|suche|ki-suche|ai search|source|quelle)\b/u', $text) === 1;
    }

    /**
     * "Which pages failed and why?" needs the training summary / Failed queue, not a guessed cause.
     */
    public static function asksWhyTrainingFailed(string $message): bool
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(?:failed|fehlgeschlagen\w*|failure)\b/u', $text) !== 1) {
            return false;
        }
        // A retry request is not a "why" question, even when it names a page.
        if (self::asksToRetryFailedTraining($message)) {
            return false;
        }

        return preg_match('/\b(?:why|warum|weshalb|error|fehler|show|zeig\w*|which|welche\w*|pages?|seiten?)\b/u', $text) === 1
            && preg_match('/\b(?:learn|training|bot|chatbot|queue|warteschlange|source|quelle)\b/u', $text) === 1;
    }

    /**
     * "Is the chatbot's knowledge up to date?" is a read of training status, not a sync card.
     */
    public static function asksAboutKnowledgeHealth(string $message): bool
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(?:sync|refresh|re-?train|neu lernen|jetzt lernen)\b/u', $text) === 1) {
            return false;
        }
        if (preg_match('/\b(?:bot|chatbot|knowledge|training|datenquelle|source|wissens)\b/u', $text) !== 1) {
            return false;
        }

        return preg_match(
            '/\b(?:up to date|upto date|up-to-date|aktuell|training status|how (?:is|are) (?:the )?training'
            . '|is (?:the )?(?:chatbot\'?s? )?knowledge|knowledge (?:up to date|ready|trained))\b/u',
            $text,
        ) === 1;
    }

    /**
     * "Why is the bot answering wrong?" means the website chatbot / AI Search training, not the backend AI Agent.
     */
    public static function asksAboutWrongChatbotAnswers(string $message): bool
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(?:who are you|what are you|wer bist du|was bist du)\b/u', $text) === 1) {
            return false;
        }
        // Thumbs / ratings are usage analytics, not training quality.
        if (preg_match('/\b(?:thumbs?\s*-?\s*(?:down|up)|feedback|bewertet\w*|bewertung\w*|rated|rating)\b/u', $text) === 1) {
            return false;
        }
        if (preg_match('/\b(?:bot|chatbot|chat-bot|ki-chatbot|search|suche)\b/u', $text) !== 1) {
            return false;
        }

        return preg_match(
            '/\b(?:answer(?:ing)?|antwort\w*)\b.{0,40}\b(?:wrong|incorrect|bad|badly|outdated|hallucin\w*|falsch|schlecht|veraltet)\b'
            . '|\b(?:wrong|incorrect|bad|badly|outdated|hallucin\w*|falsch|schlecht|veraltet)\b.{0,40}\b(?:answer\w*|antwort\w*|bot|chatbot)\b'
            . '|\bwhy\s+is\s+(?:the\s+)?(?:bot|chatbot|search)\b/u',
            $text,
        ) === 1;
    }

    /**
     * Usage counts, "how is the search doing?", thumbs-down / schlecht bewertet — not settings or training.
     */
    /**
     * "…is the knowledge up to date, and how many people used the search this week?" also asks for usage.
     */
    public static function alsoAsksForUsageNumbers(string $message): bool
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(?:usage|statistik|nutzung|analytics)\b/u', $text) === 1) {
            return true;
        }

        return preg_match('/\b(?:how many|wie viele|wie oft)\b/u', $text) === 1
            && preg_match('/\b(?:people|leute|visitors?|besuche?r|searches|used|genutzt|benutzt)\b/u', $text) === 1;
    }

    public static function asksAboutUsageAnalytics(string $message): bool
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(?:thumbs?\s*-?\s*(?:down|up)|feedback|bewertet\w*|bewertung\w*|rated|rating)\b/u', $text) === 1) {
            return preg_match('/\b(?:search|suche|chatbot|bot|answer|antwort)\b/u', $text) === 1;
        }
        // "answering wrong / schlecht" without a rating word is training, not KPIs.
        if (self::asksAboutWrongChatbotAnswers($message) || self::asksAboutKnowledgeHealth($message)) {
            return false;
        }
        if (preg_match('/\b(?:usage|statistik|nutzung|analytics)\b/u', $text) === 1) {
            return true;
        }
        if (preg_match('/\b(?:how is|how are|how many|wie (?:viele|oft)|doing|läuft|laeuft)\b/u', $text) !== 1) {
            return false;
        }

        return preg_match(
            '/\b(?:search|suche|chatbot|bot|people|leute|visitors?|besuche?r|searches|nachfragen)\b/u',
            $text,
        ) === 1;
    }

    public static function asksToRetryFailedTraining(string $message): bool
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(?:translat\w*|übersetz\w*|uebersetz\w*)\b/u', $text) === 1) {
            return false;
        }
        if (preg_match('/\b(?:failed|failure|fehlgeschlagen\w*)\b/u', $text) !== 1) {
            return false;
        }
        if (preg_match('/\b(?:fix|retry|erneut|reparier\w*)\b/u', $text) !== 1) {
            return false;
        }

        return preg_match('/\b(?:article|artikel|source|quelle|training|bot|chatbot|one|eintrag)\b/u', $text) === 1;
    }

    /**
     * "Reset the queue item of 'X' that is Processing back to Pending": a reset request without the word "failed".
     * Only used to find the source the editor named; the tool decides whether the item can be reset.
     */
    public static function asksToResetAQueueItem(string $message): bool
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(?:translat\w*|übersetz\w*|uebersetz\w*)\b/u', $text) === 1) {
            return false;
        }
        if (preg_match('/\b(?:reset|retry|requeue|re-queue|zurücksetzen|zuruecksetzen|erneut)\b/u', $text) !== 1) {
            return false;
        }

        return preg_match('/\b(?:queue|items?|eintr\w+)\b/u', $text) === 1;
    }

    /**
     * The one source whose name the editor wrote in quotes (exact name, any case); 0 when none or several match.
     *
     * @param list<array<string, mixed>> $sources
     */
    public static function quotedSourceTarget(string $text, array $sources): int
    {
        $ids = array_values(array_unique(self::matchingSourceIds($text, self::knownSources($sources))));

        return count($ids) === 1 ? $ids[0] : 0;
    }

    public static function asksToRenameADatasource(string $message): bool
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(?:rename|umbenennen|benenne)\b/u', $text) !== 1) {
            return false;
        }
        if (preg_match('/\b(?:folder|ordner|directory|datei|file|page|seite)\b/u', $text) === 1) {
            return false;
        }
        if (
            preg_match('/\bchat-?bots?\b/u', $text) === 1
            && preg_match('/\b(?:source|datenquelle|datasource|quelle)\b/u', $text) !== 1
        ) {
            return false;
        }

        return preg_match('/\b(?:source|datenquelle|datasource|quelle)\b/u', $text) === 1;
    }

    public static function asksToCorrectDatasourceName(string $message): bool
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(?:no|nein|actually|stattdessen)\b/u', $text) !== 1) {
            return false;
        }

        return preg_match('/\b(?:call it|name it|nenn(?:e)? (?:es|sie)|heisse?)\b/u', $text) === 1;
    }

    public static function renamedDatasourceName(string $message): string
    {
        // "Rename 'Old' to 'New'": the new name is the quoted text after "to", not the first quote.
        if (preg_match('/\b(?:to|zu|as)\s+[\'"“”„«»]([^\'"“”„«»]{2,})[\'"“”„«»]/iu', $message, $after) === 1 && trim($after[1]) !== '') {
            return trim($after[1]);
        }
        $quoted = self::quotedNames($message);
        if ($quoted !== []) {
            return $quoted[0];
        }
        if (preg_match('/\b(?:to|zu)\s+(.+?)\s*$/iu', $message, $match) === 1) {
            return trim($match[1], ' .');
        }

        return '';
    }

    public static function asksToChangeSchedulerDescription(string $message): bool
    {
        if (preg_match('/\bscheduler\s+task\b|\bplaneraufgabe\b|\bzeitplaner\b/iu', $message) !== 1) {
            return false;
        }

        return preg_match('/\b(?:description|beschreibung)\b/iu', $message) === 1;
    }

    public static function schedulerTaskUid(string $message): int
    {
        if (preg_match('/\btask\s+(\d+)\b/iu', $message, $match) === 1) {
            return (int) $match[1];
        }

        return 0;
    }

    public static function schedulerDescriptionText(string $message): string
    {
        $quoted = self::quotedNames($message);

        return $quoted[count($quoted) - 1] ?? '';
    }

    public static function asksToChangeAiProvider(string $message): bool
    {
        $hasKey = preg_match('/\b(?:api[\s_-]?key|sk-[A-Za-z0-9_-]{8,})\b/u', $message) === 1;
        if (!$hasKey) {
            return false;
        }

        return preg_match('/\b(?:openai|mistral|gemini|anthropic|gpt-4|provider|switch|set it up|set up)\b/iu', $message) === 1;
    }

    public static function asksToSetDatasourceDescription(string $message): bool
    {
        $text = mb_strtolower($message);
        if (preg_match('/\b(?:description|beschreibung)\b/u', $text) !== 1) {
            return false;
        }

        return preg_match('/\b(?:data\s*sources?|datasources?|datenquellen?)\b/u', $text) === 1;
    }

    /**
     * The sync interval the editor named as daily, hourly or weekly, or an empty string.
     * Quoted text (names, descriptions) is ignored. A request with a clock time, a cron, or two different words is left to the model.
     */
    public static function requestedSyncInterval(string $message): string
    {
        $text = mb_strtolower(trim((string) preg_replace('/[\'"“”„][^\'"“”„]+[\'"“”„]/u', ' ', $message)));
        if ($text === '') {
            return '';
        }
        if (preg_match('/\b(?:sync\w*|synchron\w*|interval\w*|schedul\w*|frequen\w*|refresh\w*|crawl\w*|re-?train\w*|update\s+rate|aktualisier\w*|intervall|rhythmus)\b/u', $text) !== 1) {
            return '';
        }
        if (
            preg_match('/\b(?:at|um|ab)\s+\d{1,2}(?::\d{2})?\b|\b\d{1,2}(?::\d{2})?\s*(?:am|pm|uhr|h)\b|(?:^|\s)[\d*\/,-]+\s+[\d*\/,-]+\s+[\d*\/,-]+\s+[\d*\/,-]+\s+[\d*\/,-]+(?:\s|$)/u', $text) === 1
        ) {
            return '';
        }
        $found = [];
        $patterns = [
            'daily' => '/\bdaily\b|\bevery\s+day\b|\bonce\s+a\s+day\b|\bt(?:ä|ae)glich\b|\bjeden\s+tag\b/u',
            'hourly' => '/\bhourly\b|\bevery\s+hour\b|\bonce\s+an\s+hour\b|\bst(?:ü|ue)ndlich\b|\bjede\s+stunde\b/u',
            'weekly' => '/\bweekly\b|\bevery\s+week\b|\bonce\s+a\s+week\b|\bw(?:ö|oe)chentlich\b|\bjede\s+woche\b/u',
        ];
        foreach ($patterns as $word => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                $found[] = $word;
            }
        }

        return count($found) === 1 ? $found[0] : '';
    }

    /**
     * Adds the interval the editor named to the arguments of a data source save.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function withRequestedInterval(array $arguments, string $message): array
    {
        $interval = self::requestedSyncInterval($message);
        if ($interval !== '') {
            $arguments['interval'] = $interval;
        }

        return $arguments;
    }

    public static function datasourceDescriptionName(string $message): string
    {
        $quoted = self::quotedNames($message);
        // "… data source with uid 13 to 'X'": the uid names the source, the only quote is the description.
        if (count($quoted) < 2 && self::explicitDatasourceUid($message) > 0) {
            return '';
        }

        return $quoted[0] ?? '';
    }

    public static function datasourceDescriptionText(string $message): string
    {
        $quoted = self::quotedNames($message);
        if (count($quoted) >= 2) {
            return $quoted[count($quoted) - 1];
        }
        if (count($quoted) === 1 && self::explicitDatasourceUid($message) > 0) {
            return $quoted[0];
        }

        return '';
    }

    /**
     * The description is saved on the source whose name matches the quote. A different id is ignored.
     *
     * @param list<array<string, mixed>> $sources
     * @return array{status: string, dataId: int, description: string, name: string, ids: list<int>}
     */
    public static function describedSourceUpdate(string $message, array $sources): array
    {
        $name = self::datasourceDescriptionName($message);
        $description = self::datasourceDescriptionText($message);
        $uid = self::explicitDatasourceUid($message);
        if ($name === '' && $uid > 0) {
            return ['status' => 'use', 'dataId' => $uid, 'description' => $description, 'name' => '', 'ids' => [$uid]];
        }
        $ids = $name === '' ? [] : self::exactSourceIdsByName($name, $sources);
        $status = count($ids) === 1 ? 'use' : ($ids === [] ? 'missing' : 'ask');

        return [
            'status' => $status,
            'dataId' => count($ids) === 1 ? $ids[0] : 0,
            'description' => $description,
            'name' => $name,
            'ids' => $ids,
        ];
    }

    /**
     * @param list<array<string, mixed>> $sources
     * @return list<int>
     */
    public static function exactSourceIdsByName(string $name, array $sources): array
    {
        $needle = mb_strtolower(trim($name));
        if ($needle === '') {
            return [];
        }
        $ids = [];
        foreach (self::knownSources($sources) as $uid => $source) {
            $sourceName = mb_strtolower(trim((string) ($source['name'] ?? '')));
            if ($sourceName !== '' && $sourceName === $needle) {
                $ids[] = (int) $uid;
            }
        }

        return $ids;
    }

    public static function isGlobalAiSearchSwitch(string $message): bool
    {
        return preg_match('/\b(?:turn\s+(?:it\s+)?(?:on|off)|enable|disable|switch\s+(?:on|off)|aktivieren|deaktivieren)\b/iu', $message) === 1
            && preg_match('/\b(?:ai[\s-]*search|ki[\s-]*suche)\b/iu', $message) === 1;
    }

    public static function globalAiSearchEnabled(string $message): bool
    {
        return preg_match('/\b(?:turn\s+(?:it\s+)?off|disable|switch\s+off|deaktivieren)\b/iu', $message) !== 1;
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    public static function recentGlobalAiSearchSwitch(array $history): bool
    {
        for ($index = count($history) - 1, $seen = 0; $index >= 0 && $seen < 6; $index--) {
            $entry = $history[$index];
            if (!is_array($entry) || ($entry['role'] ?? '') !== 'user') {
                continue;
            }
            $seen++;
            if (self::isGlobalAiSearchSwitch((string) ($entry['content'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    public static function asksToStopAllDatasourceUse(string $message): bool
    {
        return preg_match('/\b(?:neither|none of them|keines|keiner|beide nicht)\b/iu', $message) === 1;
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    public static function asksToChangeDatasourceUsage(string $message, array $history = []): bool
    {
        if (self::isGlobalAiSearchSwitch($message)) {
            return false;
        }
        if (self::messageChangesDatasourceUsage($message) && !self::asksToStopAllDatasourceUse($message)) {
            return true;
        }
        if (!self::asksToStopAllDatasourceUse($message)) {
            return false;
        }
        if (preg_match('/\b(?:source|datenquelle|datasource|stuff|chat-?bot|search|suche)\b/iu', $message) === 1) {
            return true;
        }

        return self::historyChangesDatasourceUsage($history);
    }

    /**
     * @return array{usageType?: string, activate?: int}
     */
    public static function datasourceUsageFields(string $message): array
    {
        if (self::asksToStopAllDatasourceUse($message)) {
            return ['activate' => 0];
        }
        $text = mb_strtolower($message);
        $onlyChatbot = preg_match('/\bonly the (?:chat-?bot|bot)\b|\bnur (?:der|die|das) (?:chat-?bot|bot)\b/u', $text) === 1;
        $onlySearch = preg_match('/\bonly the search\b|\bnur die suche\b/u', $text) === 1;
        $dropSearch = preg_match('/\b(?:search|suche)\b/u', $text) === 1
            && preg_match("/\b(?:shouldn't|should not|shouldnt|nicht mehr)\b/u", $text) === 1;
        if ($onlyChatbot || $dropSearch) {
            return ['usageType' => 'chatbot'];
        }
        if ($onlySearch) {
            return ['usageType' => 'search'];
        }

        return ['activate' => 0];
    }

    /**
     * @param list<array<string, mixed>> $history
     * @param list<array<string, mixed>> $sources
     * @return array{status: string, dataId: int, ids: list<int>, usageType?: string, activate?: int}
     */
    public static function usageSourceUpdate(string $message, array $history, array $sources): array
    {
        $fields = self::datasourceUsageFields($message);
        $ids = self::mentionedSourceIds(self::usageSourceText($message, $history), $sources);
        $status = count($ids) === 1 ? 'use' : 'ask';
        $update = [
            'status' => $status,
            'dataId' => count($ids) === 1 ? $ids[0] : 0,
            'ids' => $ids,
        ];

        return array_merge($update, $fields);
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    public static function usageSourceText(string $message, array $history): string
    {
        if (!self::asksToStopAllDatasourceUse($message)) {
            return $message;
        }
        $seen = 0;
        for ($index = count($history) - 1; $index >= 0 && $seen < 6; $index--) {
            $entry = $history[$index];
            if (!is_array($entry) || (string) ($entry['role'] ?? '') !== 'user') {
                continue;
            }
            $seen++;
            $content = trim((string) ($entry['content'] ?? ''));
            if ($content !== '' && self::messageChangesDatasourceUsage($content) && !self::asksToStopAllDatasourceUse($content)) {
                return $message . ' ' . $content;
            }
        }

        return $message;
    }

    /**
     * @param list<array<string, mixed>> $sources
     * @return list<int>
     */
    public static function mentionedSourceIds(string $text, array $sources): array
    {
        $words = self::mentionWords($text);
        $known = self::knownSources($sources);
        if ($words === [] || $known === []) {
            return [];
        }
        $scores = [];
        foreach ($known as $uid => $source) {
            $haystack = mb_strtolower(trim(
                (string) ($source['name'] ?? '') . ' '
                . (string) ($source['typeValue'] ?? '') . ' '
                . (string) ($source['typeValuePreview'] ?? '') . ' '
                . (string) ($source['type_value'] ?? ''),
            ));
            $haystack = str_replace(['.', '/', ':', '-', '_'], ' ', $haystack);
            $score = 0;
            foreach ($words as $word) {
                $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u';
                if (preg_match($pattern, $haystack) === 1) {
                    $score++;
                }
            }
            if ($score > 0) {
                $scores[(int) $uid] = $score;
            }
        }
        if ($scores === []) {
            return [];
        }
        $best = max($scores);
        $ids = [];
        foreach ($scores as $uid => $score) {
            if ($score === $best) {
                $ids[] = $uid;
            }
        }

        return $ids;
    }

    private static function messageChangesDatasourceUsage(string $message): bool
    {
        if (self::isGlobalAiSearchSwitch($message)) {
            return false;
        }
        $text = mb_strtolower($message);
        // "Deactivate / switch off / disable the data source ..." sets that source inactive.
        // A create, a sync, or a schedule change in the same sentence is not that.
        if (
            preg_match('/\b(?:deactivate|disable|switch\s+off|turn\s+off|deaktiviere\w*|ausschalten|abschalten)\b/u', $text) === 1
            && preg_match('/\b(?:data\s*source|datasource|datenquelle)\b/u', $text) === 1
            && preg_match('/\b(?:create|add|new|erstell\w*|anleg\w*|hinzuf\w*|sync\w*|refresh\w*|crawl\w*|schedul\w*|interval\w*)\b/u', $text) !== 1
        ) {
            return true;
        }
        $changes = preg_match("/\b(?:shouldn't|should not|shouldnt|nicht mehr)\b.{0,80}\b(?:use|verwend\w*|nutzen)\b/u", $text) === 1
            || preg_match('/\bonly the (?:chat-?bot|bot|search)\b|\bnur (?:der|die|das) (?:chat-?bot|bot|suche)\b/iu', $text) === 1;
        if (!$changes) {
            return false;
        }

        return preg_match('/\b(?:source|datenquelle|datasource|quelle|stuff|chat-?bot|bot|search|suche)\b/u', $text) === 1;
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    private static function historyChangesDatasourceUsage(array $history): bool
    {
        $seen = 0;
        for ($index = count($history) - 1; $index >= 0 && $seen < 6; $index--) {
            $entry = $history[$index];
            if (!is_array($entry) || (string) ($entry['role'] ?? '') !== 'user') {
                continue;
            }
            $seen++;
            if (self::messageChangesDatasourceUsage((string) ($entry['content'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function mentionWords(string $text): array
    {
        if (preg_match_all('/\p{L}{4,}/u', mb_strtolower($text), $matches) < 1) {
            return [];
        }
        $stop = [
            'search', 'suche', 'chatbot', 'chatbots', 'stuff', 'anymore', 'should', 'shouldn', 'neither',
            'them', 'only', 'source', 'sources', 'datasource', 'datasources', 'datenquelle', 'datenquellen',
            'using', 'used', 'use', 'both', 'this', 'that', 'with', 'from', 'have', 'been', 'when', 'your',
            'actually', 'request', 'please', 'bitte',
        ];
        $words = [];
        foreach ($matches[0] as $word) {
            if (!in_array($word, $stop, true)) {
                $words[] = $word;
            }
        }

        return array_values(array_unique($words));
    }

    /**
     * The source named in the sentence, ignoring the new name in quotes.
     *
     * @param list<array<string, mixed>> $sources
     */
    public static function datasourceRenameTarget(string $text, array $sources): int
    {
        $known = self::knownSources($sources);
        $named = self::explicitDatasourceUid($text);
        if ($named > 0 && isset($known[$named])) {
            return $named;
        }
        // Only the new name (the quote after "to") is ignored. A quoted name of the source itself still counts.
        $stripped = preg_replace('/\b(?:to|zu|as)\s+[\'"“”„«»][^\'"“”„«»]*[\'"“”„«»]/iu', ' ', $text, 1, $replaced);
        if ($stripped === null || $replaced === 0) {
            $stripped = preg_replace('/[\'"“”„«»][^\'"“”„«»]*[\'"“”„«»]/u', ' ', $text) ?? $text;
        }

        return self::trainingSourceTarget($stripped, $sources);
    }

    /**
     * The source uid the editor wrote: "uid 17", "data id 17", "data source 17".
     */
    public static function explicitDatasourceUid(string $message): int
    {
        if (preg_match('/\b(?:uid|data\s*id|dataid)\s*#?\s*(\d+)\b/iu', $message, $match) === 1) {
            return (int) $match[1];
        }
        if (preg_match('/\b(?:data\s*source|datasource|datenquelle|quelle)\s+#?(\d+)\b/iu', $message, $match) === 1) {
            return (int) $match[1];
        }

        return 0;
    }

    /**
     * @param list<array<string, mixed>> $sources
     */
    public static function trainingSourceTarget(string $text, array $sources): int
    {
        $known = self::knownSources($sources);
        $only = self::onlyNamedSourceIds($text, $known);
        if (count($only) === 1) {
            return $only[0];
        }
        $matches = self::matchingSourceIds($text, $known);
        if (count($matches) === 1) {
            return $matches[0];
        }
        $topic = self::topicSourceIds($text, $known);
        $excluded = self::excludedSourceIds($text, $known);
        if ($excluded !== []) {
            $filtered = array_values(array_diff($topic, $excluded));
            if (count($filtered) === 1) {
                return $filtered[0];
            }
            if (count($filtered) > 1) {
                $topic = $filtered;
            }
        }

        return count($topic) === 1 ? $topic[0] : 0;
    }

    /**
     * "only the blush one" / "only retry the blush" picks that source when the name matches.
     *
     * @param array<int, array<string, mixed>> $known
     * @return list<int>
     */
    public static function onlyNamedSourceIds(string $text, array $known): array
    {
        if (preg_match_all('/\bonly\s+(?:retry\s+|reset\s+)?(?:the\s+)?(\p{L}{3,})/iu', $text, $matches) < 1) {
            return [];
        }

        return self::sourceIdsMatchingWords($known, $matches[1]);
    }

    /**
     * "leave the engagement one alone" / "not the engagement" drops that source from a topic match.
     *
     * @param array<int, array<string, mixed>> $known
     * @return list<int>
     */
    public static function excludedSourceIds(string $text, array $known): array
    {
        $words = [];
        if (preg_match_all('/\b(?:leave|except|ohne)\s+(?:the\s+)?(\p{L}{3,})/iu', $text, $matches) >= 1) {
            $words = array_merge($words, $matches[1]);
        }
        if (preg_match_all('/\bnot\s+(?:the\s+)?(\p{L}{3,})\b/iu', $text, $matches) >= 1) {
            $words = array_merge($words, $matches[1]);
        }
        if ($words === []) {
            return [];
        }

        return self::sourceIdsMatchingWords($known, $words);
    }

    /**
     * @param array<int, array<string, mixed>> $known
     * @param list<string> $words
     * @return list<int>
     */
    private static function sourceIdsMatchingWords(array $known, array $words): array
    {
        $ids = [];
        foreach ($words as $word) {
            $word = mb_strtolower(trim((string) $word));
            if ($word === '' || in_array($word, ['the', 'one', 'alone', 'this', 'that', 'failed', 'retry', 'item'], true)) {
                continue;
            }
            foreach ($known as $uid => $source) {
                if (!is_array($source)) {
                    continue;
                }
                $name = mb_strtolower(trim((string) ($source['name'] ?? '')));
                if ($name !== '' && str_contains($name, $word)) {
                    $ids[] = (int) $uid;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    public static function chatbotGreetingText(string $message): string
    {
        if (!self::mentionsGreeting($message)) {
            return '';
        }
        if (
            !self::asksToChangeGreeting($message)
            && preg_match('/^\s*(?:what|which|how|show|tell|was|wie|welche\w*|zeig\w*)\b|\?\s*$/iu', $message) === 1
        ) {
            return '';
        }
        $quoted = self::quotedNames($message);

        return $quoted[0] ?? '';
    }

    public static function chatbotRenameTitle(string $message): string
    {
        if (self::asksToRenameADatasource($message) || self::asksToRestoreChatbotSetting($message)) {
            return '';
        }
        if (preg_match('/\b(?:rename|umbenennen|benenne)\b/iu', $message) !== 1) {
            return '';
        }
        if (preg_match('/\bchat-?bots?\b/iu', $message) !== 1) {
            return '';
        }
        $quoted = self::quotedNames($message);
        if ($quoted !== []) {
            return $quoted[0];
        }
        if (preg_match('/\b(?:to|zu|in)\s+(.+?)\s*$/iu', $message, $match) !== 1) {
            return '';
        }
        $title = trim((string) $match[1], ' .');
        $title = trim((string) preg_replace('/\s+(?:rename|umbenennen|benenne)\b.*$/iu', '', $title));

        return trim($title, ' .');
    }

    public static function asksToChangeGreeting(string $message): bool
    {
        if (!self::mentionsGreeting($message)) {
            return false;
        }

        return preg_match('/\b(?:change|set|update|ändere|aendere|setzen|mach)\b/iu', $message) === 1;
    }

    public static function asksToRestoreChatbotSetting(string $message): bool
    {
        return preg_match('/\b(?:change|set|put|switch)\s+it\s+back\b|\bänder\w*\s+(?:es|das)\s+zurück\b|\bwie\s+es\s+war\b/iu', $message) === 1;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function tuneChatbotArguments(string $toolName, array $arguments, string $message): array
    {
        if (!in_array($toolName, ['t3ac_chatbot_settings', 't3ac_chatbot_settings_get'], true)) {
            return $arguments;
        }
        $greeting = self::chatbotGreetingText($message);
        $title = self::chatbotRenameTitle($message);
        if ($greeting === '' && $title === '') {
            return $arguments;
        }
        $settings = [];
        if ($title !== '') {
            $settings['title'] = $title;
        }
        if ($greeting !== '') {
            $settings['first_message'] = $greeting;
        }
        $json = json_encode($settings, JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return $arguments;
        }
        $arguments['operation'] = 'update';
        $arguments['settingsJson'] = $json;

        return $arguments;
    }

    /**
     * A rename, or "No, call it B", keeps that source's uid and only the new name.
     *
     * @param array<string, mixed> $arguments
     * @param list<array<string, mixed>> $history
     * @return array<string, mixed>
     */
    public static function tuneDatasourceArguments(string $toolName, array $arguments, string $message, array $history = []): array
    {
        if ($toolName !== 't3cs_save_datasource') {
            return $arguments;
        }
        $isCorrection = self::asksToCorrectDatasourceName($message);
        if (!self::asksToRenameADatasource($message) && !$isCorrection) {
            return $arguments;
        }
        $name = self::renamedDatasourceName($message);
        if ($name === '') {
            $name = self::namedDatasourceTitle($message);
        }
        if ($name === '') {
            return $arguments;
        }
        $dataId = $isCorrection ? self::openDatasourceRenameId($history) : 0;
        if ($dataId <= 0) {
            $dataId = (int) ($arguments['dataId'] ?? $arguments['data_id'] ?? 0);
        }
        if ($dataId <= 0) {
            return $arguments;
        }
        $tuned = [
            'operation' => 'update',
            'dataId' => $dataId,
            'name' => $name,
        ];
        $rootPageId = (int) ($arguments['rootPageId'] ?? 0);
        if ($rootPageId > 0) {
            $tuned['rootPageId'] = $rootPageId;
        }

        return $tuned;
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    public static function openDatasourceRenameId(array $history): int
    {
        for ($index = count($history) - 1; $index >= 0; $index--) {
            $entry = $history[$index];
            if (!is_array($entry) || ($entry['role'] ?? '') !== 'assistant') {
                continue;
            }
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            $draft = is_array($meta['draft'] ?? null) ? $meta['draft'] : [];
            $tool = (string) ($draft['tool'] ?? $meta['tool'] ?? '');
            if ($tool !== 't3cs_save_datasource') {
                continue;
            }
            if (($draft['applied'] ?? false) === true
                || ($draft['discarded'] ?? false) === true
                || ($draft['failed'] ?? false) === true
            ) {
                continue;
            }
            $baseline = is_array($draft['recordBaseline'] ?? null) ? $draft['recordBaseline'] : [];
            $uid = (int) ($baseline['uid'] ?? 0);
            if ($uid > 0) {
                return $uid;
            }
            $args = $draft['arguments'] ?? [];
            if (is_array($args) && (int) ($args['dataId'] ?? $args['data_id'] ?? 0) > 0) {
                return (int) ($args['dataId'] ?? $args['data_id'] ?? 0);
            }
            if (is_array($args)) {
                foreach ($args as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    if (($row['key'] ?? '') === 'dataId') {
                        $fromRow = (int) ($row['value'] ?? 0);
                        if ($fromRow > 0) {
                            return $fromRow;
                        }
                    }
                }
            }
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function requestTextFromBody(array $body): string
    {
        return trim(trim((string) ($body['userMessage'] ?? '')) . ' ' . trim((string) ($body['requestQuery'] ?? '')));
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    public static function latestAppliedTool(array $history): string
    {
        for ($index = count($history) - 1; $index >= 0; $index--) {
            $entry = $history[$index];
            if (!is_array($entry)) {
                continue;
            }
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            if ((string) ($meta['type'] ?? '') !== 'tool_result' || ($meta['autoRan'] ?? true) !== false) {
                continue;
            }
            if (($meta['success'] ?? true) === false) {
                continue;
            }

            return (string) ($meta['tool'] ?? '');
        }

        return '';
    }

    /**
     * The title or greeting from before the latest applied chatbot card.
     *
     * @param list<array<string, mixed>> $history
     * @return array{uid: int, settings: array<string, mixed>}|null
     */
    public static function previousChatbotSetting(array $history): ?array
    {
        for ($index = count($history) - 1; $index >= 0; $index--) {
            $entry = $history[$index];
            if (!is_array($entry)) {
                continue;
            }
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            if ((string) ($meta['type'] ?? '') !== 'tool_result' || (string) ($meta['tool'] ?? '') !== 't3ac_chatbot_settings') {
                continue;
            }
            if (($meta['autoRan'] ?? true) !== false || ($meta['success'] ?? true) === false) {
                continue;
            }
            $baseline = is_array($meta['recordBaseline'] ?? null) ? $meta['recordBaseline'] : [];
            $uid = (int) ($baseline['uid'] ?? 0);
            $values = is_array($baseline['values'] ?? null) ? $baseline['values'] : [];
            $settings = [];
            foreach (['title', 'first_message'] as $field) {
                if (!array_key_exists($field, $values)) {
                    continue;
                }
                if ($field === 'title' && trim((string) $values[$field]) === '') {
                    continue;
                }
                $settings[$field] = $values[$field];
            }
            if ($uid <= 0 || $settings === []) {
                return null;
            }

            return ['uid' => $uid, 'settings' => $settings];
        }

        return null;
    }

    /**
     * The enable switch from before the latest applied AI Search card.
     *
     * @param list<array<string, mixed>> $history
     * @return array<string, mixed>|null
     */
    public static function previousSearchSetting(array $history): ?array
    {
        $sawApplied = false;
        for ($index = count($history) - 1; $index >= 0; $index--) {
            $entry = $history[$index];
            if (!is_array($entry)) {
                continue;
            }
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            if ((string) ($meta['type'] ?? '') !== 'tool_result' || (string) ($meta['tool'] ?? '') !== 't3as_search_settings') {
                continue;
            }
            if (($meta['autoRan'] ?? true) !== false || ($meta['success'] ?? true) === false) {
                continue;
            }
            $sawApplied = true;
            $enabled = self::enableAiSearchFromAppliedSettings($meta['appliedSettings'] ?? null);
            if ($enabled === null) {
                continue;
            }

            return ['enableAiSearch' => $enabled === 1 ? 0 : 1];
        }

        if (!$sawApplied) {
            return null;
        }

        for ($index = count($history) - 1; $index >= 0; $index--) {
            $entry = $history[$index];
            if (!is_array($entry) || (string) ($entry['role'] ?? '') !== 'user') {
                continue;
            }
            $message = trim((string) ($entry['content'] ?? ''));
            if (!self::isGlobalAiSearchSwitch($message)) {
                continue;
            }

            return ['enableAiSearch' => self::globalAiSearchEnabled($message) ? 0 : 1];
        }

        return null;
    }

    /**
     * @param mixed $settings
     */
    public static function enableAiSearchFromAppliedSettings(mixed $settings): ?int
    {
        if (is_string($settings) && trim($settings) !== '') {
            $decoded = json_decode($settings, true);
            $settings = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($settings)) {
            return null;
        }
        $enabled = $settings['enableAiSearch'] ?? $settings['enable_ai_search'] ?? null;
        if ($enabled !== null && $enabled !== '') {
            return self::truthyEnableValue($enabled);
        }
        foreach ($settings as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = (string) ($row['key'] ?? '');
            if ($key === 'settingsJson' || $key === 'settings_json') {
                $fromJson = self::enableAiSearchFromAppliedSettings($row['value'] ?? null);
                if ($fromJson !== null) {
                    return $fromJson;
                }
            }
            if ($key === 'enableAiSearch' || $key === 'enable_ai_search') {
                $fromRow = self::truthyEnableValue($row['value'] ?? null);
                if ($fromRow !== null) {
                    return $fromRow;
                }
            }
        }

        return null;
    }

    /**
     * @param mixed $value
     */
    private static function truthyEnableValue(mixed $value): ?int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_int($value) || is_float($value)) {
            return ((int) $value) === 1 ? 1 : 0;
        }
        $text = strtolower(trim((string) $value));
        if ($text === '') {
            return null;
        }
        if (in_array($text, ['1', 'true', 'yes', 'on'], true)) {
            return 1;
        }
        if (in_array($text, ['0', 'false', 'no', 'off'], true)) {
            return 0;
        }

        return ((int) $value) === 1 ? 1 : 0;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function tuneUsagePeriodArguments(string $toolName, array $arguments, string $message): array
    {
        if ($toolName !== 't3cs_usage_analytics_summary') {
            return $arguments;
        }
        // Spoken period in the editor message wins over a wrong model period (e.g. this_month for "this week").
        $fromMessage = self::usagePeriodFromMessage($message);
        if ($fromMessage !== '') {
            $arguments['period'] = $fromMessage;

            return $arguments;
        }
        $period = trim((string) ($arguments['period'] ?? ''));
        $normalized = self::usagePeriodAlias($period !== '' ? $period : $message);
        if ($normalized !== '') {
            $arguments['period'] = $normalized;
        }

        return $arguments;
    }

    /**
     * Period named in free text ("this week", "diesen Monat"), not a bare preset token.
     */
    public static function usagePeriodFromMessage(string $message): string
    {
        $lower = mb_strtolower($message);
        if (preg_match('/\bthis\s+week\b|\bdiese\s+woche\b|\bthis_week\b/u', $lower) === 1) {
            return '7d';
        }
        if (preg_match('/\blast\s+month\b|\bletzten?\s+monat\b|\blast_month\b/u', $lower) === 1) {
            return 'last_month';
        }
        if (preg_match('/\bthis\s+month\b|\bdiesen?\s+monat\b|\bthis_month\b/u', $lower) === 1) {
            return 'this_month';
        }
        if (preg_match('/\byesterday\b|\bgestern\b/u', $lower) === 1) {
            return 'yesterday';
        }
        if (preg_match('/\btoday\b|\bheute\b/u', $lower) === 1) {
            return 'today';
        }

        return '';
    }

    public static function usagePeriodAlias(string $text): string
    {
        $fromMessage = self::usagePeriodFromMessage($text);
        if ($fromMessage !== '') {
            return $fromMessage;
        }
        $lower = mb_strtolower(trim($text));
        $compact = preg_replace('/[\s\-]+/', '_', $lower) ?? $lower;

        return match ($compact) {
            'today', 'yesterday', '7d', '14d', '30d', 'this_month', 'last_month', 'custom' => $compact,
            'this_week', 'diese_woche' => '7d',
            default => '',
        };
    }

    /**
     * Words from the request that appear in exactly one source name, or the sources that tie.
     *
     * @param array<int, array<string, mixed>> $known
     * @return list<int>
     */
    public static function topicSourceIds(string $text, array $known): array
    {
        $words = self::significantWords($text);
        if ($words === [] || $known === []) {
            return [];
        }
        $scores = [];
        foreach ($known as $uid => $source) {
            if (!is_array($source)) {
                continue;
            }
            $name = mb_strtolower(trim((string) ($source['name'] ?? '')));
            $score = 0;
            foreach ($words as $word) {
                if ($word !== '' && str_contains($name, $word)) {
                    $score++;
                }
            }
            if ($score > 0) {
                $scores[(int) $uid] = $score;
            }
        }
        if ($scores === []) {
            return [];
        }
        $best = max($scores);
        $ids = [];
        foreach ($scores as $uid => $score) {
            if ($score === $best) {
                $ids[] = $uid;
            }
        }

        return $ids;
    }

    private static function mentionsGreeting(string $message): bool
    {
        return preg_match('/\b(?:welcome message|greeting|begrüß\w*|begruess\w*|willkommens\w*)\b/iu', $message) === 1;
    }

    private static function messageRefreshesADatasource(string $message): bool
    {
        $text = mb_strtolower($message);
        if (
            preg_match('/\b(?:news|nachricht|blog)\b/u', $text) === 1
            && preg_match('/\b(?:bot|chatbot|source|quelle|datenquelle)\b/u', $text) !== 1
        ) {
            return false;
        }
        $refresh = preg_match('/\b(?:refresh|retrain|re-?learn|neu lernen|neu trainieren)\b/u', $text) === 1
            || preg_match('/\blearn (?:that|it|again|this)\b/u', $text) === 1
            || preg_match('/\b(?:outdated|veraltet)\b/u', $text) === 1
            || str_contains($text, 'learn again')
            || str_contains($text, 'nochmal lernen')
            || str_contains($text, 'erneut lernen');
        if (!$refresh) {
            return false;
        }

        return preg_match('/\b(?:bot|chatbot|source|quelle|datenquelle|article|artikel|page|seite)\b/u', $text) === 1
            || self::asksToRefreshEverySource($message);
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    private static function historyAskedToRefreshEverything(array $history): bool
    {
        $seen = 0;
        for ($index = count($history) - 1; $index >= 0 && $seen < 8; $index--) {
            $entry = $history[$index];
            if (!is_array($entry) || (string) ($entry['role'] ?? '') !== 'user') {
                continue;
            }
            $seen++;
            if (self::asksToRefreshEverySource((string) ($entry['content'] ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $sources
     * @return array<int, array<string, mixed>>
     */
    private static function knownSources(array $sources): array
    {
        $known = [];
        foreach ($sources as $uid => $source) {
            if (!is_array($source)) {
                continue;
            }
            $id = (int) ($source['uid'] ?? 0);
            if ($id <= 0 && is_int($uid)) {
                $id = $uid;
            }
            if ($id > 0) {
                $known[$id] = $source;
            }
        }

        return $known;
    }

    /**
     * @return list<string>
     */
    private static function significantWords(string $text): array
    {
        if (preg_match_all('/\p{L}{5,}/u', mb_strtolower($text), $matches) < 1) {
            return [];
        }
        $stop = [
            'please', 'bitte', 'updated', 'chatbot', 'chatbots', 'source', 'sources', 'quelle', 'quellen',
            'datenquelle', 'datenquellen', 'refresh', 'refreshed', 'learn', 'again', 'everything', 'article',
            'artikel', 'about', 'page', 'seite', 'outdated', 'veraltet', 'training', 'failed', 'failure',
            'something', 'makeup', 'which', 'there', 'their', 'should', 'would', 'could',
        ];
        $words = [];
        foreach ($matches[0] as $word) {
            if (!in_array($word, $stop, true)) {
                $words[] = $word;
            }
        }

        return array_values(array_unique($words));
    }

    /**
     * A request to sync every source. A list of every source is not a sync.
     */
    public static function askedForEverySource(string $text): bool
    {
        if (self::asksToRefreshEverySource($text)) {
            return true;
        }
        if (preg_match('/\b(?:sync|synchronis\w*)\b/iu', $text) !== 1) {
            return false;
        }
        $text = mb_strtolower($text);
        foreach ([
            'all sources',
            'all data sources',
            'all datasources',
            'every source',
            'every data source',
            'sync everything',
            'synchronise everything',
            'synchronize everything',
            'alle quellen',
            'alle datenquellen',
            'alles synchronisieren',
        ] as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }
        if (preg_match('/\b(?:all|every|alle)\b(?:\s+\p{L}+){0,3}\s+(?:data\s+)?(?:sources|source|datenquellen|quellen)\b/u', $text) === 1) {
            return true;
        }

        return preg_match('/\bsync all\b/u', $text) === 1
            && preg_match('/\b(sitemap|pdf|faq|q&a)\b/u', $text) !== 1;
    }

    /**
     * "The second one" after a data-source list is that row, not a page translation.
     * "The second page" stays a page.
     *
     * @param list<array<string, mixed>> $sources
     */
    public static function sourceUidFromOrdinal(string $text, array $sources): int
    {
        if (preg_match('/\b(?:first|second|third|fourth|fifth|\d(?:st|nd|rd|th)|erste\w*|zweite\w*|dritte\w*|vierte\w*|fünfte\w*|fuenfte\w*)\s+(?:page|seite)\b/iu', $text) === 1) {
            return 0;
        }
        $index = self::listOrdinalIndex($text);
        if ($index === null) {
            return 0;
        }
        $rows = [];
        foreach ($sources as $source) {
            if (is_array($source) && (int) ($source['uid'] ?? 0) > 0) {
                $rows[] = $source;
            }
        }

        return (int) ($rows[$index]['uid'] ?? 0);
    }

    /**
     * @param list<array<string, mixed>> $history
     * @return list<array<string, mixed>>
     */
    public static function datasourcesInLatestList(array $history): array
    {
        for ($i = count($history) - 1; $i >= 0; --$i) {
            $entry = $history[$i];
            if (!is_array($entry)) {
                continue;
            }
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            if (($meta['type'] ?? '') !== 'tool_result') {
                continue;
            }
            if (($meta['tool'] ?? '') !== 't3cs_list_datasources' || ($meta['success'] ?? true) === false) {
                return [];
            }
            $details = is_array($meta['details'] ?? null) ? $meta['details'] : [];
            $rows = is_array($details['datasources'] ?? null) ? $details['datasources'] : [];
            $sources = [];
            foreach ($rows as $row) {
                if (is_array($row) && (int) ($row['uid'] ?? 0) > 0) {
                    $sources[] = $row;
                }
            }

            return $sources;
        }

        return [];
    }

    /**
     * Sync, activate, or save. A question about the listed source is not one of these.
     */
    public static function changesADatasource(string $text): bool
    {
        return preg_match('/\b(?:sync|synchronis\w*|activate|aktivier\w*|update|save|speicher\w*)\b/iu', $text) === 1;
    }

    private static function listOrdinalIndex(string $text): ?int
    {
        $text = mb_strtolower(trim($text));
        if (preg_match('/\b(?:first|1st|erste[rnms]?|erster)\b/u', $text) === 1) {
            return 0;
        }
        if (preg_match('/\b(?:second|2nd|zweite[rnms]?)\b/u', $text) === 1) {
            return 1;
        }
        if (preg_match('/\b(?:third|3rd|dritte[rnms]?)\b/u', $text) === 1) {
            return 2;
        }
        if (preg_match('/\b(?:fourth|4th|vierte[rnms]?)\b/u', $text) === 1) {
            return 3;
        }
        if (preg_match('/\b(?:fifth|5th|fünfte[rnms]?|fuenfte[rnms]?)\b/u', $text) === 1) {
            return 4;
        }

        return null;
    }

    /**
     * "Sync all of my data sources" is one card for every source, even when the model asks which one.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $context
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function forceSyncOfEverySource(
        string $toolName,
        array &$body,
        array $context,
        BackendUserAuthentication $user,
        string $correlationId,
    ): ?array {
        $text = trim((string) ($body['userMessage'] ?? '')) . ' ' . trim((string) ($body['requestQuery'] ?? ''));
        if (!self::askedForEverySource($text)) {
            return null;
        }
        if (!in_array($toolName, ['ask_clarification', 't3cs_list_datasources', 't3cs_sync_datasource'], true)) {
            return null;
        }
        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        $arguments['scope'] = 'all';
        unset($arguments['dataId'], $arguments['question'], $arguments['options']);
        $body['arguments'] = $arguments;
        if ($toolName === 't3cs_sync_datasource') {
            return null;
        }

        return $this->execute('t3cs_sync_datasource', $context, $body, $user, $correlationId);
    }

    /**
     * JSON and request bodies are arrays, not lists. Callers that need a list of maps use this.
     *
     * @return list<array<string, mixed>>
     */
    public static function listOfMaps(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        /** @var list<array<string, mixed>> $maps */
        $maps = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                $maps[] = $item;
            }
        }

        return $maps;
    }

    /**
     * Decide the sync target from the editor's words and the sources on this site.
     *
     * @param list<array<string, mixed>> $sources
     * @return array{action: string, scope: string, dataId: int, options: list<string>}
     */
    public static function namedSyncDecision(string $text, array $sources, string $scope, int $dataId): array
    {
        $scope = strtolower(trim($scope)) === 'all' ? 'all' : 'one';
        $known = [];
        foreach ($sources as $source) {
            if (!is_array($source)) {
                continue;
            }
            $uid = (int) ($source['uid'] ?? 0);
            if ($uid > 0) {
                $known[$uid] = $source;
            }
        }
        if (self::askedForEverySource($text)) {
            return ['action' => 'keep', 'scope' => 'all', 'dataId' => 0, 'options' => []];
        }

        $namedUid = self::uidNamedInText($text, array_keys($known));
        if ($namedUid > 0 && isset($known[$namedUid])) {
            return ['action' => 'use', 'scope' => 'one', 'dataId' => $namedUid, 'options' => []];
        }

        $matches = self::matchingSourceIds($text, $known);
        if (count($matches) === 1) {
            return ['action' => 'use', 'scope' => 'one', 'dataId' => $matches[0], 'options' => []];
        }
        if (count($matches) > 1) {
            $namedUid = self::uidNamedInText($text, $matches);
            if ($namedUid > 0) {
                return ['action' => 'use', 'scope' => 'one', 'dataId' => $namedUid, 'options' => []];
            }

            return [
                'action' => 'ask',
                'scope' => 'one',
                'dataId' => 0,
                'options' => self::optionLabelsFor($matches, $known),
            ];
        }

        if (self::asksToRefreshADatasource($text) || preg_match('/\b(?:just|only|nur)\b/iu', $text) === 1) {
            $topic = self::topicSourceIds($text, $known);
            if (count($topic) === 1) {
                return ['action' => 'use', 'scope' => 'one', 'dataId' => $topic[0], 'options' => []];
            }
            if (count($topic) > 1) {
                return [
                    'action' => 'ask',
                    'scope' => 'one',
                    'dataId' => 0,
                    'options' => self::optionLabelsFor($topic, $known),
                ];
            }
        }

        if ($scope === 'all') {
            $options = self::optionLabelsFor(array_keys($known), $known);
            if (count($known) === 1) {
                return ['action' => 'use', 'scope' => 'one', 'dataId' => (int) array_key_first($known), 'options' => []];
            }
            if ($options !== []) {
                return ['action' => 'ask', 'scope' => 'one', 'dataId' => 0, 'options' => $options];
            }

            return ['action' => 'keep', 'scope' => 'all', 'dataId' => 0, 'options' => []];
        }
        if ($dataId > 0 && isset($known[$dataId])) {
            return ['action' => 'keep', 'scope' => 'one', 'dataId' => $dataId, 'options' => []];
        }
        if ($dataId > 0) {
            return ['action' => 'notFound', 'scope' => 'one', 'dataId' => $dataId, 'options' => []];
        }

        return ['action' => 'keep', 'scope' => 'one', 'dataId' => 0, 'options' => []];
    }

    /**
     * @param array<int, array<string, mixed>> $known
     * @return list<int>
     */
    private static function matchingSourceIds(string $text, array $known): array
    {
        $quoted = self::quotedNames($text);
        if ($quoted !== []) {
            $ids = [];
            foreach ($known as $uid => $source) {
                $name = mb_strtolower(trim((string) ($source['name'] ?? '')));
                foreach ($quoted as $quote) {
                    if ($name !== '' && $name === mb_strtolower($quote)) {
                        // The same quoted name can appear twice (message and request query): one source, one id.
                        $ids[] = (int) $uid;
                        break;
                    }
                }
            }

            return $ids;
        }

        $types = self::typesNamedInText($text);
        $ids = [];
        foreach ($known as $uid => $source) {
            $name = trim((string) ($source['name'] ?? ''));
            $type = strtolower(trim((string) ($source['type'] ?? '')));
            if ($types !== []) {
                // "sitemap" must not also match a source whose name merely appears in the sentence ("pages").
                if (in_array($type, $types, true) || self::nameMatchesNamedType($name, $types)) {
                    $ids[] = (int) $uid;
                }
                continue;
            }
            if (self::textContainsName($text, $name)) {
                $ids[] = (int) $uid;
            }
        }

        return $ids;
    }

    /**
     * @return list<string>
     */
    private static function quotedNames(string $text): array
    {
        // A quote inside a word is an apostrophe ("What's", "chatbot's"), not the start or end of a name.
        if (preg_match_all('/(?<![\p{L}\p{N}])[\'"“”]([^\'"“”]{2,})[\'"“”](?![\p{L}\p{N}])/u', $text, $matches) < 1) {
            return [];
        }

        return array_values(array_filter(array_map(static fn(string $name): string => trim($name), $matches[1]), static fn(string $name): bool => $name !== ''));
    }

    /**
     * @return list<string>
     */
    private static function typesNamedInText(string $text): array
    {
        $text = mb_strtolower($text);
        $types = [];
        foreach ([
            'web pages' => 'web_pages',
            'web page' => 'web_pages',
            'typo3 pages' => 'typo3_pages',
            'typo3 page' => 'typo3_pages',
            'q & a' => 'qa',
            'q&a' => 'qa',
            'sitemap' => 'sitemap',
            'faq' => 'qa',
            'pdf' => 'pdf',
        ] as $phrase => $type) {
            $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '(?![\p{L}\p{N}])/u';
            if (preg_match($pattern, $text) === 1) {
                $types[$type] = true;
            }
        }

        return array_keys($types);
    }

    /**
     * @param list<string> $types
     */
    private static function nameMatchesNamedType(string $name, array $types): bool
    {
        $name = mb_strtolower($name);
        foreach ($types as $type) {
            if ($type === 'sitemap' && str_contains($name, 'sitemap')) {
                return true;
            }
            if ($type === 'pdf' && str_contains($name, 'pdf')) {
                return true;
            }
            if ($type === 'qa' && (str_contains($name, 'faq') || str_contains($name, 'q&a') || str_contains($name, 'q & a'))) {
                return true;
            }
        }

        return false;
    }

    private static function textContainsName(string $text, string $name): bool
    {
        $name = trim(mb_strtolower($name));
        if (mb_strlen($name) < 4) {
            return false;
        }
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote($name, '/') . '(?![\p{L}\p{N}])/u';

        return preg_match($pattern, mb_strtolower($text)) === 1;
    }

    /**
     * @param list<int> $uids
     */
    private static function uidNamedInText(string $text, array $uids): int
    {
        $found = [];
        foreach ($uids as $uid) {
            if ($uid <= 0) {
                continue;
            }
            $number = preg_quote((string) $uid, '/');
            $pattern = '/(?:\b(?:uid|dataid|data id|source|quelle)\s*#?\s*' . $number . '\b)|(?:\[' . $number . '\])/i';
            if (preg_match($pattern, $text) === 1) {
                $found[] = $uid;
            }
        }

        return count($found) === 1 ? $found[0] : 0;
    }

    /**
     * @param list<int> $ids
     * @param array<int, array<string, mixed>> $known
     * @return list<string>
     */
    private static function optionLabelsFor(array $ids, array $known): array
    {
        $rows = [];
        foreach ($ids as $id) {
            if (isset($known[$id])) {
                $rows[] = $known[$id];
            }
        }

        return self::queueSourceDecision($rows)['options'];
    }

    /**
     * One datasource is used at once. Several become buttons ("Name (type) [uid]"). None stays empty.
     *
     * @param list<array<string, mixed>> $sources
     * @return array{dataId: int, options: list<string>}
     */
    public static function queueSourceDecision(array $sources): array
    {
        $options = [];
        $onlyId = 0;
        foreach ($sources as $source) {
            if (!is_array($source)) {
                continue;
            }
            $uid = (int) ($source['uid'] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            $name = trim((string) ($source['name'] ?? ''));
            $type = trim((string) ($source['type'] ?? ''));
            $label = $name !== '' ? $name : 'Source';
            if ($type !== '') {
                $label .= ' (' . $type . ')';
            }
            $options[] = $label . ' [' . $uid . ']';
            $onlyId = $uid;
        }
        if (count($options) === 1) {
            return ['dataId' => $onlyId, 'options' => []];
        }

        return ['dataId' => 0, 'options' => $options];
    }

    /**
     * The datasource the editor picked from the training-queue question, or 0 when this message is not that answer.
     *
     * @param list<array<string, mixed>> $history
     */
    public static function dataIdFromQueueChoice(string $reply, array $history): int
    {
        $question = self::openQuestionMeta($history);
        if ((string) ($question['askedFor'] ?? '') !== 't3cs_list_queue_items') {
            return 0;
        }
        $options = array_values(array_filter(
            is_array($question['options'] ?? null) ? $question['options'] : [],
            'is_string',
        ));
        $reply = trim($reply);
        foreach ($options as $option) {
            if (self::sameChoice($reply, $option)) {
                return self::uidInBrackets($option);
            }
        }
        $uid = 0;
        if (preg_match('/\[(\d+)\]\s*$/', $reply, $bracket) === 1) {
            $uid = (int) $bracket[1];
        } elseif (preg_match('/^\d+$/', $reply) === 1) {
            $uid = (int) $reply;
        }
        if ($uid > 0) {
            foreach ($options as $option) {
                if (self::uidInBrackets($option) === $uid) {
                    return $uid;
                }
            }
        }

        return 0;
    }

    /**
     * For "which pages failed and why?" without a datasource, look up which sources have Failed
     * items via t3cs_training_summary so the agent never asks "which source?" or dumps Completed rows.
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $arguments
     * @return array{turn: ?array{role: string, content: string, meta: array<string, mixed>}, dataId: int}
     */
    private function resolveFailedQueueAcrossSources(
        array $context,
        string $correlationId,
        array $arguments,
    ): array {
        $rootPageId = $this->listingRootPageId($context);
        if ($rootPageId <= 0) {
            return ['turn' => $this->queueNotice($this->translator->translate('agent.queue.noSite'), $correlationId), 'dataId' => 0];
        }

        $summary = $this->playgroundService->invoke('t3cs_training_summary', [
            'rootPageId' => $rootPageId,
            'dataId' => 0,
        ]);
        $payload = $summary['result'] ?? null;
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : null;
        }
        if (($summary['success'] ?? false) !== true || !is_array($payload)) {
            $message = trim((string) ($summary['message'] ?? ''));

            return [
                'turn' => $this->queueNotice(
                    $message !== '' ? $message : $this->translator->translate('agent.queue.noSources'),
                    $correlationId,
                ),
                'dataId' => 0,
            ];
        }

        $failingSources = [];
        foreach (self::listOfMaps($payload['sources'] ?? null) as $source) {
            $uid = (int) ($source['dataId'] ?? $source['uid'] ?? 0);
            $queue = is_array($source['queue'] ?? null) ? $source['queue'] : [];
            $failed = (int) ($queue['failed'] ?? 0);
            if ($uid > 0 && $failed > 0) {
                $failingSources[] = [
                    'dataId' => $uid,
                    'name' => trim((string) ($source['name'] ?? '')),
                    'failed' => $failed,
                ];
            }
        }

        if ($failingSources === []) {
            return [
                'turn' => $this->queueNotice('There are no failed training items for this site.', $correlationId),
                'dataId' => 0,
            ];
        }

        if (count($failingSources) === 1) {
            return ['turn' => null, 'dataId' => $failingSources[0]['dataId']];
        }

        $limit = max(1, min(500, (int) ($arguments['limit'] ?? 100)));
        $combinedItems = [];
        $totalCount = 0;
        $truncated = false;
        foreach ($failingSources as $source) {
            $listed = $this->playgroundService->invoke('t3cs_list_queue_items', [
                'dataId' => $source['dataId'],
                'status' => 'Failed',
                'limit' => $limit,
            ]);
            $listPayload = $listed['result'] ?? null;
            if (is_string($listPayload)) {
                $decoded = json_decode($listPayload, true);
                $listPayload = is_array($decoded) ? $decoded : null;
            }
            if (($listed['success'] ?? false) !== true || !is_array($listPayload)) {
                continue;
            }
            $totalCount += (int) ($listPayload['totalMatched'] ?? $source['failed']);
            if (($listPayload['truncated'] ?? false) === true) {
                $truncated = true;
            }
            foreach (self::listOfMaps($listPayload['items'] ?? null) as $item) {
                if (count($combinedItems) >= $limit) {
                    $truncated = true;
                    break;
                }
                $combinedItems[] = $item;
            }
        }

        $combined = [
            'statusFilter' => 'Failed',
            'totalCount' => $totalCount,
            'count' => count($combinedItems),
            'truncated' => $truncated,
            'items' => $combinedItems,
        ];
        $pageId = (int) ($context['pageId'] ?? 0);
        $presented = $this->toolResultPresenter->present(
            't3cs_list_queue_items',
            $combined,
            true,
            '',
            $pageId > 0 ? $pageId : null,
            false,
        );

        return [
            'turn' => [
                'role' => 'assistant',
                'content' => (string) $presented['summary'],
                'meta' => [
                    'type' => 'tool_result',
                    'tool' => 't3cs_list_queue_items',
                    'autoRan' => true,
                    'severity' => ToolSeverity::Read->value,
                    'success' => (bool) $presented['success'],
                    'summary' => (string) $presented['summary'],
                    'llmSummary' => $presented['llmSummary'],
                    'facts' => $presented['facts'],
                    'error' => $presented['error'],
                    'readWithoutConfirmation' => true,
                    'correlationId' => $correlationId,
                ],
            ],
            'dataId' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $pendingArguments
     * @return array{turn: array{role: string, content: string, meta: array<string, mixed>}|null, dataId: int}
     */
    private function resolveMissingQueueSource(
        array $context,
        string $correlationId,
        string $questionKey = 'agent.queue.whichSource',
        string $askedFor = 't3cs_list_queue_items',
        array $pendingArguments = [],
    ): array {
        $rootPageId = $this->listingRootPageId($context);
        if ($rootPageId <= 0) {
            return ['turn' => $this->queueNotice($this->translator->translate('agent.queue.noSite'), $correlationId), 'dataId' => 0];
        }

        $listed = $this->playgroundService->invoke('t3cs_list_datasources', ['rootPageId' => $rootPageId]);
        $payload = $listed['result'] ?? null;
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : null;
        }
        if (($listed['success'] ?? false) !== true || !is_array($payload)) {
            $message = trim((string) ($listed['message'] ?? ''));

            return [
                'turn' => $this->queueNotice(
                    $message !== '' ? $message : $this->translator->translate('agent.queue.noSources'),
                    $correlationId,
                ),
                'dataId' => 0,
            ];
        }
        if (isset($payload['error']) && is_string($payload['error']) && trim($payload['error']) !== '') {
            return ['turn' => $this->queueNotice(trim($payload['error']), $correlationId), 'dataId' => 0];
        }

        $sources = self::listOfMaps($payload['datasources'] ?? null);
        $decision = self::queueSourceDecision($sources);
        if ($decision['dataId'] > 0) {
            return ['turn' => null, 'dataId' => $decision['dataId']];
        }
        if ($decision['options'] === []) {
            return ['turn' => $this->queueNotice($this->translator->translate('agent.queue.noSources'), $correlationId), 'dataId' => 0];
        }

        return [
            'turn' => [
                'role' => 'assistant',
                'content' => $this->translator->translate($questionKey),
                'meta' => [
                    'type' => 'clarification',
                    'tool' => 'ask_clarification',
                    'options' => $decision['options'],
                    'contentChoice' => true,
                    'askedFor' => $askedFor,
                    'pendingArguments' => $pendingArguments,
                    'correlationId' => $correlationId,
                    'orchestratorPause' => true,
                ],
            ],
            'dataId' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function siteRootPageId(array $context): int
    {
        $pageId = (int) ($context['pageId'] ?? 0);
        if ($pageId <= 0) {
            return 0;
        }
        try {
            return GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($pageId)->getRootPageId();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * The Dashboard has no open page. One site in the installation is still a root page.
     */
    private function onlySiteRootPageId(): int
    {
        try {
            $sites = GeneralUtility::makeInstance(SiteFinder::class)->getAllSites();
        } catch (\Throwable) {
            return 0;
        }
        $ids = [];
        foreach ($sites as $site) {
            $id = $site->getRootPageId();
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return count($ids) === 1 ? (int) array_key_first($ids) : 0;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function listingRootPageId(array $context): int
    {
        $rootPageId = $this->siteRootPageId($context);

        return $rootPageId > 0 ? $rootPageId : $this->onlySiteRootPageId();
    }

    private function isSiteRoot(int $pageId): bool
    {
        if ($pageId <= 0) {
            return false;
        }
        try {
            GeneralUtility::makeInstance(SiteFinder::class)->getSiteByRootPageId($pageId);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * A named source belongs to one site. Used only when the sent root is missing or not a site root.
     */
    private function siteIdOfDatasource(int $dataId): int
    {
        if ($dataId <= 0 || !class_exists(\NITSAN\NsT3Cs\Domain\Repository\DatasourceRepository::class)) {
            return 0;
        }
        try {
            $row = GeneralUtility::makeInstance(\NITSAN\NsT3Cs\Domain\Repository\DatasourceRepository::class)
                ->findOneByUidAndOptionalSiteId($dataId, 0);
        } catch (\Throwable) {
            return 0;
        }
        $siteId = is_array($row) ? (int) ($row['site_id'] ?? 0) : 0;

        return $this->isSiteRoot($siteId) ? $siteId : 0;
    }

    /**
     * A positive root stays when it is a real site root, or when the editor named that id.
     * A guessed id such as 1 does not replace an explicit 999999.
     */
    public static function resolvedRootPageId(
        int $given,
        bool $givenIsSiteRoot,
        int $fromOpenPage,
        int $fromDataSource,
        int $onlySite,
        bool $keepGiven = false,
    ): int {
        if ($given > 0 && ($givenIsSiteRoot || $keepGiven || $given > 1)) {
            return $given;
        }
        if ($fromOpenPage > 0) {
            return $fromOpenPage;
        }
        if ($fromDataSource > 0) {
            return $fromDataSource;
        }

        return $onlySite > 0 ? $onlySite : 0;
    }

    public static function requestNamesInteger(string $text, int $value): bool
    {
        if ($value <= 0 || trim($text) === '') {
            return false;
        }

        return preg_match('/(?<!\d)' . preg_quote((string) $value, '/') . '(?!\d)/', $text) === 1;
    }

    /**
     * @return array{role: string, content: string, meta: array<string, mixed>}
     */
    private function queueNotice(string $content, string $correlationId): array
    {
        return [
            'role' => 'assistant',
            'content' => $content,
            'meta' => [
                'type' => 'nl_reply',
                'correlationId' => $correlationId,
                'orchestratorPause' => true,
            ],
        ];
    }

    private static function uidInBrackets(string $label): int
    {
        if (preg_match('/\[(\d+)\]\s*$/', $label, $match) !== 1) {
            return 0;
        }

        return (int) $match[1];
    }

    /**
     * The editor clicked an option of the agent's image-text question ("Regenerate all", "Keep current
     * texts", or one of several files with the same name): the tool and target that click stands for.
     *
     * @param list<array<string, mixed>> $history
     * @return array{tool: string, arguments: array<string, int>}|null
     */
    public static function imageTextAnswer(string $reply, array $history): ?array
    {
        $question = self::openQuestionMeta($history);
        $asked = is_array($question['fileMetaOverwrite'] ?? null) ? $question['fileMetaOverwrite'] : [];
        $choices = is_array($asked['choices'] ?? null) ? $asked['choices'] : [];
        if ((int) ($asked['fileUid'] ?? 0) > 0) {
            foreach ($choices as $label) {
                if (self::sameChoice($reply, (string) $label)) {
                    return [
                        'tool' => 't3aa_update_file_metadata',
                        'arguments' => ['fileUid' => (int) $asked['fileUid'], 'languageUid' => (int) ($asked['languageUid'] ?? 0)],
                    ];
                }
            }
        }
        $chosenFileUid = ($question['fileChoice'] ?? false) === true ? self::contentUidFromChoiceText($reply) : 0;
        if ($chosenFileUid > 0) {
            return [
                'tool' => (string) ($question['fileChoiceTool'] ?? '') ?: 't3aa_update_file_metadata',
                'arguments' => ['fileUid' => $chosenFileUid],
            ];
        }

        return null;
    }

    /**
     * The file the editor picked from "Several files are named …" ("1:/folder/photo.jpg [134]").
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $question
     * @return array<string, mixed>
     */
    private static function withChosenFile(array $arguments, array $question, string $reply): array
    {
        $chosenFileUid = ($question['fileChoice'] ?? false) === true ? self::contentUidFromChoiceText($reply) : 0;
        if ($chosenFileUid > 0) {
            unset($arguments['fileUrl']);
            $arguments['fileUid'] = $chosenFileUid;
        }

        return $arguments;
    }

    /**
     * A bare file name that several files share: ask which one. The click goes back to $toolName.
     *
     * @param array<string, mixed> $arguments
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function fileChoiceTurn(array $arguments, string $toolName, string $correlationId): ?array
    {
        $fileUrl = trim((string) ($arguments['fileUrl'] ?? ''));
        if ((int) ($arguments['fileUid'] ?? 0) > 0 || $fileUrl === '' || str_contains(ltrim($fileUrl, '/'), '/')) {
            return null;
        }
        $sameName = self::filesNamed(basename($fileUrl));
        if (count($sameName) < 2) {
            return null;
        }

        return [
            'role' => 'assistant',
            'content' => $this->translator->translate('agent.fileMeta.whichFile', [basename($fileUrl)]),
            'meta' => [
                'type' => 'clarification',
                'tool' => 'ask_clarification',
                'options' => array_map(
                    static fn(array $row): string => sprintf('%d:%s [%d]', $row['storage'], $row['identifier'], $row['uid']),
                    $sameName,
                ),
                // Options are files, not pages.
                'contentChoice' => true,
                'fileChoice' => true,
                'fileChoiceTool' => $toolName,
                'correlationId' => $correlationId,
                'orchestratorPause' => true,
            ],
        ];
    }

    /**
     * Stored texts of the file the arguments point at, read with the file metadata read tool (no AI call).
     *
     * @param array<string, mixed> $arguments
     * @return array{fileUid: int, fileName: string, languageUid: int, fields: array{altText: string, title: string, description: string}}|null
     */
    private function currentFileMetadata(array $arguments): ?array
    {
        $read = array_filter([
            'fileUid' => (int) ($arguments['fileUid'] ?? 0),
            'fileUrl' => trim((string) ($arguments['fileUrl'] ?? '')),
            'languageUid' => (int) ($arguments['languageUid'] ?? 0),
            'isoCode' => trim((string) ($arguments['isoCode'] ?? '')),
        ], static fn(int|string $value): bool => $value !== 0 && $value !== '');
        $result = $this->playgroundService->invoke('t3aa_get_file_metadata', $read);
        if (($result['success'] ?? false) !== true) {
            // Unknown file, no access, …: the preview reports it.
            return null;
        }
        $payload = $result['result'] ?? null;
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }
        if (!is_array($payload) || ($payload['found'] ?? false) !== true || (int) ($payload['file_uid'] ?? 0) <= 0) {
            return null;
        }

        return [
            'fileUid' => (int) $payload['file_uid'],
            'fileName' => (string) ($payload['file_name'] ?? ''),
            'languageUid' => (int) ($payload['language_uid'] ?? 0),
            'fields' => [
                'altText' => (string) ($payload['alt_text'] ?? ''),
                'title' => (string) ($payload['title'] ?? ''),
                'description' => (string) ($payload['description'] ?? ''),
            ],
        ];
    }

    /**
     * Meta of the agent's question the current message answers: the newest clarification with no editor
     * message after it.
     *
     * @param list<array<string, mixed>> $history
     * @return array<string, mixed>
     */
    public static function openQuestionMeta(array $history): array
    {
        for ($i = count($history) - 1; $i >= 0; --$i) {
            $entry = $history[$i];
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            if (($entry['role'] ?? '') === 'user' && ($meta['hidden'] ?? false) !== true) {
                return [];
            }
            if (($entry['role'] ?? '') === 'assistant' && ($meta['type'] ?? '') === 'clarification') {
                return $meta;
            }
        }

        return [];
    }

    public static function writtenInRequest(string $text, string $request): bool
    {
        $normalize = static fn(string $value): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($value)));

        return $text !== '' && str_contains($normalize($request), $normalize($text));
    }

    public static function sameChoice(string $reply, string $choice): bool
    {
        $normalize = static fn(string $text): string => mb_strtolower(trim($text, " \t\n\r\0\x0B.!"));

        return $choice !== '' && $normalize($reply) === $normalize($choice);
    }

    /**
     * Files with that name the editor may read. Files outside their file mounts are not offered.
     *
     * @return list<array{uid: int, storage: int, identifier: string}>
     */
    private static function filesNamed(string $name): array
    {
        if ($name === '') {
            return [];
        }
        $queryBuilder = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('sys_file');
        $queryBuilder->getRestrictions()->removeAll();
        $rows = $queryBuilder->select('uid', 'storage', 'identifier')
            ->from('sys_file')
            ->where(
                $queryBuilder->expr()->eq('name', $queryBuilder->createNamedParameter($name)),
                $queryBuilder->expr()->eq('missing', $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->orderBy('uid')
            ->setMaxResults(50)
            ->executeQuery()
            ->fetchAllAssociative();

        $fileAccess = new RecordsApplyFileAccess(GeneralUtility::makeInstance(ResourceFactory::class));
        $files = [];
        foreach ($rows as $row) {
            if (count($files) >= 9) {
                break;
            }
            if (!$fileAccess->canRead((int) $row['uid'])) {
                continue;
            }
            $files[] = [
                'uid' => (int) $row['uid'],
                'storage' => (int) $row['storage'],
                'identifier' => (string) $row['identifier'],
            ];
        }

        return $files;
    }

    private static function languageTitle(int $languageUid): string
    {
        if ($languageUid <= 0) {
            return '';
        }
        foreach (GeneralUtility::makeInstance(SiteFinder::class)->getAllSites() as $site) {
            foreach ($site->getAllLanguages() as $language) {
                if ($language->getLanguageId() === $languageUid) {
                    return $language->getTitle();
                }
            }
        }

        return '';
    }

    /**
     * A change that could not be prepared (refused, wrong arguments) still belongs in the log.
     *
     * @param array<string, mixed> $arguments
     */
    /**
     * The current values a data-source or chatbot update will replace.
     * Missing when this tool does not update one of those records.
     *
     * @param array<string, mixed> $arguments
     * @return array{table: string, uid: int, values: array<string, mixed>}|null
     */
    private function recordBaseline(string $toolName, array $arguments): ?array
    {
        $target = AgentWriteService::confirmationBaselineTarget($toolName, $arguments);
        if ($target === null) {
            return null;
        }
        try {
            $row = BackendUtility::getRecord($target['table'], $target['uid'], implode(',', $target['fields']));
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($row)) {
            return null;
        }
        $values = [];
        foreach ($target['fields'] as $field) {
            if (array_key_exists($field, $row)) {
                $values[$field] = $row[$field];
            }
        }
        if ($values === []) {
            return null;
        }

        return [
            'table' => $target['table'],
            'uid' => $target['uid'],
            'values' => $values,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function logRefusedPlan(string $correlationId, string $toolName, array $arguments, \Throwable $exception): void
    {
        $this->auditLogger->logToolInvocation($correlationId, $toolName, $arguments, false, 0, mb_substr($exception->getMessage(), 0, 250));
    }

    /**
     * @param array<string, mixed> $tool
     * @param array<string, mixed> $context
     * @param array<string, mixed> $body
     * @return array{role: string, content: string, meta: array<string, mixed>}
     */
    private function processWriteToolTurn(array $tool, array $context, array $body, string $severity, string $correlationId = ''): array
    {
        $toolName = (string) ($tool['name'] ?? '');
        if (!$this->toolPlanResolver->supportsPlanning($toolName)) {
            return [
                'role' => 'assistant',
                'content' => $this->translator->translate('agent.turn.planUnsupported', [$toolName]),
                'meta' => ['type' => 'error', 'tool' => $toolName, 'orchestratorPause' => true],
            ];
        }

        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        $arguments = $this->mergeContextArguments(
            $arguments,
            $context,
            $toolName,
            (string) ($body['provider'] ?? ''),
            self::requestTextFromBody($body),
        );
        $imageBlocked = $this->imageGenerationBlockedByProvider(
            $toolName,
            $arguments,
            (string) ($body['provider'] ?? ''),
            $correlationId,
        );
        if ($imageBlocked !== null) {
            return $imageBlocked;
        }
        /** @var list<array<string, mixed>> $history */
        $history = is_array($body['conversationHistory'] ?? null) ? array_values($body['conversationHistory']) : [];
        $arguments = $this->normalizeWriteToolArguments($toolName, $arguments);
        $arguments = self::withUpdateUid($arguments, $toolName, $history);
        $requestQuery = trim((string) ($body['requestQuery'] ?? ''));
        $arguments = self::seoQueueRemovePageIds($arguments, $toolName, $requestQuery);
        $arguments = self::seoQueueAddRecursiveSubtree($arguments, $toolName, $requestQuery);
        $arguments = self::seoBatchSubpagesOfOpenPage($arguments, $toolName, $requestQuery);
        $arguments = self::openPageAsParent($arguments, (int) ($context['pageId'] ?? 0), $toolName, $requestQuery);
        $arguments = self::openPageAsCreatePid($arguments, (int) ($context['pageId'] ?? 0), $toolName, $requestQuery);
        $arguments = self::openPageAsContentPid($arguments, (int) ($context['pageId'] ?? 0), $toolName, $requestQuery);
        $arguments = self::pinOpenPageForQueueRemove($arguments, (int) ($context['pageId'] ?? 0), $toolName, $requestQuery);
        $gateRequest = trim((string) ($body['requestForGate'] ?? ''));
        $routerFileUids = is_array($body['routerFileUids'] ?? null)
            ? array_values(array_filter(array_map('intval', $body['routerFileUids']), static fn(int $uid): bool => $uid > 0))
            : [];
        $arguments = $this->enrichPlannedToolArguments($toolName, $arguments, $history, $gateRequest !== '' ? $gateRequest : $requestQuery, $routerFileUids);
        if ($toolName === 'write_table' && $requestQuery !== '') {
            $arguments['requestQuery'] = $requestQuery;
        }
        $refuseRemove = self::refuseQueueRemoveOnAddRequest($toolName, $requestQuery);
        if ($refuseRemove !== null) {
            return [
                'role' => 'assistant',
                'content' => $refuseRemove,
                'meta' => [
                    'type' => 'info',
                    'tool' => $toolName,
                    'success' => true,
                    'orchestratorPause' => true,
                    'correlationId' => $correlationId,
                ],
            ];
        }
        $refuseNamedOpen = self::refuseSeoQueueOpenPageForNamedTitle(
            $toolName,
            $arguments,
            $context,
            $requestQuery,
        );
        if ($refuseNamedOpen !== null) {
            return [
                'role' => 'assistant',
                'content' => $refuseNamedOpen,
                'meta' => [
                    'type' => 'error',
                    'tool' => $toolName,
                    'orchestratorPause' => true,
                    'correlationId' => $correlationId,
                ],
            ];
        }
        $translateClarify = self::clarifyAmbiguousTranslateContent(
            $toolName,
            $arguments,
            (int) ($context['pageId'] ?? 0),
            $requestQuery,
            $correlationId,
        );
        if ($translateClarify !== null) {
            return $translateClarify;
        }
        $arguments = self::pinTranslateContentToOpenPage(
            $arguments,
            $toolName,
            (int) ($context['pageId'] ?? 0),
            $requestQuery,
        );
        if (in_array(strtolower($toolName), self::SITE_WIDE_QUEUE_TOOLS, true)) {
            $workspaceUser = $GLOBALS['BE_USER'] ?? null;
            if ($workspaceUser instanceof \TYPO3\CMS\Core\Authentication\BackendUserAuthentication && (int) $workspaceUser->workspace > 0) {
                $message = $this->translator->translate('agent.queue.draftWorkspace');
                if ($message === 'agent.queue.draftWorkspace') {
                    $message = 'The queues are shared by the whole site and cannot be changed from a draft workspace. Switch to the Live workspace first. Nothing was added.';
                }

                return [
                    'role' => 'assistant',
                    'content' => $message,
                    'meta' => ['type' => 'error', 'tool' => $toolName, 'correlationId' => $correlationId, 'orchestratorPause' => true],
                ];
            }
        }
        if (strtolower($toolName) === 't3ai_mass_translation_queue_requeue') {
            $arguments = self::requeueFailedOnly($arguments, $requestQuery);
        }
        $languageTurn = $this->unavailableLanguageTurn($toolName, $context, $requestQuery, $correlationId);
        if ($languageTurn !== null) {
            return $languageTurn;
        }
        $languageTurn = $this->ambiguousLanguageTurn($toolName, $context, trim((string) ($body['userMessage'] ?? '')) . ' ' . $requestQuery, $correlationId);
        if ($languageTurn !== null) {
            return $languageTurn;
        }
        $parsedGlossaryPair = null;
        if (strtolower($toolName) === 't3ai_glossary_save') {
            $parsedGlossaryPair = GlossaryPairRequest::parse($requestQuery);
            if ($parsedGlossaryPair !== null) {
                $arguments['sourceTerm'] = $parsedGlossaryPair['source'];
                $arguments['targetTerm'] = $parsedGlossaryPair['target'];
            }
            $siteLanguages = GlossarySaveLanguage::siteLanguages($context);
            $choice = GlossarySaveLanguage::resolve($requestQuery, $siteLanguages);
            $options = $choice['options'] ?? null;
            if (isset($choice['languageUid'])) {
                $arguments['languageUid'] = (int) $choice['languageUid'];
            } elseif ($parsedGlossaryPair !== null && is_array($options)) {
                unset($arguments['languageUid']);
            } elseif ($parsedGlossaryPair !== null && (int) ($arguments['languageUid'] ?? 0) <= 0) {
                $targets = array_values(array_filter(
                    $siteLanguages,
                    static fn(array $language): bool => (int) ($language['id'] ?? 0) > 0,
                ));
                if (count($targets) === 1) {
                    $arguments['languageUid'] = (int) $targets[0]['id'];
                }
            }
            if (is_array($options) && $parsedGlossaryPair === null) {
                return $this->glossaryLanguageQuestion(array_values(array_filter($options, 'is_string')), $correlationId);
            }
        }

        if (strtolower($toolName) === 't3as_search_settings') {
            $arguments = AgentRunner::searchSettingsArgumentsForRequest(
                $arguments,
                $requestQuery !== '' ? $requestQuery : $gateRequest,
            );
        }

        try {
            $plan = $this->toolPlanResolver->plan($toolName, $arguments);
        } catch (UnsupportedPlanException $exception) {
            $this->logRefusedPlan($correlationId, $toolName, $arguments, $exception);

            return [
                'role' => 'assistant',
                'content' => $exception->getMessage(),
                'meta' => ['type' => 'error', 'tool' => $toolName, 'orchestratorPause' => true],
            ];
        } catch (NoChangeRequiredException $exception) {
            return [
                'role' => 'assistant',
                'content' => $exception->getMessage(),
                'meta' => [
                    'type' => 'info',
                    'tool' => $toolName,
                    'success' => true,
                    'orchestratorPause' => true,
                ],
            ];
        } catch (\InvalidArgumentException $exception) {
            if (
                $parsedGlossaryPair !== null
                && str_contains($exception->getMessage(), 'languageUid')
            ) {
                $options = GlossarySaveLanguage::resolve($requestQuery, GlossarySaveLanguage::siteLanguages($context))['options'] ?? null;
                if (is_array($options)) {
                    return $this->glossaryLanguageQuestion(array_values(array_filter($options, 'is_string')), $correlationId);
                }
            }
            // Wrong arguments (a record that does not exist, a wrong field): no card, and the turn
            // goes on so the model can correct the call.
            $this->logRefusedPlan($correlationId, $toolName, $arguments, $exception);

            return [
                'role' => 'assistant',
                'content' => $this->translator->translate('agent.turn.planInvalid', [$exception->getMessage()]),
                'meta' => [
                    'type' => 'tool_result',
                    'tool' => $toolName,
                    'toolCallLabel' => $this->editorLabelService->resolve($tool),
                    'severity' => $severity,
                    'success' => false,
                    'error' => $exception->getMessage(),
                    'autoRan' => false,
                    'facts' => [],
                    // Without the request, a refused call cannot be told apart from a wrong call afterwards.
                    'trace' => [[
                        'step' => 'plan',
                        'tool' => $toolName,
                        'request' => self::refusedRequestForTrace($arguments),
                        'response' => $exception->getMessage(),
                        'status' => 'refused',
                    ]],
                ],
            ];
        } catch (\Throwable $exception) {
            $this->logRefusedPlan($correlationId, $toolName, $arguments, $exception);

            return [
                'role' => 'assistant',
                'content' => $this->translator->translate('agent.turn.planFailed', [$toolName, $exception->getMessage()]),
                'meta' => ['type' => 'error', 'tool' => $toolName, 'orchestratorPause' => true],
            ];
        }

        $plainRequest = trim((string) ($body['userMessage'] ?? '')) . ' ' . trim((string) ($body['requestQuery'] ?? ''));
        if (
            $plan->fields === []
            && (
                self::chatbotRenameTitle($plainRequest) !== ''
                || self::chatbotGreetingText($plainRequest) !== ''
                || self::asksToRenameADatasource($plainRequest)
            )
        ) {
            $sentence = $this->translator->translate('agent.draft.noFields');
            if ($sentence === '' || $sentence === 'agent.draft.noFields') {
                $sentence = 'That change has no fields, so nothing was prepared.';
            }

            return [
                'role' => 'assistant',
                'content' => $sentence,
                'meta' => ['type' => 'info', 'tool' => $toolName, 'orchestratorPause' => true],
            ];
        }

        $shownTool = $plan->toolName !== '' && $plan->toolName !== $toolName ? $plan->toolName : $toolName;
        $editorLabel = $shownTool === $toolName
            ? $this->editorLabelService->resolve($tool)
            : $this->editorLabelService->resolveByName($shownTool);
        $draftCard = $this->draftService->buildDraftCard($plan, $severity);
        $draftCard['editorLabel'] = $editorLabel;
        $extra = [];
        // Media CE create + place/attach (or "new Text & Media …"): after Apply, attach the pending file.
        // Clarification answers live in requestForGate / latest user text, not always in requestQuery.
        // "Put that picture on this page" alone must still wire pendingAttach when the model creates textmedia.
        if ($shownTool === 'write_table' && $plan->action === 'create') {
            $gateRequest = trim((string) ($body['requestForGate'] ?? ''));
            $latestUser = AgentPromptBuilder::latestUserRequestText($history);
            $attachProbe = $gateRequest !== '' ? $gateRequest : ($latestUser !== '' ? $latestUser : $requestQuery);
            $wantsAttach = AgentAttachTargetRequest::asksForNewContentElementAttach($requestQuery)
                || AgentAttachTargetRequest::asksForNewContentElementAttach($attachProbe)
                || (
                    self::planCreatesMediaContent($plan)
                    && (
                        AgentRequestedFiles::asksToAttachOrPlaceFile($requestQuery)
                        || AgentRequestedFiles::asksToAttachOrPlaceFile($attachProbe)
                    )
                );
            if ($wantsAttach) {
                // Only pending/generated files for this turn — never the first upload in the whole conversation.
                $pending = AgentPromptBuilder::pendingAttachFileUids($history, $attachProbe);
                $fileUid = $pending[0] ?? 0;
                if ($fileUid <= 0) {
                    $router = is_array($body['routerFileUids'] ?? null) ? $body['routerFileUids'] : [];
                    $fileUid = (int) ($router[0] ?? 0);
                }
                if ($fileUid > 0) {
                    $extra['pendingAttachFileUid'] = $fileUid;
                }
            }
        }
        $baseline = $this->recordBaseline($plan->toolName !== '' ? $plan->toolName : $toolName, $arguments);
        if ($baseline !== null) {
            $extra['recordBaseline'] = $baseline;
            $draftCard['recordBaseline'] = $baseline;
        }
        $this->draftService->persistDraft($draftCard, $plan, $arguments, $this->draftSession, null, $extra);

        $content = ($draftCard['kind'] ?? '') === SatelliteToolPlanService::PLAN_KIND_TOOL_CONFIRMATION
            ? (string) ($draftCard['summary'] ?? $this->translator->translate('agent.draft.proposed', [$editorLabel]))
            : $this->translator->translate('agent.draft.proposed', [$editorLabel]);
        if ($shownTool === 't3aa_accessibility_scan_run') {
            $confirm = $this->translator->translate('agent.turn.confirmAccessibilityScan');
            if ($confirm === 'agent.turn.confirmAccessibilityScan' || $confirm === '') {
                $confirm = 'Please confirm to start the scan.';
            }
            $content = $confirm;
        }
        $content .= $this->translationProviderNotice($toolName, $arguments, $requestQuery);

        return [
            'role' => 'assistant',
            'content' => $content,
            'meta' => [
                'type' => 'inline_draft',
                'tool' => $shownTool,
                'editorLabel' => $editorLabel,
                'severity' => $severity,
                'draft' => $draftCard,
                'previews' => $this->previewsForChange($arguments, [], $history, $requestQuery),
                'orchestratorPause' => true,
            ],
        ];
    }

    /**
     * Draft creates a content type that can hold a file (Text & Media / Text & Images / Image).
     */
    public static function planCreatesMediaContent(ToolPlan $plan): bool
    {
        foreach ($plan->fields as $field) {
            if ($field->table !== 'tt_content' || strtolower($field->field) !== 'ctype') {
                continue;
            }
            $cType = strtolower(trim((string) $field->proposedValue));

            return in_array($cType, ['textmedia', 'textpic', 'image'], true);
        }

        return false;
    }

    /**
     * "Add a text element … on this page": keep the create on the open page when the model drifts to Home.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function openPageAsContentPid(array $arguments, int $openPageId, string $toolName, string $requestQuery): array
    {
        if ($openPageId <= 0 || strtolower(trim($toolName)) !== 'write_table') {
            return $arguments;
        }
        $table = strtolower(trim((string) ($arguments['tableName'] ?? $arguments['table'] ?? '')));
        if ($table !== 'tt_content' || strtolower(trim((string) ($arguments['action'] ?? ''))) !== 'create') {
            return $arguments;
        }
        if (isset($arguments['beforeUid']) || isset($arguments['afterUid'])) {
            return $arguments;
        }
        if (preg_match('/\b(this|current|open)\s+page\b|\b(diese|aktuelle)\s+seite\b/iu', $requestQuery) !== 1) {
            return $arguments;
        }
        // Another named page in the request ("on the Contact page like this page"): leave the model's pid.
        if (AgentTargetPageResolver::namedPageTitle($requestQuery) !== null
            || AgentTargetPageResolver::mentionedPageUids($requestQuery) !== []) {
            return $arguments;
        }
        $data = $arguments['data'] ?? [];
        $wasString = is_string($data);
        if ($wasString) {
            $decoded = json_decode($data, true);
            $data = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($data) || isset($data['beforeUid']) || isset($data['afterUid'])) {
            return $arguments;
        }
        $pid = isset($data['pid']) && is_numeric($data['pid']) ? (int) $data['pid'] : 0;
        // Negative pid means "after record X" — never rewrite that into "first on the open page".
        if ($pid <= 0 || $pid === $openPageId) {
            return $arguments;
        }
        $data['pid'] = $openPageId;
        $arguments['data'] = $wasString ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $data;

        return $arguments;
    }

    /**
     * A new page made with write_table needs a place. Without a pid (an editor's group cannot insert on page 0) or
     * with the site root the model took for "Home", the page belongs under the open page, unless the request says
     * "root" or "top level".
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function openPageAsCreatePid(array $arguments, int $openPageId, string $toolName, string $requestQuery): array
    {
        if ($openPageId <= 0 || strtolower(trim($toolName)) !== 'write_table') {
            return $arguments;
        }
        $table = strtolower(trim((string) ($arguments['tableName'] ?? $arguments['table'] ?? '')));
        if ($table !== 'pages' || strtolower(trim((string) ($arguments['action'] ?? ''))) !== 'create') {
            return $arguments;
        }
        if (isset($arguments['beforeUid']) || isset($arguments['afterUid'])) {
            return $arguments;
        }
        $data = $arguments['data'] ?? [];
        $wasString = is_string($data);
        if ($wasString) {
            $decoded = json_decode($data, true);
            $data = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($data) || isset($data['beforeUid']) || isset($data['afterUid'])) {
            return $arguments;
        }
        $pid = isset($data['pid']) && is_numeric($data['pid']) ? (int) $data['pid'] : 0;
        $useOpenPage = $pid <= 0;
        if (
            !$useOpenPage
            && $pid !== $openPageId
            && preg_match('/\b(root|top[- ]?level|site\s*root|wurzel|oberste\w*)\b/iu', $requestQuery) !== 1
        ) {
            try {
                $parent = \TYPO3\CMS\Backend\Utility\BackendUtility::getRecord('pages', $pid, 'pid,is_siteroot');
            } catch (\Throwable) {
                $parent = null;
            }
            $useOpenPage = is_array($parent) && ((int) ($parent['pid'] ?? 1) === 0 || (int) ($parent['is_siteroot'] ?? 0) === 1);
        }
        if (!$useOpenPage) {
            return $arguments;
        }
        $data['pid'] = $openPageId;
        $arguments['data'] = $wasString ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $data;

        return $arguments;
    }

    /**
     * The page tree is written from the prompt alone. A model that sends a short prompt ("Home") for
     * "a structure with Home, About, Services, Contact" gets a tree with one page, so the editor's own
     * request is part of the prompt.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function withEditorRequestAsStructurePrompt(array $arguments, string $toolName, string $requestQuery): array
    {
        if (strtolower(trim($toolName)) !== 't3ai_create_page_structure' || $requestQuery === '') {
            return $arguments;
        }
        $prompt = trim((string) ($arguments['prompt'] ?? ''));
        if ($prompt !== '' && mb_stripos($prompt, $requestQuery) !== false) {
            return $arguments;
        }
        if ($prompt !== '' && mb_strlen($prompt) >= mb_strlen($requestQuery)) {
            return $arguments;
        }
        $arguments['prompt'] = trim($requestQuery . ($prompt !== '' ? "\n" . $prompt : ''));

        return $arguments;
    }

    /**
     * The model reads "Home" in "a structure with Home, About, Services" as the existing start page and
     * sends it as the parent. Without a word like "root" or "top level", the pages belong under the open page.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function openPageAsParent(array $arguments, int $openPageId, string $toolName, string $requestQuery): array
    {
        $parentId = (int) ($arguments['parentPageId'] ?? 0);
        if (
            $openPageId <= 0
            || $parentId <= 0
            || $parentId === $openPageId
            || !in_array(strtolower(trim($toolName)), self::PARENT_PAGE_TOOLS, true)
            || preg_match('/\b(root|top[- ]?level|site\s*root|wurzel|oberste\w*)\b/iu', $requestQuery) === 1
        ) {
            return $arguments;
        }
        try {
            $parent = \TYPO3\CMS\Backend\Utility\BackendUtility::getRecord('pages', $parentId, 'pid,is_siteroot');
        } catch (\Throwable) {
            return $arguments;
        }
        if (is_array($parent) && ((int) ($parent['pid'] ?? 1) === 0 || (int) ($parent['is_siteroot'] ?? 0) === 1)) {
            $arguments['parentPageId'] = $openPageId;
        }

        return $arguments;
    }

    /**
     * "Remove page 138" keeps that uid. A request with no number still uses the open page.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function seoQueueRemovePageIds(array $arguments, string $toolName, string $requestQuery): array
    {
        if (strtolower(trim($toolName)) !== 't3ai_mass_seo_queue_remove') {
            return $arguments;
        }
        $named = AgentTargetPageResolver::mentionedPageUids($requestQuery);
        if ($named !== []) {
            $arguments['pageIds'] = $named;
        }

        return $arguments;
    }

    /**
     * "Home and all its subpages" must use pageId + recursive (Mass SEO filter), never an invented pageIds tree.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function seoQueueAddRecursiveSubtree(array $arguments, string $toolName, string $requestQuery): array
    {
        if (strtolower(trim($toolName)) !== 't3ai_mass_seo_queue_add') {
            return $arguments;
        }
        if (preg_match(
            '/\b(all\s+(?:its\s+|the\s+)?subpages?|and\s+all\s+(?:its\s+)?subpages?|und\s+alle\s+unterseiten)\b/iu',
            $requestQuery,
        ) !== 1) {
            return $arguments;
        }
        // The invented list is dropped; the first named page stays the root when no pageId was given.
        $firstListed = 0;
        $listed = $arguments['pageIds'] ?? null;
        if (is_string($listed)) {
            $listed = preg_split('/[\s,;]+/', trim($listed, " \t\n\r\0\x0B\"'[]")) ?: [];
        }
        if (is_array($listed)) {
            foreach ($listed as $listedId) {
                if ((int) $listedId > 0) {
                    $firstListed = (int) $listedId;
                    break;
                }
            }
        }
        unset($arguments['pageIds']);
        if ((int) ($arguments['pageId'] ?? 0) <= 0 && trim((string) ($arguments['pageUrl'] ?? '')) === '' && $firstListed > 0) {
            $arguments['pageId'] = $firstListed;
        }
        $arguments['recursive'] = true;

        return $arguments;
    }

    /**
     * "SEO for all subpages of this page" must use the subpages. A list that is only the open page
     * is the page on screen, so it is dropped and the subpage lookup runs.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function seoBatchSubpagesOfOpenPage(array $arguments, string $toolName, string $requestQuery): array
    {
        if (strtolower(trim($toolName)) !== 't3ai_generate_seo_batch') {
            return $arguments;
        }
        if (preg_match(
            '/\b(?:all\s+(?:its\s+|the\s+)?subpages?|subpages?\s+of\s+(?:this|the|that)\s+page|und\s+alle\s+unterseiten|unterseiten\s+(?:dieser|der)\s+seite)\b/iu',
            $requestQuery,
        ) !== 1) {
            return $arguments;
        }
        $parent = (int) ($arguments['pageId'] ?? 0);
        if ($parent <= 0) {
            return $arguments;
        }
        $listed = self::positivePageIdList($arguments['pageIds'] ?? null);
        if ($listed !== [] && $listed !== [$parent]) {
            return $arguments;
        }
        unset($arguments['pageIds']);
        if (self::entriesNameOnlyPage($arguments['entries'] ?? null, $parent)) {
            unset($arguments['entries']);
        }

        return $arguments;
    }

    /**
     * @return list<int>
     */
    private static function positivePageIdList(mixed $pageIds): array
    {
        if (is_string($pageIds)) {
            $pageIds = preg_split('/[\s,;]+/', trim($pageIds, " \t\n\r\0\x0B\"'[]")) ?: [];
        }
        if (!is_array($pageIds)) {
            return [];
        }
        $ids = [];
        foreach ($pageIds as $pageId) {
            $pageId = (int) $pageId;
            if ($pageId > 0) {
                $ids[$pageId] = $pageId;
            }
        }

        return array_values($ids);
    }

    private static function entriesNameOnlyPage(mixed $entries, int $pageId): bool
    {
        if (is_string($entries)) {
            $decoded = json_decode($entries, true);
            $entries = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($entries) || $entries === []) {
            return false;
        }
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                return false;
            }
            $id = (int) ($entry['pageId'] ?? 0);
            unset($entry['pageId'], $entry['pageUrl']);
            if ($id !== $pageId || $entry !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * A named page for the SEO/Google list must not silently queue the open Layout page.
     *
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $context
     */
    public static function refuseSeoQueueOpenPageForNamedTitle(
        string $toolName,
        array $arguments,
        array $context,
        string $requestQuery,
    ): ?string {
        if (strtolower(trim($toolName)) !== 't3ai_mass_seo_queue_add') {
            return null;
        }
        $named = AgentTargetPageResolver::namedPageTitle($requestQuery);
        if ($named === null) {
            return null;
        }
        $lockedPageId = (int) ($context['lockedPageId'] ?? 0);
        if ($lockedPageId > 0) {
            return null;
        }
        // The editor named the page that is open: that is the page to queue, not a different one.
        $details = is_array($context['details'] ?? null) ? $context['details'] : [];
        $openPage = is_array($details['page'] ?? null) ? $details['page'] : [];
        $openTitle = trim((string) ($openPage['title'] ?? ''));
        if ($openTitle !== '' && mb_strtolower($openTitle) === mb_strtolower($named)) {
            return null;
        }
        $openPageId = (int) ($context['pageId'] ?? 0);
        $targetPageId = (int) ($arguments['pageId'] ?? 0);
        if ($targetPageId <= 0 && self::hasExplicitPageIdList($arguments['pageIds'] ?? null)) {
            return null;
        }
        if ($openPageId > 0 && ($targetPageId === $openPageId || $targetPageId <= 0)) {
            return sprintf(
                'I need the page "%s", not the page that is open. Nothing was queued.',
                $named,
            );
        }

        return null;
    }

    /**
     * Translate-content must target an element on the open page. A guessed uid from another page is dropped;
     * the only element on this page is used when there is exactly one.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function pinTranslateContentToOpenPage(array $arguments, string $toolName, int $openPageId, string $requestQuery = ''): array
    {
        if (strtolower(trim($toolName)) !== 't3ai_translate_content' || $openPageId <= 0) {
            return $arguments;
        }
        $arguments['pageId'] = $openPageId;
        // A button the editor clicked ("Coastal travel [713]") is the element to translate.
        $chosen = self::chosenContentUidOnPage($requestQuery, $openPageId);
        if ($chosen > 0) {
            $arguments['contentUid'] = $chosen;

            return $arguments;
        }
        // "the first / second / last element": the position the editor named wins over a guessed uid.
        $position = self::requestedElementPosition($requestQuery);
        if ($position !== null) {
            $rows = self::defaultLanguageContentOnPage($openPageId);
            $row = $rows === [] ? null : ($position === -1 ? $rows[count($rows) - 1] : ($rows[$position - 1] ?? null));
            if (is_array($row) && (int) ($row['uid'] ?? 0) > 0) {
                $arguments['contentUid'] = (int) $row['uid'];

                return $arguments;
            }
        }
        $contentUid = (int) ($arguments['contentUid'] ?? 0);
        if ($contentUid > 0) {
            $pid = self::contentElementPid($contentUid);
            if ($pid === $openPageId) {
                return $arguments;
            }
            unset($arguments['contentUid']);
        }
        $only = self::soleDefaultLanguageContentUid($openPageId);
        if ($only > 0) {
            $arguments['contentUid'] = $only;
        }

        return $arguments;
    }

    /**
     * The position of the element a request names ("translate the first element into French"):
     * 1-based, or -1 for the last one. Null when the request names no position.
     */
    public static function requestedElementPosition(string $request): ?int
    {
        $noun = '(?:content\s+)?(?:element|paragraph|block|section|inhaltselement|absatz|abschnitt)';
        $words = [
            'first' => 1, '1st' => 1, 'erste' => 1,
            'second' => 2, '2nd' => 2, 'zweite' => 2,
            'third' => 3, '3rd' => 3, 'dritte' => 3,
            'fourth' => 4, '4th' => 4, 'vierte' => 4,
            'fifth' => 5, '5th' => 5, 'fünfte' => 5,
            'last' => -1, 'letzte' => -1,
        ];
        if (preg_match('/(?<![\p{L}\p{N}_])(' . implode('|', array_map('preg_quote', array_keys($words))) . ')(?:[nrsm])?\s+' . $noun . '(?![\p{L}\p{N}_])/iu', $request, $match) !== 1) {
            return null;
        }

        return $words[mb_strtolower($match[1])] ?? null;
    }

    private static function contentElementPid(int $contentUid): int
    {
        if ($contentUid <= 0) {
            return 0;
        }
        try {
            $row = BackendUtility::getRecord('tt_content', $contentUid, 'uid,pid');
        } catch (\Throwable) {
            return 0;
        }

        return is_array($row) ? (int) ($row['pid'] ?? 0) : 0;
    }

    /**
     * Several elements share the named title on this page — ask which one (buttons).
     *
     * @param array<string, mixed> $arguments
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    public static function clarifyAmbiguousTranslateContent(
        string $toolName,
        array $arguments,
        int $openPageId,
        string $requestQuery,
        string $correlationId,
    ): ?array {
        if (strtolower(trim($toolName)) !== 't3ai_translate_content' || $openPageId <= 0 || $requestQuery === '') {
            return null;
        }
        // The editor already picked one ("Coastal travel [713]"): do not ask again.
        if (self::chosenContentUidOnPage($requestQuery, $openPageId) > 0) {
            return null;
        }
        $needle = '';
        if (preg_match('/["“]([^"”]{2,80})["”]/u', $requestQuery, $quoted) === 1) {
            $needle = trim((string) $quoted[1]);
        } elseif (preg_match(
            '/\b(?:element|inhaltselement)\s+["“]?([^"”\n,]{2,80}?)["”]?\s+(?:on|into|to|nach|ins|auf)\b/iu',
            $requestQuery,
            $quoted,
        ) === 1) {
            $needle = trim((string) $quoted[1]);
        }
        if ($needle === '' || preg_match('/\b(this|that|the|diese|dieses|content)\b/iu', $needle) === 1) {
            // Fall back: a header on this page that appears in the request and matches more than once.
            foreach (self::defaultLanguageContentOnPage($openPageId) as $row) {
                $header = trim((string) ($row['header'] ?? ''));
                if ($header === '' || mb_stripos($requestQuery, $header) === false) {
                    continue;
                }
                $matches = self::contentUidsMatchingHeaderOnPage($openPageId, $header);
                if (count($matches) >= 2) {
                    $needle = $header;
                    break;
                }
            }
        }
        if ($needle === '') {
            return null;
        }
        $matches = self::contentUidsMatchingHeaderOnPage($openPageId, $needle);
        if (count($matches) < 2) {
            return null;
        }
        $options = [];
        foreach ($matches as $match) {
            $options[] = sprintf('%s [%d]', $match['header'] !== '' ? $match['header'] : 'Element', $match['uid']);
        }

        return [
            'role' => 'assistant',
            'content' => sprintf('Which content element called "%s" should I translate?', $needle),
            'meta' => [
                'type' => 'clarification',
                'tool' => 'ask_clarification',
                'options' => $options,
                // The options are content elements, not pages: a click must not be read as a page choice.
                'contentChoice' => true,
                'correlationId' => $correlationId,
                'orchestratorPause' => true,
            ],
        ];
    }

    /**
     * The uid in a picked option such as "Coastal travel [713]", or 0. Only a reply that ends with the
     * bracketed uid counts.
     */
    public static function contentUidFromChoiceText(string $request): int
    {
        return preg_match('/\[(\d{1,10})\]\s*$/u', trim($request), $match) === 1 ? (int) $match[1] : 0;
    }

    /** A picked element uid that really is an element of the open page, or 0. */
    private static function chosenContentUidOnPage(string $request, int $openPageId): int
    {
        $uid = self::contentUidFromChoiceText($request);

        return $uid > 0 && self::contentElementPid($uid) === $openPageId ? $uid : 0;
    }

    private static function soleDefaultLanguageContentUid(int $pageId): int
    {
        $rows = self::defaultLanguageContentOnPage($pageId);
        if (count($rows) !== 1) {
            return 0;
        }

        return (int) ($rows[0]['uid'] ?? 0);
    }

    /**
     * @return list<array{uid: int, header: string}>
     */
    private static function contentUidsMatchingHeaderOnPage(int $pageId, string $needle): array
    {
        $needle = mb_strtolower(trim($needle));
        $matches = [];
        foreach (self::defaultLanguageContentOnPage($pageId) as $row) {
            $header = trim((string) ($row['header'] ?? ''));
            if ($header !== '' && mb_strtolower($header) === $needle) {
                $matches[] = ['uid' => (int) $row['uid'], 'header' => $header];
            }
        }

        return $matches;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function defaultLanguageContentOnPage(int $pageId): array
    {
        try {
            $query = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('tt_content');
            $query->getRestrictions()->removeAll();
            $rows = $query
                ->select('uid', 'header')
                ->from('tt_content')
                ->where(
                    $query->expr()->eq('pid', $query->createNamedParameter($pageId, Connection::PARAM_INT)),
                    $query->expr()->eq('sys_language_uid', $query->createNamedParameter(0, Connection::PARAM_INT)),
                    $query->expr()->eq('deleted', $query->createNamedParameter(0, Connection::PARAM_INT)),
                )
                ->orderBy('sorting', 'ASC')
                ->setMaxResults(50)
                ->executeQuery()
                ->fetchAllAssociative();
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * Add requests must not open a remove card. Null when the remove tool is allowed.
     */
    public static function refuseQueueRemoveOnAddRequest(string $toolName, string $requestQuery): ?string
    {
        $tool = strtolower(trim($toolName));
        if (!in_array($tool, ['t3ai_mass_seo_queue_remove', 't3ai_mass_translation_queue_remove'], true)) {
            return null;
        }
        if ($requestQuery === '') {
            return null;
        }
        $asksRemove = preg_match(
            '/\b(remove|delete|drop|cancel|take\b[^.?!]{0,40}\bout|out\s+of|get\s+rid|clear|entfern\w*|lösch\w*|stornier\w*|abbrechen|raus\w*|herausnehm\w*|aus\s+der)\b/iu',
            $requestQuery,
        ) === 1;
        if ($asksRemove) {
            return null;
        }
        $asksAdd = preg_match(
            '/\b(add|put|schedule|hinzu\w*|aufnehm\w*|einplan\w*)\b/iu',
            $requestQuery,
        ) === 1;
        if (!$asksAdd) {
            return null;
        }

        return $tool === 't3ai_mass_seo_queue_remove'
            ? 'You asked to add pages to the SEO queue, not remove them. If they are already queued, say so — do not remove them.'
            : 'You asked to add pages to the translation queue, not remove them. If they are already queued, say so — do not remove them.';
    }

    /**
     * "Retry the failed ones" means every failed row. A page id the model copied from the open page or
     * from a finished row would requeue nothing, so the list is dropped unless the editor gave numbers.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function requeueFailedOnly(array $arguments, string $requestQuery): array
    {
        if (!empty($arguments['includeFinished'])) {
            return $arguments;
        }
        if (
            preg_match('/\b(fail\w*|fehlgeschlag\w*|fehler\w*|errors?)\b/iu', $requestQuery) === 1
            && preg_match('/\d/', $requestQuery) !== 1
        ) {
            unset($arguments['pageIds'], $arguments['pageId'], $arguments['pid']);
            $arguments['includeFinished'] = false;
        }

        return $arguments;
    }

    /**
     * Translate-only adapters (DeepL / Google) are not agent providers. When the editor asks for one,
     * or AI Features / the site default is one of them, the card must say which provider is really used.
     *
     * @var array<string, string>
     */
    private const TRANSLATE_ONLY_ADAPTER_LABELS = [
        'ns_t3ai.deepl_translate' => 'DeepL',
        'ns_t3ai.google_translate' => 'Google Translate',
    ];

    /**
     * @param array<string, mixed> $arguments
     */
    private function translationProviderNotice(string $toolName, array $arguments, string $requestQuery): string
    {
        if (!self::isTranslateTool($toolName)) {
            return '';
        }
        $requested = self::translateOnlyNameFromQuery($requestQuery)
            ?? $this->translateOnlyNameFromConfiguration($arguments);
        if ($requested === null) {
            return '';
        }
        $used = trim((string) ($arguments['aiProvider'] ?? ''));
        if ($used === '' || strtolower($used) === 'default') {
            $used = $this->translator->translate('agent.translate.defaultProvider');
            if ($used === 'agent.translate.defaultProvider') {
                $used = 'your default AI provider';
            }
        }
        $label = $this->translator->translate('agent.translate.providerNotice', [$requested, $used]);
        if ($label === 'agent.translate.providerNotice') {
            $label = sprintf(
                "%s can't be used in the agent, so this translation uses %s. For %s, use the page translation dialog.",
                $requested,
                $used,
                $requested,
            );
        }

        return "\n\n" . $label;
    }

    /**
     * @internal Exposed for unit tests.
     */
    public static function translateOnlyNameFromQuery(string $requestQuery): ?string
    {
        if (preg_match('/\b(deepl|google\s*translate|google)\b/iu', $requestQuery, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    /**
     * @internal Exposed for unit tests.
     */
    public static function translateOnlyNameFromAdapterType(string $adapterType): ?string
    {
        $type = Provider::normalizeAdapterType($adapterType);

        return self::TRANSLATE_ONLY_ADAPTER_LABELS[$type] ?? null;
    }

    /**
     * Selected chat provider cannot make images → no confirm card; ask the editor to switch.
     *
     * @param array<string, mixed> $arguments
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function imageGenerationBlockedByProvider(
        string $toolName,
        array $arguments,
        string $sessionProvider,
        string $correlationId,
    ): ?array {
        if (strtolower(trim($toolName)) !== 't3ai_generate_image') {
            return null;
        }
        $providerId = trim((string) ($arguments['aiProvider'] ?? ''));
        if ($providerId === '' || $providerId === AgentProviderOptions::DEFAULT) {
            $providerId = trim($sessionProvider);
        }
        $provider = self::resolveProviderForImageGate($providerId, $arguments);
        if ($provider === null || $provider->canGenerateImages()) {
            return null;
        }

        $title = trim($provider->title);
        $label = $title !== '' ? $title : $provider->identifier;

        $content = $this->translator->translate('agent.turn.imageProviderCannotGenerate', [$label]);
        if ($content === '' || $content === 'agent.turn.imageProviderCannotGenerate') {
            $content = sprintf(
                '%s cannot create images. Switch the AI Agent provider to OpenAI, Stability AI or MidJourney (or enable T3Planet Credits), then ask again. No image was prepared.',
                $label,
            );
        }

        return [
            'role' => 'assistant',
            'content' => $content,
            'meta' => [
                'type' => 'info',
                'tool' => $toolName,
                'success' => false,
                'imageGenerationUnavailable' => true,
                'correlationId' => $correlationId,
                'orchestratorPause' => true,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function resolveProviderForImageGate(string $providerIdentifier, array $arguments): ?Provider
    {
        try {
            $lookup = GeneralUtility::makeInstance(ProviderLookupInterface::class);
            $storagePid = null;
            $pageId = (int) ($arguments['pageId'] ?? $arguments['pid'] ?? 0);
            if ($pageId > 0) {
                try {
                    $storagePid = GeneralUtility::makeInstance(SiteStorageContext::class)
                        ->resolveStoragePidFromPageId($pageId);
                } catch (\Throwable) {
                    $storagePid = null;
                }
            }
            $providerIdentifier = trim($providerIdentifier);
            if ($providerIdentifier !== '' && $providerIdentifier !== AgentProviderOptions::DEFAULT) {
                return $lookup->findByIdentifier($providerIdentifier, $storagePid);
            }

            return $lookup->findDefault($storagePid);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function providerIdentifierCanGenerateImages(string $providerIdentifier): bool
    {
        $provider = self::resolveProviderForImageGate($providerIdentifier, []);

        return $provider instanceof Provider && $provider->canGenerateImages();
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function translateOnlyNameFromConfiguration(array $arguments): ?string
    {
        $pageId = self::pageIdFromTranslateArguments($arguments);
        if ($pageId <= 0) {
            return null;
        }

        try {
            $storagePid = GeneralUtility::makeInstance(SiteStorageContext::class)
                ->resolveStoragePidFromPageId($pageId);
            if ($storagePid === null || $storagePid <= 0) {
                return null;
            }

            $providers = GeneralUtility::makeInstance(ProviderLookupInterface::class);
            $candidates = [];
            $configuredId = $this->configuredTranslationProviderIdentifier($storagePid);
            if ($configuredId !== null) {
                $candidates[] = $providers->findByIdentifier($configuredId, $storagePid);
            }
            $candidates[] = $providers->findDefault($storagePid);

            foreach ($candidates as $provider) {
                if (!$provider instanceof Provider || !$provider->isEnabled) {
                    continue;
                }
                $label = self::translateOnlyNameFromAdapterType($provider->adapterType);
                if ($label !== null) {
                    return $label;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private function configuredTranslationProviderIdentifier(int $storagePid): ?string
    {
        try {
            $settings = GeneralUtility::makeInstance(ExtensionSettingsService::class)
                ->getAll('ns_t3ai', $storagePid);
        } catch (\Throwable) {
            return null;
        }

        $value = trim((string) ($settings['defaultProviderForTranslation'] ?? 'default'));
        if ($value === '' || strtolower($value) === 'default') {
            return null;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $arguments
     * @internal Exposed for unit tests.
     */
    public static function pageIdFromTranslateArguments(array $arguments): int
    {
        foreach (['pageId', 'pid'] as $key) {
            $pageId = (int) ($arguments[$key] ?? 0);
            if ($pageId > 0) {
                return $pageId;
            }
        }
        if (isset($arguments['pageIds']) && is_array($arguments['pageIds'])) {
            return (int) ($arguments['pageIds'][0] ?? 0);
        }

        return 0;
    }

    /**
     * The model sometimes sends the languages as {"languageUids":[1]} or {"languageUid":1}. The card and
     * the queue tool both want the plain list.
     */
    public static function unwrapLanguageConfig(mixed $value): mixed
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || !in_array($trimmed[0], ['{', '['], true)) {
                return $value;
            }
            $decoded = json_decode($trimmed, true);
            if (!is_array($decoded)) {
                return $value;
            }
            $value = $decoded;
        }
        if (!is_array($value) || array_is_list($value)) {
            return $value;
        }
        foreach (['languageUids', 'languageUid', 'languageIds', 'languageId', 'languages', 'language'] as $key) {
            if (array_key_exists($key, $value)) {
                $inner = $value[$key];

                return is_array($inner) ? $inner : [$inner];
            }
        }

        return $value;
    }

    public static function isTranslateTool(string $toolName): bool
    {
        return in_array(strtolower(trim($toolName)), ['t3ai_translate_content', 't3ai_translate_page', 't3ai_translate_news', 't3ai_record_translate'], true);
    }

    /**
     * The turn that ends a request for a language the site does not have, or null.
     *
     * @param array<string, mixed> $context
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function unavailableLanguageTurn(string $toolName, array $context, string $requestQuery, string $correlationId): ?array
    {
        if ($requestQuery === '' || (!RequestedLanguage::isLanguageTool($toolName) && !RequestedLanguage::isQueueAddRequestForRemoval($toolName, $requestQuery))) {
            return null;
        }
        $siteLanguages = GlossarySaveLanguage::siteLanguages($context);
        $missing = RequestedLanguage::unavailable($requestQuery, $siteLanguages);
        if ($missing === null) {
            return null;
        }
        $message = $this->translator->translate('agent.language.notAvailable', [$missing, RequestedLanguage::titles($siteLanguages)]);
        if ($message === 'agent.language.notAvailable') {
            $message = sprintf(
                "%s isn't a language of this site (available: %s). Nothing was changed. Pick one of the site languages.",
                $missing,
                RequestedLanguage::titles($siteLanguages),
            );
        }

        return [
            'role' => 'assistant',
            'content' => $message,
            'meta' => ['type' => 'error', 'tool' => $toolName, 'correlationId' => $correlationId, 'orchestratorPause' => true],
        ];
    }

    /**
     * One spoken language can be several site languages (UK, US, EN). Ask which one.
     *
     * @param array<string, mixed> $context
     * @return array{role: string, content: string, meta: array<string, mixed>}|null
     */
    private function ambiguousLanguageTurn(string $toolName, array $context, string $requestQuery, string $correlationId): ?array
    {
        $tool = strtolower(trim($toolName));
        if ($requestQuery === '' || $tool === 't3ai_glossary_save') {
            return null;
        }
        if (!RequestedLanguage::isLanguageTool($toolName) && !RequestedLanguage::isQueueAddRequestForRemoval($toolName, $requestQuery)) {
            return null;
        }
        $siteLanguages = GlossarySaveLanguage::siteLanguages($context);
        $namedTitles = 0;
        foreach ($siteLanguages as $language) {
            if (RequestedLanguage::titleInRequest($requestQuery, (string) ($language['title'] ?? ''))) {
                ++$namedTitles;
            }
        }
        // "UK and US" already names the targets. Ask only when one language name fits several of them.
        if ($namedTitles >= 2) {
            return null;
        }
        $selected = RequestedLanguage::selected($requestQuery, $siteLanguages);
        if (count($selected) < 2) {
            return null;
        }
        $options = [];
        foreach ($selected as $language) {
            $title = trim((string) ($language['title'] ?? ''));
            if ($title !== '') {
                $options[] = $title;
            }
        }
        if (count($options) < 2) {
            return null;
        }
        $question = $this->translator->translate('agent.language.whichTarget');
        if ($question === '' || $question === 'agent.language.whichTarget') {
            $question = 'Which language should I use?';
        }

        return [
            'role' => 'assistant',
            'content' => $question,
            'meta' => [
                'type' => 'clarification',
                'tool' => 'ask_clarification',
                'options' => $options,
                'correlationId' => $correlationId,
                'orchestratorPause' => true,
            ],
        ];
    }

    /**
     * @param list<string> $options
     * @return array{role: string, content: string, meta: array<string, mixed>}
     */
    private function glossaryLanguageQuestion(array $options, string $correlationId): array
    {
        $question = $this->translator->translate('agent.glossary.whichLanguage');
        if ($question === '' || $question === 'agent.glossary.whichLanguage') {
            $question = 'Which language should I save this word in?';
        }

        return [
            'role' => 'assistant',
            'content' => $question,
            'meta' => [
                'type' => 'clarification',
                'tool' => 'ask_clarification',
                'options' => array_values($options),
                'correlationId' => $correlationId,
                'orchestratorPause' => true,
            ],
        ];
    }

    /**
     * The image a prepared change is about (alt text / metadata of a file), shown on the card.
     * For a new textmedia draft, pending unattached files from this conversation are shown too
     * so "Put that picture on this page" is not an empty card.
     *
     * @param array<string, mixed> $arguments
     * @param array<mixed> $target
     * @param list<array<string, mixed>> $history
     * @return list<array{fileUid: int, url: string, href: string, name: string, alt: string}>
     */
    private function previewsForChange(array $arguments, array $target, array $history = [], string $request = ''): array
    {
        if (!isset($this->mediaPreviews)) {
            return [];
        }
        $previews = $this->mediaPreviews->forRecord((string) ($target['table'] ?? ''), (int) ($target['uid'] ?? 0));
        if ($previews !== []) {
            return $previews;
        }
        $previews = $this->mediaPreviews->forDetails($arguments);
        if ($previews !== []) {
            return $previews;
        }
        $pending = AgentPromptBuilder::pendingAttachFileUids($history, $request);
        if ($pending === []) {
            return [];
        }

        return $this->mediaPreviews->forDetails([
            'fileUids' => implode(',', array_map(static fn(int $uid): string => (string) $uid, $pending)),
        ]);
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function mergeContextArguments(
        array $arguments,
        array $context,
        string $toolName = '',
        string $providerIdentifier = '',
        string $requestText = '',
    ): array {
        // An id and a URL for the same target: the id (e.g. from an applied result) wins, a guessed URL must not contradict it.
        foreach ([['pageId', 'pageUrl'], ['parentPageId', 'parentPageUrl']] as [$idKey, $urlKey]) {
            if ((int) ($arguments[$idKey] ?? 0) > 0 && trim((string) ($arguments[$urlKey] ?? '')) !== '') {
                unset($arguments[$urlKey]);
            }
        }

        // Models often call the search word "query" (or "q"); these tools only know "search", and a
        // missing word must not turn into an empty result.
        if (in_array(strtolower(trim($toolName)), ['pages_search', 'content_search', 'record_search'], true)) {
            foreach (['query', 'q', 'term', 'keyword', 'text'] as $alias) {
                if (trim((string) ($arguments['search'] ?? '')) === '' && isset($arguments[$alias]) && is_string($arguments[$alias])) {
                    $arguments['search'] = $arguments[$alias];
                }
                unset($arguments[$alias]);
            }
        }

        // A limit of 1 hides a second element with a similar name, so the Agent never sees an ambiguity.
        if (strtolower(trim($toolName)) === 'content_search') {
            $searchLimit = (int) ($arguments['limit'] ?? 20);
            if ($searchLimit > 0 && $searchLimit < 5) {
                $arguments['limit'] = 5;
            }
        }

        // The editor named a page, or picked one after "I can't find that page". That page wins
        // over the page on screen and over a page id the model guessed.
        $lockedPageId = (int) ($context['lockedPageId'] ?? 0);
        if ($lockedPageId > 0) {
            $context['pageId'] = $lockedPageId;
            unset($arguments['pageId'], $arguments['pageUrl']);
            // SEO/translation queue add: a model pageIds list of the open page must not beat the named page.
            if (in_array(strtolower(trim($toolName)), ['t3ai_mass_seo_queue_add', 't3ai_mass_translation_queue_add'], true)) {
                unset($arguments['pageIds']);
                $arguments['pageId'] = $lockedPageId;
            }
        }

        $pageId = (int) ($context['pageId'] ?? 0);
        if (strtolower(trim($toolName)) === 't3ai_mass_seo_queue_add') {
            $fromUrl = self::pageIdsWrittenAsUrl((string) ($arguments['pageUrl'] ?? ''));
            if ($fromUrl !== [] && !self::hasExplicitPageIdList($arguments['pageIds'] ?? null)) {
                $arguments['pageIds'] = $fromUrl;
                unset($arguments['pageUrl']);
            }
        }
        // The model named another page by URL: the page on screen must not be added as a second, conflicting target.
        $namesPageByUrl = trim((string) ($arguments['pageUrl'] ?? '')) !== '' && !isset($arguments['pageId']);
        // An explicit SEO queue list is the whole request. The open page must not replace it.
        $namesSeoQueuePages = in_array(strtolower(trim($toolName)), ['t3ai_mass_seo_queue_add', 't3ai_mass_seo_queue_remove'], true)
            && self::hasExplicitPageIdList($arguments['pageIds'] ?? null);
        if (
            $pageId > 0
            && !$namesPageByUrl
            && !$namesSeoQueuePages
            && !$this->toolIgnoresLayoutPageContext($toolName)
        ) {
            $arguments['pageId'] ??= $pageId;
            // Do not force pid onto *_search tools — that scoped site-wide searches to the current page only.
            if (!$this->toolUsesOptionalSearchPid($toolName)) {
                $arguments['pid'] ??= $pageId;
            }
            // Only for tools whose `uid` means pages.uid (never content_get / other entity uids).
            if ($this->toolUsesPageIdAsUid($toolName)) {
                $arguments['uid'] ??= $pageId;
            }
        }

        // "Create a page here / under this page": the open page is the parent unless the model named another one.
        if (
            $pageId > 0
            && in_array(strtolower(trim($toolName)), self::PARENT_PAGE_TOOLS, true)
            && (int) ($arguments['parentPageId'] ?? 0) <= 0
            && trim((string) ($arguments['parentPageUrl'] ?? '')) === ''
        ) {
            $arguments['parentPageId'] = $pageId;
        }

        // The SEO queue add does not read pid. The open page must not appear as "Pid" on the card.
        if (strtolower(trim($toolName)) === 't3ai_mass_seo_queue_add') {
            unset($arguments['pid']);
        }

        // News lives in storage folders, not on the Layout page. Models often send the open page
        // as pid (or 0); that empties the search. Drop those so record_search is site-wide (page access).
        if (strtolower(trim($toolName)) === 'record_search') {
            $table = strtolower(trim((string) ($arguments['tableName'] ?? $arguments['table'] ?? '')));
            $pidArg = array_key_exists('pid', $arguments) ? (int) $arguments['pid'] : -1;
            if ($pidArg <= 0) {
                unset($arguments['pid']);
            } elseif (
                $table === 'tx_news_domain_model_news'
                && $pageId > 0
                && $pidArg === $pageId
            ) {
                unset($arguments['pid']);
            }
        }

        $languageId = (int) ($context['languageId'] ?? 0);
        if ($languageId > 0) {
            $arguments['targetLanguageUid'] ??= $languageId;
        }

        $record = is_array($context['record'] ?? null) ? $context['record'] : null;
        if ($record !== null) {
            if (isset($record['uid'])) {
                $arguments['uid'] ??= (int) $record['uid'];
            }
            if (isset($record['table'])) {
                $arguments['table'] ??= (string) $record['table'];
            }
        }

        // The workspace follows the editor: the one they work in, otherwise "MCP Server > Workspace
        // selection" (Live when none is chosen). It is applied for this call only and never replaced
        // by a model-supplied value; the workspace_* tools take their own workspaceId argument.
        if (
            !str_starts_with(strtolower(trim($toolName)), 'workspace_')
            && !in_array(strtolower(trim($toolName)), self::WORKSPACE_EXEMPT_TOOLS, true)
        ) {
            $workspaceId = (int) ($context['workspaceId'] ?? 0);
            $beUser = $GLOBALS['BE_USER'] ?? null;
            if (isset($this->workspaceTarget) && $beUser instanceof BackendUserAuthentication) {
                $workspaceId = $this->workspaceTarget->resolve($workspaceId, $beUser);
            }
            unset($arguments['workspaceId']);
            if ($workspaceId > 0) {
                $arguments['workspaceId'] = $workspaceId;
            }
        }

        $storageUid = (int) ($context['storageUid'] ?? 0);
        if ($storageUid > 0) {
            $arguments['storageUid'] ??= $storageUid;
        }

        $module = trim((string) ($context['module'] ?? ''));
        if ($module !== '') {
            $arguments['module'] ??= $module;
        }

        // Agent provider selection → MCP McpInvocationContext (`aiProvider` arg).
        // Do not stamp a chat-only provider onto image generation — the confirm card would lie.
        // Translate tools must not inherit the chat provider (T3AF-PVD-14): MCP honors
        // defaultProviderForTranslation (DeepL/Google) when aiProvider is left unset.
        $provider = trim($providerIdentifier);
        if (
            $provider !== ''
            && $provider !== AgentProviderOptions::DEFAULT
            && (!isset($arguments['aiProvider']) || trim((string) $arguments['aiProvider']) === '')
            && !($toolName === 't3ai_generate_image' && !self::providerIdentifierCanGenerateImages($provider))
            && !self::isTranslateTool($toolName)
        ) {
            $arguments['aiProvider'] = $provider;
        }

        // The remove tool only reads pageIds. "This page" is the open page when no list was sent.
        if (in_array(strtolower(trim($toolName)), ['t3ai_mass_seo_queue_remove', 't3ai_mass_translation_queue_remove'], true)) {
            if (!self::hasExplicitPageIdList($arguments['pageIds'] ?? null)) {
                $removePageId = (int) ($arguments['pageId'] ?? 0);
                if ($removePageId > 0) {
                    $arguments['pageIds'] = [$removePageId];
                }
            }
            unset($arguments['pageId'], $arguments['pid']);
        }

        $toolKey = strtolower(trim($toolName));
        if (in_array($toolKey, self::ROOT_PAGE_TOOLS, true)) {
            $given = (int) ($arguments['rootPageId'] ?? 0);
            $givenIsSiteRoot = $this->isSiteRoot($given);
            $fromOpenPage = $this->siteRootPageId($context);
            $fromDataSource = 0;
            $onlySite = 0;
            if (!$givenIsSiteRoot && $fromOpenPage <= 0) {
                $fromDataSource = $this->siteIdOfDatasource((int) ($arguments['dataId'] ?? 0));
                if ($fromDataSource <= 0) {
                    $onlySite = $this->onlySiteRootPageId();
                }
            }
            $keepGiven = $given > 0 && self::requestNamesInteger($requestText, $given);
            $rootPageId = self::resolvedRootPageId(
                $given,
                $givenIsSiteRoot,
                $fromOpenPage,
                $fromDataSource,
                $onlySite,
                $keepGiven,
            );
            if ($rootPageId > 0) {
                $arguments['rootPageId'] = $rootPageId;
            } elseif ($given > 0) {
                unset($arguments['rootPageId']);
            }
        }

        return $arguments;
    }

    /**
     * "Remove this page from the queue" means the open page. A model may pick another row from the
     * list, so the open page replaces its choice when the request names no page number.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function pinOpenPageForQueueRemove(array $arguments, int $openPageId, string $toolName, string $requestQuery): array
    {
        if ($openPageId <= 0 || !in_array(strtolower(trim($toolName)), ['t3ai_mass_seo_queue_remove', 't3ai_mass_translation_queue_remove'], true)) {
            return $arguments;
        }
        if (preg_match('/\d/', $requestQuery) === 1) {
            return $arguments;
        }
        if (preg_match('/\b(this|current|open)\s+page\b|\b(diese|aktuelle)\s+seite\b/iu', $requestQuery) !== 1) {
            return $arguments;
        }
        $arguments['pageIds'] = [$openPageId];

        return $arguments;
    }

    private static function hasExplicitPageIdList(mixed $pageIds): bool
    {
        if (is_string($pageIds)) {
            $pageIds = preg_split('/[\s,;]+/', trim($pageIds, " \t\n\r\0\x0B\"'[]")) ?: [];
        }
        if (!is_array($pageIds)) {
            return false;
        }
        foreach ($pageIds as $pageId) {
            if ((int) $pageId > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<int>
     */
    private static function pageIdsWrittenAsUrl(string $pageUrl): array
    {
        $trimmed = trim($pageUrl);
        if ($trimmed === '' || preg_match('/^\d+(?:[\s,;]+\d+)*$/', $trimmed) !== 1) {
            return [];
        }

        $ids = [];
        foreach (preg_split('/[\s,;]+/', $trimmed) ?: [] as $pageId) {
            $pageId = (int) $pageId;
            if ($pageId > 0) {
                $ids[$pageId] = $pageId;
            }
        }

        return array_values($ids);
    }

    private function toolUsesOptionalSearchPid(string $toolName): bool
    {
        $toolName = strtolower(trim($toolName));

        return $toolName !== '' && str_ends_with($toolName, '_search');
    }

    /**
     * Layout page context (open page in Page module) must not label file-only satellite steps.
     */
    private function toolIgnoresLayoutPageContext(string $toolName): bool
    {
        return match (strtolower(trim($toolName))) {
            't3ai_generate_image' => true,
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<array<string, mixed>> $history
     * @param list<int> $routerFileUids sys_file uids the structural attach router picked (not from the model)
     * @return array<string, mixed>
     */
    private function enrichPlannedToolArguments(string $toolName, array $arguments, array $history, string $request = '', array $routerFileUids = []): array
    {
        $toolName = strtolower(trim($toolName));
        if ($toolName === 't3ai_generate_image') {
            unset($arguments['pageId'], $arguments['pid']);
            $newsUid = AgentPromptBuilder::latestAppliedNewsUid($history);
            if ($newsUid !== null) {
                $arguments['newsArticleUid'] = $newsUid;
            }
            // Smaller models send count 1 for "make 3 pictures".
            $count = AgentRequestedFiles::requestedImageCount($request);
            if ($count > 1 && (int) ($arguments['count'] ?? 1) <= 1) {
                $arguments['count'] = $count;
            }
            // "description" is a common alias; an empty prompt with a picture request uses the editor's words.
            $prompt = trim((string) ($arguments['prompt'] ?? ''));
            if ($prompt === '') {
                $prompt = trim((string) ($arguments['description'] ?? ''));
            }
            if ($prompt === '' && $request !== '' && AgentRequestedFiles::asksForGeneratedImage($request)) {
                $prompt = $request;
            }
            if ($prompt !== '') {
                $arguments['prompt'] = $prompt;
                unset($arguments['description']);
            }

            return $arguments;
        }

        if ($toolName === 't3aa_update_file_metadata') {
            $named = self::withRequestedFileName($arguments, $request, null, $history);
            if ($named !== $arguments) {
                return $named;
            }

            return $this->enrichFileMetadataArguments($arguments, $history, $request);
        }

        if ($toolName === 't3aa_mark_image_decorative') {
            return self::withRequestedFileName($arguments, $request, null, $history);
        }

        if ($toolName !== 'file_reference_add') {
            return $arguments;
        }

        if (AgentPromptBuilder::hasOpenFileReferenceDraft($history)) {
            throw new \InvalidArgumentException(
                'An attach card is already open for the editor. Wait until they Apply or Decline it; do not prepare another attach.',
            );
        }

        // The router already picked the uploaded file (the composer file of this turn, or the one waiting
        // upload of the chat); the history gate below only guards file uids that a model made up.
        $fileUidsRaw = trim((string) ($arguments['fileUids'] ?? ''));
        if ($routerFileUids !== [] && self::fileUidsArgumentIsNumericList($fileUidsRaw)) {
            $named = array_values(array_filter(array_map('intval', explode(',', $fileUidsRaw)), static fn(int $uid): bool => $uid > 0));
            if ($named !== [] && array_diff($named, $routerFileUids) === []) {
                return $arguments;
            }
        }

        $pending = AgentPromptBuilder::pendingAttachFileUids($history, $request);
        if ($fileUidsRaw !== '' && !self::fileUidsArgumentIsNumericList($fileUidsRaw)) {
            $resolved = $pending;
            if ($resolved === []) {
                throw new \InvalidArgumentException(
                    'No generated file is available yet. Call t3ai_generate_image first and wait until the editor applies it, then attach using the numeric sys_file uid from that result.',
                );
            }
            $arguments['fileUids'] = implode(',', array_map(static fn(int $uid): string => (string) $uid, $resolved));
            $fileUidsRaw = (string) $arguments['fileUids'];
        }

        if ($pending === []) {
            throw new \InvalidArgumentException(
                'There is no file left to attach from this conversation (uploads, generated images, or named sys_file uids). Do not claim the image is already attached — call file_reference_list if you need to check.',
            );
        }
        if ($fileUidsRaw !== '' && self::fileUidsArgumentIsNumericList($fileUidsRaw)) {
            $requested = [];
            foreach (explode(',', $fileUidsRaw) as $part) {
                $uid = (int) trim($part);
                if ($uid > 0) {
                    $requested[] = $uid;
                }
            }
            $stillOpen = array_values(array_intersect($requested, $pending));
            if ($stillOpen === []) {
                throw new \InvalidArgumentException(
                    'Those files are already attached. Do not attach the same file again.',
                );
            }
            $arguments['fileUids'] = implode(',', array_map(static fn(int $uid): string => (string) $uid, $stillOpen));
        }

        $newsUid = AgentPromptBuilder::latestAppliedNewsUid($history);
        if ($newsUid !== null) {
            $table = strtolower(trim((string) ($arguments['table'] ?? '')));
            if ($table === '' || $table === 'tx_news_domain_model_news') {
                $arguments['table'] = 'tx_news_domain_model_news';
                if ((int) ($arguments['uid'] ?? 0) <= 0) {
                    $arguments['uid'] = $newsUid;
                }
                $arguments['fieldName'] ??= 'fal_media';
            }
        }

        return $arguments;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<array<string, mixed>> $history
     * @return array<string, mixed>
     */
    private function enrichFileMetadataArguments(array $arguments, array $history, string $request = ''): array
    {
        $fileUid = (int) ($arguments['fileUid'] ?? 0);
        $fileUrl = trim((string) ($arguments['fileUrl'] ?? ''));
        if ($fileUid > 0) {
            unset($arguments['fileUrl']);

            return $arguments;
        }

        if ($fileUrl !== '' && !self::isPlaceholderFileLocator($fileUrl)) {
            return $arguments;
        }

        $nextMissing = self::nextMissingAltFile($history, $request);
        if ($nextMissing !== null) {
            $arguments['fileUid'] = $nextMissing['fileUid'];
            unset($arguments['fileUrl']);

            return $arguments;
        }

        if (AgentRunner::isMissingAltTextRequest($request)) {
            throw new \InvalidArgumentException(
                'No listed image without alt text is left. Call t3aa_list_files_missing_alt_text first, then t3aa_update_file_metadata with the fileUid of the next listed file.',
            );
        }

        $resolved = AgentPromptBuilder::unattachedFileUids($history);
        if ($resolved === []) {
            // Latest generate may already be attached; still allow editing its texts by uid.
            $resolved = self::latestGeneratedFileUids($history);
        }
        if ($resolved === []) {
            throw new \InvalidArgumentException(
                'No sys_file uid is available for image texts. Pass fileUid from t3ai_generate_image (or file_list), not a placeholder path like /generated-image.jpg.',
            );
        }
        $arguments['fileUid'] = $resolved[0];
        unset($arguments['fileUrl']);

        return $arguments;
    }

    /**
     * The editor named one file ("…/photo.jpg"). That file is the target, not a file the model found
     * by browsing with a similar name. The file tool resolves the name to its sys_file record.
     *
     * Several named files: the next one that has no image-text card yet. A fileUid of a file with
     * that name (picked when several share the name) stays.
     *
     * @param array<string, mixed> $arguments
     * @param (callable(int): string)|null $fileNameOf sys_file name by uid
     * @param list<array<string, mixed>> $history
     * @return array<string, mixed>
     */
    public static function withRequestedFileName(array $arguments, string $request, ?callable $fileNameOf = null, array $history = []): array
    {
        $name = self::nextRequestedFileName($request, $history);
        if ($name === null) {
            return $arguments;
        }

        $fileNameOf ??= static fn(int $uid): string => (string) (BackendUtility::getRecord('sys_file', $uid, 'name')['name'] ?? '');
        $fileUid = (int) ($arguments['fileUid'] ?? 0);
        if ($fileUid > 0 && strcasecmp($fileNameOf($fileUid), basename($name)) === 0) {
            unset($arguments['fileUrl']);

            return $arguments;
        }

        unset($arguments['fileUid']);
        $currentUrl = trim((string) ($arguments['fileUrl'] ?? ''));
        if ($currentUrl === '' || strcasecmp(basename($currentUrl), basename($name)) !== 0) {
            $arguments['fileUrl'] = $name;
        }

        return $arguments;
    }

    /**
     * File names with a file extension in the request, in order, unique by basename.
     *
     * @return list<string>
     */
    public static function requestedFileNames(string $request): array
    {
        if ($request === '') {
            return [];
        }
        preg_match_all(
            '#(?<![\w.-])((?:[\w.-]+/)*[\w.-]+\.(?:jpe?g|png|webp|gif|svg|avif|tiff?|bmp|heic))(?![\w.-])#iu',
            $request,
            $matches,
        );
        $names = [];
        $seen = [];
        foreach ($matches[1] as $name) {
            $name = ltrim($name, '/');
            $key = strtolower(basename($name));
            if ($name === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $names[] = $name;
        }

        return $names;
    }

    /**
     * One file name with a file extension in the request, or null when there is none or several.
     */
    public static function requestedFileName(string $request): ?string
    {
        $names = self::requestedFileNames($request);

        return count($names) === 1 ? $names[0] : null;
    }

    /**
     * The next named file that still needs image texts. Several names: the first not yet prepared.
     *
     * @param list<array<string, mixed>> $history
     */
    public static function nextRequestedFileName(string $request, array $history = []): ?string
    {
        $names = self::requestedFileNames($request);
        if ($names === []) {
            return null;
        }
        $done = self::processedImageTextBasenames($history);
        foreach ($names as $name) {
            if (!isset($done[strtolower(basename($name))])) {
                return $name;
            }
        }

        return null;
    }

    /**
     * A Keep / Regenerate click is the current message; the named files live on the original request.
     *
     * @param list<array<string, mixed>> $history
     */
    public static function namedImageTextRequest(string $requestQuery, array $history): string
    {
        if (self::requestedFileNames($requestQuery) !== []) {
            return $requestQuery;
        }
        for ($i = count($history) - 1; $i >= 0; --$i) {
            if (($history[$i]['role'] ?? '') !== 'user') {
                continue;
            }
            $text = trim((string) ($history[$i]['content'] ?? ''));
            if (self::requestedFileNames($text) !== []) {
                return $text;
            }
        }

        return $requestQuery;
    }

    /**
     * Named files that still need an image-text card.
     *
     * @param list<array<string, mixed>> $history
     * @return list<string>
     */
    public static function remainingNamedImageTextFiles(array $history, string $request): array
    {
        if (
            preg_match('/\b(alt\s*text|image\s*texts?|file\s*meta|metadata|bildtext\w*|alternativtext\w*|datei\s*meta)\b/iu', $request) !== 1
            || AgentRunner::isDecorativeImageRequest($request)
            || AgentRunner::isQueueFolderAltTextRequest($request)
        ) {
            return [];
        }
        $done = self::processedImageTextBasenames($history);
        $left = [];
        foreach (self::requestedFileNames($request) as $name) {
            if (!isset($done[strtolower(basename($name))])) {
                $left[] = $name;
            }
        }

        return $left;
    }

    /**
     * After listing images without alt text, the next ones the editor asked to fill (e.g. the first three).
     *
     * @param list<array<string, mixed>> $history
     * @return list<array{fileUid: int, identifier: string}>
     */
    public static function remainingMissingAltFiles(array $history, string $request): array
    {
        if (!AgentRunner::isMissingAltTextRequest($request) || !self::asksToWriteMissingAltText($request)) {
            return [];
        }
        $listed = self::listedMissingAltFiles($history);
        if ($listed === []) {
            return [];
        }
        $limit = self::requestedMissingAltCount($request);
        if ($limit > 0) {
            $listed = array_slice($listed, 0, $limit);
        }
        $done = self::processedImageTextFileUids($history);
        $left = [];
        foreach ($listed as $file) {
            if (!isset($done[$file['fileUid']])) {
                $left[] = $file;
            }
        }

        return $left;
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    public static function remainingImageTextReminder(array $history, string $request): string
    {
        $named = self::remainingNamedImageTextFiles($history, $request);
        if ($named !== []) {
            $next = $named[0];
            $rest = array_slice($named, 1);

            return $rest === []
                ? 'Remaining: call t3aa_update_file_metadata with fileUrl "' . $next . '". One file per call.'
                : 'Remaining: call t3aa_update_file_metadata with fileUrl "' . $next . '" (then '
                    . implode(', ', array_map(static fn(string $name): string => '"' . $name . '"', $rest))
                    . ' after Apply). One file per call.';
        }
        $missing = self::remainingMissingAltFiles($history, $request);
        if ($missing === []) {
            return '';
        }
        $next = $missing[0];
        $left = count($missing);

        return sprintf(
            'Remaining: call t3aa_update_file_metadata with fileUid %d (%s). %d listed image(s) still need alt text. One file per call; after Apply continue with the next listed file. Skip files that already have alt text.',
            $next['fileUid'],
            $next['identifier'],
            $left,
        );
    }

    /**
     * @param list<array<string, mixed>> $history
     * @return array{fileUid: int, identifier: string}|null
     */
    public static function nextMissingAltFile(array $history, string $request): ?array
    {
        $left = self::remainingMissingAltFiles($history, $request);

        return $left[0] ?? null;
    }

    public static function asksToWriteMissingAltText(string $request): bool
    {
        return preg_match(
            '/\b(generat\w*|write|save|fill|create|pick|suggest|erstell\w*|generier\w*|schreib\w*|speicher\w*|füll\w*|wähl\w*)\b/iu',
            $request,
        ) === 1;
    }

    /**
     * "pick the first three", "the first 3 images", "drei Bilder".
     */
    public static function requestedMissingAltCount(string $request): int
    {
        $words = ['two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'zwei' => 2, 'drei' => 3, 'vier' => 4, 'fünf' => 5, 'sechs' => 6];
        if (preg_match(
            '/\b(?:first|erste[ns]?)\s+(\d{1,2}|two|three|four|five|six|zwei|drei|vier|fünf|sechs)\b/iu',
            $request,
            $match,
        ) === 1) {
            return $words[mb_strtolower($match[1])] ?? (int) $match[1];
        }
        if (preg_match(
            '/\b(\d{1,2}|two|three|four|five|six|zwei|drei|vier|fünf|sechs)\s+(?:[\p{L}-]+\s+){0,3}(?:images?|files?|pictures?|photos?|bilder|dateien|fotos)\b/iu',
            $request,
            $match,
        ) === 1) {
            return $words[mb_strtolower($match[1])] ?? (int) $match[1];
        }

        return 0;
    }

    /**
     * @param list<array<string, mixed>> $history
     * @return array<string, true> lowercase basename => true
     */
    public static function processedImageTextBasenames(array $history): array
    {
        $names = [];
        foreach (self::processedImageTextTargets($history) as $target) {
            $name = strtolower(basename($target['name']));
            if ($name !== '' && $name !== '.' && $name !== '/') {
                $names[$name] = true;
            }
        }

        return $names;
    }

    /**
     * @param list<array<string, mixed>> $history
     * @return array<int, true>
     */
    public static function processedImageTextFileUids(array $history): array
    {
        $uids = [];
        foreach (self::processedImageTextTargets($history) as $target) {
            if ($target['fileUid'] > 0) {
                $uids[$target['fileUid']] = true;
            }
        }

        return $uids;
    }

    /**
     * @param list<array<string, mixed>> $history
     * @return list<array{fileUid: int, identifier: string}>
     */
    public static function listedMissingAltFiles(array $history): array
    {
        for ($i = count($history) - 1; $i >= 0; --$i) {
            $meta = is_array($history[$i]['meta'] ?? null) ? $history[$i]['meta'] : [];
            if (
                ($history[$i]['role'] ?? '') !== 'assistant'
                || (string) ($meta['tool'] ?? '') !== 't3aa_list_files_missing_alt_text'
                || ($meta['success'] ?? true) === false
            ) {
                continue;
            }
            $details = is_array($meta['details'] ?? null) ? $meta['details'] : [];
            $items = is_array($details['items'] ?? null) ? $details['items'] : [];
            $files = [];
            foreach ($items as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $uid = (int) ($row['file_uid'] ?? $row['fileUid'] ?? $row['uid'] ?? 0);
                if ($uid <= 0) {
                    continue;
                }
                $files[] = [
                    'fileUid' => $uid,
                    'identifier' => (string) ($row['identifier'] ?? $row['name'] ?? (string) $uid),
                ];
            }

            return $files;
        }

        return [];
    }

    /**
     * @param list<array<string, mixed>> $history
     * @return list<array{fileUid: int, name: string}>
     */
    private static function processedImageTextTargets(array $history): array
    {
        $targets = [];
        foreach ($history as $entry) {
            if (($entry['role'] ?? '') !== 'assistant') {
                continue;
            }
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            $tool = (string) ($meta['tool'] ?? $meta['askedFor'] ?? '');
            if (!in_array($tool, ['t3aa_update_file_metadata', 't3aa_mark_image_decorative'], true)) {
                continue;
            }
            $type = (string) ($meta['type'] ?? '');
            if (!in_array($type, ['suggestions', 'tool_result', 'clarification', 'readback_result'], true)) {
                continue;
            }
            foreach (is_array($meta['previews'] ?? null) ? $meta['previews'] : [] as $preview) {
                if (!is_array($preview)) {
                    continue;
                }
                $targets[] = [
                    'fileUid' => (int) ($preview['fileUid'] ?? 0),
                    'name' => (string) ($preview['name'] ?? ''),
                ];
            }
            $overwrite = is_array($meta['fileMetaOverwrite'] ?? null) ? $meta['fileMetaOverwrite'] : [];
            if ((int) ($overwrite['fileUid'] ?? 0) > 0) {
                $targets[] = [
                    'fileUid' => (int) $overwrite['fileUid'],
                    'name' => (string) ($overwrite['fileName'] ?? ''),
                ];
            }
            $details = is_array($meta['details'] ?? null) ? $meta['details'] : [];
            $uid = (int) ($details['file_uid'] ?? $details['fileUid'] ?? 0);
            $name = (string) ($details['identifier'] ?? $details['fileName'] ?? $details['name'] ?? '');
            if ($uid > 0 || $name !== '') {
                $targets[] = ['fileUid' => $uid, 'name' => $name];
            }
        }

        return $targets;
    }

    private static function isPlaceholderFileLocator(string $value): bool
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return true;
        }

        return (bool) preg_match(
            '#^(?:\[?image(?:uid|id|url)?\]?|/generated[-_]?image\.(?:jpg|jpeg|png|webp)|generated[-_]?image\.(?:jpg|jpeg|png|webp)|placeholder)$#',
            $value,
        );
    }

    /**
     * @param list<array<string, mixed>> $history
     * @return list<int>
     */
    private static function latestGeneratedFileUids(array $history): array
    {
        for ($i = count($history) - 1; $i >= 0; --$i) {
            $meta = is_array($history[$i]['meta'] ?? null) ? $history[$i]['meta'] : [];
            if (($history[$i]['role'] ?? '') !== 'assistant'
                || ($meta['type'] ?? '') !== 'tool_result'
                || ($meta['success'] ?? true) === false
                || (string) ($meta['tool'] ?? '') !== 't3ai_generate_image'
            ) {
                continue;
            }
            $uids = [];
            $fileUid = (int) (($meta['details']['fileUid'] ?? 0));
            if ($fileUid > 0) {
                $uids[] = $fileUid;
            }
            foreach (is_array($meta['previews'] ?? null) ? $meta['previews'] : [] as $preview) {
                if (is_array($preview) && (int) ($preview['fileUid'] ?? 0) > 0) {
                    $uids[] = (int) $preview['fileUid'];
                }
            }
            if ($uids !== []) {
                return array_values(array_unique($uids));
            }
        }

        return [];
    }

    private static function fileUidsArgumentIsNumericList(string $fileUids): bool
    {
        foreach (explode(',', $fileUids) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^[1-9]\d*$/', $part) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tools where the primary `uid` argument is a pages row (same value as context pageId).
     */
    private function toolUsesPageIdAsUid(string $toolName): bool
    {
        return match (strtolower(trim($toolName))) {
            'pages_get', 'pages_copy' => true,
            default => false,
        };
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array{executable: list<array<string, mixed>>, locked: list<array<string, mixed>>} $catalog
     * @return array{tool: string, arguments: array<string, mixed>}|null
     */
    private function rerouteWriteTableTool(string $toolName, array $arguments, array $catalog): ?array
    {
        if ($toolName !== 'write_table') {
            return null;
        }

        $table = strtolower(trim((string) ($arguments['tableName'] ?? $arguments['table'] ?? '')));
        if ($table !== 'sys_file_metadata') {
            return null;
        }

        if ($this->findTool($catalog, 't3aa_update_file_metadata') === null) {
            return null;
        }

        $rerouted = [];
        $fileUid = (int) ($arguments['fileUid'] ?? 0);
        $metadataUid = (int) ($arguments['uid'] ?? 0);
        if ($fileUid <= 0 && $metadataUid > 0) {
            // "uid" of write_table on sys_file_metadata is the metadata row, not the file.
            $row = BackendUtility::getRecord('sys_file_metadata', $metadataUid, 'file,sys_language_uid');
            if (is_array($row)) {
                $fileUid = (int) ($row['file'] ?? 0);
                $rerouted['languageUid'] = (int) ($row['sys_language_uid'] ?? 0);
            }
        }
        if ($fileUid > 0) {
            $rerouted['fileUid'] = $fileUid;
        }

        $data = $arguments['data'] ?? [];
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            $data = is_array($decoded) ? $decoded : [];
        }
        if (is_array($data)) {
            foreach (['alternative' => 'altText', 'title' => 'title', 'description' => 'description'] as $column => $argument) {
                if (is_string($data[$column] ?? null) && trim($data[$column]) !== '') {
                    $rerouted[$argument] = $data[$column];
                }
            }
        }

        return [
            'tool' => 't3aa_update_file_metadata',
            'arguments' => $rerouted,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function normalizeWriteToolArguments(string $toolName, array $arguments): array
    {
        if (strtolower($toolName) === 't3ai_mass_translation_queue_add' && isset($arguments['languageConfig'])) {
            $arguments['languageConfig'] = self::unwrapLanguageConfig($arguments['languageConfig']);
        }
        if ($toolName !== 'write_table') {
            return $arguments;
        }

        $action = strtolower(trim((string) ($arguments['action'] ?? '')));
        if ($action === 'write') {
            $arguments['action'] = 'update';
        }

        $table = strtolower(trim((string) ($arguments['tableName'] ?? $arguments['table'] ?? '')));
        if ($table !== '' && !isset($arguments['tableName'])) {
            $arguments['tableName'] = $table;
        }

        return $arguments;
    }

    /**
     * A write_table update that arrives without "uid" gets it from where models usually put it ("data":{"uid":…},
     * "recordUid", "id"), else from the one record of that table the agent just read in this turn
     * ("Make the German version visible": pages_get uid 70, then update). Several candidates: nothing is guessed.
     *
     * @param array<string, mixed> $arguments
     * @param list<array<string, mixed>> $history
     * @return array<string, mixed>
     */
    public static function withUpdateUid(array $arguments, string $toolName, array $history): array
    {
        if (strtolower(trim($toolName)) !== 'write_table' || strtolower(trim((string) ($arguments['action'] ?? ''))) !== 'update') {
            return $arguments;
        }
        if ((int) ($arguments['uid'] ?? 0) > 0) {
            return $arguments;
        }

        $data = $arguments['data'] ?? [];
        if (is_string($data)) {
            $decoded = json_decode($data, true);
            $data = is_array($decoded) ? $decoded : [];
        }
        foreach ([$arguments['recordUid'] ?? null, $arguments['id'] ?? null, is_array($data) ? ($data['uid'] ?? null) : null] as $candidate) {
            if (is_numeric($candidate) && (int) $candidate > 0) {
                $arguments['uid'] = (int) $candidate;

                return $arguments;
            }
        }

        $table = strtolower(trim((string) ($arguments['tableName'] ?? $arguments['table'] ?? '')));
        $readTool = ['pages' => 'pages_get', 'tt_content' => 'content_get'][$table] ?? '';
        if ($readTool === '') {
            return $arguments;
        }
        $uids = [];
        for ($i = count($history) - 1; $i >= 0; --$i) {
            $entry = $history[$i];
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            if (($entry['role'] ?? '') === 'user' && ($meta['hidden'] ?? false) !== true) {
                break;
            }
            if (($meta['type'] ?? '') !== 'tool_result' || ($meta['success'] ?? true) === false || ($meta['tool'] ?? '') !== $readTool) {
                continue;
            }
            $uid = (int) (is_array($meta['details'] ?? null) ? ($meta['details']['uid'] ?? 0) : 0);
            if ($uid > 0) {
                $uids[$uid] = true;
            }
        }
        if (count($uids) === 1) {
            $arguments['uid'] = (int) array_key_first($uids);
        }

        return $arguments;
    }

    /**
     * The arguments of a refused plan for the stored trace: long values are shortened, nothing else is changed.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function refusedRequestForTrace(array $arguments): array
    {
        $short = static function (mixed $value) use (&$short): mixed {
            if (is_array($value)) {
                return array_map($short, $value);
            }

            return is_string($value) && mb_strlen($value) > 500 ? mb_substr($value, 0, 500) . '… (shortened)' : $value;
        };

        return array_map($short, $arguments);
    }

    /**
     * The tool response in the trace, shortened: the full data is already in the result's details
     * and is stored with the conversation only once.
     */
    private static function traceResponse(mixed $response): mixed
    {
        $encoded = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (!is_string($encoded) || mb_strlen($encoded) <= self::TRACE_RESPONSE_CHARS) {
            return $response;
        }

        return mb_substr($encoded, 0, self::TRACE_RESPONSE_CHARS) . '… (shortened)';
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed> $result
     * @return list<array<string, mixed>>
     */
    private function buildToolTrace(
        string $toolName,
        array $arguments,
        array $result,
        bool $invokeSuccess,
        BackendUserAuthentication $user,
    ): array {
        $trace = [[
            'step' => 'invoke',
            'tool' => $toolName,
            'request' => $arguments,
            'response' => $invokeSuccess
                ? self::traceResponse($result['result'] ?? null)
                : ['error' => (string) ($result['message'] ?? 'tool_failed')],
            'latencyMs' => (int) ($result['latencyMs'] ?? 0),
            'status' => $invokeSuccess ? 'ok' : 'error',
        ]];

        if (!$this->governanceGuard->requiresPiiMasking($user)) {
            return $trace;
        }

        try {
            $encoded = json_encode($trace, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $masked = $this->governanceGuard->maskPii($encoded);
            $decoded = json_decode($masked, true);

            return is_array($decoded) ? array_values($decoded) : $trace;
        } catch (\JsonException) {
            return $trace;
        }
    }

    /**
     * A read sent to the search-settings write tool is the get tool. A real update stays a write.
     *
     * @param array<string, mixed> $body
     * @param array{executable: list<array<string, mixed>>, locked: list<array<string, mixed>>} $catalog
     * @return array<string, mixed>|null
     */
    private function searchSettingsReadTool(string $toolName, array &$body, array $catalog): ?array
    {
        if ($toolName !== 't3as_search_settings') {
            return null;
        }
        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        $operation = strtolower(trim((string) ($arguments['operation'] ?? 'update')));
        if ($operation === 'update') {
            return null;
        }
        $getTool = $this->findTool($catalog, 't3as_search_settings_get');
        if ($getTool === null || ($getTool['executable'] ?? false) !== true) {
            return null;
        }
        unset($arguments['operation'], $arguments['settingsJson']);
        $body['arguments'] = $arguments;

        return $getTool;
    }

    /**
     * Only exact lowercase "get" and "update" exist for AI Search settings.
     * "delete", "UPDATE", "" or other text is refused before a card is built.
     */
    public static function isSearchSettingsOperation(mixed $arguments): bool
    {
        if (!is_array($arguments) || !array_key_exists('operation', $arguments)) {
            return true;
        }

        return in_array(trim((string) $arguments['operation']), ['get', 'update'], true);
    }

    /**
     * Only "get" and "update" exist. A missing operation means update; "delete", "" or other text is refused.
     */
    public static function isChatbotSettingsOperation(mixed $arguments): bool
    {
        if (!is_array($arguments) || !array_key_exists('operation', $arguments)) {
            return true;
        }

        return in_array(strtolower(trim((string) $arguments['operation'])), ['get', 'update'], true);
    }

    /**
     * A read sent to the chatbot write tool is the get tool. A greeting or a rename stays a write.
     *
     * @param array<string, mixed> $body
     * @param array{executable: list<array<string, mixed>>, locked: list<array<string, mixed>>} $catalog
     * @return array<string, mixed>|null
     */
    private function chatbotSettingsReadTool(string $toolName, array &$body, array $catalog): ?array
    {
        if ($toolName !== 't3ac_chatbot_settings') {
            return null;
        }
        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        $operation = strtolower(trim((string) ($arguments['operation'] ?? 'update')));
        if ($operation === 'update') {
            return null;
        }
        $getTool = $this->findTool($catalog, 't3ac_chatbot_settings_get');
        if ($getTool === null || ($getTool['executable'] ?? false) !== true) {
            return null;
        }
        unset($arguments['operation'], $arguments['settingsJson']);
        $body['arguments'] = $arguments;

        return $getTool;
    }

    /**
     * @param array<string, mixed> $catalog
     * @return array<string, mixed>|null
     */
    private function findTool(array $catalog, string $toolName): ?array
    {
        $needle = strtolower(trim($toolName));
        foreach ([$catalog['executable'], $catalog['locked']] as $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach ($group as $tool) {
                if (is_array($tool) && strtolower((string) ($tool['name'] ?? '')) === $needle) {
                    return $tool;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function applyTurnGuardMeta(array &$meta, ?string $message): void
    {
        if ($message !== null && $message !== '') {
            $meta['turnGuardWarning'] = $message;
        }
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $presented
     * @return array<string, mixed>
     */
    private function withPresentedLines(array $meta, array $presented): array
    {
        $lines = $presented['lines'] ?? null;
        if (is_array($lines) && $lines !== []) {
            $meta['lines'] = array_values($lines);
        }

        return $meta;
    }

    /**
     * Masks a presented tool result once, right after presenting and before any of it is used.
     *
     * @param array<string, mixed> $presented
     * @return array<string, mixed>
     */
    private function maskPresented(BackendUserAuthentication $user, array $presented): array
    {
        return $this->governanceGuard->requiresPiiMasking($user)
            ? $this->governanceGuard->maskPresentedResult($presented)
            : $presented;
    }

    /**
     * Declared severity, raised to Destructive for a delete through write_table,
     * so the draft needs the two-step confirmation like other destructive tools.
     *
     * @param array<string, mixed> $tool
     * @param array<string, mixed> $body
     */
    private function effectiveSeverity(array $tool, array $body): string
    {
        $severity = (string) ($tool['severity'] ?? '');
        $arguments = is_array($body['arguments'] ?? null) ? $body['arguments'] : [];
        if (
            ($tool['name'] ?? '') === 'write_table'
            && strtolower(trim((string) ($arguments['action'] ?? ''))) === 'delete'
        ) {
            return ToolSeverity::Destructive->value;
        }

        return $severity;
    }
}
