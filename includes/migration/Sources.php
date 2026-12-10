<?php
namespace CottonCreativeStudio\CCSBrowser\Migration;

defined('ABSPATH') || exit;

/** Read adapters for identifiable storage families. Names and SQL identifiers are never supplied by an import. */
final class Sources {
    private const TABLES = [
        'filebird' => ['FileBird','filebird',6,'fbv','fbv_attachment_folder','name','parent','ord','attachment_id','folder_id',
            ['type','0','0','0','created_by','0','0','created_by','0','0'],['type','created_by']],
        'real-media-library' => ['Real Media Library','real-media-library-lite',4,'realmedialibrary','realmedialibrary_posts','name','parent','ord','attachment','fid',
            ['type','0','1','2','restrictions','restricted','','restrictions','restricted',''],['type','restrictions'],['isShortcut']],
        'catfolders' => ['CatFolders','catfolders',2,'catfolders','catfolders_posts','title','parent','ord','post_id','folder_id',
            ['type','attachment','attachment','attachment','created_by','private','0','created_by','private','0'],['type','created_by']],
        'mediamatic' => ['Mediamatic','mediamatic',3,'mediamatic_folders','mediamatic_relationships','name','parent_id','order_index','object_id','folder_id',
            ['post_type','attachment','attachment','attachment','owner_user_id','0','0','user_id','private','0'],['post_type','owner_user_id','user_id','color']],
    ];
    private const TAXONOMIES = [
        'happyfiles' => ['HappyFiles','happyfiles',1,'happyfiles_category','happyfiles_position',''],
        'premio' => ['Folders by Premio','folders',3,'media_folder','wcp_custom_order',''],
        'wp-media-folder' => ['WP Media Folder','wp-media-folder',0,'wpmf-category','',''],
        'enhanced-media-library' => ['Enhanced Media Library','enhanced-media-library',0,'media_category','',''],
        'media-library-assistant' => ['Media Library Assistant','media-library-assistant',3,'attachment_category','','attachment_tag'],
        'wicked-folders' => ['Wicked Folders','wicked-folders',4,'wf_attachment_folders','',''],
        'media-library-organizer' => ['Media Library Organizer','media-library-organizer',2,'mlo-category','_folder_order',''],
    ];

    private static function installed(string $package): array {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        foreach (get_plugins('/' . $package) as $file=>$data) {
            return [$data['Version'], is_plugin_active($package . '/' . $file)];
        }
        return ['',false];
    }

    private static function columns(string $table): array {
        global $wpdb;
        return $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table
        )) ?: [];
    }

    private static function pair(array $spec): array {
        global $wpdb;
        return [$wpdb->prefix . $spec[3], $wpdb->prefix . $spec[4]];
    }

    public static function keys(): array {
        return [...array_keys(self::TABLES), ...array_keys(self::TAXONOMIES), 'media-library-folders'];
    }

    /** Recheck only the FileBird relationships present in this bounded, reviewed batch. */
    public static function current_filebird_placements(int $job,array $items): array {
        global $wpdb;
        $sequences=[];
        foreach ($items as $item) if ((int)$item['phase']===3) $sequences[]=(int)$item['seq'];
        if (!$sequences) return [];
        [$folders,$relationships]=self::pair(self::TABLES['filebird']);
        $slots=implode(',',array_fill(0,count($sequences),'%d'));
        $found=$wpdb->get_col($wpdb->prepare(
            "SELECT i.seq FROM %i i JOIN %i r ON r.folder_id=i.ref AND r.attachment_id=i.object_id
             JOIN %i f ON f.id=r.folder_id AND f.type=0 AND COALESCE(f.created_by,0)=0
             WHERE i.job=%d AND i.seq IN ($slots)",
            Store::table('items'),$relationships,$folders,$job,...$sequences
        ));
        if ($wpdb->last_error) throw new \RuntimeException(esc_html__('FileBird assignments could not be rechecked. Resume when the source is available.', 'ccs-browser'));
        return array_fill_keys($found,true);
    }

    public static function detect(string $key): ?array {
        global $wpdb;
        $spec = self::TABLES[$key] ?? self::TAXONOMIES[$key] ?? null;
        if ($key === 'media-library-folders') $spec = ['WordPress Media Library Folders','media-library-plus',8];
        if (!$spec) return null;
        [$label,$package,$major] = $spec;
        [$version,$active] = self::installed($package);
        $folders = $assignments = $hidden = $tags = 0;
        $supported = true;
        if (isset(self::TABLES[$key])) {
            [$tree,$relation] = self::pair($spec);
            $fc = self::columns($tree);
            $rc = self::columns($relation);
            if (!$version && !$fc && !$rc) return null;
            if (array_diff(['id',$spec[5],$spec[6],$spec[7],...$spec[11]],$fc) || array_diff([$spec[8],$spec[9],...($spec[12]??[])],$rc)) {
                $supported = false;
            } else {
                $counts=$wpdb->get_row($wpdb->prepare(
                    'SELECT COUNT(*) AS total,SUM(f.%i IN (%s,%s,%s) AND COALESCE(f.%i,%s)=%s AND COALESCE(f.%i,%s)=%s) AS visible FROM %i f',
                    ...[...$spec[10],$tree]
                ),ARRAY_A);
                $folders=(int)($counts['visible']??0);
                $hidden=(int)($counts['total']??0)-$folders;
                $assignments=(int)$wpdb->get_var($wpdb->prepare(
                    'SELECT COUNT(*) FROM %i r JOIN %i f ON f.id=r.%i
                     WHERE f.%i IN (%s,%s,%s) AND COALESCE(f.%i,%s)=%s AND COALESCE(f.%i,%s)=%s',
                    ...[$relation,$tree,$spec[9],...$spec[10]]
                ));
                $supported = !$wpdb->last_error;
            }
        } elseif ($key === 'media-library-folders') {
            $table = $wpdb->prefix . 'mgmlp_folders';
            $columns = self::columns($table);
            if (!$version && !$columns) return null;
            $supported = !array_diff(['post_id','folder_id'],$columns);
            if ($supported) {
                $folders = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i p JOIN %i r ON r.post_id=p.ID
                    WHERE p.post_type='mgmlp_media_folder' AND p.post_status='publish'",$wpdb->posts,$table));
                $assignments = (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i r JOIN %i p ON p.ID=r.post_id
                    JOIN %i f ON f.ID=r.folder_id WHERE p.post_type='attachment' AND f.post_type='mgmlp_media_folder'",$table,$wpdb->posts,$wpdb->posts));
            }
        } else {
            $folders = self::term_count($spec[3]);
            $tags = $spec[5] ? self::term_count($spec[5]) : 0;
            if (!$version && !$folders && !$tags) return null;
            $registered = get_taxonomy($spec[3]);
            $supported = !$registered || in_array('attachment',$registered->object_type,true);
            $assignments = (int)$wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM %i x JOIN %i r ON r.term_taxonomy_id=x.term_taxonomy_id
                 JOIN %i p ON p.ID=r.object_id AND p.post_type=\'attachment\' WHERE x.taxonomy=%s',
                $wpdb->term_taxonomy,$wpdb->term_relationships,$wpdb->posts,$spec[3]
            ));
        }
        if ($version && $major && (int)$version !== $major) $supported = false;
        $warnings = [__('Gallery blocks, presentation settings and source permissions are outside this import. Keep the source plugin available for published content that depends on it.', 'ccs-browser')];
        if ($hidden) $warnings[] = __('Private, restricted or special folders and their descendants remain in the source. Their names and assignments stay private.', 'ccs-browser');
        if ($key === 'real-media-library') $warnings[] = __('Collections and galleries become conventional folders. Original placements take precedence over shortcuts.', 'ccs-browser');
        return compact('key','label','version','active','folders','assignments','hidden','tags','supported','warnings');
    }

    private static function term_count(string $taxonomy): int {
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE taxonomy=%s',$wpdb->term_taxonomy,$taxonomy));
    }

    public static function folders(string $key): array {
        global $wpdb;
        $limit = Format::MAX_FOLDERS + 1;
        if (isset(self::TABLES[$key])) {
            $spec = self::TABLES[$key];
            [$tree] = self::pair($spec);
            // Read only IDs and parents for excluded branches so a shared descendant cannot become public.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id,parent,IF(allowed,name,'') AS name,position,IF(allowed,color,'') AS color,allowed FROM (
                 SELECT f.id,f.%i AS parent,f.%i AS name,f.%i AS position,IF(%d,f.%i,'') AS color,
                 (f.%i IN (%s,%s,%s) AND COALESCE(f.%i,%s)=%s AND COALESCE(f.%i,%s)=%s) AS allowed FROM %i f
                 ORDER BY f.id LIMIT %d) AS folders ORDER BY id",
                ...[$spec[6],$spec[5],$spec[7],$key==='mediamatic'?1:0,$key==='mediamatic'?'color':'id',...$spec[10],$tree,$limit]
            ),ARRAY_A);
            $colors = $key === 'filebird' ? (array)get_option('fbv_folder_colors',[]) : [];
            foreach ($rows ?: [] as $index=>$row) {
                if (!$row['allowed']) continue;
                if (isset($colors[$row['id']])) $rows[$index]['color'] = is_string($colors[$row['id']]) ? $colors[$row['id']] : '';
            }
        } elseif ($key === 'media-library-folders') {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT p.ID AS id,r.folder_id AS parent,p.post_title AS name,p.menu_order AS position,'' AS color,1 AS allowed
                 FROM %i p JOIN %i r ON r.post_id=p.ID WHERE p.post_type='mgmlp_media_folder'
                 AND p.post_status='publish' ORDER BY p.ID LIMIT %d",
                $wpdb->posts,$wpdb->prefix . 'mgmlp_folders',$limit
            ),ARRAY_A);
        } else {
            $spec = self::TAXONOMIES[$key];
            $rows = self::terms($spec[3],$limit);
            if ($spec[4]) {
                update_meta_cache('term',array_column($rows,'id'));
                foreach ($rows as &$row) $row['position'] = (int)get_term_meta((int)$row['id'],$spec[4],true);
                unset($row);
            }
        }
        if (!is_array($rows) || $wpdb->last_error || count($rows) >= $limit) {
            throw new \RuntimeException(esc_html__('Folder data exceeds the supported limit or could not be read.', 'ccs-browser'));
        }
        $index = array_column($rows,null,'id');
        $included = [];
        foreach ($rows as $row) {
            $visited = [];
            $ancestor = $row;
            while ($ancestor) {
                if (!$ancestor['allowed']) continue 2;
                $id = (int)$ancestor['id'];
                if (isset($visited[$id])) throw new \RuntimeException(esc_html__('The source contains a circular folder hierarchy.', 'ccs-browser'));
                $visited[$id] = true;
                $parent = (int)$ancestor['parent'];
                if ($parent <= 0) break;
                if (!isset($index[$parent])) throw new \RuntimeException(esc_html__('A source folder refers to a missing parent.', 'ccs-browser'));
                $ancestor = $index[$parent];
            }
            $included[] = Format::record(['type'=>'folder','id'=>(int)$row['id'],'parent'=>max(0,(int)$row['parent']),
                'name'=>Format::source_name($row['name'],120),'position'=>max(0,(int)$row['position']),
                'color'=>sanitize_hex_color($row['color']) ?: '#52806a']);
        }
        return $included;
    }

    private static function terms(string $taxonomy, int $limit): array {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT t.term_id AS id,x.parent,t.name,0 AS position,'' AS color,1 AS allowed
             FROM %i x JOIN %i t ON t.term_id=x.term_id WHERE x.taxonomy=%s ORDER BY t.name,t.term_id LIMIT %d",
            $wpdb->term_taxonomy,$wpdb->terms,$taxonomy,$limit
        ),ARRAY_A) ?: [];
    }

    public static function tags(string $key): array {
        $tax = self::TAXONOMIES[$key][5] ?? '';
        if (!$tax) return [];
        $rows = self::terms($tax, Format::MAX_TAGS + 1);
        if (count($rows)>Format::MAX_TAGS) throw new \RuntimeException(esc_html__('The source has too many tags for one migration.', 'ccs-browser'));
        return array_map(static fn($row)=>Format::record(['type'=>'tag','id'=>(int)$row['id'],
            'name'=>Format::source_name($row['name'],80)]),$rows);
    }

    /** Keyset by folder/attachment for composite source keys, otherwise by relationship primary key. */
    public static function batch(string $key, string $kind, array $cursor, int $limit): array {
        global $wpdb;
        [$first,$second] = $cursor ?: [0,0];
        if (isset(self::TABLES[$key])) {
            if ($kind === 'tagging') return [];
            $spec = self::TABLES[$key];
            [$tree,$table] = self::pair($spec);
            $atts = $spec[8];
            $folders = $spec[9];
            if ($key === 'real-media-library') {
                return $wpdb->get_results($wpdb->prepare(
                    "SELECT r.attachment AS attachment,r.fid AS target,r.attachment AS first,r.isShortcut AS second,r.isShortcut AS secondary
                     FROM %i r JOIN %i f ON f.id=r.fid
                     AND f.%i IN (%s,%s,%s) AND COALESCE(f.%i,%s)=%s AND COALESCE(f.%i,%s)=%s
                     WHERE (r.attachment>%d OR (r.attachment=%d AND r.isShortcut>%d))
                     ORDER BY r.attachment,r.isShortcut LIMIT %d",
                    ...[$table,$tree,...$spec[10],$first,$first,$second,$limit]
                ),ARRAY_A) ?: [];
            }
            return $wpdb->get_results($wpdb->prepare(
                "SELECT r.%i AS attachment,r.%i AS target,r.%i AS first,r.%i AS second,0 AS secondary
                 FROM %i r JOIN %i f ON f.id=r.%i
                 AND f.%i IN (%s,%s,%s) AND COALESCE(f.%i,%s)=%s AND COALESCE(f.%i,%s)=%s
                 WHERE (r.%i>%d OR (r.%i=%d AND r.%i>%d)) ORDER BY r.%i,r.%i LIMIT %d",
                ...[$atts,$folders,$folders,$atts,$table,$tree,$folders,...$spec[10],$folders,$first,$folders,$first,$atts,$second,$folders,$atts,$limit]
            ),ARRAY_A) ?: [];
        }
        if ($key === 'media-library-folders') {
            if ($kind === 'tagging') return [];
            return $wpdb->get_results($wpdb->prepare(
                "SELECT r.post_id AS attachment,r.folder_id AS target,r.post_id AS first,0 AS second,0 AS secondary
                 FROM %i r JOIN %i p ON p.ID=r.post_id AND p.post_type='attachment'
                 JOIN %i f ON f.ID=r.folder_id AND f.post_type='mgmlp_media_folder'
                 WHERE r.post_id>%d ORDER BY r.post_id LIMIT %d",
                $wpdb->prefix.'mgmlp_folders',$wpdb->posts,$wpdb->posts,$first,$limit
            ),ARRAY_A) ?: [];
        }
        $tax = self::TAXONOMIES[$key][$kind === 'tagging' ? 5 : 3];
        if (!$tax) return [];
        return $wpdb->get_results($wpdb->prepare(
            "SELECT r.object_id AS attachment,x.term_id AS target,r.object_id AS first,r.term_taxonomy_id AS second,0 AS secondary
             FROM %i r JOIN %i x ON x.term_taxonomy_id=r.term_taxonomy_id AND x.taxonomy=%s
             JOIN %i p ON p.ID=r.object_id AND p.post_type='attachment'
             WHERE r.object_id>%d OR (r.object_id=%d AND r.term_taxonomy_id>%d)
             ORDER BY r.object_id,r.term_taxonomy_id LIMIT %d",
            $wpdb->term_relationships,$wpdb->term_taxonomy,$tax,$wpdb->posts,$first,$first,$second,$limit
        ),ARRAY_A) ?: [];
    }

    public static function dependency_count(string $source): int {
        global $wpdb;
        [$first,$second] = match ($source) {
            'filebird'=>['wp:filebird/block-filebird-gallery','wp:filebird/block-filebird-gallery'],
            'real-media-library'=>['[folder-gallery','[folder-gallery'],
            'happyfiles'=>['[happyfiles_gallery','wp:happyfiles/gallery'],
            'media-library-assistant'=>['[mla_gallery','[mla_gallery'],
            'wp-media-folder'=>['[wpmf_gallery','[wpmf_gallery'], default=>['',''],
        };
        if (!$first) return 0;
        return count($wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM (
                SELECT ID,LEFT(post_content,196608) AS content FROM %i WHERE post_status='publish' AND post_type<>'attachment'
                ORDER BY ID DESC LIMIT 1500
             ) AS recent WHERE content LIKE %s OR content LIKE %s LIMIT 50",
            $wpdb->posts,'%' . $wpdb->esc_like($first) . '%','%' . $wpdb->esc_like($second) . '%'
        )));
    }
}
