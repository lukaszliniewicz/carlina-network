<?php
/** SQL-aware privacy lifecycle fixture; does not claim native database concurrency. */
declare(strict_types=1);
function iarf_network_short_name(): string { return 'IARF'; }
function iarf_network_name(): string { return 'IARF Network'; }
define('IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true);
require __DIR__ . '/lms_course_lifecycle_transaction_test.php';
function get_user_by($field, $email) { return 'email' === $field && 'operator@example.test' === $email ? (object)['ID'=>7] : false; }
function user_can($actor,$cap): bool { return 7 === $actor && 'manage_options' === $cap; }
function get_option($key,$default=false) { return 'iarf_activity_translations_schema_version' === $key ? 2 : ('iarf_activity_translations_enabled' === $key ? !empty($GLOBALS['privacy_feature']) : $default); }
function wp_json_encode($value, $flags=0) { return json_encode($value,$flags); }
function buddypress() { return (object)['activity'=>(object)['table_name'=>'wp_bp_activity']]; }
$GLOBALS['privacy_hooks']=[];
function add_filter($hook,$callback,$priority=10) { $GLOBALS['privacy_hooks'][$hook][$priority][]=$callback; }
function add_action($hook,$callback,$priority=10) { add_filter($hook,$callback,$priority); }
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/privacy/class-personal-data-lifecycle.php';

final class TranslationPrivacyDB extends IARF_Course_Lifecycle_Transaction_Test_DB {
    public array $targets=[];
    public array $versions=[];
    public array $runs=[];
    public array $batches=[];
    public array $suggestions=[];
    public array $events=[];
    public array $activity=[];
    public array $reads=[];
    public array $writes=[];
    public bool $fail_read=false;
    public bool $fail_write=false;
    public bool $lose_cas=false;
    public bool $lose_state_after_delete=false;
    private array $before=[];
    public function __construct(array $options=[]) {
        parent::__construct(array_merge(['array_rows'=>true],$options));
        foreach(['bp_activity','iarf_activity_translations','iarf_translation_runs','iarf_translation_batches','iarf_translation_versions','iarf_translation_suggestions','iarf_content_translations'] as $suffix)$this->engines['wp_'.$suffix]='InnoDB';
    }
    public array $locks = [];
    /** The (path, actor) pairs a production condition binds, in order. */
    private static function actor_pairs(array $args): array {
        $pairs=[];
        for($i=0;$i+1<count($args)&&is_string($args[$i])&&str_starts_with($args[$i],'$.');$i+=2)$pairs[]=[$args[$i],(string)$args[$i+1]];
        return $pairs;
    }
    /** Mirrors the bound condition: malformed JSON matches, otherwise a bound path holding the actor does. */
    private static function matches_actor(string $json,array $pairs): bool {
        $state=json_decode($json,true);
        if(JSON_ERROR_NONE!==json_last_error())return true;
        foreach($pairs as [$path,$actor]){
            $value=$state;
            foreach(explode('.',substr($path,2))as$key)$value=is_array($value)&&array_key_exists($key,$value)?$value[$key]:null;
            if(is_scalar($value)&&(string)$value===$actor)return true;
        }
        return false;
    }
    public function get_var(string $query) {
        if(str_contains($query,'GET_LOCK')||str_contains($query,'RELEASE_LOCK')){
            $name='';
            if(preg_match("/GET_LOCK\\(\\s*'([^']+)'/",$query,$m)||preg_match("/RELEASE_LOCK\\(\\s*'([^']+)'/",$query,$m))$name=$m[1];
            if(str_contains($query,'RELEASE_LOCK')){unset($this->locks[$name]);return '1';}
            if(''!==$name&&isset($this->locks[$name]))return '0';
            if(''!==$name)$this->locks[$name]=true;
            return '1';
        }
        return parent::get_var($query);
    }
    public function get_results(string $query,$output=null) {
        if(str_contains($query,'information_schema.TABLES'))return parent::get_results($query,$output);
        $this->last_error='';$prepared=$this->consume($query);$args=$prepared['bindings'];$format=$prepared['sql'];
        if($this->fail_read){$this->last_error='injected private diagnostic';return null;}
        $table=array_shift($args);$rows=[];
        if('wp_iarf_activity_translations'===$table){
            $rows=array_values($this->targets);
            if(str_contains($format,'INNER JOIN')){ $actor=(int)$args[1]; $rows=array_values(array_filter($rows,fn($row)=>($this->activity[(int)$row['activity_id']]??null)===$actor)); }
            elseif(str_contains($format,'JSON_VALID')){
                $pairs=self::actor_pairs($args);
                $rows=array_values(array_filter($rows,static fn($row)=>self::matches_actor($row['state_json'],$pairs)));
            }
            usort($rows,static fn($a,$b)=>[$a['activity_id'],$a['target_language']]<=>[$b['activity_id'],$b['target_language']]);
        }elseif('wp_iarf_translation_runs'===$table){$actor=(int)$args[0];$rows=array_values(array_filter($this->runs,static fn($row)=>(int)$row['actor_id']===$actor));usort($rows,static fn($a,$b)=>$a['id']<=>$b['id']);}
        elseif('wp_iarf_translation_batches'===$table){$rows=array_values($this->batches);if(str_contains($format,'run_id IN ('))$rows=array_values(array_filter($rows,static fn($row)=>in_array($row['run_id'],$args,true)));elseif(str_contains($format,'run_id=%s'))$rows=array_values(array_filter($rows,static fn($row)=>$row['run_id']===$args[0]));usort($rows,static fn($a,$b)=>$a['id']<=>$b['id']);}
        elseif('wp_bp_activity'===$table){foreach($args as$id)if(isset($this->activity[$id]))$rows[]=['id'=>$id];}
        elseif('wp_iarf_translation_versions'===$table){
            $actor=(int)($args[0]??0);
            foreach($this->versions as$version){
                $check=is_string($version['machine_check']??null)?json_decode($version['machine_check'],true):null;
                if((int)($version['written_by']??0)===$actor||(int)($version['accepted_by']??0)===$actor||(int)($version['published_by']??0)===$actor||(is_array($check)&&(int)($check['by']??0)===$actor))$rows[]=$version;
            }
            usort($rows,static fn($a,$b)=>$a['id']<=>$b['id']);
        }
        elseif('wp_iarf_translation_suggestions'===$table){
            $actor=(int)($args[0]??0);
            foreach($this->suggestions as $row)if((int)$row['suggested_by']===$actor||(int)($row['decided_by']??0)===$actor)$rows[]=$row;
            usort($rows,static fn($a,$b)=>$a['id']<=>$b['id']);
        }
        elseif('wp_iarf_content_translations'===$table){
            $pairs=self::actor_pairs($args);
            $rows=array_values(array_filter(array_values($this->events),static fn($row)=>self::matches_actor($row['state_json'],$pairs)));
            usort($rows,static fn($a,$b)=>[$a['source_kind'],$a['source_key'],$a['target_language']]<=>[$b['source_kind'],$b['source_key'],$b['target_language']]);
        }
        else throw new RuntimeException('Unknown fixture table');
        $limit=preg_match('/LIMIT (\d+)/',$query,$matches)?(int)$matches[1]:count($rows);
        $offset=preg_match('/OFFSET (\d+)/',$query,$matches)?(int)$matches[1]:0;
        $rows=array_slice($rows,$offset,$limit);$this->reads[]=['format'=>$format,'rows'=>count($rows),'table'=>$table,'query'=>$query];return $rows;
    }
    public function get_row(string $query,$output=null) {
        if(!str_contains($query,'SELECT * FROM'))return parent::get_row($query,$output);
        $this->last_error='';$prepared=$this->consume($query);[, $id,$actor,$resource]=$prepared['bindings'];$row=$this->runs[$id]??null;return $row&&$row['actor_id']===$actor&&$row['resource_key']===$resource?$row:null;
    }
    public function query(string $query) {
        if('START TRANSACTION'===$query)$this->before=[$this->targets,$this->versions,$this->runs,$this->batches,$this->suggestions,$this->events];
        if('ROLLBACK AND NO CHAIN NO RELEASE'===$query)[$this->targets,$this->versions,$this->runs,$this->batches,$this->suggestions,$this->events]=$this->before;
        if(!str_starts_with($query,'DELETE')&&!str_starts_with($query,'UPDATE'))return parent::query($query);
        $prepared=$this->consume($query);$args=$prepared['bindings'];$format=$prepared['sql'];$this->last_error='';
        $this->writes[]=$format;
        if($this->fail_write){$this->last_error='injected private diagnostic';return false;}
        $table=array_shift($args);$count=0;
        if('wp_iarf_activity_translations'===$table){
            if(str_starts_with($format,'UPDATE')){
                [$json,$id,$language,$old]=$args;$key=$id.':'.$language;
                if($this->lose_cas||!isset($this->targets[$key])||$this->targets[$key]['state_json']!==$old)return 0;
                $this->targets[$key]['state_json']=$json;return 1;
            }
            foreach($this->targets as$key=>$row){$match=str_contains($format,' IN (')?in_array((int)$row['activity_id'],$args,true):((int)$row['activity_id']===(int)$args[0]&&$row['target_language']===$args[1]);if($match){unset($this->targets[$key]);++$count;}}
        }elseif('wp_iarf_translation_batches'===$table){if(isset($this->batches[$args[0]])&&$this->batches[$args[0]]['run_id']===$args[1]){unset($this->batches[$args[0]]);++$count;}}
        elseif('wp_iarf_translation_runs'===$table){if(str_starts_with($format,'UPDATE')){[$json,$revision,$updated,$id,$actor,$old_revision,$old]=$args;if($this->lose_cas||!isset($this->runs[$id])||$this->runs[$id]['revision']!==$old_revision||$this->runs[$id]['state_json']!==$old)return 0;$this->runs[$id]['state_json']=$json;$this->runs[$id]['revision']=$revision;$this->runs[$id]['updated_at']=$updated;return 1;}if(str_contains($format,'NOT EXISTS')&&array_filter($this->batches,static fn($batch)=>$batch['run_id']===$args[0]))return 0;if(isset($this->runs[$args[0]])&&(int)$this->runs[$args[0]]['actor_id']===(int)$args[1]){unset($this->runs[$args[0]]);++$count;}}
        elseif('wp_iarf_translation_suggestions'===$table){
            if(str_starts_with($format,'DELETE')&&str_contains($format,'suggested_by=')){
                $actor=(int)$args[0];
                foreach($this->suggestions as $id=>$row)if((int)$row['suggested_by']===$actor){unset($this->suggestions[$id]);++$count;}
            }elseif(str_starts_with($format,'UPDATE')&&str_contains($format,'decided_by=NULL')){
                $actor=(int)$args[0];
                foreach($this->suggestions as $id=>$row)if((int)($row['decided_by']??0)===$actor){$this->suggestions[$id]['decided_by']=null;$this->suggestions[$id]['decided_note']=null;++$count;}
            }elseif(str_starts_with($format,'DELETE')&&str_contains($format,'source_key IN (')){
                $keys=array_map('strval',$args);
                foreach($this->suggestions as $id=>$row)if('activity'===$row['source_kind']&&in_array((string)$row['source_key'],$keys,true)){unset($this->suggestions[$id]);++$count;}
            }else throw new RuntimeException('Unknown suggestion write: '.$format);
        }
        elseif('wp_iarf_content_translations'===$table){
            if(!str_starts_with($format,'UPDATE'))throw new RuntimeException('Unknown event write: '.$format);
            [$json,$kind,$key,$language,$old]=$args;
            foreach($this->events as$id=>$row)if($row['source_kind']===$kind&&(string)$row['source_key']===(string)$key&&$row['target_language']===$language&&$row['state_json']===$old){$this->events[$id]['state_json']=$json;++$count;}
        }
        elseif('wp_iarf_translation_versions'===$table){
            if(str_starts_with($format,'UPDATE')&&str_contains($format,'machine_check=')){
                [$json,$id,$old]=$args;
                foreach($this->versions as$k=>$version)if((int)$version['id']===(int)$id&&$version['machine_check']===$old){$this->versions[$k]['machine_check']=$json;++$count;}
            }elseif(str_starts_with($format,'UPDATE')){
                $column='';
                foreach(['written_by','accepted_by','published_by']as$candidate)if(str_contains($format,'SET '.$candidate.'=0'))$column=$candidate;
                $actor=(int)($args[0]??0);
                foreach($this->versions as$k=>$version)if(($version[$column]??null)===$actor){$this->versions[$k][$column]=0;++$count;}
            }elseif(str_contains($format,'IN (')){
                $keys=array_map('strval',$args);
                foreach($this->versions as$k=>$version)if('activity'===$version['source_kind']&&in_array((string)$version['source_key'],$keys,true)){unset($this->versions[$k]);++$count;}
            }else{
                $key=(string)($args[0]??'');
                foreach($this->versions as$k=>$version)if('activity'===$version['source_kind']&&(string)$version['source_key']===$key){unset($this->versions[$k]);++$count;}
            }
        }else throw new RuntimeException('Unknown fixture mutation');
        if($this->lose_state_after_delete)$this->options['autocommit_error']='injected state loss';
        return $count;
    }
}
$checks=0;
$assert=static function(bool$ok,string$message)use(&$checks){++$checks;if(!$ok)throw new RuntimeException($message);};
$target=static function(int$id,int$actor=7):array{$head=['html'=>'<p>Private shared text 7 and names stay intact</p>','status'=>'approved','source_language'=>'en','actor_id'=>$actor,'provenance'=>['actor_id'=>$actor,'run_id'=>'private-run-reference']];return['activity_id'=>$id,'target_language'=>'pl','working_revision'=>4,'active_revision'=>2,'updated_at'=>'2026-11-02 12:00:00','state_json'=>json_encode(['working'=>$head,'active'=>array_merge($head,['actor_id'=>9]),'active_working_revision'=>3,'receipts'=>['hash'=>['payload_hash'=>'opaque']]])];};
$run=static function(string$id,int$actor=7):array{return['id'=>$id,'actor_id'=>$actor,'resource_key'=>'PRIVATE_RESOURCE','revision'=>1,'state_json'=>json_encode(['id'=>$id,'actor_id'=>$actor,'resource_key'=>'PRIVATE_RESOURCE','revision'=>1,'v2'=>true,'pass'=>'translate','ending'=>'draft','ids'=>[1],'current_batch'=>null,'status'=>'open','source_language'=>'en','target_language'=>'pl','pass'=>'translate','ending'=>'draft','workers'=>['model-a'],'lean'=>['profile'=>'lean','pass'=>'translate','max_units'=>32,'source_language'=>'en','target_language'=>'pl','glossary'=>[]],'protocol_hash'=>str_repeat('a',64),'limits'=>['max_units'=>32,'max_source_bytes'=>32768,'max_packet_bytes'=>65536,'max_context_bytes'=>16384,'max_output_bytes'=>262144],'items'=>[],'units'=>['1:body'=>['unit_id'=>'activity:1:body','item_key'=>'1','identity'=>1,'passage'=>'body','format'=>'html','status'=>'saved','ending'=>'saved']],'probes'=>[],'lease_hash'=>'PRIVATE_LEASE','resource_key'=>'PRIVATE_RESOURCE','claims'=>['PRIVATE_KEY'],'context'=>['PRIVATE_CONTEXT']]),'created_at'=>'2026-11-01 11:00:00','updated_at'=>'2026-11-02 12:00:00'];};

IARF_Activity_Translation_Privacy::register_hooks();
$assert(isset($GLOBALS['privacy_hooks']['wp_privacy_personal_data_erasers'][5]),'Early eraser priority missing');
$erasers=IARF_Activity_Translation_Privacy::register_erasers(['buddypress-activity'=>[]]);
$assert('iarf-network-activity-translations'===array_key_first($erasers)&&'IARF Network activity translations'===$erasers[array_key_first($erasers)]['eraser_friendly_name'],'Eraser order/label');
$exporters=IARF_Activity_Translation_Privacy::register_exporters([]);
$assert('IARF Network activity translations'===$exporters[array_key_first($exporters)]['exporter_friendly_name'],'Exporter label');
$assert(isset($GLOBALS['privacy_hooks']['bp_activity_deleted_activities'][10]),'Deletion hook missing');

$wpdb=new TranslationPrivacyDB();
foreach(range(1,121)as$id){$wpdb->targets[$id.':pl']=$target($id);$wpdb->activity[$id]=9;}
foreach(range(1,61)as$id){$key=sprintf('run-%03d',$id);$wpdb->runs[$key]=$run($key);foreach([1,2]as$ordinal){$batch=$key.'-'.$ordinal;$wpdb->batches[$batch]=['id'=>$batch,'run_id'=>$key];}}
$wpdb->runs['foreign']=$run('foreign',9);$wpdb->batches['foreign-batch']=['id'=>'foreign-batch','run_id'=>'foreign'];
$exported=[];$done=false;
foreach(range(1,4)as$page){$result=IARF_Activity_Translation_Privacy::export_data('operator@example.test',$page);$assert(!is_wp_error($result),'Export failed');$exported=array_merge($exported,$result['data']);if($result['done']){$done=true;break;}}
$assert($done&&182===count($exported)&&182===count(array_unique(array_column($exported,'item_id'))),'Export pagination lost/duplicated rows');
$json=json_encode($exported);
foreach(['Private shared text','PRIVATE_LEASE','PRIVATE_RESOURCE','PRIVATE_CONTEXT','PRIVATE_KEY','private-run-reference','foreign']as$secret)$assert(!str_contains($json,$secret),'Private data escaped metadata allowlist: '.$secret);
$assert(str_contains($json,'provenance_attributed_to_requester')&&str_contains($json,'activated'),'Attribution or count metadata missing');
foreach($wpdb->reads as$read)$assert($read['rows']<=50,'Export page exceeded family bound');
$before=$wpdb->targets;$retention_seen=false;$done=false;
foreach(range(1,10)as$page){$read_start=count($wpdb->reads);$result=IARF_Activity_Translation_Privacy::erase_data('operator@example.test',$page);$assert($result['items_removed']||$result['done'],'Erasure made no progress');$retention_seen=$retention_seen||$result['items_retained'];foreach(['wp_iarf_activity_translations','wp_iarf_translation_runs','wp_iarf_translation_batches']as$family){$family_rows=array_sum(array_column(array_filter(array_slice($wpdb->reads,$read_start),static fn($read)=>$read['table']===$family),'rows'));$assert($family_rows<=50,'Erasure family exceeded total page budget');}if($result['done']){$done=true;break;}}
$assert($done&&$retention_seen&&1===count($wpdb->runs)&&1===count($wpdb->batches),'Run/batch pages did not finish or foreign owner deleted');
foreach($wpdb->targets as$key=>$row){$a=json_decode($before[$key]['state_json'],true);$b=json_decode($row['state_json'],true);foreach(['working','active']as$head){$assert($a[$head]['html']===$b[$head]['html'],'Shared text changed');$assert(0===$b[$head]['provenance']['actor_id'],'Provenance retained operator identity');}$assert(0===$b['working']['actor_id']&&9===$b['active']['actor_id'],'Wrong actor anonymized');$assert(4===$row['working_revision']&&2===$row['active_revision']&&$a['receipts']===$b['receipts'],'Heads/receipts mutated');}
$assert(!array_filter($wpdb->writes,static fn($sql)=>str_contains($sql,'wp_bp_activity')),'Original content mutated');
$assert((bool)array_filter($wpdb->reads,static fn($read)=>str_contains($read['format'],'state_json')&&str_contains($read['format'],'FOR UPDATE')),'Target rows not locked');
$assert((bool)array_filter($wpdb->writes,static fn($sql)=>str_contains($sql,'BINARY state_json=%s')),'CAS state predicate absent');

// A single large owner journal remains cancelled between bounded pages.
$wpdb=new TranslationPrivacyDB();$large_id='aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';$wpdb->runs[$large_id]=$run($large_id);
foreach(range(1,61)as$id){$batch=sprintf('batch-%03d',$id);$wpdb->batches[$batch]=['id'=>$batch,'run_id'=>$large_id];}
$result=IARF_Activity_Translation_Privacy::erase_data('operator@example.test');$large_state=json_decode($wpdb->runs[$large_id]['state_json'],true);
$assert(!$result['done']&&11===count($wpdb->batches)&&'cancelled'===$large_state['status'],'Large run was not frozen between batch pages');
$assert(2===$large_state['revision']&&2===$wpdb->runs[$large_id]['revision'],'Cancellation revision mismatches native decoder');
$assert(50===array_sum(array_column(array_filter($wpdb->reads,static fn($read)=>'wp_iarf_translation_batches'===$read['table']),'rows')),'Batch processing exceeded family page');
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-run-service.php';
$domain=new class {
    public function guard(array$ids,callable$callback){return $callback();}
    public function execute(string$action,array$args,int$actor){return ['units'=>[],'errors'=>[1=>['code'=>'source_unavailable']]];}
};
$GLOBALS['privacy_feature']=true;$native=new IARF_Translation_Run_Service($wpdb,$domain);
foreach(['claim','submit']as$action){$rejected=$native->execute($action,['run_id'=>$large_id,'idempotency_key'=>'after-privacy'],7,'PRIVATE_RESOURCE');$assert(is_wp_error($rejected)&&'translation_run_cancelled'===$rejected->get_error_code(),'Native '.$action.' bypassed privacy cancellation: '.(is_wp_error($rejected)?$rejected->get_error_code():json_encode($rejected)));}
$GLOBALS['privacy_feature']=false;
$assert(11===count($wpdb->batches),'Native operation grew erased owner batches');
$result=IARF_Activity_Translation_Privacy::erase_data('operator@example.test',2);$assert($result['done']&&!$wpdb->runs&&!$wpdb->batches,'Large cancelled run failed second-page deletion');

$wpdb=new TranslationPrivacyDB();foreach(range(1,55)as$id){$wpdb->targets[$id.':pl']=$target($id,9);$wpdb->activity[$id]=7;}
$first=IARF_Activity_Translation_Privacy::erase_data('operator@example.test',1);
$assert(!$first['done']&&5===count($wpdb->targets)&&55===count($wpdb->activity),'Authored source target page or native ownership wrong');
$second=IARF_Activity_Translation_Privacy::erase_data('operator@example.test',2);
$assert($second['done']&&!$wpdb->targets&&55===count($wpdb->activity),'Authored cleanup skipped shrinking rows');

// Authored-source deletion and other shared attribution share one target budget.
$wpdb=new TranslationPrivacyDB();foreach(range(1,49)as$id){$wpdb->targets[$id.':pl']=$target($id,9);$wpdb->activity[$id]=7;}
foreach(range(50,55)as$id){$wpdb->targets[$id.':pl']=$target($id);$wpdb->activity[$id]=9;}
$result=IARF_Activity_Translation_Privacy::erase_data('operator@example.test');
$assert(!$result['done']&&50===array_sum(array_column(array_filter($wpdb->reads,static fn($read)=>'wp_iarf_activity_translations'===$read['table']),'rows')),'Combined target families exceeded50 or skipped continuation');
$result=IARF_Activity_Translation_Privacy::erase_data('operator@example.test',2);$assert($result['done']&&6===count($wpdb->targets),'Combined family continuation lost shared text');

$wpdb=new TranslationPrivacyDB();$wpdb->targets['1:pl']=$target(1);$wpdb->targets['2:pl']=$target(2);$wpdb->activity[2]=9;
$assert(true===IARF_Activity_Translation_Privacy::delete_source_data([1,2]),'Source hook failed');
$assert(!isset($wpdb->targets['1:pl'])&&isset($wpdb->targets['2:pl'])&&isset($wpdb->activity[2]),'Unconfirmed deletion removed live source target');
$wpdb=new TranslationPrivacyDB();foreach(range(1,205)as$id)$wpdb->targets[$id.':pl']=$target($id);
$assert(true===IARF_Activity_Translation_Privacy::delete_source_data(range(1,205))&&!$wpdb->targets,'Source deletion chunk coverage');
$source_reads=array_filter($wpdb->reads,static fn($read)=>'wp_bp_activity'===$read['table']);$assert(3===count($source_reads),'Source IDs not chunked at 100');
$assert(!array_filter($wpdb->reads,static fn($read)=>str_contains($read['table'],'runs')||str_contains($read['table'],'batches')),'Source cleanup scanned journals');

$wpdb=new TranslationPrivacyDB();foreach(['iarf_activity_translations','iarf_translation_runs','iarf_translation_batches']as$suffix)unset($wpdb->engines['wp_'.$suffix]);
$assert(['data'=>[],'done'=>true]===IARF_Activity_Translation_Privacy::export_data('operator@example.test'),'Absent tables export unsafe');
$assert(IARF_Activity_Translation_Privacy::erase_data('operator@example.test')['done'],'Absent tables erasure incomplete');
$assert(true===IARF_Activity_Translation_Privacy::delete_source_data([1]),'Absent table deletion unsafe');
$assert(!array_filter($wpdb->calls,static fn($call)=>str_contains($call['sql'],'CREATE')||str_contains($call['sql'],'ALTER')),'Privacy performed DDL');

foreach(['{bad',json_encode(['working'=>'broken','active'=>['actor_id'=>7]]),json_encode(['working'=>['actor_id'=>7],'active'=>null])]as$bad){
    $wpdb=new TranslationPrivacyDB();$wpdb->targets['1:pl']=$target(1);$wpdb->targets['1:pl']['state_json']=$bad;$wpdb->activity[1]=9;$wpdb->runs['own']=$run('own');$wpdb->batches['own-batch']=['id'=>'own-batch','run_id'=>'own'];
    $export=IARF_Activity_Translation_Privacy::export_data('operator@example.test');$assert(is_wp_error($export),'Malformed target state exported as complete');
    $erased=IARF_Activity_Translation_Privacy::erase_data('operator@example.test');$assert(!$erased['done']&&!$erased['items_removed']&&isset($wpdb->runs['own'],$wpdb->batches['own-batch']),'Malformed state did not roll back owner journal deletion');
}
foreach(['fail_read','fail_write','lose_cas']as$failure){$wpdb=new TranslationPrivacyDB();$wpdb->targets['1:pl']=$target(1);$wpdb->activity[1]=9;$wpdb->$failure=true;$result=IARF_Activity_Translation_Privacy::erase_data('operator@example.test');$assert(!$result['done']&&!$result['items_removed']&&!$wpdb->transaction_open,'Database/CAS failure falsely completed or leaked transaction');}
$wpdb=new TranslationPrivacyDB(['schema_diagnostic'=>'injected']);$assert(is_wp_error(IARF_Activity_Translation_Privacy::export_data('operator@example.test')),'Table diagnostic falsely exported complete');
$assert(!IARF_Activity_Translation_Privacy::erase_data('operator@example.test')['done'],'Table diagnostic falsely erased complete');
$wpdb=new TranslationPrivacyDB(['commit_result'=>false]);$wpdb->targets['1:pl']=$target(1);$wpdb->activity[1]=9;$assert(!IARF_Activity_Translation_Privacy::erase_data('operator@example.test')['done'],'Uncertain commit falsely completed');
$wpdb=new TranslationPrivacyDB(['transaction_open'=>true]);$result=IARF_Activity_Translation_Privacy::erase_data('operator@example.test');$assert(!$result['done']&&$wpdb->transaction_open,'Borrowed transaction ended');
$wpdb=new TranslationPrivacyDB(['transaction_open'=>true]);$wpdb->targets['1:pl']=$target(1);$wpdb->targets['2:pl']=$target(2);$wpdb->activity[2]=9;
$assert(true===IARF_Activity_Translation_Privacy::delete_source_data([1,2])&&!isset($wpdb->targets['1:pl'])&&isset($wpdb->targets['2:pl'])&&$wpdb->transaction_open,'Borrowed native cleanup failed or removed live-source target');
$assert(!array_filter($wpdb->calls,static fn($call)=>'query'===$call['kind']&&preg_match('/^(?:START TRANSACTION|COMMIT|ROLLBACK)/',$call['sql'])),'Borrowed source cleanup started/ended caller transaction');
foreach(['fail_write','fail_read']as$failure){
    $wpdb=new TranslationPrivacyDB(['transaction_open'=>true]);$wpdb->targets['1:pl']=$target(1);$wpdb->$failure=true;$thrown=null;
    try{IARF_Activity_Translation_Privacy::delete_source_data([1]);}catch(RuntimeException$error){$thrown=$error;}
    $assert($thrown instanceof RuntimeException&&'Activity translation cleanup requires reconciliation.'===$thrown->getMessage(),'Borrowed cleanup failure did not throw generic reconciliation error');
    $assert(isset($wpdb->targets['1:pl'])&&$wpdb->transaction_open,'Borrowed failure changed data or ended caller transaction');
    $assert(!array_filter($wpdb->calls,static fn($call)=>'query'===$call['kind']&&preg_match('/^(?:START TRANSACTION|COMMIT|ROLLBACK)/',$call['sql'])),'Borrowed failure attempted transaction control');
}
$wpdb=new TranslationPrivacyDB(['transaction_open'=>true]);$wpdb->targets['1:pl']=$target(1);$wpdb->lose_state_after_delete=true;$thrown=null;
try{IARF_Activity_Translation_Privacy::delete_source_data([1]);}catch(RuntimeException$error){$thrown=$error;}
$assert($thrown instanceof RuntimeException&&$wpdb->transaction_open,'Borrowed cleanup skipped fresh transaction-state proof after its write');
$wpdb=new TranslationPrivacyDB(['transaction_open'=>true,'schema_diagnostic'=>'injected private diagnostic']);$thrown=null;
try{IARF_Activity_Translation_Privacy::delete_source_data([1]);}catch(RuntimeException$error){$thrown=$error;}
$assert($thrown instanceof RuntimeException&&$wpdb->transaction_open,'Borrowed schema failure was returned/ignored');
$wpdb=new TranslationPrivacyDB(['transaction_open'=>true,'autocommit_error'=>'unknown']);$wpdb->targets['1:pl']=$target(1);$thrown=null;
try{IARF_Activity_Translation_Privacy::delete_source_data([1]);}catch(RuntimeException$error){$thrown=$error;}
$assert($thrown instanceof RuntimeException&&'Activity translation cleanup requires reconciliation.'===$thrown->getMessage()&&isset($wpdb->targets['1:pl'])&&$wpdb->transaction_open,'Unknown transaction state allowed silent continuation or changed caller ownership');
$wpdb=new TranslationPrivacyDB();$wpdb->targets['1:pl']=$target(1);$wpdb->fail_write=true;
$assert(is_wp_error(IARF_Activity_Translation_Privacy::delete_source_data([1]))&&isset($wpdb->targets['1:pl']),'Source cleanup failure falsely succeeded');
$assert(['data'=>[],'done'=>true]===IARF_Activity_Translation_Privacy::export_data('unknown@example.test'),'Unknown export user');
$assert(IARF_Activity_Translation_Privacy::erase_data('unknown@example.test')['done'],'Unknown erasure user');
// A direct model activation is a known policy and must not break the exporter.
$wpdb=new TranslationPrivacyDB();$row=$target(1);$state=json_decode($row['state_json'],true,64,JSON_THROW_ON_ERROR);$state['active']['activation_policy']='model_direct';$row['state_json']=json_encode($state,JSON_THROW_ON_ERROR);$wpdb->targets['1:pl']=$row;$wpdb->activity[1]=9;
$export=IARF_Activity_Translation_Privacy::export_data('operator@example.test');
$assert(!is_wp_error($export)&&[]!==$export['data'],'A direct model activation broke the privacy export');
$assert(str_contains(json_encode($export['data'],JSON_THROW_ON_ERROR),'model_direct'),'The direct model activation is exported as its policy');
// Version history: own-post rows are deleted, ids are anonymised, ids become 0.
$wpdb=new TranslationPrivacyDB();
$wpdb->versions=[
    ['id'=>1,'source_kind'=>'activity','source_key'=>'1','target_language'=>'pl','written_by'=>7,'accepted_by'=>7,'published_by'=>9],
    ['id'=>2,'source_kind'=>'activity','source_key'=>'2','target_language'=>'pl','written_by'=>9,'accepted_by'=>null,'published_by'=>null],
    ['id'=>3,'source_kind'=>'cal_event','source_key'=>'event:1','target_language'=>'pl','written_by'=>null,'accepted_by'=>7,'published_by'=>7],
];
$wpdb->targets['1:pl']=$target(1);$wpdb->activity[1]=7;
$own=$target(3);$state=json_decode($own['state_json'],true,64,JSON_THROW_ON_ERROR);
unset($state['working']['actor_id'],$state['working']['provenance']);
$state['working']['written_by']=7;$state['working']['machine_check']=['at'=>'2026-12-01T10:00:00Z','by'=>7,'worker'=>null,'note'=>'','doubts'=>[]];$state['active']=null;$own['state_json']=json_encode($state,JSON_THROW_ON_ERROR);
$wpdb->targets['3:pl']=$own;$wpdb->activity[3]=9;
$wpdb->versions[2]['machine_check']=json_encode(['at'=>'2026-12-01T10:00:00Z','by'=>7,'worker'=>null,'note'=>'','doubts'=>[]],JSON_THROW_ON_ERROR);
$wpdb->versions[1]['machine_check']=json_encode(['at'=>'2026-12-01T10:00:00Z','by'=>9,'worker'=>null,'note'=>'','doubts'=>[]],JSON_THROW_ON_ERROR);
$version_export=IARF_Activity_Translation_Privacy::export_data('operator@example.test');
$assert(!is_wp_error($version_export),'A version history export failed');
$version_items=array_values(array_filter($version_export['data'],static fn($item)=>str_starts_with($item['item_id'],'version-')));
$assert([]!==$version_items,'Version history naming the requester is exported');
$version_json=json_encode($version_items,JSON_THROW_ON_ERROR);
$assert(!str_contains($version_json,'<p>')&&!str_contains($version_json,'html'),'A version export item carries no text');
$assert(str_contains($version_json,'machine_check_attributed_to_requester'),'A version export item names its attribution flags');
$result=IARF_Activity_Translation_Privacy::erase_data('operator@example.test');
$assert($result['done'],'the version erasure pass finished');
$assert(!isset($wpdb->targets['1:pl'])&&[]===array_values(array_filter($wpdb->versions,static fn($version)=>'activity'===$version['source_kind']&&'1'===$version['source_key'])),'own-post translations and their versions are deleted');
$assert(isset($wpdb->targets['3:pl']),'another member translation is retained');
$state3=json_decode($wpdb->targets['3:pl']['state_json'],true,64,JSON_THROW_ON_ERROR);
$assert(0===$state3['working']['written_by'],'a working written_by is anonymised');
$assert(0===$state3['working']['machine_check']['by'],'a head machine check no longer names the requester');
$paths=(new ReflectionClass(IARF_Activity_Translation_Privacy::class))->getConstant('ACTOR_PATHS');
$assert(in_array('$.working.machine_check.by',$paths,true)&&in_array('$.active.machine_check.by',$paths,true),'machine check attribution is an erasure path');
$assert(9===$wpdb->versions[1]['written_by'],'another person version attribution stays');
$assert(0===$wpdb->versions[2]['accepted_by']&&0===$wpdb->versions[2]['published_by'],'event version ids are anonymised');
$assert(0===(json_decode($wpdb->versions[2]['machine_check'],true,64,JSON_THROW_ON_ERROR)['by']??9),'a version machine check no longer names the requester');
$assert(9===(json_decode($wpdb->versions[1]['machine_check'],true,64,JSON_THROW_ON_ERROR)['by']??0),'another person version machine check stays');
$assert(!is_wp_error(IARF_Activity_Translation_Privacy::export_data('operator@example.test')),'the exporter still passes after version erasure');

// A deleted activity removes its version rows; another activity keeps its own.
$wpdb=new TranslationPrivacyDB();
$wpdb->versions=[
    ['source_kind'=>'activity','source_key'=>'1','written_by'=>7,'accepted_by'=>null,'published_by'=>7],
    ['source_kind'=>'activity','source_key'=>'2','written_by'=>9,'accepted_by'=>null,'published_by'=>9],
];
$wpdb->targets['1:pl']=$target(1);$wpdb->targets['2:pl']=$target(2);
$assert(true===IARF_Activity_Translation_Privacy::delete_source_data([1]),'deleted activity cleanup succeeds');
$assert(!isset($wpdb->targets['1:pl'])&&isset($wpdb->targets['2:pl']),'only the deleted activity translation is removed');
$assert(1===count($wpdb->versions)&&'2'===$wpdb->versions[1]['source_key'],'only the deleted activity versions are removed');

// Both journal shapes export: a pre-release run (intent) and a current one (pass/ending/workers).
$wpdb = new TranslationPrivacyDB();
$legacy_run = $run('legacy-run-1');
$legacy_state = json_decode($legacy_run['state_json'], true, 64, JSON_THROW_ON_ERROR);
unset($legacy_state['v2'], $legacy_state['pass'], $legacy_state['ending'], $legacy_state['workers']);
$legacy_state['intent'] = 'draft';
$legacy_state['lean'] = ['profile' => 'lean', 'max_units' => 32, 'source_language' => 'en', 'target_language' => 'pl', 'glossary' => []];
$legacy_state['units'] = [['status' => 'accepted', 'outcome' => ['saved' => true, 'activated' => false]], ['status' => 'pending']];
$legacy_run['state_json'] = json_encode($legacy_state);
$wpdb->runs['legacy-run-1'] = $legacy_run;
$wpdb->runs['current-run-1'] = $run('current-run-1');
$both = IARF_Activity_Translation_Privacy::export_data('operator@example.test', 1);
$assert(!is_wp_error($both) && $both['done'], 'Both journal shapes export');
$by_id = [];
foreach ($both['data'] as $item) { $map = []; foreach ($item['data'] as $field) $map[$field['name']] = $field['value']; $by_id[$item['item_id']] = $map; }
$assert('draft' === ($by_id['run-legacy-run-1']['intent'] ?? null), 'A pre-release run exports its intent');
$assert('translate' === ($by_id['run-current-run-1']['pass'] ?? null) && 'draft' === ($by_id['run-current-run-1']['ending'] ?? null) && '["model-a"]' === ($by_id['run-current-run-1']['workers'] ?? null), 'A current run exports pass, ending and workers');
$assert(str_contains((string) ($by_id['run-current-run-1']['counts'] ?? ''), '"saved"'), 'A current run exports its counts');

// Readers' suggestions: the requester's own suggestions and decisions are exported, erased, and removed with their post.
$suggestion = static fn( int $id, int $by, ?int $decided, string $key, string $state = 'open' ): array => [
    'id' => $id, 'source_kind' => 'activity', 'source_key' => $key, 'target_language' => 'pl', 'passage_key' => 'passage-' . $id,
    'state' => $state, 'suggested_by' => $by, 'decided_by' => $decided, 'by_via' => 'person',
    'decided_via' => null === $decided ? null : 'person', 'created_at' => '2026-12-01 10:00:00',
    'decided_at' => null === $decided ? null : '2026-12-02 10:00:00', 'text' => '<p>Suggested ' . $id . '</p>',
    'note' => 'Note ' . $id, 'decided_note' => null === $decided ? null : 'Decision ' . $id,
];
$wpdb = new TranslationPrivacyDB();
$wpdb->suggestions = [ 1 => $suggestion( 1, 7, 8, '5' ), 2 => $suggestion( 2, 8, 7, '5', 'accepted' ), 3 => $suggestion( 3, 8, null, '6' ) ];
$exported = IARF_Activity_Translation_Privacy::export_data( 'operator@example.test', 1 );
$assert( ! is_wp_error( $exported ) && $exported['done'], 'The suggestions export did not finish' );
$suggestion_items = [];
foreach ( $exported['data'] as $item ) { $map = []; foreach ( $item['data'] as $field ) $map[ $field['name'] ] = $field['value']; $suggestion_items[ $item['item_id'] ] = $map; }
$assert( isset( $suggestion_items['suggestion-1'], $suggestion_items['suggestion-2'] ) && ! isset( $suggestion_items['suggestion-3'] ), 'The export must list the suggestions the requester made or decided, and no others' );
$assert( 'Note 1' === ( $suggestion_items['suggestion-1']['note'] ?? null ) && '<p>Suggested 1</p>' === ( $suggestion_items['suggestion-1']['suggested_text'] ?? null ), 'A requester\'s own suggestion must export the note and text they wrote' );
$assert( ! array_key_exists( 'note', $suggestion_items['suggestion-2'] ) && ! array_key_exists( 'suggested_text', $suggestion_items['suggestion-2'] ), 'Another person\'s suggestion must export no note or text' );
$assert( '1' === ( $suggestion_items['suggestion-2']['decided_by_attributed_to_requester'] ?? null ) && '' === ( $suggestion_items['suggestion-2']['suggested_by_attributed_to_requester'] ?? null ), 'A decision the requester made must export as theirs, and the suggestion as someone else\'s' );

$result = IARF_Activity_Translation_Privacy::erase_data( 'operator@example.test' );
$assert( ! is_wp_error( $result ) && $result['done'], 'The suggestions erasure did not finish' );
$assert( ! isset( $wpdb->suggestions[1] ), 'The requester\'s own suggestion survived erasure' );
$assert( isset( $wpdb->suggestions[2] ) && null === $wpdb->suggestions[2]['decided_by'] && null === $wpdb->suggestions[2]['decided_note'], 'A decision the requester made still names them after erasure' );
$assert( isset( $wpdb->suggestions[3] ) && 8 === (int) $wpdb->suggestions[3]['suggested_by'], 'Erasing one reader removed another reader\'s suggestion' );

$wpdb = new TranslationPrivacyDB();
$wpdb->suggestions = [ 1 => $suggestion( 1, 8, null, '6' ), 2 => $suggestion( 2, 8, null, '7' ) ];
$assert( true === IARF_Activity_Translation_Privacy::delete_source_data( [ 6 ] ), 'The source hook failed for suggestions' );
$assert( ! isset( $wpdb->suggestions[1] ) && isset( $wpdb->suggestions[2] ), 'A deleted post\'s suggestions must go with it, and no other post\'s' );

// Hand-in and return records name their person on both stores, and a return note leaves with that name.
$wpdb = new TranslationPrivacyDB();
$wpdb->activity[5] = 9;
$activity_row = $target(5);
$activity_state = json_decode($activity_row['state_json'], true);
$activity_state['working']['handed_in'] = ['by' => 7, 'via' => 'person', 'worker' => null, 'at' => '2026-12-10 09:00:00'];
$activity_state['working']['returned'] = ['by' => 7, 'via' => 'person', 'at' => '2026-12-11 09:00:00', 'note' => 'Please keep the venue name.'];
$activity_state['active']['handed_in'] = ['by' => 7, 'via' => 'person', 'worker' => null, 'at' => '2026-12-09 09:00:00'];
$activity_row['state_json'] = json_encode($activity_state);
$wpdb->targets['5:pl'] = $activity_row;
$result = IARF_Activity_Translation_Privacy::erase_data('operator@example.test');
$activity_after = json_decode($wpdb->targets['5:pl']['state_json'], true);
$assert(!is_wp_error($result) && $result['done'], 'The hand-in and return erasure did not finish');
$assert(0 === $activity_after['working']['handed_in']['by'] && 0 === $activity_after['working']['returned']['by'] && '' === $activity_after['working']['returned']['note'] && 0 === $activity_after['active']['handed_in']['by'], 'A hand-in, a return or an accepted hand-in still names the requester after erasure');
$assert('<p>Private shared text 7 and names stay intact</p>' === $activity_after['working']['html'] && 'person' === $activity_after['working']['returned']['via'], 'Erasing a hand-in or return changed the shared text or how it was returned');

$wpdb = new TranslationPrivacyDB();
$event_state = ['working' => ['html' => '<p>Event working text</p>', 'status' => 'in_review', 'actor_id' => 9, 'handed_in' => ['by' => 7, 'via' => 'person', 'at' => '2026-12-10 09:00:00'], 'returned' => ['by' => 7, 'via' => 'person', 'at' => '2026-12-11 09:00:00', 'note' => 'Check the date.']], 'published' => ['html' => '<p>Event published text</p>', 'written_by' => 9, 'accepted_by' => 7, 'handed_in' => ['by' => 7, 'via' => 'person', 'at' => '2026-12-08 09:00:00']]];
$wpdb->events['cal_event:12:pl'] = ['source_kind' => 'cal_event', 'source_key' => '12', 'target_language' => 'pl', 'state_json' => json_encode($event_state)];
$wpdb->events['cal_event:13:pl'] = ['source_kind' => 'cal_event', 'source_key' => '13', 'target_language' => 'pl', 'state_json' => json_encode(['working' => ['html' => '<p>Another person\'s event text</p>', 'actor_id' => 8], 'published' => null])];
$result = IARF_Activity_Translation_Privacy::erase_data('operator@example.test');
$event_after = json_decode($wpdb->events['cal_event:12:pl']['state_json'], true);
$other_after = json_decode($wpdb->events['cal_event:13:pl']['state_json'], true);
$assert(!is_wp_error($result) && $result['done'], 'The event translation erasure did not finish');
$assert(0 === $event_after['working']['handed_in']['by'] && 0 === $event_after['working']['returned']['by'] && '' === $event_after['working']['returned']['note'] && 0 === $event_after['published']['handed_in']['by'] && 0 === $event_after['published']['accepted_by'], 'An event translation still names the requester after erasure');
$assert(9 === $event_after['published']['written_by'] && '<p>Event published text</p>' === $event_after['published']['html'] && '<p>Event working text</p>' === $event_after['working']['html'], 'Erasing an event translation changed another person\'s name or the shared text');
$assert(8 === $other_after['working']['actor_id'] && '<p>Another person\'s event text</p>' === $other_after['working']['html'], 'Erasing one person changed another person\'s event translation');

echo "Activity translation privacy checks passed: {$checks}\n";
