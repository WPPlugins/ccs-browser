<?php
namespace CottonCreativeStudio\CCSBrowser\Migration;

defined('ABSPATH') || exit;

final class Matching {
    public static function accessible(int $id): bool {
        $post=get_post($id);
        return $post && $post->post_type==='attachment' && $post->post_status==='inherit'
            && current_user_can('edit_post',$id) && current_user_can('read_post',$id);
    }

    public static function revalidate(int $id,array $ref,bool $same): bool {
        return (bool) apply_filters('ccsb_migration_revalidate', false, $id, $ref, $same);
    }

    public static function resolve(array|int $ref, bool $same): array {
        if (is_int($ref)) return self::accessible($ref) ? [$ref,''] : [0,'missing-attachment'];
        return apply_filters('ccsb_migration_match', [0,'unverified-identity'], $ref, $same);
    }
}
