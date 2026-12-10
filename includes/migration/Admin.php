<?php
namespace CottonCreativeStudio\CCSBrowser\Migration;

use CottonCreativeStudio\CCSBrowser\Admin as BrowserAdmin;
use CottonCreativeStudio\CCSBrowser\Organization;
use const CottonCreativeStudio\CCSBrowser\FILE;
use const CottonCreativeStudio\CCSBrowser\FREE_DISTRIBUTION_VERSION;

defined('ABSPATH') || exit;

final class Admin {
    private const PAGE='ccsb-migration';

    public static function allowed(): bool {
        return current_user_can('manage_options') && Organization::can_manage();
    }

    public static function register(): void {
        add_action('admin_menu',[self::class,'menu'],25);
        add_action('rest_api_init',[self::class,'routes']);
    }

    public static function url(): string {
        return add_query_arg('page', self::PAGE, admin_url('tools.php'));
    }

    public static function menu(): void {
        $hook=add_management_page(__('Switch to CCSBrowser','ccs-browser'),apply_filters('ccsb_migration_menu_label', __('Migrate folders','ccs-browser')),
            'manage_options',self::PAGE,[self::class,'render']);
        if ($hook) add_action('load-'.$hook,[self::class,'assets']);
    }

    public static function assets(): void {
        if (!self::allowed()) return;
        wp_enqueue_style('ccs-design',plugins_url('assets/ccs-design.css',FILE),[],FREE_DISTRIBUTION_VERSION);
        wp_enqueue_style('ccsb-migration',plugins_url('assets/migration.css',FILE),['ccs-design'],FREE_DISTRIBUTION_VERSION);
        wp_enqueue_script('ccsb-migration',plugins_url('assets/migration.js',FILE),apply_filters('ccsb_migration_dependencies', ['wp-i18n']),FREE_DISTRIBUTION_VERSION,true);
        wp_set_script_translations('ccsb-migration','ccs-browser');
        wp_add_inline_script('ccsb-migration','window.ccsbMigration = '.wp_json_encode(apply_filters('ccsb_migration_config', [
            'api'=>rest_url('ccs-browser/v1/migration/'),
            'nonce'=>wp_create_nonce('wp_rest'),
        ]),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).';','before');
    }

    public static function render(): void {
        if (!self::allowed()) wp_die(esc_html__('You cannot manage migrations.','ccs-browser'),'', ['response'=>403]);
        ?>
        <main class="wrap ccs-admin-theme ccsb-migration" id="ccsb-migration">
            <header class="ccs-masthead">
                <img class="ccsb-migration-mark" src="<?php echo esc_url(plugins_url('assets/ccs-mark.png',FILE)); ?>" alt="CCS">
                <div><p><?php esc_html_e('Cotton Creative Studio','ccs-browser'); ?></p>
                    <h1><?php esc_html_e('Switch to CCSBrowser','ccs-browser'); ?></h1></div>
                <a href="<?php echo esc_url(BrowserAdmin::url()); ?>"><?php esc_html_e('Open workspace','ccs-browser'); ?></a>
            </header>
            <p class="ccsb-migration-intro"><?php esc_html_e('Bring your media organization with you. Your attachments, original files, generated images, public URLs and published content stay in place.','ccs-browser'); ?></p>
            <div class="ccsb-migration-notice" data-status role="status" aria-live="polite"></div>
            <div class="ccsb-migration-error" data-error role="alert" hidden></div>
            <section class="ccsb-migration-panel" data-job hidden aria-labelledby="ccsb-migration-job-title"></section>
            <div class="ccsb-migration-grid">
                <section class="ccsb-migration-panel">
                    <h2><?php esc_html_e('Import from another plugin','ccs-browser'); ?></h2>
                    <p><?php esc_html_e('Review compatible organization found on this site. The source plugin’s data stays available.','ccs-browser'); ?></p>
                    <div data-sources></div>
                    <button class="button" type="button" data-scan><?php esc_html_e('Refresh sources','ccs-browser'); ?></button>
                </section>
                <?php do_action('ccsb_migration_panels'); ?>
                <section class="ccsb-migration-panel">
                    <h2><?php esc_html_e('Migration history','ccs-browser'); ?></h2>
                    <p><?php esc_html_e('Resume, inspect or undo an operation started by your account.','ccs-browser'); ?></p>
                    <div data-history></div>
                </section>
            </div>
        </main>
        <?php
    }

    public static function routes(): void {
        $route=static function (string $path,string $methods,callable $handler) {
            register_rest_route('ccs-browser/v1','/migration/'.$path,[
                'methods'=>$methods,
                'permission_callback'=>static function () {
                    if (!self::allowed()) return Organization::error(__('Administrator migration access is required.', 'ccs-browser'),is_user_logged_in()?403:401);
                    return Store::install() ? true : Organization::error(__('Migration storage is unavailable.', 'ccs-browser'),503);
                },
                'callback'=>static function (\WP_REST_Request $request) use ($handler) {
                    if (strlen($request->get_body())>2100000) return Organization::error(__('This import batch is too large.', 'ccs-browser'),413);
                    $data=$handler($request);
                    return is_wp_error($data) || $data instanceof \WP_REST_Response ? $data : new \WP_REST_Response($data,200,['Cache-Control'=>'private, no-store']);
                },
            ]);
        };
        $route('sources','GET',static fn()=>array_values(array_filter(array_map([Sources::class,'detect'],Sources::keys()))));
        $route('jobs','GET',static fn()=>Store::list());
        $route('jobs','POST',static function ($request) {
            $source=$request->get_param('source');
            if (!is_string($source) || !in_array($source, apply_filters('ccsb_migration_sources', Sources::keys()), true)) return Organization::error(__('Choose a migration source.', 'ccs-browser'),400);
            $result=Jobs::start($source);
            return is_wp_error($result) || $result instanceof \WP_REST_Response ? $result : Jobs::describe($result);
        });
        $route('jobs/(?P<id>[1-9][0-9]{0,15})','GET',static function ($request) {
            $job=Store::get((int)$request->get_url_params()['id']);
            return $job?Jobs::describe($job,max(0,(int)$request->get_param('after'))):Organization::error(__('This migration is unavailable.', 'ccs-browser'),404);
        });
        $route('jobs/(?P<id>[1-9][0-9]{0,15})','POST',static function ($request) {
            $id=(int)$request->get_url_params()['id'];
            $body=$request->get_json_params();
            $command=$body['command']??null;
            $result=apply_filters('ccsb_migration_command', null, $id, $command, $body);
            if ($result===null) {
                $confirmed=($body['confirmed']??false)===true;
                $result=match($command) {
                    'step'=>Jobs::step($id),
                    'confirm'=>$confirmed?Jobs::confirm($id,($body['includePrivate']??false)===true):false,
                    'undo'=>$confirmed?Jobs::begin_undo($id):false,
                    'discard'=>$confirmed?Jobs::discard($id):false,
                    default=>false,
                };
            }
            if (!$result) return Organization::error(__('Explicitly confirm this migration action.', 'ccs-browser'),400);
            return is_wp_error($result) || $result instanceof \WP_REST_Response ? $result : Jobs::describe($result);
        });
    }
}
