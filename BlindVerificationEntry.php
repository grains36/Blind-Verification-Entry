<?php
namespace BlindVerificationEntry\BlindVerificationEntry;

use ExternalModules\AbstractExternalModule;
use REDCap;

/**
 * Blind Verification Entry
 *
 * A verification form's fields are linked to first entry fields with
 * @VERIFY-ENTRY="source_field". Each verifier value is compared with the first
 * entry ON THE SERVER, so first entry values never reach the verifier's browser
 * unless the blind re-check fails and the module deliberately reveals them.
 *
 * Log messages written by this module (no data values are ever logged):
 *   dv_entry          a first entry form was saved (who entered it)
 *   dv_lock/dv_unlock first entry form soft lock on/off
 *   dv_mismatch       verifier value did not match (dv_attempt = 1, 2, ...)
 *   dv_recheck_match  value matched after one or more blind re-checks
 *   dv_flagged        persistent mismatch handed to a reviewer
 *   dv_resolved       mismatch settled (dv_choice = first | second | new)
 *   dv_saved_open     verification form saved with open mismatches
 *   dv_verified       verification form saved with every checked field matching
 *   dv_not_complete   verification form saved as Complete with mismatches: set back to Incomplete
 *   dv_first_complete first entry form set to Complete after verification (optional setting)
 *   dv_deleted        someone used "Delete data for this form" on a first entry or verification form
 *   dv_cleared        a previously saved form was found empty (deleted some other way, e.g. whole record)
 *   dv_blocked_save   a save was blocked (locked form or same user)
 */
class BlindVerificationEntry extends AbstractExternalModule
{
    const TAG = '@VERIFY-ENTRY';

    // validation type => [display format, storage format, hint]
    const DATE_FORMATS = [
        'date_ymd'             => ['Y-m-d',       'Y-m-d',       'YYYY-MM-DD'],
        'date_mdy'             => ['m-d-Y',       'Y-m-d',       'MM-DD-YYYY'],
        'date_dmy'             => ['d-m-Y',       'Y-m-d',       'DD-MM-YYYY'],
        'datetime_ymd'         => ['Y-m-d H:i',   'Y-m-d H:i',   'YYYY-MM-DD HH:MM'],
        'datetime_mdy'         => ['m-d-Y H:i',   'Y-m-d H:i',   'MM-DD-YYYY HH:MM'],
        'datetime_dmy'         => ['d-m-Y H:i',   'Y-m-d H:i',   'DD-MM-YYYY HH:MM'],
        'datetime_seconds_ymd' => ['Y-m-d H:i:s', 'Y-m-d H:i:s', 'YYYY-MM-DD HH:MM:SS'],
        'datetime_seconds_mdy' => ['m-d-Y H:i:s', 'Y-m-d H:i:s', 'MM-DD-YYYY HH:MM:SS'],
        'datetime_seconds_dmy' => ['d-m-Y H:i:s', 'Y-m-d H:i:s', 'DD-MM-YYYY HH:MM:SS'],
    ];

    const CHOICE_TYPES = ['radio', 'dropdown', 'checkbox', 'yesno', 'truefalse'];

    const DD_COLUMNS = [
        'field_name'                                  => 'Variable / Field Name',
        'form_name'                                   => 'Form Name',
        'section_header'                              => 'Section Header',
        'field_type'                                  => 'Field Type',
        'field_label'                                 => 'Field Label',
        'select_choices_or_calculations'              => 'Choices, Calculations, OR Slider Labels',
        'field_note'                                  => 'Field Note',
        'text_validation_type_or_show_slider_number'  => 'Text Validation Type OR Show Slider Number',
        'text_validation_min'                         => 'Text Validation Min',
        'text_validation_max'                         => 'Text Validation Max',
        'identifier'                                  => 'Identifier?',
        'branching_logic'                             => 'Branching Logic (Show field only if...)',
        'required_field'                              => 'Required Field?',
        'custom_alignment'                            => 'Custom Alignment',
        'question_number'                             => 'Question Number (surveys only)',
        'matrix_group_name'                           => 'Matrix Group Name',
        'matrix_ranking'                              => 'Matrix Ranking?',
        'field_annotation'                            => 'Field Annotation',
    ];

    private $ddCache = null;
    private $mapCache = null;
    private $issuesCache = null;
    private $projCache = null;

    /* =====================================================================
     * Hooks
     * ===================================================================== */

    public function redcap_data_entry_form($project_id, $record, $instrument, $event_id, $group_id = null, $repeat_instance = 1)
    {
        $targets = $this->getTargetForms();
        $sources = $this->getAllSourceForms();
        $event_id = (int)$event_id;
        $instance = $this->effectiveInstance($event_id, $instrument, $repeat_instance);

        if (isset($targets[$instrument])) {
            // Forms deleted since they were last used: start their history fresh.
            $this->clearIfDeleted($record, $event_id, $instance, $instrument);
            foreach ($this->sourceFormsFor($instrument) as $sf) {
                if ($this->formInEvent($sf, $event_id)) $this->clearIfDeleted($record, $event_id, $this->effectiveInstance($event_id, $sf, $instance), $sf);
            }
            $cfg = [
                'mode'     => 'target',
                'record'   => (string)$record,
                'event_id' => $event_id,
                'instance' => $instance,
                'form'     => $instrument,
                'fields'   => [],
                'blockedMessage' => null,
            ];
            foreach ($targets[$instrument] as $f) {
                $cfg['fields'][$f] = ['type' => $this->ftype($f), 'label' => $this->plainLabel($f)];
            }
            if (!$this->allowSameUser() && in_array($this->username(), $this->entryUsers($record, $event_id, $instance, $instrument), true)) {
                $cfg['blockedMessage'] = 'You entered the first entry form for this record, so someone else needs to do the verification entry.';
            }
            $cfg['openFields'] = [];
            $cfg['resetNote'] = null;
            $cfg['keepStatus'] = (bool)$this->getProjectSetting('keep-status');
            $cfg['noFirstEntry'] = $this->emptySourceForms($record, $event_id, $instance, $instrument);
            if ($this->formSaved($record, $event_id, $instance, $instrument)) {
                $cfg['openFields'] = $this->mismatchedFields($record, $event_id, $instance, $instrument, null);
                $reset = $this->lastReset($record, $event_id, $instance, $instrument);
                if ($reset) {
                    $cfg['resetNote'] = ($reset['dv_via'] ?? '') === 'survey'
                        ? 'The first entry was changed through its survey on ' . $reset['timestamp'] . ' after verification, so this form was set back to Incomplete.'
                        : 'The first entry form was changed on ' . $reset['timestamp'] . ' by ' . $reset['dv_user'] . ' after verification, so this form was set back to Incomplete.';
                }
            }
            // Fully verified: saved, every checked field matches, first entry present, no pending reset.
            $cfg['verified'] = null;
            if ($this->formSaved($record, $event_id, $instance, $instrument)
                && !$cfg['openFields'] && !$cfg['noFirstEntry'] && !$cfg['resetNote']) {
                $v = $this->lastVerified($record, $event_id, $instance, $instrument);
                $cfg['verified'] = [
                    'when' => $v ? (string)$v['timestamp'] : null,
                    'by' => $v ? (string)$v['dv_user'] : null,
                    'count' => count($targets[$instrument]),
                ];
            }
            $this->renderAssets($cfg, 'js/verify.js');
        } elseif (in_array($instrument, $sources, true)) {
            $this->clearIfDeleted($record, $event_id, $instance, $instrument);
            if (!$this->isLocked($record, $event_id, $instance, $instrument)) return;
            $this->renderAssets([
                'mode' => 'locked',
                'lockMessage' => 'This form is locked because verification entry has started. A reviewer can unlock it from the Entry Verification page.',
            ], 'js/verify.js');
        }
    }

    public function redcap_save_record($project_id, $record, $instrument, $event_id, $group_id = null, $survey_hash = null, $response_id = null, $repeat_instance = 1)
    {
        $event_id = (int)$event_id;
        $instance = $this->effectiveInstance($event_id, $instrument, $repeat_instance);
        $base = ['record' => (string)$record, 'dv_event' => $event_id, 'dv_instance' => $instance, 'dv_form' => $instrument];

        if (in_array($instrument, $this->getAllSourceForms(), true)) {
            $viaSurvey = !empty($survey_hash);
            $who = $viaSurvey ? '[survey respondent]' : $this->username();
            $this->log('dv_entry', $base + ['dv_user' => $who, 'dv_via' => $viaSurvey ? 'survey' : 'form']);
            if ($this->isLocked($record, $event_id, $instance, $instrument)) {
                // Data entry saves are blocked while locked, so this came another way (usually a survey
                // respondent returning to edit). The data has changed, so verification must be redone.
                $this->log('dv_blocked_save', $base + ['dv_user' => $who,
                    'dv_reason' => $viaSurvey ? 'changed through survey after verification' : 'locked form changed']);
            }
            // Any save of a first entry form invalidates an already-saved verification form.
            // (Does nothing if no verification form has been saved yet.)
            $this->resetVerification($record, $event_id, $instance, $instrument, $who, $viaSurvey ? 'survey' : 'form');
        }

        $targets = $this->getTargetForms();
        if (isset($targets[$instrument])) {
            $this->ensureLocked($record, $event_id, $instance, $instrument);
            $this->log('dv_target_saved', $base + ['dv_user' => $this->username()]);
            $open = $this->mismatchedFields($record, $event_id, $instance, $instrument, null);
            $noFirst = $this->emptySourceForms($record, $event_id, $instance, $instrument);
            if ($open) {
                $this->log('dv_saved_open', $base + ['dv_user' => $this->username(), 'dv_fields' => implode(',', $open)]);
            }
            if (($open || $noFirst) && !$this->getProjectSetting('keep-status')) {
                // Complete means verified: a form with mismatches or no first entry can't stay Complete.
                $rec = $this->fetchRecord($record, [$instrument . '_complete']);
                if ($this->statusOf($rec, $event_id, $instrument, $instance) === '2') {
                    $this->setFormStatus($record, $event_id, $instance, $instrument, '0');
                    $this->log('dv_not_complete', $base + ['dv_user' => $this->username(), 'dv_reason' => $open ? 'mismatches' : 'no first entry']);
                }
            }
            if (!$open && !$noFirst) {
                // Every checked field matches a first entry that exists: the form is verified.
                $this->log('dv_verified', $base + ['dv_user' => $this->username(), 'dv_count' => count($targets[$instrument])]);
                if ($this->getProjectSetting('complete-first-entry')) {
                    $this->completeFirstEntryForms($record, $event_id, $instance, $instrument);
                }
                if (!$this->getProjectSetting('keep-status')) {
                    $rec = $this->fetchRecord($record, [$instrument . '_complete']);
                    if ($this->statusOf($rec, $event_id, $instrument, $instance) !== '2') {
                        $this->setFormStatus($record, $event_id, $instance, $instrument, '2');
                    }
                }
            }
        }
    }

    /**
     * Optional: once a verification form is fully verified, set its first entry form(s) to Complete.
     * Survey-enabled first entry forms are skipped: their status reflects the respondent finishing.
     * Written with REDCap::saveData, which doesn't run the save hook, so this can't trigger a reset.
     */
    private function completeFirstEntryForms($record, $event, $instance, $targetForm)
    {
        $proj = $this->proj();
        foreach ($this->sourceFormsFor($targetForm) as $sf) {
            if (!$this->formInEvent($sf, $event) || !empty($proj->forms[$sf]['survey_id'])) continue;
            $si = $this->effectiveInstance($event, $sf, $instance);
            $rec = $this->fetchRecord($record, [$sf . '_complete']);
            $status = $this->statusOf($rec, $event, $sf, $si);
            if ($status === '2') continue;
            $this->setFormStatus($record, $event, $si, $sf, '2');
            $this->log('dv_first_complete', [
                'record' => (string)$record, 'dv_event' => $event, 'dv_instance' => $si, 'dv_form' => $sf,
                'dv_prev_status' => $status, 'dv_user' => $this->username(), 'dv_target_form' => $targetForm,
            ]);
        }
    }

    /** Latest "verified" entry for this verification form, unless a reset or delete came after it. */
    private function lastVerified($record, $event, $instance, $targetForm)
    {
        $r = $this->queryLogs(
            'select log_id, timestamp, message, dv_user where project_id = ? and record = ? and dv_event = ? and dv_instance = ? and dv_form = ? and (message = ? or message = ?) order by log_id desc',
            [$this->getProjectId(), (string)$record, (string)$event, (string)$instance, $targetForm, 'dv_verified', 'dv_reset']
        );
        $row = $r->fetch_assoc();
        $since = $this->lastClearId($record, $event, $instance, $targetForm);
        return ($row && $row['message'] === 'dv_verified' && (int)$row['log_id'] > $since) ? $row : null;
    }

    /** Server-side enforcement: block saves to locked first entry forms and same-user verification. */
    public function redcap_every_page_before_render($project_id = null)
    {
        if (!$project_id || !defined('PAGE') || PAGE !== 'DataEntry/index.php') return;
        $req = $this->dataEntryPost();
        if ($req === null) return; // not a POST for one of this module's forms
        list($record, $event, $instance, $form) = [$req['record'], $req['event'], $req['instance'], $req['form']];
        $base = ['record' => $record, 'dv_event' => $event, 'dv_instance' => $instance, 'dv_form' => $form, 'dv_user' => $this->username()];

        if (in_array($form, $this->getAllSourceForms(), true) && $this->isLocked($record, $event, $instance, $form)) {
            $this->log('dv_blocked_save', $base + ['dv_reason' => 'form locked for verification']);
            $this->exitWithMessage('This form is locked for verification, so your changes were not saved. A reviewer can unlock it from the Entry Verification page.');
            return; // exitAfterHook() only stops REDCap after this hook returns
        }
        $targets = $this->getTargetForms();
        if (isset($targets[$form]) && !$this->allowSameUser()
            && in_array($this->username(), $this->entryUsers($record, $event, $instance, $form), true)) {
            $this->log('dv_blocked_save', $base + ['dv_reason' => 'same user as first entry']);
            $this->exitWithMessage('You entered the first entry form for this record, so someone else needs to do the verification entry. Your changes were not saved.');
            return; // exitAfterHook() only stops REDCap after this hook returns
        }
        // "Delete data for this form" on a first entry or verification form: record who did it.
        // (REDCap doesn't tell modules about deletions, so this is caught as the request arrives.)
        if ($req['delete'] && $this->formSaved($record, $event, $instance, $form)) {
            $this->log('dv_deleted', $base + ['dv_how' => 'delete_button', 'dv_kind' => isset($targets[$form]) ? 'verification' : 'first_entry']);
        }
    }

    /**
     * Read and validate the data entry POST this hook cares about. Every value is checked as it's
     * read (PHP input filters); anything that isn't a known module form, a valid event, a positive
     * instance number and a plausible record name is ignored. Returns null if the hook has nothing to do.
     */
    private function dataEntryPost()
    {
        // Only saves (POSTs). INPUT_SERVER isn't reliable under FastCGI/PHP-FPM, so the method is read directly.
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') return null;

        $form = $this->requestValue(INPUT_GET, 'page', FILTER_VALIDATE_REGEXP, ['regexp' => '/^[a-z][a-z0-9_]{0,99}$/']);
        if ($form === null) return null;
        if (!isset($this->getTargetForms()[$form]) && !in_array($form, $this->getAllSourceForms(), true)) return null;

        $proj = $this->proj();
        $event = $this->requestValue(INPUT_GET, 'event_id', FILTER_VALIDATE_INT, ['min_range' => 1]);
        $event = $event === null ? (int)$proj->firstEventId : (int)$event;
        if (!isset($proj->eventInfo[$event])) return null;

        // Record names: up to 100 printable characters (no control characters).
        $recordRule = ['regexp' => '/^[^\x00-\x1F\x7F]{1,100}$/u'];
        $record = $this->requestValue(INPUT_POST, $proj->table_pk, FILTER_VALIDATE_REGEXP, $recordRule)
               ?? $this->requestValue(INPUT_GET, 'id', FILTER_VALIDATE_REGEXP, $recordRule);
        if ($record === null || trim($record) === '') return null;

        $instance = $this->requestValue(INPUT_GET, 'instance', FILTER_VALIDATE_INT, ['min_range' => 1]);

        // REDCap's "Delete data for this form" button: matched exactly, nothing else is inspected.
        $delete = $this->requestValue(INPUT_POST, 'submit-action', FILTER_VALIDATE_REGEXP, ['regexp' => '/^submit-btn-deleteform$/']) !== null
               || $this->requestValue(INPUT_POST, 'submit-btn-deleteform', FILTER_DEFAULT, []) !== null;

        return [
            'form' => $form,
            'event' => $event,
            'record' => trim($record),
            'instance' => $this->effectiveInstance($event, $form, $instance === null ? 1 : (int)$instance),
            'delete' => $delete,
        ];
    }

    /** One validated request value (null if missing or invalid). Kept separate so it can be tested. */
    protected function requestValue($type, $name, $filter, array $options)
    {
        $v = filter_input($type, $name, $filter, ['options' => $options]);
        return ($v === null || $v === false) ? null : (string)$v;
    }

    public function redcap_module_link_check_display($project_id, $link)
    {
        if (strpos($link['url'] ?? '', 'build_form') !== false) {
            return $this->hasDesignRights() ? $link : null;
        }
        return $this->canReview() ? $link : null;
    }

    public function redcap_module_ajax($action, $payload, $project_id, $record, $instrument, $event_id, $repeat_instance,
                                       $survey_hash, $response_id, $survey_queue_hash, $page, $page_full, $user_id, $group_id)
    {
        try {
            $payload = is_array($payload) ? $payload : [];
            switch ($action) {
                case 'compare':          return $this->ajaxCompare($payload);
                case 'check_all':        return $this->ajaxCheckAll($payload);
                case 'resolve':          return $this->ajaxResolve($payload);
                case 'review_values':    return $this->ajaxReviewValues($payload);
                case 'unlock':           return $this->ajaxUnlock($payload);
                case 'build_dictionary': return $this->ajaxBuildDictionary($payload);
                case 'clear_history':    return $this->ajaxClearHistory($payload);
            }
            return ['error' => 'Unknown action.'];
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /* =====================================================================
     * AJAX actions
     * ===================================================================== */

    private function ajaxCompare(array $p)
    {
        $c = $this->ctx($p, true);
        $this->assertCanEnter($c);

        $srcForm = $this->formOf($c['source']);
        $rec = $this->fetchRecord($c['record'], array_merge([$c['field'], $c['source']], $this->formFields($srcForm)));
        if ($this->formInEvent($srcForm, $c['event'])
            && !$this->hasDataIn($rec, $c['event'], $srcForm, $this->effectiveInstance($c['event'], $srcForm, $c['instance']))) {
            return ['status' => 'no_first_entry'];
        }
        $src = $this->sourceCanon($c, $rec);
        $tgt = $this->fromClient($c['field'], $p['value'] ?? '');
        // Let REDCap's own validation message handle bad dates/numbers; don't count an attempt.
        if ($this->isInvalidEntry($c['field'], $tgt)) return ['status' => 'invalid'];
        // Blank on the verification form while the first entry has a value: not entered yet.
        // Not a mismatch and not counted as an attempt (a blank vs blank still matches below).
        if ($tgt === '' && $this->compareKey($c['source'], $src) !== '') return ['status' => 'not_entered'];
        $key = $this->keyParams($c);
        $open = $this->openAttempts($c);

        if ($this->compareKey($c['field'], $tgt) === $this->compareKey($c['source'], $src)) {
            if ($open > 0) $this->log('dv_recheck_match', $key + ['dv_user' => $this->username()]);
            return ['status' => 'match'];
        }

        $attempt = $open + 1;
        $this->log('dv_mismatch', $key + ['dv_attempt' => $attempt, 'dv_user' => $this->username()]);

        if ($attempt <= $this->rechecks()) {
            return ['status' => 'recheck', 'attempt' => $attempt];
        }
        if ($this->resolutionMode() === 'reviewer') {
            $this->log('dv_flagged', $key + ['dv_user' => $this->username()]);
            return ['status' => 'flagged'];
        }
        return ['status' => 'reveal'] + $this->revealPayload($c, $src, $tgt);
    }

    private function ajaxCheckAll(array $p)
    {
        $c = $this->ctx($p, false);
        $this->assertCanEnter($c);
        $values = is_array($p['values'] ?? null) ? $p['values'] : [];
        $out = [];
        foreach ($this->mismatchedFields($c['record'], $c['event'], $c['instance'], $c['form'], $values) as $f) {
            $fc = $c + ['field' => $f];
            $out[] = [
                'field' => $f,
                'label' => $this->plainLabel($f),
                'flagged' => $this->lastStatus($fc) === 'dv_flagged',
                'blank' => array_key_exists($f, $values) && $this->fromClient($f, $values[$f]) === '',
            ];
        }
        return ['mismatches' => $out];
    }

    private function ajaxResolve(array $p)
    {
        $c = $this->ctx($p, true);
        $review = !empty($p['review']);
        if ($review) {
            $this->assertReviewer();
            $this->assertRecordAccess($c['record']);
        } else {
            $this->assertCanEnter($c);
            if ($this->resolutionMode() === 'reviewer') throw new \Exception('In this project, mismatches are settled by a reviewer.');
            if ($this->openAttempts($c) <= $this->rechecks()) throw new \Exception('There is no mismatch to settle for this field.');
        }

        $choice = (string)($p['choice'] ?? '');
        if (!in_array($choice, ['first', 'second', 'new'], true)) throw new \Exception('Choose which value is correct.');
        $reason = trim((string)($p['reason'] ?? ''));
        if ($reason === '' && $this->reasonRequired()) throw new \Exception('A reason is required.');
        $reason = mb_substr($reason, 0, 2000);

        $rec = $this->fetchRecord($c['record'], [$c['field'], $c['source']]);
        $src = $this->sourceCanon($c, $rec);
        $tgt = $review
            ? $this->fromDb($c['field'], $this->getCell($rec, $c['event'], $c['form'], $c['instance'], $c['field']))
            : $this->fromClient($c['field'], $p['value'] ?? '');

        if ($choice === 'first')      $final = $src;
        elseif ($choice === 'second') $final = $tgt;
        else                          $final = $this->validateNew($c['field'], $p['new_value'] ?? '');

        $sourceChanged = $this->compareKey($c['source'], $final) !== $this->compareKey($c['source'], $src);
        if ($sourceChanged) {
            $srcForm = $this->formOf($c['source']);
            $this->writeValue($c['record'], $c['event'], $this->effectiveInstance($c['event'], $srcForm, $c['instance']), $c['source'], $final);
        }
        // Reviewers fix the verification form on the server; verifiers' forms are updated in the browser.
        if ($review && $this->compareKey($c['field'], $final) !== $this->compareKey($c['field'], $tgt)) {
            $this->writeValue($c['record'], $c['event'], $c['instance'], $c['field'], $final);
        }

        $this->log('dv_resolved', $this->keyParams($c) + [
            'dv_choice' => $choice,
            'dv_reason' => $reason,
            'dv_source_changed' => $sourceChanged ? 1 : 0,
            'dv_review' => $review ? 1 : 0,
            'dv_user' => $this->username(),
        ]);
        return ['status' => 'resolved', 'display' => $this->toDisplay($c['field'], $final)];
    }

    private function ajaxReviewValues(array $p)
    {
        $this->assertReviewer();
        $c = $this->ctx($p, true);
        $this->assertRecordAccess($c['record']);
        $rec = $this->fetchRecord($c['record'], [$c['field'], $c['source']]);
        $src = $this->sourceCanon($c, $rec);
        $tgt = $this->fromDb($c['field'], $this->getCell($rec, $c['event'], $c['form'], $c['instance'], $c['field']));
        return $this->revealPayload($c, $src, $tgt);
    }

    private function ajaxUnlock(array $p)
    {
        $this->assertReviewer();
        $record = trim((string)($p['record'] ?? ''));
        $event = (int)($p['event_id'] ?? 0);
        $form = (string)($p['form'] ?? '');
        if ($record === '' || !in_array($form, $this->getAllSourceForms(), true)) throw new \Exception('Unknown lock.');
        $this->assertRecordAccess($record);
        $instance = $this->effectiveInstance($event, $form, $p['instance'] ?? 1);
        if (!$this->isLocked($record, $event, $instance, $form)) return ['status' => 'unlocked'];
        $this->log('dv_unlock', ['record' => $record, 'dv_event' => $event, 'dv_instance' => $instance, 'dv_form' => $form, 'dv_user' => $this->username()]);
        return ['status' => 'unlocked'];
    }

    /**
     * Remove this project's verification log (e.g. test entries before going to production).
     * Development: Project Design rights. Production or later: REDCap administrators only.
     * Earlier "history cleared" entries are kept, and a new one records who did this.
     */
    private function ajaxClearHistory(array $p)
    {
        $check = $this->clearHistoryPermission();
        if (!$check['allowed']) throw new \Exception($check['reason']);
        $pid = (int)$this->getProjectId();
        if ((string)($p['confirm'] ?? '') !== (string)$pid) throw new \Exception('Type the project ID (' . $pid . ') to confirm.');

        $count = 0;
        $r = $this->queryLogs('select log_id where project_id = ? and message != ?', [$pid, 'dv_history_cleared']);
        while ($r->fetch_assoc()) $count++;
        $this->removeLogs('project_id = ? and message != ?', [$pid, 'dv_history_cleared']);
        $this->log('dv_history_cleared', [
            'dv_user' => $this->username(),
            'dv_count' => $count,
            'dv_project_status' => $this->projectStatusName(),
        ]);
        return ['status' => 'cleared', 'removed' => $count];
    }

    /** @return array ['allowed' => bool, 'reason' => string, 'production' => bool] */
    public function clearHistoryPermission()
    {
        $dev = $this->projectStatus() === 0;
        if ($dev && $this->hasDesignRights()) return ['allowed' => true, 'reason' => '', 'production' => false];
        if ($this->isSuperUser()) return ['allowed' => true, 'reason' => '', 'production' => !$dev];
        return [
            'allowed' => false,
            'production' => !$dev,
            'reason' => $dev ? 'Project Design rights are required to clear the verification history.'
                             : 'Once a project has left Development, only a REDCap administrator can clear the verification history.',
        ];
    }

    private function projectStatus()
    {
        return (int)($this->proj()->project['status'] ?? 0);
    }

    private function projectStatusName()
    {
        return [0 => 'Development', 1 => 'Production', 2 => 'Analysis/Cleanup', 3 => 'Completed'][$this->projectStatus()] ?? 'Unknown';
    }

    private function ajaxBuildDictionary(array $p)
    {
        if (!$this->hasDesignRights()) throw new \Exception('Project Design rights are required.');
        $dd = $this->dd();
        $pk = $this->proj()->table_pk;
        $source = (string)($p['source_form'] ?? '');
        $suffix = strtolower(trim((string)($p['suffix'] ?? '_v2')));
        $newForm = strtolower(trim((string)($p['new_form'] ?? '')));

        $forms = array_unique(array_column($dd, 'form_name'));
        if (!in_array($source, $forms, true)) throw new \Exception('Choose a first entry form.');
        if (!preg_match('/^_?[a-z0-9_]+$/', $suffix)) throw new \Exception('The suffix can only use lowercase letters, numbers and underscores.');
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $newForm)) throw new \Exception('The new form name must start with a letter and use only lowercase letters, numbers and underscores.');
        if (in_array($newForm, $forms, true)) throw new \Exception("A form named \"$newForm\" already exists.");

        $copy = []; $skipped = []; $warnings = [];
        foreach ($dd as $f => $row) {
            if ($row['form_name'] !== $source || $f === $pk) continue;
            if ($this->isCalc($f) || $this->ftype($f) === 'file') { $skipped[] = $f; continue; }
            $copy[$f] = $f . $suffix;
        }
        if (!$copy) throw new \Exception('That form has no fields that can be verified.');
        foreach ($copy as $old => $new) {
            if (isset($dd[$new])) throw new \Exception("A field named [$new] already exists. Try a different suffix.");
        }

        $rename = function ($expr) use ($copy, $dd, $skipped, &$warnings) {
            return preg_replace_callback('/\[([a-z][a-z0-9_]*)(\([^\)]*\))?\]/', function ($m) use ($copy, $skipped, &$warnings) {
                if (isset($copy[$m[1]])) return '[' . $copy[$m[1]] . ($m[2] ?? '') . ']';
                if (in_array($m[1], $skipped, true)) $warnings[] = "Branching logic refers to [{$m[1]}], which was not copied, so it still points at the first entry form.";
                return $m[0];
            }, (string)$expr);
        };

        $newRows = [];
        foreach ($copy as $old => $new) {
            $row = $dd[$old];
            $row['field_name'] = $new;
            $row['form_name'] = $newForm;
            $row['branching_logic'] = $rename($row['branching_logic'] ?? '');
            if (($row['matrix_group_name'] ?? '') !== '') $row['matrix_group_name'] .= $suffix;
            $row['field_annotation'] = $this->ftype($old) === 'descriptive' ? '' : self::TAG . '="' . $old . '"';
            $newRows[] = $row;
        }

        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, array_values(self::DD_COLUMNS));
        foreach (array_merge(array_values($dd), $newRows) as $row) {
            $line = [];
            foreach (array_keys(self::DD_COLUMNS) as $k) $line[] = $row[$k] ?? '';
            fputcsv($fh, $line);
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        if ($skipped) $warnings[] = 'Not copied (calculated or file fields): ' . implode(', ', $skipped) . '.';
        $warnings[] = 'Other action tags were not copied. Add back any you need, such as @HIDDEN, but avoid tags like @DEFAULT or @SETVALUE that could show first entry values.';
        return [
            'csv' => $csv,
            'filename' => 'DataDictionary_with_' . $newForm . '.csv',
            'copied' => count($copy),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /* =====================================================================
     * Report data (used by pages/report.php)
     * ===================================================================== */

    public function getReport()
    {
        $proj = $this->proj();
        $setup = [];
        foreach ($this->getTargetForms() as $tf => $fields) {
            $setup[] = ['target' => $tf, 'sources' => $this->sourceFormsFor($tf), 'fields' => count($fields)];
        }

        $logs = $this->fetchLogs(['dv_mismatch', 'dv_recheck_match', 'dv_flagged', 'dv_resolved', 'dv_lock', 'dv_unlock', 'dv_reset', 'dv_cleared', 'dv_deleted']);
        $deleted = []; $deletedPending = [];
        $targetFormsAll = $this->getTargetForms();
        $resets = [];
        $lastByKey = []; $locks = []; $byField = []; $byUser = []; $settled = [];
        $blank = ['mismatch' => 0, 'recheck_fixed' => 0, 'first_correct' => 0, 'second_correct' => 0, 'neither' => 0, 'flagged' => 0];
        foreach ($logs as $l) {
            $m = $l['message'];
            if ($m === 'dv_deleted' || $m === 'dv_cleared') {
                $dk = implode('|', [$l['record'], $l['dv_event'], $l['dv_instance'], $l['dv_form']]);
                $byButton = $m === 'dv_deleted';
                // A delete-button entry is later followed by a "found empty" marker for the same form:
                // list the deletion once.
                $alreadyListed = ($m === 'dv_cleared' && isset($deletedPending[$dk]));
                if ($m === 'dv_deleted') $deletedPending[$dk] = true; else unset($deletedPending[$dk]);
                if (!$alreadyListed) {
                    $deleted[] = [
                        'when' => (string)$l['timestamp'],
                        'record' => (string)$l['record'],
                        'event_name' => $this->eventName((int)$l['dv_event']),
                        'instance' => (int)$l['dv_instance'],
                        'form' => (string)$l['dv_form'],
                        'kind' => isset($targetFormsAll[$l['dv_form']]) ? 'Verification form' : 'First entry form',
                        'how' => $byButton ? 'Delete data for this form' : 'Found empty when next opened',
                        'by' => $byButton ? (string)$l['dv_user'] : 'Unknown (see REDCap Logging)',
                    ];
                }
                if ($byButton) continue;
            }
            if ($m === 'dv_cleared') {
                foreach ($targetFormsAll[$l['dv_form']] ?? [] as $tfField) {
                    unset($lastByKey[implode('|', [$l['record'], $l['dv_event'], $l['dv_instance'], $tfField])]);
                }
                continue;
            }
            if ($m === 'dv_reset') {
                $resets[] = [
                    'when' => (string)$l['timestamp'], 'record' => (string)$l['record'], 'event_name' => $this->eventName((int)$l['dv_event']),
                    'instance' => (int)$l['dv_instance'], 'form' => (string)$l['dv_form'], 'source_form' => (string)$l['dv_source_form'],
                    'prev_status' => ['0' => 'Incomplete', '1' => 'Unverified', '2' => 'Complete'][(string)$l['dv_prev_status']] ?? (string)$l['dv_prev_status'],
                    'by' => (string)$l['dv_user'] . (($l['dv_via'] ?? '') === 'survey' ? ' (via survey)' : ''),
                ];
                continue;
            }
            if ($m === 'dv_lock' || $m === 'dv_unlock') {
                $k = implode('|', [$l['record'], $l['dv_event'], $l['dv_instance'], $l['dv_form']]);
                if ($m === 'dv_lock') $locks[$k] = $l; else unset($locks[$k]);
                continue;
            }
            $f = (string)$l['dv_field'];
            $u = (string)$l['dv_user'];
            $lastByKey[implode('|', [$l['record'], $l['dv_event'], $l['dv_instance'], $f])] = $m;
            $col = null;
            if ($m === 'dv_mismatch' && (int)$l['dv_attempt'] === 1) $col = 'mismatch';
            elseif ($m === 'dv_recheck_match') $col = 'recheck_fixed';
            elseif ($m === 'dv_flagged') $col = 'flagged';
            elseif ($m === 'dv_resolved') {
                $col = ['first' => 'first_correct', 'second' => 'second_correct', 'new' => 'neither'][$l['dv_choice']] ?? null;
                $settled[] = [
                    'when' => (string)$l['timestamp'],
                    'record' => (string)$l['record'],
                    'event_name' => $this->eventName((int)$l['dv_event']),
                    'instance' => (int)$l['dv_instance'],
                    'form' => $this->formOf($f),
                    'field' => $f,
                    'label' => isset($this->dd()[$f]) ? $this->plainLabel($f) : $f,
                    'choice' => (string)$l['dv_choice'],
                    'choice_text' => ['first' => 'First entry was right', 'second' => 'Second entry was right', 'new' => 'Neither; new value entered'][$l['dv_choice']] ?? (string)$l['dv_choice'],
                    'form1_changed' => (int)$l['dv_source_changed'] === 1,
                    'by' => $u,
                    'role' => (int)$l['dv_review'] === 1 ? 'Reviewer' : 'Verifier',
                    'reason' => (string)$l['dv_reason'],
                ];
            }
            if ($col === null) continue;
            $byField[$f] = $byField[$f] ?? $blank; $byField[$f][$col]++;
            if (!($m === 'dv_resolved' && (int)$l['dv_review'] === 1)) {
                $byUser[$u] = $byUser[$u] ?? $blank; $byUser[$u][$col]++;
            }
        }

        $discrepancies = [];
        foreach ($this->allDiscrepancies() as $d) {
            $k = implode('|', [$d['record'], $d['event'], $d['instance'], $d['field']]);
            $d['flagged'] = $d['kind'] === 'mismatch' && ($lastByKey[$k] ?? '') === 'dv_flagged';
            $discrepancies[] = $d;
        }

        $lockRows = [];
        foreach ($locks as $l) {
            // Only locks still in force (first entry and its verification form both have saved data).
            if (!$this->isLocked($l['record'], (int)$l['dv_event'], (int)$l['dv_instance'], $l['dv_form'])) continue;
            $lockRows[] = [
                'record' => $l['record'], 'event' => (int)$l['dv_event'], 'event_name' => $this->eventName((int)$l['dv_event']),
                'instance' => (int)$l['dv_instance'], 'form' => $l['dv_form'], 'since' => $l['timestamp'], 'by' => $l['dv_user'],
            ];
        }

        return [
            'longitudinal' => (bool)$proj->longitudinal,
            'setup' => $setup,
            'issues' => $this->getMapIssues(),
            'blinding' => $this->blindingWarnings(),
            'discrepancies' => $discrepancies,
            'byField' => $byField,
            'byUser' => $byUser,
            'locks' => $lockRows,
            'mode' => $this->resolutionMode(),
            'settled' => array_reverse($settled), // newest first
            'reasonRequired' => $this->reasonRequired(),
            'resets' => array_reverse($resets),
            'deleted' => array_reverse($deleted),
            'historyClears' => $this->historyClears(),
            'clearPermission' => $this->clearHistoryPermission(),
            'projectStatus' => $this->projectStatusName(),
        ];
    }

    private function historyClears()
    {
        $out = [];
        $r = $this->queryLogs(
            'select log_id, timestamp, dv_user, dv_count, dv_project_status where project_id = ? and message = ? order by log_id desc',
            [$this->getProjectId(), 'dv_history_cleared']
        );
        while ($row = $r->fetch_assoc()) {
            $out[] = ['when' => (string)$row['timestamp'], 'by' => (string)$row['dv_user'], 'count' => (int)$row['dv_count'], 'status' => (string)$row['dv_project_status']];
        }
        return $out;
    }

    private function allDiscrepancies()
    {
        $targets = $this->getTargetForms();
        if (!$targets) return [];
        $map = $this->getValidMap();
        $proj = $this->proj();
        $fields = [$proj->table_pk];
        foreach ($targets as $tf => $tfields) {
            $fields = array_merge($fields, $this->formFields($tf));
            foreach ($tfields as $f) { $fields[] = $f; $fields[] = $map[$f]; $fields = array_merge($fields, $this->formFields($this->formOf($map[$f]))); }
        }
        $data = REDCap::getData(['project_id' => $this->getProjectId(), 'return_format' => 'array', 'fields' => array_values(array_unique($fields))]);

        $out = [];
        foreach ($data as $record => $rec) {
            foreach ($targets as $tf => $tfields) {
                foreach ($this->eventsWithForm($tf) as $event) {
                    foreach ($this->instancesOf($rec, $event, $tf) as $inst) {
                        if (!$this->hasDataIn($rec, $event, $tf, $inst)) continue; // verification form not entered
                        $url = APP_PATH_WEBROOT . 'DataEntry/index.php?' . http_build_query([
                            'pid' => $this->getProjectId(), 'id' => $record, 'event_id' => $event, 'page' => $tf, 'instance' => $inst,
                        ]);
                        $emptyReported = [];
                        foreach ($tfields as $f) {
                            $src = $map[$f];
                            $sf = $this->formOf($src);
                            if (!$this->formInEvent($sf, $event)) continue;
                            if (!$this->hasDataIn($rec, $event, $sf, $this->effectiveInstance($event, $sf, $inst))) {
                                // First entry form deleted or never entered: one row, not one per field.
                                if (!isset($emptyReported[$sf])) {
                                    $emptyReported[$sf] = true;
                                    $out[] = [
                                        'kind' => 'no_first_entry', 'record' => (string)$record, 'event' => (int)$event, 'event_name' => $this->eventName($event),
                                        'instance' => (int)$inst, 'form' => $tf, 'field' => '', 'source' => '', 'source_form' => $sf,
                                        'label' => 'First entry form "' . $sf . '" is empty (deleted or never entered)', 'url' => $url,
                                    ];
                                }
                                continue;
                            }
                            $t = $this->fromDb($f, $this->getCell($rec, $event, $tf, $inst, $f));
                            $s = $this->fromDb($src, $this->getCell($rec, $event, $sf, $this->effectiveInstance($event, $sf, $inst), $src));
                            if ($this->compareKey($f, $t) === $this->compareKey($src, $s)) continue;
                            $out[] = [
                                'kind' => 'mismatch', 'record' => (string)$record, 'event' => (int)$event, 'event_name' => $this->eventName($event),
                                'instance' => (int)$inst, 'form' => $tf, 'field' => $f, 'source' => $src, 'source_form' => $sf,
                                'label' => $this->plainLabel($f), 'url' => $url,
                            ];
                        }
                    }
                }
            }
        }
        return $out;
    }

    private function blindingWarnings()
    {
        $out = [];
        $all = REDCap::getUserRights();
        foreach ((array)$all as $username => $rights) {
            foreach ($this->getTargetForms() as $tf => $unused) {
                if (!$this->rightAllows($this->formRight($rights, $tf))) continue;
                foreach ($this->sourceFormsFor($tf) as $sf) {
                    if ($this->rightAllows($this->formRight($rights, $sf), true)) {
                        $out[] = ['user' => $username, 'target' => $tf, 'source' => $sf];
                    }
                }
            }
        }
        return $out;
    }

    /* =====================================================================
     * Setup: parse @VERIFY-ENTRY tags
     * ===================================================================== */

    public function getValidMap()
    {
        if ($this->mapCache === null) $this->buildMap();
        return $this->mapCache;
    }

    public function getMapIssues()
    {
        if ($this->issuesCache === null) $this->buildMap();
        return $this->issuesCache;
    }

    /** @return array target form => [target fields] */
    public function getTargetForms()
    {
        $out = [];
        foreach ($this->getValidMap() as $f => $src) $out[$this->formOf($f)][] = $f;
        return $out;
    }

    public function getAllSourceForms()
    {
        return array_values(array_unique(array_map([$this, 'formOf'], array_values($this->getValidMap()))));
    }

    private function sourceFormsFor($targetForm)
    {
        $map = $this->getValidMap();
        $out = [];
        foreach ($this->getTargetForms()[$targetForm] ?? [] as $f) $out[] = $this->formOf($map[$f]);
        return array_values(array_unique($out));
    }

    private function buildMap()
    {
        $dd = $this->dd();
        $pk = $this->proj()->table_pk;
        $map = []; $issues = [];
        foreach ($dd as $f => $row) {
            $src = $this->parseTag($row['field_annotation'] ?? '');
            if ($src === null) continue;
            if (!isset($dd[$src])) { $issues[] = "[$f] points to [$src], which doesn't exist."; continue; }
            if ($src === $pk) { $issues[] = "[$f] points to the record ID field, which can't be verified this way."; continue; }
            if ($dd[$src]['form_name'] === $row['form_name']) { $issues[] = "[$f] and [$src] are on the same form. The first entry field must be on a different form."; continue; }
            if ($this->isExcluded($f) || $this->isExcluded($src)) { $issues[] = "[$f] or [$src] is a calculated, file or descriptive field, which can't be verified. Remove the tag."; continue; }
            if (!$this->typesCompatible($f, $src)) { $issues[] = "[$f] and [$src] have different field types, choices or date types."; continue; }
            $map[$f] = $src;
        }

        $targetForms = array_unique(array_map(function ($f) use ($dd) { return $dd[$f]['form_name']; }, array_keys($map)));
        $sourceForms = array_unique(array_map(function ($f) use ($dd) { return $dd[$f]['form_name']; }, array_values($map)));
        foreach (array_intersect($targetForms, $sourceForms) as $both) {
            $issues[] = "Form \"$both\" is both a first entry form and a verification form. Chained verification isn't supported and may lock the form unexpectedly.";
        }

        // Surveys: verification forms shouldn't be surveys; first entry surveys that let respondents
        // return and edit can change data after verification.
        $proj = $this->proj();
        foreach ($targetForms as $tf) {
            if (!empty($proj->forms[$tf]['survey_id'])) {
                $issues[] = "Verification form \"$tf\" is enabled as a survey. Values entered on the survey page aren't checked as they're entered (mismatches only show up here afterward). Staff should use the data entry form, not the survey.";
            }
        }
        foreach ($sourceForms as $sf) {
            $sid = $proj->forms[$sf]['survey_id'] ?? null;
            if (!$sid) continue;
            $sv = $proj->surveys[$sid] ?? [];
            if (!empty($sv['save_and_return']) || !empty($sv['edit_completed_response'])) {
                $issues[] = "First entry form \"$sf\" is a survey that lets respondents return or edit their responses. If they change answers after verification, the verification form is reset to Incomplete and has to be checked again. Turn those survey options off if you don't want that.";
            }
        }

        // Calculated fields on first entry forms: are all of their inputs verified?
        $verified = array_flip(array_values($map));
        foreach ($dd as $f => $row) {
            if (!$this->isCalc($f) || !in_array($row['form_name'], $sourceForms, true)) continue;
            $expr = $row['field_type'] === 'calc' ? $row['select_choices_or_calculations'] : $row['field_annotation'];
            preg_match_all('/\[([a-z][a-z0-9_]*)(?:\([^\)]*\))?\]/', (string)$expr, $m);
            $missing = [];
            foreach (array_unique($m[1]) as $ref) {
                if (!isset($dd[$ref]) || $ref === $pk || $this->isCalc($ref) || isset($verified[$ref])) continue;
                $missing[] = "[$ref]";
            }
            if ($missing) $issues[] = "Calculated field [$f] uses " . implode(', ', $missing) . ", which " . (count($missing) > 1 ? "aren't" : "isn't") . " verified, so its result isn't fully verified.";
        }

        $this->mapCache = $map;
        $this->issuesCache = $issues;
    }

    private function parseTag($annotation)
    {
        if (stripos((string)$annotation, self::TAG) === false) return null;
        if (preg_match('/' . preg_quote(self::TAG, '/') . '\s*=\s*(["\']?)([A-Za-z0-9_]+)\1/i', (string)$annotation, $m)) {
            return strtolower($m[2]);
        }
        return null;
    }

    private function typesCompatible($a, $b)
    {
        $ta = $this->ftype($a); $tb = $this->ftype($b);
        $ca = in_array($ta, self::CHOICE_TYPES, true); $cb = in_array($tb, self::CHOICE_TYPES, true);
        if ($ca || $cb) {
            if (!$ca || !$cb || (($ta === 'checkbox') !== ($tb === 'checkbox'))) return false;
            $ka = array_map('strval', array_keys($this->choices($a))); sort($ka, SORT_STRING);
            $kb = array_map('strval', array_keys($this->choices($b))); sort($kb, SORT_STRING);
            return $ka === $kb;
        }
        $da = self::DATE_FORMATS[$this->validation($a)] ?? null;
        $db = self::DATE_FORMATS[$this->validation($b)] ?? null;
        if (($da === null) !== ($db === null)) return false;
        return $da === null || $da[1] === $db[1];
    }

    /* =====================================================================
     * Values: normalize, compare, display
     *   canonical = what REDCap stores (ISO dates, sorted checkbox codes "a,b")
     * ===================================================================== */

    private function fromClient($field, $raw)
    {
        if (is_array($raw)) $raw = implode(',', $raw);
        $v = trim((string)$raw);
        if ($this->ftype($field) === 'checkbox') return $this->sortCodes(explode(',', $v));
        $fmt = self::DATE_FORMATS[$this->validation($field)] ?? null;
        if ($fmt && $v !== '') {
            foreach ([$fmt[0], $fmt[1]] as $try) {
                $d = \DateTime::createFromFormat('!' . $try, $v);
                if ($d && $d->format($try) === $v) return $d->format($fmt[1]);
            }
            $loose = $this->parseDateLoose($this->validation($field), $v);
            if ($loose !== null) return $loose;
        }
        return $v;
    }

    /**
     * Accept dates the way people type them before REDCap reformats on blur:
     * 2/3/1980, 2.3.1980, 2-3-1980 9:05 (in the field's own M-D-Y / D-M-Y / Y-M-D order).
     * Returns the ISO storage value, or null if it isn't a real date.
     */
    private function parseDateLoose($validation, $v)
    {
        $fmt = self::DATE_FORMATS[$validation] ?? null;
        if (!$fmt) return null;
        $parts = preg_split('/\s+/', trim($v), 2);
        $d = preg_split('/[\/\.\-]/', $parts[0]);
        if (count($d) !== 3 || !ctype_digit(implode('', $d))) return null;
        $order = substr($validation, -3); // ymd | mdy | dmy
        $pos = array_flip(str_split($order));
        $y = (int)$d[$pos['y']]; $m = (int)$d[$pos['m']]; $day = (int)$d[$pos['d']];
        if (strlen($d[$pos['y']]) !== 4 || !checkdate($m, $day, $y)) return null;
        $iso = sprintf('%04d-%02d-%02d', $y, $m, $day);

        $wantTime = strlen($fmt[1]) > 5;
        if (!$wantTime) return isset($parts[1]) ? null : $iso;
        if (!isset($parts[1]) || !preg_match('/^(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?$/', $parts[1], $t)) return null;
        if ((int)$t[1] > 23 || (int)$t[2] > 59 || (int)($t[3] ?? 0) > 59) return null;
        $iso .= sprintf(' %02d:%02d', $t[1], $t[2]);
        if (strpos($validation, 'seconds') !== false) $iso .= sprintf(':%02d', $t[3] ?? 0);
        return $iso;
    }

    /** True for a value REDCap's own validation will reject (bad date or number). Not counted as a mismatch. */
    private function isInvalidEntry($field, $canon)
    {
        if ($canon === '' || isset($this->missingCodes()[$canon])) return false;
        $val = $this->validation($field);
        if ($fmt = self::DATE_FORMATS[$val] ?? null) {
            $d = \DateTime::createFromFormat('!' . $fmt[1], $canon);
            return !$d || $d->format($fmt[1]) !== $canon;
        }
        if ($val === 'integer') return !preg_match('/^-?\d+$/', $canon);
        if (strpos($val, 'number') === 0) return !is_numeric(str_replace(',', '.', $canon));
        return false;
    }

    private function fromDb($field, $value)
    {
        if (is_array($value)) {
            $codes = [];
            foreach ($value as $code => $on) if ((string)$on === '1') $codes[] = (string)$code;
            return $this->sortCodes($codes);
        }
        return trim((string)$value);
    }

    private function sortCodes(array $codes)
    {
        $codes = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $codes)), 'strlen')));
        sort($codes, SORT_STRING);
        return implode(',', $codes);
    }

    private function compareKey($field, $canon)
    {
        $v = trim((string)$canon);
        if ($v === '') return '';
        $type = $this->ftype($field);
        $val = $this->validation($field);
        if (in_array($type, self::CHOICE_TYPES, true) || $type === 'sql') return $v;
        if (isset(self::DATE_FORMATS[$val])) return $v;
        if ($type === 'slider' || $val === 'integer' || strpos($val, 'number') === 0) {
            $n = strpos($val, 'comma_decimal') !== false ? str_replace(',', '.', $v) : $v;
            if (is_numeric($n)) {
                $s = rtrim(rtrim(sprintf('%.10F', (float)$n), '0'), '.');
                return $s === '-0' ? '0' : $s;
            }
        }
        $v = preg_replace('/\s+/u', ' ', $v);
        return $this->caseSensitive() ? $v : mb_strtolower($v, 'UTF-8');
    }

    private function toDisplay($field, $canon)
    {
        $fmt = self::DATE_FORMATS[$this->validation($field)] ?? null;
        if ($fmt && $canon !== '') {
            $d = \DateTime::createFromFormat('!' . $fmt[1], $canon);
            if ($d && $d->format($fmt[1]) === $canon) return $d->format($fmt[0]);
        }
        return (string)$canon;
    }

    private function toLabel($field, $canon)
    {
        if ((string)$canon === '') return '(blank)';
        $choices = $this->choices($field);
        $missing = $this->missingCodes();
        $one = function ($code) use ($choices, $missing) {
            if (isset($choices[$code])) return $choices[$code] . ' (' . $code . ')';
            if (isset($missing[$code])) return $missing[$code] . ' (' . $code . ')';
            return $code;
        };
        if ($this->ftype($field) === 'checkbox') return implode('; ', array_map($one, explode(',', $canon)));
        if ($choices) return $one($canon);
        return $this->toDisplay($field, $canon);
    }

    private function validateNew($field, $raw)
    {
        $canon = $this->fromClient($field, $raw);
        if ($canon === '') return '';
        $missing = $this->missingCodes();
        if (isset($missing[$canon])) return $canon;
        $type = $this->ftype($field);
        $val = $this->validation($field);
        if (in_array($type, self::CHOICE_TYPES, true)) {
            $choices = $this->choices($field);
            foreach (explode(',', $canon) as $code) {
                if (!isset($choices[$code])) throw new \Exception("\"$code\" isn't one of this field's choices.");
            }
        } elseif ($fmt = self::DATE_FORMATS[$val] ?? null) {
            $d = \DateTime::createFromFormat('!' . $fmt[1], $canon);
            if (!$d || $d->format($fmt[1]) !== $canon) throw new \Exception('Enter the date as ' . $fmt[2] . '.');
        } elseif ($val === 'integer' && !preg_match('/^-?\d+$/', $canon)) {
            throw new \Exception('Enter a whole number.');
        } elseif (strpos($val, 'number') === 0 && !is_numeric(str_replace(',', '.', $canon))) {
            throw new \Exception('Enter a number.');
        }
        return $canon;
    }

    private function revealPayload(array $c, $src, $tgt)
    {
        $choices = [];
        foreach ($this->choices($c['field']) as $code => $label) $choices[] = [(string)$code, $label];
        $fmt = self::DATE_FORMATS[$this->validation($c['field'])] ?? null;
        return [
            'label' => $this->plainLabel($c['field']),
            'type' => $this->ftype($c['field']),
            'choices' => $choices,
            'formatHint' => $fmt ? $fmt[2] : '',
            'reasonRequired' => $this->reasonRequired(),
            'first' => ['display' => $this->toDisplay($c['field'], $src), 'label' => $this->toLabel($c['source'], $src)],
            'second' => ['display' => $this->toDisplay($c['field'], $tgt), 'label' => $this->toLabel($c['field'], $tgt)],
        ];
    }

    /** Fields on a verification form whose value (client-supplied or stored) differs from the first entry. */
    private function mismatchedFields($record, $event, $instance, $targetForm, $clientValues)
    {
        $map = $this->getValidMap();
        $tfields = $this->getTargetForms()[$targetForm] ?? [];
        if (!$tfields) return [];
        $fields = $tfields;
        foreach ($tfields as $f) { $fields[] = $map[$f]; $fields = array_merge($fields, $this->formFields($this->formOf($map[$f]))); }
        $rec = $this->fetchRecord($record, $fields);
        $out = [];
        foreach ($tfields as $f) {
            $src = $map[$f];
            $sf = $this->formOf($src);
            if (!$this->formInEvent($sf, $event)) continue;
            if (!$this->hasDataIn($rec, $event, $sf, $this->effectiveInstance($event, $sf, $instance))) continue; // no first entry to compare with
            $t = ($clientValues !== null && array_key_exists($f, $clientValues))
                ? $this->fromClient($f, $clientValues[$f])
                : $this->fromDb($f, $this->getCell($rec, $event, $targetForm, $instance, $f));
            $s = $this->fromDb($src, $this->getCell($rec, $event, $sf, $this->effectiveInstance($event, $sf, $instance), $src));
            if ($this->compareKey($f, $t) !== $this->compareKey($src, $s)) $out[] = $f;
        }
        return $out;
    }

    /* =====================================================================
     * Data access
     * ===================================================================== */

    private function fetchRecord($record, array $fields)
    {
        $data = REDCap::getData([
            'project_id' => $this->getProjectId(),
            'return_format' => 'array',
            'records' => [$record],
            'fields' => array_values(array_unique(array_merge([$this->proj()->table_pk], $fields))),
        ]);
        if (isset($data[$record])) return $data[$record];
        return $data ? reset($data) : [];
    }

    private function getCell($rec, $event, $form, $instance, $field)
    {
        $proj = $this->proj();
        if ($proj->isRepeatingEvent($event)) {
            $row = $rec['repeat_instances'][$event][''][$instance] ?? null;
        } elseif ($proj->isRepeatingForm($event, $form)) {
            $row = $rec['repeat_instances'][$event][$form][$instance] ?? null;
        } else {
            $row = $rec[$event] ?? null;
        }
        return is_array($row) && array_key_exists($field, $row) ? $row[$field] : '';
    }

    private function instancesOf($rec, $event, $form)
    {
        $proj = $this->proj();
        if ($proj->isRepeatingEvent($event)) return array_keys($rec['repeat_instances'][$event][''] ?? []);
        if ($proj->isRepeatingForm($event, $form)) return array_keys($rec['repeat_instances'][$event][$form] ?? []);
        return isset($rec[$event]) ? [1] : [];
    }

    private function sourceCanon(array $c, $rec)
    {
        $sf = $this->formOf($c['source']);
        if (!$this->formInEvent($sf, $c['event'])) throw new \Exception('The first entry form is not used in this event.');
        return $this->fromDb($c['source'], $this->getCell($rec, $c['event'], $sf, $this->effectiveInstance($c['event'], $sf, $c['instance']), $c['source']));
    }

    private function writeValue($record, $event, $instance, $field, $canon)
    {
        $proj = $this->proj();
        $form = $this->formOf($field);
        if ($this->ftype($field) === 'checkbox') {
            $on = $canon === '' ? [] : explode(',', $canon);
            $value = [];
            foreach (array_keys($this->choices($field)) as $code) $value[(string)$code] = in_array((string)$code, $on, true) ? '1' : '0';
        } else {
            $value = $canon;
        }
        if ($proj->isRepeatingEvent($event)) {
            $data = [$record => ['repeat_instances' => [$event => ['' => [$instance => [$field => $value]]]]]];
        } elseif ($proj->isRepeatingForm($event, $form)) {
            $data = [$record => ['repeat_instances' => [$event => [$form => [$instance => [$field => $value]]]]]];
        } else {
            $data = [$record => [$event => [$field => $value]]];
        }
        $res = REDCap::saveData($this->getProjectId(), 'array', $data, 'overwrite');
        if (!empty($res['errors'])) {
            $err = is_array($res['errors']) ? implode('; ', $res['errors']) : (string)$res['errors'];
            throw new \Exception('REDCap could not save the value: ' . $err);
        }
    }

    /* =====================================================================
     * Logs: locks, attempts, who entered
     * ===================================================================== */

    private function keyParams(array $c)
    {
        return ['record' => $c['record'], 'dv_event' => $c['event'], 'dv_instance' => $c['instance'], 'dv_field' => $c['field']];
    }

    /** Number of consecutive mismatches since the field was last matched, resolved or flagged. */
    private function openAttempts(array $c)
    {
        $since = $this->lastClearId($c['record'], $c['event'], $c['instance'], $c['form']);
        $r = $this->queryLogs(
            'select log_id, message where project_id = ? and record = ? and dv_event = ? and dv_instance = ? and dv_field = ? order by log_id desc',
            [$this->getProjectId(), $c['record'], (string)$c['event'], (string)$c['instance'], $c['field']]
        );
        $n = 0;
        while ($row = $r->fetch_assoc()) {
            if ((int)$row['log_id'] <= $since || $row['message'] !== 'dv_mismatch') break;
            $n++;
        }
        return $n;
    }

    private function lastStatus(array $c)
    {
        $since = $this->lastClearId($c['record'], $c['event'], $c['instance'], $c['form']);
        $r = $this->queryLogs(
            'select log_id, message where project_id = ? and record = ? and dv_event = ? and dv_instance = ? and dv_field = ? order by log_id desc',
            [$this->getProjectId(), $c['record'], (string)$c['event'], (string)$c['instance'], $c['field']]
        );
        $row = $r->fetch_assoc();
        return ($row && (int)$row['log_id'] > $since) ? $row['message'] : null;
    }

    /**
     * A first entry form is locked only while (a) a lock is logged, (b) the form itself has saved
     * data, and (c) a verification form checking it has saved data. Deleting either form, or the
     * whole record, therefore releases the lock automatically.
     */
    private function isLocked($record, $event, $instance, $form)
    {
        if ($this->lockState($record, $event, $instance, $form) !== 'dv_lock') return false;
        if (!$this->formSaved($record, $event, $instance, $form)) return false;
        return $this->verificationSaved($record, $event, $instance, $form);
    }

    /** Has any verification form that checks this first entry form (same record/event/instance) been saved? */
    private function verificationSaved($record, $event, $srcInstance, $srcForm)
    {
        foreach ($this->getTargetForms() as $tf => $unused) {
            if (!in_array($srcForm, $this->sourceFormsFor($tf), true) || !$this->formInEvent($tf, $event)) continue;
            $rec = $this->fetchRecord($record, $this->formFields($tf));
            foreach ($this->instancesOf($rec, $event, $tf) as $inst) {
                if ($this->effectiveInstance($event, $srcForm, $inst) === (int)$srcInstance && $this->hasDataIn($rec, $event, $tf, $inst)) return true;
            }
        }
        return false;
    }

    private function formSaved($record, $event, $instance, $form)
    {
        return $this->hasDataIn($this->fetchRecord($record, $this->formFields($form)), $event, $form, $instance);
    }

    /**
     * Fields that show whether a form holds real data: every field on the form plus its status,
     * except the record ID and calculated fields (REDCap can fill those on forms nobody has opened).
     */
    private function formFields($form)
    {
        $pk = $this->proj()->table_pk;
        $out = [$form . '_complete'];
        foreach ($this->dd() as $f => $row) {
            if ($row['form_name'] !== $form || $f === $pk || $this->isCalc($f) || $row['field_type'] === 'descriptive') continue;
            $out[] = $f;
        }
        return $out;
    }

    /**
     * Does this form/instance hold data? REDCap can report a never-opened form as "Incomplete" (0),
     * so the status alone isn't enough: Unverified/Complete counts, otherwise at least one field must
     * have a value. $rec must have been fetched with formFields($form).
     */
    private function hasDataIn($rec, $event, $form, $instance)
    {
        $status = $this->statusOf($rec, $event, $form, $instance);
        if ($status === '1' || $status === '2') return true;
        foreach ($this->formFields($form) as $f) {
            if ($f === $form . '_complete') continue;
            $v = $this->getCell($rec, $event, $form, $instance, $f);
            if (is_array($v)) {
                foreach ($v as $on) if ((string)$on === '1') return true;
            } elseif (trim((string)$v) !== '') {
                return true;
            }
        }
        return false;
    }

    private function statusOf($rec, $event, $form, $instance)
    {
        return (string)$this->getCell($rec, $event, $form, $instance, $form . '_complete');
    }

    /** First entry forms feeding this verification form that have no saved data. */
    private function emptySourceForms($record, $event, $instance, $targetForm)
    {
        $out = [];
        foreach ($this->sourceFormsFor($targetForm) as $sf) {
            if (!$this->formInEvent($sf, $event)) continue;
            if (!$this->formSaved($record, $event, $this->effectiveInstance($event, $sf, $instance), $sf)) {
                $out[] = REDCap::getInstrumentNames($sf) ?: $sf;
            }
        }
        return $out;
    }

    /** log_id of the last dv_cleared marker for this form (0 if none). */
    private function lastClearId($record, $event, $instance, $form)
    {
        $r = $this->queryLogs(
            'select log_id where project_id = ? and record = ? and message = ? and dv_event = ? and dv_instance = ? and dv_form = ? order by log_id desc',
            [$this->getProjectId(), (string)$record, 'dv_cleared', (string)$event, (string)$instance, $form]
        );
        $row = $r->fetch_assoc();
        return $row ? (int)$row['log_id'] : 0;
    }

    /**
     * REDCap doesn't tell modules about deletions. If a form was saved before (per our log) but is
     * empty now, it (or the record) was deleted: write a marker so attempt counts and "who entered"
     * start fresh. Audit history (settled mismatches, resets) is kept.
     */
    private function clearIfDeleted($record, $event, $instance, $form)
    {
        if ($this->formSaved($record, $event, $instance, $form)) return;
        $savedMsg = in_array($form, $this->getAllSourceForms(), true) ? 'dv_entry' : 'dv_target_saved';
        $since = $this->lastClearId($record, $event, $instance, $form);
        $r = $this->queryLogs(
            'select log_id where project_id = ? and record = ? and message = ? and dv_event = ? and dv_instance = ? and dv_form = ? order by log_id desc',
            [$this->getProjectId(), (string)$record, $savedMsg, (string)$event, (string)$instance, $form]
        );
        $row = $r->fetch_assoc();
        if ($row && (int)$row['log_id'] > $since) {
            $this->log('dv_cleared', ['record' => (string)$record, 'dv_event' => $event, 'dv_instance' => $instance, 'dv_form' => $form, 'dv_user' => $this->username()]);
        }
    }

    /** 'dv_lock', 'dv_unlock' (was locked, then unlocked), or null (never locked). */
    private function lockState($record, $event, $instance, $form)
    {
        $r = $this->queryLogs(
            'select log_id, message where project_id = ? and record = ? and dv_event = ? and dv_instance = ? and dv_form = ? and (message = ? or message = ?) order by log_id desc',
            [$this->getProjectId(), (string)$record, (string)$event, (string)$instance, $form, 'dv_lock', 'dv_unlock']
        );
        $row = $r->fetch_assoc();
        return $row ? $row['message'] : null;
    }

    /**
     * A first entry form was saved after being unlocked: set every verification form that
     * checks against it (same record, event and matching instance) back to Incomplete.
     */
    private function resetVerification($record, $event, $srcInstance, $srcForm, $who = null, $via = 'form')
    {
        $who = $who ?? $this->username();
        foreach ($this->getTargetForms() as $tf => $unused) {
            if (!in_array($srcForm, $this->sourceFormsFor($tf), true) || !$this->formInEvent($tf, $event)) continue;
            $rec = $this->fetchRecord($record, $this->formFields($tf));
            foreach ($this->instancesOf($rec, $event, $tf) as $inst) {
                if ($this->effectiveInstance($event, $srcForm, $inst) !== (int)$srcInstance) continue;
                if (!$this->hasDataIn($rec, $event, $tf, $inst)) continue; // verification form not entered yet
                $status = $this->statusOf($rec, $event, $tf, $inst);
                if ($status !== '0') $this->setFormStatus($record, $event, $inst, $tf, '0');
                $this->log('dv_reset', [
                    'record' => (string)$record, 'dv_event' => $event, 'dv_instance' => $inst, 'dv_form' => $tf,
                    'dv_source_form' => $srcForm, 'dv_prev_status' => $status, 'dv_user' => $who, 'dv_via' => $via,
                ]);
            }
        }
    }

    private function setFormStatus($record, $event, $instance, $form, $status)
    {
        $proj = $this->proj();
        $field = $form . '_complete';
        if ($proj->isRepeatingEvent($event)) {
            $data = [$record => ['repeat_instances' => [$event => ['' => [$instance => [$field => $status]]]]]];
        } elseif ($proj->isRepeatingForm($event, $form)) {
            $data = [$record => ['repeat_instances' => [$event => [$form => [$instance => [$field => $status]]]]]];
        } else {
            $data = [$record => [$event => [$field => $status]]];
        }
        $res = REDCap::saveData($this->getProjectId(), 'array', $data, 'overwrite');
        if (!empty($res['errors'])) {
            $this->log('dv_reset_failed', ['record' => (string)$record, 'dv_event' => $event, 'dv_instance' => $instance, 'dv_form' => $form,
                'dv_error' => is_array($res['errors']) ? implode('; ', $res['errors']) : (string)$res['errors']]);
        }
    }

    private function ensureLocked($record, $event, $instance, $targetForm)
    {
        foreach ($this->sourceFormsFor($targetForm) as $sf) {
            if (!$this->formInEvent($sf, $event)) continue;
            $si = $this->effectiveInstance($event, $sf, $instance);
            if (!$this->formSaved($record, $event, $si, $sf)) continue; // nothing entered yet: don't lock an empty form
            if ($this->lockState($record, $event, $si, $sf) !== 'dv_lock') {
                $this->log('dv_lock', ['record' => (string)$record, 'dv_event' => $event, 'dv_instance' => $si, 'dv_form' => $sf, 'dv_user' => $this->username()]);
            }
        }
    }

    /** Most recent reset of this verification form, unless the form has been re-saved since. */
    private function lastReset($record, $event, $instance, $targetForm)
    {
        $r = $this->queryLogs(
            'select log_id, timestamp, message, dv_user, dv_via where project_id = ? and record = ? and dv_event = ? and dv_instance = ? and dv_form = ? and (message = ? or message = ?) order by log_id desc',
            [$this->getProjectId(), (string)$record, (string)$event, (string)$instance, $targetForm, 'dv_reset', 'dv_target_saved']
        );
        $row = $r->fetch_assoc();
        $since = $this->lastClearId($record, $event, $instance, $targetForm);
        return ($row && $row['message'] === 'dv_reset' && (int)$row['log_id'] > $since) ? $row : null;
    }

    /** Users who saved any first entry form feeding this verification form. */
    private function entryUsers($record, $event, $instance, $targetForm)
    {
        $users = [];
        foreach ($this->sourceFormsFor($targetForm) as $sf) {
            $si = $this->effectiveInstance($event, $sf, $instance);
            $since = $this->lastClearId($record, $event, $si, $sf);
            $r = $this->queryLogs(
                'select log_id, dv_user where project_id = ? and record = ? and message = ? and dv_event = ? and dv_instance = ? and dv_form = ?',
                [$this->getProjectId(), (string)$record, 'dv_entry', (string)$event, (string)$si, $sf]
            );
            while ($row = $r->fetch_assoc()) if ((int)$row['log_id'] > $since) $users[] = (string)$row['dv_user'];
        }
        return array_values(array_unique($users));
    }

    private function fetchLogs(array $messages)
    {
        $where = implode(' or ', array_fill(0, count($messages), 'message = ?'));
        $r = $this->queryLogs(
            "select log_id, timestamp, message, record, dv_event, dv_instance, dv_field, dv_form, dv_user, dv_attempt, dv_choice, dv_review, dv_reason, dv_source_changed, dv_source_form, dv_prev_status, dv_via where project_id = ? and ($where) order by log_id asc",
            array_merge([$this->getProjectId()], $messages)
        );
        $out = [];
        while ($row = $r->fetch_assoc()) $out[] = $row;
        return $out;
    }

    /* =====================================================================
     * Permissions
     * ===================================================================== */

    private function ctx(array $p, $needField)
    {
        $proj = $this->proj();
        $record = trim((string)($p['record'] ?? ''));
        if ($record === '') throw new \Exception('Missing record.');
        $event = (int)($p['event_id'] ?? 0) ?: (int)$proj->firstEventId;
        if (!isset($proj->eventInfo[$event])) throw new \Exception('Unknown event.');

        $c = ['record' => $record, 'event' => $event];
        if ($needField) {
            $field = (string)($p['field'] ?? '');
            $map = $this->getValidMap();
            if (!isset($map[$field])) throw new \Exception('This field is not set up for verification.');
            $c['field'] = $field;
            $c['source'] = $map[$field];
            $c['form'] = $this->formOf($field);
        } else {
            $form = (string)($p['form'] ?? '');
            if (!isset($this->getTargetForms()[$form])) throw new \Exception('This form is not a verification form.');
            $c['form'] = $form;
        }
        if (!$this->formInEvent($c['form'], $event)) throw new \Exception('This form is not used in this event.');
        $c['instance'] = $this->effectiveInstance($event, $c['form'], $p['instance'] ?? 1);
        return $c;
    }

    private function assertCanEnter(array $c)
    {
        if (!$this->isSuperUser()) {
            $right = $this->formRight($this->userRights(), $c['form']);
            if (!$this->rightAllows($right)) throw new \Exception('You do not have edit rights to this form.');
        }
        $this->assertRecordAccess($c['record']);
        if (!$this->allowSameUser() && in_array($this->username(), $this->entryUsers($c['record'], $c['event'], $c['instance'], $c['form']), true)) {
            throw new \Exception('You entered the first entry form for this record, so someone else needs to do the verification entry.');
        }
    }

    private function assertReviewer()
    {
        if (!$this->canReview()) throw new \Exception('Only verification reviewers can do this.');
    }

    private function assertRecordAccess($record)
    {
        if ($this->isSuperUser()) return;
        $rights = $this->userRights();
        if (empty($rights['group_id'])) return;
        $data = REDCap::getData([
            'project_id' => $this->getProjectId(), 'return_format' => 'array', 'records' => [$record],
            'fields' => [$this->proj()->table_pk], 'exportDataAccessGroups' => true,
        ]);
        if (!$data) return; // new record
        $mine = REDCap::getGroupNames(true, $rights['group_id']);
        array_walk_recursive($data, function ($v, $k) use ($mine) {
            if ($k === 'redcap_data_access_group' && $v !== '' && $v !== $mine) {
                throw new \Exception('This record is in another Data Access Group.');
            }
        });
    }

    public function canReview()
    {
        if ($this->hasDesignRights()) return true;
        $reviewers = array_filter((array)$this->getProjectSetting('reviewers'));
        return in_array($this->username(), $reviewers, true);
    }

    public function hasDesignRights()
    {
        if ($this->isSuperUser()) return true;
        $rights = $this->userRights();
        return !empty($rights['design']);
    }

    private function isSuperUser()
    {
        return defined('SUPER_USER') && SUPER_USER;
    }

    private function userRights()
    {
        $u = $this->username();
        $all = REDCap::getUserRights($u);
        return $all[$u] ?? [];
    }

    /** Form-level data entry right: 0 none, 1 view & edit, 2 read-only, 3 edit survey responses. Null if unknown. */
    private function formRight($rights, $form)
    {
        if (isset($rights['forms'][$form])) return (int)$rights['forms'][$form];
        if (!empty($rights['data_entry']) && preg_match('/\[' . preg_quote($form, '/') . ',(\d+)\]/', (string)$rights['data_entry'], $m)) {
            return (int)$m[1];
        }
        return null;
    }

    private function rightAllows($right, $viewOnlyCounts = false)
    {
        if ($right === null) return true; // rights format not recognized; fall back to REDCap's own page checks
        if ($viewOnlyCounts) return $right !== 0;
        return $right === 1 || $right === 3;
    }

    /* =====================================================================
     * Settings & small helpers
     * ===================================================================== */

    private function resolutionMode() { return $this->getProjectSetting('resolution-mode') === 'reviewer' ? 'reviewer' : 'enterer'; }
    private function rechecks()       { return max(1, min(3, (int)($this->getProjectSetting('rechecks') ?: 1))); }
    private function caseSensitive()  { return (bool)$this->getProjectSetting('case-sensitive'); }
    private function allowSameUser()  { return (bool)$this->getProjectSetting('allow-same-user'); }
    private function reasonRequired() { return !$this->getProjectSetting('reason-optional'); }

    private function username()
    {
        return defined('USERID') && USERID !== '' ? (string)USERID : '[unknown]';
    }

    private function proj()
    {
        if ($this->projCache === null) $this->projCache = new \Project($this->getProjectId());
        return $this->projCache;
    }

    private function dd()
    {
        if ($this->ddCache === null) $this->ddCache = REDCap::getDataDictionary($this->getProjectId(), 'array');
        return $this->ddCache;
    }

    private function formOf($field)     { return $this->dd()[$field]['form_name'] ?? ''; }
    private function ftype($field)      { return $this->dd()[$field]['field_type'] ?? ''; }
    private function validation($field) { return (string)($this->dd()[$field]['text_validation_type_or_show_slider_number'] ?? ''); }

    private function isCalc($field)
    {
        $a = (string)($this->dd()[$field]['field_annotation'] ?? '');
        return $this->ftype($field) === 'calc' || stripos($a, '@CALCTEXT') !== false || stripos($a, '@CALCDATE') !== false;
    }

    private function isExcluded($field)
    {
        return $this->isCalc($field) || in_array($this->ftype($field), ['file', 'descriptive'], true);
    }

    private function choices($field)
    {
        $type = $this->ftype($field);
        if ($type === 'yesno') return ['1' => 'Yes', '0' => 'No'];
        if ($type === 'truefalse') return ['1' => 'True', '0' => 'False'];
        if (!in_array($type, ['radio', 'dropdown', 'checkbox'], true)) return [];
        return $this->parseChoices($this->dd()[$field]['select_choices_or_calculations'] ?? '');
    }

    private function parseChoices($str)
    {
        $out = [];
        foreach (explode('|', (string)$str) as $part) {
            $part = trim($part);
            if ($part === '') continue;
            $pos = strpos($part, ',');
            if ($pos === false) { $out[$part] = $part; continue; }
            $out[trim(substr($part, 0, $pos))] = trim(strip_tags(html_entity_decode(substr($part, $pos + 1), ENT_QUOTES)));
        }
        return $out;
    }

    private function missingCodes()
    {
        $raw = $this->proj()->project['missing_data_codes'] ?? '';
        return $this->parseChoices(str_replace(["\r\n", "\n"], '|', (string)$raw));
    }

    private function plainLabel($field)
    {
        $l = trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode((string)($this->dd()[$field]['field_label'] ?? ''), ENT_QUOTES))));
        if (mb_strlen($l) > 120) $l = mb_substr($l, 0, 117) . '...';
        return $l === '' ? $field : $l;
    }

    private function effectiveInstance($event, $form, $instance)
    {
        $proj = $this->proj();
        $rep = $proj->isRepeatingEvent($event) || $proj->isRepeatingForm($event, $form);
        return $rep ? max(1, (int)$instance) : 1;
    }

    private function formInEvent($form, $event)
    {
        return in_array($form, $this->proj()->eventsForms[$event] ?? [], true);
    }

    private function eventsWithForm($form)
    {
        $out = [];
        foreach ($this->proj()->eventsForms as $event => $forms) if (in_array($form, $forms, true)) $out[] = (int)$event;
        return $out;
    }

    private function eventName($event)
    {
        if (!$this->proj()->longitudinal) return '';
        return (string)REDCap::getEventNames(false, true, $event);
    }

    private function renderAssets(array $cfg, $script)
    {
        $this->initializeJavascriptModuleObject();
        echo '<link rel="stylesheet" href="' . htmlspecialchars($this->getUrl('css/verify.css'), ENT_QUOTES) . '">';
        // Page settings (which include field labels from the data dictionary) go into an escaped
        // attribute, never into JavaScript source. verify.js reads them with JSON.parse.
        echo '<div id="bve-config" hidden data-config="' . $this->escape(json_encode($cfg)) . '"></div>';
        echo '<script>window.BVE_MODULE = ' . $this->getJavascriptModuleObjectName() . ';</script>';
        echo '<script src="' . htmlspecialchars($this->getUrl('js/common.js'), ENT_QUOTES) . '"></script>';
        echo '<script src="' . htmlspecialchars($this->getUrl($script), ENT_QUOTES) . '"></script>';
    }

    private function exitWithMessage($message)
    {
        http_response_code(403);
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Not saved</title></head>'
           . '<body style="font-family:sans-serif;max-width:640px;margin:60px auto;line-height:1.5">'
           . '<h2>Changes not saved</h2><p>' . htmlspecialchars($message, ENT_QUOTES) . '</p>'
           . '<p><a href="javascript:history.back()">Go back</a></p></body></html>';
        $this->exitAfterHook();
    }
}
