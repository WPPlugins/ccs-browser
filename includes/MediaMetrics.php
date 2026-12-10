<?php
namespace CottonCreativeStudio\CCSBrowser;
defined('ABSPATH') || exit;

/** Older imports are indexed in short site-local batches. Native metadata hooks index current writes. */
final class MediaMetrics {
    private const CURSOR = 'ccsb_metrics_cursor';
    private const READY = 'ccsb_metrics_ready';
    public const EVENT = 'ccsb_metrics_backfill';

    public static function register(): void {
        add_action(self::EVENT, static fn() => self::advance(250));
        add_action('ccsb_load_workspace', [self::class, 'schedule']);
        if (!Edition::pro()) {
            add_action('added_post_meta', [self::class, 'invalidate_extension_index'], 10, 3);
            add_action('updated_post_meta', [self::class, 'invalidate_extension_index'], 10, 3);
        }
    }

    public static function schedule(): void {
        if (!get_option(self::ready_option()) && !wp_next_scheduled(self::EVENT)) {
            wp_schedule_single_event(time() + 10, self::EVENT);
        }
    }

    public static function needed(array $filters, string $sort): bool {
        return str_starts_with($sort, 'size_') || (bool) array_intersect(array_keys($filters),
            ['sizeMin','sizeMax','widthMin','widthMax','heightMin','heightMax','orientation']);
    }

    /** Restrict the public pending indicator to visible files with unindexed metrics. */
    public static function missing_clause(): string {
        global $wpdb;
        $geometry = apply_filters('ccsb_metrics_geometry_key', '');
        $missing = $wpdb->prepare(" AND (NOT EXISTS (SELECT 1 FROM %i ccsb_bytes
            WHERE ccsb_bytes.post_id=$wpdb->posts.ID AND ccsb_bytes.meta_key=%s)", $wpdb->postmeta, FileSize::KEY);
        if ($geometry) {
            $missing .= $wpdb->prepare(" OR ($wpdb->posts.post_mime_type LIKE %s AND NOT EXISTS
                (SELECT 1 FROM %i ccsb_geometry WHERE ccsb_geometry.post_id=$wpdb->posts.ID
                 AND ccsb_geometry.meta_key=%s))", 'image/%', $wpdb->postmeta, $geometry);
        }
        return $missing . ')';
    }

    private static function ready_option(): string {
        return Edition::pro() ? self::READY : 'ccsb_size_metrics_ready';
    }

    /** Changes made with Free must be reconsidered when the advanced indexer returns. */
    public static function invalidate_extension_index($meta, int $id, string $key): void {
        if (!in_array($key, ['_wp_attached_file', '_wp_attachment_metadata'], true)
            || get_option('ccsb_management_schema') !== '1' || get_post_type($id) !== 'attachment') return;
        global $wpdb;
        $wpdb->delete(Organization::table('hashes'), ['attachment_id'=>$id]);
        delete_option('ccsb_hash_cursor');
        if ($key === '_wp_attachment_metadata') {
            delete_post_meta($id, '_ccsb_dimensions');
            delete_option(self::CURSOR);
            delete_option(self::READY);
        }
    }

    public static function advance(int $limit = 80): bool {
        if (get_option(self::ready_option())) return true;
        $complete = self::lock(static function () use ($limit) {
            global $wpdb;
            if (get_option(self::ready_option())) return true;
            $geometry = apply_filters('ccsb_metrics_geometry_key', '');
            $cursor_key = $geometry ? self::CURSOR : 'ccsb_size_metrics_cursor';
            $cursor = (int) get_option($cursor_key, 0);
            $rows = $wpdb->get_results($wpdb->prepare("SELECT p.ID, p.post_mime_type,
                EXISTS (SELECT 1 FROM $wpdb->postmeta m FORCE INDEX (post_id) WHERE m.post_id=p.ID AND m.meta_key=%s) has_bytes,
                EXISTS (SELECT 1 FROM $wpdb->postmeta m FORCE INDEX (post_id) WHERE m.post_id=p.ID AND m.meta_key=%s) has_geometry
                FROM $wpdb->posts p WHERE p.ID>%d AND p.post_type='attachment' ORDER BY p.ID LIMIT %d",
                FileSize::KEY, $geometry, $cursor, $limit));
            if (!is_array($rows)) return false;
            $missing = array_filter($rows, static fn($row) => !$row->has_bytes ||
                ($geometry && !$row->has_geometry && str_starts_with($row->post_mime_type,'image/')));
            if ($missing) {
                _prime_post_caches(array_map('intval',array_column($missing,'ID')), false, true);
            }
            $started = microtime(true);
            $processed = 0;
            foreach ($rows as $row) {
                $id = (int) $row->ID;
                if (!$row->has_bytes) FileSize::refresh($id);
                if ($geometry && !$row->has_geometry && str_starts_with($row->post_mime_type,'image/')) do_action('ccsb_index_geometry', $id);
                $cursor = $id;
                $processed++;
                if (microtime(true) - $started >= .16) break;
            }
            update_option($cursor_key,$cursor,false);
            if ($processed === count($rows) && $processed < $limit) {
                update_option(self::ready_option(),1,false);
                return true;
            }
            return false;
        });
        if ($complete !== true) self::schedule();
        return $complete === true;
    }
    private static function lock(callable $index): bool {
        global $wpdb;
        $key = 'ccsb-ops:' . md5(DB_NAME . ':' . $wpdb->prefix . ':metrics');
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $key)) !== '1') return false;
        try { return $index(); }
        finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key)); }
    }
}
