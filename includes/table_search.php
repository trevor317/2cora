<?php
/**
 * The one search box used by every data table.
 *
 * Renders a GET form with a magnifier, a pill field and a clear affordance.
 * Extra query parameters are carried through hidden inputs so searching never
 * silently drops the page's other filters.
 *
 * Usage:
 *   require_once __DIR__ . '/../includes/table_search.php';
 *   renderTableSearch($search, ['status' => $filter]);
 */

function coraSearchLike(string $term): string
{
    return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($term)) . '%';
}

/**
 * Read a validated search term from the query string.
 */
function coraSearchTerm(int $maxLength = 80): string
{
    $term = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($term) > $maxLength) {
        $term = mb_substr($term, 0, $maxLength);
    }
    return $term;
}

/**
 * @param string $value   Current search term (already read from the URL).
 * @param array  $hidden  Other query params to preserve.
 * @param string $placeholder
 * @param string $param   Query-string name; 'q' unless a page already uses another.
 */
function renderTableSearch(string $value, array $hidden = [], string $placeholder = 'Search by name…', string $param = 'q'): void
{
    $value = trim($value);

    // A "clear" link keeps every other filter and drops only the search term.
    $remaining = $_GET;
    unset($remaining[$param]);
    $clearUrl = '?' . http_build_query($remaining);
    ?>
    <form method="GET" class="cora-table-search" role="search">
        <?php foreach ($hidden as $key => $val): ?>
            <?php
            $isList = is_array($val);
            foreach ($isList ? $val : [$val] as $item):
                if ($item === '' || $item === null || $item === false) {
                    continue;
                }
            ?>
                <input type="hidden"
                       name="<?= htmlspecialchars((string)$key) ?><?= $isList ? '[]' : '' ?>"
                       value="<?= htmlspecialchars((string)$item) ?>">
            <?php endforeach; ?>
        <?php endforeach; ?>
        <span class="cora-table-search-box">
            <svg class="cora-table-search-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                 stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="11" cy="11" r="6.5"/>
                <path d="m16 16 4.5 4.5"/>
            </svg>
            <input type="search" name="<?= htmlspecialchars($param) ?>" value="<?= htmlspecialchars($value) ?>"
                   placeholder="<?= htmlspecialchars($placeholder) ?>" autocomplete="off"
                   aria-label="<?= htmlspecialchars($placeholder) ?>"<?= $value !== '' ? ' autofocus' : '' ?>>
            <?php if ($value !== ''): ?>
                <a class="cora-table-search-clear" href="<?= htmlspecialchars($clearUrl) ?>" aria-label="Clear search" title="Clear search">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                        <path d="m7 7 10 10M17 7 7 17"/>
                    </svg>
                </a>
            <?php endif; ?>
        </span>
        <button type="submit" class="cora-table-search-go">Search</button>
    </form>
    <?php
}
