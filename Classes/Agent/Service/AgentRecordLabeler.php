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

use TYPO3\CMS\Backend\Routing\PreviewUriBuilder;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Localization\LanguageService;

/**
 * Editor-facing names for records and fields ("Content element „Welcome“ · Header"), and the
 * links shown after a change (open the page, edit the record, view it on the website).
 *
 * @internal
 */
readonly class AgentRecordLabeler
{
    public function __construct(
        private UriBuilder $uriBuilder,
        private AgentTranslator $translator,
    ) {}

    public function tableLabel(string $table): string
    {
        $label = (string) ($GLOBALS['TCA'][$table]['ctrl']['title'] ?? '');

        return $this->translateLabel($label) ?: $table;
    }

    public function fieldLabel(string $table, string $field): string
    {
        if ($field === '_rename') {
            $label = $this->translator->translate('agent.field.rename');

            return $label !== 'agent.field.rename' ? $label : 'Rename';
        }
        if ($field === '_move') {
            $label = $this->translator->translate('agent.field.move');

            return $label !== 'agent.field.move' ? $label : 'Move';
        }

        // The TCA label of the hidden column reads "Enabled", which turns "1 → 0" into the opposite of what happens.
        if ($field === 'hidden') {
            $label = $this->translator->translate('agent.field.hidden');

            return $label !== 'agent.field.hidden' ? $label : 'Hidden';
        }
        // sys_redirect.disabled (and similar) ships as TCA "Enabled" while 1 means off.
        if ($field === 'disabled') {
            $label = $this->translator->translate('agent.field.disabled');

            return $label !== 'agent.field.disabled' ? $label : 'Disabled';
        }

        // tt_content CType and header_layout both ship as TCA "Type".
        if ($table === 'tt_content' && $field === 'CType') {
            $label = $this->translator->translate('agent.field.contentType');

            return $label !== 'agent.field.contentType' ? $label : 'Content type';
        }
        if ($table === 'tt_content' && $field === 'header_layout') {
            $label = $this->translator->translate('agent.field.headingType');

            return $label !== 'agent.field.headingType' ? $label : 'Heading type';
        }

        // Internal plan fields of copy and delete: the editor sees a word, not the key.
        $internal = ['_copy' => ['agent.field.copy', 'Copy'], '_record' => ['agent.field.record', 'Record']];
        if (isset($internal[$field])) {
            [$key, $fallback] = $internal[$field];
            $label = $this->translator->translate($key);

            return $label !== $key ? $label : $fallback;
        }

        $label = (string) ($GLOBALS['TCA'][$table]['columns'][$field]['label'] ?? '');

        return rtrim($this->translateLabel($label) ?: $field, ':');
    }

    /**
     * The value of an internal plan field as the editor reads it ("exists" / "delete" of a delete card).
     */
    public function displayValue(string $field, string $value): string
    {
        if ($field !== '_record') {
            return $value;
        }
        $key = match ($value) {
            'exists' => 'agent.value.exists',
            'delete' => 'agent.value.delete',
            default => '',
        };
        if ($key === '') {
            return $value;
        }
        $label = $this->translator->translate($key);

        return $label !== $key ? $label : ucfirst($value);
    }

    /**
     * Record title ("Welcome"), empty for records that do not exist yet.
     */
    public function recordTitle(string $table, int $uid): string
    {
        if ($uid <= 0 || !isset($GLOBALS['TCA'][$table])) {
            return '';
        }
        try {
            $row = BackendUtility::getRecord($table, $uid);
        } catch (\Throwable) {
            return '';
        }

        return is_array($row) ? mb_substr(trim(BackendUtility::getRecordTitle($table, $row)), 0, 80) : '';
    }

    /**
     * "Content element „Welcome“" / "Page „About us“" / "New content element".
     */
    public function recordLabel(string $table, int $uid): string
    {
        $title = $this->recordTitle($table, $uid);
        if ($uid <= 0) {
            return $this->translator->translate('agent.record.new', [$this->tableLabel($table)]);
        }

        return $title !== '' ? sprintf('%s %s', $this->tableLabel($table), AgentQuote::wrap($title)) : sprintf('%s #%d', $this->tableLabel($table), $uid);
    }

    /**
     * @return list<array{kind: string, label: string, href: string, module?: string, pageId?: int}>
     */
    public function links(string $table, int $uid): array
    {
        if ($uid <= 0 || !isset($GLOBALS['TCA'][$table])) {
            return [];
        }
        $row = BackendUtility::getRecord($table, $uid, 'uid,pid');
        if (!is_array($row)) {
            return [];
        }

        $links = [];
        $pageId = $table === 'pages' ? $uid : (int) ($row['pid'] ?? 0);
        if ($pageId > 0) {
            $links[] = [
                'kind' => 'module',
                'label' => $this->translator->translate('agent.link.openPage'),
                'href' => (string) $this->uriBuilder->buildUriFromRoute('web_layout', ['id' => $pageId]),
                'module' => 'web_layout',
                'pageId' => $pageId,
            ];
        }
        $links[] = [
            'kind' => 'module',
            'label' => $this->translator->translate('agent.link.edit'),
            'href' => (string) $this->uriBuilder->buildUriFromRoute('record_edit', ['edit' => [$table => [$uid => 'edit']]]),
            'module' => 'record_edit',
            'pageId' => $pageId,
        ];
        if ($pageId > 0) {
            try {
                $preview = PreviewUriBuilder::create($pageId)->buildUri();
            } catch (\Throwable) {
                $preview = null;
            }
            if ($preview !== null) {
                $links[] = ['kind' => 'frontend', 'label' => $this->translator->translate('agent.link.view'), 'href' => (string) $preview];
            }
        }

        return $links;
    }

    private function translateLabel(string $label): string
    {
        // "LLL:EXT:…" and TYPO3 v14 translation domains ("core.db.pages:title").
        if (!str_starts_with($label, 'LLL:') && preg_match('/^[A-Za-z0-9_.-]+\.[A-Za-z0-9_-]+:[A-Za-z0-9_.-]+$/', $label) !== 1) {
            return trim($label);
        }
        $languageService = $GLOBALS['LANG'] ?? null;

        return $languageService instanceof LanguageService ? trim($languageService->sL($label)) : '';
    }
}
