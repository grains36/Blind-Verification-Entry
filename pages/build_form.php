<?php
namespace BlindVerificationEntry\BlindVerificationEntry;

use REDCap;

/** @var BlindVerificationEntry $module */

$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };

if (!$module->hasDesignRights()) {
    echo '<div class="red">You need Project Design rights to use this page.</div>';
    return;
}

$targets = $module->getTargetForms();
$forms = REDCap::getInstrumentNames();
$module->initializeJavascriptModuleObject();
?>
<link rel="stylesheet" href="<?= $h($module->getUrl('css/verify.css')) ?>">
<div class="projhdr"><i class="fas fa-clone"></i> Build Verification Form</div>
<div class="bve-report" style="max-width:760px">
    <p>This creates a copy of a first entry form with every field renamed and tagged with <code>@VERIFY-ENTRY</code>.
       You get your <b>full</b> data dictionary with the new form added at the end. Upload it on the
       Data Dictionary page (in Draft Mode if the project is in production).</p>
    <ul>
        <li>Calculated, <code>@CALCTEXT</code>, <code>@CALCDATE</code> and file fields are left out. Calculations update on their own once their inputs are verified.</li>
        <li>Branching logic is rewritten to use the new form's fields.</li>
        <li>Other action tags are dropped so nothing pre-fills or shows first entry values.</li>
        <li>For longitudinal projects, assign the new form to the same events afterward.</li>
    </ul>

    <table class="bve-table" style="width:auto">
        <tr><th>First entry form</th><td>
            <select id="bve-source" class="x-form-text x-form-field">
                <?php foreach ($forms as $name => $label): if (isset($targets[$name])) continue; ?>
                    <option value="<?= $h($name) ?>"><?= $h($label) ?> (<?= $h($name) ?>)</option>
                <?php endforeach; ?>
            </select>
        </td></tr>
        <tr><th>Field name suffix</th><td><input id="bve-suffix" class="x-form-text x-form-field" value="_v2" size="10"></td></tr>
        <tr><th>New form name</th><td><input id="bve-newform" class="x-form-text x-form-field" size="30"></td></tr>
    </table>
    <button type="button" id="bve-build" class="btn btn-sm btn-primaryrc"><i class="fas fa-download"></i> Download data dictionary</button>
    <div id="bve-build-result" style="margin-top:12px"></div>
</div>

<script>
(function ($) {
    var M = <?= $module->getJavascriptModuleObjectName() ?>;
    var $src = $('#bve-source'), $new = $('#bve-newform');
    function suggest() { $new.val(($src.val() || 'form') + '_verify'); }
    $src.on('change', suggest); suggest();

    $('#bve-build').on('click', function () {
        var $out = $('#bve-build-result').empty();
        Promise.resolve(M.ajax('build_dictionary', {
            source_form: $src.val(), suffix: $('#bve-suffix').val(), new_form: $new.val()
        })).then(function (r) {
            if (r.error) throw new Error(r.error);
            var blob = new Blob(['﻿' + r.csv], { type: 'text/csv;charset=utf-8' });
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob); a.download = r.filename;
            document.body.appendChild(a); a.click(); a.remove();
            $out.append($('<p class="darkgreen">').text('Downloaded ' + r.filename + ' with ' + r.copied + ' verification fields added.'));
            if (r.warnings && r.warnings.length) {
                var $ul = $('<ul>');
                r.warnings.forEach(function (w) { $ul.append($('<li class="bve-issue">').text(w)); });
                $out.append($ul);
            }
        }).catch(function (e) {
            $out.append($('<p class="red">').text(e.message || String(e)));
        });
    });
})(jQuery);
</script>
