/* Blind Verification Entry: reviewer page. */
(function ($, B) {
  'use strict';
  var cfg = B.readConfig('bve-report-config');
  if (cfg) { cfg.module = window.BVE_MODULE; window.BVE_REPORT = cfg; }
  var M = window.BVE_REPORT && window.BVE_REPORT.module;
  if (!M) return;

  function fail(e) {
    B.dialog('Problem', B.text('p', e.message || String(e)), [{ text: 'OK', click: function () { $(this).dialog('close'); } }]);
  }

  $(document).on('click', '.bve-review', function () {
    var $tr = $(this).closest('tr');
    var key = { record: $tr.data('record'), event_id: $tr.data('event'), instance: $tr.data('instance'), field: $tr.data('field') };
    B.ajax(M, 'review_values', key).then(function (r) {
      B.resolveDialog({
        title: 'Review mismatch',
        intro: 'Check the source document and choose the correct value. Both forms will be updated and your choice and reason recorded.',
        label: r.label,
        first: r.first,
        second: r.second,
        firstName: 'First entry',
        secondName: 'Verification entry',
        secondChoiceText: 'The verification entry is correct',
        meta: r,
        reasonRequired: r.reasonRequired,
        submit: function (payload, close, showError) {
          B.ajax(M, 'resolve', $.extend({ review: 1 }, key, payload)).then(function () {
            close();
            $tr.fadeOut(300, function () { $tr.remove(); });
          }).catch(function (e) { showError(e.message || String(e)); });
        }
      });
    }).catch(fail);
  });

  /* ---------- Settled mismatches: filter + CSV ---------- */

  var settled = window.BVE_REPORT.settled || [];

  function matches(s) {
    var q = String($('#bve-settled-search').val() || '').toLowerCase().trim();
    var choice = $('#bve-settled-choice').val();
    var onlyChanged = $('#bve-settled-changed').prop('checked');
    if (choice && s.choice !== choice) return false;
    if (onlyChanged && !s.form1_changed) return false;
    if (!q) return true;
    return [s.record, s.event_name, s.field, s.label, s.by, s.reason, s.choice_text, s.when]
      .join(' ').toLowerCase().indexOf(q) !== -1;
  }

  function applyFilter() {
    var shown = 0;
    $('.bve-settled-row').each(function () {
      var ok = matches(settled[$(this).data('i')]);
      $(this).toggle(ok);
      if (ok) shown++;
    });
    $('#bve-settled-count').text(shown === settled.length ? '' : 'Showing ' + shown + ' of ' + settled.length);
  }
  $(document).on('input change', '#bve-settled-search, #bve-settled-choice, #bve-settled-changed', applyFilter);

  function csvCell(v) {
    v = v == null ? '' : String(v);
    if (/^[=+\-@\t\r]/.test(v)) v = "'" + v; // keep spreadsheet apps from treating text as a formula
    return /[",\r\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v;
  }

  $(document).on('click', '#bve-settled-csv', function () {
    var lng = window.BVE_REPORT.longitudinal;
    var head = ['When', 'Record'].concat(lng ? ['Event'] : []).concat(
      ['Instance', 'Form', 'Field', 'Field label', 'Outcome', 'Form 1 changed', 'Settled by', 'Role', 'Reason']);
    var lines = [head.map(csvCell).join(',')];
    settled.filter(matches).forEach(function (s) {
      var row = [s.when, s.record].concat(lng ? [s.event_name] : []).concat(
        [s.instance, s.form, s.field, s.label, s.choice_text, s.form1_changed ? 'Yes' : 'No', s.by, s.role, s.reason]);
      lines.push(row.map(csvCell).join(','));
    });
    var blob = new Blob(['﻿' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'verification_settled_mismatches_pid' + window.BVE_REPORT.projectId + '.csv';
    document.body.appendChild(a); a.click(); a.remove();
  });

  /* ---------- Clear verification history ---------- */

  $(document).on('click', '#bve-clear-history', function () {
    var R = window.BVE_REPORT;
    var $b = $('<div></div>');
    $b.append(B.text('p', 'This permanently removes this project\u2019s verification history: mismatch attempts, settled mismatches and their reasons, resets, locks, and who entered each form. It can\u2019t be undone. A note recording that you cleared it will be kept.'));
    if (R.production) {
      $b.append(B.text('p', 'This project is in ' + R.projectStatus + '. Clearing now deletes a real audit trail. It also unlocks every first entry form and forgets who entered them, so the same person could then verify their own entry.', 'bve-error'));
    }
    if (R.hasSettled) {
      $b.append($('<p></p>').append($('<a href="#"></a>').text('Download the Settled mismatches CSV first').on('click', function (e) {
        e.preventDefault(); $('#bve-settled-csv').trigger('click');
      })));
    }
    $b.append(B.text('label', 'Type the project ID (' + R.projectId + ') to confirm:', 'bve-reason-label'));
    var $in = $('<input type="text" class="x-form-text x-form-field" size="10" autocomplete="off">');
    $b.append($in);
    var $err = $('<div class="bve-error" style="display:none"></div>');
    $b.append($err);
    var $d = B.dialog('Clear verification history?', $b, [
      {
        text: 'Clear history',
        'class': 'bve-save',
        click: function () {
          if ($.trim($in.val()) !== String(R.projectId)) { $err.text('The project ID doesn\u2019t match.').show(); return; }
          var $btn = $d.closest('.ui-dialog').find('.bve-save').prop('disabled', true);
          B.ajax(M, 'clear_history', { confirm: $.trim($in.val()) }).then(function (r) {
            $d.dialog('close');
            B.dialog('History cleared', B.text('p', r.removed + ' log entries were removed.'), [{ text: 'OK', click: function () { location.reload(); } }]);
          }).catch(function (e) { $btn.prop('disabled', false); $err.text(e.message || String(e)).show(); });
        }
      },
      { text: 'Cancel', click: function () { $(this).dialog('close'); } }
    ]);
  });

  $(document).on('click', '.bve-unlock', function () {
    var $tr = $(this).closest('tr');
    var payload = { record: $tr.data('record'), event_id: $tr.data('event'), instance: $tr.data('instance'), form: $tr.data('form') };
    B.dialog('Unlock first entry form?', B.text('p', 'Unlock "' + payload.form + '" for record ' + payload.record + '? It will lock again the next time verification entry happens for this record.'), [
      {
        text: 'Unlock',
        click: function () {
          var $d = $(this);
          B.ajax(M, 'unlock', payload).then(function () {
            $d.dialog('close');
            $tr.fadeOut(300, function () { $tr.remove(); });
          }).catch(function (e) { $d.dialog('close'); fail(e); });
        }
      },
      { text: 'Cancel', click: function () { $(this).dialog('close'); } }
    ]);
  });
})(jQuery, window.BVE);
