<?php
namespace CottonCreativeStudio\CCSBrowser\Migration;

use CottonCreativeStudio\CCSBrowser\{Edition, Organization};

defined('ABSPATH') || exit;

final class Jobs {
    public static function error(string $text,int $status=409): \WP_Error {
        return Organization::error($text,$status);
    }

    public static function start(string $source) {
        $extension=apply_filters('ccsb_migration_start', null, $source);
        if ($extension!==null) return $extension;
        $detected=Sources::detect($source);
        if (!$detected || !$detected['supported']) return self::error(__('This source schema or version is unsupported.', 'ccs-browser'));
        if ($detected['assignments']>Format::MAX_RECORDS) return self::error(__('This source exceeds the migration record limit.', 'ccs-browser'));
        try {
            $folders=Format::graph(Sources::folders($source));
            $tags=apply_filters('ccsb_migration_source_tags', [], $source);
        } catch (\RuntimeException $error) {
            return self::error($error->getMessage(),400);
        }
        $data=['label'=>$detected['label'],'warnings'=>$detected['warnings'],'dependencies'=>Sources::dependency_count($source),
            'cursor'=>[0,0],'stageKind'=>'placement','count'=>count($folders)+count($tags),'expected'=>$detected['assignments'],
            'excludedFolders'=>max(0,$detected['folders']-count($folders))+$detected['hidden']];
        if (!Edition::pro() && !empty($detected['tags'])) {
            $data['warnings'][]=__('This import includes folders and folder assignments. Source tags remain in their original plugin.', 'ccs-browser');
        }
        if ($source==='filebird') {
            $data['filebirdTree']=hash('sha256',Store::json($folders));
            $data['warnings'][]=__('FileBird stays editable during migration. Changes to the folder tree require a new preview. Moved or removed assignments are skipped, and new assignments require another preview.', 'ccs-browser');
        }
        $origin=hash('sha256',Format::site() . ':plugin:' . $source);
        return Store::write(static function () use ($source,$origin,$data,$folders,$tags) {
            $job=Store::create($source,$origin,'stage',$data);
            Store::stage($job['id'],[...$folders,...$tags]);
            return $job;
        });
    }

    /** The same lock and transaction serialize each batch with normal workspace writes. */
    public static function change(int $id,callable $work) {
        return Store::write(static function () use ($id,$work) {
            $job=Store::get($id);
            if (!$job) return self::error(__('This migration is unavailable.', 'ccs-browser'),404);
            if (!Edition::pro() && ($job['source']==='ccsbrowser' || Store::has_extension_records($id))) {
                return self::error(__('This saved operation uses records managed by CCSBrowser Pro. Reactivate it to continue.', 'ccs-browser'),409);
            }
            Store::$applying=true;
            try { return $work($job); }
            catch (\JsonException $error) { return self::error(__('This import contains invalid JSON.', 'ccs-browser'),400); }
            catch (\RuntimeException $error) { return self::error($error->getMessage(),400); }
            finally { Store::$applying=false; }
        });
    }

    public static function step(int $id) {
        return self::change($id,static function(array $job) {
            $job=match($job['state']) {
                'stage'=>self::stage($job), 'check'=>self::check($job),
                'apply'=>self::apply($job), 'undo'=>self::undo($job), default=>$job,
            };
            return Store::save($job);
        });
    }

    private static function stage(array $job): array {
        global $wpdb;
        $data=&$job['data'];
        $kind=$data['stageKind'];
        $batch=Sources::batch($job['source'],$kind,$data['cursor'],Store::BATCH);
        if ($wpdb->last_error) throw new \RuntimeException(esc_html__('The source storage changed or is unavailable. Resume after restoring the source.', 'ccs-browser'));
        $rows=[];
        $refs=array_unique(array_map('intval',array_column($batch,'target')));
        $allowed=self::refs($job['id'],$kind==='placement'?1:2,$refs);
        foreach ($batch as $row) {
            $data['cursor']=[(int)$row['first'],(int)$row['second']];
            if (!isset($allowed[(int)$row['target']])) {
                $data['excludedAssignments']=($data['excludedAssignments']??0)+1;
                continue;
            }
            if ((int)$row['attachment']<=0) {
                $data['invalidAssignments']=($data['invalidAssignments']??0)+1;
                continue;
            }
            $rows[]=Format::record(['type'=>$kind,'target'=>(int)$row['target'],'attachment'=>(int)$row['attachment'],
                'secondary'=>(int)$row['secondary']]);
        }
        $data['count']+=count($rows);
        if ($data['count']>Format::MAX_RECORDS) throw new \RuntimeException(esc_html__('The source exceeded the record limit while being read.', 'ccs-browser'));
        Store::stage($job['id'],$rows);
        if (count($batch)===Store::BATCH) return $job;
        if ($kind==='placement' && Edition::pro()) {
            $data['stageKind']='tagging';
            $data['cursor']=[0,0];
            return $job;
        }
        return self::prepare($job);
    }

    private static function refs(int $job,int $phase,array $refs): array {
        global $wpdb;
        if (!$refs) return [];
        $places=implode(',',array_fill(0,count($refs),'%d'));
        $found=$wpdb->get_col($wpdb->prepare("SELECT ref FROM %i WHERE job=%d AND phase=%d AND ref IN ($places)",
            self::refs_table(),$job,$phase,...$refs));
        return array_fill_keys(array_map('intval',$found),true);
    }

    private static function refs_table(): string {
        return Store::table('items');
    }

    private static function check_filebird_tree(array &$job): void {
        if ($job['source']!=='filebird') return;
        if (!isset($job['data']['filebirdTree'])) {
            // Older unfinished jobs already carry the original folder records in their journal.
            global $wpdb;
            $rows=$wpdb->get_col($wpdb->prepare('SELECT payload FROM %i WHERE job=%d AND phase=1 AND ref>0',
                Store::table('items'),$job['id']));
            Store::checked(!$wpdb->last_error);
            $folders=Format::graph(array_map(static fn($row)=>json_decode($row,true,32,JSON_THROW_ON_ERROR),$rows));
            $job['data']['filebirdTree']=hash('sha256',Store::json($folders));
        }
        $current=Format::graph(Sources::folders('filebird'));
        if (!hash_equals($job['data']['filebirdTree'],hash('sha256',Store::json($current)))) {
            throw new \RuntimeException(esc_html__('The FileBird folder tree changed. Discard the preview or undo a started import, then create a new preview.', 'ccs-browser'));
        }
    }

    public static function prepare(array $job): array {
        global $wpdb;
        $table=Store::table('items');
        $tree=$wpdb->get_results($wpdb->prepare("SELECT seq,payload FROM %i WHERE job=%d AND phase=1 LIMIT %d",
            $table,$job['id'],Format::MAX_FOLDERS+1),ARRAY_A);
        $nodes=[];
        $seq=[];
        foreach ($tree as $entry) {
            $row=json_decode($entry['payload'],true,32,JSON_THROW_ON_ERROR);
            $seq[$row['id']]=(int)$entry['seq'];
            $nodes[]=$row;
        }
        $folders=Format::graph($nodes);
        foreach ($folders as $index=>$folder) {
            Store::item($seq[$folder['id']],['status'=>'ready','ordering'=>$index+1]);
        }
        $job['data']['tree']=array_slice($folders,0,75);
        $job['data']['folders']=count($folders);
        foreach ([2=>Format::MAX_TAGS,5=>100] as $phase=>$cap) {
            $counts=$wpdb->get_row($wpdb->prepare('SELECT COUNT(*) AS total,COUNT(DISTINCT ref) AS unique_refs FROM %i WHERE job=%d AND phase=%d',
                $table,$job['id'],$phase),ARRAY_A);
            if ((int)$counts['total']>$cap || $counts['total']!==$counts['unique_refs']) {
                throw new \RuntimeException(esc_html__('The export contains too many or duplicate tag or Smart Folder records.', 'ccs-browser'));
            }
            if ($phase===5) $job['data']['privateCount']=(int)$counts['total'];
        }
        Store::checked($wpdb->query($wpdb->prepare("UPDATE %i SET status='ready' WHERE job=%d AND phase IN (2,5)",$table,$job['id'])));
        $job['state']='check';
        return $job;
    }

    private static function check(array $job): array {
        global $wpdb;
        $rows=Store::rows($job['id'],'pending',Store::BATCH);
        $data=&$job['data'];
        $items=[];
        foreach ($rows as $entry) $items[] = json_decode($entry['payload'],true,32,JSON_THROW_ON_ERROR);
        $ids=array_filter(array_column($items,'attachment'),'is_int');
        if ($ids) _prime_post_caches(array_unique($ids),false,false);
        $targets=[];
        foreach ([3=>1,4=>2] as $phase=>$target) {
            $refs=[];
            foreach ($rows as $index=>$entry) if ((int)$entry['phase']===$phase) $refs[]=$items[$index]['target'];
            $targets[$phase]=self::refs($job['id'],$target,array_values(array_unique($refs)));
        }
        $matched=[];
        $start=microtime(true);
        foreach ($rows as $index=>$entry) {
            $row=$items[$index];
            $attachment=$row['attachment'];
            $cache=is_int($attachment)?(string)$attachment:Store::json($attachment);
            if (!isset($targets[(int)$entry['phase']][$row['target']])) {
                [$id,$reason]=[0,'missing-target'];
            } else {
                [$id,$reason]=$matched[$cache]??=Matching::resolve($attachment,!empty($data['same']));
            }
            Store::item((int)$entry['seq'],['object_id'=>$id,'status'=>$id?'ready':'skipped','reason'=>$reason]);
            $data['checked']=($data['checked']??0)+1;
            if (microtime(true)-$start>.8) return $job;
        }
        if (count($rows)===Store::BATCH) return $job;
        self::check_filebird_tree($job);
        $table=Store::table('items');
        $stats=$wpdb->get_results($wpdb->prepare(
            'SELECT phase,status,COUNT(*) AS total FROM %i WHERE job=%d GROUP BY phase,status',$table,$job['id']
        ),ARRAY_A);
        $data['stats']=$stats;
        $data['additionalPlacements']=(int)$wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(entries-1),0) FROM (
                SELECT COUNT(*) AS entries FROM %i WHERE job=%d AND phase=3 AND status='ready' GROUP BY object_id
            ) AS candidate",$table,$job['id']
        ));
        $data['existingPlacements']=(int)$wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT i.object_id) FROM %i i JOIN %i p ON p.attachment_id=i.object_id
             WHERE i.job=%d AND i.phase=3 AND i.status='ready'",$table,Organization::table('placements'),$job['id']
        ));
        $data['nativeWriteBlocked']=Store::blocked_phases(Store::native_phases($job['id'],'ready'));
        $job['state']='preview';
        return $job;
    }

    public static function confirm(int $id,bool $private) {
        return self::change($id,static function(array $job) use ($private) {
            global $wpdb;
            if ($job['state']!=='preview') return self::error(__('Complete the preview before applying organization changes.', 'ccs-browser'));
            self::check_filebird_tree($job);
            $phases=Store::native_phases($job['id'],'ready');
            if (!$private) $phases=array_diff($phases,[5]);
            $blocked=$job['data']['nativeWriteBlocked']??[];
            if (array_diff(Store::blocked_phases($phases),$blocked)) {
                return self::error(__('WordPress storage cannot roll back some of the requested changes. Create a new preview to review which records can be imported safely.', 'ccs-browser'));
            }
            if (!$private) Store::checked($wpdb->query($wpdb->prepare(
                "UPDATE %i SET status='skipped',reason='private-excluded' WHERE job=%d AND phase=5 AND status='ready'",
                Store::table('items'),$job['id']
            )));
            foreach ($blocked as $phase) {
                $skipped=$wpdb->query($wpdb->prepare(
                    "UPDATE %i SET status='skipped',reason='nontransactional-target' WHERE job=%d AND phase=%d AND status='ready'",
                    Store::table('items'),$job['id'],$phase
                ));
                Store::checked($skipped);
                $job['data']['progress']['skipped']=($job['data']['progress']['skipped']??0)+$skipped;
            }
            $job['data']['private']=$private;
            if (!empty($job['data']['folders']) && empty($job['data']['same'])) {
                Store::stage($job['id'],[['type'=>'folder','id'=>0,'parent'=>0,'name'=>'','position'=>0,'color'=>'#52806a']]);
                Store::checked($wpdb->query($wpdb->prepare(
                    "UPDATE %i SET status='ready' WHERE job=%d AND phase=1 AND ref=0",Store::table('items'),$job['id']
                )));
            }
            $job['state']='apply';
            return Store::save($job);
        });
    }

    private static function apply(array $job): array {
        $rows=Store::rows($job['id'],'ready',Store::BATCH);
        self::check_filebird_tree($job);
        self::require_native_writes(array_map('intval',array_column($rows,'phase')));
        $bird=$job['source']==='filebird';
        $available=$bird?Sources::current_filebird_placements($job['id'],$rows):[];
        $ids=[];
        foreach ($rows as $item) if (in_array((int)$item['phase'],[3,4],true)) $ids[]=(int)$item['object_id'];
        if ($ids) _prime_post_caches(array_unique($ids),false,false);
        $start=microtime(true);
        foreach ($rows as $item) {
            $record=json_decode($item['payload'],true,32,JSON_THROW_ON_ERROR);
            $outcome=$bird && (int)$item['phase']===3 && !isset($available[$item['seq']])
                ? ['status'=>'skipped','reason'=>'source-assignment-changed'] : Effects::apply($job,$item,$record);
            Store::item((int)$item['seq'],$outcome);
            $status=$outcome['status'];
            $job['data']['progress'][$status]=($job['data']['progress'][$status]??0)+1;
            if (microtime(true)-$start>.8) return $job;
        }
        if (count($rows)<Store::BATCH) $job['state']='done';
        return $job;
    }

    public static function begin_undo(int $id) {
        return self::change($id,static function(array $job) {
            if (!in_array($job['state'],['done','apply'],true)) return self::error(__('Only a started migration can be undone.', 'ccs-browser'));
            self::require_native_writes(Store::native_phases($job['id'],'applied'));
            $job['state']='undo';
            return Store::save($job);
        });
    }

    private static function undo(array $job): array {
        $rows=Store::rows($job['id'],'applied',Store::BATCH,true);
        self::require_native_writes(array_map('intval',array_column($rows,'phase')));
        foreach ($rows as $item) {
            $status=Effects::undo($job,$item)?'undone':'protected';
            Store::item((int)$item['seq'],['status'=>$status,'reason'=>$status==='protected'?'later-edit':'']);
            $job['data']['rollback'][$status]=($job['data']['rollback'][$status]??0)+1;
        }
        if (count($rows)<Store::BATCH) $job['state']='undone';
        return $job;
    }

    private static function require_native_writes(array $phases): void {
        if (Store::blocked_phases($phases)) {
            throw new \RuntimeException(esc_html__('This batch needs native WordPress writes that cannot be rolled back on the current storage. The migration journal was retained.', 'ccs-browser'));
        }
    }

    public static function discard(int $id) {
        return self::change($id,static function(array $job) {
            global $wpdb;
            if (!in_array($job['state'],['upload','stage','check','preview'],true)) return self::error(__('Undo is available once an import has started.', 'ccs-browser'));
            Store::checked($wpdb->delete(Store::table('items'),['job'=>$job['id']]));
            $job['state']='discarded';
            $job['data']=[];
            return Store::save($job);
        });
    }

    public static function describe(array $job,int $after=0): array {
        global $wpdb;
        $data=$job['data'];
        $report=$wpdb->get_results($wpdb->prepare(
            "SELECT seq,phase,ref,object_id,reason,payload FROM %i
             WHERE job=%d AND seq>%d AND status IN ('skipped','protected') ORDER BY seq LIMIT 51",
            Store::table('items'),$job['id'],$after
        ),ARRAY_A) ?: [];
        $issues=[];
        foreach (array_slice($report,0,50) as $row) {
            $payload=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
            $attachment=$payload['attachment']??null;
            $issues[]=['seq'=>(int)$row['seq'],'reason'=>$row['reason'],'target'=>(int)$row['ref'],
                'attachment'=>is_array($attachment)?$attachment['id']:$attachment,'path'=>is_array($attachment)?$attachment['path']:''];
        }
        $preferences=apply_filters('ccsb_migration_preferences', [], $job);
        $state=$job['state'];
        if ($state==='undone') {
            $data['rollback']['protected']=(int)$wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM %i WHERE job=%d AND status='protected'",Store::table('items'),$job['id']
            ));
        }
        unset($data['header'],$data['cursor'],$data['stageKind'],$data['lastDigest'],$data['filebirdTree']);
        $more=count($report)>50?(int)$issues[49]['seq']:0;
        return ['id'=>$job['id'],'source'=>$job['source'],'state'=>$state,'created'=>(int)$job['created'],
            'data'=>$data,'issues'=>$issues,'more'=>$more,'preferences'=>$preferences];
    }
}
