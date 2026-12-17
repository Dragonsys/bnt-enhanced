/* Inbox and Sent pages: the "select all" checkbox and the count prompt before "Delete selected". Without JavaScript the
   form still works: the ticked messages are deleted without a prompt, and nothing ticked gets a "No messages selected"
   notice from the server. */
(function () {
    'use strict';
    var form = document.getElementById('bulk-delete');
    if (!form) return;
    var boxes = Array.prototype.slice.call(document.querySelectorAll('input.msg-select'));
    var all = document.getElementById('select-all');

    function ticked() {
        return boxes.filter(function (box) { return box.checked; }).length;
    }
    function syncAll() {
        if (!all) return;
        var count = ticked();
        all.checked = boxes.length > 0 && count === boxes.length;
        all.indeterminate = count > 0 && count < boxes.length;
    }
    if (all) {
        all.addEventListener('change', function () {
            boxes.forEach(function (box) { box.checked = all.checked; });
            syncAll();
        });
    }
    boxes.forEach(function (box) { box.addEventListener('change', syncAll); });
    syncAll();

    form.addEventListener('submit', function (event) {
        var count = ticked();
        if (count === 0) {
            event.preventDefault();
            window.alert('Select at least one message first.');
            return;
        }
        if (!window.confirm('Delete ' + count + (count === 1 ? ' message?' : ' messages?'))) {
            event.preventDefault();
        }
    });
})();
