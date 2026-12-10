<?php
namespace CottonCreativeStudio\CCSBrowser;

defined('ABSPATH') || exit;

final class OrganizationApi {
    public function register(): void {
        add_action('rest_api_init', [$this, 'routes']);
    }

    public static function access(bool $manage = false) {
        if (!current_user_can('upload_files') || ($manage && !Organization::can_manage())) {
            return Organization::error('You do not have permission for this workspace operation.', rest_authorization_required_code());
        }
        return Organization::install() ? true : Organization::error('Workspace storage is unavailable.', 503);
    }

    public function routes(): void {
        $read = static fn() => self::access();
        $manage = static fn() => self::access(true);
        $folder = ['type' => 'integer', 'minimum' => 0];
        $attributes = apply_filters('ccsb_folder_attributes', []);
        $name = [
            'type' => 'string', 'maxLength' => 120, 'minLength' => 1,
            'sanitize_callback' => 'sanitize_text_field',
            'validate_callback' => static function ($value, $request, $key) {
                $valid = rest_validate_request_arg($value, $request, $key);
                return $valid === true ? sanitize_text_field($value) !== '' : $valid;
            },
        ];
        register_rest_route('ccs-browser/v1', '/folders', [
            ['methods' => 'GET', 'permission_callback' => $read, 'callback' => [self::class, 'tree']],
            ['methods' => 'POST', 'permission_callback' => $manage,
                'args' => ['name' => $name + ['required' => true], 'parent' => $folder + ['default' => 0], ...$attributes],
                'callback' => static fn($r) => Organization::create($r['name'], $r['parent'],
                    array_intersect_key($r->get_params(), $attributes))],
        ]);
        register_rest_route('ccs-browser/v1', '/folders/(?P<id>[1-9][0-9]*)', [
            ['methods' => 'PATCH', 'permission_callback' => $manage,
                'args' => ['name' => $name, ...$attributes, 'parent' => $folder, 'before' => $folder],
                'callback' => static function ($r) use ($attributes) {
                    $values = $r->get_params();
                    return Organization::update((int) $r->get_url_params()['id'], $values,
                        array_intersect_key($values, $attributes));
                }],
            ['methods' => 'DELETE', 'permission_callback' => $manage,
                'args' => ['confirm' => ['type' => 'boolean', 'required' => true]],
                'callback' => static fn($r) => $r['confirm'] ? Organization::delete((int) $r->get_url_params()['id'])
                    : Organization::error('Folder deletion requires confirmation.', 400)],
        ]);
        register_rest_route('ccs-browser/v1', '/organization', [
            'methods' => 'POST', 'permission_callback' => $read,
            'args' => [
                'ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1],
                    'required' => true, 'minItems' => 1, 'maxItems' => 200, 'uniqueItems' => true],
                'folder' => $folder,
                ...(Edition::pro() ? ['favorite'=>['type'=>'boolean']] : []),
            ],
            'callback' => static function ($r) {
                if (!Edition::pro() && $r->get_param('favorite') !== null) {
                    return Organization::error(__('Unsupported organization operation.', 'ccs-browser'), 400);
                }
                if (($r['folder'] === null) === ($r['favorite'] === null)) {
                    return Organization::error('Choose one organization operation.', 400);
                }
                return Organization::media($r['ids'], $r['folder'], $r['favorite']);
            },
        ]);
    }

    public static function tree(): \WP_REST_Response {
        return new \WP_REST_Response(['folders' => Organization::tree(), 'canManage' => Organization::can_manage()], 200, ['Cache-Control' => 'no-store']);
    }
}
