<?php
namespace CottonCreativeStudio\CCSBrowser;
defined('ABSPATH') || exit;

/** Workspace assets and markup shared by the standalone admin route and an optional admin host. */
final class WorkspacePresenter {
    private static bool $enqueued = false;
    private static bool $embedded = false;
    private static bool $rendered = false;

    public static function enqueue_embedded(string $destination = 'workspace', array $arguments = []) {
        if (!Edition::pro() || !is_admin() || !current_user_can('upload_files')) {
            return new \WP_Error('ccsb_workspace_forbidden', 'CCSBrowser requires an authorized WordPress admin screen.', ['status'=>403]);
        }
        $target = CommanderIntegration::resolve($destination, $arguments);
        if (is_wp_error($target)) return $target;
        if (in_array($destination, ['preferences','native-library'], true)) {
            return new \WP_Error('ccsb_workspace_destination', 'This destination opens on its own admin screen.', ['status'=>400]);
        }
        return self::enqueue(true, $target);
    }

    public static function render_embedded(): bool {
        if (!self::$embedded || !is_admin() || !current_user_can('upload_files') || self::$rendered) return false;
        self::render();
        return true;
    }

    public static function enqueue(bool $embedded = false, ?array $destination = null, string $notice = ''): bool {
        if (self::$enqueued || !current_user_can('upload_files')) return false;
        self::$enqueued = true;
        self::$embedded = $embedded;
        wp_enqueue_style('dashicons');
        wp_enqueue_style('ccs-design', plugins_url('assets/ccs-design.css', FILE), [], FREE_DISTRIBUTION_VERSION);
        wp_enqueue_style('ccs-browser', plugins_url('assets/browser.css', FILE), ['ccs-design'], FREE_DISTRIBUTION_VERSION);
        wp_enqueue_script('ccsb-workspace', plugins_url('assets/workspace.js', FILE), [], FREE_DISTRIBUTION_VERSION, true);
        wp_enqueue_style('ccsb-inspector', plugins_url('assets/inspector.css', FILE), ['ccs-browser'], FREE_DISTRIBUTION_VERSION);
        wp_enqueue_script('ccsb-metadata', plugins_url('assets/metadata.js', FILE), [], FREE_DISTRIBUTION_VERSION, true);
        $scripts = ['ccsb-workspace','ccsb-metadata','ccsb-drawers','ccsb-workspace-services','wp-i18n'];
        $styles = ['ccsb-inspector'];
        if (!Edition::pro()) {
            wp_enqueue_script('ccsb-basic-inspector', plugins_url('assets/basic-inspector.js', FILE), ['ccsb-metadata'], FREE_DISTRIBUTION_VERSION, true);
            wp_enqueue_script('ccsb-standard-upload', plugins_url('assets/standard-upload.js', FILE), [], FREE_DISTRIBUTION_VERSION, true);
            array_push($scripts, 'ccsb-basic-inspector', 'ccsb-standard-upload');
        }
        $assets = apply_filters('ccsb_workspace_assets', ['scripts'=>$scripts, 'styles'=>$styles]);
        wp_enqueue_style('ccsb-layout', plugins_url('assets/layout.css', FILE), $assets['styles'], FREE_DISTRIBUTION_VERSION);
        wp_enqueue_script('ccsb-drawers', plugins_url('assets/drawers.js', FILE), [], FREE_DISTRIBUTION_VERSION, true);
        wp_enqueue_script('ccsb-workspace-services', plugins_url('assets/workspace-services.js', FILE), [], FREE_DISTRIBUTION_VERSION, true);
        wp_enqueue_style('ccsb-mobile',plugins_url('assets/mobile.css',FILE),['ccsb-layout'],FREE_DISTRIBUTION_VERSION);
        foreach (['mobile-history','mobile-preview','mobile-workspace','media-trash'] as $asset) {
            $handle='ccsb-'.$asset;
            wp_enqueue_script($handle,plugins_url('assets/'.$asset.'.js',FILE),[],FREE_DISTRIBUTION_VERSION,true);
            $assets['scripts'][]=$handle;
        }
        if (!$embedded) {
            wp_enqueue_style('ccsb-appearance', plugins_url('assets/appearance.css', FILE), ['ccsb-mobile'], FREE_DISTRIBUTION_VERSION);
            wp_set_script_translations('ccsb-workspace-services', 'ccs-browser');
            wp_enqueue_style('ccsb-admin-viewport', plugins_url('assets/admin-viewport.css', FILE), ['ccsb-mobile'], FREE_DISTRIBUTION_VERSION);
            wp_enqueue_script('ccsb-admin-viewport', plugins_url('assets/admin-viewport.js', FILE), ['ccs-browser','wp-i18n'], FREE_DISTRIBUTION_VERSION, true);
            wp_set_script_translations('ccsb-admin-viewport', 'ccs-browser');
            add_filter('admin_viewport_meta', static fn($viewport)=>str_contains($viewport,'viewport-fit=')?$viewport:$viewport.',viewport-fit=cover');
        }
        wp_enqueue_script('ccs-browser', plugins_url('assets/browser.js', FILE), $assets['scripts'], FREE_DISTRIBUTION_VERSION, true);
        wp_set_script_translations('ccs-browser', 'ccs-browser');
        wp_set_script_translations('ccsb-media-trash', 'ccs-browser');
        wp_add_inline_script('ccs-browser', 'window.ccsBrowserConfig = ' . wp_json_encode(apply_filters('ccsb_workspace_config', [
            'brandMark' => plugins_url('assets/ccs-mark.png', FILE),
            'version' => FREE_DISTRIBUTION_VERSION,
            'pro' => Edition::pro(),
            'embedded' => $embedded,
            'destination' => $destination,
            'launchError' => $notice,
            'inspectorUrl' => rest_url('ccs-browser/v1/inspector'),
            'trashUrl' => rest_url('ccs-browser/v1/trash'),
            'foldersUrl' => rest_url('ccs-browser/v1/folders'),
            'organizationUrl' => rest_url('ccs-browser/v1/organization'),
            'userId' => get_current_user_id(),
            'siteScope' => Edition::site_scope(),
            'canManage' => Organization::can_manage(),
            'collectionUrl' => rest_url('ccs-browser/v1/media'),
            'mediaUrl' => rest_url('wp/v2/media'),
            'nonce' => wp_create_nonce('wp_rest'),
            'renewNonce'=>admin_url('admin-ajax.php?action=ccsb_media_session'),
            'loginUrl'=>wp_login_url(Admin::url()),
            'libraryUrl' => Edition::classic(),
            'maxUpload' => wp_max_upload_size(),
            'siteName' => get_bloginfo('name'),
        ]), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
        return true;
    }

    public static function render(): void {
        if (!current_user_can('upload_files')) {
            wp_die(esc_html__('You do not have permission to access media.', 'ccs-browser'));
        }
        if (self::$rendered) return;
        self::$rendered = true;
        printf('<div id="ccs-browser" class="ccs-admin-theme%s" aria-label="CCSBrowser media workspace"><p role="status">%s</p></div>',
            self::$embedded ? ' ccsb-embedded' : '', esc_html__('Loading CCSBrowser…', 'ccs-browser'));
        echo '<noscript><p>' . esc_html__('CCSBrowser needs JavaScript. The native Media Library remains available.', 'ccs-browser')
            . ' <a href="' . esc_url(Edition::classic()) . '">' . esc_html__('Open Media Library', 'ccs-browser') . '</a></p></noscript>';
    }
}
