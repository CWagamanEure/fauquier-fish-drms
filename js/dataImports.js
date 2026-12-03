// Data & Imports: show the chosen file name(s) in each drop zone and highlight it while files are dragged over.
(function () {
  Array.prototype.forEach.call(document.querySelectorAll('.drop-zone'), function (zone) {
    var input = zone.querySelector('input[type=file]');
    var text = zone.querySelector('.drop-text');
    var name = zone.querySelector('.drop-file');

    input.addEventListener('change', function () {
      var files = input.files ? Array.prototype.slice.call(input.files) : [];
      name.textContent = files.map(function (f) { return f.name; }).join(', ');
      name.hidden = !files.length;
      text.hidden = !!files.length;
    });
    ['dragenter', 'dragover'].forEach(function (e) {
      zone.addEventListener(e, function () { zone.classList.add('over'); });
    });
    ['dragleave', 'drop'].forEach(function (e) {
      zone.addEventListener(e, function () { zone.classList.remove('over'); });
    });
  });
})();
