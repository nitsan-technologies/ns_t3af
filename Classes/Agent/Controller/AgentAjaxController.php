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

namespace NITSAN\NsT3AF\Agent\Controller;

use GuzzleHttp\Psr7\PumpStream;
use NITSAN\NsT3AF\Access\RecordAccessGate;
use NITSAN\NsT3AF\Agent\Context\AgentContextPresenter;
use NITSAN\NsT3AF\Agent\Contract\AgentToolIndexInterface;
use NITSAN\NsT3AF\Agent\Service\AgentApplyNotRetryableException;
use NITSAN\NsT3AF\Agent\Service\AgentAuditLogger;
use NITSAN\NsT3AF\Agent\Service\AgentAvailabilityService;
use NITSAN\NsT3AF\Agent\Service\AgentChangeMessageBuilder;
use NITSAN\NsT3AF\Agent\Service\AgentConversationRecorder;
use NITSAN\NsT3AF\Agent\Service\AgentConversationSession;
use NITSAN\NsT3AF\Agent\Service\AgentConversationSummarizer;
use NITSAN\NsT3AF\Agent\Service\AgentConversationTitleService;
use NITSAN\NsT3AF\Agent\Service\AgentCoreToolSet;
use NITSAN\NsT3AF\Agent\Service\AgentCreditsStatus;
use NITSAN\NsT3AF\Agent\Service\AgentDraftSession;
use NITSAN\NsT3AF\Agent\Service\AgentGovernanceGuard;
use NITSAN\NsT3AF\Agent\Service\AgentLowRiskFieldMatrix;
use NITSAN\NsT3AF\Agent\Service\AgentPageStructureOutline;
use NITSAN\NsT3AF\Agent\Service\AgentPermissionMessage;
use NITSAN\NsT3AF\Agent\Service\AgentPromptBuilder;
use NITSAN\NsT3AF\Agent\Service\AgentProviderOptions;
use NITSAN\NsT3AF\Agent\Service\AgentRecordAttachmentResolver;
use NITSAN\NsT3AF\Agent\Service\AgentRecordLabeler;
use NITSAN\NsT3AF\Agent\Service\AgentRestoreRequest;
use NITSAN\NsT3AF\Agent\Service\AgentSchedulerHandoff;
use NITSAN\NsT3AF\Agent\Service\AgentSessionPresenter;
use NITSAN\NsT3AF\Agent\Service\AgentSettingsService;
use NITSAN\NsT3AF\Agent\Service\AgentStarterBuilder;
use NITSAN\NsT3AF\Agent\Service\AgentTargetPageResolver;
use NITSAN\NsT3AF\Agent\Service\AgentTranslator;
use NITSAN\NsT3AF\Agent\Service\AgentTurnConcurrencyGuard;
use NITSAN\NsT3AF\Agent\Service\AgentTurnRepository;
use NITSAN\NsT3AF\Agent\Service\AgentTurnRouter;
use NITSAN\NsT3AF\Agent\Service\AgentUndoService;
use NITSAN\NsT3AF\Agent\Service\AgentWorkspaceTarget;
use NITSAN\NsT3AF\Agent\Service\AgentWriteService;
use NITSAN\NsT3AF\Agent\Service\PermittedActionProvider;
use NITSAN\NsT3AF\Domain\Repository\AgentConversationRepository;
use NITSAN\NsT3AF\Mcp\Enum\ToolSeverity;
use NITSAN\NsT3AF\Mcp\Service\FileService;
use NITSAN\NsT3AF\Mcp\Tool\Result\ToolPlan;
use NITSAN\NsT3AF\Utility\AiUniverseUtilityHelper;
use NITSAN\NsT3AF\Utility\ModuleTabUtility;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\QueryHelper;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\HiddenRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * JSON endpoints for the global AI Agent chat surface.
 *
 * @internal
 */
final class AgentAjaxController
{
    private const UPLOAD_MAX_BYTES = 104857600;

    /** @var list<string> */
    private const UPLOAD_BLOCKED_EXTENSIONS = ['svg'];

    private const ATTACH_SEARCH_CANDIDATES = 200;

    private const ATTACH_SEARCH_PAGE_LIMIT = 12;

    private const ATTACH_SEARCH_CONTENT_LIMIT = 8;

    /** Turn events that are not sent to the agent window. */
    private const INTERNAL_TURN_EVENTS = ['tool_call', 'model_request'];

    public function __construct(
        private readonly AgentAvailabilityService $agentAvailability,
        private readonly AgentConversationSession $conversationSession,
        private readonly AgentDraftSession $draftSession,
        private readonly AgentWriteService $writeService,
        private readonly AgentUndoService $undoService,
        private readonly AgentGovernanceGuard $governanceGuard,
        private readonly AgentAuditLogger $auditLogger,
        private readonly AgentTurnRepository $turnRepository,
        private readonly AgentSchedulerHandoff $schedulerHandoff,
        private readonly PermittedActionProvider $permittedActionProvider,
        private readonly AgentStarterBuilder $starterBuilder,
        private readonly AgentRecordAttachmentResolver $recordAttachmentResolver,
        private readonly AgentLowRiskFieldMatrix $lowRiskFieldMatrix,
        private readonly AgentContextPresenter $contextPresenter,
        private readonly AgentSessionPresenter $sessionPresenter,
        private readonly AgentProviderOptions $providerOptions,
        private readonly AgentConversationRepository $conversationRepository,
        private readonly AgentRecordLabeler $recordLabeler,
        private readonly AgentSettingsService $agentSettings,
        private readonly AgentCreditsStatus $creditsStatus,
        private readonly AgentConversationRecorder $conversationRecorder,
        private readonly AgentConversationSummarizer $conversationSummarizer,
        private readonly AgentConversationTitleService $conversationTitleService,
        private readonly AgentCoreToolSet $coreToolSet,
        private readonly AgentWorkspaceTarget $workspaceTarget,
        private readonly FileService $fileService,
        private readonly ModuleTabUtility $moduleTabUtility,
        private readonly RecordAccessGate $recordAccessGate,
        private readonly UriBuilder $uriBuilder,
        private readonly ConnectionPool $connectionPool,
        private readonly AgentTurnRouter $turnRouter,
        private readonly AgentTargetPageResolver $targetPageResolver,
        private readonly AgentTranslator $translator,
        private readonly AgentToolIndexInterface $agentToolIndex,
        private readonly AgentTurnConcurrencyGuard $turnGuard,
        private readonly AgentChangeMessageBuilder $changeMessages,
    ) {}

    public function toolsAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        $query = trim((string) ($request->getQueryParams()['q'] ?? ''));
        $module = trim((string) ($request->getQueryParams()['module'] ?? ''));
        $catalog = $this->buildToolCatalog();
        if ($query !== '') {
            $needle = strtolower($query);
            // F5/A20: also match intent examples/nouns (legacy card names) and searchTerms.
            $filter = static function (array $tool) use ($needle): bool {
                foreach (['name', 'description', 'editorLabel', 'editorDescription'] as $field) {
                    if (str_contains(strtolower((string) ($tool[$field] ?? '')), $needle)) {
                        return true;
                    }
                }
                $intent = is_array($tool['intent'] ?? null) ? $tool['intent'] : [];
                if (str_contains(strtolower((string) ($intent['summary'] ?? '')), $needle)) {
                    return true;
                }
                foreach (['examples', 'nouns', 'verbs'] as $listKey) {
                    foreach (is_array($intent[$listKey] ?? null) ? $intent[$listKey] : [] as $word) {
                        if (str_contains(strtolower((string) $word), $needle)) {
                            return true;
                        }
                    }
                }
                foreach (is_array($tool['searchTerms'] ?? null) ? $tool['searchTerms'] : [] as $term) {
                    if (str_contains(strtolower((string) $term), $needle)) {
                        return true;
                    }
                }

                return false;
            };
            $catalog['executable'] = AgentCoreToolSet::rankByNameMatch(array_values(array_filter($catalog['executable'], $filter)), $needle);
            $catalog['locked'] = AgentCoreToolSet::rankByNameMatch(array_values(array_filter($catalog['locked'], $filter)), $needle);
        }

        $executableParts = $this->coreToolSet->partitionByModule($catalog['executable'], $module);
        $lockedParts = $this->coreToolSet->partitionByModule($catalog['locked'], $module);

        return new JsonResponse([
            'ok' => true,
            'tools' => [
                'module' => [
                    'executable' => $executableParts['module'],
                    'locked' => $lockedParts['module'],
                ],
                'rest' => [
                    'executable' => $executableParts['rest'],
                    'locked' => $lockedParts['rest'],
                ],
                // Flat lists stay module-first for any client that ignores the sections.
                'executable' => [...$executableParts['module'], ...$executableParts['rest']],
                'locked' => [...$lockedParts['module'], ...$lockedParts['rest']],
            ],
        ]);
    }

    public function recordsAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        $query = trim((string) ($request->getQueryParams()['q'] ?? ''));
        $parsedBody = $request->getParsedBody();
        $pageId = (int) ($request->getQueryParams()['pageId'] ?? (is_array($parsedBody) ? ($parsedBody['pageId'] ?? 0) : 0));

        return new JsonResponse([
            'ok' => true,
            'records' => $this->searchAttachableRecords($query, $pageId),
        ]);
    }

    /**
     * Opens a conversation: the requested session (sessionUuid), a fresh one (fresh=1), or the
     * latest one of the configured scope for the current page / module.
     */
    public function conversationAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        if ($request->getMethod() === 'POST') {
            return $this->conversationSaveAction($request);
        }

        $user = $this->resolveBackendUser();
        if ($user === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.forbidden')], 403);
        }

        $query = $request->getQueryParams();
        $context = $this->resolveContext($request);
        $this->applyWorkspaceContext($user, (int) ($context['workspaceId'] ?? 0));

        $row = $this->conversationSession->resolve(
            $user,
            $context,
            trim((string) ($query['sessionUuid'] ?? '')),
            (string) ($query['fresh'] ?? '') === '1',
        );

        $messages = array_map(function (array $message) use ($user): array {
            if (is_array($message['meta'] ?? null)) {
                $message['meta'] = self::sanitizeMessageMetaStatic($message['meta']);
                $message['meta'] = $this->withFreshResultLinks($message['meta'], $user);
            }

            return $this->markExpiredDraft($message);
        }, $this->conversationSession->getMessages());
        $starters = $this->buildStarters($context);

        return new JsonResponse([
            'ok' => true,
            'messages' => $messages,
            'context' => $context,
            'starters' => $starters,
            'greeting' => $this->buildGreeting($context, $starters),
            'disclosureDismissed' => $this->conversationSession->isDisclosureDismissed($user),
            'session' => $row !== null ? $this->sessionPresenter->summary($row, $context, $user) : null,
            'sessionList' => $this->sessionPresenter->listSettings(),
            'providers' => $this->providerOptions->options((int) ($context['pageId'] ?? 0), $user),
            'hasUsableProvider' => $this->providerOptions->hasUsableProvider((int) ($context['pageId'] ?? 0), $user),
            'continueAfterConfirm' => $this->agentSettings->isContinueAfterConfirmEnabled(),
            'credits' => $this->creditsStatus->status(),
            'turnRunning' => $this->turnGuard->isBusy((int) ($user->user['uid'] ?? 0)),
        ]);
    }

    /**
     * Rebuilds the semantic tool index when stale. Fired after the panel opens so open
     * is not blocked by embedMany (find_tools falls back to keywords until ready).
     */
    public function indexWarmAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        try {
            $this->agentToolIndex->ensureFresh();
        } catch (\Throwable) {
            return new JsonResponse(['ok' => false], 200);
        }

        return new JsonResponse(['ok' => true]);
    }

    /**
     * Stores the window's copy of the active conversation (draft decisions, readbacks).
     * Only for a session the user owns; turns are stored by the server itself.
     */
    public function conversationSaveAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        $user = $this->resolveBackendUser();
        if ($user === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.forbidden')], 403);
        }

        $body = $this->parseRequestBody($request);
        if (array_key_exists('disclosureDismissed', $body)) {
            $this->conversationSession->setDisclosureDismissed((bool) $body['disclosureDismissed'], $user);
        }

        // Messages are stored by the server only (turns and card actions); a messages
        // payload from older agent.js versions is ignored.
        return new JsonResponse(['ok' => true]);
    }

    /**
     * The user's conversations: filter=current (this page / module) or all.
     */
    public function sessionsAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }
        $user = $this->resolveBackendUser();
        if ($user === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.forbidden')], 403);
        }

        $query = $request->getQueryParams();
        $context = $this->resolveContext($request);
        $limit = max(1, min(50, (int) ($query['limit'] ?? 20)));
        $offset = max(0, (int) ($query['offset'] ?? 0));
        $sessions = $this->sessionPresenter->list(
            $user,
            (string) ($query['filter'] ?? 'current') === 'all' ? 'all' : 'current',
            $context,
            $limit + 1,
            $offset,
        );

        return new JsonResponse([
            'ok' => true,
            'sessions' => array_slice($sessions, 0, $limit),
            'hasMore' => count($sessions) > $limit,
        ]);
    }

    public function sessionRenameAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }
        $user = $this->resolveBackendUser();
        $body = $this->parseRequestBody($request);
        $title = trim((string) preg_replace('/\s+/u', ' ', (string) ($body['title'] ?? '')));
        if ($user === null || $title === '') {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.invalidPayload')], 400);
        }

        $ok = $this->conversationRepository->rename(trim((string) ($body['sessionUuid'] ?? '')), (int) ($user->user['uid'] ?? 0), $title);
        if ($ok && $this->conversationSession->sessionUuid() === trim((string) ($body['sessionUuid'] ?? ''))) {
            // Keep in-memory session row/context in sync with the locked title.
            $this->conversationSession->applyTitle($user, $title, ['titleLocked' => true, 'shortTitleApplied' => true]);
        }

        return new JsonResponse(['ok' => $ok], $ok ? 200 : 404);
    }

    public function sessionDeleteAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }
        $user = $this->resolveBackendUser();
        if ($user === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.forbidden')], 403);
        }
        $body = $this->parseRequestBody($request);
        $ok = $this->conversationRepository->softDelete(trim((string) ($body['sessionUuid'] ?? '')), (int) ($user->user['uid'] ?? 0));

        return new JsonResponse(['ok' => $ok], $ok ? 200 : 404);
    }

    public function settingsLinkAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        // Editors get no link instead of a dead end.
        if (!$this->canOpenSettings($this->resolveBackendUser())) {
            return new JsonResponse(['ok' => true, 'visible' => false]);
        }

        $pageId = (int) ($request->getQueryParams()['pageId'] ?? 0);
        $route = $this->moduleTabUtility->routeFor('aiAgent') ?? 't3af_dashboard.overview';
        $parameters = [];
        if ($pageId > 0) {
            $parameters['id'] = $pageId;
        }

        return new JsonResponse([
            'ok' => true,
            'visible' => true,
            'route' => $route,
            'href' => (string) $this->uriBuilder->buildUriFromRoute($route, $parameters),
            'label' => $this->translator->translate('agent.modal.settings'),
        ]);
    }

    /**
     * Where an attached file is stored: the editor's default upload folder when TYPO3 gives one they may
     * write to, otherwise the first writable folder inside their own file mounts (an editor whose only
     * mount is /qa_uploads/ must not be sent to /user_upload/), and /user_upload/ only as a last resort.
     *
     * @return array{0: int, 1: string}
     */
    private function defaultUploadTarget(BackendUserAuthentication $user): array
    {
        try {
            $folder = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Resource\DefaultUploadFolderResolver::class)
                ->resolve($user);
        } catch (\Throwable) {
            $folder = null;
        }
        if ($folder instanceof \TYPO3\CMS\Core\Resource\Folder && $this->canWriteTo($folder)) {
            return [$folder->getStorage()->getUid(), $folder->getIdentifier()];
        }

        try {
            foreach ($user->getFileStorages() as $storage) {
                foreach ($storage->getFileMounts() as $mount) {
                    $mountFolder = $mount['folder'] ?? null;
                    if ($mountFolder instanceof \TYPO3\CMS\Core\Resource\Folder && $this->canWriteTo($mountFolder)) {
                        return [$storage->getUid(), $mountFolder->getIdentifier()];
                    }
                }
            }
        } catch (\Throwable) {
            // Fall through to the legacy default.
        }

        return [1, '/user_upload/'];
    }

    private function canWriteTo(\TYPO3\CMS\Core\Resource\Folder $folder): bool
    {
        try {
            return $folder->getStorage()->isWithinFileMountBoundaries($folder)
                && $folder->checkActionPermission('write');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The AI Agent settings page configures the agent for everyone, so only administrators get the
     * link (the AI Agent tab has no permission of its own that an editor group could be given).
     */
    private function canOpenSettings(?BackendUserAuthentication $user): bool
    {
        return $user !== null && $user->isAdmin();
    }

    public function applyDraftAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        $user = $this->resolveBackendUser();
        if ($user === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.forbidden')], 403);
        }

        $body = $this->parseRequestBody($request);
        $draftId = trim((string) ($body['draftId'] ?? ''));
        $keptFieldKeys = is_array($body['keptFieldKeys'] ?? null) ? array_values(array_map('strval', $body['keptFieldKeys'])) : [];
        $applyMode = trim((string) ($body['applyMode'] ?? 'all'));
        // The MCP workspace selection decides when the editor is in Live (Live itself is a valid choice).
        $requestedWorkspaceId = (int) ($body['workspaceId'] ?? 0);
        $workspaceId = $this->workspaceTarget->resolve($requestedWorkspaceId, $user);
        if ($this->workspaceTarget->isPreferredWorkspaceUnusable($requestedWorkspaceId, $user)) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.workspace.noAccess')], 403);
        }
        // Capture before setTemporaryWorkspace: editor may be in Live while writes go to the preferred draft workspace.
        $fromLiveRedirect = AgentWorkspaceTarget::redirectedFromLive((int) $user->workspace, $workspaceId);
        $correlationId = trim((string) ($body['correlationId'] ?? ''));
        $selections = is_array($body['selections'] ?? null) ? $body['selections'] : [];
        $edits = is_array($body['edits'] ?? null) ? $body['edits'] : [];
        $editedByEditor = ($body['editedByEditor'] ?? false) === true
            || ($body['editedByEditor'] ?? '') === '1'
            || ($body['editedByEditor'] ?? 0) === 1;

        if ($draftId === '') {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.missingDraftId')], 400);
        }

        $workspaceBlock = $this->governanceGuard->assertDraftApplyAllowed($user, $workspaceId);
        if ($workspaceBlock !== null) {
            return new JsonResponse(['ok' => false, 'message' => $workspaceBlock], 403);
        }

        $storedDraft = $this->draftSession->getDraft($draftId);
        if ($storedDraft === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.draftNotFound')], 404);
        }

        $flow = (string) ($storedDraft['flow'] ?? '');
        $isPreviewDraft = $flow === 'agent_preview';

        if (!$isPreviewDraft && $applyMode === 'safe') {
            $plan = ToolPlan::fromArray(is_array($storedDraft['plan'] ?? null) ? $storedDraft['plan'] : []);
            $keptFieldKeys = $this->lowRiskFieldMatrix->filterSafeFieldKeys($plan, $keptFieldKeys);
            if ($keptFieldKeys === []) {
                return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.draft.noSafeFields')], 400);
            }
        }

        if ($isPreviewDraft && $edits !== []) {
            $previewResult = is_array($storedDraft['previewResult'] ?? null) ? $storedDraft['previewResult'] : [];
            $previewTarget = is_array($previewResult['target'] ?? null) ? $previewResult['target'] : [];
            $table = (string) ($previewTarget['table'] ?? '');
            if ($table !== '' && !$this->recordAccessGate->canModifyTable($user, $table)) {
                return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.forbidden')], 403);
            }
            $editedByEditor = true;
        }

        if (!$this->applyWorkspaceContext($user, $workspaceId)) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.workspace.noAccess')], 403);
        }

        // Names as the editor knows them now: after a rename the record would otherwise be called by its new name.
        $labelsBefore = $isPreviewDraft ? [] : $this->recordLabelsOfPlan($storedDraft);

        try {
            $result = $isPreviewDraft
                ? $this->writeService->applySuggestions(
                    $draftId,
                    $selections,
                    $this->normalizeStringMap($edits),
                    $editedByEditor,
                    $applyMode,
                    $correlationId !== '' ? $correlationId : null,
                )
                : $this->writeService->apply(
                    $draftId,
                    $keptFieldKeys,
                    $correlationId !== '' ? $correlationId : null,
                );
        } catch (\Throwable $exception) {
            // Paths inside the project are shortened; the editor sees what failed, not where it lives.
            $reason = str_replace(Environment::getProjectPath() . '/', '', $exception->getMessage());
            $reason = AgentPermissionMessage::rewrite($reason, $this->translator);
            $this->auditLogger->logToolInvocation(
                $correlationId,
                'agent_draft_apply',
                ['draftId' => $draftId, 'keptFieldKeys' => $keptFieldKeys],
                false,
                0,
                mb_substr($exception->getMessage(), 0, 250),
            );

            // The write service already words its own refusals as full sentences ("Nothing was saved: …");
            // only a raw tool message gets the "could not be saved" lead-in, and never twice.
            $code = (int) $exception->getCode();
            $isOwnSentence = $code >= 1712003200 && $code <= 1712003299 && $code !== 1712003211;
            $lead = $this->translator->translate('agent.error.applyFailedDetail', ['']);
            $alreadyLedIn = $lead !== '' && str_starts_with($reason, trim($lead));
            $message = $isOwnSentence || $alreadyLedIn
                ? $reason
                : $this->translator->translate('agent.error.applyFailedDetail', [$reason]);

            if ($exception instanceof AgentApplyNotRetryableException) {
                $this->recordInConversation($user, $body, fn(array $messages): array => $this->conversationRecorder->failed($messages, $draftId, $message));

                return new JsonResponse(['ok' => false, 'message' => $message, 'retryable' => false], 400);
            }

            return new JsonResponse(['ok' => false, 'message' => $message], 400);
        }

        if (($result['unchanged'] ?? false) === true) {
            $message = $this->translator->translate('agent.suggestions.unchanged');
            if ($message === '' || $message === 'agent.suggestions.unchanged') {
                $message = 'These texts are already on the page. Nothing was changed.';
            }
            $this->recordInConversation($user, $body, static function (array $messages) use ($message): array {
                $messages[] = [
                    'role' => 'assistant',
                    'content' => $message,
                    'meta' => ['type' => 'info'],
                ];

                return $messages;
            });

            return new JsonResponse([
                'ok' => true,
                'unchanged' => true,
                'result' => $result,
                'message' => $message,
                'links' => [],
            ]);
        }

        $this->auditLogger->logToolInvocation(
            (string) ($result['correlationId'] ?? $correlationId),
            (string) ($result['tool'] ?? 'agent_draft_apply'),
            [
                'draftId' => $draftId,
                'keptFieldKeys' => $keptFieldKeys,
                'selections' => $selections,
                'suggestionsApply' => $isPreviewDraft,
            ],
            true,
            (int) ($result['latencyMs'] ?? 0),
        );

        $user = $this->resolveBackendUser();
        $handoff = $user !== null
            ? $this->schedulerHandoff->buildHandoffForApplyResult($result, [], $user, $flow !== '' ? $flow : null)
            : null;

        $labelledResult = $this->labelReadback($result, $labelsBefore);
        $appliedTool = (string) ($result['tool'] ?? '');
        if ($appliedTool === 't3as_search_settings') {
            $message = $this->translator->translate('agent.draft.searchSettingsSaved');
        } elseif (($result['toolConfirmation'] ?? false) === true) {
            $message = $this->translator->translate('agent.draft.toolApplied');
        } else {
            $message = $this->changeMessages->applied($labelledResult);
        }
        // One-Apply create+attach: say the file was attached so the follow-up does not open a second card.
        $attachNote = trim((string) ($result['attachNote'] ?? ''));
        if ($attachNote !== '') {
            $message = trim($message . ' ' . $attachNote);
        }
        if (($result['suggestionsApply'] ?? false) === true) {
            $message = $this->translator->translate('agent.suggestions.applied', [
                (string) ($result['appliedCount'] ?? 0),
            ]);
            // Custom outline could not be parsed: say the draft was used (do not hide it behind "Applied N fields").
            if (($result['structureFellBackToDraft'] ?? false) === true) {
                $fallback = $this->translator->translate('agent.write.structureOutlineUnread');
                if ($fallback !== '' && $fallback !== 'agent.write.structureOutlineUnread') {
                    $message = trim($message . ' ' . $fallback);
                }
            }
            if (($result['articleFellBackToDraft'] ?? false) === true) {
                $fallback = $this->translator->translate('agent.write.articlePreviewUnread');
                if ($fallback === '' || $fallback === 'agent.write.articlePreviewUnread') {
                    $fallback = 'Your custom text could not be read, so the drafted article was used.';
                }
                $message = trim($message . ' ' . $fallback);
            }
            // Page-structure Apply: name the real tree so the follow-up does not invent the bakery list.
            $structureSummary = $this->pageStructureApplySummary($result);
            if ($structureSummary !== '') {
                $message = trim($message . ' ' . $structureSummary);
            }
        }
        // Image fallback notice is shown once in the Agent UI (JS bubble from details.notice), not here.
        $message = $this->withWorkspacePublishDisclosure($message, $fromLiveRedirect, $workspaceId);

        $links = $this->resultLinks($result, $storedDraft);
        if ($user !== null) {
            $this->recordInConversation($user, $body, fn(array $messages): array => $this->conversationRecorder->applied(
                $messages,
                $draftId,
                $labelledResult,
                [
                    'message' => $message,
                    'links' => $links,
                    'schedulerHandoff' => $handoff,
                    'keptFieldKeys' => $isPreviewDraft ? null : $keptFieldKeys,
                    'selections' => $isPreviewDraft ? $selections : null,
                    'edits' => $isPreviewDraft ? $this->normalizeStringMap($edits) : null,
                ],
            ));
        }

        return new JsonResponse([
            'ok' => true,
            'result' => $labelledResult,
            'message' => $message,
            'schedulerHandoff' => $handoff,
            'links' => $links,
        ]);
    }

    /**
     * When Live→preferred-workspace redirect wrote the change, say so in the Apply reply
     * (Live Layout stays empty until that workspace is published).
     */
    private function withWorkspacePublishDisclosure(string $message, bool $fromLiveRedirect, int $workspaceId): string
    {
        if (!$fromLiveRedirect || $workspaceId <= 0) {
            return $message;
        }

        $title = $this->workspaceTitleForDisclosure($workspaceId);
        $note = $this->translator->translate('agent.workspace.createdNeedPublish', [$title]);
        if ($note === '' || $note === 'agent.workspace.createdNeedPublish') {
            $note = sprintf(
                'Created in workspace "%s" — publish to see it in Live Layout.',
                $title,
            );
        }

        return trim($message . ' ' . $note);
    }

    private function workspaceTitleForDisclosure(int $workspaceId): string
    {
        $row = BackendUtility::getRecord('sys_workspace', $workspaceId, 'title');
        $title = trim((string) ($row['title'] ?? ''));

        return $title !== '' ? $title : ('Workspace #' . $workspaceId);
    }

    /**
     * Titles from a page-structure Apply, so the chat follow-up names what was really created.
     *
     * @param array<string, mixed> $result
     */
    private function pageStructureApplySummary(array $result): string
    {
        if ((string) ($result['tool'] ?? '') !== 't3ai_create_page_structure') {
            return '';
        }
        $structureJson = '';
        $applied = is_array($result['appliedValues'] ?? null) ? $result['appliedValues'] : [];
        if (isset($applied['structure']) && is_string($applied['structure'])) {
            $structureJson = $applied['structure'];
        }
        $presentation = is_array($result['presentation'] ?? null) ? $result['presentation'] : [];
        $details = is_array($presentation['details'] ?? null) ? $presentation['details'] : [];
        if ($structureJson === '' && isset($details['structure'])) {
            $structureJson = is_string($details['structure'])
                ? $details['structure']
                : (is_array($details['structure']) ? (string) json_encode($details['structure'], JSON_UNESCAPED_UNICODE) : '');
        }
        if ($structureJson === '') {
            return '';
        }
        try {
            $decoded = json_decode($structureJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return '';
        }
        if (!is_array($decoded)) {
            return '';
        }
        $outline = AgentPageStructureOutline::formatOutline($decoded);
        if ($outline === '') {
            return '';
        }

        $label = $this->translator->translate('agent.write.structureCreatedPages');
        if ($label === '' || $label === 'agent.write.structureCreatedPages') {
            $label = 'Created pages:';
        }

        return $label . "\n" . $outline;
    }

    /**
     * "never mind" discards only the latest open card, including when the browser request fails.
     *
     * @param list<array<string, mixed>> $history
     * @param list<array<string, mixed>> $assistantMessages
     * @return list<array<string, mixed>>
     */
    private function withDiscardedOpenDrafts(array $history, array $assistantMessages): array
    {
        $draftId = '';
        foreach ($assistantMessages as $message) {
            if (!is_array($message)) {
                continue;
            }
            $meta = is_array($message['meta'] ?? null) ? $message['meta'] : [];
            if (($meta['discardOpenDrafts'] ?? false) === true) {
                $draftId = trim((string) ($meta['draftId'] ?? ''));
                break;
            }
        }
        if ($draftId === '') {
            return $history;
        }
        $this->draftSession->removeDraft($draftId);

        return $this->conversationRecorder->declined($history, $draftId);
    }

    /**
     * Applies a card outcome to the stored conversation (the server is its only writer).
     * Failing to record never fails the action itself.
     *
     * @param array<string, mixed> $body request body with sessionUuid
     * @param callable(list<array<string, mixed>>): list<array<string, mixed>> $change
     */
    private function recordInConversation(BackendUserAuthentication $user, array $body, callable $change): void
    {
        $sessionUuid = trim((string) ($body['sessionUuid'] ?? ''));
        if ($sessionUuid === '') {
            return;
        }
        try {
            if ($this->conversationSession->resolve($user, [], $sessionUuid) === null) {
                return;
            }
            $messages = $this->conversationSession->getMessages();
            $updated = $change($messages);
            if ($updated !== $messages) {
                $this->conversationSession->save($user, $updated, $this->conversationSession->getContext());
            }
        } catch (\Throwable) {
            // The change itself succeeded; the transcript catches up with the next turn.
        }
    }

    /**
     * @param array<string, mixed> $storedDraft
     * @return array<string, string> record labels keyed "table:uid" for the existing records the draft changes
     */
    private function recordLabelsOfPlan(array $storedDraft): array
    {
        $labels = [];
        $planData = is_array($storedDraft['plan'] ?? null) ? $storedDraft['plan'] : [];
        try {
            $plan = ToolPlan::fromArray($planData);
            foreach ($plan->fields as $field) {
                if ($field->uid > 0 && !isset($labels[$field->table . ':' . $field->uid])) {
                    $labels[$field->table . ':' . $field->uid] = $this->recordLabeler->recordLabel($field->table, $field->uid);
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return $labels;
    }

    /**
     * Editor-facing names for the read-back records and fields.
     *
     * @param array<string, mixed> $result
     * @param array<string, string> $labelsBefore record labels before the write, keyed "table:uid"
     * @return array<string, mixed>
     */
    private function labelReadback(array $result, array $labelsBefore = []): array
    {
        foreach (is_array($result['readback'] ?? null) ? $result['readback'] : [] as $index => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $table = (string) ($entry['table'] ?? '');
            $uid = (int) ($entry['uid'] ?? 0);
            $result['readback'][$index]['recordLabel'] = $this->recordLabeler->recordLabel($table, $uid);
            if (($labelsBefore[$table . ':' . $uid] ?? '') !== '') {
                $result['readback'][$index]['recordLabelBefore'] = $labelsBefore[$table . ':' . $uid];
            }
            $fieldLabels = [];
            foreach (array_keys(is_array($entry['values'] ?? null) ? $entry['values'] : []) as $field) {
                $fieldLabels[(string) $field] = $this->recordLabeler->fieldLabel($table, (string) $field);
            }
            $result['readback'][$index]['fieldLabels'] = $fieldLabels;
        }

        return $result;
    }

    /**
     * "Open page", "Edit", "View" for the records a confirmed change touched (max. 3 records).
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $storedDraft
     * @return list<array{record: string, table: string, uid: int, links: list<array{kind: string, label: string, href: string}>}>
     */
    private function resultLinks(array $result, array $storedDraft): array
    {
        $records = [];
        $readback = is_array($result['readback'] ?? null) ? $result['readback'] : [];
        $resultRecords = is_array($result['resultRecords'] ?? null) ? $result['resultRecords'] : [];
        foreach ([...$readback, ...$resultRecords] as $entry) {
            if (is_array($entry)) {
                $records[] = [(string) ($entry['table'] ?? ''), (int) ($entry['uid'] ?? 0)];
            }
        }
        $target = $storedDraft['previewResult']['target'] ?? null;
        $metadataSaved = in_array('sys_file_metadata', array_column($records, 0), true);
        if (is_array($target) && !($metadataSaved && ($target['table'] ?? '') === 'sys_file')) {
            $records[] = [(string) ($target['table'] ?? ''), (int) ($target['uid'] ?? 0)];
        }
        // Confirmed child tools (translate page, generate SEO, …): the page they worked on.
        if (($result['toolConfirmation'] ?? false) === true) {
            $arguments = is_array($storedDraft['arguments'] ?? null) ? $storedDraft['arguments'] : [];
            $pageId = (int) ($arguments['pageId'] ?? 0);
            if ($pageId > 0) {
                $records[] = ['pages', $pageId];
            }
        }
        $user = $this->resolveBackendUser();

        $out = [];
        $seen = [];
        foreach ($records as [$table, $uid]) {
            $key = $table . ':' . $uid;
            if ($table === '' || $uid <= 0 || isset($seen[$key]) || !$this->recordAccessGate->canSelectTable($user, $table)) {
                continue;
            }
            $seen[$key] = true;
            $links = $this->recordLabeler->links($table, $uid);
            if ($links !== []) {
                $out[] = ['record' => $this->recordLabeler->recordLabel($table, $uid), 'table' => $table, 'uid' => $uid, 'links' => $links];
            }
            if (count($out) >= 3) {
                break;
            }
        }

        return $out;
    }

    public function uploadAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        $user = $this->resolveBackendUser();
        if ($user === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.forbidden')], 403);
        }

        $upload = $this->resolveUploadedFile($request);
        if ($upload === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.upload.missingFile')], 400);
        }

        if ($upload->getError() !== UPLOAD_ERR_OK) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.upload.failed')], 400);
        }

        $size = (int) $upload->getSize();
        if ($size <= 0) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.upload.empty')], 400);
        }
        if ($size > self::UPLOAD_MAX_BYTES) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.upload.tooLarge')], 400);
        }

        $parsedBody = $request->getParsedBody();
        $storageUid = (int) (is_array($parsedBody) ? ($parsedBody['storageUid'] ?? 0) : 0);
        $directoryPath = trim((string) (is_array($parsedBody) ? ($parsedBody['directoryPath'] ?? '') : ''));
        if ($directoryPath === '' || $storageUid <= 0) {
            // No folder chosen: use the editor's own default upload folder (TYPO3 resolves it
            // from the file mounts and TSconfig), never a folder the editor cannot write to.
            [$storageUid, $directoryPath] = $this->defaultUploadTarget($user);
        }
        if (!str_starts_with($directoryPath, '/')) {
            $directoryPath = '/' . $directoryPath;
        }

        $clientName = (string) $upload->getClientFilename();
        $fileName = $this->sanitizeUploadFileName($clientName);
        if ($fileName === '') {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.upload.invalidName')], 400);
        }

        // Chat attachments are raw user input: SVG can carry script, so it is refused here
        // the same way HTML or PHP is (images such as PNG/JPG/WebP stay allowed).
        if (in_array(strtolower(pathinfo($fileName, PATHINFO_EXTENSION)), self::UPLOAD_BLOCKED_EXTENSIONS, true)) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.upload.typeNotAllowed')], 400);
        }

        $content = (string) $upload->getStream()->getContents();
        if ($content === '') {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.upload.empty')], 400);
        }

        try {
            $result = $this->fileService->uploadFile($storageUid, $directoryPath, $fileName, $content);
        } catch (\Throwable $exception) {
            return new JsonResponse(['ok' => false, 'message' => $exception->getMessage()], 400);
        }

        $identifier = (string) ($result['identifier'] ?? '');
        if ($identifier === '') {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.upload.failed')], 500);
        }

        return new JsonResponse([
            'ok' => true,
            'file' => $result,
            'attachment' => $this->recordAttachmentResolver->formatFileAttachmentToken($storageUid, $identifier),
            'message' => $this->translator->translate('agent.upload.success', [$fileName]),
        ]);
    }

    public function discardDraftAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        $body = $this->parseRequestBody($request);
        $draftId = trim((string) ($body['draftId'] ?? ''));
        if ($draftId === '') {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.missingDraftId')], 400);
        }

        $this->draftSession->removeDraft($draftId);
        $user = $this->resolveBackendUser();
        if ($user !== null) {
            $this->recordInConversation($user, $body, fn(array $messages): array => $this->conversationRecorder->declined($messages, $draftId));
        }

        return new JsonResponse([
            'ok' => true,
            'message' => $this->translator->translate('agent.draft.discarded'),
        ]);
    }

    public function confirmDestructiveAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        $body = $this->parseRequestBody($request);
        $draftId = trim((string) ($body['draftId'] ?? ''));
        if ($draftId === '') {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.missingDraftId')], 400);
        }

        $draft = $this->draftSession->getDraft($draftId);
        if ($draft === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.draftNotFound')], 404);
        }

        $this->draftSession->setDestructiveArmed($draftId, true);
        $user = $this->resolveBackendUser();
        if ($user !== null) {
            $this->recordInConversation($user, $body, fn(array $messages): array => $this->conversationRecorder->armed($messages, $draftId));
        }

        return new JsonResponse([
            'ok' => true,
            'destructiveArmed' => true,
            'message' => $this->translator->translate('agent.draft.destructiveArmed'),
        ]);
    }

    public function undoChangeAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        $body = $this->parseRequestBody($request);
        $changeId = trim((string) ($body['changeId'] ?? ''));
        if ($changeId === '') {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.missingChangeId')], 400);
        }

        // Undo in the workspace the change was made in (a change made in a workspace must not be undone in Live).
        $undoUser = $this->resolveBackendUser();
        $changeWorkspace = $this->undoService->workspaceOf($changeId);
        if ($undoUser !== null && $changeWorkspace !== null) {
            $blocked = $this->governanceGuard->requiresWorkspaceEnforcement($undoUser) && $changeWorkspace <= 0
                ? $this->governanceGuard->assertDraftApplyAllowed($undoUser, $changeWorkspace)
                : null;
            if ($blocked !== null) {
                return new JsonResponse(['ok' => false, 'message' => $blocked], 403);
            }
            if (AiUniverseUtilityHelper::isExtensionLoaded('workspaces') && !$undoUser->setTemporaryWorkspace($changeWorkspace)) {
                return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.forbidden')], 403);
            }
        }

        try {
            $result = $this->undoService->undo($changeId);
        } catch (\Throwable $exception) {
            // 404: the stored change is gone (the card must not claim it was undone); 400: anything else.
            return new JsonResponse(
                ['ok' => false, 'message' => $exception->getMessage()],
                $exception->getCode() === 1712003300 ? 404 : 400,
            );
        }

        $message = $this->changeMessages->undone($result);
        $user = $this->resolveBackendUser();
        if ($user !== null) {
            $this->recordInConversation($user, $body, fn(array $messages): array => $this->conversationRecorder->undone($messages, $message, $changeId));
        }

        return new JsonResponse([
            'ok' => true,
            'result' => $result,
            'message' => $message,
            // Fresh page title / record chips: an undone rename must not leave the old name in the context line.
            'context' => $this->resolveContext($request, is_array($body['context'] ?? null) ? $body['context'] : []),
        ]);
    }

    /**
     * "Put the old text back" restores the latest applied change that has an Undo button.
     * A latest change that cannot be undone gets a plain reply instead of that button.
     * Null means this is not that request, so the model may still run.
     *
     * @param list<array<string, mixed>> $messages
     * @return array{assistant: list<array<string, mixed>>, all: list<array<string, mixed>>}|null
     */
    private function restoreAppliedChange(string $message, array $messages, BackendUserAuthentication $user): ?array
    {
        if (!AgentRestoreRequest::matches($message)) {
            return null;
        }

        $latest = AgentRestoreRequest::latestAppliedChange($messages);
        if ($latest === null) {
            return $this->restoreReply(
                $messages,
                AgentRestoreRequest::conversationHasChange($messages)
                    ? $this->undoButtonHint()
                    : $this->nothingChangedReply(),
            );
        }
        if ($latest['undoable'] === false) {
            return $this->restoreReply($messages, $this->cannotUndoReply());
        }
        $changeId = $latest['changeId'];

        $changeWorkspace = $this->undoService->workspaceOf($changeId);
        if ($changeWorkspace !== null) {
            $blocked = $this->governanceGuard->requiresWorkspaceEnforcement($user) && $changeWorkspace <= 0
                ? $this->governanceGuard->assertDraftApplyAllowed($user, $changeWorkspace)
                : null;
            if ($blocked !== null) {
                return $this->restoreReply($messages, $blocked, 'error');
            }
            if (AiUniverseUtilityHelper::isExtensionLoaded('workspaces') && !$user->setTemporaryWorkspace($changeWorkspace)) {
                return $this->restoreReply($messages, $this->translator->translate('agent.error.forbidden'), 'error');
            }
        }

        try {
            $result = $this->undoService->undo($changeId);
        } catch (\Throwable $exception) {
            return $this->restoreReply($messages, $exception->getMessage(), 'error');
        }

        $updated = $this->conversationRecorder->undone($messages, $this->changeMessages->undone($result), $changeId);

        return [
            'assistant' => array_slice($updated, count($messages)),
            'all' => $updated,
        ];
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return array{assistant: list<array<string, mixed>>, all: list<array<string, mixed>>}
     */
    private function restoreReply(array $messages, string $content, string $type = 'info'): array
    {
        $messages[] = [
            'role' => 'assistant',
            'content' => $content,
            'meta' => ['type' => $type],
        ];

        return [
            'assistant' => array_slice($messages, -1),
            'all' => $messages,
        ];
    }

    private function undoButtonHint(): string
    {
        $hint = $this->translator->translate('agent.undo.useButton');
        if ($hint === '' || $hint === 'agent.undo.useButton') {
            return 'Use the Undo button on the applied change to put the old text back.';
        }

        return $hint;
    }

    private function nothingChangedReply(): string
    {
        $hint = $this->translator->translate('agent.undo.nothingChanged');
        if ($hint === '' || $hint === 'agent.undo.nothingChanged') {
            return 'Nothing was changed, so there is nothing to undo.';
        }

        return $hint;
    }

    private function cannotUndoReply(): string
    {
        $hint = $this->translator->translate('agent.undo.cannotUndo');
        if ($hint === '' || $hint === 'agent.undo.cannotUndo') {
            return 'This change can\'t be undone automatically.';
        }

        return $hint;
    }

    /**
     * "Summarize conversation": stores a short summary; later turns replay it instead of the
     * older messages.
     */
    public function summarizeAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }
        $user = $this->resolveBackendUser();
        if ($user === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.forbidden')], 403);
        }

        $body = $this->parseRequestBody($request);
        $sessionUuid = trim((string) ($body['sessionUuid'] ?? ''));
        if ($sessionUuid === '' || $this->conversationSession->resolve($user, [], $sessionUuid) === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.session.notFound')], 404);
        }
        $messages = $this->conversationSession->getMessages();
        if (!AgentConversationSummarizer::canSummarize($messages)) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.summary.tooShort')], 400);
        }

        $storedContext = $this->conversationSession->getContext();
        try {
            $summary = $this->conversationSummarizer->summarize(
                $messages,
                $this->conversationSession->providerIdentifier(),
                (int) ($storedContext['pageId'] ?? 0),
            );
        } catch (\Throwable $exception) {
            return new JsonResponse([
                'ok' => false,
                'message' => $this->translator->translate('agent.summary.failed', [$exception->getMessage()]),
            ], 502);
        }

        $this->conversationSession->save($user, [...$messages, $summary], $storedContext);

        return new JsonResponse([
            'ok' => true,
            'message' => $summary,
            'credits' => $this->creditsStatus->status(),
        ]);
    }

    public function turnAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        $body = $this->parseRequestBody($request);
        $message = trim((string) ($body['message'] ?? ''));
        if ($message === '') {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.emptyMessage')], 400);
        }

        $user = $this->resolveBackendUser();
        if ($user === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.forbidden')], 403);
        }

        $governanceBlock = $this->governanceGuard->assertTurnAllowed($user, $body);
        if ($governanceBlock !== null) {
            return new JsonResponse([
                'ok' => true,
                'messages' => [[
                    'role' => 'assistant',
                    'content' => $governanceBlock,
                    'meta' => ['type' => 'governance_blocked'],
                ]],
            ]);
        }

        $lease = $this->turnGuard->acquire((int) ($user->user['uid'] ?? 0));
        if ($lease === null) {
            return new JsonResponse([
                'ok' => true,
                'messages' => [[
                    'role' => 'assistant',
                    'content' => $this->translator->translate('agent.turn.alreadyRunning'),
                    'meta' => ['type' => 'turn_running'],
                ]],
            ]);
        }

        $restored = null;
        try {
            $correlationId = $this->turnRepository->startTurn((int) ($user->user['uid'] ?? 0));
            $turn = $this->prepareTurn($request, $body, $message, $user, $correlationId);
            if ($turn instanceof JsonResponse) {
                return $turn;
            }
            // Keep the question even if the page is reloaded before the answer is ready.
            $this->conversationSession->save($user, $turn['messages'], $turn['context'], $turn['provider']);

            $restored = $this->restoreAppliedChange($turn['message'], $turn['messages'], $user);
            if ($restored !== null) {
                $assistantMessages = $restored['assistant'];
            } else {
                $assistantMessages = $this->turnRouter->route(
                    $turn['message'],
                    $turn['turnContext'],
                    $turn['body'],
                    $user,
                    $correlationId,
                    $turn['history'],
                );
            }
        } finally {
            $lease->release();
        }

        $history = is_array($restored)
            ? $turn['messages']
            : $this->withDiscardedOpenDrafts($turn['messages'], $assistantMessages);
        $allMessages = is_array($restored) ? $restored['all'] : [...$history, ...$assistantMessages];
        $this->conversationSession->save($user, $allMessages, $turn['context'], $turn['provider']);
        $sessionTitle = $this->maybeApplyShortTitle($user, $allMessages, $turn['provider'], $turn['context']);

        return new JsonResponse([
            'ok' => true,
            'messages' => $assistantMessages,
            'context' => $this->conversationSession->getContext(),
            'starters' => $this->buildStarters($turn['context']),
            'correlationId' => $correlationId,
            'session' => $this->activeSessionSummary($turn['context'], $user),
            'sessionTitle' => $sessionTitle,
            'credits' => $this->creditsStatus->status(),
            'userMessage' => $turn['messages'][count($turn['messages']) - 1],
        ]);
    }

    public function streamAction(ServerRequestInterface $request): ResponseInterface
    {
        if ($denied = $this->denyUnlessAvailable()) {
            return $denied;
        }

        $body = $this->parseRequestBody($request);
        $message = trim((string) ($body['message'] ?? ''));
        if ($message === '') {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.emptyMessage')], 400);
        }

        $user = $this->resolveBackendUser();
        if ($user === null) {
            return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.forbidden')], 403);
        }

        $governanceBlock = $this->governanceGuard->assertTurnAllowed($user, $body);
        if ($governanceBlock !== null) {
            return new JsonResponse([
                'ok' => true,
                'messages' => [[
                    'role' => 'assistant',
                    'content' => $governanceBlock,
                    'meta' => ['type' => 'governance_blocked'],
                ]],
            ]);
        }

        $lease = $this->turnGuard->acquire((int) ($user->user['uid'] ?? 0));
        if ($lease === null) {
            return new JsonResponse([
                'ok' => true,
                'messages' => [[
                    'role' => 'assistant',
                    'content' => $this->translator->translate('agent.turn.alreadyRunning'),
                    'meta' => ['type' => 'turn_running'],
                ]],
            ]);
        }

        $correlationId = $this->turnRepository->startTurn((int) ($user->user['uid'] ?? 0));
        $turn = $this->prepareTurn($request, $body, $message, $user, $correlationId);
        if ($turn instanceof JsonResponse) {
            $lease->release();

            return $turn;
        }

        // Keep the question even if the page is reloaded before the answer is ready.
        $this->conversationSession->save($user, $turn['messages'], $turn['context'], $turn['provider']);

        $streamBody = new PumpStream(function () use ($turn, $user, $correlationId, $lease): false {
            static $emitted = false;
            if ($emitted) {
                return false;
            }
            $emitted = true;

            $this->configureSseStream();
            // A reload closes the stream, but the turn is finished and saved so the answer is
            // there when the editor reopens the conversation.
            ignore_user_abort(true);

            // Tell the window which conversation this turn belongs to right away, so a reload
            // before the answer is ready reopens it (a brand-new chat has no id until now).
            try {
                $this->emitSseEvent('session', [
                    'ok' => true,
                    'session' => $this->activeSessionSummary($turn['context'], $user),
                ]);
            } catch (\Throwable) {
                // Only a convenience for reloads; the turn goes on without it.
            }

            try {
                $restored = $this->restoreAppliedChange($turn['message'], $turn['messages'], $user);
                if ($restored !== null) {
                    $assistantMessages = $restored['assistant'];
                    $allMessages = $restored['all'];
                } else {
                    $assistantMessages = $this->turnRouter->route(
                        $turn['message'],
                        $turn['turnContext'],
                        $turn['body'],
                        $user,
                        $correlationId,
                        $turn['history'],
                        function (string $event, array $payload): void {
                            // tool_call / model_request are for the eval and logs, not for the window.
                            if (!in_array($event, self::INTERNAL_TURN_EVENTS, true)) {
                                $this->emitSseEvent($event, $payload);
                            }
                        },
                    );
                    $allMessages = [...$this->withDiscardedOpenDrafts($turn['messages'], $assistantMessages), ...$assistantMessages];
                }
                $this->conversationSession->save($user, $allMessages, $turn['context'], $turn['provider']);
                $sessionTitle = $this->maybeApplyShortTitle($user, $allMessages, $turn['provider'], $turn['context']);

                $this->emitSseEvent('done', [
                    'ok' => true,
                    'messages' => $assistantMessages,
                    'context' => $this->conversationSession->getContext(),
                    'starters' => $this->buildStarters($turn['context']),
                    'correlationId' => $correlationId,
                    'session' => $this->activeSessionSummary($turn['context'], $user),
                    'sessionTitle' => $sessionTitle,
                    'credits' => $this->creditsStatus->status(),
                    'userMessage' => $turn['messages'][count($turn['messages']) - 1],
                ]);
            } catch (\Throwable $exception) {
                $this->emitSseEvent('error', [
                    'ok' => false,
                    'message' => $exception->getMessage(),
                ]);
            } finally {
                $lease->release();
            }

            // PumpStream forbids ''; false = EOF (SSE already flushed via emitSseEvent).
            return false;
        });

        return new Response(
            $streamBody,
            200,
            [
                'Content-Type' => 'text/event-stream; charset=utf-8',
                'Cache-Control' => 'no-cache',
                'X-Accel-Buffering' => 'no',
            ],
        );
    }

    private function configureSseStream(): void
    {
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        ob_implicit_flush(true);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function emitSseEvent(string $event, array $payload): void
    {
        // A reload closes the stream. Writing to it must not stop the turn before the answer is saved.
        if (connection_aborted() === 1) {
            return;
        }
        try {
            echo 'event: ' . $event . "\n";
            echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n\n";
            if (function_exists('flush')) {
                flush();
            }
        } catch (\Throwable) {
            // The browser is gone. The turn still finishes and is stored.
        }
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed> $context
     */
    private function maybeApplyShortTitle(
        BackendUserAuthentication $user,
        array $messages,
        string $provider,
        array $context,
    ): ?string {
        unset($provider);
        $stored = $this->conversationSession->getContext();
        if (($stored['shortTitleApplied'] ?? false) === true || ($stored['titleLocked'] ?? false) === true) {
            return null;
        }

        $hasAssistant = false;
        foreach ($messages as $message) {
            if (($message['role'] ?? '') === 'assistant'
                && ($message['meta']['hidden'] ?? false) !== true
                && $this->conversationTitleService->isTitleWorthyAssistant($message)
            ) {
                $hasAssistant = true;
                break;
            }
        }
        if (!$hasAssistant) {
            return null;
        }

        // Cosmetic only — never call LLM title on the turn hot path.
        $title = $this->conversationTitleService->suggestWithoutLlm(
            $messages,
            (int) ($context['pageId'] ?? 0),
        );
        if ($title === null || $title === '') {
            return null;
        }

        $this->conversationSession->applyTitle($user, $title, ['shortTitleApplied' => true]);

        return $title;
    }

    /**
     * @return array{executable: list<array<string, mixed>>, locked: list<array<string, mixed>>}
     */
    private function buildToolCatalog(): array
    {
        return $this->permittedActionProvider->buildCatalog();
    }

    /**
     * @param array<string, mixed> $context
     * @return array{executable: list<array<string, mixed>>, locked: list<array<string, mixed>>}
     */
    private function buildStarters(array $context): array
    {
        return $this->starterBuilder->build($context);
    }

    /**
     * Opens the conversation of this turn, locks its provider and builds the history.
     *
     * The conversation is chosen with the context of the page shown (its home for a new
     * conversation); a page named in the message only changes the context of this turn.
     *
     * @param array<string, mixed> $body
     * @return array{message: string, context: array<string, mixed>, turnContext: array<string, mixed>, body: array<string, mixed>, history: list<array<string, mixed>>, messages: list<array<string, mixed>>, provider: string}|JsonResponse
     */
    private function prepareTurn(
        ServerRequestInterface $request,
        array $body,
        string $message,
        BackendUserAuthentication $user,
        string $correlationId,
    ): array|JsonResponse {
        $context = $this->resolveContext($request, is_array($body['context'] ?? null) ? $body['context'] : []);
        $this->applyWorkspaceContext($user, (int) ($context['workspaceId'] ?? 0));
        $fresh = ($body['fresh'] ?? false) === true || (string) ($body['fresh'] ?? '') === '1';
        $this->conversationSession->resolve($user, $context, trim((string) ($body['sessionUuid'] ?? '')), $fresh);

        $locked = $this->conversationSession->providerIdentifier();
        $provider = $locked !== '' ? $locked : trim((string) ($body['provider'] ?? ''));
        $provider = $provider !== '' ? $provider : AgentProviderOptions::DEFAULT;
        $provider = $this->providerOptions->resolveIdentifier($provider, (int) ($context['pageId'] ?? 0), $user);
        if (!$this->providerOptions->isAllowed($provider, (int) ($context['pageId'] ?? 0), $user)) {
            return new JsonResponse([
                'ok' => true,
                'messages' => [[
                    'role' => 'assistant',
                    'content' => $this->translator->translate('agent.provider.notAllowed'),
                    'meta' => ['type' => 'governance_blocked', 'correlationId' => $correlationId],
                ]],
            ]);
        }
        $body['provider'] = $provider;

        $history = $this->conversationSession->getMessages();
        $details = is_array($context['details'] ?? null) ? $context['details'] : [];
        $continuation = is_array($body['continuation'] ?? null) ? $body['continuation'] : null;
        if ($continuation !== null) {
            $message = AgentPromptBuilder::continuationMessage($continuation, $history);
        }
        $messages = $history;
        $messages[] = [
            'role' => 'user',
            'content' => $message,
            'meta' => [
                'correlationId' => $correlationId,
                // Continuation after confirm / decline: sent to the model, not shown in the window.
                'hidden' => $continuation !== null,
                'type' => $continuation !== null ? 'continuation' : 'message',
                // Where the message was written; a reopened conversation shows and tells the model.
                'context' => [
                    'pageId' => (int) ($context['pageId'] ?? 0),
                    'pageTitle' => (string) ($details['page']['title'] ?? ''),
                    'module' => (string) ($context['module'] ?? ''),
                    'moduleLabel' => (string) ($details['module']['label'] ?? ''),
                ],
            ],
        ];

        return [
            'message' => $message,
            'context' => $context,
            'turnContext' => $continuation !== null ? $context : $this->applyTargetPageFromMessage($message, $context, $user),
            'body' => $body,
            'history' => $history,
            'messages' => $messages,
            'provider' => $provider,
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>|null
     */
    private function activeSessionSummary(array $context, BackendUserAuthentication $user): ?array
    {
        $row = $this->conversationSession->current();

        return $row !== null ? $this->sessionPresenter->summary($row, $context, $user) : null;
    }

    /**
     * A page named in the message ("page 12", "#12", a title) becomes the page of this turn.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function applyTargetPageFromMessage(
        string $message,
        array $context,
        BackendUserAuthentication $user,
    ): array {
        $fallbackPageId = (int) ($context['pageId'] ?? 0);
        $targetPageId = $this->targetPageResolver->resolveFromMessage($message, $fallbackPageId, $user);
        if ($targetPageId <= 0 || $targetPageId === $fallbackPageId) {
            return $context;
        }

        return $this->contextPresenter->present([
            'pageId' => $targetPageId,
            'module' => (string) ($context['module'] ?? ''),
            'workspaceId' => (int) ($context['workspaceId'] ?? 0),
        ], $user);
    }

    /**
     * Result-card links carry backend security tokens that belong to the login they were built in.
     * When a saved conversation is opened later they are rebuilt, so "Open page" and "Edit" work
     * after a new login. Cards saved before the record was stored with the link keep their old links.
     *
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function withFreshResultLinks(array $meta, BackendUserAuthentication $user): array
    {
        if (!is_array($meta['links'] ?? null)) {
            return $meta;
        }
        foreach ($meta['links'] as $index => $group) {
            if (!is_array($group)) {
                continue;
            }
            $table = (string) ($group['table'] ?? '');
            $uid = (int) ($group['uid'] ?? 0);
            if ($table === '' || $uid <= 0 || !$this->recordAccessGate->canSelectTable($user, $table)) {
                continue;
            }
            $fresh = $this->recordLabeler->links($table, $uid);
            if ($fresh !== []) {
                $meta['links'][$index]['links'] = $fresh;
            }
        }

        return $meta;
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private static function sanitizeMessageMetaStatic(array $meta): array
    {
        if (array_key_exists('turnGuardWarning', $meta)) {
            $warning = $meta['turnGuardWarning'];
            if ($warning === null || $warning === '' || $warning === 'null') {
                unset($meta['turnGuardWarning']);
            }
        }

        if (array_key_exists('details', $meta) && $meta['details'] === null) {
            unset($meta['details']);
        }

        return $meta;
    }

    /**
     * @param array<string, mixed> $context
     * @param array{executable: list<array<string, mixed>>, locked: list<array<string, mixed>>} $starters
     * @return array<string, mixed>
     */
    private function buildGreeting(array $context, array $starters): array
    {
        $page = '';
        $module = trim((string) ($context['module'] ?? ''));
        $brand = '';
        $language = '';

        foreach ($context['chips'] ?? [] as $chip) {
            if (!is_array($chip)) {
                continue;
            }
            $key = (string) ($chip['key'] ?? '');
            $value = (string) ($chip['value'] ?? '');
            if ($key === 'page') {
                $page = $value;
            }
            if ($key === 'brand') {
                $brand = $value;
            }
            if ($key === 'language') {
                $language = $value;
            }
        }

        $moduleLabel = (string) ($context['details']['module']['label'] ?? '');

        return [
            'page' => $page,
            'module' => $moduleLabel !== '' ? $moduleLabel : $module,
            'language' => $language,
            'brand' => $brand,
            'executableCount' => count($starters['executable']),
            'lockedCount' => count($starters['locked']),
        ];
    }

    /**
     * @param array<string, mixed> $clientContext
     * @return array<string, mixed>
     */
    private function resolveContext(ServerRequestInterface $request, array $clientContext = []): array
    {
        $query = $request->getQueryParams();
        $body = $request->getMethod() === 'POST' ? $this->parseRequestBody($request) : [];

        // F1 — additive agent-open API (context/phase0/spike-f1-agent-open-api.md): a caller
        // (e.g. ns_t3ai's Fix button, via window.top.NsT3afAgent.openWithContext()) may carry an
        // `openContext` key in the query or body. Absent — the normal case, a plain toolbar or
        // hotkey open — this is a no-op: $openContext stays [] and the merge below is byte-for-byte
        // what it was before this feature existed.
        $openContext = $this->readOpenContext($body, $query);

        $merged = array_merge([
            'pageId' => (int) ($body['pageId'] ?? $query['pageId'] ?? $query['id'] ?? 0),
            'module' => trim((string) ($body['module'] ?? $query['module'] ?? '')),
            'record' => is_array($clientContext['record'] ?? null) ? $clientContext['record'] : null,
            'languageId' => (int) ($clientContext['languageId'] ?? $body['languageId'] ?? 0),
            'siteIdentifier' => trim((string) ($clientContext['siteIdentifier'] ?? '')),
            'workspaceId' => (int) ($clientContext['workspaceId'] ?? 0),
            'storageUid' => max(0, (int) ($clientContext['storageUid'] ?? 0)),
            'folderIdentifier' => trim((string) ($clientContext['folderIdentifier'] ?? '')),
        ], $clientContext, $openContext);

        $presented = $this->contextPresenter->present($merged, $this->resolveBackendUser());
        $presented['credits'] = $this->creditsStatus->status();

        // Caller-supplied chips/prompt text never feed back into AgentContextResolver::resolve()
        // (they are not part of $merged's recognised keys) — they ride along on the presented
        // payload purely for the client to render/pre-fill, same as the JS side already treats them.
        if (isset($openContext['chips']) && is_array($openContext['chips'])) {
            $presented['openChips'] = $openContext['chips'];
        }
        if (isset($openContext['promptText']) && is_string($openContext['promptText']) && $openContext['promptText'] !== '') {
            $presented['openPromptText'] = $openContext['promptText'];
        }

        return $presented;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function readOpenContext(array $body, array $query): array
    {
        if (is_array($body['openContext'] ?? null)) {
            return $body['openContext'];
        }
        if (is_array($query['openContext'] ?? null)) {
            return $query['openContext'];
        }
        if (is_string($query['openContext'] ?? null) && $query['openContext'] !== '') {
            $decoded = json_decode($query['openContext'], true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchAttachableRecords(string $query, int $pageId): array
    {
        $user = $this->resolveBackendUser();
        if ($user === null || !$this->recordAccessGate->canSelectTable($user, 'pages')) {
            return [];
        }

        $queryBuilder = $this->createVisibleRecordQuery('pages', $user);
        $queryBuilder
            ->select('uid', 'title')
            ->from('pages')
            // Over-fetch: rows the editor may not read are dropped below, so the
            // visible limit must be applied after that filter, not before.
            ->setMaxResults(self::ATTACH_SEARCH_CANDIDATES)
            ->orderBy('title');

        if (!$user->isAdmin()) {
            // Let the database drop pages the editor may not see, so they cannot crowd the
            // candidate window and hide the pages the editor can open.
            $permsClause = QueryHelper::stripLogicalOperatorPrefix($user->getPagePermsClause(Permission::PAGE_SHOW));
            if ($permsClause !== '') {
                $queryBuilder->andWhere($permsClause);
            }
        }

        // Every typed word has to appear in the title ("QA Moun" finds "QA Mounted").
        $words = $this->searchWords($query);
        if ($words !== []) {
            $wordConditions = [];
            foreach ($words as $word) {
                $wordConditions[] = $queryBuilder->expr()->like(
                    'title',
                    $queryBuilder->createNamedParameter('%' . $queryBuilder->escapeLikeWildcards($word) . '%'),
                );
            }
            $queryBuilder->andWhere(
                $queryBuilder->expr()->or(
                    $queryBuilder->expr()->and(...$wordConditions),
                    $queryBuilder->expr()->eq(
                        'uid',
                        $queryBuilder->createNamedParameter((int) $query, Connection::PARAM_INT),
                    ),
                ),
            );
        }

        $records = [];
        foreach ($queryBuilder->executeQuery()->fetchAllAssociative() as $row) {
            $uid = (int) ($row['uid'] ?? 0);
            if ($uid <= 0 || !$this->userCanReadPage($uid)) {
                continue;
            }
            $records[] = [
                'table' => 'pages',
                'uid' => $uid,
                'label' => trim((string) ($row['title'] ?? '')) !== '' ? (string) $row['title'] : 'Page ' . $uid,
                'typeLabel' => $this->translator->translate('agent.record.typePages'),
                'severity' => ToolSeverity::Read->value,
            ];
            if (count($records) >= self::ATTACH_SEARCH_PAGE_LIMIT) {
                break;
            }
        }

        // Content elements are listed only for a page the editor may actually read.
        if (
            $pageId > 0
            && $this->userCanReadPage($pageId)
            && $this->recordAccessGate->canSelectTable($user, 'tt_content')
        ) {
            $contentQuery = $this->createVisibleRecordQuery('tt_content', $user);
            $contentQuery
                ->select('uid', 'header')
                ->from('tt_content')
                ->where(
                    $contentQuery->expr()->eq('pid', $contentQuery->createNamedParameter($pageId, Connection::PARAM_INT)),
                )
                ->setMaxResults(self::ATTACH_SEARCH_CONTENT_LIMIT)
                ->orderBy('sorting');

            if ($words !== []) {
                $headerConditions = [];
                foreach ($words as $word) {
                    $headerConditions[] = $contentQuery->expr()->like(
                        'header',
                        $contentQuery->createNamedParameter('%' . $contentQuery->escapeLikeWildcards($word) . '%'),
                    );
                }
                $contentQuery->andWhere($contentQuery->expr()->and(...$headerConditions));
            }

            foreach ($contentQuery->executeQuery()->fetchAllAssociative() as $row) {
                $uid = (int) ($row['uid'] ?? 0);
                if ($uid <= 0) {
                    continue;
                }
                $records[] = [
                    'table' => 'tt_content',
                    'uid' => $uid,
                    'label' => trim((string) ($row['header'] ?? '')) !== '' ? (string) $row['header'] : 'Content ' . $uid,
                    'typeLabel' => $this->translator->translate('agent.record.typeContent'),
                    'severity' => ToolSeverity::Read->value,
                ];
            }
        }

        return $records;
    }

    /**
     * @return list<string>
     */
    private function searchWords(string $query): array
    {
        $words = preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? [] : array_slice($words, 0, 6);
    }

    /**
     * Query limited to records the "@" picker may offer: not deleted, not hidden,
     * and only live rows plus the versions of the editor's own workspace (no other
     * workspace's drafts, no replaced live rows).
     */
    private function createVisibleRecordQuery(string $table, BackendUserAuthentication $user): QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $restrictions = $queryBuilder->getRestrictions();
        $restrictions->removeAll();
        $restrictions->add(GeneralUtility::makeInstance(DeletedRestriction::class));
        $restrictions->add(GeneralUtility::makeInstance(HiddenRestriction::class));
        $restrictions->add(GeneralUtility::makeInstance(WorkspaceRestriction::class, (int) $user->workspace));

        return $queryBuilder;
    }

    private function userCanReadPage(int $pageId): bool
    {
        $user = $this->resolveBackendUser();
        if ($user === null) {
            return false;
        }
        if ($user->isAdmin()) {
            return true;
        }

        return BackendUtility::readPageAccess($pageId, $user->getPagePermsClause(Permission::PAGE_SHOW)) !== false;
    }

    private function denyUnlessAvailable(): ?JsonResponse
    {
        if ($this->agentAvailability->isAvailable()) {
            return null;
        }

        return new JsonResponse(['ok' => false, 'message' => $this->translator->translate('agent.error.forbidden')], 403);
    }

    /**
     * @param array<mixed> $map
     * @return array<string, string>
     */
    private function normalizeStringMap(array $map): array
    {
        $normalized = [];
        foreach ($map as $key => $value) {
            if (!is_string($key) || $key === '' || !is_scalar($value)) {
                continue;
            }
            $normalized[$key] = (string) $value;
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseRequestBody(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }

        $raw = (string) $request->getBody();
        if ($raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

            return is_array($decoded) ? $decoded : [];
        } catch (\JsonException) {
            return [];
        }
    }

    private function resolveBackendUser(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication ? $user : null;
    }

    /**
     * Switches the workspace for this request only (setWorkspace() would also change the
     * editor's backend workspace). False when the editor may not use that workspace.
     */
    /**
     * A reopened conversation still lists proposals that nobody applied. When the server no longer holds the
     * draft (the session ended) or it is too old to apply, the card must not offer Apply.
     *
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    private function markExpiredDraft(array $message): array
    {
        $meta = is_array($message['meta'] ?? null) ? $message['meta'] : [];
        $draft = is_array($meta['draft'] ?? null) ? $meta['draft'] : null;
        if (($meta['type'] ?? '') !== 'inline_draft' || $draft === null) {
            return $message;
        }
        if (($draft['applied'] ?? false) === true || ($draft['discarded'] ?? false) === true || ($draft['applying'] ?? false) === true
            || ($draft['failed'] ?? false) === true) {
            return $message;
        }

        $draftId = (string) ($draft['draftId'] ?? '');
        $stored = $draftId !== '' ? $this->draftSession->getDraft($draftId) : null;
        $createdAt = (int) ($stored['createdAt'] ?? 0);
        $tooOld = $createdAt > 0 && time() - $createdAt > AgentWriteService::DRAFT_MAX_AGE_SECONDS;
        if ($stored === null || $tooOld) {
            $message['meta']['draft']['expired'] = true;
        }

        return $message;
    }

    private function applyWorkspaceContext(BackendUserAuthentication $user, int $workspaceId): bool
    {
        if ($workspaceId <= 0 || !AiUniverseUtilityHelper::isExtensionLoaded('workspaces')) {
            return true;
        }

        return $user->setTemporaryWorkspace($workspaceId);
    }

    private function resolveUploadedFile(ServerRequestInterface $request): ?UploadedFileInterface
    {
        $uploadedFiles = $request->getUploadedFiles();
        $candidate = $uploadedFiles['file'] ?? $uploadedFiles['upload'] ?? null;
        if ($candidate instanceof UploadedFileInterface) {
            return $candidate;
        }

        foreach ($uploadedFiles as $upload) {
            if ($upload instanceof UploadedFileInterface) {
                return $upload;
            }
        }

        return null;
    }

    private function sanitizeUploadFileName(string $clientName): string
    {
        $baseName = basename(str_replace('\\', '/', $clientName));
        $baseName = preg_replace('/[^\w.\-()+ ]+/u', '_', $baseName) ?? '';
        $baseName = trim($baseName, ".\t\n\r\0\x0B");

        return $baseName;
    }

}
