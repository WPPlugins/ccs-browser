<?php
namespace CottonCreativeStudio\CCSBrowser;

defined('ABSPATH') || exit;

/** Shared folder tree and placements, with separate private favorites. */
final class Organization {
    public const SCHEMA = '1';

    public static function table(string $name): string {
        return $GLOBALS['wpdb']->prefix . 'ccsb_' . $name;
    }

    public static function error(string $message, int $status = 409): \WP_Error {
        return new \WP_Error('ccsb_organization', $message, ['status' => $status]);
    }

    public static function install(): bool {
        if (get_option('ccsb_schema') === self::SCHEMA) {
            return true;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        $folders = self::table('folders');
        $placements = self::table('placements');
        $favorites = self::table('favorites');
        dbDelta("CREATE TABLE $folders (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
            name varchar(120) NOT NULL,
            color varchar(7) NOT NULL DEFAULT '#52806a',
            position int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY siblings (parent_id,position)
        ) ENGINE=InnoDB $collate;
        CREATE TABLE $placements (
            attachment_id bigint(20) unsigned NOT NULL,
            folder_id bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (attachment_id),
            KEY folder (folder_id)
        ) ENGINE=InnoDB $collate;
        CREATE TABLE $favorites (
            user_id bigint(20) unsigned NOT NULL,
            attachment_id bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (user_id,attachment_id),
            KEY attachment (attachment_id)
        ) ENGINE=InnoDB $collate;");
        foreach ([$folders, $placements, $favorites] as $table) {
            $engine = $wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table));
            if (strcasecmp((string) $engine, 'InnoDB') !== 0) {
                return false;
            }
        }
        update_option('ccsb_schema', self::SCHEMA);
        return true;
    }

    public static function can_manage(): bool {
        return current_user_can('upload_files') && current_user_can('edit_others_posts');
    }

    public static function ownership_sql(string $alias): string {
        return current_user_can('edit_others_posts') ? '' : ' AND ' . $alias . '.post_author = ' . get_current_user_id();
    }

    public static function tree(): array {
        global $wpdb;
        $folders = self::table('folders');
        $placements = self::table('placements');
        $owner = self::ownership_sql('p');
        $assigned = $wpdb->get_results("SELECT m.attachment_id, m.folder_id FROM $placements m
            JOIN $wpdb->posts p ON p.ID=m.attachment_id AND p.post_type='attachment' AND p.post_status='inherit' $owner", OBJECT_K);
        $counts = [];
        foreach (LocalMedia::readable_posts(array_keys($assigned ?: [])) as $post) {
            $folder = (int) $assigned[$post->ID]->folder_id;
            $counts[$folder] = ($counts[$folder] ?? 0) + 1;
        }
        $rows = $wpdb->get_results("SELECT * FROM $folders ORDER BY position, id", ARRAY_A) ?: [];
        $children = array_count_values(array_column($rows, 'parent_id'));
        return array_map(static function ($row) use ($counts, $children) {
            $id = (int) $row['id'];
            return apply_filters('ccsb_folder_summary', [
                'id' => $id, 'parent' => (int) $row['parent_id'], 'name' => $row['name'],
                'mediaCount' => ($counts[$id] ?? 0), 'folderCount' => $children[$id] ?? 0,
            ], $row);
        }, $rows);
    }

    public static function folder_for(int $attachment): int {
        global $wpdb;
        $table = self::table('placements');
        $folder = (int) $wpdb->get_var($wpdb->prepare("SELECT folder_id FROM $table WHERE attachment_id=%d", $attachment));
        return $folder && self::folder_exists($folder) ? $folder : 0;
    }

    public static function folder_exists(int $id): bool {
        global $wpdb;
        return $id === 0 || (bool) $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE id=%d', self::table('folders'), $id));
    }

    /**
     * A site-scoped MySQL/MariaDB lock serializes graph changes, assignments and cleanup.
     * All writes in an operation commit together. Capability and graph checks run inside the lock.
     */
    public static function write(callable $operation) {
        global $wpdb;
        $lock = 'ccsb:' . md5(DB_NAME . ':' . $wpdb->prefix);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== '1') {
            return self::error('The workspace is busy. Please retry.', 503);
        }
        try {
            self::checked($wpdb->query('START TRANSACTION'));
            $result = $operation();
            if (is_wp_error($result)) {
                $wpdb->query('ROLLBACK');
            } else {
                self::checked($wpdb->query('COMMIT'));
            }
            return $result;
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            return self::error('Could not update the workspace. Please retry.', 500);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    private static function checked($result): void {
        if ($result === false) {
            throw new \RuntimeException('Organization database write failed.');
        }
    }

    public static function create(string $name, int $parent, array $attributes = []) {
        return self::write(static function () use ($name, $parent, $attributes) {
            global $wpdb;
            $table = self::table('folders');
            if (!self::folder_exists($parent)) {
                return self::error('The parent folder no longer exists.', 404);
            }
            $position = $wpdb->get_var($wpdb->prepare("SELECT MAX(position) FROM $table WHERE parent_id=%d", $parent));
            self::checked($wpdb->insert($table, ['name' => $name, 'parent_id' => $parent,
                'position' => (int) $position + 1], ['%s', '%d', '%d']));
            $id = (int) $wpdb->insert_id;
            do_action('ccsb_folder_attributes_write', $id, $attributes);
            return ['id' => $id];
        });
    }

    public static function update(int $id, array $values, array $attributes = []) {
        return self::write(static function () use ($id, $values, $attributes) {
            global $wpdb;
            $table = self::table('folders');
            $parents = $wpdb->get_results("SELECT id, parent_id FROM $table", OBJECT_K) ?: [];
            if (!isset($parents[$id])) {
                return self::error('This folder no longer exists.', 404);
            }
            $changes = array_intersect_key($values, ['name' => true]);
            if (isset($values['parent']) || isset($values['before'])) {
                $parent = (int) ($values['parent'] ?? $parents[$id]->parent_id);
                $before = (int) ($values['before'] ?? 0);
                $visited = [];
                for ($ancestor = $parent; $ancestor !== 0; $ancestor = (int) $parents[$ancestor]->parent_id) {
                    if (!isset($parents[$ancestor])) {
                        return self::error('The destination folder no longer exists.', 404);
                    }
                    if ($ancestor === $id || isset($visited[$ancestor])) {
                        return self::error('A folder cannot be moved into itself or a descendant.');
                    }
                    $visited[$ancestor] = true;
                }
                $siblings = array_map('intval', $wpdb->get_col($wpdb->prepare(
                    "SELECT id FROM $table WHERE parent_id=%d AND id<>%d ORDER BY position, id", $parent, $id
                )));
                $offset = $before ? array_search($before, $siblings, true) : count($siblings);
                if ($offset === false) {
                    return self::error('The target sibling changed. Refresh the workspace and retry.');
                }
                array_splice($siblings, $offset, 0, [$id]);
                foreach ($siblings as $position => $sibling) {
                    $ordering = ['parent_id' => $parent, 'position' => $position];
                    self::checked($wpdb->update($table, $sibling === $id ? $ordering + $changes : $ordering, ['id' => $sibling]));
                }
            } elseif ($changes) {
                self::checked($wpdb->update($table, $changes, ['id' => $id]));
            }
            do_action('ccsb_folder_attributes_write', $id, $attributes);
            Migration\Store::protect(1,[$id]);
            return ['id' => $id];
        });
    }

    public static function delete(int $id) {
        return self::write(static function () use ($id) {
            global $wpdb;
            $table = self::table('folders');
            $parent = $wpdb->get_var($wpdb->prepare("SELECT parent_id FROM $table WHERE id=%d", $id));
            if ($parent === null) {
                return self::error('This folder no longer exists.', 404);
            }
            $next = (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(position) FROM $table WHERE parent_id=%d", $parent));
            foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM $table WHERE parent_id=%d ORDER BY position,id", $id)) as $child) {
                self::checked($wpdb->update($table, ['parent_id' => $parent, 'position' => ++$next], ['id' => $child]));
            }
            self::checked($wpdb->delete(self::table('placements'), ['folder_id' => $id]));
            self::checked($wpdb->delete($table, ['id' => $id]));
            return ['parent' => (int) $parent];
        });
    }

    public static function media(array $ids, ?int $folder, ?bool $favorite) {
        if ($favorite !== null && !Edition::pro()) return self::error(__('Unsupported organization operation.', 'ccs-browser'), 400);
        return self::write(static function () use ($ids, $folder, $favorite) {
            global $wpdb;
            if ($folder !== null && !self::folder_exists($folder)) {
                return self::error('The destination folder no longer exists.', 404);
            }
            if ($favorite !== null && !$wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM $wpdb->users WHERE ID=%d FOR UPDATE", get_current_user_id()
            ))) {
                return self::error('Your user session is unavailable.', 403);
            }
            sort($ids, SORT_NUMERIC);
            $can_edit_others = current_user_can('edit_others_posts') ? 1 : 0;
            $user = get_current_user_id();
            foreach ($ids as $id) {
                $exists = $wpdb->get_var($wpdb->prepare(
                    "SELECT ID FROM %i WHERE ID=%d AND post_type='attachment' AND post_status='inherit'
                        AND (%d=1 OR post_author=%d) FOR UPDATE", $wpdb->posts, $id, $can_edit_others, $user
                ));
                if (!$exists || !LocalMedia::readable(get_post($id)) || ($folder !== null && !current_user_can('edit_post', $id))) {
                    return self::error('One or more files are unavailable or you do not have permission.', 403);
                }
            }
            if ($folder !== null) Migration\Store::protect(3,$ids);
            foreach ($ids as $id) {
                if ($folder !== null) {
                    $table = self::table('placements');
                    self::checked($folder ? $wpdb->replace($table, ['attachment_id' => $id, 'folder_id' => $folder], ['%d', '%d'])
                        : $wpdb->delete($table, ['attachment_id' => $id]));
                }
                if ($favorite !== null) do_action('ccsb_write_favorite', $id, $favorite, $user);
            }
            return ['updated' => count($ids)];
        });
    }

    public static function cleanup_attachment(int $id, \WP_Post $post): void {
        if ($post->post_type !== 'attachment' || get_option('ccsb_schema') !== self::SCHEMA) {
            return;
        }
        // The native deletion waits on any assignment's row lock before reaching this hook.
        global $wpdb;
        $wpdb->delete(self::table('placements'), ['attachment_id' => $id]);
        $wpdb->delete(self::table('favorites'), ['attachment_id' => $id]);
    }

    public static function cleanup_user(int $id): void {
        if (get_option('ccsb_schema') !== self::SCHEMA) {
            return;
        }
        $GLOBALS['wpdb']->delete(self::table('favorites'), ['user_id' => $id]);
    }
}
