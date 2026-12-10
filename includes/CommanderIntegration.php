<?php
namespace CottonCreativeStudio\CCSBrowser;
defined('ABSPATH') || exit;

/** Optional, site-local discovery and read-only navigation for WordPress admin consumers. */
final class CommanderIntegration {
    public const CONTRACT = '1.0.0';
    public const PRODUCT = 'ccs-browser';
    public const COLLECTIONS = ['all', 'recent', 'image', 'video', 'audio', 'document', 'unorganized'];
    private const ID_DESTINATIONS = ['folder', 'attachment'];

    public static function register(): void {
        add_filter('ccs_commander_products', [self::class, 'discover']);
    }

    public static function discover(array $products): array {
        $available = current_user_can('upload_files');
        $products[self::PRODUCT] = [
            'product_id' => self::PRODUCT,
            'name' => 'CCSBrowser',
            'product_version' => FREE_DISTRIBUTION_VERSION,
            'contract_version' => self::CONTRACT,
            'active' => true,
            'available' => $available,
            'required_capability' => 'upload_files',
            'capabilities' => [
                'workspace', 'grid', 'list', 'column', 'virtual_folders', 'admin_deep_links',
            ],
            'destinations' => [
                'workspace' => ['label'=>'Media workspace', 'capability'=>'upload_files', 'url'=>$available ? self::admin('workspace') : null],
                'native-library' => ['label'=>'Classic Media Library', 'capability'=>'upload_files', 'url'=>$available ? self::admin('native-library') : null],
                'folder' => ['capability'=>'upload_files', 'parameter'=>'id'],
                'collection' => ['capability'=>'upload_files', 'parameter'=>'collection', 'values'=>self::collections()],
                'attachment' => ['capability'=>'read_post', 'parameter'=>'id', 'restriction'=>'workspace_attachment_access'],
            ],
            'actions' => [
                'browse_media' => ['capabilities'=>['upload_files'], 'destination'=>'workspace'],
                'organize_owned_media' => ['capabilities'=>['upload_files', 'edit_post'], 'destination'=>'workspace'],
                'manage_folder_tree' => ['capabilities'=>['upload_files', 'edit_others_posts'], 'destination'=>'workspace'],
            ],
            'design' => [
                'theme_class'=>'ccs-admin-theme',
                'style_handle'=>'ccs-design',
                'style_url'=>plugins_url('assets/ccs-design.css', FILE),
                'brand_mark'=>plugins_url('assets/ccs-mark.png', FILE),
            ],
            'callbacks' => [
                'resolve_url'=>[self::class, 'url'],
            ],
        ];
        $products[self::PRODUCT] = apply_filters('ccsb_commander_descriptor', $products[self::PRODUCT], $available);
        return $products;
    }

    private static function admin(string $destination): string {
        $url = $destination === 'native-library' ? Edition::classic() : Admin::url();
        return apply_filters('ccsb_commander_admin_url', $url, $destination);
    }

    private static function pages(): array {
        return apply_filters('ccsb_commander_pages', ['workspace','native-library']);
    }

    private static function collections(): array {
        return apply_filters('ccsb_commander_collections', self::COLLECTIONS);
    }

    private static function id_destinations(): array {
        return apply_filters('ccsb_commander_id_destinations', self::ID_DESTINATIONS);
    }

    /** Returns a canonical same-site admin URL. Access is evaluated again when the destination opens. */
    public static function url(string $destination = 'workspace', array $arguments = []) {
        $target = self::resolve($destination, $arguments);
        if (is_wp_error($target)) return $target;
        if (in_array($destination, self::pages(), true)) return self::admin($destination);
        return add_query_arg([
            'ccsb_destination'=>$destination,
            ...($destination === 'collection' ? ['ccsb_collection'=>$target['collection']] : ['ccsb_id'=>$target['id']]),
        ], self::admin('workspace'));
    }

    public static function request() {
        if (!array_key_exists('ccsb_destination', $_GET)) return null;
        $destination = $_GET['ccsb_destination'];
        if (!is_string($destination) || !in_array($destination, ['collection', ...self::id_destinations()], true)) {
            return self::invalid();
        }
        $arguments = [];
        if (isset($_GET['ccsb_id'])) $arguments['id'] = $_GET['ccsb_id'];
        if (isset($_GET['ccsb_collection'])) $arguments['collection'] = $_GET['ccsb_collection'];
        return self::resolve($destination, $arguments);
    }

    /** Shared validation for the URL helper, direct links and the optional embedded presenter. */
    public static function resolve(string $destination, array $arguments) {
        if (!current_user_can('upload_files')) {
            return new \WP_Error('ccsb_destination_forbidden', 'You do not have permission to open CCSBrowser.', ['status'=>403]);
        }
        if (in_array($destination, self::pages(), true)) {
            return $arguments === [] ? ['type'=>$destination] : self::invalid();
        }
        if ($destination === 'collection') {
            $collection = $arguments['collection'] ?? null;
            if (array_keys($arguments) !== ['collection'] || !in_array($collection, self::collections(), true)) return self::invalid();
            return ['type'=>'collection','collection'=>$collection];
        }
        $value = $arguments['id'] ?? null;
        if (!in_array($destination, self::id_destinations(), true) || array_keys($arguments) !== ['id']
            || (!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,15}$/D', (string) $value)) {
            return self::invalid();
        }
        $id = (int) $value;
        $extension = apply_filters('ccsb_commander_resolve', null, $destination, $id);
        if ($extension !== null) return $extension;
        if ($destination === 'attachment') {
            $post = get_post($id);
            if (!LocalMedia::readable($post) || $post->post_status !== 'inherit') return self::missing();
        }
        if (!Organization::install()) {
            return new \WP_Error('ccsb_workspace_storage', 'CCSBrowser folder storage is unavailable.', ['status'=>503]);
        }
        if ($destination === 'folder') {
            return Organization::folder_exists($id) ? ['type'=>'folder','id'=>$id] : self::missing();
        }
        return ['type'=>'attachment','id'=>$id,'folder'=>Organization::folder_for($id)];
    }

    private static function invalid(): \WP_Error {
        return new \WP_Error('ccsb_invalid_destination', 'This CCSBrowser link is invalid.', ['status'=>400]);
    }

    private static function missing(): \WP_Error {
        return new \WP_Error('ccsb_destination_unavailable', 'This CCSBrowser destination is unavailable.', ['status'=>404]);
    }
}
