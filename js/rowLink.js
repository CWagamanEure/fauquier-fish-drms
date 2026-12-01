// Clickable table rows (UF2-101): a <tr class="row-link" data-href="..."> opens its link when clicked anywhere.
// Left alone: clicks on a real link, button or form field inside the row; a click that ends a drag selection;
// and double or triple clicks, so staff can still select a name or email to copy it. A plain click waits a moment
// before navigating so the second click of a double click can cancel it. Ctrl/Cmd-click or a middle click opens
// the page in a new tab straight away.
(function () {
  'use strict';
  var DOUBLE_CLICK_WAIT = 250;   // ms
  var pending = null;

  function rowFor(event) {
    if (event.target.closest('a, button, input, select, textarea, label')) { return null; }
    var row = event.target.closest('tr.row-link');
    return row && row.getAttribute('data-href') ? row : null;
  }

  function hasSelection() {
    return window.getSelection ? String(window.getSelection()) !== '' : false;
  }

  document.addEventListener('click', function (event) {
    if (event.button !== 0) { return; }
    var row = rowFor(event);
    if (!row) { return; }
    var href = row.getAttribute('data-href');
    // New tab first: in Firefox Ctrl+click also selects the table cell, which must not block it.
    if (event.ctrlKey || event.metaKey) { window.open(href, '_blank'); return; }
    clearTimeout(pending);
    pending = null;
    if (event.detail > 1 || hasSelection()) { return; }   // second click of a double click, or a drag selection
    pending = setTimeout(function () {
      pending = null;
      if (!hasSelection()) { window.location.href = href; }
    }, DOUBLE_CLICK_WAIT);
  });

  // Middle click (auxclick) opens a new tab, like it would on a normal link.
  document.addEventListener('auxclick', function (event) {
    if (event.button !== 1) { return; }
    var row = rowFor(event);
    if (row) { window.open(row.getAttribute('data-href'), '_blank'); }
  });
})();
