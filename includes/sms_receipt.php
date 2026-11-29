<?php
/**
 * "Message sent" receipt.
 *
 * The SMS gateway is a simulation (config/messaging.php still holds placeholder
 * credentials), so the send itself succeeds instantly and the only thing the
 * officer needs is proof that it happened: who it went to, how much of it, and
 * when. That is a dialog rather than a line of green text because it is the end
 * of the task — the officer presses Send and is done.
 *
 * Flow: contact_account.php POSTs → stores a receipt on the session → redirects
 * (so a refresh cannot send twice) → the modal is rendered from the receipt and
 * the receipt is cleared.
 */

/**
 * Remember the outcome of a send for the next page view.
 */
function coraSmsReceiptStore(string $customer, string $phone, string $body, int $segments, bool $simulated): void
{
    $_SESSION['sms_receipt'] = [
        'customer'  => $customer,
        'phone'     => $phone,
        'body'      => $body,
        'segments'  => $segments,
        'simulated' => $simulated,
        'sent_at'   => date('Y-m-d H:i:s'),
    ];
}

/**
 * Read and clear the receipt. Returns null when there is nothing to show.
 */
function coraSmsReceiptTake(): ?array
{
    $receipt = $_SESSION['sms_receipt'] ?? null;
    unset($_SESSION['sms_receipt']);

    return is_array($receipt) ? $receipt : null;
}

/**
 * Is the gateway a stub? True while the config still holds sample credentials.
 */
function coraMessagingIsSimulated(): bool
{
    global $config;
    $key = (string)($config['messaging']['providers']['africas_talking']['api_key'] ?? '');

    return $key === '' || in_array($key, ['your_key', 'sandbox'], true);
}

function renderSmsSentModal(): void
{
    $receipt = coraSmsReceiptTake();
    if ($receipt === null) {
        return;
    }

    $preview = trim(preg_replace('/\s+/', ' ', (string)$receipt['body']));
    if (strlen($preview) > 180) {
        $preview = substr($preview, 0, 180) . '…';
    }
    ?>
    <div class="cora-modal" id="coraSmsModal">
        <div class="cora-modal-backdrop" data-sms-close></div>
        <div class="cora-modal-card glass-card cora-sms-card" role="alertdialog" aria-modal="true"
             aria-labelledby="coraSmsTitle" aria-describedby="coraSmsBody">
            <div class="cora-sms-mark" aria-hidden="true">
                <?= coraIcon('mail', 'cora-icon') ?>
            </div>

            <h2 class="cora-sms-title" id="coraSmsTitle">Message sent</h2>
            <p class="cora-sms-sub" id="coraSmsBody">
                Your message to <strong><?= htmlspecialchars((string)$receipt['customer']) ?></strong>
                is on its way to <strong><?= htmlspecialchars((string)$receipt['phone']) ?></strong>.
            </p>

            <dl class="cora-sms-facts">
                <div>
                    <dt>Sent</dt>
                    <dd><?= htmlspecialchars(date('d M Y, H:i', strtotime((string)$receipt['sent_at']))) ?></dd>
                </div>
                <div>
                    <dt>Parts</dt>
                    <dd><?= (int)$receipt['segments'] ?> SMS</dd>
                </div>
            </dl>

            <blockquote class="cora-sms-preview"><?= htmlspecialchars($preview) ?></blockquote>

            <?php if (!empty($receipt['simulated'])): ?>
                <p class="cora-sms-note">
                    Simulated delivery — no SMS provider is connected yet, so nothing left CORA.
                </p>
            <?php endif; ?>

            <div class="cora-sms-actions">
                <button type="button" class="orange-gradient cora-btn-primary" id="coraSmsDone" data-sms-close>Done</button>
                <a href="account_view.php" class="glass-pill cora-btn-ghost" data-sms-account>Back to account</a>
            </div>
        </div>
    </div>

    <script>
    (function () {
        var modal = document.getElementById('coraSmsModal');
        if (!modal) { return; }

        var done = document.getElementById('coraSmsDone');
        var opener = document.activeElement;

        function close() {
            modal.remove();
            document.documentElement.classList.remove('cora-modal-open');
            if (opener && opener.focus) { opener.focus(); }
        }

        // keep "Back to account" pointing at the account this was sent from
        var accountLink = modal.querySelector('[data-sms-account]');
        if (accountLink) {
            var id = new URLSearchParams(location.search).get('id');
            if (id) { accountLink.href = 'account_view.php?id=' + encodeURIComponent(id); }
        }

        modal.querySelectorAll('[data-sms-close]').forEach(function (el) {
            el.addEventListener('click', close);
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { close(); }
        });

        document.documentElement.classList.add('cora-modal-open');
        if (done) { done.focus(); }
    })();
    </script>
    <?php
}
