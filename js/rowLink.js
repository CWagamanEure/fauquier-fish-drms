// Clickable table rows (UF2-101): a <tr class="row-link" data-href="..."> opens its link when clicked anywhere.
// Clicks on a real link or button inside the row are left alone, and so is a click that ends a text selection
// (so staff can still copy a name or email). Ctrl/Cmd-click or a middle click opens the page in a new tab.
(function () {
  'use strict';

  function rowFor(event) {
    if (event.target.closest('a, button, input, select, textarea, label')) { return null; }
    var row = event.target.closest('tr.row-link');
    return row && row.getAttribute('data-href') ? row : null;
  }

  document.addEventListener('click', function (event) {
    if (event.button !== 0) { return; }
    var row = rowFor(event);
    if (!row) { return; }
    var selection = window.getSelection ? String(window.getSelection()) : '';
    if (selection !== '') { return; }
    var href = row.getAttribute('data-href');
    if (event.ctrlKey || event.metaKey) { window.open(href, '_blank'); }
    else { window.location.href = href; }
  });

  // Middle click (auxclick) opens a new tab, like it would on a normal link.
  document.addEventListener('auxclick', function (event) {
    if (event.button !== 1) { return; }
    var row = rowFor(event);
    if (row) { window.open(row.getAttribute('data-href'), '_blank'); }
  });
})();
