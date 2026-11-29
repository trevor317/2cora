<?php
/**
 * Add-customer dialog.
 *
 * Pages render this once (renderCustomerModal()) and mark any link to
 * customer_add.php with data-customer-modal. The dialog posts to
 * customer_add.php over fetch with ajax=1 and gets JSON back, so the list page
 * never navigates away. Without JavaScript the link still opens the old page.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/phone.php';

function renderCustomerModal(): void
{
    static $rendered = false;
    if ($rendered) {
        return;
    }
    $rendered = true;

    if (empty($_SESSION['user_id'])) {
        return;
    }

    $csrfToken = csrfGenerateToken();
    ?>
    <div class="cora-modal" id="coraCustomerModal" hidden>
        <div class="cora-modal-backdrop" data-customer-modal-close></div>
        <div class="cora-modal-card glass-card" role="dialog" aria-modal="true" aria-labelledby="coraCustomerModalTitle">
            <div class="cora-modal-head">
                <div>
                    <h2 class="cora-modal-title" id="coraCustomerModalTitle">Register new customer</h2>
                    <p class="cora-modal-sub">Add a client profile to your company registry.</p>
                </div>
                <button type="button" class="cora-modal-close glass-pill" data-customer-modal-close aria-label="Close dialog">
                    <?= coraIcon('close', 'cora-icon') ?>
                </button>
            </div>

            <form id="coraCustomerForm" class="cora-modal-form" novalidate>
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="ajax" value="1">

                <div class="cora-field-grid">
                    <div class="cora-field">
                        <label for="coraCustomerFirst">First name</label>
                        <input type="text" id="coraCustomerFirst" name="first_name" required maxlength="75"
                               class="glass-pill" placeholder="e.g. John" autocomplete="given-name">
                    </div>
                    <div class="cora-field">
                        <label for="coraCustomerLast">Last name</label>
                        <input type="text" id="coraCustomerLast" name="last_name" required maxlength="75"
                               class="glass-pill" placeholder="e.g. Doe" autocomplete="family-name">
                    </div>
                </div>

                <div class="cora-field">
                    <label for="coraCustomerPhone">Phone number</label>
                    <input type="text" id="coraCustomerPhone" name="phone" required
                           maxlength="<?= UGANDA_PHONE_MAX_CHARS ?>" inputmode="tel" autocomplete="tel"
                           pattern="[+0-9][0-9()\s.\-]{7,18}"
                           title="<?= htmlspecialchars(UGANDA_PHONE_HINT) ?>"
                           class="glass-pill" placeholder="e.g. 0772 123 456">
                    <small class="cora-field-note"><?= htmlspecialchars(UGANDA_PHONE_HINT) ?></small>
                </div>

                <p class="cora-modal-error" id="coraCustomerError" role="alert" hidden></p>

                <div class="cora-modal-actions">
                    <button type="button" class="glass-pill cora-btn-ghost" data-customer-modal-close>Cancel</button>
                    <button type="submit" class="orange-gradient cora-btn-primary" id="coraCustomerSubmit">Save customer</button>
                </div>
            </form>
        </div>
    </div>

    <script>
    (function () {
        var modal = document.getElementById('coraCustomerModal');
        var form = document.getElementById('coraCustomerForm');
        if (!modal || !form || modal.dataset.ready === '1') { return; }
        modal.dataset.ready = '1';

        var errorBox = document.getElementById('coraCustomerError');
        var submitBtn = document.getElementById('coraCustomerSubmit');
        var nameInput = document.getElementById('coraCustomerFirst');
        var phoneInput = document.getElementById('coraCustomerPhone');
        var lastFocus = null;

        function setError(message) {
            if (!message) {
                errorBox.hidden = true;
                errorBox.textContent = '';
                return;
            }
            errorBox.textContent = message;
            errorBox.hidden = false;
        }

        function open() {
            lastFocus = document.activeElement;
            setError('');
            form.reset();
            modal.hidden = false;
            document.documentElement.style.overflow = 'hidden';
            window.setTimeout(function () { if (nameInput) { nameInput.focus(); } }, 30);
        }

        function close() {
            modal.hidden = true;
            document.documentElement.style.overflow = '';
            if (lastFocus && typeof lastFocus.focus === 'function') { lastFocus.focus(); }
        }

        document.addEventListener('click', function (event) {
            var opener = event.target.closest('[data-customer-modal]');
            if (opener) {
                event.preventDefault();
                open();
                return;
            }
            if (event.target.closest('[data-customer-modal-close]')) {
                event.preventDefault();
                close();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !modal.hidden) { close(); }
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            setError('');

            var fullName = nameInput.value.trim();
            var phone = phoneInput.value.trim();
            if (!fullName || !phone) {
                setError('Name and phone are required.');
                return;
            }

            submitBtn.disabled = true;
            submitBtn.textContent = 'Saving…';

            fetch('customer_add.php', {
                method: 'POST',
                body: new FormData(form),
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin'
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (!data || !data.ok) {
                        setError((data && data.error) ? data.error : 'Could not save the customer.');
                        return;
                    }
                    close();
                    window.location.reload();
                })
                .catch(function () {
                    setError('Network error — please try again.');
                })
                .then(function () {
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Save customer';
                });
        });
    })();
    </script>
    <?php
}
