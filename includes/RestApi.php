<?php
namespace CottonCreativeStudio\CCSBrowser;
defined('ABSPATH') || exit;

final class RestApi {
    private MediaRepository $repository;
    public function __construct(MediaRepository $repository) { $this->repository = $repository; }

    public function register(): void {
        add_action('rest_api_init', function () {
            register_rest_route('ccs-browser/v1', '/media', [
                'methods' => \WP_REST_Server::READABLE,
                'permission_callback' => static fn() => OrganizationApi::access(),
                'callback' => [$this, 'collection'],
                'args' => apply_filters('ccsb_collection_args', [
                    'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                    'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 48],
                    'search' => ['type' => 'string', 'default' => '', 'maxLength' => 200, 'sanitize_callback' => 'sanitize_text_field'],
                    'category' => ['type' => 'string', 'enum' => ['all', 'recent', 'image', 'video', 'audio', 'document', 'unorganized'], 'default' => 'all'],
                    'mime' => LocalMedia::mime_schema(),
                    'include' => ['type'=>'array','maxItems'=>500,'items'=>['type'=>'integer','minimum'=>1]],
                    'exclude' => ['type'=>'array','maxItems'=>500,'items'=>['type'=>'integer','minimum'=>1]],
                    'parent' => ['type'=>'integer','minimum'=>0],
                    'author' => ['type'=>'integer','minimum'=>1],
                    'yearsMonth' => ['type'=>'string','pattern'=>'^\d{4}(?:0[1-9]|1[0-2])$'],
                    'folder' => ['type' => 'integer', 'minimum' => 1],
                    'sort' => ['type' => 'string', 'enum' => ['newest', 'oldest', 'title_asc', 'title_desc', 'name_asc', 'name_desc', 'type_asc', 'type_desc', 'size_asc', 'size_desc'], 'default' => 'newest'],
                ]),
            ]);
        });
    }

    public function collection(\WP_REST_Request $request) {
        if ($request['folder'] !== null && !Organization::folder_exists($request['folder'])) {
            return Organization::error('This folder no longer exists.', 404);
        }
        if (!Edition::pro() && $request->get_param('criteria') !== null) {
            return Organization::error(__('Unsupported media query.', 'ccs-browser'), 400);
        }
        $params = apply_filters('ccsb_collection_params', $request->get_params());
        if (is_wp_error($params)) return $params;
        $response = new \WP_REST_Response($this->repository->query($params));
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }
}
