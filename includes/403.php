<!DOCTYPE html>
<html lang="en" class="cora-denied">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Access Denied – CORA</title>
    <style>
        @font-face {
            font-family: 'Plus Jakarta Sans CA';
            src: url('/CORA/public/assets/fonts/plus-jakarta-sans-latin-wght.woff2') format('woff2');
            font-weight: 400 800;
            font-style: normal;
            font-display: swap;
        }

        /* Fernly palette, kept inline so this page renders even when the theme
           includes cannot be loaded. Ratios: ink 17.4, muted 5.0, accent 5.7. */
        :root {
            --bg: #E9EBE9;
            --card: #FDFDFC;
            --border: #E3E7E4;
            --ink: #131A15;
            --muted: #5C655F;
            --accent: #1D7347;
            --accent-deep: #0D3521;
            --danger-ink: #A83232;
            --shadow: 0 1px 2px rgb(19 26 21 / 0.04), 0 8px 24px -12px rgb(19 26 21 / 0.10);
        }

        * { box-sizing: border-box; }

        html, body { height: 100%; }

        body {
            margin: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            background:
                radial-gradient(60% 50% at 100% 0%, rgba(125, 170, 141, 0.18), transparent 62%),
                radial-gradient(55% 45% at 0% 100%, rgba(29, 115, 71, 0.12), transparent 64%),
                var(--bg);
            color: var(--ink);
            font-family: 'Plus Jakarta Sans CA', 'Plus Jakarta Sans', ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif;
            font-variant-numeric: tabular-nums;
            -webkit-font-smoothing: antialiased;
        }

        .error-card {
            width: min(440px, 100%);
            padding: 40px 32px;
            text-align: center;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 20px;
            box-shadow: var(--shadow);
        }

        .error-mark {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 52px;
            height: 52px;
            margin-bottom: 18px;
            border-radius: 999px;
            background: rgba(168, 50, 50, 0.10);
            color: var(--danger-ink);
        }

        .error-code {
            margin: 0;
            font-size: 3rem;
            font-weight: 800;
            letter-spacing: -0.03em;
            line-height: 1;
            color: var(--accent-deep);
        }

        .error-title {
            margin: 10px 0 6px;
            font-size: 0.95rem;
            font-weight: 800;
        }

        .error-text {
            margin: 0 auto 24px;
            max-width: 30ch;
            font-size: 0.8rem;
            font-weight: 500;
            line-height: 1.55;
            color: var(--muted);
        }

        .error-action {
            display: inline-block;
            padding: 11px 22px;
            border-radius: 999px;
            background: linear-gradient(180deg, var(--accent), var(--accent-deep));
            color: #F2F8F4;
            font-size: 0.8rem;
            font-weight: 700;
            text-decoration: none;
            box-shadow: 0 1px 2px rgb(19 26 21 / 0.10), 0 10px 22px -14px rgba(13, 53, 33, 0.7);
        }

        .error-action:hover { background: var(--accent-deep); }

        .error-action:focus-visible {
            outline: none;
            box-shadow: 0 0 0 3px var(--card), 0 0 0 5px var(--accent);
        }

        @media (max-width: 420px) {
            .error-card { padding: 32px 22px; }
            .error-code { font-size: 2.5rem; }
        }
    </style>
</head>
<body>
    <main class="error-card">
        <span class="error-mark" aria-hidden="true">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <rect x="4" y="10.5" width="16" height="10" rx="2.5"></rect>
                <path d="M8 10.5V7a4 4 0 0 1 8 0v3.5"></path>
            </svg>
        </span>
        <p class="error-code">403</p>
        <h1 class="error-title">Access denied</h1>
        <p class="error-text">You don't have permission to view this page. If you think this is a mistake, ask your company administrator.</p>
        <a class="error-action" href="javascript:history.back()">Go back</a>
    </main>
</body>
</html>
