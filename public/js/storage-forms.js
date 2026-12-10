/*
 * Module 3: Food Storage & Inventory Location forms.
 *
 * Only helps people fill the forms in (unit labels, available amounts, a
 * transfer preview, one submission per click). Every rule is checked again
 * on the server, so the forms still work and stay safe without JavaScript.
 */
(function () {
    'use strict';

    function readData(form) {
        var script = form.querySelector('[data-form-data]');

        try {
            return script ? JSON.parse(script.textContent) : {};
        } catch (error) {
            return {};
        }
    }

    // "20 kg", "2.5 litre" (no trailing zeros)
    function amount(value, unit) {
        var rounded = Math.round(Number(value) * 100) / 100;
        return rounded.toLocaleString('en-MY', { maximumFractionDigits: 2 }) + ' ' + unit;
    }

    function setStep(input, unit) {
        input.step = unit === 'pcs' ? '1' : '0.01';
        input.min = unit === 'pcs' ? '1' : '0.01';
    }

    // ---------- One submission per click (the server also ignores repeats) ----------

    function initSubmitOnce() {
        document.addEventListener('submit', function (event) {
            if (event.defaultPrevented) {
                return;
            }

            var button = event.target.querySelector('[data-submit-once]');

            if (button) {
                // Disable after the browser has collected the form data
                window.setTimeout(function () {
                    button.disabled = true;
                    button.setAttribute('aria-busy', 'true');
                }, 0);
            }
        });
    }

    // ---------- Add / edit storage location ----------

    function initLocationForm(form) {
        var type = form.querySelector('#type');
        var section = form.querySelector('[data-temperature-section]');

        if (!type || !section) {
            return;
        }

        function update() {
            var option = type.options[type.selectedIndex];
            var monitored = !option || !option.value || option.getAttribute('data-temperature') === '1';

            // A disabled fieldset is not submitted; the server then clears the limits
            section.hidden = !monitored;
            section.disabled = !monitored;
        }

        type.addEventListener('change', update);
        update();
    }

    // ---------- Assign inventory ----------

    function initAssignForm(form) {
        var data = readData(form);
        var item = form.querySelector('#inventory_item_id');
        var location = form.querySelector('#storage_location_id');
        var quantity = form.querySelector('#quantity');
        var unitLabel = form.querySelector('[data-unit-label]');
        var hint = form.querySelector('[data-available-hint]');
        var existingWrap = form.querySelector('[data-existing-wrap]');
        var existingText = form.querySelector('[data-existing-text]');

        function update() {
            var details = data.items && data.items[item.value];

            if (details) {
                unitLabel.textContent = details.unit;
                setStep(quantity, details.unit);
                quantity.max = details.available > 0 ? details.available : '';
                hint.textContent = details.available > 0
                    ? 'Available to assign: ' + amount(details.available, details.unit)
                        + ' (stock ' + amount(details.stock, details.unit) + ', already assigned ' + amount(details.assigned, details.unit) + ').'
                    : 'All ' + amount(details.stock, details.unit) + ' of ' + details.name
                        + ' is already assigned. Use Transfer Inventory to move it, or receive more stock first.';
            } else {
                unitLabel.textContent = 'unit';
                hint.textContent = 'Choose an item to see how much of its stock is not yet assigned.';
            }

            var key = item.value + ':' + location.value;
            var current = data.existing ? data.existing[key] : undefined;

            if (details && current !== undefined) {
                existingWrap.hidden = false;
                existingText.textContent = (data.locations[location.value] || 'This location') + ' already holds '
                    + amount(current, details.unit) + ' of ' + details.name + '. Tick to add this quantity to it.';
            } else {
                existingWrap.hidden = true;
                existingWrap.querySelector('input').checked = false;
            }
        }

        item.addEventListener('change', update);
        location.addEventListener('change', update);
        update();
    }

    // ---------- Transfer inventory ----------

    function initTransferForm(form) {
        var data = readData(form);
        var item = form.querySelector('#inventory_item_id');
        var from = form.querySelector('#from_location_id');
        var to = form.querySelector('#to_location_id');
        var quantity = form.querySelector('#quantity');
        var unitLabel = form.querySelector('[data-unit-label]');
        var sourceHint = form.querySelector('[data-source-hint]');
        var previewWrap = form.querySelector('[data-transfer-preview]');
        var preview = previewWrap.querySelector('.ccc-preview');
        var selectedFrom = from.value;

        function sourcesFor(itemId) {
            return (data.sources && data.sources[itemId]) || [];
        }

        // Only list locations that hold the chosen item, with their quantity
        function fillSources() {
            var details = data.items && data.items[item.value];
            var sources = sourcesFor(item.value);

            from.innerHTML = '';
            from.appendChild(new Option(details ? 'Select where the stock is now' : 'Select an item first', ''));

            sources.forEach(function (source) {
                var option = new Option(source.name + ' — ' + amount(source.quantity, details.unit), source.id);
                option.selected = String(source.id) === String(selectedFrom);
                from.appendChild(option);
            });

            if (details) {
                unitLabel.textContent = details.unit;
                setStep(quantity, details.unit);
            }

            sourceHint.textContent = details && sources.length === 0
                ? details.name + ' is not stored in any location.'
                : 'Only locations holding the chosen item are listed.';
        }

        function update() {
            var details = data.items && data.items[item.value];
            var source = sourcesFor(item.value).filter(function (row) { return String(row.id) === from.value; })[0];

            // The destination must differ from the source
            Array.prototype.forEach.call(to.options, function (option) {
                option.disabled = option.value !== '' && option.value === from.value;
            });

            if (to.value && to.value === from.value) {
                to.value = '';
            }

            quantity.max = source ? source.quantity : '';

            var moved = Number(quantity.value);

            if (!details || !source || !to.value || !(moved > 0)) {
                previewWrap.hidden = true;
                return;
            }

            var target = sourcesFor(item.value).filter(function (row) { return String(row.id) === to.value; })[0];
            var targetBefore = target ? target.quantity : 0;
            var tooMuch = moved > source.quantity;

            previewWrap.hidden = false;
            preview.innerHTML = '';

            var title = document.createElement('strong');
            title.textContent = tooMuch
                ? 'Only ' + amount(source.quantity, details.unit) + ' is stored in ' + source.name.replace(' (inactive)', '') + '.'
                : 'After the transfer:';
            preview.appendChild(title);

            if (!tooMuch) {
                var list = document.createElement('ul');
                [
                    source.name.replace(' (inactive)', '') + ': ' + amount(source.quantity, details.unit) + ' → ' + amount(source.quantity - moved, details.unit),
                    data.destinations[to.value] + ': ' + amount(targetBefore, details.unit) + ' → ' + amount(targetBefore + moved, details.unit),
                    'Total stock of ' + details.name + ' stays ' + amount(details.stock, details.unit),
                ].forEach(function (text) {
                    var line = document.createElement('li');
                    line.textContent = text;
                    list.appendChild(line);
                });
                preview.appendChild(list);
            }
        }

        item.addEventListener('change', function () {
            selectedFrom = '';
            fillSources();
            update();
        });
        from.addEventListener('change', update);
        to.addEventListener('change', update);
        quantity.addEventListener('input', update);

        if (item.value) {
            fillSources();
        }
        update();
    }

    document.addEventListener('DOMContentLoaded', function () {
        initSubmitOnce();
        document.querySelectorAll('[data-storage-location-form]').forEach(initLocationForm);
        document.querySelectorAll('[data-assign-form]').forEach(initAssignForm);
        document.querySelectorAll('[data-transfer-form]').forEach(initTransferForm);
    });
})();
