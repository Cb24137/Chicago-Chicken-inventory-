// Purchase order form: add and remove item rows, show each item's unit and
// saved price, and preview subtotals and the grand total. Prices are never
// typed in: the server recalculates everything from the inventory prices,
// so these figures are only a preview.
(function () {
    'use strict';

    var form = document.querySelector('[data-purchase-form]');
    var body = form ? form.querySelector('[data-po-rows]') : null;
    var template = form ? form.querySelector('[data-po-template]') : null;

    if (!form || !body || !template) {
        return;
    }

    var catalogue = JSON.parse(form.getAttribute('data-catalogue') || '{}');
    var maxItems = parseInt(form.getAttribute('data-max-items'), 10) || 50;
    var addButton = form.querySelector('[data-po-add]');
    var totalOutput = form.querySelector('[data-po-total]');
    var money = new Intl.NumberFormat('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

    // New rows get keys after the highest existing one (items[KEY][...])
    var nextKey = 0;
    form.querySelectorAll('[data-po-item]').forEach(function (select) {
        var match = select.name.match(/^items\[(\d+)\]/);
        if (match) {
            nextKey = Math.max(nextKey, parseInt(match[1], 10) + 1);
        }
    });

    function rows() {
        return Array.prototype.slice.call(body.querySelectorAll('[data-po-row]'));
    }

    // Money in whole sen, so the preview matches the server's rounding
    function toSen(value) {
        return Math.round(parseFloat(value) * 100);
    }

    function subtotalSen(quantity, price) {
        var hundredths = Math.round(parseFloat(quantity) * 100);
        return Math.floor((hundredths * toSen(price) + 50) / 100);
    }

    function rm(sen) {
        return 'RM ' + money.format(sen / 100);
    }

    // The server accepts at most two decimal places (Laravel's decimal:0,2,
    // same pattern). An invalid quantity is never rounded or previewed here:
    // the row asks for a valid one instead, so no second rounding rule exists.
    var PRECISION_MESSAGE = 'Enter at most 2 decimal places (for example 2.35).';

    function hasTooManyDecimals(text) {
        var match = /^[+-]?\d*\.?(\d*)$/.exec(text);

        return text !== '' && (!match || match[1].length > 2);
    }

    function showPrecisionHint(quantity, invalid) {
        var cell = quantity.parentNode;
        var hint = cell.querySelector('[data-po-precision]');
        var hintId = quantity.id + '-precision';
        var describedBy = (quantity.getAttribute('aria-describedby') || '').split(' ').filter(function (id) {
            return id && id !== hintId;
        });

        if (invalid && !hint) {
            hint = document.createElement('p');
            hint.className = 'ccc-field-error';
            hint.id = hintId;
            hint.setAttribute('data-po-precision', '');
            hint.textContent = PRECISION_MESSAGE;
            cell.appendChild(hint);
        }

        if (hint) {
            hint.hidden = !invalid;
        }

        if (invalid) {
            describedBy.push(hintId);
            quantity.setAttribute('aria-invalid', 'true');
        } else {
            quantity.removeAttribute('aria-invalid');
        }

        if (describedBy.length) {
            quantity.setAttribute('aria-describedby', describedBy.join(' '));
        } else {
            quantity.removeAttribute('aria-describedby');
        }

        // The browser also refuses to submit it, with the same message
        quantity.setCustomValidity(invalid ? PRECISION_MESSAGE : '');
    }

    // Unit and price for a row: an item already on the order keeps the price
    // it was ordered at; any other item uses its saved inventory price
    function rowDetails(row) {
        var select = row.querySelector('[data-po-item]');
        var itemId = select.value;

        if (itemId && row.getAttribute('data-line-item') === itemId) {
            return {
                unit: row.getAttribute('data-line-unit'),
                price: row.getAttribute('data-line-price'),
                whole: row.getAttribute('data-line-whole') === '1'
            };
        }

        var item = catalogue[itemId];

        return item ? { unit: item.unit, price: String(item.price), whole: item.whole } : null;
    }

    // The row's subtotal in sen; null when its quantity has too many decimals
    function updateRow(row) {
        var details = rowDetails(row);
        var quantity = row.querySelector('[data-po-quantity]');
        var unitCell = row.querySelector('[data-po-unit]');
        var priceCell = row.querySelector('[data-po-price]');
        var subtotalCell = row.querySelector('[data-po-subtotal]');
        var tooPrecise = hasTooManyDecimals(quantity.value.trim());

        showPrecisionHint(quantity, tooPrecise);

        if (!details) {
            unitCell.textContent = '—';
            priceCell.textContent = '—';
            subtotalCell.textContent = '—';
            return 0;
        }

        // Pieces are counted in whole numbers
        quantity.step = details.whole ? '1' : '0.01';
        quantity.min = details.whole ? '1' : '0.01';

        unitCell.textContent = details.unit;
        priceCell.textContent = details.price === '' || details.price === null
            ? '—'
            : rm(toSen(details.price)) + ' / ' + details.unit;

        if (tooPrecise) {
            subtotalCell.textContent = '—';
            return null;
        }

        var value = parseFloat(quantity.value);

        if (!(value > 0) || details.price === '' || details.price === null) {
            subtotalCell.textContent = '—';
            return 0;
        }

        var sen = subtotalSen(value, details.price);
        subtotalCell.textContent = rm(sen);

        return sen;
    }

    // The same item can only be added once: hide it from the other rows
    function updateChoices() {
        var chosen = rows().map(function (row) {
            return row.querySelector('[data-po-item]').value;
        });

        rows().forEach(function (row) {
            var select = row.querySelector('[data-po-item]');

            Array.prototype.forEach.call(select.options, function (option) {
                if (option.value) {
                    var takenElsewhere = option.value !== select.value && chosen.indexOf(option.value) !== -1;
                    option.disabled = takenElsewhere;
                    option.hidden = takenElsewhere;
                }
            });
        });
    }

    function update() {
        var total = 0;
        var incomplete = false;

        rows().forEach(function (row) {
            var sen = updateRow(row);

            if (sen === null) {
                incomplete = true;
            } else {
                total += sen;
            }
        });

        // No grand total while any quantity is invalid (it would be misleading)
        totalOutput.textContent = incomplete ? '—' : rm(total);
        updateChoices();

        var count = rows().length;

        rows().forEach(function (row) {
            // An order always keeps at least one item row
            row.querySelector('[data-po-remove]').disabled = count === 1;
        });

        if (addButton) {
            addButton.disabled = count >= maxItems;
        }
    }

    function addRow() {
        if (rows().length >= maxItems) {
            return;
        }

        var html = template.innerHTML.replace(/__KEY__/g, String(nextKey++));
        body.insertAdjacentHTML('beforeend', html);

        var row = rows()[rows().length - 1];
        update();
        row.querySelector('[data-po-item]').focus();
    }

    body.addEventListener('change', function (event) {
        if (event.target.matches('[data-po-item]')) {
            update();
        }
    });

    body.addEventListener('input', function (event) {
        if (event.target.matches('[data-po-quantity]')) {
            update();
        }
    });

    body.addEventListener('click', function (event) {
        var button = event.target.closest('[data-po-remove]');

        if (!button || button.disabled) {
            return;
        }

        var row = button.closest('[data-po-row]');
        var next = row.nextElementSibling || row.previousElementSibling;
        row.remove();
        update();

        if (next && next.querySelector('[data-po-item]')) {
            next.querySelector('[data-po-item]').focus();
        }
    });

    if (addButton) {
        addButton.addEventListener('click', addRow);
    }

    update();
})();
