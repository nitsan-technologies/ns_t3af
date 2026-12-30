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

use NITSAN\NsT3AF\Api\AiOptions;
use NITSAN\NsT3AF\Api\AiServiceInterface;
use NITSAN\NsT3AF\Credits\Service\CreditModeResolver;

/**
 * Turns raw MCP tool payloads into editor-facing agent answers (A–D).
 *
 * @internal
 */
final readonly class AgentToolResultPresenter
{
    private const IMPORTANT_KEYS = [
        'title',
        'header',
        'name',
        'uid',
        'pid',
        'slug',
        'doktype',
        'hidden',
        'deleted',
        'description',
        'subtitle',
        'error',
        'message',
        'count',
        'total',
    ];

    /**
     * Facts carry a stable key for lookups and a translated label for the editor.
     *
     * @var array<string, string>
     */
    private const FACT_LABEL_KEYS = [
        'result' => 'agent.fact.result',
        'file' => 'agent.fact.file',
        'files' => 'agent.fact.files',
        'folders' => 'agent.fact.folders',
        'examples' => 'agent.fact.examples',
        'includes' => 'agent.fact.includes',
        'items' => 'agent.fact.items',
        'missingAltText' => 'agent.fact.missingAltText',
        'matchingFiles' => 'agent.fact.matchingFiles',
        'matchingPages' => 'agent.fact.matchingPages',
        'matchingContentElements' => 'agent.fact.matchingContentElements',
        'matchingRecords' => 'agent.fact.matchingRecords',
        'pages' => 'agent.fact.pages',
        'contentElements' => 'agent.fact.contentElements',
        'redirects' => 'agent.fact.redirects',
        'scheduledTasks' => 'agent.fact.scheduledTasks',
        'records' => 'agent.fact.records',
        'altText' => 'agent.fact.altText',
        'title' => 'agent.fact.title',
        'header' => 'agent.fact.header',
        'name' => 'agent.fact.name',
        'uid' => 'agent.fact.uid',
        'pid' => 'agent.fact.parent',
        'page' => 'agent.fact.page',
        'slug' => 'agent.fact.slug',
        'doktype' => 'agent.fact.type',
        'hidden' => 'agent.fact.visibility',
        'deleted' => 'agent.fact.deleted',
        'description' => 'agent.fact.description',
        'subtitle' => 'agent.fact.subtitle',
        'error' => 'agent.fact.error',
        'message' => 'agent.fact.message',
        'count' => 'agent.fact.count',
        'total' => 'agent.fact.total',
    ];

    /** Fact keys whose value is a collection size. */
    private const COUNT_FACT_KEYS = [
        'missingAltText',
        'items',
        'files',
        'matchingFiles',
        'matchingPages',
        'matchingContentElements',
        'matchingRecords',
        'pages',
        'contentElements',
        'redirects',
        'scheduledTasks',
        'records',
    ];

    public function __construct(
        private AiServiceInterface $aiService,
        private AgentToolEditorLabelService $editorLabelService,
        private AgentLanguageResolver $languageResolver,
        private AgentTranslator $translator,
        private ?AgentMediaPreviewService $mediaPreviews = null,
        private ?CreditModeResolver $creditModeResolver = null,
    ) {}

    /**
     * @return array{
     *     content: string,
     *     success: bool,
     *     summary: string,
     *     llmSummary: string|null,
     *     facts: list<array{key: string, label: string, value: string}>,
     *     details: mixed,
     *     previews: list<array{fileUid: int, url: string, href: string, name: string, alt: string}>,
     *     lines: list<string>,
     *     error: string|null
     * }
     */
    public function present(
        string $toolName,
        mixed $rawResult,
        bool $invokeSuccess,
        string $invokeMessage = '',
        ?int $pageId = null,
        bool $allowLlmSummary = true,
    ): array {
        $details = $this->normalizePayload($rawResult);
        $error = $this->resolveError($details, $invokeSuccess, $invokeMessage);
        $editorLabel = $this->editorLabelService->resolveByName($toolName);
        $facts = $error === null ? $this->buildFacts($toolName, $details) : [];
        $summary = $error !== null
            ? $error
            : $this->buildDeterministicSummary($editorLabel, $facts, $details);

        $llmSummary = null;
        $hasReadySummary = is_array($details)
            && isset($details['summary'])
            && is_string($details['summary'])
            && trim($details['summary']) !== '';
        if (
            $toolName === 't3cs_sync_datasource'
            || $toolName === 't3as_search_settings_get'
            || $toolName === 't3cs_usage_analytics_summary'
            || $toolName === 't3ac_chatbot_list'
            || $toolName === 't3ac_chatbot_settings_get'
            || $toolName === 'scheduler_get'
            || $toolName === 'scheduler_list'
            || $toolName === 't3cs_list_datasources'
            || $toolName === 't3cs_training_summary'
            || $toolName === 't3as_list_predefined_questions'
        ) {
            // The sync sentence is the tool's scope and source. A model summary can name a different source.
            // Search / chatbot reads answer from the saved fields, not a second model call.
            // Scheduler timestamps must stay as real UTC dates — an LLM invents wrong days from Unix times.
            // Data source lists carry Unix times and cron expressions, and a model summary shows the raw
            // timestamp, misreads the interval and mixes up active counts, queue items and chunks.
            $allowLlmSummary = false;
        }
        if (
            $allowLlmSummary
            && !($this->creditModeResolver?->isActive() ?? false)
            && $error === null
            && !$hasReadySummary
            && !$this->shouldSkipLlmSummary($facts)
        ) {
            $llmSummary = $this->tryLlmSummary($editorLabel, $details, $pageId);
        }

        $listLead = $this->buildListLeadSummary($toolName, $facts, $details);
        $toolLead = $error === null ? $this->buildToolSpecificContent($toolName, $facts, $details) : null;
        if (is_string($toolLead) && $toolLead !== '') {
            $summary = $toolLead;
        }
        $lines = $error === null ? $this->queueItemLines($toolName, $details) : [];
        $content = $llmSummary ?? $toolLead ?? ($hasReadySummary ? $summary : null) ?? $listLead ?? $summary;
        $truncation = $error === null ? $this->queueTruncationNote($toolName, $details) : null;
        if ($truncation !== null) {
            $content .= "\n\n" . $truncation;
        }

        return [
            // The tool's own summary says more than "Found N items" (score, what was queued, …).
            'content' => $content,
            'success' => $error === null,
            'summary' => $summary,
            'llmSummary' => $llmSummary,
            'facts' => $facts,
            'details' => $details,
            // Thumbnails of the images the result is about (generated image, file list, metadata).
            'previews' => $error === null && $this->mediaPreviews !== null ? $this->mediaPreviews->forDetails($details) : [],
            // Plain lines for the training queue. The chat renders these behind "Show all".
            'lines' => $lines,
            'error' => $error,
        ];
    }

    private function normalizePayload(mixed $raw): mixed
    {
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '' || strtolower($trimmed) === 'null') {
                return null;
            }
            try {
                return json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return $trimmed;
            }
        }

        return $raw;
    }

    private function resolveError(mixed $details, bool $invokeSuccess, string $invokeMessage): ?string
    {
        if (!$invokeSuccess) {
            $message = trim($invokeMessage);
            if ($message === '') {
                return $this->translator->translate('agent.result.toolFailed');
            }

            return AgentPermissionMessage::rewrite($message, $this->translator);
        }

        if (is_array($details) && isset($details['error']) && is_scalar($details['error'])) {
            $error = trim((string) $details['error']);
            if ($error === '') {
                return $this->translator->translate('agent.result.toolError');
            }

            return AgentPermissionMessage::rewrite($error, $this->translator);
        }

        if ($details === null) {
            return $this->translator->translate('agent.result.toolNoData');
        }

        return null;
    }

    /**
     * @return list<array{key: string, label: string, value: string}>
     */
    private function buildFacts(string $toolName, mixed $details): array
    {
        if (!is_array($details)) {
            $facts = [];
            $this->pushFact($facts, 'result', $details);

            return $facts;
        }

        if ($toolName === 'file_list') {
            return $this->factsForFileDirectoryListing($details);
        }

        if ($toolName === 'file_get_info' || str_starts_with($toolName, 't3aa_get_file')) {
            return $this->factsForFileMetadata($details);
        }

        $collection = $this->unwrapCollectionPayload($details);
        if ($collection !== null) {
            return $this->factsForCollection($toolName, $collection);
        }

        if ($this->isList($details)) {
            return $this->factsForList($toolName, array_values($details));
        }

        return match (true) {
            str_starts_with($toolName, 'pages_') => $this->factsForPage($details),
            str_starts_with($toolName, 'content_') => $this->factsForContent($details),
            default => $this->factsGeneric($details),
        };
    }

    /**
     * @param array<string, mixed> $details
     * @return list<array{key: string, label: string, value: string}>
     */
    private function factsForFileDirectoryListing(array $details): array
    {
        $files = is_array($details['files'] ?? null) ? $details['files'] : [];
        $directories = is_array($details['directories'] ?? null) ? $details['directories'] : [];
        $fileCount = (int) ($details['totalFiles'] ?? count($files));
        $folderCount = (int) ($details['totalDirectories'] ?? count($directories));

        $facts = [
            $this->fact('files', (string) $fileCount),
            $this->fact('folders', (string) $folderCount),
        ];

        /** @var list<array<string, mixed>> $fileRows */
        $fileRows = array_values(array_filter($files, 'is_array'));
        $examples = $this->extractRowLabels($fileRows);

        return $examples === [] ? $facts : array_merge($facts, [$this->fact('examples', implode(', ', $examples))]);
    }

    /**
     * @param array{rows: list<array<string, mixed>>, total: int, kind: string} $collection
     * @return list<array{key: string, label: string, value: string}>
     */
    private function factsForCollection(string $toolName, array $collection): array
    {
        $total = max(0, (int) ($collection['total'] ?? count($collection['rows'])));
        $rows = $collection['rows'];
        $countKey = match ($toolName) {
            't3aa_list_files_missing_alt_text' => 'missingAltText',
            'file_search' => 'matchingFiles',
            'pages_search' => 'matchingPages',
            'content_search' => 'matchingContentElements',
            'record_search' => 'matchingRecords',
            'pages_list' => 'pages',
            'content_list' => 'contentElements',
            'redirect_list' => 'redirects',
            'scheduler_list' => 'scheduledTasks',
            default => $collection['kind'] === 'files' ? 'files' : 'items',
        };

        $facts = [$this->fact($countKey, (string) $total)];
        $examples = $toolName === 't3cs_list_queue_items'
            ? $this->queueExampleLabels($rows)
            : $this->extractRowLabels($rows);
        if ($examples !== []) {
            $facts[] = $this->fact('examples', implode(', ', $examples));
        }

        return $facts;
    }

    /**
     * @param array<string, mixed> $details
     * @return array{rows: list<array<string, mixed>>, total: int, kind: string}|null
     */
    private function unwrapCollectionPayload(array $details): ?array
    {
        $candidates = [
            'items' => ['total', 'count'],
            'records' => ['total', 'count'],
            'results' => ['total', 'count'],
            'rows' => ['total', 'count'],
            'files' => ['totalFiles', 'total', 'count'],
        ];

        foreach ($candidates as $listKey => $totalKeys) {
            if (!isset($details[$listKey]) || !is_array($details[$listKey])) {
                continue;
            }

            $rows = array_values(array_filter($details[$listKey], 'is_array'));
            $total = 0;
            foreach ($totalKeys as $totalKey) {
                if (isset($details[$totalKey]) && is_numeric($details[$totalKey])) {
                    $total = (int) $details[$totalKey];
                    break;
                }
            }
            if ($total === 0) {
                $total = count($rows);
            }
            if (isset($details['totalMatched']) && is_numeric($details['totalMatched']) && (int) $details['totalMatched'] > $total) {
                $total = (int) $details['totalMatched'];
            }

            if ($rows === [] && $total === 0) {
                continue;
            }

            return [
                'rows' => $rows,
                'total' => $total,
                'kind' => $listKey,
            ];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @return list<array{key: string, label: string, value: string}>
     */
    private function factsForFileMetadata(array $row): array
    {
        $facts = [];
        if (isset($row['identifier']) && is_string($row['identifier'])) {
            $path = str_replace('\\', '/', trim($row['identifier']));
            $this->pushFact($facts, 'file', basename($path));
        }
        $this->pushFact($facts, 'altText', $row['alternative'] ?? ($row['alt'] ?? null));
        $this->pushFact($facts, 'title', $row['title'] ?? null);
        $this->pushFact($facts, 'description', $row['description'] ?? null);
        $this->pushFact($facts, 'uid', $row['file_uid'] ?? ($row['uid'] ?? null));

        return $facts;
    }

    /**
     * @param array<string, mixed> $row
     * @return list<array{key: string, label: string, value: string}>
     */
    private function factsForPage(array $row): array
    {
        $facts = [];
        $this->pushFact($facts, 'title', $row['title'] ?? null);
        $this->pushFact($facts, 'uid', $row['uid'] ?? null);
        $this->pushFact($facts, 'pid', $row['pid'] ?? null);
        $this->pushFact($facts, 'slug', $row['slug'] ?? null);
        if (isset($row['doktype'])) {
            $this->pushFact($facts, 'doktype', $this->doktypeLabel((int) $row['doktype']));
        }
        if (isset($row['hidden'])) {
            $this->pushFact($facts, 'hidden', $this->translator->translate(
                ((int) $row['hidden'] === 1) ? 'agent.value.hidden' : 'agent.value.visible',
            ));
        }

        return $facts;
    }

    /**
     * @param array<string, mixed> $row
     * @return list<array{key: string, label: string, value: string}>
     */
    private function factsForContent(array $row): array
    {
        $facts = [];
        $header = trim((string) ($row['header'] ?? ''));
        $this->pushFact($facts, 'header', $header !== '' ? $header : null);
        $this->pushFact($facts, 'uid', $row['uid'] ?? null);
        $this->pushFact($facts, 'page', $row['pid'] ?? null);
        $this->pushFact($facts, 'doktype', $row['CType'] ?? ($row['ctype'] ?? null));

        return $facts;
    }

    /**
     * @param list<mixed> $rows
     * @return list<array{key: string, label: string, value: string}>
     */
    private function factsForList(string $toolName, array $rows): array
    {
        $facts = [
            $this->fact('items', (string) count($rows)),
        ];

        $examples = $this->extractRowLabels($rows);
        if ($examples !== []) {
            $facts[] = $this->fact('examples', implode(', ', $examples));
        }

        return $facts;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function extractRowLabels(array $rows): array
    {
        $labels = [];
        foreach (array_slice($rows, 0, 5) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $label = $this->rowDisplayLabel($row);
            if ($label !== '') {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * @param array<string, mixed> $row
     */
    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function queueExampleLabels(array $rows): array
    {
        $labels = [];
        foreach (array_slice($rows, 0, 5) as $row) {
            $label = $this->queueRowLabel($row);
            if ($label !== '') {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * Note when the queue list was cut. Empty for every other tool.
     *
     * @return string|null
     */
    private function queueTruncationNote(string $toolName, mixed $details): ?string
    {
        if ($toolName !== 't3cs_list_queue_items' || !is_array($details) || ($details['truncated'] ?? false) !== true) {
            return null;
        }
        $total = (int) ($details['totalMatched'] ?? 0);
        $shown = (int) ($details['count'] ?? 0);
        if ($total <= $shown || $shown <= 0) {
            return null;
        }

        return $this->translator->translate('agent.result.queueTruncated', [$total, $shown]);
    }

    /**
     * Every returned queue row, as one readable line. Empty for every other tool.
     *
     * @return list<string>
     */
    private function queueItemLines(string $toolName, mixed $details): array
    {
        if ($toolName !== 't3cs_list_queue_items' || !is_array($details) || !is_array($details['items'] ?? null)) {
            return [];
        }

        $lines = [];
        foreach ($details['items'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $label = $this->queueRowLabel($item);
            if ($label !== '') {
                $lines[] = $label;
            }
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function queueRowLabel(array $row): string
    {
        $uid = (int) ($row['uid'] ?? 0);
        $name = trim((string) ($row['path'] ?? ''));
        if ($name === '') {
            $name = trim((string) (preg_replace('/\s+/u', ' ', (string) ($row['contentPreview'] ?? '')) ?? ''));
        }
        if (mb_strlen($name) > 80) {
            $name = rtrim(mb_substr($name, 0, 79)) . '…';
        }
        if ($name === '') {
            $name = $uid > 0 ? '#' . $uid : '';
        }
        if ($name === '') {
            return '';
        }

        $status = trim((string) ($row['status'] ?? ''));
        $label = $status !== '' ? $name . ' (' . $status . ')' : $name;
        if ($uid > 0) {
            $label .= ' [#' . $uid . ']';
        }
        $error = trim((string) ($row['errorMessage'] ?? $row['error_message'] ?? ''));
        if ($error !== '' && strcasecmp($status, 'Failed') === 0) {
            if (mb_strlen($error) > 120) {
                $error = rtrim(mb_substr($error, 0, 119)) . '…';
            }
            $label .= ' — ' . $error;
        }

        return $label;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowDisplayLabel(array $row): string
    {
        if (isset($row['identifier']) && is_string($row['identifier'])) {
            $path = str_replace('\\', '/', trim($row['identifier']));
            $basename = basename($path);
            $uid = (int) ($row['file_uid'] ?? $row['uid'] ?? 0);

            return $uid > 0 ? $basename . ' [' . $uid . ']' : $basename;
        }

        $label = trim((string) ($row['title'] ?? $row['header'] ?? $row['name'] ?? ''));
        $uid = isset($row['uid']) ? (string) (int) $row['uid'] : '';
        if ($label === '' && $uid === '') {
            return '';
        }

        return $label !== '' ? ($uid !== '' ? $label . ' [' . $uid . ']' : $label) : ('#' . $uid);
    }

    /**
     * @param array<string, mixed> $row
     * @return list<array{key: string, label: string, value: string}>
     */
    private function factsGeneric(array $row): array
    {
        $facts = [];
        foreach (self::IMPORTANT_KEYS as $key) {
            if (!array_key_exists($key, $row)) {
                continue;
            }
            $value = match ($key) {
                'doktype' => $this->doktypeLabel((int) $row[$key]),
                'hidden' => $this->translator->translate(
                    ((int) $row[$key] === 1) ? 'agent.value.hidden' : 'agent.value.visible',
                ),
                default => $row[$key],
            };
            $this->pushFact($facts, $key, $value);
            if (count($facts) >= 6) {
                break;
            }
        }

        return $facts;
    }

    /**
     * @param list<array{key: string, label: string, value: string}> $facts
     */
    private function buildDeterministicSummary(string $editorLabel, array $facts, mixed $details): string
    {
        if (is_array($details) && isset($details['summary']) && is_string($details['summary'])) {
            $fromPayload = trim($details['summary']);
            if ($fromPayload !== '') {
                return $fromPayload;
            }
        }

        if ($facts === []) {
            if (is_scalar($details)) {
                return (string) $details;
            }

            $label = $editorLabel !== '' ? $editorLabel : $this->translator->translate('agent.result.action');

            return $this->translator->translate('agent.result.completed', [$label]);
        }

        $titleFact = null;
        foreach ($facts as $fact) {
            if (in_array($fact['key'], ['title', 'header', 'name'], true)) {
                $titleFact = $fact['value'];
                break;
            }
        }

        if ($titleFact !== null) {
            $uid = $this->factValue($facts, 'uid');
            $line = $titleFact;
            if ($uid !== null) {
                $line .= ' · uid ' . $uid;
            }
            $extras = [];
            foreach ($facts as $fact) {
                if (in_array($fact['key'], ['title', 'header', 'name', 'uid'], true)) {
                    continue;
                }
                $extras[] = $fact['label'] . ': ' . $fact['value'];
            }
            if ($extras !== []) {
                $line .= "\n" . implode(' · ', array_slice($extras, 0, 4));
            }

            return $line;
        }

        $parts = [];
        foreach (array_slice($facts, 0, 5) as $fact) {
            $parts[] = $fact['label'] . ': ' . $fact['value'];
        }

        return implode("\n", $parts);
    }

    private function tryLlmSummary(string $editorLabel, mixed $details, ?int $pageId): ?string
    {
        try {
            $encoded = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (strlen($encoded) > 6000) {
            $encoded = substr($encoded, 0, 6000) . '…';
        }

        $prompt = implode("\n", [
            'You are the TYPO3 AI Agent speaking to a backend editor.',
            $this->languageResolver->backendLanguageInstruction(),
            'Summarize the following tool result in 2-4 short sentences.',
            'Highlight the important fields (title, uid, status, errors).',
            'Do not invent data. Do not use markdown — no asterisks, bullet lists, or headings. Plain sentences only.',
            'Action: ' . ($editorLabel !== '' ? $editorLabel : 'Tool result'),
            'Result JSON:',
            $encoded,
        ]);

        try {
            $response = $this->aiService->complete($prompt, new AiOptions(
                temperature: 0.2,
                maxTokens: 220,
                extensionKey: 'ns_t3af',
                featureKey: 'agent.tool_summary',
                featureLabel: 'AI Agent tool summary',
                requestSource: 'agent',
                pageId: $pageId,
                extra: [
                    'skipBrandContext' => true,
                ],
            ));
        } catch (\Throwable) {
            return null;
        }

        $text = trim($response->content);

        return $text !== '' ? $text : null;
    }

    /**
     * @param list<array{key: string, label: string, value: string}> $facts
     */
    private function shouldSkipLlmSummary(array $facts): bool
    {
        $hasExamples = $this->hasFact($facts, 'examples') || $this->hasFact($facts, 'includes');
        if (!$hasExamples) {
            return false;
        }

        foreach (self::COUNT_FACT_KEYS as $key) {
            if ($this->hasFact($facts, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{key: string, label: string, value: string}> $facts
     */
    private function buildListLeadSummary(string $toolName, array $facts, mixed $details): ?string
    {
        $count = $this->primaryCountFromFacts($facts);
        if ($count === null) {
            return null;
        }

        if ($count <= 0) {
            return $this->emptyCollectionMessage($toolName);
        }

        $examples = $this->factValue($facts, 'examples') ?? $this->factValue($facts, 'includes');
        $subject = $this->collectionSubjectLabel($toolName, $facts);
        $lead = $count === 1
            ? $this->translator->translate('agent.result.foundOne', [$subject])
            : $this->translator->translate('agent.result.foundMany', [$count, $subject]);

        if ($examples !== null && $examples !== '') {
            $lead .= "\n\n" . $this->translator->translate('agent.result.examplesLead', [$examples]);
            // The training queue renders its own "Show all" control, so this sentence would point nowhere.
            if ($count > 5 && $toolName !== 't3cs_list_queue_items') {
                $lead .= "\n\n" . $this->translator->translate('agent.result.openDetails', [$count]);
            }
        }

        return $lead;
    }

    /**
     * @param list<array{key: string, label: string, value: string}> $facts
     */
    private function buildToolSpecificContent(string $toolName, array $facts, mixed $details): ?string
    {
        if ($toolName === 't3cs_sync_datasource') {
            $sync = $this->syncResultContent($details);
            if ($sync !== null) {
                return $sync;
            }
        }

        if ($toolName === 't3as_search_settings_get') {
            $search = $this->searchSettingsContent($details);
            if ($search !== null) {
                return $search;
            }
        }

        if ($toolName === 't3cs_list_datasources') {
            $sources = $this->datasourceListContent($details);
            if ($sources !== null) {
                return $sources;
            }
        }

        if ($toolName === 't3cs_training_summary') {
            $training = $this->trainingSummaryContent($details);
            if ($training !== null) {
                return $training;
            }
        }

        if ($toolName === 't3as_list_predefined_questions') {
            $questions = $this->predefinedQuestionsContent($details);
            if ($questions !== null) {
                return $questions;
            }
        }

        if ($toolName === 't3ac_chatbot_list') {
            $list = $this->chatbotListContent($details);
            if ($list !== null) {
                return $list;
            }
        }

        if ($toolName === 't3ac_chatbot_settings_get') {
            $chatbot = $this->chatbotSettingsContent($details);
            if ($chatbot !== null) {
                return $chatbot;
            }
        }

        if ($toolName === 't3cs_usage_analytics_summary') {
            $usage = $this->usageAnalyticsContent($details);
            if ($usage !== null) {
                return $usage;
            }
        }

        if ($toolName === 'scheduler_get') {
            $scheduler = $this->schedulerGetContent($details);
            if ($scheduler !== null) {
                return $scheduler;
            }
        }

        if ($toolName === 't3aa_list_files_missing_alt_text') {
            $total = $this->primaryCountFromFacts($facts) ?? 0;
            if ($total === 0) {
                return $this->translator->translate('agent.result.noMissingAltText');
            }

            $lead = $this->buildListLeadSummary($toolName, $facts, $details)
                ?? $this->translator->translate('agent.result.foundMany', [
                    $total,
                    $this->translator->translate('agent.subject.missingAltText'),
                ]);

            return $lead . "\n\n" . $this->translator->translate('agent.result.nextAltTextHint');
        }

        if ($toolName === 'file_list' && is_array($details)) {
            $files = (int) ($details['totalFiles'] ?? 0);
            $folders = (int) ($details['totalDirectories'] ?? 0);
            $path = trim((string) ($details['directoryPath'] ?? $details['path'] ?? ''));
            $lead = $path !== ''
                ? $this->translator->translate('agent.result.folderContentsIn', [$path, $files, $folders])
                : $this->translator->translate('agent.result.folderContents', [$files, $folders]);
            $examples = $this->factValue($facts, 'examples');
            if ($examples !== null && $examples !== '') {
                $lead .= "\n\n" . $this->translator->translate('agent.result.examplesLead', [$examples]);
            }

            return $lead;
        }

        $actionMessage = $this->buildActionSuccessContent($details);
        if ($actionMessage !== null) {
            return $actionMessage;
        }

        return null;
    }

    /**
     * Each chatbot with name, uid and active state — not only the count line.
     */
    private function chatbotListContent(mixed $details): ?string
    {
        if (!is_array($details) || isset($details['error'])) {
            return null;
        }
        $items = $details['items'] ?? null;
        if (!is_array($items) || $items === []) {
            $summary = trim((string) ($details['summary'] ?? ''));

            return $summary !== '' ? $summary : 'There is no AI Chatbot yet.';
        }
        $lines = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $uid = (int) ($item['chatbotUid'] ?? $item['uid'] ?? 0);
            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '') {
                $title = 'Chatbot';
            }
            $active = ($item['active'] ?? false) === true || $item['active'] === 1 || $item['active'] === '1';
            $site = (int) ($item['siteRootPageId'] ?? 0);
            $siteBit = $site > 0 ? ', site root ' . $site : '';
            $onSite = ($item['onThisSite'] ?? false) === true ? ' (this site)' : '';
            $lines[] = sprintf(
                '%s (uid %d) – %s%s%s',
                $title,
                $uid,
                $active ? 'active' : 'inactive',
                $siteBit,
                $onSite,
            );
        }
        if ($lines === []) {
            return trim((string) ($details['summary'] ?? 'There is no AI Chatbot yet.'));
        }
        $lead = trim((string) ($details['summary'] ?? ''));
        if ($lead === '') {
            $lead = count($lines) . ' chatbot(s).';
        }

        return $lead . "\n" . implode("\n", $lines);
    }

    /**
     * Real chatbot settings only. No legacy model/role warnings and no raw field names.
     */
    private function chatbotSettingsContent(mixed $details): ?string
    {
        if (!is_array($details) || isset($details['error'])) {
            return null;
        }
        $settings = is_array($details['settings'] ?? null) ? $details['settings'] : $details;
        $uid = (int) ($details['chatbotUid'] ?? $settings['uid'] ?? 0);
        $title = trim((string) ($settings['title'] ?? ''));
        if ($title === '') {
            $title = 'Chatbot';
        }
        $active = $this->settingOn($settings['active'] ?? 0);
        $greeting = $this->plainInstructions((string) ($settings['first_message'] ?? $settings['firstMessage'] ?? ''));
        $color = trim((string) ($settings['color'] ?? ''));
        $position = trim((string) ($settings['position'] ?? ''));
        $language = trim((string) ($settings['chatbot_language'] ?? $settings['chatbotLanguage'] ?? ''));
        $instructions = $this->plainInstructions((string) ($settings['instructions'] ?? ''));
        $root = (int) ($settings['chatbot_root_page'] ?? $settings['chatbotRootPage'] ?? 0);

        $parts = [];
        $parts[] = sprintf(
            '%s (uid %d) is %s.',
            $title,
            $uid > 0 ? $uid : (int) ($settings['uid'] ?? 0),
            $active ? 'active' : 'inactive',
        );
        if ($root > 0) {
            $parts[] = 'Site root page ' . $root . '.';
        }
        $parts[] = $greeting === ''
            ? 'No welcome message is set.'
            : 'Welcome message: "' . $greeting . '".';
        if ($color !== '') {
            $parts[] = 'Colour ' . $color . '.';
        }
        if ($position !== '') {
            $parts[] = 'Position ' . $position . '.';
        }
        $visitorLanguage = $this->settingOn(
            $settings['answer_in_visitor_language'] ?? $settings['answerInVisitorLanguage'] ?? 0,
        );
        if ($visitorLanguage) {
            $parts[] = 'It answers in the visitor\'s language.';
        } elseif ($language !== '') {
            $parts[] = 'Default language id ' . $language . '.';
        }
        $transcripts = $this->settingOn(
            $settings['enable_email_transcript'] ?? $settings['enableEmailTranscript'] ?? 0,
        );
        $transcriptFrom = trim((string) ($settings['email_transcript_from'] ?? $settings['emailTranscriptFrom'] ?? ''));
        if ($transcripts) {
            $parts[] = $transcriptFrom !== ''
                ? 'Chat transcript emails are switched on (from address ' . $transcriptFrom . ').'
                : 'Chat transcript emails are switched on.';
        } else {
            $parts[] = 'Chat transcripts are not emailed.';
        }
        $parts[] = $instructions === ''
            ? 'No instructions are set.'
            : 'Instructions: "' . $instructions . '".';

        return implode(' ', $parts);
    }

    /**
     * The main search settings. The Solr password is never included.
     */
    private function searchSettingsContent(mixed $details): ?string
    {
        if (!is_array($details) || isset($details['error'])) {
            return null;
        }
        $settings = is_array($details['settings'] ?? null) ? $details['settings'] : $details;
        $enabledRaw = $settings['enable_ai_search'] ?? $settings['enableAiSearch'] ?? 0;
        $enabled = $enabledRaw === 1 || $enabledRaw === '1' || $enabledRaw === true;
        $engine = trim((string) ($settings['search_engine'] ?? $settings['searchEngine'] ?? ''));
        $lines = [];
        if ($enabled && $engine !== '') {
            $lines[] = $this->translator->translate('agent.search.enabled', [$engine]);
        } elseif ($enabled) {
            $lines[] = $this->translator->translate('agent.search.enabledNoEngine');
        } else {
            $lines[] = $this->translator->translate('agent.search.disabled');
            $lines[] = $engine !== ''
                ? $this->translator->translate('agent.search.engine', [$engine])
                : $this->translator->translate('agent.search.noEngine');
        }
        $resultStyle = trim((string) ($settings['result_style'] ?? $settings['resultStyle'] ?? ''));
        if ($resultStyle !== '') {
            $lines[] = $this->translator->translate('agent.search.resultStyle', [$resultStyle]);
        }
        $instructions = $this->plainInstructions((string) ($settings['instructions'] ?? ''));
        $lines[] = $instructions === ''
            ? $this->translator->translate('agent.search.instructionsNotSet')
            : $this->translator->translate('agent.search.instructions', [$instructions]);
        $questionsOn = $this->settingOn($settings['predefined_questions'] ?? $settings['predefinedQuestions'] ?? 0);
        $limit = trim((string) ($settings['questions_limit'] ?? $settings['questionsLimit'] ?? ''));
        $lines[] = $questionsOn
            ? $this->translator->translate('agent.search.questionsOn', [$limit !== '' ? $limit : '0'])
            : $this->translator->translate('agent.search.questionsOff');
        $widgetMode = trim((string) ($settings['widget_mode'] ?? $settings['widgetMode'] ?? ''));
        $lines[] = $widgetMode !== ''
            ? $this->translator->translate('agent.search.widgetMode', [$widgetMode])
            : $this->translator->translate('agent.search.widgetModeNotSet');

        return implode(' ', $lines);
    }

    private function plainInstructions(string $raw): string
    {
        $text = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5);
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return $text;
    }

    private function settingOn(mixed $value): bool
    {
        return $value === 1 || $value === '1' || $value === true;
    }

    /**
     * Real scheduler run times as UTC dates. Unix timestamps must never go to the model for formatting.
     */
    private function schedulerGetContent(mixed $details): ?string
    {
        if (!is_array($details) || isset($details['error'])) {
            return null;
        }
        $uid = (int) ($details['uid'] ?? 0);
        $description = trim((string) ($details['description'] ?? ''));
        $taskType = trim((string) ($details['tasktype'] ?? ''));
        $disabled = ($details['disable'] ?? 0) === 1 || ($details['disable'] ?? false) === true;
        $next = $this->formatUnixUtc((int) ($details['nextexecution'] ?? 0));
        $last = $this->formatUnixUtc((int) ($details['lastexecution_time'] ?? 0));
        $failed = trim((string) ($details['lastexecution_failure'] ?? ''));

        $parts = [];
        $title = $description !== '' ? $description : ($taskType !== '' ? $taskType : 'Scheduler task');
        $parts[] = $uid > 0
            ? sprintf('%s (uid %d) is %s.', $title, $uid, $disabled ? 'disabled' : 'enabled')
            : sprintf('%s is %s.', $title, $disabled ? 'disabled' : 'enabled');
        if ($taskType !== '' && $description !== '') {
            $parts[] = 'Type ' . $taskType . '.';
        }
        $parts[] = $next !== null
            ? 'Next run ' . $next . '.'
            : 'No next run is scheduled.';
        $parts[] = $last !== null
            ? 'Last run ' . $last . '.'
            : 'It has not run yet.';
        if ($failed !== '') {
            $parts[] = 'Last run failed: ' . $failed . '.';
        }

        return implode(' ', $parts);
    }

    private function formatUnixUtc(int $timestamp): ?string
    {
        if ($timestamp <= 0) {
            return null;
        }

        try {
            return (new \DateTimeImmutable('@' . $timestamp))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d H:i:s') . ' UTC';
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The usage counts for the requested period. A period with no rows is still those counts.
     */
    private function usageAnalyticsContent(mixed $details): ?string
    {
        if (!is_array($details) || isset($details['error'])) {
            return null;
        }
        $searches = (int) ($details['totalSearchCount'] ?? 0);
        $chats = (int) ($details['totalChatCount'] ?? 0);
        $positive = (int) ($details['feedbackPositiveCount'] ?? 0);
        $negative = (int) ($details['feedbackNegativeCount'] ?? 0);
        $from = trim((string) ($details['periodFrom'] ?? ''));
        $to = trim((string) ($details['periodTo'] ?? ''));
        if ($from !== '' && $to !== '') {
            $lead = $this->translator->translate('agent.usage.summaryRange', [
                $from,
                $to,
                $searches,
                $chats,
                $positive,
                $negative,
            ]);
        } else {
            $period = trim((string) ($details['period'] ?? ''));
            if ($period === '') {
                $period = 'this period';
            }
            $lead = $this->translator->translate('agent.usage.summary', [
                $period,
                $searches,
                $chats,
                $positive,
                $negative,
            ]);
        }

        return $lead . $this->usageFeedbackSplitSentence($details);
    }

    /**
     * Search vs chatbot thumbs when the tool returned the split counts.
     *
     * @param array<string, mixed> $details
     */
    private function usageFeedbackSplitSentence(array $details): string
    {
        if (!array_key_exists('searchFeedbackNegativeCount', $details)
            && !array_key_exists('chatbotFeedbackNegativeCount', $details)
        ) {
            return '';
        }
        $searchNeg = (int) ($details['searchFeedbackNegativeCount'] ?? 0);
        $chatNeg = (int) ($details['chatbotFeedbackNegativeCount'] ?? 0);
        $searchPos = (int) ($details['searchFeedbackPositiveCount'] ?? 0);
        $chatPos = (int) ($details['chatbotFeedbackPositiveCount'] ?? 0);
        $split = $this->translator->translate('agent.usage.feedbackSplit', [
            $searchPos,
            $searchNeg,
            $chatPos,
            $chatNeg,
        ]);
        if ($split === '' || $split === 'agent.usage.feedbackSplit') {
            $split = sprintf(
                ' Search feedback: %d positive, %d negative. Chatbot feedback: %d positive, %d negative.',
                $searchPos,
                $searchNeg,
                $chatPos,
                $chatNeg,
            );
        }

        return $split;
    }

    /**
     * The visible sync reply is the scope and the source the tool reported.
     */
    /**
     * @param array<string, mixed> $details
     */
    private static function syncQueuedCount(array $details): int
    {
        $stats = $details['syncStats'] ?? null;
        if (is_array($stats) && isset($stats['queued'])) {
            return max(0, (int) $stats['queued']);
        }
        if (isset($details['queued'])) {
            return max(0, (int) $details['queued']);
        }
        $results = $details['results'] ?? null;
        if (!is_array($results)) {
            return 0;
        }
        $total = 0;
        foreach ($results as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowStats = $row['syncStats'] ?? null;
            if (is_array($rowStats)) {
                $total += max(0, (int) ($rowStats['queued'] ?? 0));
            }
        }

        return $total;
    }

    /**
     * Data sources of a site, one line each. Dates are UTC, cron intervals are words, and queue items
     * (pages or records waiting for training) are kept apart from embedded chunks.
     */
    private function datasourceListContent(mixed $details): ?string
    {
        if (!is_array($details) || isset($details['error']) || !is_array($details['datasources'] ?? null)) {
            return null;
        }
        $rows = array_values(array_filter($details['datasources'], 'is_array'));
        $rootPageId = (int) ($details['rootPageId'] ?? 0);
        $site = $rootPageId > 0 ? ' for site root ' . $rootPageId : '';
        $inactiveNotShown = (int) ($details['inactiveNotShown'] ?? 0);
        $note = $inactiveNotShown > 0
            ? ' ' . $inactiveNotShown . ' switched-off data source(s) are not in this list.'
            : '';
        if ($rows === []) {
            return 'There are no data sources' . $site . '.' . $note;
        }

        $active = 0;
        $lines = [];
        foreach ($rows as $row) {
            $isActive = $this->settingOn($row['isActive'] ?? false);
            if ($isActive) {
                ++$active;
            }
            $uid = (int) ($row['uid'] ?? 0);
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $name = 'Data source';
            }
            $parts = [
                $isActive ? 'active' : 'inactive',
            ];
            $usageType = strtolower(trim((string) ($row['usageType'] ?? $row['usage_type'] ?? '')));
            $usageLabel = match ($usageType) {
                'search' => 'used by search only',
                'chatbot' => 'used by chatbot only',
                'both' => 'used by chatbot and search',
                default => '',
            };
            if ($usageLabel !== '') {
                $parts[] = $usageLabel;
            }
            $status = trim((string) ($row['status'] ?? ''));
            if ($status !== '') {
                $parts[] = 'status ' . $status;
            }
            $parts[] = (int) ($row['embeddedChunks'] ?? 0) . ' embedded chunks';
            $queue = is_array($row['queue'] ?? null) ? $row['queue'] : [];
            $parts[] = sprintf(
                'queue items: %d completed, %d pending, %d processing, %d failed',
                (int) ($queue['completed'] ?? 0),
                (int) ($queue['pending'] ?? 0),
                (int) ($queue['processing'] ?? 0),
                (int) ($queue['failed'] ?? 0),
            );
            $interval = self::describeCronInterval(trim((string) ($row['interval'] ?? '')));
            if ($interval !== '') {
                $parts[] = $interval;
            }
            $updated = $this->formatUnixUtc((int) ($row['tstamp'] ?? 0));
            if ($updated !== null) {
                $parts[] = 'last update ' . $updated;
            }
            $lines[] = sprintf('- %s (uid %d): %s.', $name, $uid, implode(', ', $parts));
        }

        $count = count($rows);
        $lead = sprintf(
            '%d data source(s)%s: %d active, %d inactive.',
            $count,
            $site,
            $active,
            $count - $active,
        );

        return $lead . "\n" . implode("\n", $lines) . ($note !== '' ? "\n" . trim($note) : '');
    }

    /**
     * The training summary tool already writes an exact sentence (queue items and chunks kept apart).
     */
    private function trainingSummaryContent(mixed $details): ?string
    {
        if (!is_array($details) || isset($details['error'])) {
            return null;
        }
        $message = $details['message'] ?? null;
        if (!is_string($message) || trim($message) === '') {
            return null;
        }

        return trim($message);
    }

    private function predefinedQuestionsContent(mixed $details): ?string
    {
        if (!is_array($details) || isset($details['error']) || !is_array($details['questions'] ?? null)) {
            return null;
        }
        $titles = [];
        foreach ($details['questions'] as $question) {
            if (!is_array($question)) {
                continue;
            }
            $title = trim((string) ($question['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $uid = (int) ($question['uid'] ?? 0);
            $titles[] = $uid > 0 ? sprintf('"%s" (uid %d)', $title, $uid) : sprintf('"%s"', $title);
        }
        if ($titles === []) {
            return 'There are no predefined questions yet.';
        }

        return sprintf(
            '%d predefined question(s): %s.',
            count($titles),
            implode(', ', $titles),
        );
    }

    /**
     * Common cron expressions as words. Anything else is shown as the cron expression itself.
     */
    private static function describeCronInterval(string $cron): string
    {
        if ($cron === '') {
            return '';
        }
        $fields = preg_split('/\s+/', $cron) ?: [];
        if (count($fields) !== 5) {
            return 'sync schedule ' . $cron;
        }
        [$minute, $hour, $dayOfMonth, $month, $dayOfWeek] = $fields;
        $everyDay = $dayOfMonth === '*' && $month === '*' && $dayOfWeek === '*';
        if ($everyDay && $hour === '*' && $minute === '*') {
            return 'syncs every minute';
        }
        if ($everyDay && $hour === '*' && preg_match('/^\*(?:\/(\d+))?$/', $minute, $m) === 1 && isset($m[1])) {
            return (int) $m[1] === 1 ? 'syncs every minute' : 'syncs every ' . (int) $m[1] . ' minutes';
        }
        if ($everyDay && $hour === '*' && ctype_digit($minute)) {
            return 'syncs hourly';
        }
        if ($everyDay && preg_match('/^\*\/(\d+)$/', $hour, $m) === 1 && ctype_digit($minute)) {
            return (int) $m[1] === 1 ? 'syncs hourly' : 'syncs every ' . (int) $m[1] . ' hours';
        }
        if ($everyDay && ctype_digit($hour) && ctype_digit($minute)) {
            return sprintf('syncs daily at %02d:%02d', (int) $hour, (int) $minute);
        }
        if ($dayOfMonth === '*' && $month === '*' && ctype_digit($dayOfWeek) && ctype_digit($hour) && ctype_digit($minute)) {
            $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

            return sprintf('syncs weekly on %s at %02d:%02d', $days[(int) $dayOfWeek] ?? $dayOfWeek, (int) $hour, (int) $minute);
        }

        return 'sync schedule ' . $cron;
    }

    private function syncResultContent(mixed $details): ?string
    {
        if (!is_array($details) || ($details['success'] ?? false) !== true) {
            return null;
        }
        $scope = strtolower(trim((string) ($details['scope'] ?? '')));
        $immediate = strtolower(trim((string) ($details['mode'] ?? ''))) === 'immediate';
        if ($scope === 'one') {
            $name = trim((string) ($details['name'] ?? ''));
            if ($name === '') {
                $name = (string) (int) ($details['dataId'] ?? 0);
            }
            $queued = self::syncQueuedCount($details);
            if ($immediate && $queued > 0) {
                return $this->translator->translate('agent.sync.queuedOne', [$name, (string) $queued]);
            }

            return $this->translator->translate($immediate ? 'agent.sync.ranOne' : 'agent.sync.requestedOne', [$name]);
        }
        if ($scope === 'all') {
            $count = (int) ($details['sourcesRequested'] ?? $details['sourcesProcessed'] ?? $details['totalSources'] ?? 0);
            $queued = self::syncQueuedCount($details);
            if ($immediate && $queued > 0) {
                return $this->translator->translate('agent.sync.queuedAll', [(string) $count, (string) $queued]);
            }

            return $this->translator->translate($immediate ? 'agent.sync.ranAll' : 'agent.sync.requestedAll', [$count]);
        }

        return null;
    }

    private function buildActionSuccessContent(mixed $details): ?string
    {
        if (!is_array($details)) {
            return null;
        }

        $labelKeys = [
            'deleted' => 'agent.result.doneDeleted',
            'published' => 'agent.result.donePublished',
            'discarded' => 'agent.result.doneDiscarded',
            'cleared' => 'agent.result.doneCacheCleared',
            'copied' => 'agent.result.doneCopied',
            'moved' => 'agent.result.doneMoved',
            'created' => 'agent.result.doneCreated',
            'updated' => 'agent.result.doneUpdated',
        ];

        foreach ($labelKeys as $key => $labelKey) {
            if (($details[$key] ?? false) === true) {
                return $this->translator->translate($labelKey);
            }
        }

        if (isset($details['updatedFields']) && is_array($details['updatedFields']) && $details['updatedFields'] !== []) {
            $count = count($details['updatedFields']);

            return $count === 1
                ? $this->translator->translate('agent.result.doneOneFieldUpdated')
                : $this->translator->translate('agent.result.doneFieldsUpdated', [$count]);
        }

        if (($details['success'] ?? false) === true && isset($details['message']) && is_scalar($details['message'])) {
            $message = trim((string) $details['message']);
            if ($message !== '') {
                return $message;
            }
        }

        return null;
    }

    /**
     * @param list<array{key: string, label: string, value: string}> $facts
     */
    private function primaryCountFromFacts(array $facts): ?int
    {
        foreach (self::COUNT_FACT_KEYS as $key) {
            $value = $this->factValue($facts, $key);
            if ($value !== null && is_numeric($value)) {
                return (int) $value;
            }
        }

        return null;
    }

    /**
     * @param list<array{key: string, label: string, value: string}> $facts
     */
    private function collectionSubjectLabel(string $toolName, array $facts): string
    {
        if ($toolName === 't3aa_list_files_missing_alt_text') {
            return $this->translator->translate('agent.subject.missingAltText');
        }

        foreach ($facts as $fact) {
            if (in_array($fact['key'], self::COUNT_FACT_KEYS, true) && $fact['key'] !== 'items') {
                return $this->translator->translate('agent.subject.' . $fact['key']);
            }
        }

        return $this->translator->translate('agent.subject.items');
    }

    private function emptyCollectionMessage(string $toolName): string
    {
        return $this->translator->translate(match ($toolName) {
            't3aa_list_files_missing_alt_text' => 'agent.result.emptyMissingAltText',
            'file_search' => 'agent.result.emptyMatchingFiles',
            'pages_search' => 'agent.result.emptyMatchingPages',
            'content_search' => 'agent.result.emptyMatchingContentElements',
            'record_search' => 'agent.result.emptyMatchingRecords',
            'pages_list' => 'agent.result.emptyChildPages',
            'content_list' => 'agent.result.emptyContentElements',
            'redirect_list' => 'agent.result.emptyRedirects',
            'scheduler_list' => 'agent.result.emptyScheduledTasks',
            default => 'agent.result.emptyItems',
        });
    }

    /**
     * @param list<array{key: string, label: string, value: string}> $facts
     */
    private function hasFact(array $facts, string $key): bool
    {
        return $this->factValue($facts, $key) !== null;
    }

    /**
     * @param list<array{key: string, label: string, value: string}> $facts
     */
    private function pushFact(array &$facts, string $key, mixed $value): void
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return;
        }
        $string = trim((string) $value);
        if ($string === '') {
            return;
        }
        $facts[] = $this->fact($key, $string);
    }

    /**
     * @return array{key: string, label: string, value: string}
     */
    private function fact(string $key, string $value): array
    {
        return ['key' => $key, 'label' => $this->factLabel($key), 'value' => $value];
    }

    private function factLabel(string $key): string
    {
        $labelKey = self::FACT_LABEL_KEYS[$key] ?? '';

        return $labelKey !== '' ? $this->translator->translate($labelKey) : $this->humanizeKey($key);
    }

    /**
     * @param list<array{key: string, label: string, value: string}> $facts
     */
    private function factValue(array $facts, string $key): ?string
    {
        foreach ($facts as $fact) {
            if ($fact['key'] === $key) {
                return $fact['value'];
            }
        }

        return null;
    }

    private function humanizeKey(string $key): string
    {
        return ucwords(str_replace('_', ' ', $key));
    }

    private function doktypeLabel(int $doktype): string
    {
        $labelKey = match ($doktype) {
            1 => 'agent.doktype.standard',
            3 => 'agent.doktype.externalUrl',
            4 => 'agent.doktype.shortcut',
            6 => 'agent.doktype.backendUserSection',
            7 => 'agent.doktype.mountPoint',
            199 => 'agent.doktype.separator',
            254 => 'agent.doktype.folder',
            255 => 'agent.doktype.recycler',
            default => '',
        };

        return $labelKey !== ''
            ? $this->translator->translate($labelKey)
            : $this->translator->translate('agent.doktype.unknown', [$doktype]);
    }

    /**
     * @param array<mixed> $value
     */
    private function isList(array $value): bool
    {
        if ($value === []) {
            return true;
        }

        return array_keys($value) === range(0, count($value) - 1);
    }
}
