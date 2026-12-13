/* Module 4: waste record form.
   When the typed item name matches an inventory item, that item's unit is
   filled in (unless the user has already chosen a unit themselves). */
(function () {
    'use strict';

    var form = document.querySelector('[data-waste-form]');

    if (!form) {
        return;
    }

    var nameInput = form.querySelector('#item_name');
    var unitSelect = form.querySelector('#unit');
    var hint = form.querySelector('[data-item-hint]');
    var options = form.querySelectorAll('#waste-item-suggestions option');
    var defaultHint = hint ? hint.textContent : '';
    var unitChosenByUser = unitSelect.value !== '' && unitSelect.getAttribute('data-suggested') !== '1';

    function matchingOption() {
        var typed = nameInput.value.trim().toLowerCase();

        for (var i = 0; i < options.length; i++) {
            if (options[i].value.toLowerCase() === typed) {
                return options[i];
            }
        }

        return null;
    }

    function syncUnit() {
        var match = typed() ? matchingOption() : null;

        if (!match) {
            if (hint) {
                hint.textContent = defaultHint;
            }

            return;
        }

        var unit = match.getAttribute('data-unit');

        if (!unitChosenByUser && unit && unitSelect.querySelector('option[value="' + unit + '"]')) {
            unitSelect.value = unit;
        }

        if (hint) {
            hint.textContent = 'Inventory item found: ' + match.value + ' is kept in ' + unit + '.';
        }
    }

    function typed() {
        return nameInput.value.trim() !== '';
    }

    unitSelect.addEventListener('change', function () {
        unitChosenByUser = unitSelect.value !== '';
    });

    nameInput.addEventListener('input', syncUnit);
    nameInput.addEventListener('change', syncUnit);

    syncUnit();
})();
