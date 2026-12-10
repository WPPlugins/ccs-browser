<?php
namespace CottonCreativeStudio\CCSBrowser;
defined('ABSPATH') || exit;

/** Keep existing file journals and attachments safe when the workspace extension is inactive. */
final class RecoveryGuard {
    public static function pending(int $id): bool {
        if (get_option('ccsb_management_schema') !== '1') return false;
        global $wpdb;
        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT token FROM %i WHERE attachment_id=%d AND state IN ('pending','committed') LIMIT 1",
            Organization::table('journal'), $id
        ));
        return $found !== null || $wpdb->last_error !== '';
    }

    public static function protect_pending($result, \WP_Post $post) {
        return self::pending($post->ID) ? false : $result;
    }

    public static function deleted(int $id, \WP_Post $post): void {
        if ($post->post_type !== 'attachment' || get_option('ccsb_management_schema') !== '1') return;
        global $wpdb;
        $wpdb->delete(Organization::table('hashes'), ['attachment_id'=>$id]);
        $wpdb->query($wpdb->prepare(
            'DELETE j,c FROM %i j LEFT JOIN %i c ON c.token=j.token WHERE j.attachment_id=%d',
            Organization::table('journal'), Organization::table('journal_chunks'), $id
        ));
    }
}
