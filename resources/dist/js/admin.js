/* Builder admin helpers: "Copy public link" buttons ([data-fba-copy]), the
   submissions list (row selection, rows per page, bulk download dialog). */
(function () {
  'use strict';

  function fallbackCopy(text) {
    var area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'absolute';
    area.style.left = '-9999px';
    document.body.appendChild(area);
    area.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    document.body.removeChild(area);
    return ok;
  }

  function flash(button, text) {
    var original = button.dataset.fbaLabel || button.textContent;
    button.dataset.fbaLabel = original;
    button.textContent = text;
    window.setTimeout(function () { button.textContent = original; }, 1600);
  }

  document.addEventListener('click', function (e) {
    var button = e.target.closest ? e.target.closest('[data-fba-copy]') : null;
    if (!button) return;
    e.preventDefault();
    var url = button.getAttribute('data-fba-copy');

    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(url).then(function () { flash(button, 'Copied!'); }, function () {
        flash(button, fallbackCopy(url) ? 'Copied!' : 'Copy failed');
      });
    } else {
      flash(button, fallbackCopy(url) ? 'Copied!' : 'Copy failed');
    }
  });
})();

/* Submissions list: tick rows, "Download selected" / "Download all" dialog
   (scope, format, optional file name), and the rows-per-page select. */
(function () {
  'use strict';

  function ready(fn) {
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn);
    else fn();
  }

  ready(function () {
    document.querySelectorAll('[data-fba-autosubmit]').forEach(function (select) {
      select.addEventListener('change', function () { if (select.form) select.form.submit(); });
    });

    var bar = document.querySelector('[data-fba-selection]');
    var dialog = document.querySelector('[data-fba-download-dialog]');
    if (!bar || !dialog) return;

    var total = parseInt(bar.getAttribute('data-total'), 10) || 0;
    var pageBox = document.querySelector('[data-fba-select-page]');
    var rowBoxes = Array.prototype.slice.call(document.querySelectorAll('[data-fba-select-row]'));
    var countLabel = bar.querySelector('[data-fba-selection-count]');
    var openSelected = bar.querySelector('[data-fba-download-open="selected"]');
    var clearButton = bar.querySelector('[data-fba-selection-clear]');

    var form = dialog.querySelector('[data-fba-download-form]');
    var scopeInput = form.querySelector('[data-fba-download-scope]');
    var idsBox = form.querySelector('[data-fba-download-ids]');
    var summary = form.querySelector('[data-fba-download-summary]');
    var scopeChoices = Array.prototype.slice.call(form.querySelectorAll('[data-fba-scope-choice]'));
    var selectedLabel = form.querySelector('[data-fba-scope-selected-label]');
    var extLabel = form.querySelector('[data-fba-download-ext]');
    var nameInput = form.querySelector('[data-fba-download-name]');

    function selectedIds() {
      return rowBoxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; });
    }

    function plural(n) { return n + ' submission' + (n === 1 ? '' : 's'); }

    function refresh() {
      var ids = selectedIds();
      rowBoxes.forEach(function (b) {
        var row = b.closest('tr');
        if (row) row.classList.toggle('is-selected', b.checked);
      });
      if (pageBox) {
        pageBox.checked = ids.length > 0 && ids.length === rowBoxes.length;
        pageBox.indeterminate = ids.length > 0 && ids.length < rowBoxes.length;
      }
      if (countLabel) {
        countLabel.textContent = ids.length ? plural(ids.length) + ' selected' : 'No submissions selected';
        countLabel.classList.toggle('is-active', ids.length > 0);
      }
      if (openSelected) {
        openSelected.disabled = ids.length === 0;
        openSelected.textContent = ids.length ? 'Download selected (' + ids.length + ')' : 'Download selected';
      }
      if (clearButton) clearButton.hidden = ids.length === 0;
    }

    function setScope(scope) {
      var ids = selectedIds();
      if (scope === 'selected' && ids.length === 0) scope = 'all';
      scopeInput.value = scope;
      scopeChoices.forEach(function (r) {
        r.checked = r.value === scope;
        if (r.value === 'selected') {
          r.disabled = ids.length === 0;
          r.closest('label').classList.toggle('is-disabled', ids.length === 0);
        }
      });
      if (selectedLabel) selectedLabel.textContent = ids.length ? 'Selected (' + ids.length + ')' : 'Selected (none ticked)';

      idsBox.innerHTML = '';
      if (scope === 'selected') {
        ids.forEach(function (id) {
          var input = document.createElement('input');
          input.type = 'hidden';
          input.name = 'ids[]';
          input.value = id;
          idsBox.appendChild(input);
        });
      }
      summary.textContent = scope === 'selected'
        ? 'You are downloading ' + plural(ids.length) + ' you ticked.'
        : 'You are downloading all ' + plural(total) + ' of this form.';
    }

    function syncExt() {
      var checked = form.querySelector('input[name="format"]:checked');
      if (extLabel) extLabel.textContent = checked && checked.value === 'zip' ? '.zip' : '.xlsx';
    }

    function open(scope) {
      setScope(scope);
      syncExt();
      if (typeof dialog.showModal === 'function') dialog.showModal();
      else dialog.setAttribute('open', '');
      if (nameInput) nameInput.focus();
    }

    function close() {
      if (typeof dialog.close === 'function') dialog.close();
      else dialog.removeAttribute('open');
    }

    if (pageBox) {
      pageBox.addEventListener('change', function () {
        rowBoxes.forEach(function (b) { b.checked = pageBox.checked; });
        refresh();
      });
    }
    rowBoxes.forEach(function (b) { b.addEventListener('change', refresh); });
    if (clearButton) {
      clearButton.addEventListener('click', function () {
        rowBoxes.forEach(function (b) { b.checked = false; });
        refresh();
      });
    }

    document.querySelectorAll('[data-fba-download-open]').forEach(function (trigger) {
      trigger.addEventListener('click', function (e) {
        e.preventDefault();
        open(trigger.getAttribute('data-fba-download-open'));
      });
    });
    scopeChoices.forEach(function (r) {
      r.addEventListener('change', function () { if (r.checked) setScope(r.value); });
    });
    form.querySelectorAll('input[name="format"]').forEach(function (r) { r.addEventListener('change', syncExt); });
    dialog.querySelectorAll('[data-fba-dialog-close]').forEach(function (b) { b.addEventListener('click', close); });
    dialog.addEventListener('click', function (e) { if (e.target === dialog) close(); });

    // The response is a file, so the page stays; close the dialog once the
    // browser has taken the request, and clear the name for the next one.
    form.addEventListener('submit', function () {
      window.setTimeout(function () {
        close();
        if (nameInput) nameInput.value = '';
      }, 150);
    });

    refresh();
  });
})();
