<?php
/**
 * Plugin Name: CCSBrowser
 * Description: A focused, desktop-inspired workspace for your WordPress media.
 * Version: 0.9.16
 * Author: Cotton Creative Studio
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Text Domain: ccs-browser
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */
namespace CottonCreativeStudio\CCSBrowser;

defined('ABSPATH') || exit;
// The Media engine compatibility identifier used by existing CCSWorkspace Pro.
const VERSION = '0.9.13';
const FREE_DISTRIBUTION_VERSION = '0.9.16';
const FILE = __FILE__;
foreach (['Edition','Organization','OrganizationApi','FileSize','MediaRepository','RestApi','Admin',
    'CommanderIntegration','WorkspacePresenter','LocalMedia','InspectorApi','MediaMetrics','RecoveryGuard','MediaTrash'] as $ccsb_class) {
    require_once __DIR__ . '/includes/' . $ccsb_class . '.php';
}
foreach (['Format','Sources','Store','Matching','Effects','Jobs','Admin'] as $ccsb_class) {
    require_once __DIR__ . '/includes/migration/' . $ccsb_class . '.php';
}
unset($ccsb_class);
add_action('wp_ajax_ccsb_media_session',static function (): void {
    if (!current_user_can('upload_files')) wp_send_json_error(null,403);
    wp_send_json_success(['nonce'=>wp_create_nonce('wp_rest'),'user'=>get_current_user_id()]);
});
register_activation_hook(FILE, [Organization::class, 'install']);
register_deactivation_hook(FILE, static function () {
    wp_clear_scheduled_hook(MediaMetrics::EVENT);
    wp_clear_scheduled_hook('ccsb_hash_backfill');
    wp_clear_scheduled_hook('ccsb_media_recovery');
});
add_filter('pre_delete_attachment', [RecoveryGuard::class, 'protect_pending'], 10, 2);
add_action('deleted_post', [RecoveryGuard::class, 'deleted'], 10, 2);
add_action('deleted_post', [Organization::class, 'cleanup_attachment'], 10, 2);
add_action('deleted_user', [Organization::class, 'cleanup_user']);
add_action('remove_user_from_blog', static function ($id, $blog) {
    if ((int) $blog === get_current_blog_id()) Organization::cleanup_user((int) $id);
}, 10, 2);
add_action('added_post_meta', [FileSize::class, 'changed'], 10, 3);
add_action('updated_post_meta', [FileSize::class, 'changed'], 10, 3);
add_action('plugins_loaded', static function () {
    do_action('ccsb_register_extensions', Edition::CONTRACT);
    // Older standalone Pro versions already load these classes from their own package.
    foreach (['BuilderReferences','MediaUsage','MediaFileSafety'] as $class) {
        if (!class_exists(__NAMESPACE__ . '\\' . $class, false)) require_once __DIR__ . '/includes/' . $class . '.php';
    }
    MediaTrash::register();
    MediaMetrics::register();
    Migration\Admin::register();
    CommanderIntegration::register();
    (new Admin())->register();
    (new InspectorApi())->register();
    (new OrganizationApi())->register();
    (new RestApi(new MediaRepository()))->register();
    do_action('ccs_browser_loaded', VERSION);
});
