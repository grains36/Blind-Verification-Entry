<?php
namespace BlindVerificationEntry\BlindVerificationEntry;

/** @var BlindVerificationEntry $module */

$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };

if (!$module->canReview()) {
    echo '<div class="red">You need Project Design rights, or to be listed as a verification reviewer in the module settings, to view this page.</div>';
    return;
}

$r = $module->getReport();
$module->initializeJavascriptModuleObject();
$statCols = [
    'mismatch' => 'Mismatches',
    'recheck_fixed' => 'Fixed on re-check',
    'first_correct' => 'First entry was right',
    'second_correct' => 'Second entry was right',
    'neither' => 'Neither was right',
    'flagged' => 'Flagged',
];
?>
<link rel="stylesheet" href="<?= $h($module->getUrl('css/verify.css')) ?>">
<div class="bve-report projhdr"><i class="fas fa-check-double"></i> Entry Verification</div>
<div class="bve-report">

<p>Mismatches between first entry and verification forms, how they were settled, and which first entry forms are locked.
Data values are never stored in the module's logs. Value changes appear in REDCap's own Logging page.
<?php if ($module->hasDesignRights()): ?>
    <a href="<?= $h($module->getUrl('pages/build_form.php')) ?>">Build a verification form</a>
<?php endif; ?>
</p>

<h4>Setup</h4>
<?php if (!$r['setup']): ?>
    <p class="bve-empty">No verification forms yet. Add <code>@VERIFY-ENTRY="first_entry_field"</code> to fields on a second form, or use <b>Build Verification Form</b>.</p>
<?php else: ?>
    <table class="bve-table">
        <tr><th>Verification form</th><th>Checks against</th><th class="bve-num">Fields</th></tr>
        <?php foreach ($r['setup'] as $s): ?>
            <tr><td><?= $h($s['target']) ?></td><td><?= $h(implode(', ', $s['sources'])) ?></td><td class="bve-num"><?= (int)$s['fields'] ?></td></tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>
<?php foreach ($r['issues'] as $i): ?>
    <div class="bve-issue"><i class="fas fa-exclamation-triangle"></i> <?= $h($i) ?></div>
<?php endforeach; ?>
<?php if ($r['blinding']): ?>
    <p class="bve-issue"><i class="fas fa-eye"></i> <b>Blinding:</b> these users can see a first entry form <i>and</i> edit its verification form. Set the first entry form to <i>No Access</i> for verifiers in User Rights:</p>
    <ul>
        <?php foreach ($r['blinding'] as $b): ?>
            <li><?= $h($b['user']) ?>: <?= $h($b['source']) ?> &rarr; <?= $h($b['target']) ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<h4>Open mismatches (<?= count($r['discrepancies']) ?>)</h4>
<?php if (!$r['discrepancies']): ?>
    <p class="bve-empty">None. Every saved verification form matches its first entry.</p>
<?php else: ?>
    <table class="bve-table" id="bve-discrepancies">
        <tr><th>Record</th><?php if ($r['longitudinal']): ?><th>Event</th><?php endif; ?><th>Instance</th><th>Form</th><th>Field</th><th>Status</th><th></th></tr>
        <?php foreach ($r['discrepancies'] as $d): ?>
            <tr data-record="<?= $h($d['record']) ?>" data-event="<?= (int)$d['event'] ?>" data-instance="<?= (int)$d['instance'] ?>" data-field="<?= $h($d['field']) ?>">
                <td><a href="<?= $h($d['url']) ?>"><?= $h($d['record']) ?></a></td>
                <?php if ($r['longitudinal']): ?><td><?= $h($d['event_name']) ?></td><?php endif; ?>
                <td><?= (int)$d['instance'] ?></td>
                <td><?= $h($d['form']) ?></td>
                <?php if ($d['kind'] === 'no_first_entry'): ?>
                    <td><i><?= $h($d['label']) ?></i></td>
                    <td><span class="bve-tag">No first entry</span></td>
                    <td></td>
                <?php else: ?>
                    <td><?= $h($d['label']) ?> <span class="bve-muted">[<?= $h($d['field']) ?>]</span></td>
                    <td><?= $d['flagged'] ? '<span class="bve-tag">Flagged</span>' : 'Saved without settling' ?></td>
                    <td><button type="button" class="btn btn-xs btn-defaultrc bve-review">Review</button></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>

<h4>Settled mismatches (<?= count($r['settled']) ?>)</h4>
<?php if (!$r['settled']): ?>
    <p class="bve-empty">None yet.</p>
<?php else: ?>
    <p class="bve-muted">This audit trail is kept in the module's own log, separate from REDCap's Logging page. Newest first.</p>
    <div class="bve-filters">
        <input type="search" id="bve-settled-search" class="x-form-text x-form-field" placeholder="Filter by record, field, user or reason" size="40">
        <select id="bve-settled-choice" class="x-form-text x-form-field">
            <option value="">All outcomes</option>
            <option value="first">First entry was right</option>
            <option value="second">Second entry was right</option>
            <option value="new">Neither; new value entered</option>
        </select>
        <label><input type="checkbox" id="bve-settled-changed"> Only where form 1 was changed</label>
        <button type="button" id="bve-settled-csv" class="btn btn-xs btn-defaultrc"><i class="fas fa-file-csv"></i> Download CSV</button>
        <span id="bve-settled-count" class="bve-muted"></span>
    </div>
    <table class="bve-table" id="bve-settled">
        <tr>
            <th>When</th><th>Record</th><?php if ($r['longitudinal']): ?><th>Event</th><?php endif; ?><th>Instance</th>
            <th>Field</th><th>Outcome</th><th>Form 1 changed</th><th>By</th><th>Reason</th>
        </tr>
        <?php foreach ($r['settled'] as $i => $s): ?>
            <tr class="bve-settled-row" data-i="<?= (int)$i ?>">
                <td style="white-space:nowrap"><?= $h($s['when']) ?></td>
                <td><?= $h($s['record']) ?></td>
                <?php if ($r['longitudinal']): ?><td><?= $h($s['event_name']) ?></td><?php endif; ?>
                <td><?= (int)$s['instance'] ?></td>
                <td><?= $h($s['label']) ?> <span class="bve-muted">[<?= $h($s['field']) ?>]</span></td>
                <td><?= $h($s['choice_text']) ?></td>
                <td><?= $s['form1_changed'] ? 'Yes' : 'No' ?></td>
                <td><?= $h($s['by']) ?> <span class="bve-muted">(<?= $h($s['role']) ?>)</span></td>
                <td><?= $s['reason'] === '' ? '<span class="bve-muted">(none given)</span>' : nl2br($h($s['reason'])) ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>

<h4>Verification forms reset (<?= count($r['resets']) ?>)</h4>
<?php if (!$r['resets']): ?>
    <p class="bve-empty">None.</p>
<?php else: ?>
    <p class="bve-muted">A verification form is set back to Incomplete when its first entry form is saved after being unlocked. Newest first.</p>
    <table class="bve-table">
        <tr><th>When</th><th>Record</th><?php if ($r['longitudinal']): ?><th>Event</th><?php endif; ?><th>Instance</th><th>Verification form</th><th>First entry form changed</th><th>Status before</th><th>Changed by</th></tr>
        <?php foreach ($r['resets'] as $x): ?>
            <tr>
                <td style="white-space:nowrap"><?= $h($x['when']) ?></td>
                <td><?= $h($x['record']) ?></td>
                <?php if ($r['longitudinal']): ?><td><?= $h($x['event_name']) ?></td><?php endif; ?>
                <td><?= (int)$x['instance'] ?></td>
                <td><?= $h($x['form']) ?></td>
                <td><?= $h($x['source_form']) ?></td>
                <td><?= $h($x['prev_status']) ?></td>
                <td><?= $h($x['by']) ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>

<h4>Deleted forms (<?= count($r['deleted']) ?>)</h4>
<?php if (!$r['deleted']): ?>
    <p class="bve-empty">None.</p>
<?php else: ?>
    <p class="bve-muted">REDCap doesn't tell modules about deletions. Deletions made with <i>Delete data for this form</i> are recorded with who did it. Anything else (a whole record deleted, the API, a data import) is only noticed when the form is next opened, so the time shown is when it was noticed and the user is unknown. REDCap's own Logging page has the full record. Newest first.</p>
    <table class="bve-table">
        <tr><th>When</th><th>Record</th><?php if ($r['longitudinal']): ?><th>Event</th><?php endif; ?><th>Instance</th><th>Form</th><th>Type</th><th>How</th><th>By</th></tr>
        <?php foreach ($r['deleted'] as $x): ?>
            <tr>
                <td style="white-space:nowrap"><?= $h($x['when']) ?></td>
                <td><?= $h($x['record']) ?></td>
                <?php if ($r['longitudinal']): ?><td><?= $h($x['event_name']) ?></td><?php endif; ?>
                <td><?= (int)$x['instance'] ?></td>
                <td><?= $h($x['form']) ?></td>
                <td><?= $h($x['kind']) ?></td>
                <td><?= $h($x['how']) ?></td>
                <td><?= $h($x['by']) ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>

<h4>Locked first entry forms (<?= count($r['locks']) ?>)</h4>
<?php if (!$r['locks']): ?>
    <p class="bve-empty">None.</p>
<?php else: ?>
    <p class="bve-muted">A lock is released automatically if the first entry form, its verification form, or the record is deleted. Unlocking lets someone edit the first entry form. It locks again the next time verification entry happens for that record. Saving the unlocked form sets its verification form back to Incomplete.</p>
    <table class="bve-table">
        <tr><th>Record</th><?php if ($r['longitudinal']): ?><th>Event</th><?php endif; ?><th>Instance</th><th>Form</th><th>Locked</th><th>By</th><th></th></tr>
        <?php foreach ($r['locks'] as $l): ?>
            <tr data-record="<?= $h($l['record']) ?>" data-event="<?= (int)$l['event'] ?>" data-instance="<?= (int)$l['instance'] ?>" data-form="<?= $h($l['form']) ?>">
                <td><?= $h($l['record']) ?></td>
                <?php if ($r['longitudinal']): ?><td><?= $h($l['event_name']) ?></td><?php endif; ?>
                <td><?= (int)$l['instance'] ?></td>
                <td><?= $h($l['form']) ?></td>
                <td><?= $h($l['since']) ?></td>
                <td><?= $h($l['by']) ?></td>
                <td><button type="button" class="btn btn-xs btn-defaultrc bve-unlock">Unlock</button></td>
            </tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>

<?php foreach (['byField' => 'Activity by field', 'byUser' => 'Activity by verifier'] as $key => $title): ?>
    <h4><?= $h($title) ?></h4>
    <?php if (!$r[$key]): ?>
        <p class="bve-empty">No verification activity yet.</p>
    <?php else: ?>
        <table class="bve-table">
            <tr><th><?= $key === 'byField' ? 'Field' : 'User' ?></th><?php foreach ($statCols as $label): ?><th class="bve-num"><?= $h($label) ?></th><?php endforeach; ?></tr>
            <?php foreach ($r[$key] as $name => $counts): ?>
                <tr><td><?= $h($name) ?></td><?php foreach (array_keys($statCols) as $c): ?><td class="bve-num"><?= (int)$counts[$c] ?></td><?php endforeach; ?></tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
<?php endforeach; ?>
<p class="bve-muted">"Mismatches" counts first-time mismatches. "Fixed on re-check" usually means a typo by the verifier. "First entry was right" / "Second entry was right" show which entry had the error when values were revealed.</p>

<h4>Verification history</h4>
<?php if ($r['historyClears']): ?>
    <table class="bve-table" style="width:auto">
        <tr><th>History cleared</th><th>By</th><th>Project status then</th><th class="bve-num">Entries removed</th></tr>
        <?php foreach ($r['historyClears'] as $hc): ?>
            <tr><td><?= $h($hc['when']) ?></td><td><?= $h($hc['by']) ?></td><td><?= $h($hc['status']) ?></td><td class="bve-num"><?= (int)$hc['count'] ?></td></tr>
        <?php endforeach; ?>
    </table>
<?php else: ?>
    <p class="bve-muted">The verification history has never been cleared.</p>
<?php endif; ?>
<?php if ($r['clearPermission']['allowed']): ?>
    <p>Clearing removes everything this module has logged for the project: mismatch attempts, settled mismatches and reasons, resets, locks, and who entered each form. Your project data, settings and <code>@VERIFY-ENTRY</code> tags aren't touched. Use it to remove test entries, for example before moving to production.</p>
    <button type="button" id="bve-clear-history" class="btn btn-xs btn-danger"><i class="fas fa-eraser"></i> Clear verification history</button>
<?php else: ?>
    <p class="bve-muted"><?= $h($r['clearPermission']['reason']) ?></p>
<?php endif; ?>
</div>

<?php
// Page data (settled mismatches include free-text reasons) goes into an escaped attribute,
// never into JavaScript source. report.js reads it with JSON.parse.
$reportConfig = [
    'longitudinal' => (bool)$r['longitudinal'],
    'settled' => $r['settled'],
    'projectId' => (int)$module->getProjectId(),
    'production' => (bool)$r['clearPermission']['production'],
    'projectStatus' => (string)$r['projectStatus'],
    'hasSettled' => !empty($r['settled']),
];
?>
<div id="bve-report-config" hidden data-config="<?= $module->escape(json_encode($reportConfig)) ?>"></div>
<script>window.BVE_MODULE = <?= $module->getJavascriptModuleObjectName() ?>;</script>
<script src="<?= $h($module->getUrl('js/common.js')) ?>"></script>
<script src="<?= $h($module->getUrl('js/report.js')) ?>"></script>
