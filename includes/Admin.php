<?php
namespace CottonCreativeStudio\CCSBrowser;
defined('ABSPATH') || exit;

final class Admin {
    private const PAGE = 'ccs-browser';
    private string $screen = '';

    public function register(): void {
        // Neutralize the retired primary-Media redirect in standalone Pro releases predating this menu.
        remove_action('load-upload.php', [MediaIntegration::class, 'primary']);
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_menu', static fn() => remove_submenu_page('upload.php', 'ccsb-classic-library'), 99);
        add_action('admin_init', [self::class, 'redirect_legacy']);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
    }

    public static function url(string $page = self::PAGE): string {
        return add_query_arg('page', $page, admin_url('upload.php'));
    }

    public function menu(): void {
        $screen = add_media_page('CCSBrowser', 'CCSBrowser', 'upload_files', self::PAGE, [$this, 'render']);
        if ($screen) {
            $this->screen = $screen;
            add_action('load-' . $screen, static function (): void {
                add_filter('admin_body_class', static fn($classes) => $classes . ' ccsb-workspace-page');
                do_action('ccsb_load_workspace');
            });
        }

        // Existing Pro-information bookmarks stay usable without adding a promotional menu item.
        $info = add_submenu_page('admin.php', __('CCSBrowser Pro', 'ccs-browser'), __('CCSBrowser Pro', 'ccs-browser'),
            'manage_options', 'ccsb-pro', [$this, 'pro_info']);
        if ($info) {
            add_action('load-' . $info, static function (): void {
                wp_enqueue_style('ccs-design', plugins_url('assets/ccs-design.css', FILE), [], FREE_DISTRIBUTION_VERSION);
                wp_enqueue_style('ccsb-pro-information', plugins_url('assets/pro-information.css', FILE), ['ccs-design'], FREE_DISTRIBUTION_VERSION);
            });
        }
    }

    public static function redirect_legacy(): void {
        global $pagenow;
        if ($pagenow !== 'admin.php' || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) return;
        // Read-only compatibility redirects carry only the original site's supported navigation arguments.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- No database write or privileged action.
        $page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (!in_array($page, [self::PAGE, 'ccsb-migration'], true)) return;
        if (!current_user_can($page === self::PAGE ? 'upload_files' : 'manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'ccs-browser'), '', ['response'=>403]);
        }
        $url = $page === 'ccsb-migration' ? Migration\Admin::url() : self::url($page);
        if ($page === self::PAGE) {
            $arguments = [];
            foreach (['ccsb_destination', 'ccsb_collection', 'ccsb_id'] as $key) {
                if (isset($_GET[$key]) && is_string($_GET[$key])) {
                    $arguments[$key] = sanitize_text_field(wp_unslash($_GET[$key]));
                }
            }
            $url = add_query_arg($arguments, $url);
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        wp_safe_redirect($url);
        exit;
    }

    public function assets(string $hook): void {
        if ($hook !== $this->screen || !current_user_can('upload_files')) return;
        $target = CommanderIntegration::request();
        WorkspacePresenter::enqueue(false, is_wp_error($target) ? null : $target, is_wp_error($target) ? $target->get_error_message() : '');
    }

    public function pro_info(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'ccs-browser'), '', ['response'=>403]);
        }
        require __DIR__ . '/ProInformation.php';
    }

    public function render(): void {
        if (!current_user_can('upload_files')) {
            wp_die(esc_html__('You do not have permission to access media.', 'ccs-browser'), '', ['response'=>403]);
        }
        WorkspacePresenter::render();
    }
}
