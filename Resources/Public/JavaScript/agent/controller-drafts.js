/**
 * AgentController mixin: draft and suggestion apply/discard, tool-confirmation, readback.
 */

import { lang, hasTurnGuardWarning, errorText, errorDetails, messageContent, escapeHtml, humanizeKey } from './format.js';
import { ajaxUrl } from './context.js';
import { formatSuggestionFieldText, isSuggestionFieldSafe, renderImagePreviews, renderMediaPreview, resolveToolDisplayLabel, renderToolTrace, renderWorkTraceHtml, renderMessageBody, renderListLines } from './render-helpers.js';
import AjaxRequest from '@typo3/core/ajax/ajax-request.js';

/**
 * An SEO queue add that queued nothing already explains why. A follow-up turn
 * would replace that with "Done."
 *
 * @param {string} tool
 * @param {string} content
 * @returns {boolean}
 */
export function seoQueueAddSkipsFollowUp(tool, content) {
  return tool === 't3ai_mass_seo_queue_add' && String(content ?? '').startsWith('No pages added');
}

/**
 * True when a multi-step plan still has work after the current Apply.
 *
 * @param {Array<{title?: string, status?: string}>|null|undefined} planSteps
 * @returns {boolean}
 */
export function planHasRemainingWork(planSteps) {
  const steps = Array.isArray(planSteps) ? planSteps : [];
  if (steps.length === 0) {
    return false;
  }
  const open = steps.filter((step) => !['completed', 'failed'].includes(String(step?.status ?? '')));
  // One open step is the structure (or other) Apply just confirmed; more means later steps remain.
  return open.length > 1;
}

/**
 * Apply already finished the editor request: skip the NL follow-up turn.
 * Page-structure Apply lists created pages; a follow-up would re-draft the old tree —
 * but only when the plan has nothing left (structure-only). Multi-step stays on continuation.
 *
 * @param {string} tool
 * @param {string} content
 * @param {Array<{title?: string, status?: string}>} [planSteps]
 * @returns {boolean}
 */
export function draftApplySkipsFollowUp(tool, content, planSteps = []) {
  if (seoQueueAddSkipsFollowUp(tool, content)) {
    return true;
  }
  // The sync card already states the scope and the source. A follow-up turn rewrites that in the model's words.
  if (tool === 't3cs_sync_datasource') {
    return true;
  }
  // A scan-finding Apply already wrote the draft. A follow-up turn invents a second rewrite
  // or a new Text element ("Create Text element" leftover in Progress).
  if (tool === 't3ai_fix_check') {
    return true;
  }
  if (tool !== 't3ai_create_page_structure') {
    return false;
  }
  return !planHasRemainingWork(planSteps);
}

export const draftMethods = {
  /**
     * Where a confirmed change goes: live website or the current draft workspace.
     *
     * @param {boolean} destructive
     * @returns {string}
     */
    renderDraftTarget(destructive, cannotUndo = false) {
      const workspace = this.context.details?.workspace ?? null;
      const live = workspace === null || workspace.live !== false;
      const fromLive = workspace?.fromLive === true;
      const title = String(workspace?.title ?? '');
      let text;
      if (live) {
        text = lang('agent.draft.targetLive', 'On confirm this goes live on the website.');
      } else if (fromLive) {
        text = lang(
          'agent.draft.targetWorkspaceFromLive',
          'On confirm this is saved as a draft in the workspace “%1$s”. Publish that workspace to see it in Live Layout.',
          [title],
        );
      } else {
        text = lang('agent.draft.targetWorkspace', 'On confirm this is saved as a draft in the workspace “%1$s”.', [title]);
      }
      const warn = destructive || cannotUndo ? ` ${lang('agent.draft.targetDestructive', 'This cannot be undone.')}` : '';
      return `<p class="nst3af-agent-draft__target nst3af-agent-draft__target--${live ? 'live' : 'draft'}">${escapeHtml(text + warn)}</p>`;
    },

  /**
     * Remembers that the turn continues after this confirm / decline (cards of a natural-language turn only).
     *
     * @param {object} message
     * @param {string} outcome applied|declined
     * @param {string} result
     * @param {string} [label]
     */
    queueContinuation(message, outcome, result, label = '') {
      const meta = message?.meta ?? {};
      if (!this.continueAfterConfirm || meta.fromRunner !== true) {
        return;
      }
      const next = {
        outcome,
        label: label || resolveToolDisplayLabel(meta.draft ?? meta),
        result: String(result ?? '').slice(0, 600),
      };
      const previous = this.pendingContinuation;
      // "Execute all" confirms several cards; the model hears about all of them in one continuation.
      if (previous !== null && previous.outcome === outcome) {
        next.label = `${previous.label}, ${next.label}`.slice(0, 120);
        next.result = [previous.result, next.result].filter((part) => part !== '').join(' | ').slice(0, 600);
      }
      this.pendingContinuation = next;
    },

  async flushContinuation() {
      if (this.pendingContinuation === null || this.executingAll || this.isRunning) {
        return;
      }
      const continuation = this.pendingContinuation;
      this.pendingContinuation = null;
      await this.submitTurn('', {}, '', { continuation });
    },

  /**
     * Indexes of cards that still wait for the editor and can run without a second click.
     *
     * @returns {number[]}
     */
    pendingExecutableDrafts() {
      const indexes = [];
      const seenCreates = new Set();
      this.messages.forEach((message, index) => {
        const draft = message.meta?.draft;
        if (message.meta?.type === 'inline_draft' && draft && !draft.applied && !draft.discarded && !draft.applying && !draft.failed
          && String(draft.severity ?? 'write') !== 'destructive') {
          if (draft.action === 'create') {
            const fingerprint = createDraftFingerprint(draft);
            if (seenCreates.has(fingerprint)) {
              return;
            }
            seenCreates.add(fingerprint);
          }
          if (keptFieldsLackProposedValue(draft)) {
            return;
          }
          indexes.push(index);
        }
      });
      return indexes;
    },

  /**
     * "Execute all": runs every pending non-destructive card in order, then continues once.
     */
    async executeAll() {
      if (this.isRunning) {
        return;
      }
      this.executingAll = true;
      try {
        for (const index of this.pendingExecutableDrafts()) {
          const draft = this.messages[index]?.meta?.draft;
          if (!draft) {
            continue;
          }
          const button = document.createElement('button');
          button.dataset.messageIndex = String(index);
          button.dataset.draftId = String(draft.draftId ?? '');
          await this.applyDraft(button, 'all');
        }
      } finally {
        this.executingAll = false;
      }
      await this.flushContinuation();
    },

  /**
     * @param {object} message
     * @returns {string}
     */
    renderToolResultMessage(message) {
      const meta = message.meta ?? {};
      const workDurationMs = Number(meta.workDurationMs ?? 0);
      const showWorkHeader = meta.fromDraftApply === true || workDurationMs > 0;

      const workHeaderHtml = showWorkHeader
        ? renderWorkTraceHtml({
          working: false,
          durationMs: workDurationMs,
          open: false,
        })
        : '';

      const success = meta.success !== false;
      const displayLabel = resolveToolDisplayLabel(meta);
      const toolLabel = escapeHtml(displayLabel);
      const technicalTool = String(meta.tool ?? '').trim();
      const autoRan = meta.autoRan === true;
      const facts = Array.isArray(meta.facts) ? meta.facts : [];
      const hasEditorContent = String(message.content ?? '').trim() !== '';
      const factsHtml = !hasEditorContent && facts.length
        ? `<dl class="nst3af-agent-facts">${facts.map((fact) => (
          `<div class="nst3af-agent-facts__row"><dt>${escapeHtml(String(fact.label ?? ''))}</dt><dd>${escapeHtml(String(fact.value ?? ''))}</dd></div>`
        )).join('')}</dl>`
        : '';

      // Technical output (tool name, trace, raw data) stays behind "Technical details".
      let detailsJson = '';
      if (meta.details !== undefined && meta.details !== null) {
        try {
          detailsJson = JSON.stringify(meta.details, null, 2);
        } catch {
          detailsJson = String(meta.details);
        }
      }
      const traceInner = renderToolTrace(meta.trace);
      let detailsHtml = '';
      if (traceInner !== '' || (detailsJson !== '' && detailsJson !== 'null') || technicalTool !== '') {
        detailsHtml = `<details class="nst3af-agent-details"><summary>${escapeHtml(lang('agent.result.technical', 'Technical details'))}</summary>
          ${technicalTool !== '' ? `<p class="nst3af-agent-details__tool"><code>${escapeHtml(technicalTool)}</code></p>` : ''}
          ${traceInner}
          ${detailsJson !== '' && detailsJson !== 'null' ? `<pre><code>${escapeHtml(detailsJson)}</code></pre>` : ''}
        </details>`;
      }
      const traceHtml = this.renderResultLinks(meta.links);

      let extra = '';
      if (hasTurnGuardWarning(meta)) {
        extra += `<div class="nst3af-agent-msg__warn" role="status">${escapeHtml(String(meta.turnGuardWarning))}</div>`;
      }
      let undoHtml = '';
      if (success && meta.undone === true) {
        undoHtml = `<div class="nst3af-agent-applied__actions"><span class="nst3af-agent-applied__undone">${escapeHtml(lang('agent.draft.undoneLabel', 'Undone'))}</span></div>`;
      } else if (success && meta.changeId && meta.undoable === true) {
        undoHtml = `<div class="nst3af-agent-applied__actions"><button type="button" class="btn btn-default btn-sm" data-nst3af-agent-undo="1" data-change-id="${escapeHtml(String(meta.changeId))}">${escapeHtml(lang('agent.draft.undo', 'Undo'))}</button></div>`;
      }

      const autoHtml = autoRan
        ? `<span class="nst3af-agent-tcall__auto">${escapeHtml(lang('agent.toolCall.autoRan', 'completed'))}</span>`
        : '';

      const statusClass = success ? '' : ' nst3af-agent-msg--error';
      const openAttr = success ? '' : ' open';
      return workHeaderHtml + `<div class="nst3af-agent-msg nst3af-agent-msg--assistant${statusClass}">
        <div class="nst3af-agent-msg__who">AI Agent</div>
        <details class="nst3af-agent-tcall"${openAttr}>
          <summary class="nst3af-agent-tcall__head">
            <span class="nst3af-agent-sev-dot nst3af-agent-sev-dot--${escapeHtml(String(meta.severity ?? 'read'))}" aria-hidden="true"></span>
            <strong>${toolLabel}</strong>
            ${autoHtml}
          </summary>
          <div class="nst3af-agent-tcall__body">
            <div class="nst3af-agent-msg__body">${renderMessageBody(String(message.content ?? ''))}</div>
            ${success ? renderListLines(meta) : ''}
            ${success ? renderMediaPreview(meta.details, meta.previews) : ''}
            ${factsHtml}
            ${traceHtml}
            ${extra}
            ${detailsHtml}
          </div>
        </details>
        ${undoHtml}
      </div>`;
    },

  /**
     * @param {object} message
     * @param {number} messageIndex
     * @returns {string}
     */
    renderSuggestionsMessage(message, messageIndex) {
      const meta = message.meta ?? {};
      if (meta.discarded === true) {
        return `<div class="nst3af-agent-msg nst3af-agent-msg--assistant"><div class="nst3af-agent-msg__who">AI Agent</div><div class="nst3af-agent-msg__body">${escapeHtml(lang('agent.draft.discarded', 'Draft discarded. Nothing was written.'))}</div></div>`;
      }
      if (meta.applied === true) {
        const appliedLabel = lang('agent.suggestions.applied', 'Applied %1$s suggestion field(s).')
          .replace('%1$s', String(meta.appliedCount ?? 0));
        return `<div class="nst3af-agent-msg nst3af-agent-msg--assistant"><div class="nst3af-agent-msg__who">AI Agent</div><div class="nst3af-agent-msg__body">${escapeHtml(appliedLabel)}</div></div>`;
      }

      const suggestions = meta.suggestions && typeof meta.suggestions === 'object' ? meta.suggestions : {};
      const fields = Array.isArray(suggestions.fields) ? suggestions.fields : [];
      const variants = Array.isArray(suggestions.variants) ? suggestions.variants : [];
      const draftId = String(meta.draftId ?? '');
      const toolLabel = resolveToolDisplayLabel({
        editorLabel: meta.editorLabel,
        tool: meta.tool,
      });
      const callCount = Math.max(1, Number(meta.callCount ?? suggestions.callCount ?? 1));
      const creditHint = lang('agent.suggestions.creditHint', 'This preview used %1$s AI call(s). Regenerating will use credits again.')
        .replace('%1$s', String(callCount));

      if (!meta.selections || typeof meta.selections !== 'object') {
        meta.selections = {};
        fields.forEach((field) => {
          const key = String(field.key ?? '');
          if (key !== '') {
            meta.selections[key] = 0;
          }
        });
      }
      if (!meta.edits || typeof meta.edits !== 'object') {
        meta.edits = {};
      }

      const safeFieldCount = fields.filter((field) => {
        const key = String(field.key ?? '');
        const table = String(suggestions.target?.table ?? '');
        return isSuggestionFieldSafe(table, key);
      }).length;

      const fieldRows = fields.map((field) => {
        const key = String(field.key ?? '');
        const label = String(field.label ?? key);
        const selectedIndex = Number(meta.selections[key] ?? 0);
        const editValue = Object.prototype.hasOwnProperty.call(meta.edits, key)
          ? String(meta.edits[key] ?? '')
          : null;
        const toolName = String(meta.tool ?? suggestions.tool ?? '');
        const schemaField = key === 'schemaContent' || toolName === 't3ai_apply_schema_markup';
        const textClass = schemaField
          ? 'nst3af-agent-suggestions__option-text nst3af-agent-suggestions__option-text--schema'
          : 'nst3af-agent-suggestions__option-text';
        const current = formatSuggestionFieldText(toolName, key, String(field.current ?? ''));
        const variantOptions = variants.map((variant, index) => {
          const values = variant?.values && typeof variant.values === 'object' ? variant.values : {};
          const text = formatSuggestionFieldText(toolName, key, String(values[key] ?? ''));
          const variantLabel = String(variant.label ?? `Variant ${index + 1}`);
          const checked = selectedIndex === index && editValue === null ? ' checked' : '';
          return `<label class="nst3af-agent-suggestions__option">
            <input type="radio" name="nst3af-sug-${messageIndex}-${escapeHtml(key)}" value="${index}" data-nst3af-agent-suggestions-select="1" data-message-index="${messageIndex}" data-field-key="${escapeHtml(key)}" data-variant-index="${index}"${checked}>
            <span class="nst3af-agent-suggestions__option-label">${escapeHtml(variantLabel)}</span>
            <span class="${textClass}">${escapeHtml(text)}</span>
          </label>`;
        }).join('');

        const editChecked = editValue !== null ? ' checked' : '';
        const editBox = `<label class="nst3af-agent-suggestions__option nst3af-agent-suggestions__option--edit">
          <input type="radio" name="nst3af-sug-${messageIndex}-${escapeHtml(key)}" value="edit" data-nst3af-agent-suggestions-edit-toggle="1" data-message-index="${messageIndex}" data-field-key="${escapeHtml(key)}"${editChecked}>
          <span class="nst3af-agent-suggestions__option-label">${escapeHtml(lang('agent.suggestions.custom', 'Custom'))}</span>
          <textarea class="form-control form-control-sm" rows="2" data-nst3af-agent-suggestions-edit="1" data-message-index="${messageIndex}" data-field-key="${escapeHtml(key)}" placeholder="${escapeHtml(lang('agent.suggestions.editPlaceholder', 'Edit before applying…'))}">${escapeHtml(editValue ?? '')}</textarea>
        </label>`;

        return `<div class="nst3af-agent-suggestions__field" data-field-key="${escapeHtml(key)}">
          <div class="nst3af-agent-suggestions__field-head">
            <strong>${escapeHtml(label)}</strong>
            <span class="nst3af-agent-suggestions__current${schemaField ? ' nst3af-agent-suggestions__option-text--schema' : ''}">${escapeHtml(lang('agent.suggestions.current', 'Current'))}: ${escapeHtml(current || '—')}</span>
          </div>
          <div class="nst3af-agent-suggestions__options">${variantOptions}${editBox}</div>
        </div>`;
      }).join('');

      const applyingClass = meta.applying === true ? ' nst3af-agent-suggestions--running' : '';
      const safeBtn = safeFieldCount > 0
        ? `<button type="button" class="btn btn-default btn-sm" data-nst3af-agent-suggestions-apply-safe="1" data-message-index="${messageIndex}" data-draft-id="${escapeHtml(draftId)}">${escapeHtml(lang('agent.draft.applySafe', 'Apply safe fields'))}</button>`
        : '';

      return `<div class="nst3af-agent-msg nst3af-agent-msg--assistant">
        <div class="nst3af-agent-msg__who">AI Agent</div>
        <div class="nst3af-agent-suggestions${applyingClass}" data-nst3af-agent-suggestions="1" data-draft-id="${escapeHtml(draftId)}" data-message-index="${messageIndex}">
          <div class="nst3af-agent-suggestions__header">
            <div class="nst3af-agent-suggestions__title">${escapeHtml(lang('agent.suggestions.title', 'Suggestions'))}: ${escapeHtml(toolLabel)}</div>
          </div>
          <p class="nst3af-agent-suggestions__lead">${escapeHtml(String(message.content ?? ''))}</p>
          ${renderImagePreviews(meta.previews)}
          <p class="nst3af-agent-suggestions__credits" role="note">${escapeHtml(creditHint)}</p>
          <div class="nst3af-agent-suggestions__fields">${fieldRows}</div>
          <div class="nst3af-agent-suggestions__actions">
            <button type="button" class="btn btn-primary btn-sm" data-nst3af-agent-suggestions-apply="1" data-message-index="${messageIndex}" data-draft-id="${escapeHtml(draftId)}">${escapeHtml(lang('agent.suggestions.apply', 'Apply selected'))}</button>
            ${safeBtn}
            <button type="button" class="btn btn-default btn-sm" data-nst3af-agent-suggestions-discard="1" data-message-index="${messageIndex}" data-draft-id="${escapeHtml(draftId)}">${escapeHtml(lang('agent.draft.discard', 'Discard'))}</button>
          </div>
        </div>
      </div>`;
    },

  /**
     * A specific card title ("Rename QA Mounted") instead of the generic tool name
     * ("Change a record") when the card changes one existing record.
     *
     * @param {object} draft
     * @returns {string}
     */
    draftCardTitle(draft) {
      const fallback = resolveToolDisplayLabel(draft);
      const fields = Array.isArray(draft.fields) ? draft.fields : [];
      if (draft.kind === 'tool_confirmation' || fields.length === 0) {
        return fallback;
      }
      const first = fields[0];
      const action = String(draft.action ?? '');
      if (action === 'create' || action === 'delete' || action === 'move') {
        const typeLabel = String(first.tableLabel ?? '').trim();
        if (action === 'create') {
          const nameField = fields.find((f) => ['title', 'header', 'name', 'username', 'slug'].includes(String(f.field ?? '')) && String(f.proposed ?? '').trim() !== '');
          const created = typeLabel === '' ? '' : (nameField ? `${typeLabel} ${lang('agent.quote.wrap', '“%1$s”', [String(nameField.proposed).trim()])}` : typeLabel);
          if (created !== '') {
            return lang('agent.draft.titleCreate', 'Create %1$s', [created]);
          }
        } else {
          const recordLabel = String(first.recordLabel ?? '').trim();
          if (recordLabel !== '' && Number(first.uid ?? 0) > 0) {
            return action === 'delete'
              ? lang('agent.draft.titleDelete', 'Delete %1$s', [recordLabel])
              : lang('agent.draft.titleMove', 'Move %1$s', [recordLabel]);
          }
        }
      }
      const sameRecord = fields.every((f) => f.table === first.table && Number(f.uid ?? 0) === Number(first.uid ?? 0));
      const recordLabel = String(first.recordLabel ?? '').trim();
      const renameField = fields.length === 1 && String(first.field ?? '') === '_rename';
      if (!sameRecord || recordLabel === '' || (Number(first.uid ?? 0) <= 0 && !renameField)) {
        return fallback;
      }
      const renameOnly = fields.length === 1 && ['title', 'header', 'name', '_rename'].includes(String(first.field ?? ''));
      return renameOnly
        ? lang('agent.draft.titleRename', 'Rename %1$s', [recordLabel])
        : lang('agent.draft.titleChange', 'Change %1$s', [recordLabel]);
    },

  /**
     * Reload what the editor is looking at (and the page tree) after the agent changed or restored
     * something, so the page behind the panel shows the new state.
     *
     * Child modules may claim the content refresh (cancelable `nst3af:agent:applied`) so they can
     * finish an async rescan before reloading the iframe — ContentContainer.refresh() would abort
     * that request. Page tree always refreshes; content refresh is the default when nobody claims.
     */
    refreshBackendContent() {
      try {
        const top = window.top;
        const pageId = Number(this.context?.pageId ?? 0);
        const applied = new CustomEvent('nst3af:agent:applied', {
          cancelable: true,
          detail: {
            pageId: pageId > 0 ? pageId : 0,
            languageId: Number(this.context?.languageId ?? 0),
          },
        });
        const claimed = top?.document != null && !top.document.dispatchEvent(applied);
        top?.document?.dispatchEvent(new CustomEvent('typo3:pagetree:refresh'));
        if (!claimed) {
          top?.TYPO3?.Backend?.ContentContainer?.refresh?.();
        }
      } catch {
        // Cross-origin or no backend shell: nothing to refresh.
      }
    },

  /**
     * A proposal from an earlier session or too long ago: the server no longer holds it, so Apply would
     * only fail. Say so instead of offering buttons that do nothing.
     *
     * @returns {string}
     */
    renderExpiredDraft() {
      return `<div class="nst3af-agent-msg nst3af-agent-msg--assistant"><div class="nst3af-agent-msg__who">AI Agent</div><div class="nst3af-agent-msg__body">${escapeHtml(lang('agent.draft.expired', 'This proposal is out of date and was not applied. Ask again to get a fresh one.'))}</div></div>`;
    },

  /**
     * Apply failed for a reason another click cannot change (bad URL, unknown host): no Apply button.
     *
     * @param {object} draft
     * @returns {string}
     */
    renderFailedDraft(draft) {
      const reason = String(draft.failureMessage ?? '').trim() || lang('agent.error.applyFailed', 'Apply failed');
      const hint = lang('agent.draft.failedFinal', 'Trying again would fail the same way, so this step is not offered again. Ask with a different address or file.');
      return `<div class="nst3af-agent-msg nst3af-agent-msg--assistant" role="alert"><div class="nst3af-agent-msg__who">AI Agent</div><div class="nst3af-agent-msg__body">${escapeHtml(reason)}<br>${escapeHtml(hint)}</div></div>`;
    },

  /**
     * @param {object} message
     * @param {number} messageIndex
     * @returns {string}
     */
    renderInlineDraftMessage(message, messageIndex) {
      const draft = message.meta?.draft ?? {};
      if (draft.kind === 'tool_confirmation') {
        return this.renderToolConfirmationDraft(message, messageIndex, draft);
      }

      const severity = String(draft.severity ?? 'write');
      const isDestructive = severity === 'destructive';
      const armed = draft.destructiveArmed === true;
      const applied = draft.applied === true;
      const discarded = draft.discarded === true;
      const fields = Array.isArray(draft.fields) ? draft.fields : [];
      const keptCount = fields.filter((f) => f.kept !== false).length;

      if (discarded) {
        return `<div class="nst3af-agent-msg nst3af-agent-msg--assistant"><div class="nst3af-agent-msg__who">AI Agent</div><div class="nst3af-agent-msg__body">${escapeHtml(lang('agent.draft.discarded', 'Draft discarded. Nothing was written.'))}</div></div>`;
      }

      if (draft.expired === true && !applied) {
        return this.renderExpiredDraft();
      }

      if (draft.failed === true && !applied) {
        return this.renderFailedDraft(draft);
      }

      if (applied) {
        // The "Changes applied" card right below says the same.
        const next = this.messages[messageIndex + 1];
        if (next?.meta?.type === 'readback_result') {
          return '';
        }
        const appliedLabel = lang('agent.draft.applied', 'Saved %1$s of %2$s changes.')
          .replace('%1$s', String(keptCount))
          .replace('%2$s', String(fields.length));
        return `<div class="nst3af-agent-msg nst3af-agent-msg--assistant"><div class="nst3af-agent-msg__who">AI Agent</div><div class="nst3af-agent-msg__body">${escapeHtml(appliedLabel)}</div></div>`;
      }

      if (draft.applying === true) {
        const toolLabel = resolveToolDisplayLabel(draft);
        const severity = String(draft.severity ?? 'write');

        return renderWorkTraceHtml({
          working: true,
          toolName: toolLabel,
          summary: lang('agent.draft.proposed', 'Review this change before anything is written.'),
          open: true,
        }) + `<span class="visually-hidden">${escapeHtml(severity)}</span>`;
      }

      const rows = fields.map((field) => {
        const kept = field.kept !== false;
        const dropClass = kept ? '' : ' nst3af-agent-draft__fld--dropped';
        const recordLabel = String(field.recordLabel ?? '') || `${field.table ?? ''}:${Number(field.uid ?? 0)}`;
        const label = `${escapeHtml(recordLabel)} · <strong>${escapeHtml(String(field.fieldLabel ?? '') || String(field.field ?? ''))}</strong>`;
        const keepLabel = kept
          ? '<typo3-backend-icon identifier="actions-check" size="small"></typo3-backend-icon>'
          : '<typo3-backend-icon identifier="actions-close" size="small"></typo3-backend-icon>';
        const keepTitle = kept ? lang('agent.draft.drop', 'Leave out') : lang('agent.draft.keep', 'Include');
        return `<div class="nst3af-agent-draft__fld${dropClass}" data-field-key="${escapeHtml(String(field.key ?? ''))}">
          <div class="nst3af-agent-draft__fld-label">${label}</div>
          <div class="nst3af-agent-draft__fld-current">${escapeHtml(String(field.current ?? ''))}</div>
          <div class="nst3af-agent-draft__fld-proposed">${escapeHtml(String(field.proposed ?? ''))}</div>
          <div class="nst3af-agent-draft__mini">
            <button type="button" class="btn btn-default btn-sm" data-nst3af-agent-draft-toggle="1" data-message-index="${messageIndex}" data-field-key="${escapeHtml(String(field.key ?? ''))}" aria-pressed="${kept ? 'true' : 'false'}" title="${escapeHtml(keepTitle)}">${keepLabel}</button>
          </div>
        </div>`;
      }).join('');

      const applyLabel = isDestructive
        ? (armed ? lang('agent.draft.confirmSecond', 'Apply (2 of 2)') : lang('agent.draft.confirmFirst', 'Confirm (1 of 2)'))
        : lang('agent.draft.execute', 'Apply');
      // Every change was left out: Apply would only fail, so it is disabled with a hint.
      const nothingKept = fields.length > 0 && keptCount === 0;
      const blankProposed = keptFieldsLackProposedValue(draft);
      const safeFieldCount = Number(draft.safeFieldCount ?? fields.filter((field) => field.safe === true).length);
      const safeApplyBtn = safeFieldCount > 0 && !isDestructive
        ? `<button type="button" class="btn btn-default btn-sm" data-nst3af-agent-draft-apply-safe="1" data-message-index="${messageIndex}" data-draft-id="${escapeHtml(String(draft.draftId ?? ''))}">${escapeHtml(lang('agent.draft.applySafe', 'Apply safe fields'))}</button>`
        : '';

      const severityClass = isDestructive ? ' nst3af-agent-draft--destructive' : ' nst3af-agent-draft--write';
      const armedClass = armed ? ' nst3af-agent-draft--armed' : '';

      return `<div class="nst3af-agent-msg nst3af-agent-msg--assistant">
        <div class="nst3af-agent-msg__who">AI Agent</div>
        <div class="nst3af-agent-draft${severityClass}${armedClass}" data-nst3af-agent-draft="1" data-draft-id="${escapeHtml(String(draft.draftId ?? ''))}" data-message-index="${messageIndex}" data-severity="${escapeHtml(severity)}">
          <div class="nst3af-agent-draft__header">
            <span class="nst3af-agent-sev-dot nst3af-agent-sev-dot--${escapeHtml(severity)}" aria-hidden="true"></span>
            <span class="nst3af-agent-draft__title">${escapeHtml(this.draftCardTitle(draft))}</span>
            <span class="nst3af-agent-draft__badge">${escapeHtml(lang('agent.draft.previewBadge', 'Preview'))}</span>
          </div>
          <p class="nst3af-agent-draft__lead">${renderMessageBody(String(message.content ?? ''))}</p>
          ${String(draft.location ?? '').trim() !== '' ? `<p class="nst3af-agent-draft__location">${escapeHtml(String(draft.location))}</p>` : ''}
          ${renderImagePreviews(message.meta?.previews)}
          <div class="nst3af-agent-draft__cols" aria-hidden="true"><span></span><span>${escapeHtml(lang('agent.draft.colCurrent', 'Now'))}</span><span>${escapeHtml(lang('agent.draft.colProposed', 'New'))}</span><span></span></div>
          <div class="nst3af-agent-draft__fields">${rows}</div>
          ${this.renderDraftTarget(isDestructive)}
          ${String(draft.notice ?? '').trim() !== '' ? `<p class="nst3af-agent-draft__hint" role="status">${escapeHtml(String(draft.notice).trim())}</p>` : ''}
          ${nothingKept ? `<p class="nst3af-agent-draft__hint" role="status">${escapeHtml(lang('agent.draft.nothingKept', 'Nothing is selected. Include at least one change or cancel.'))}</p>` : ''}
          ${!nothingKept && blankProposed ? `<p class="nst3af-agent-draft__hint" role="status">${escapeHtml(lang('agent.draft.blankProposed', 'A change has no new value. Leave it out or cancel.'))}</p>` : ''}
          <div class="nst3af-agent-draft__actions">
            <button type="button" class="btn btn-primary btn-sm" data-nst3af-agent-draft-apply="1" data-message-index="${messageIndex}" data-draft-id="${escapeHtml(String(draft.draftId ?? ''))}"${nothingKept || blankProposed ? ' disabled' : ''}>${escapeHtml(applyLabel)}</button>
            ${safeApplyBtn}
            <button type="button" class="btn btn-default btn-sm" data-nst3af-agent-draft-discard="1" data-message-index="${messageIndex}" data-draft-id="${escapeHtml(String(draft.draftId ?? ''))}">${escapeHtml(lang('agent.draft.decline', 'Cancel'))}</button>
          </div>
        </div>
      </div>`;
    },

  /**
     * @param {object} message
     * @param {number} messageIndex
     * @param {object} draft
     * @returns {string}
     */
    renderToolConfirmationDraft(message, messageIndex, draft) {
      const severity = String(draft.severity ?? 'write');
      const isDestructive = severity === 'destructive';
      const armed = draft.destructiveArmed === true;
      const applied = draft.applied === true;
      const discarded = draft.discarded === true;
      const displayLabel = resolveToolDisplayLabel(draft);
      const summary = String(draft.summary ?? message.content ?? '');
      const lead = String(message.content ?? '').trim();
      const leadHtml = lead !== '' && lead !== summary
        ? `<div class="nst3af-agent-msg__body">${renderMessageBody(lead)}</div>`
        : '';
      const args = Array.isArray(draft.arguments) ? draft.arguments : [];

      const argRows = args.map((entry) => {
        const key = escapeHtml(String(entry.label ?? '') || humanizeKey(String(entry.key ?? '')));
        const value = escapeHtml(String(entry.value ?? ''));
        return `<div class="nst3af-agent-tool-confirm__arg"><dt>${key}</dt><dd>${value}</dd></div>`;
      }).join('');

      const argsBlock = argRows !== ''
        ? `<div class="nst3af-agent-tool-confirm__args"><div class="nst3af-agent-tool-confirm__args-title">${escapeHtml(lang('agent.draft.toolArguments', 'Parameters'))}</div>${argRows}</div>`
        : '';

      if (discarded) {
        return `<div class="nst3af-agent-msg nst3af-agent-msg--assistant"><div class="nst3af-agent-msg__who">AI Agent</div><div class="nst3af-agent-msg__body">${escapeHtml(lang('agent.draft.discarded', 'Draft discarded. Nothing was written.'))}</div></div>`;
      }

      if (draft.expired === true && !applied) {
        return this.renderExpiredDraft();
      }

      if (draft.failed === true && !applied) {
        return this.renderFailedDraft(draft);
      }

      if (applied) {
        return '';
      }

      if (draft.applying === true) {
        return renderWorkTraceHtml({
          working: true,
          toolName: displayLabel,
          summary,
          args,
          open: true,
        });
      }

      const applyLabel = isDestructive
        ? (armed ? lang('agent.draft.confirmSecond', 'Apply (2 of 2)') : lang('agent.draft.confirmFirst', 'Confirm (1 of 2)'))
        : lang('agent.draft.execute', 'Apply');

      const severityClass = isDestructive ? ' nst3af-agent-draft--destructive' : ' nst3af-agent-draft--write';
      const armedClass = armed ? ' nst3af-agent-draft--armed' : '';

      return `<div class="nst3af-agent-msg nst3af-agent-msg--assistant">
        <div class="nst3af-agent-msg__who">AI Agent</div>
        ${leadHtml}
        <div class="nst3af-agent-draft nst3af-agent-tool-confirm${severityClass}${armedClass}" data-nst3af-agent-draft="1" data-draft-id="${escapeHtml(String(draft.draftId ?? ''))}" data-message-index="${messageIndex}" data-severity="${escapeHtml(severity)}">
          <div class="nst3af-agent-draft__header">
            <span class="nst3af-agent-sev-dot nst3af-agent-sev-dot--${escapeHtml(severity)}" aria-hidden="true"></span>
            <span class="nst3af-agent-draft__title">${escapeHtml(displayLabel)}</span>
            <span class="nst3af-agent-draft__badge">${escapeHtml(lang('agent.draft.previewBadge', 'Preview'))}</span>
          </div>
          <p class="nst3af-agent-tool-confirm__summary">${escapeHtml(summary)}</p>
          ${renderImagePreviews(message.meta?.previews)}
          ${argsBlock}
          ${this.renderDraftTarget(isDestructive, !draftKeepsUndo(draft))}
          <div class="nst3af-agent-draft__actions">
            <button type="button" class="btn btn-primary btn-sm" data-nst3af-agent-draft-apply="1" data-message-index="${messageIndex}" data-draft-id="${escapeHtml(String(draft.draftId ?? ''))}">${escapeHtml(applyLabel)}</button>
            <button type="button" class="btn btn-default btn-sm" data-nst3af-agent-draft-discard="1" data-message-index="${messageIndex}" data-draft-id="${escapeHtml(String(draft.draftId ?? ''))}">${escapeHtml(lang('agent.draft.decline', 'Cancel'))}</button>
          </div>
        </div>
      </div>`;
    },

  /**
     * @param {object} message
     * @returns {string}
     */
    renderReadbackMessage(message) {
      const meta = message.meta ?? {};
      const readback = Array.isArray(meta.readback) ? meta.readback : [];
      const rows = readback.map((entry) => {
        const values = entry.values ?? {};
        const fieldLabels = entry.fieldLabels ?? {};
        const cells = Object.entries(values).map(([key, value]) => (
          `<tr><td>${escapeHtml(String(fieldLabels[key] ?? key))}</td><td>${escapeHtml(String(value ?? ''))}</td></tr>`
        )).join('');
        const recordLabel = String(entry.recordLabel ?? '') || `${entry.table ?? ''}:${Number(entry.uid ?? 0)}`;
        return `<div class="nst3af-agent-readback__record"><strong>${escapeHtml(recordLabel)}</strong><table>${cells}</table></div>`;
      }).join('');

      const undone = meta.undone === true;
      const undoBtn = undone
        ? `<span class="nst3af-agent-applied__undone">${escapeHtml(lang('agent.draft.undoneLabel', 'Undone'))}</span>`
        : (meta.changeId && meta.undoable !== false
          ? `<button type="button" class="btn btn-default btn-sm" data-nst3af-agent-undo="1" data-change-id="${escapeHtml(String(meta.changeId))}">${escapeHtml(lang('agent.draft.undo', 'Undo'))}</button>`
          : '');

      const handoffHtml = meta.schedulerHandoff
        ? this.renderHandoffCard(meta.schedulerHandoff)
        : '';

      return `<div class="nst3af-agent-msg nst3af-agent-msg--assistant">
        <div class="nst3af-agent-msg__who">AI Agent</div>
        <div class="nst3af-agent-applied">
          <details class="nst3af-agent-applied__details">
            <summary class="nst3af-agent-applied__title"><typo3-backend-icon identifier="actions-check" size="small" aria-hidden="true"></typo3-backend-icon> ${escapeHtml(undone ? lang('agent.draft.undoneLabel', 'Undone') : lang('agent.applied.title', 'Changes applied'))}<span class="nst3af-agent-applied__summary">${escapeHtml(String(message.content ?? ''))}</span></summary>
            ${rows}
            ${handoffHtml}
          </details>
          <div class="nst3af-agent-applied__actions">
            ${undone ? '' : this.renderResultLinks(meta.links)}
            ${undoBtn}
          </div>
        </div>
      </div>`;
    },

  /**
     * @param {Element|null} button
     */
    toggleDraftField(button) {
      if (!(button instanceof HTMLButtonElement)) {
        return;
      }
      const messageIndex = Number.parseInt(button.dataset.messageIndex ?? '-1', 10);
      const fieldKey = button.dataset.fieldKey ?? '';
      const message = this.messages[messageIndex];
      if (!message?.meta?.draft?.fields || fieldKey === '') {
        return;
      }

      message.meta.draft.fields = message.meta.draft.fields.map((field) => (
        field.key === fieldKey ? { ...field, kept: field.kept === false } : field
      ));
      this.renderStream();
    },

  /**
     * @param {Element|null} button
     * @param {'all'|'safe'} [applyMode]
     */
    async applyDraft(button, applyMode = 'all') {
      if (!(button instanceof HTMLButtonElement) || this.isRunning) {
        return;
      }

      const messageIndex = Number.parseInt(button.dataset.messageIndex ?? '-1', 10);
      const draftId = button.dataset.draftId ?? '';
      const message = this.messages[messageIndex];
      const draft = message?.meta?.draft;
      if (!draft || draftId === '') {
        return;
      }

      const severity = String(draft.severity ?? 'write');
      const isDestructive = severity === 'destructive';
      const armed = draft.destructiveArmed === true;

      if (isDestructive && !armed) {
        const url = ajaxUrl('nst3af_agent_confirm_destructive');
        if (url === '') {
          return;
        }
        this.isRunning = true;
        try {
          const payload = await new AjaxRequest(url).post({ draftId, sessionUuid: this.activeSessionUuid() }).then((r) => r.resolve());
          if (!payload?.ok) {
            throw new Error(payload?.message ?? lang('agent.error.confirmFailed', 'Confirm failed'));
          }
          draft.destructiveArmed = true;
          this.renderStream();
        } catch (error) {
          const text = await errorText(error);
          this.messages.push({ role: 'assistant', content: text, meta: { type: 'error' } });
          this.renderStream();
        } finally {
          this.isRunning = false;
          this.renderStream();
        }
        return;
      }

      const keptFieldKeys = draft.kind === 'tool_confirmation'
        ? []
        : (Array.isArray(draft.fields) ? draft.fields : [])
          .filter((field) => field.kept !== false)
          .map((field) => String(field.key ?? ''));
      const safeKeptFieldKeys = applyMode === 'safe'
        ? keptFieldKeys.filter((key) => {
          const field = (Array.isArray(draft.fields) ? draft.fields : []).find((entry) => String(entry.key ?? '') === key);
          return field?.safe === true;
        })
        : keptFieldKeys;

      if (draft.kind !== 'tool_confirmation' && (safeKeptFieldKeys.length === 0 || keptFieldsLackProposedValue(draft, safeKeptFieldKeys))) {
        this.announce(lang('agent.draft.nothingKept', 'Nothing is selected. Include at least one change or cancel.'));
        return;
      }

      const url = ajaxUrl('nst3af_agent_apply_draft');
      if (url === '') {
        return;
      }

      this.isRunning = true;
      draft.applying = true;
      draft.applyStartedAt = Date.now();
      this.renderStream();
      this.startWorkTraceTimer();
      this.announce(lang('agent.work.working', 'Working…'));
      try {
        const payload = await new AjaxRequest(url).post({
          draftId,
          sessionUuid: this.activeSessionUuid(),
          keptFieldKeys: safeKeptFieldKeys,
          applyMode,
          workspaceId: Number(this.context?.workspaceId ?? 0),
          correlationId: message.meta?.correlationId ?? '',
        }).then((r) => r.resolve());
        if (!payload?.ok) {
          throw new Error(payload?.message ?? lang('agent.error.applyFailed', 'Apply failed'));
        }

        draft.applied = true;
        draft.applying = false;
        const result = payload.result ?? {};

        if (draft.kind === 'tool_confirmation') {
          const presented = result.presentation ?? {};
          const workDurationMs = Date.now() - Number(draft.applyStartedAt ?? Date.now());
          message.content = messageContent(presented.content, messageContent(payload.message, lang('agent.draft.toolApplied', 'Tool ran successfully.')));
          message.meta = {
            type: 'tool_result',
            tool: String(result.tool ?? draft.tool ?? ''),
            toolCallLabel: resolveToolDisplayLabel({ ...draft, tool: String(result.tool ?? draft.tool ?? '') }),
            success: presented.success !== false,
            severity: String(draft.severity ?? 'write'),
            severityLabel: 'Write',
            facts: Array.isArray(presented.facts) ? presented.facts : [],
            details: presented.details ?? null,
            previews: Array.isArray(presented.previews) ? presented.previews : [],
            autoRan: false,
            correlationId: result.correlationId ?? message.meta?.correlationId ?? '',
            changeId: result.changeId ?? '',
            undoable: result.undoable === true,
            schedulerHandoff: payload.schedulerHandoff ?? null,
            fromDraftApply: true,
            workDurationMs,
            workSummary: String(draft.summary ?? ''),
            workArguments: Array.isArray(draft.arguments) ? draft.arguments : [],
            links: Array.isArray(payload.links) ? payload.links : [],
            fromRunner: message.meta?.fromRunner === true,
          };
          // Slash / skipped follow-up: surface the provider note outside the collapsed step.
          // Natural Apply queues a continuation — that reply owns the notice once (avoid a double bubble).
          // Only details.notice / "cannot create images" — never payload.message (that is the generic Apply text).
          const details = presented.details && typeof presented.details === 'object' ? presented.details : {};
          const notice = String(details.notice ?? '').trim();
          const contentText = String(presented.content ?? '');
          const visibleNotice = notice !== ''
            ? notice
            : (contentText.includes('cannot create images') ? contentText.trim() : '');
          const appliedTool = String(result.tool || draft.tool || message.meta?.tool || '');
          const planSteps = typeof this.currentPlan === 'function' ? this.currentPlan() : [];
          const skipsFollowUp = draftApplySkipsFollowUp(appliedTool, message.content, planSteps);
          const willContinue = !skipsFollowUp
            && this.continueAfterConfirm
            && message.meta?.fromRunner === true;
          if (visibleNotice !== '' && !willContinue) {
            this.messages.push({
              role: 'assistant',
              content: visibleNotice,
              meta: { type: 'info' },
            });
          }
          this.renderStream();
          this.refreshBackendContent();
          if (!skipsFollowUp) {
            this.queueContinuation(message, 'applied', String(message.content ?? ''));
          }
        } else {
          const appliedCount = String(result.appliedCount ?? 0);
          const totalCount = String(result.totalCount ?? 0);
          this.messages.push({
            role: 'assistant',
            content: messageContent(
              payload.message,
              lang('agent.draft.applied', 'Saved %1$s of %2$s changes.', [appliedCount, totalCount]),
            ),
            meta: {
              type: 'readback_result',
              readback: result.readback ?? [],
              changeId: result.changeId ?? '',
              undoable: result.undoable !== false,
              correlationId: result.correlationId ?? '',
              schedulerHandoff: payload.schedulerHandoff ?? null,
              links: Array.isArray(payload.links) ? payload.links : [],
            },
          });
          this.renderStream();
          this.refreshBackendContent();
          const appliedTool = String(result.tool || draft.tool || message.meta?.tool || '');
          const planSteps = typeof this.currentPlan === 'function' ? this.currentPlan() : [];
          if (!draftApplySkipsFollowUp(appliedTool, String(payload.message ?? ''), planSteps)) {
            this.queueContinuation(message, 'applied', String(payload.message ?? ''));
          }
        }
      } catch (error) {
        draft.applying = false;
        const { text, retryable } = await errorDetails(error);
        const failedTool = String(draft.tool ?? message.meta?.tool ?? '');
        if (retryable) {
          const failedMeta = { type: 'error', success: false };
          if (failedTool !== '') {
            failedMeta.tool = failedTool;
          }
          this.messages.push({ role: 'assistant', content: text, meta: failedMeta });
        } else {
          draft.failed = true;
          draft.failureMessage = text;
          if (failedTool !== '') {
            message.meta.tool = failedTool;
          }
          message.meta.success = false;
          this.announce(text);
        }
        this.renderStream();
      } finally {
        this.clearWorkTraceTimer();
        this.isRunning = false;
        this.showProgress(false);
        if (this.stream) {
          this.stream.removeAttribute('aria-busy');
        }
        this.renderStream();
      }
      await this.flushContinuation();
    },

  /**
     * "never mind" discards every open card without starting another turn.
     */
    discardOpenDraftsQuietly(draftId = '') {
      const targetId = String(draftId ?? '');
      if (targetId === '') {
        return;
      }
      for (const message of this.messages) {
        const draft = message?.meta?.draft;
        const id = String(draft?.draftId ?? '');
        if (message?.meta?.type !== 'inline_draft' || !draft || id !== targetId || draft.applied === true || draft.discarded === true || draft.failed === true) {
          continue;
        }
        draft.discarded = true;
      }
    },

  /**
     * @param {Element|null} button
     */
    async discardDraft(button) {
      if (!(button instanceof HTMLButtonElement) || this.isRunning) {
        return;
      }

      const messageIndex = Number.parseInt(button.dataset.messageIndex ?? '-1', 10);
      const draftId = button.dataset.draftId ?? '';
      const message = this.messages[messageIndex];
      if (!message?.meta?.draft || draftId === '') {
        return;
      }

      const url = ajaxUrl('nst3af_agent_discard_draft');
      if (url !== '') {
        await new AjaxRequest(url).post({ draftId, sessionUuid: this.activeSessionUuid() });
      }

      message.meta.draft.discarded = true;
      const declinedLabel = resolveToolDisplayLabel(message.meta.draft);
      message.content = lang('agent.draft.discarded', 'Draft discarded. Nothing was written.');
      this.renderStream();
      this.queueContinuation(message, 'declined', '', declinedLabel);
      await this.flushContinuation();
    },

  /**
     * @param {Element|null} input
     */
    selectSuggestionVariant(input) {
      if (!(input instanceof HTMLInputElement)) {
        return;
      }
      const messageIndex = Number.parseInt(input.dataset.messageIndex ?? '-1', 10);
      const fieldKey = input.dataset.fieldKey ?? '';
      const variantIndex = Number.parseInt(input.dataset.variantIndex ?? '0', 10);
      const message = this.messages[messageIndex];
      if (!message?.meta || fieldKey === '') {
        return;
      }
      message.meta.selections = { ...(message.meta.selections ?? {}), [fieldKey]: variantIndex };
      if (message.meta.edits && Object.prototype.hasOwnProperty.call(message.meta.edits, fieldKey)) {
        delete message.meta.edits[fieldKey];
      }
    },

  /**
     * @param {Element|null} input
     */
    enableSuggestionEdit(input) {
      if (!(input instanceof HTMLInputElement)) {
        return;
      }
      const messageIndex = Number.parseInt(input.dataset.messageIndex ?? '-1', 10);
      const fieldKey = input.dataset.fieldKey ?? '';
      const message = this.messages[messageIndex];
      if (!message?.meta || fieldKey === '') {
        return;
      }
      const textarea = this.stream?.querySelector(
        `textarea[data-nst3af-agent-suggestions-edit][data-message-index="${messageIndex}"][data-field-key="${CSS.escape(fieldKey)}"]`,
      );
      let current = textarea instanceof HTMLTextAreaElement ? textarea.value : '';
      // Page-structure Custom starts empty: seed it with the draft outline so Apply is not an empty edit.
      if (current === '') {
        const suggestions = message.meta.suggestions && typeof message.meta.suggestions === 'object'
          ? message.meta.suggestions
          : {};
        const tool = String(message.meta.tool ?? suggestions.tool ?? '');
        const variants = Array.isArray(suggestions.variants) ? suggestions.variants : [];
        const values = variants[0]?.values && typeof variants[0].values === 'object' ? variants[0].values : {};
        const raw = String(values[fieldKey] ?? '');
        // The card shows the article; Custom still edits the JSON Apply needs.
        const articlePayload = fieldKey === 'payload' && [
          't3ai_create_blog_simple',
          't3ai_create_blog_advanced',
          't3ai_create_page_simple',
          't3ai_create_page_advanced',
        ].includes(tool);
        current = articlePayload ? raw : formatSuggestionFieldText(tool, fieldKey, raw);
        if (textarea instanceof HTMLTextAreaElement && current !== '') {
          textarea.value = current;
        }
      }
      message.meta.edits = { ...(message.meta.edits ?? {}), [fieldKey]: current };
    },

  /**
     * @param {Element|null} textarea
     */
    updateSuggestionEdit(textarea) {
      if (!(textarea instanceof HTMLTextAreaElement)) {
        return;
      }
      const messageIndex = Number.parseInt(textarea.dataset.messageIndex ?? '-1', 10);
      const fieldKey = textarea.dataset.fieldKey ?? '';
      const message = this.messages[messageIndex];
      if (!message?.meta || fieldKey === '') {
        return;
      }
      message.meta.edits = { ...(message.meta.edits ?? {}), [fieldKey]: textarea.value };
    },

  /**
     * @param {Element|null} button
     * @param {'all'|'safe'} [applyMode]
     */
    async applySuggestions(button, applyMode = 'all') {
      if (!(button instanceof HTMLButtonElement) || this.isRunning) {
        return;
      }

      const messageIndex = Number.parseInt(button.dataset.messageIndex ?? '-1', 10);
      const draftId = button.dataset.draftId ?? '';
      const message = this.messages[messageIndex];
      const meta = message?.meta;
      if (!meta || meta.type !== 'suggestions' || draftId === '') {
        return;
      }

      const suggestions = meta.suggestions && typeof meta.suggestions === 'object' ? meta.suggestions : {};
      const fields = Array.isArray(suggestions.fields) ? suggestions.fields : [];
      const table = String(suggestions.target?.table ?? '');
      const selections = {};
      const edits = {};
      let editedByEditor = false;

      fields.forEach((field) => {
        const key = String(field.key ?? '');
        if (key === '') {
          return;
        }
        if (applyMode === 'safe' && !isSuggestionFieldSafe(table, key)) {
          return;
        }
        if (meta.edits && Object.prototype.hasOwnProperty.call(meta.edits, key)) {
          edits[key] = String(meta.edits[key] ?? '');
          editedByEditor = true;
          return;
        }
        selections[key] = Number(meta.selections?.[key] ?? 0);
      });

      if (Object.keys(selections).length === 0 && Object.keys(edits).length === 0) {
        this.messages.push({
          role: 'assistant',
          content: lang('agent.draft.noSafeFields', 'No low-risk fields to apply.'),
          meta: { type: 'error' },
        });
        this.renderStream();
        return;
      }

      const url = ajaxUrl('nst3af_agent_apply_draft');
      if (url === '') {
        return;
      }

      this.isRunning = true;
      meta.applying = true;
      this.renderStream();
      this.announce(lang('agent.work.working', 'Working…'));
      try {
        const payload = await new AjaxRequest(url).post({
          draftId,
          sessionUuid: this.activeSessionUuid(),
          selections,
          edits,
          editedByEditor,
          applyMode,
          workspaceId: Number(this.context?.workspaceId ?? 0),
          correlationId: meta.correlationId ?? '',
        }).then((r) => r.resolve());
        if (!payload?.ok) {
          throw new Error(payload?.message ?? lang('agent.error.applyFailed', 'Apply failed'));
        }

        const result = payload.result ?? {};
        if (payload.unchanged === true) {
          meta.applying = false;
          this.messages.push({
            role: 'assistant',
            content: messageContent(
              payload.message,
              lang('agent.suggestions.unchanged', 'These texts are already on the page. Nothing was changed.'),
            ),
            meta: { type: 'info' },
          });
          this.renderStream();
          return;
        }
        meta.applied = true;
        meta.applying = false;
        meta.appliedCount = Number(result.appliedCount ?? Object.keys(selections).length + Object.keys(edits).length);
        meta.changeId = result.changeId ?? '';

        const appliedText = messageContent(
          payload.message,
          lang('agent.suggestions.applied', 'Applied %1$s suggestion field(s).', [String(meta.appliedCount)]),
        );
        this.messages.push({
          role: 'assistant',
          content: appliedText,
          meta: {
            type: 'readback_result',
            readback: result.readback ?? [],
            changeId: result.changeId ?? '',
            undoable: result.undoable !== false,
            correlationId: result.correlationId ?? meta.correlationId ?? '',
            schedulerHandoff: payload.schedulerHandoff ?? null,
            appliedValues: result.appliedValues ?? {},
            links: Array.isArray(payload.links) ? payload.links : [],
          },
        });
        this.renderStream();
        this.refreshBackendContent();
        this.queueContinuation(message, 'applied', String(appliedText ?? ''));
      } catch (error) {
        meta.applying = false;
        const text = await errorText(error);
        this.messages.push({ role: 'assistant', content: text, meta: { type: 'error' } });
        this.renderStream();
      } finally {
        this.isRunning = false;
        if (this.stream) {
          this.stream.removeAttribute('aria-busy');
        }
        this.renderStream();
      }
      await this.flushContinuation();
    },

  /**
     * @param {Element|null} button
     */
    async discardSuggestions(button) {
      if (!(button instanceof HTMLButtonElement) || this.isRunning) {
        return;
      }

      const messageIndex = Number.parseInt(button.dataset.messageIndex ?? '-1', 10);
      const draftId = button.dataset.draftId ?? '';
      const message = this.messages[messageIndex];
      if (!message?.meta || message.meta.type !== 'suggestions' || draftId === '') {
        return;
      }

      const url = ajaxUrl('nst3af_agent_discard_draft');
      if (url !== '') {
        await new AjaxRequest(url).post({ draftId, sessionUuid: this.activeSessionUuid() });
      }

      message.meta.discarded = true;
      const declinedSuggestionLabel = resolveToolDisplayLabel(message.meta);
      message.content = lang('agent.draft.discarded', 'Draft discarded. Nothing was written.');
      this.renderStream();
      this.queueContinuation(message, 'declined', '', declinedSuggestionLabel);
      await this.flushContinuation();
    },

  /**
     * @param {Element|null} button
     */
    async undoChange(button) {
      if (!(button instanceof HTMLButtonElement) || this.isRunning) {
        return;
      }

      const changeId = button.dataset.changeId ?? '';
      if (changeId === '') {
        return;
      }

      const url = ajaxUrl('nst3af_agent_undo_change');
      if (url === '') {
        return;
      }

      this.isRunning = true;
      try {
        const payload = await new AjaxRequest(url).post({ changeId, sessionUuid: this.activeSessionUuid(), context: this.context ?? {} }).then((r) => r.resolve());
        if (!payload?.ok) {
          throw new Error(payload?.message ?? lang('agent.error.undoFailed', 'Undo failed'));
        }
        this.markChangeUndone(changeId, payload.result?.reverted);
        if (payload.context && typeof payload.context === 'object') {
          this.context = payload.context;
          this.renderContext?.();
        }
        this.messages.push({
          role: 'assistant',
          content: messageContent(payload.message, lang('agent.draft.undone', 'Undone. Your previous version is back.')),
          meta: { type: 'info' },
        });
        this.renderStream();
        this.refreshBackendContent();
      } catch (error) {
        const text = await errorText(error);
        // Only a real undo marks the card as undone: "change not found" (404) or any other refusal
        // must not make the card claim something that did not happen.
        this.messages.push({ role: 'assistant', content: text, meta: { type: 'error' } });
        this.renderStream();
      } finally {
        this.isRunning = false;
        this.renderStream();
      }
    },

  /**
     * @param {string} changeId
     * @param {Array<object>} [reverted]
     */
    markChangeUndone(changeId, reverted = []) {
      const restored = Array.isArray(reverted) ? reverted.filter((entry) => entry?.reverted === 'restored') : [];
      for (const message of this.messages) {
        if (message?.meta?.changeId === changeId) {
          message.meta.undone = true;
          // The card shows the state the record is in now: the values before the change.
          for (const entry of Array.isArray(message.meta.readback) ? message.meta.readback : []) {
            for (const back of restored) {
              if (back.table === entry.table && Number(back.uid) === Number(entry.uid) && entry.values && back.field in entry.values) {
                entry.values[back.field] = back.previousValue ?? '';
              }
            }
          }
        }
      }
    },
};

/**
 * Glossary terms and added file references can be undone. Other tool cards cannot.
 *
 * @param {object} draft
 * @returns {boolean}
 */
function draftKeepsUndo(draft) {
  const tool = String(draft.tool ?? '');
  return tool === 't3ai_glossary_save' || tool === 'file_reference_add';
}

/**
 * Same create offered twice (follow-up before Execute) shares this fingerprint.
 *
 * @param {object} draft
 * @returns {string}
 */
function createDraftFingerprint(draft) {
  const fields = (Array.isArray(draft.fields) ? draft.fields : []).map((field) => [
    String(field?.table ?? ''),
    Number(field?.uid ?? 0),
    String(field?.field ?? ''),
    String(field?.proposed ?? ''),
  ]);
  return JSON.stringify([String(draft.tool ?? ''), fields]);
}

/**
 * A kept change with no proposed value must not be applied.
 *
 * @param {object} draft
 * @param {string[]|null} keys
 * @returns {boolean}
 */
function keptFieldsLackProposedValue(draft, keys = null) {
  const fields = Array.isArray(draft?.fields) ? draft.fields : [];
  const isCreate = String(draft?.action ?? '') === 'create';
  return fields.some((field) => {
    if (field?.kept === false) {
      return false;
    }
    // A blank value on a new record is just the field's default; only a rename or an edit to nothing is refused.
    if (isCreate && String(field?.field ?? '') !== '_rename') {
      return false;
    }
    if (Array.isArray(keys) && !keys.includes(String(field?.key ?? ''))) {
      return false;
    }
    return String(field?.proposed ?? '').trim() === '';
  });
}
