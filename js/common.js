/* Blind Verification Entry: shared dialog helpers (jQuery UI is provided by REDCap). */
window.BVE = window.BVE || {};
(function (B, $) {
  'use strict';

  B.dialog = function (title, $body, buttons, opts) {
    var $d = $('<div class="bve-dialog"></div>').append($body);
    $d.dialog($.extend({
      title: title,
      modal: true,
      width: 520,
      closeOnEscape: false,
      buttons: buttons,
      open: function () { $(this).closest('.ui-dialog').addClass('bve-no-close'); },
      close: function () { $(this).dialog('destroy').remove(); }
    }, opts || {}));
    return $d;
  };

  B.text = function (tag, text, cls) {
    return $('<' + tag + '>').text(text).addClass(cls || '');
  };

  /**
   * Reconciliation dialog.
   * o: { title, intro, label, first:{label}, second:{label}, firstName, secondName,
   *      meta:{type, choices:[[code,label]], formatHint}, submit(payload, close, showError) }
   */
  B.resolveDialog = function (o) {
    var meta = o.meta || {};
    var $body = $('<div class="bve-resolve"></div>');
    $body.append(B.text('p', o.intro));
    var $t = $('<table class="bve-values"></table>');
    $t.append($('<tr>').append(B.text('th', 'Field'), B.text('td', o.label)));
    $t.append($('<tr>').append(B.text('th', o.firstName || 'First entry'), B.text('td', o.first.label)));
    $t.append($('<tr>').append(B.text('th', o.secondName || 'Second entry'), B.text('td', o.second.label)));
    $body.append($t);

    var name = 'bve-choice-' + Date.now();
    var opts = [
      ['first', 'The first entry is correct'],
      ['second', o.secondChoiceText || 'The second entry is correct'],
      ['new', 'Neither is correct. The correct value is:']
    ];
    var $choices = $('<div class="bve-choices"></div>');
    opts.forEach(function (c) {
      $choices.append($('<label class="bve-choice"></label>').append(
        $('<input type="radio">').attr({ name: name, value: c[0] }), ' ', document.createTextNode(c[1])));
    });
    $body.append($choices);

    var $new = $('<div class="bve-new" style="display:none"></div>');
    var choiceList = meta.choices || [];
    if (meta.type === 'checkbox') {
      choiceList.forEach(function (c) {
        $new.append($('<label class="bve-choice"></label>').append(
          $('<input type="checkbox" class="bve-new-cb">').val(c[0]), ' ', document.createTextNode(c[1] + ' (' + c[0] + ')')));
      });
    } else if (choiceList.length) {
      var $sel = $('<select class="bve-new-input x-form-text x-form-field"></select>').append($('<option value="">').text('(blank)'));
      choiceList.forEach(function (c) { $sel.append($('<option>').val(c[0]).text(c[1] + ' (' + c[0] + ')')); });
      $new.append($sel);
    } else {
      $new.append($('<input type="text" class="bve-new-input x-form-text x-form-field">').attr('placeholder', meta.formatHint || ''));
    }
    $body.append($new);

    var reasonRequired = o.reasonRequired !== false;
    $body.append(B.text('label', reasonRequired ? 'Reason (required)' : 'Reason (optional)', 'bve-reason-label'));
    var $reason = $('<textarea class="bve-reason x-form-field" rows="2"></textarea>')
      .attr('placeholder', 'e.g. "Checked the source document: first entry typo"');
    $body.append($reason);
    var $err = $('<div class="bve-error" style="display:none"></div>');
    $body.append($err);

    $body.on('change', 'input[name="' + name + '"]', function () {
      $new.toggle($(this).val() === 'new');
    });

    var $dlg;
    function showError(msg) { $err.text(msg).show(); }
    function newValue() {
      if (meta.type === 'checkbox') {
        return $new.find('.bve-new-cb:checked').map(function () { return this.value; }).get().sort().join(',');
      }
      return String($new.find('.bve-new-input').val() || '').trim();
    }

    $dlg = B.dialog(o.title || 'Settle this mismatch', $body, [{
      text: 'Save',
      'class': 'bve-save',
      click: function () {
        var choice = $body.find('input[name="' + name + '"]:checked').val();
        var reason = String($reason.val() || '').trim();
        if (!choice) return showError('Choose which value is correct.');
        if (!reason && reasonRequired) return showError('Enter a reason.');
        $err.hide();
        var $btn = $dlg.closest('.ui-dialog').find('.bve-save').prop('disabled', true);
        o.submit({ choice: choice, reason: reason, new_value: newValue() },
          function () { $dlg.dialog('close'); },
          function (msg) { $btn.prop('disabled', false); showError(msg); });
      }
    }], { width: 560 });
    return $dlg;
  };

  /** Read page settings the server wrote into data-config="..." on an element (escaped HTML attribute). */
  B.readConfig = function (id) {
    var el = document.getElementById(id);
    if (!el) return null;
    try { return JSON.parse(el.getAttribute('data-config') || 'null'); } catch (e) { return null; }
  };

  B.ajax = function (module, action, payload) {
    return Promise.resolve(module.ajax(action, payload)).then(function (r) {
      if (r && r.error) throw new Error(r.error);
      return r;
    });
  };
})(window.BVE, jQuery);
