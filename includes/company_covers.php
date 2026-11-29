<?php
/**
 * Cover photographs for the platform overview (dashboard.php?scope=companies).
 *
 * The super admin's overview is a wall of near-identical cards, so every company
 * gets a different photograph and a different tint behind its name. Two rules:
 *
 *  - the picture is chosen by POSITION in the (name-sorted) company list, not by
 *    hashing the id, because a hash can hand two companies the same photograph.
 *    Position guarantees that no two cards on one page look alike.
 *  - the photographs are all ordinary trade: a market stall, a shop counter, a
 *    tailor's bench, coffee being picked. They read as microfinance without
 *    pretending to be pictures of the client's actual business.
 *
 * Pexels license, free for commercial use, no attribution required. See
 * public/assets/companies/CREDITS.txt.
 */

/**
 * Every cover carries two focal points: `focus` for the wide card on the
 * platform overview, and `rail_focus` for the short, wide crop in the side
 * navigation. They are different shapes (roughly 1.9:1 versus 2.7:1), so a crop
 * that shows a face on the card can crowd it in the rail. Tune `rail_focus`
 * per cover; it falls back to `focus` when omitted.
 *
 * @return array<int, array{file: string, tint: string, alt: string, focus: string, rail_focus?: string}>
 */
function coraCompanyCovers(): array
{
    return [
        [
            'file'  => 'cover-market-woman.jpg',
            'tint'  => 'forest',
            'alt'   => 'A trader seated behind her stall of fresh produce',
            'focus' => '50% 34%',
            'rail_focus' => '46% 28%',
        ],
        [
            'file'  => 'cover-coffee-picking.jpg',
            'tint'  => 'olive',
            'alt'   => 'A coffee farmer picking ripe cherries',
            'focus' => '50% 24%',
            'rail_focus' => '43% 24%',
        ],
        [
            'file'  => 'cover-shopkeeper.jpg',
            'tint'  => 'amber',
            'alt'   => 'A shopkeeper standing in front of his stocked shelves',
            'focus' => '50% 26%',
            'rail_focus' => '47% 22%',
        ],
        [
            'file'  => 'cover-tailoring.jpg',
            'tint'  => 'clay',
            'alt'   => 'Two tailors working at machines in a warm, crowded workshop',
            'focus' => '50% 40%',
            'rail_focus' => '50% 40%',
        ],
        [
            'file'  => 'cover-coffee-grove.jpg',
            'tint'  => 'forest',
            'alt'   => 'A grower inspecting branches in a coffee grove',
            'focus' => '50% 38%',
            'rail_focus' => '52% 32%',
        ],
        [
            'file'  => 'cover-street-trade.jpg',
            'tint'  => 'slate',
            'alt'   => 'Motorcycles and traders on a busy town street',
            'focus' => '50% 46%',
            'rail_focus' => '48% 44%',
        ],
        [
            'file'  => 'cover-textiles.jpg',
            'tint'  => 'plum',
            'alt'   => 'Rolls of printed cloth stacked in a fabric shop',
            'focus' => '50% 44%',
            'rail_focus' => '46% 40%',
        ],
        [
            'file'  => 'cover-kiosk.jpg',
            'tint'  => 'moss',
            'alt'   => 'A shopkeeper inside a small kiosk of provisions',
            'focus' => '50% 34%',
            'rail_focus' => '30% 18%',   // the face sits right of centre, low in the
                                         // frame; this lifts it clear of the scrim
        ],
    ];
}

/**
 * The same cover the overview card for $orgId used, resolved for one company.
 *
 * The overview assigns by position in the name-sorted list, so the rail has to
 * look the position up the same way — a hash of the id would drift from what the
 * super admin saw on the overview. Returns null when the company is unknown or
 * the database is unavailable; the rail then shows the plain brand block.
 */
function coraCompanyCoverForOrg(string $orgId): ?array
{
    static $cache = [];

    if ($orgId === '') {
        return null;
    }
    if (array_key_exists($orgId, $cache)) {
        return $cache[$orgId];
    }

    $cache[$orgId] = null;

    global $config;
    if (!is_array($config ?? null) || !function_exists('getDbConnection')) {
        return null;
    }

    try {
        $pdo = getDbConnection($config);
        $ids = $pdo->query("SELECT Organization_ID FROM ORGANIZATION ORDER BY Organization_Name ASC")
                  ->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return null;
    }

    $index = array_search($orgId, $ids, true);
    if ($index === false) {
        return null;
    }

    $cache[$orgId] = coraCompanyCover((int)$index);

    return $cache[$orgId];
}

/**
 * The cover for the company at $index in the name-sorted list.
 */
function coraCompanyCover(int $index): array
{
    $covers = coraCompanyCovers();
    $count  = count($covers);

    return $covers[(($index % $count) + $count) % $count];
}
