<?php
/**
 * Presentation — the CORA system overview, run from inside the app.
 *
 * The deck lives in public/assets/presentation/ as one image per slide, exported
 * from the PowerPoint at 1920x1080. Keeping them as images means the deck looks
 * exactly as it was designed and needs no library, no Office Online embed and no
 * third-party viewer — it is just files beside the code.
 *
 * To update the deck: export the new slides and drop them in with the same
 * naming (slide-01.jpg, slide-02.jpg, …). The page reads the folder, so adding
 * or removing slides needs no code change.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/cora_navigation.php';
require_once __DIR__ . '/../includes/theme.php';

requireLogin();

$userRole = currentRole();
$userName = (string)($_SESSION['full_name'] ?? 'Staff Member');

$slideDir = __DIR__ . '/assets/presentation';
$slides   = [];
foreach (glob($slideDir . '/slide-*.*') ?: [] as $path) {
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        $slides[] = 'assets/presentation/' . basename($path);
    }
}
sort($slides, SORT_NATURAL);

$slideCount = count($slides);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CORA - Presentation</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <?php renderCoraTheme(); ?>
</head>
<body class="min-h-screen p-6 flex items-center justify-center relative overflow-x-hidden">

    <?php renderCoraBackground(); ?>

    <div class="w-[1400px] mx-auto space-y-6 z-10">

        <?php renderCoraHeader($userRole, $userName); ?>

        <div class="glass-card p-5 rounded-3xl flex items-center justify-between flex-wrap gap-3">
            <div>
                <h1 class="text-2xl font-bold text-slate-950 tracking-tight">System overview</h1>
                <p class="text-xs text-orange-600 font-medium mt-1">
                    The CORA presentation, running here. Arrow keys or the buttons move through it.
                </p>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
                <span class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-700" id="coraDeckCounter">
                    <?= $slideCount > 0 ? '1 / ' . $slideCount : 'No slides' ?>
                </span>
                <button type="button" id="coraDeckFull" class="glass-pill px-4 py-2 rounded-xl text-xs font-bold text-slate-700 hover:bg-white">
                    Full screen
                </button>
            </div>
        </div>

        <?php if ($slideCount === 0): ?>
            <div class="glass-card p-10 rounded-3xl text-center text-slate-500 font-semibold text-sm">
                No slides found. Put the exported slide images in <code>public/assets/presentation/</code>
                named <code>slide-01.jpg</code>, <code>slide-02.jpg</code> … and reload this page.
            </div>
        <?php else: ?>
        <div class="cora-deck" id="coraDeck" tabindex="0" aria-roledescription="carousel" aria-label="CORA system overview slides">
            <div class="cora-deck-stage">
                <?php foreach ($slides as $i => $src): ?>
                    <img class="cora-deck-slide<?= $i === 0 ? ' is-active' : '' ?>"
                         src="<?= htmlspecialchars($src) ?>"
                         alt="Slide <?= $i + 1 ?> of <?= $slideCount ?>"
                         data-index="<?= $i ?>"
                         <?= $i === 0 ? 'fetchpriority="high"' : 'loading="lazy"' ?>
                         decoding="async">
                <?php endforeach; ?>

                <button type="button" class="cora-deck-zone is-prev" data-deck-prev aria-label="Previous slide"></button>
                <button type="button" class="cora-deck-zone is-next" data-deck-next aria-label="Next slide"></button>

                <div class="cora-deck-bar">
                    <button type="button" class="cora-deck-btn" data-deck-prev aria-label="Previous slide">‹</button>
                    <span class="cora-deck-count" id="coraDeckCount" aria-live="polite">1 / <?= $slideCount ?></span>
                    <button type="button" class="cora-deck-btn" data-deck-next aria-label="Next slide">›</button>
                </div>
                <div class="cora-deck-progress" aria-hidden="true"><span id="coraDeckProgress"></span></div>
            </div>

            <p class="cora-deck-hint">
                <kbd>←</kbd> <kbd>→</kbd> to move · <kbd>F</kbd> full screen · <kbd>Esc</kbd> to leave
            </p>
        </div>

        <script>
        (function () {
            var deck     = document.getElementById('coraDeck');
            if (!deck) { return; }
            var slides   = Array.prototype.slice.call(deck.querySelectorAll('.cora-deck-slide'));
            var counter  = document.getElementById('coraDeckCount');
            var progress = document.getElementById('coraDeckProgress');
            var header   = document.getElementById('coraDeckCounter');
            var index    = 0;

            function show(next) {
                index = Math.max(0, Math.min(slides.length - 1, next));
                slides.forEach(function (img, i) {
                    img.classList.toggle('is-active', i === index);
                });
                var label = (index + 1) + ' / ' + slides.length;
                if (counter) { counter.textContent = label; }
                if (header) { header.textContent = label; }
                if (progress) { progress.style.width = ((index + 1) / slides.length * 100) + '%'; }

                // load the following slide so the next press is instant
                if (slides[index + 1]) { slides[index + 1].loading = 'eager'; }
            }

            function fullscreen() {
                if (document.fullscreenElement) {
                    document.exitFullscreen();
                } else if (deck.requestFullscreen) {
                    deck.requestFullscreen();
                }
            }

            deck.addEventListener('click', function (e) {
                var btn = e.target.closest('[data-deck-next], [data-deck-prev]');
                if (!btn) { return; }
                show(btn.hasAttribute('data-deck-next') ? index + 1 : index - 1);
            });

            document.addEventListener('keydown', function (e) {
                if (e.target && /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName)) { return; }
                switch (e.key) {
                    case 'ArrowRight': case 'PageDown': case ' ': case 'Enter':
                        e.preventDefault(); show(index + 1); break;
                    case 'ArrowLeft': case 'PageUp':
                        e.preventDefault(); show(index - 1); break;
                    case 'Home': e.preventDefault(); show(0); break;
                    case 'End':  e.preventDefault(); show(slides.length - 1); break;
                    case 'f': case 'F': fullscreen(); break;
                }
            });

            var fullBtn = document.getElementById('coraDeckFull');
            if (fullBtn) { fullBtn.addEventListener('click', fullscreen); }

            // touch: a swipe left/right moves a slide
            var startX = null;
            deck.addEventListener('touchstart', function (e) {
                startX = e.touches[0] ? e.touches[0].clientX : null;
            }, { passive: true });
            deck.addEventListener('touchend', function (e) {
                if (startX === null) { return; }
                var endX = e.changedTouches[0] ? e.changedTouches[0].clientX : startX;
                if (Math.abs(endX - startX) > 45) { show(endX < startX ? index + 1 : index - 1); }
                startX = null;
            }, { passive: true });

            show(0);
            deck.focus({ preventScroll: true });
        })();
        </script>
        <?php endif; ?>

    </div>

</body>
</html>
