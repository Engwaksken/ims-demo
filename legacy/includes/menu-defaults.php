<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Default sidebar entries for staff modules
|--------------------------------------------------------------------------
| Modules added after the original menu seed (Appointments, IT Support, HR) used
| to appear only once their migration SQL had been run. sidebar.php calls
| ims_ensure_default_menu_items() so a missing entry is created on the fly
| and granted to every staff role, including admin-added roles based on a
| staff role. Entries that already exist are left as configured in Menu
| Permissions; one with no role at all is granted to staff again.
| Costs one indexed SELECT per page view once the entries exist.
*/

if (!function_exists('ims_default_menu_items')) {
    function ims_default_menu_items(): array
    {
        return [
            'appointments' => ['icon' => 'fa-handshake', 'label' => 'Appointments', 'category' => 'Operations', 'sort_order' => 16],
            'it-support' => ['icon' => 'fa-screwdriver-wrench', 'label' => 'IT Support', 'category' => 'Operations', 'sort_order' => 17],
            'my-hr' => ['icon' => 'fa-id-card-clip', 'label' => 'My HR Docs', 'category' => 'People', 'sort_order' => 32],
            'budget-vs-actual' => ['icon' => 'fa-scale-balanced', 'label' => 'Budget vs Actual', 'category' => 'Finance', 'sort_order' => 6, 'roles' => ['Administrator', 'Finance', 'Accountant', 'Executive Director']],
            'quickbooks' => ['icon' => 'fa-file-invoice-dollar', 'label' => 'QuickBooks', 'category' => 'Finance', 'sort_order' => 31, 'roles' => ['Administrator', 'Finance', 'Accountant']],
            // 'roles': granted only to these roles instead of every staff role.
            'org-chart' => ['icon' => 'fa-sitemap', 'label' => 'Org Chart', 'category' => 'People', 'sort_order' => 29, 'roles' => array_values(array_diff(IMS_STAFF_ROLES, ['Reviewer']))],
            'hr-operations' => ['icon' => 'fa-people-roof', 'label' => 'HR Operations', 'category' => 'People', 'sort_order' => 30, 'roles' => ['Administrator', 'HR']],
            'recruitment' => ['icon' => 'fa-user-check', 'label' => 'Recruitment', 'category' => 'People', 'sort_order' => 31, 'roles' => ['Administrator', 'HR']],
        ];
    }
}

if (!function_exists('ims_ensure_default_menu_items')) {
    function ims_ensure_default_menu_items(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $defaults = ims_default_menu_items();
        $pages = [];
        foreach (array_keys($defaults) as $page) {
            $pages[] = $page;
            $pages[] = $page . '.php';
        }

        try {
            $marks = implode(',', array_fill(0, count($pages), '?'));
            $stmt = $conn->prepare(
                "SELECT mi.menu_id, mi.page, COUNT(mrp.menu_id) AS grants
                 FROM menu_items mi
                 LEFT JOIN menu_role_permissions mrp ON mrp.menu_id = mi.menu_id
                 WHERE mi.page IN ($marks)
                 GROUP BY mi.menu_id, mi.page"
            );
            if (!$stmt) {
                return;
            }
            $stmt->bind_param(str_repeat('s', count($pages)), ...$pages);
            $stmt->execute();
            $existing = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $existing[(string)preg_replace('/\.php$/', '', (string)$row['page'])] = $row;
            }
            $stmt->close();

            $grantTo = [];   // menu_id => page
            foreach ($defaults as $page => $item) {
                if (isset($existing[$page])) {
                    if ((int)$existing[$page]['grants'] === 0) {
                        $grantTo[(int)$existing[$page]['menu_id']] = $page;
                    }
                    continue;
                }
                $insert = $conn->prepare('INSERT INTO menu_items (page, icon, label, category, sort_order, is_active) VALUES (?, ?, ?, ?, ?, 1)');
                if (!$insert) {
                    continue;
                }
                $insert->bind_param('ssssi', $page, $item['icon'], $item['label'], $item['category'], $item['sort_order']);
                $insert->execute();
                $grantTo[(int)$insert->insert_id] = $page;
                $insert->close();
            }

            if (!$grantTo) {
                return;
            }

            $roles = ims_default_menu_roles($conn);
            $grant = $conn->prepare('INSERT IGNORE INTO menu_role_permissions (menu_id, role) VALUES (?, ?)');
            if (!$grant) {
                return;
            }
            foreach ($grantTo as $menuId => $page) {
                foreach ($defaults[$page]['roles'] ?? $roles as $role) {
                    $grant->bind_param('is', $menuId, $role);
                    $grant->execute();
                }
            }
            $grant->close();
        } catch (Throwable $e) {
            error_log('ims_ensure_default_menu_items: ' . $e->getMessage());
        }
    }
}

/** Built-in staff roles plus admin-added roles whose base role is a staff role. */
if (!function_exists('ims_default_menu_roles')) {
    function ims_default_menu_roles(mysqli $conn): array
    {
        $staff = defined('IMS_STAFF_ROLES') ? IMS_STAFF_ROLES : ['Administrator', 'Staff'];
        $roles = $staff;

        if (function_exists('ims_effective_role')) {
            $result = $conn->query('SELECT DISTINCT role FROM menu_role_permissions');
            if ($result) {
                foreach ($result->fetch_all(MYSQLI_NUM) as [$role]) {
                    $role = (string)$role;
                    if (!in_array($role, $roles, true) && in_array(ims_effective_role($conn, $role), $staff, true)) {
                        $roles[] = $role;
                    }
                }
            }
        }

        return $roles;
    }
}

/*
| Sidebar entries renamed after they were first added. Each key is applied
| once (recorded in menu_relocations_applied), so a label or icon changed
| later in Menu Management is kept.
*/
if (!function_exists('ims_menu_label_renames')) {
    function ims_menu_label_renames(): array
    {
        return [
            'label:my-hr@2026-12-12' => ['my-hr', 'My HR Docs'],
        ];
    }
}

if (!function_exists('ims_apply_menu_label_renames')) {
    function ims_apply_menu_label_renames(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $renames = ims_menu_label_renames();
        if (!$renames) {
            return;
        }
        try {
            $conn->query(
                'CREATE TABLE IF NOT EXISTS menu_relocations_applied (
                    relocation_key VARCHAR(191) NOT NULL PRIMARY KEY,
                    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                 ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            $keys = array_keys($renames);
            $marks = implode(',', array_fill(0, count($keys), '?'));
            $stmt = $conn->prepare("SELECT relocation_key FROM menu_relocations_applied WHERE relocation_key IN ($marks)");
            if (!$stmt) {
                return;
            }
            $stmt->bind_param(str_repeat('s', count($keys)), ...$keys);
            $stmt->execute();
            $applied = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$key]) {
                $applied[(string)$key] = true;
            }
            $stmt->close();

            $pending = array_diff_key($renames, $applied);
            if (!$pending) {
                return;
            }
            $rename = $conn->prepare('UPDATE menu_items SET label = COALESCE(?, label), icon = COALESCE(?, icon) WHERE page IN (?, ?)');
            $mark = $conn->prepare('INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES (?)');
            if (!$rename || !$mark) {
                return;
            }
            foreach ($pending as $key => $change) {
                [$page, $label] = $change;
                $icon = $change[2] ?? null;
                $withExtension = $page . '.php';
                $rename->bind_param('ssss', $label, $icon, $page, $withExtension);
                $rename->execute();
                $mark->bind_param('s', $key);
                $mark->execute();
            }
            $rename->close();
            $mark->close();
        } catch (Throwable $e) {
            error_log('ims_apply_menu_label_renames: ' . $e->getMessage());
        }
    }
}

/*
|--------------------------------------------------------------------------
| My Asset Requests + Procurement = one "Procurement" entry
|--------------------------------------------------------------------------
| Runs once (key in menu_relocations_applied). Every role that had either
| entry gets Procurement; the page itself decides what each role sees. The
| old entry is hidden, not deleted. Menu Permissions stays in control after.
*/
if (!function_exists('ims_apply_menu_procurement_merge')) {
    function ims_apply_menu_procurement_merge(mysqli $conn): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $key = 'merge:my_requests-into-procurement@2026-12-12';
        try {
            // Table created by ims_apply_menu_label_renames(), which runs first.
            $check = $conn->query("SELECT 1 FROM menu_relocations_applied WHERE relocation_key = '$key'");
            if (!$check || $check->fetch_row()) {
                return;
            }
            $find = static function (string $page) use ($conn): array {
                $res = $conn->query("SELECT menu_id FROM menu_items WHERE page IN ('$page', '$page.php') ORDER BY is_active DESC, menu_id");

                return $res ? array_map(static fn(array $r): int => (int)$r[0], $res->fetch_all(MYSQLI_NUM)) : [];
            };
            $old = $find('my_requests');
            $keep = $find('manage_procurement')[0] ?? 0;
            if ($keep === 0 && $old) {
                $keep = array_shift($old);   // no Procurement entry yet: the old one becomes it
            }

            $conn->begin_transaction();
            $ok = true;
            if ($keep > 0) {
                $ok = (bool)$conn->query("UPDATE menu_items SET page = 'manage_procurement', label = 'Procurement', icon = 'fa-cart-shopping', is_active = 1 WHERE menu_id = $keep");
                foreach ($old as $id) {
                    $ok = $ok
                        && $conn->query("INSERT IGNORE INTO menu_role_permissions (menu_id, role) SELECT $keep, role FROM menu_role_permissions WHERE menu_id = $id")
                        && $conn->query("UPDATE menu_items SET is_active = 0 WHERE menu_id = $id");
                }
            }
            $ok = $ok && $conn->query("INSERT IGNORE INTO menu_relocations_applied (relocation_key) VALUES ('$key')");
            $ok ? $conn->commit() : $conn->rollback();
        } catch (Throwable $e) {
            error_log('ims_apply_menu_procurement_merge: ' . $e->getMessage());
        }
    }
}
