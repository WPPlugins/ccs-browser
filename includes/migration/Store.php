<?php
namespace CottonCreativeStudio\CCSBrowser\Migration;

use CottonCreativeStudio\CCSBrowser\Organization;

defined('ABSPATH') || exit;

final class Store {
    public const BATCH = 200;
    public static bool $applying = false;

    public static function table(string $name): string {
        return Organization::table('migration_' . $name);
    }

    public static function install(): bool {
        if (get_option('ccsb_migration_schema')==='1') return self::owned_transactional();
        if (!Organization::install()) return false;
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $jobs=self::table('jobs');
        $items=self::table('items');
        $links=self::table('links');
        $collate=$wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $jobs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            owner bigint(20) unsigned NOT NULL,
            source varchar(48) NOT NULL,
            origin char(64) NOT NULL DEFAULT '',
            state varchar(20) NOT NULL,
            data longtext NOT NULL,
            created bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            KEY owner (owner,id)
        ) ENGINE=InnoDB $collate;
        CREATE TABLE $items (
            seq bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            job bigint(20) unsigned NOT NULL,
            phase tinyint unsigned NOT NULL,
            ordering bigint(20) unsigned NOT NULL DEFAULT 0,
            ref bigint(20) unsigned NOT NULL,
            object_id bigint(20) unsigned NOT NULL DEFAULT 0,
            target_id bigint(20) unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'pending',
            reason varchar(60) NOT NULL DEFAULT '',
            payload longtext NOT NULL,
            effect text NOT NULL,
            PRIMARY KEY  (seq),
            KEY work (job,status,phase,ordering,seq),
            KEY reference (job,phase,ref),
            KEY subject (phase,object_id,status)
        ) ENGINE=InnoDB $collate;
        CREATE TABLE $links (
            origin char(64) NOT NULL,
            phase tinyint unsigned NOT NULL,
            ref bigint(20) unsigned NOT NULL,
            object_id bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (origin,phase,ref)
        ) ENGINE=InnoDB $collate;");
        if (!self::owned_transactional()) return false;
        update_option('ccsb_migration_schema','1',false);
        return true;
    }

    private static function owned_transactional(): bool {
        $tables=[self::table('jobs'),self::table('items'),self::table('links'),
            Organization::table('folders'),Organization::table('placements')];
        return !array_diff($tables,self::transactional($tables));
    }

    public static function write(callable $work) {
        return Organization::write(static fn()=>self::owned_transactional()?$work():Organization::error(
            __('Migration requires transactional CCSBrowser tables. No changes were written.', 'ccs-browser'),503
        ));
    }

    /** Source and attachment reads have no storage-engine requirement. Only native writes need this check. */
    public static function blocked_phases(array $phases): array {
        global $wpdb;
        $requirements=[];
        $relationships=[$wpdb->terms,$wpdb->term_taxonomy,$wpdb->term_relationships];
        foreach (array_intersect([2,4,5],$phases) as $phase) {
            // Include the tables touched by undo as well as creation.
            $requirements[$phase]=match($phase) {
                2=>[...$relationships,$wpdb->termmeta],
                // The native taxonomy API needs the attachment lock to survive its separate SQL statements.
                4=>[$wpdb->posts,...$relationships],
                5=>[$wpdb->posts,$wpdb->postmeta,$wpdb->comments,$wpdb->commentmeta,$wpdb->options,
                    ...(get_object_taxonomies('ccsb_smart_folder')?$relationships:[])],
            };
        }
        if (!$requirements) return [];
        $tables=array_values(array_unique(array_merge(...array_values($requirements))));
        $available=self::transactional($tables);
        return array_keys(array_filter($requirements,static fn($required)=>array_diff($required,$available)));
    }

    private static function transactional(array $tables): array {
        global $wpdb;
        $slots=implode(',',array_fill(0,count($tables),'%s'));
        $found=$wpdb->get_col($wpdb->prepare(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN ($slots)",
            ...$tables
        ));
        return $found ?: [];
    }

    public static function has_extension_records(int $job): bool {
        global $wpdb;
        $result = $wpdb->get_var($wpdb->prepare(
            'SELECT seq FROM %i WHERE job=%d AND phase IN (2,4,5) LIMIT 1', self::table('items'), $job
        ));
        self::checked(!$wpdb->last_error);
        return $result !== null;
    }

    public static function native_phases(int $job,string $status): array {
        global $wpdb;
        $phases=$wpdb->get_col($wpdb->prepare('SELECT DISTINCT phase FROM %i WHERE job=%d AND status=%s AND phase IN (2,4,5)',
            self::table('items'),$job,$status));
        self::checked(!$wpdb->last_error);
        return array_map('intval',$phases);
    }

    public static function checked($result): void {
        if ($result===false) throw new \RuntimeException('Migration database write failed.');
    }

    public static function json(array $value): string {
        $text=wp_json_encode($value,JSON_UNESCAPED_SLASHES);
        if ($text===false) throw new \RuntimeException('Migration data could not be encoded.');
        return $text;
    }

    public static function get(int $id): ?array {
        global $wpdb;
        $job=$wpdb->get_row($wpdb->prepare(
            'SELECT * FROM %i WHERE id=%d AND owner=%d',self::table('jobs'),$id,get_current_user_id()
        ),ARRAY_A);
        if (!$job) return null;
        $job['id']=(int)$job['id'];
        $job['data']=json_decode($job['data'],true,32,JSON_THROW_ON_ERROR);
        return $job;
    }

    public static function list(): array {
        global $wpdb;
        return array_map(static fn($entry)=>[
            'id'=>(int)$entry['id'],'source'=>$entry['source'],'state'=>$entry['state'],'created'=>(int)$entry['created'],
        ],$wpdb->get_results($wpdb->prepare(
            'SELECT id,source,state,created FROM %i WHERE owner=%d ORDER BY id DESC LIMIT 30',self::table('jobs'),get_current_user_id()
        ),ARRAY_A) ?: []);
    }

    public static function create(string $source, string $origin, string $state, array $data): array {
        global $wpdb;
        $active=(int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM %i WHERE owner=%d AND state IN ('upload','stage','check','preview','apply','undo')",
            self::table('jobs'),get_current_user_id()
        ));
        if ($active>=4) throw new \RuntimeException(esc_html__('Finish or discard one of the four pending jobs before starting another.', 'ccs-browser'));
        self::checked($wpdb->insert(self::table('jobs'),['owner'=>get_current_user_id(),'source'=>$source,'origin'=>$origin,
            'state'=>$state,'data'=>self::json($data),'created'=>time()]));
        return self::get((int)$wpdb->insert_id);
    }

    public static function save(array $job): array {
        global $wpdb;
        self::checked($wpdb->update(self::table('jobs'),['state'=>$job['state'],'origin'=>$job['origin'],'data'=>self::json($job['data'])],
            ['id'=>$job['id'],'owner'=>get_current_user_id()]));
        return $job;
    }

    public static function stage(int $job, array $rows): void {
        global $wpdb;
        if (!$rows) return;
        foreach (array_chunk($rows,self::BATCH) as $batch) {
            $formats=implode(',',array_fill(0,count($batch),'(%d,%d,%d,%d,%s,%s)'));
            $values=[self::table('items')];
            foreach ($batch as $row) {
                array_push($values,$job,Format::PHASES[$row['type']],$row['secondary']??0,$row['id']??$row['target'],self::json($row),'');
            }
            self::checked($wpdb->query($wpdb->prepare(
                "INSERT INTO %i (job,phase,ordering,ref,payload,effect) VALUES $formats",...$values
            )));
        }
    }

    public static function rows(int $job, string $status, int $limit, bool $reverse=false): array {
        global $wpdb;
        $table=self::table('items');
        if ($reverse) {
            $rows=$wpdb->get_results($wpdb->prepare(
                'SELECT * FROM %i WHERE job=%d AND status=%s ORDER BY phase DESC,ordering DESC,seq DESC LIMIT %d',$table,$job,$status,$limit
            ),ARRAY_A);
        } else {
            $rows=$wpdb->get_results($wpdb->prepare(
                'SELECT * FROM %i WHERE job=%d AND status=%s ORDER BY phase,ordering,seq LIMIT %d',$table,$job,$status,$limit
            ),ARRAY_A);
        }
        self::checked(!$wpdb->last_error);
        return $rows ?: [];
    }

    public static function item(int $seq, array $changes): void {
        global $wpdb;
        self::checked($wpdb->update(self::table('items'),$changes,['seq'=>$seq]));
    }

    public static function mapped(string $origin,int $phase,int $ref): int {
        global $wpdb;
        return (int)$wpdb->get_var($wpdb->prepare(
            'SELECT object_id FROM %i WHERE origin=%s AND phase=%d AND ref=%d',self::table('links'),$origin,$phase,$ref
        ));
    }

    public static function link(string $origin,int $phase,int $ref,int $id): void {
        global $wpdb;
        self::checked($wpdb->replace(self::table('links'),['origin'=>$origin,'phase'=>$phase,'ref'=>$ref,'object_id'=>$id]));
    }

    public static function unlink(string $origin,int $phase,int $ref,int $id): void {
        global $wpdb;
        self::checked($wpdb->delete(self::table('links'),['origin'=>$origin,'phase'=>$phase,'ref'=>$ref,'object_id'=>$id]));
    }

    /** Normal workspace changes take precedence over a migration journal. */
    public static function protect(int $phase,array $ids): void {
        global $wpdb;
        if (!$ids || self::$applying || get_option('ccsb_migration_schema')!=='1') return;
        $slots=implode(',',array_fill(0,count($ids),'%d'));
        self::checked($wpdb->query($wpdb->prepare(
            "UPDATE %i SET status='protected',reason='later-edit'
             WHERE phase=%d AND status='applied' AND object_id IN ($slots)",
            self::table('items'),$phase,...$ids
        )));
    }
}
