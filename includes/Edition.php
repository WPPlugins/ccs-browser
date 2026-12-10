<?php
namespace CottonCreativeStudio\CCSBrowser;
defined('ABSPATH') || exit;

/** Versioned, site-local extension registration. */
final class Edition {
    public const CONTRACT = 1;
    private static bool $pro = false;

    public static function register_pro(int $contract): bool {
        if ($contract !== self::CONTRACT || self::$pro) return false;
        self::$pro = true;
        return true;
    }

    public static function pro(): bool {
        return self::$pro;
    }

    public static function classic(): string {
        return add_query_arg('ccsb_native', '1', admin_url('upload.php'));
    }

    public static function site_scope(): string {
        return is_multisite() && !is_main_site() ? ':' . get_current_blog_id() : '';
    }
}
