// Supplier portal: Approve and Reject confirmation dialogs.
// Buttons with data-decision="approve|reject" fill in the order number,
// summary, form action and order version, then open the matching <dialog>.
// The server checks every decision again, so this only improves the experience.
(function () {
    'use strict';

    var dialogs = {};

    document.querySelectorAll('[data-decision-dialog]').forEach(function (dialog) {
        dialogs[dialog.getAttribute('data-decision-dialog')] = dialog;
    });

    if (!dialogs.approve && !dialogs.reject) {
        return;
    }

    var supportsDialog = typeof HTMLDialogElement === 'function' &&
        typeof document.createElement('dialog').showModal === 'function';

    var opener = null;

    function open(dialog, trigger) {
        var form = dialog.querySelector('[data-decision-form]');

        if (trigger) {
            form.setAttribute('action', trigger.getAttribute('data-action'));

            // The version of the order the button's row or page shows: the
            // server refuses the decision if the order has changed since
            var version = form.querySelector('input[name="version"]');
            if (version) {
                version.value = trigger.getAttribute('data-version') || '';
            }

            dialog.querySelectorAll('[data-order-number]').forEach(function (element) {
                element.textContent = trigger.getAttribute('data-order');
            });
            dialog.querySelectorAll('[data-order-summary]').forEach(function (element) {
                element.textContent = trigger.getAttribute('data-summary');
            });

            // A fresh reason for each order
            var reason = form.querySelector('textarea');
            if (reason) {
                reason.value = '';
                reason.classList.remove('is-invalid');
            }

            var error = form.querySelector('.ccc-field-error');
            if (error) {
                error.remove();
            }
        }

        opener = trigger || null;
        dialog.showModal();

        var focusTarget = form.querySelector('textarea') || form.querySelector('[type="submit"]');
        if (focusTarget) {
            focusTarget.focus();
        }
    }

    document.querySelectorAll('[data-decision]').forEach(function (trigger) {
        trigger.addEventListener('click', function () {
            var dialog = dialogs[trigger.getAttribute('data-decision')];

            // Very old browsers: use the order page instead
            if (!dialog || !supportsDialog) {
                window.location.href = trigger.getAttribute('data-href');
                return;
            }

            open(dialog, trigger);
        });
    });

    Object.keys(dialogs).forEach(function (key) {
        var dialog = dialogs[key];

        dialog.querySelectorAll('[data-dialog-close]').forEach(function (button) {
            button.addEventListener('click', function () {
                dialog.close();
            });
        });

        // Clicking the dimmed backdrop closes the dialog
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) {
                dialog.close();
            }
        });

        dialog.addEventListener('close', function () {
            if (opener && document.body.contains(opener)) {
                opener.focus();
            }
        });

        // One submission only: the button shows progress and is disabled
        dialog.querySelector('[data-decision-form]').addEventListener('submit', function (event) {
            var form = event.target;
            var button = form.querySelector('[type="submit"]');

            if (form.getAttribute('data-submitting')) {
                event.preventDefault();
                return;
            }

            form.setAttribute('data-submitting', 'true');

            if (button) {
                var label = button.querySelector('span');
                button.setAttribute('aria-busy', 'true');
                button.classList.add('is-disabled');

                if (label && button.getAttribute('data-submit-label')) {
                    label.textContent = button.getAttribute('data-submit-label');
                }
            }
        });

        // Re-open after a validation error (e.g. the reason was too short)
        if (dialog.hasAttribute('data-open-on-load') && supportsDialog) {
            open(dialog, null);
        }
    });
})();
