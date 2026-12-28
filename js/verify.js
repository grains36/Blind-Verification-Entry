/* Blind Verification Entry: data entry form behavior. */
(function ($, B) {
  'use strict';
  var C = B.readConfig('bve-config');
  if (!C) return;
  C.module = window.BVE_MODULE;

  var M = C.module;
  var last = {};        // field -> last value sent for comparison
  var queue = [];
  var busy = false;
  var suppress = false; // true while the module sets a value itself
  var saveCleared = false;

  $(function () {
    if (C.mode === 'locked') return lockForm(C.lockMessage, 'locked');
    if (C.mode !== 'target') return;
    if (C.blockedMessage) return lockForm(C.blockedMessage, 'blocked');
    if (C.verified) {
      var v = C.verified;
      banner('verified', '\u2713 Form verified' + (v.when ? ' on ' + v.when + (v.by ? ' by ' + v.by : '') : '') +
        (v.count === 1 ? '. The checked field matches the first entry.' : '. All ' + v.count + ' checked fields match the first entry.'));
    } else {
      banner('info', 'Verification entry: each value you enter is checked against the first entry. You won\u2019t see the first entry unless a value still doesn\u2019t match after a re-check.');
    }
    Object.keys(C.fields).forEach(function (f) { last[f] = getValue(f); bind(f); });

    if (C.noFirstEntry && C.noFirstEntry.length) {
      banner('locked', 'The first entry (' + C.noFirstEntry.join(', ') + ') for this record hasn\u2019t been entered, or was deleted. ' +
        'Values on this form can\u2019t be checked until it is entered.');
    }

    // Saved values that no longer match (e.g. the first entry was changed after verification).
    var open = (C.openFields || []).filter(function (f) { return C.fields[f]; });
    if (C.resetNote || open.length) {
      var msg = (C.resetNote ? C.resetNote + ' ' : '') +
        (open.length
          ? 'These fields no longer match the first entry: ' + open.map(function (f) { return C.fields[f].label; }).join('; ') +
            '. Check each one against the source document. They’ll be re-checked as you move through them.'
          : 'All fields still match the first entry. Review the form and mark it complete again.');
      banner('locked', msg);
      open.forEach(function (f) {
        mark(f, 'open');
        last[f] = null; // force a check the next time focus passes through the field, even if unchanged
      });
    }
    wrapSave();
  });

  /* ---------- page helpers ---------- */

  function banner(kind, msg) {
    var $b = $('<div class="bve-banner"></div>').addClass('bve-banner-' + kind).text(msg);
    var $anchor = $('#questiontable');
    if ($anchor.length) $anchor.before($b); else $('#form').prepend($b);
  }

  function lockForm(msg, kind) {
    banner(kind, msg);
    $('#questiontable').find('input, select, textarea, button').not('[type=hidden]').prop('disabled', true);
    $('#__SUBMITBUTTONS__-tr, #__DELETEBUTTONS__-tr, #formSaveTip, .formSaveTip').hide();
    $('#questiontable a.ui-datepicker-trigger, #questiontable .ui-datepicker-trigger').hide();
  }

  function isRadio(t) { return t === 'radio' || t === 'yesno' || t === 'truefalse'; }

  function getValue(f) {
    var t = C.fields[f].type;
    if (t === 'checkbox') {
      return $('input[name="__chkn__' + f + '"]:checked').map(function () { return $(this).attr('code'); }).get().sort().join(',');
    }
    var $el = $('[name="' + f + '"]').first();
    var v = $el.length ? $el.val() : '';
    return v == null ? '' : String(v).trim();
  }

  function setValue(f, v) {
    var t = C.fields[f].type;
    v = v == null ? '' : String(v);
    suppress = true;
    try {
      if (t === 'checkbox') {
        var want = v === '' ? [] : v.split(',');
        $('input[name="__chkn__' + f + '"]').each(function () {
          var on = want.indexOf($(this).attr('code')) !== -1;
          if (this.checked !== on) $(this).trigger('click');
        });
      } else if (isRadio(t)) {
        if (v === '') {
          if (typeof window.radioResetVal === 'function') window.radioResetVal(f, 'form');
          else { $('input[name="' + f + '___radio"]').prop('checked', false); $('[name="' + f + '"]').val(''); }
        } else {
          $('input[name="' + f + '___radio"]').filter(function () { return this.value === v; }).trigger('click');
        }
      } else if (t === 'slider') {
        var $sl = $('#' + f + '-tr').find('.ui-slider').first();
        if (v === '') {
          if (typeof window.resetSlider === 'function') window.resetSlider(f);
          $('[name="' + f + '"]').val('');
          if ($sl.length) $sl.find('.ui-slider-handle').hide();
        } else {
          $('[name="' + f + '"]').val(v);
          if ($sl.length) { $sl.find('.ui-slider-handle').show(); $sl.slider('value', Number(v)); }
        }
      } else if ($('select[name="' + f + '"]').length) {
        var $s = $('select[name="' + f + '"]').val(v).trigger('change');
        var $ac = $('#rc-ac-input_' + f);
        if ($ac.length) $ac.val(v === '' ? '' : $s.find('option:selected').text());
      } else {
        $('[name="' + f + '"]').val(v).trigger('change').trigger('blur');
      }
    } finally {
      suppress = false;
    }
    last[f] = getValue(f);
  }

  function focusField(f) {
    var t = C.fields[f].type;
    var $el = t === 'checkbox' ? $('input[name="__chkn__' + f + '"]').first()
      : isRadio(t) ? $('input[name="' + f + '___radio"]').first()
      : $('[name="' + f + '"]').filter(':visible').first();
    if ($el.length) $el.trigger('focus');
  }

  function mark(f, status) {
    var $row = $('#' + f + '-tr');
    $row.find('.bve-mark').remove();
    var text = { ok: '✓ Matches first entry', open: 'Re-check needed', flagged: 'Flagged for reviewer', error: 'Could not check',
      nofirst: 'No first entry to check against', notentered: 'Not entered yet' }[status];
    if (!text) return;
    var cls = status === 'notentered' ? 'nofirst' : status; // same grey style
    var $m = $('<span class="bve-mark"></span>').addClass('bve-mark-' + cls).text(text);
    var $cell = $row.find('td.data, td.data_matrix').last();
    ($cell.length ? $cell : $row.find('td').last()).append($m);
  }

  /* ---------- change detection ---------- */

  function bind(f) {
    var t = C.fields[f].type;
    var row = '#' + f + '-tr';

    // Every field: check once focus leaves the field's row. This catches widgets
    // (autocomplete, slider, date picker, "Today"/"Now" buttons) that set values
    // without a change event. Checkboxes rely on this alone so one isn't checked per box.
    $(document).on('focusout', row, function () {
      setTimeout(function () {
        var el = document.getElementById(f + '-tr');
        if (el && !el.contains(document.activeElement)) changed(f);
      }, 60);
    });
    if (t === 'checkbox') return;

    if (isRadio(t)) {
      $(document).on('change', 'input[name="' + f + '___radio"]', function () { later(f); });
      return;
    }
    // Read the value a moment after the change, so REDCap's on-blur reformatting
    // (e.g. 2/3/1980 -> 02-03-1980) has already happened.
    $(document).on('change', '[name="' + f + '"]', function () { later(f); });
    $(document).on('autocompleteselect autocompletechange change', '#rc-ac-input_' + f, function () { later(f); });
    if (t === 'slider') {
      $(document).on('slidestop slidechange', row, function () { later(f); });
    }
  }

  function later(f) { setTimeout(function () { changed(f); }, 60); }

  function changed(f) {
    if (suppress) return;
    var v = getValue(f);
    if (last[f] === v) return;
    last[f] = v;
    saveCleared = false;
    if (queue.indexOf(f) === -1) queue.push(f);
    pump();
  }

  function pump() {
    if (busy || !queue.length) return;
    busy = true;
    compare(queue.shift());
  }

  function done() { busy = false; pump(); }

  function base(f, extra) {
    return $.extend({ record: C.record, event_id: C.event_id, instance: C.instance, form: C.form, field: f }, extra || {});
  }

  /* ---------- comparison flow ---------- */

  function compare(f) {
    B.ajax(M, 'compare', base(f, { value: getValue(f) })).then(function (r) {
      if (r.status === 'match') { mark(f, 'ok'); return done(); }
      if (r.status === 'no_first_entry') { mark(f, 'nofirst'); return done(); }
      if (r.status === 'not_entered') { mark(f, null); return done(); } // blank: nothing to check yet
      if (r.status === 'invalid') { mark(f, null); return done(); } // REDCap shows its own message
      if (r.status === 'recheck') { mark(f, 'open'); return showRecheck(f); }
      if (r.status === 'flagged') { mark(f, 'flagged'); return showFlagged(f); }
      if (r.status === 'reveal') { mark(f, 'open'); return showReveal(f, r); }
      done();
    }).catch(function (e) {
      mark(f, 'error');
      B.dialog('Verification problem', B.text('p', e.message || String(e)), [{ text: 'OK', click: function () { $(this).dialog('close'); } }]);
      done();
    });
  }

  function showRecheck(f) {
    var label = C.fields[f].label;
    var $b = $('<div></div>')
      .append(B.text('p', 'Your entry for “' + label + '” doesn’t match the first entry.', 'bve-strong'))
      .append(B.text('p', 'Look at the source document again and re-enter the value.'));
    B.dialog('Please re-check this value', $b, [{
      text: 'Re-enter value',
      click: function () {
        $(this).dialog('close');
        setValue(f, '');
        last[f] = '';
        focusField(f);
        done();
      }
    }]);
  }

  function showFlagged(f) {
    var $b = $('<div></div>')
      .append(B.text('p', 'Your entry for “' + C.fields[f].label + '” still doesn’t match the first entry.'))
      .append(B.text('p', 'It has been flagged for a reviewer. Your entry has been kept as you typed it. You can carry on with the form.'));
    B.dialog('Flagged for review', $b, [{ text: 'Continue', click: function () { $(this).dialog('close'); done(); } }]);
  }

  function showReveal(f, r) {
    B.resolveDialog({
      title: 'Values still don’t match',
      intro: 'Check the source document and choose the correct value. Your choice and reason are recorded.',
      label: r.label,
      first: r.first,
      second: r.second,
      secondName: 'Your entry',
      secondChoiceText: 'My entry is correct',
      meta: r,
      reasonRequired: r.reasonRequired,
      submit: function (payload, close, showError) {
        B.ajax(M, 'resolve', base(f, $.extend({ value: getValue(f) }, payload))).then(function (res) {
          close();
          setValue(f, res.display);
          mark(f, 'ok');
          done();
        }).catch(function (e) { showError(e.message || String(e)); });
      }
    });
  }

  /* ---------- troubleshooting: run BVE.debug('field_name') in the browser console ---------- */

  B.debug = function (f) {
    var row = document.getElementById(f + '-tr');
    var info = {
      configured: !!C.fields[f],
      type: C.fields[f] && C.fields[f].type,
      rowFound: !!row,
      valueRead: C.fields[f] ? getValue(f) : null,
      lastCompared: last[f],
      elementsNamed: $('[name="' + f + '"]').map(function () { return this.tagName + '[' + (this.type || '') + ']=' + JSON.stringify($(this).val()); }).get(),
      autocompleteBox: $('#rc-ac-input_' + f).length ? $('#rc-ac-input_' + f).val() : '(none)',
      sliderWidget: row ? $(row).find('.ui-slider').length : 0
    };
    console.log('BVE debug', f, info);
    return info;
  };

  /* ---------- check on save ---------- */

  function wrapSave() {
    if (typeof window.dataEntrySubmit !== 'function') return;
    var orig = window.dataEntrySubmit;
    window.dataEntrySubmit = function () {
      var self = this, args = arguments;
      if (isDeleteRequest(args[0])) return orig.apply(self, args); // "Delete data for this form": not a save
      if (saveCleared) return orig.apply(self, args);
      if (busy) return false; // a verification pop-up is open
      var values = {};
      Object.keys(C.fields).forEach(function (f) { values[f] = getValue(f); });
      B.ajax(M, 'check_all', { record: C.record, event_id: C.event_id, instance: C.instance, form: C.form, values: values })
        .then(function (r) {
          var open = (r.mismatches || []).filter(function (m) { return !m.flagged; });
          if (!open.length) { saveCleared = true; return orig.apply(self, args); }
          showSaveWarning(open, function () { saveCleared = true; orig.apply(self, args); });
        })
        .catch(function () { saveCleared = true; orig.apply(self, args); }); // never block saving on a module error
      return false;
    };
  }

  function isDeleteRequest(a) {
    var name = typeof a === 'string' ? a : (a && (a.name || a.id || (a.getAttribute && a.getAttribute('name')))) || '';
    return /delete/i.test(String(name));
  }

  function statusSetToComplete() {
    return String($('select[name="' + C.form + '_complete"]').val() || '') === '2';
  }

  function showSaveWarning(open, proceed) {
    var blank = open.filter(function (m) { return m.blank; });
    var differ = open.filter(function (m) { return !m.blank; });
    var $b = $('<div></div>');
    function list(title, items) {
      if (!items.length) return;
      var $ul = $('<ul></ul>');
      items.forEach(function (m) { $ul.append(B.text('li', m.label)); });
      $b.append(B.text('p', title, 'bve-strong')).append($ul);
    }
    list(differ.length === 1 ? 'Doesn\u2019t match the first entry:' : 'Don\u2019t match the first entry:', differ);
    list(blank.length === 1 ? 'Not entered yet:' : 'Not entered yet:', blank);
    $b.append(B.text('p', 'If you save anyway, these will show as open mismatches on the Entry Verification page until they\u2019re entered and checked.', 'bve-muted'));
    if (!C.keepStatus && statusSetToComplete()) {
      $b.append(B.text('p', 'The form will be saved as Incomplete. It can only be Complete when every checked field matches.', 'bve-strong'));
    }

    B.dialog('Not everything is verified yet', $b, [
      {
        text: 'Return to the form',
        click: function () {
          $(this).dialog('close');
          // Mark the fields and go to the first one. Nothing is checked until the verifier
          // enters or leaves each field, so there's no chain of pop-ups.
          differ.forEach(function (m) { if (C.fields[m.field]) { mark(m.field, 'open'); last[m.field] = null; } });
          blank.forEach(function (m) { if (C.fields[m.field]) mark(m.field, 'notentered'); });
          var first = (differ[0] || blank[0] || {}).field;
          if (first && C.fields[first]) {
            var row = document.getElementById(first + '-tr');
            if (row && row.scrollIntoView) row.scrollIntoView({ block: 'center' });
            if (!differ.length) focusField(first); // for a mismatch, let them read the badge before re-checking
          }
        }
      },
      { text: 'Save anyway', click: function () { $(this).dialog('close'); proceed(); } }
    ]);
  }
})(jQuery, window.BVE);
