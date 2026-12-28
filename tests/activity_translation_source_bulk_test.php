<?php
/** Bulk source binding/fence tests with explicit native-policy and SQL adapters. */
declare(strict_types=1);
define('IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY',true);
require __DIR__.'/lms_course_lifecycle_transaction_test.php';
function wp_kses($html,$allowed,$protocols):string{return $html;}
function buddypress(){return (object)['activity'=>(object)['table_name'=>'wp_bp_activity','table_name_meta'=>'wp_bp_activity_meta'],'groups'=>(object)['table_name'=>'wp_bp_groups']];}
$GLOBALS['source_cache']=[];$GLOBALS['source_allowed']=true;$GLOBALS['source_policy_calls']=[];
function wp_cache_set($id,$value,$group):bool{$GLOBALS['source_cache'][$group][$id]=$value;return true;}
function wp_cache_delete($id,$group):bool{unset($GLOBALS['source_cache'][$group][$id]);return true;}
function iarf_topic_access_normalize_title($title):string{return trim(strip_tags($title));}
function iarf_user_can_view_activity($root,$actor):bool{$GLOBALS['source_policy_calls'][]=$root->id;return $actor>0 && $GLOBALS['source_allowed'];}
require dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/localization/class-activity-translation-content.php';
require dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/localization/class-activity-translation-source.php';
final class TranslationSourceDB extends IARF_Course_Lifecycle_Transaction_Test_DB {
    public array $rows=[];public array $metadata=[];public array $locks=[];public array $gets=[];public int $reads=0;public $on_read=null;
    public int $diagnostic_reads=0;public $diagnostic_row=['Code'=>1020];public $diagnostic_error='';public bool $diagnostic_throws=false;public bool $malformed_read=false;
    public function get_results(string $query,$output=null){
        $prepared=$this->consume($query);$bindings=$prepared['bindings'];++$this->reads;
        if(is_callable($this->on_read))($this->on_read)($this,$query);
        if($this->malformed_read)return null;
        if(str_starts_with($query,'SELECT a.*')){
            $count=(count($bindings)-5)/3;$ids=array_slice($bindings,3,(int)$count);$all=$ids;
            foreach($ids as $id)if(isset($this->rows[$id])&&'activity_comment'===$this->rows[$id]['type']){$all[]=(int)$this->rows[$id]['item_id'];$all[]=(int)$this->rows[$id]['secondary_item_id'];}
            $result=[];foreach(array_unique($all)as$id)if(isset($this->rows[$id]))$result[]=$this->rows[$id];return $result;
        }
        if(str_starts_with($query,'SELECT activity_id,meta_key')){array_shift($bindings);return array_values(array_filter($this->metadata,static fn($row)=>in_array($row['activity_id'],$bindings,true)));}
        if(str_starts_with($query,'SELECT id,type,item_id')){array_shift($bindings);$rows=[];foreach($bindings as$id)if(isset($this->rows[$id]))$rows[]=array_intersect_key($this->rows[$id],array_flip(['id','type','item_id']));return $rows;}
        throw new RuntimeException('Unexpected source SQL');
    }
    public function get_var(string $query){
        $prepared=$this->consume($query);$name=$prepared['bindings'][0];
        if(str_starts_with($query,'SELECT GET_LOCK')){$this->gets[]=$name;$this->locks[$name]=1;return 1;}
        if(str_starts_with($query,'SELECT RELEASE_LOCK')){unset($this->locks[$name]);return 1;}
        throw new RuntimeException('Unexpected source scalar');
    }
    public function get_row(string $query,$output=null){if('SHOW ERRORS LIMIT 1'===$query){++$this->diagnostic_reads;$this->last_error=$this->diagnostic_error;if($this->diagnostic_throws)throw new RuntimeException('Diagnostic read failed');return $this->diagnostic_row;}$prepared=$this->consume($query);$name=$prepared['bindings'][0];return ['owner'=>$this->locks[$name]??null,'connection'=>1];}
}
$checks=0;$assert=static function(bool$ok,string$message)use(&$checks):void{++$checks;if(!$ok)throw new RuntimeException($message);};
$db=new TranslationSourceDB();
$row=static fn(int$id,string$type,int$item,int$parent,string$body,array$over=[])=>array_merge(['id'=>$id,'type'=>$type,'component'=>'activity','item_id'=>$item,'secondary_item_id'=>$parent,'content'=>$body,'user_id'=>7,'hide_sitewide'=>0,'is_spam'=>0,'translation_group_status'=>null],$over);
$db->rows=[1=>$row(1,'activity_update',0,0,'<p>Root</p>'),2=>$row(2,'activity_comment',1,1,'<p>Parent</p>'),3=>$row(3,'activity_comment',1,2,'<p>Child</p>')];
$db->metadata=[['activity_id'=>1,'meta_key'=>'iarf_topic_title','meta_value'=>' Topic ']];
$source=new IARF_Activity_Translation_Source($db);
$one=$source->snapshot(3,'en',7);$assert(!is_wp_error($one),'Source snapshot failed');
$assert([1,2]===array_column($one['context'],'activity_id'),'Context scope not root+parent');
$assert(hash('sha256','<p>Child</p>')===$one['source_hash'],'Raw body hash changed');
$assert(1===$one['binding']['root_id']&&2===$one['binding']['parent_id']&&0===$one['binding']['group_id'],'Sitewide binding incorrect');
$assert(''===$one['binding']['group_status']&&0===$one['binding']['hide_sitewide']&&0===$one['binding']['source_hide_sitewide']&&'activity'===$one['binding']['root_component'],'Sitewide binding does not encode a public main-feed root');
$assert(!array_key_exists('title',$one)&&!array_key_exists('title_source_hash',$one),'A reply carries no title passage in its source snapshot');
$batch=$source->snapshots([1,2,3],'en',7);$assert($one['context_hash']===$batch[3]['context_hash'],'Context hash depends on batch selection');
$assert(4===$db->reads,'Source snapshots SQL count grows per unit');
$assert([' Topic ']===($GLOBALS['source_cache']['activity_meta'][1]['iarf_topic_title']??null),'Fresh native metadata cache not primed');
$missing=$source->snapshots_with_errors([1,404],'en',7);$assert(isset($missing['units'][1])&&404===$missing['errors'][404]['status']&&!isset($missing['units'][404]),'Missing source leaked or collapsed bulk errors');
$GLOBALS['source_allowed']=false;$denied=$source->snapshots_with_errors([1,3],'en',8);$assert([]===$denied['units']&&404===$denied['errors'][3]['status'],'Denied context exported');$GLOBALS['source_allowed']=true;
// Group posts of any status are refused: only public main-feed activity is admitted.
foreach(['private','hidden','public']as$status){$db->rows[1]['component']='groups';$db->rows[1]['item_id']=9;$db->rows[1]['translation_group_status']=$status;$assert(is_wp_error($source->snapshot(3,'en',7)),'Group source admitted: '.$status);}
$db->rows[1]['component']='activity';$db->rows[1]['item_id']=0;$db->rows[1]['translation_group_status']=null;
$assert(!is_wp_error($source->snapshot(1,'en',7)),'Sitewide public root refused');
$db->rows[1]['hide_sitewide']=1;$assert(is_wp_error($source->snapshot(1,'en',7))&&'translation_source_unsupported'===$source->snapshot(1,'en',7)->get_error_code(),'Hidden sitewide root admitted');$db->rows[1]['hide_sitewide']=0;
$db->rows[3]['hide_sitewide']=1;$refused_reply=$source->snapshot(3,'en',7);$assert(is_wp_error($refused_reply)&&'translation_source_unsupported'===$refused_reply->get_error_code()&&422===$refused_reply->get_error_data()['status'],'Hidden sitewide reply admitted');$db->rows[3]['hide_sitewide']=0;
$before=$one['binding_hash'];$root_before=$source->snapshot(1,'en',7);$assert(!is_wp_error($root_before)&&'Topic'===($root_before['title']??'')&&IARF_Translation_Contract_V1::fingerprint(['format'=>'plain','text'=>'Topic'])===($root_before['title_source_hash']??''),'A root post snapshot carries its normalised title under the one native key with its fingerprint');
$db->metadata[0]['meta_value']='Other topic';$moved=$source->snapshot(3,'en',7);$assert($moved['binding_hash']===$before,'A title-only edit no longer fences a reply through its binding hash');
$root_after=$source->snapshot(1,'en',7);$assert(!is_wp_error($root_after)&&$root_after['binding_hash']===$root_before['binding_hash']&&'Other topic'===($root_after['title']??'')&&($root_after['title_source_hash']??'')!==($root_before['title_source_hash']??''),'A title-only edit changes the root title fingerprint but not its binding hash');
foreach([['iarf_activity_tags','a:1:{i:0;s:9:"course-81";}'],['iarf_activity_tags','lms'],['iarf_meeting_id','81'],['iarf_lms_course_id','81']]as[$meta_key,$meta_value]){$db->metadata[]=['activity_id'=>1,'meta_key'=>$meta_key,'meta_value'=>$meta_value];$assert(is_wp_error($source->snapshot(3,'en',7)),'Course/LMS/meeting source admitted: '.$meta_key);array_pop($db->metadata);}
foreach (['films,psalms'=>true,'lms'=>false,'lms-course'=>false] as $tags=>$admitted) {
    $db->metadata[]=['activity_id'=>1,'meta_key'=>'iarf_activity_tags','meta_value'=>$tags];
    $assert($admitted===!is_wp_error($source->snapshot(3,'en',7)),'Ordinary tags or LMS namespace misclassified');
    array_pop($db->metadata);
}
$db->rows[3]['secondary_item_id']=0;$assert(is_wp_error($source->snapshot(3,'en',7)),'Broken immediate parent admitted');$db->rows[3]['secondary_item_id']=2;
$locked=$source->with_locks([1,3,404],function()use($db,$assert){$assert(1===count($db->locks),'Requested roots not held through callback');return ['ok'=>true];});$assert(['ok'=>true]===$locked&&[]===$db->locks,'Missing ID prevented guarded callback or fence not released');
$assert(['ok'=>true]===$source->with_locks([],static fn()=>['ok'=>true]),'Empty journal guard refused');
$db->reads=0;$db->on_read=static function($db,$query){if(2===$db->reads)$db->rows[3]['item_id']=10;};$drift=$source->with_locks([3],static fn()=>['unsafe'=>true]);$assert(is_wp_error($drift)&&[]===$db->locks,'Topology change crossed fence');$db->on_read=null;
$db->rows=[];for($id=1;$id<=100;++$id)$db->rows[$id]=$row($id,'activity_update',0,0,'<p>Body</p>');$db->metadata=[];
foreach([20,100]as$count){$db->reads=0;$bulk=$source->snapshots(range(1,$count),'en',7);$assert(!is_wp_error($bulk)&&count($bulk)===$count&&2===$db->reads,'Bulk source reads not bounded at '.$count);}
$assert(0===$db->diagnostic_reads,'Normal bulk/fence reads queried native error diagnostics');
$failure_case=static function($diagnostic,array $options=[])use($row):array{
    $failed_db=new TranslationSourceDB();$failed_db->rows=[1=>$row(1,'activity_update',0,0,'<p>Public body</p>')];$failed_db->diagnostic_row=$diagnostic;
    $failed_db->diagnostic_error=array_key_exists('diagnostic_error',$options)?$options['diagnostic_error']:'';$failed_db->diagnostic_throws=$options['diagnostic_throws']??false;$failed_db->malformed_read=$options['malformed_read']??false;
    $failed_db->transaction_open=$options['borrowed']??false;
    $failed_db->on_read=static function($db,$query)use($options){if(($options['fail_at']??1)===$db->reads)$db->last_error=array_key_exists('read_error',$options)?$options['read_error']:'Native source read failed';};
    $failed_source=new IARF_Activity_Translation_Source($failed_db);$callback_called=false;
    if($options['fenced']??false)$result=$failed_source->with_locks([1],static function()use(&$callback_called){$callback_called=true;return ['unsafe'=>true];});
    else$result=$failed_source->snapshots_with_errors([1],'en',7,true);
    return [$result,$failed_db,$callback_called];
};
foreach([1020,'1020']as$code){[$conflict,$failed_db]=$failure_case(['Code'=>$code],['borrowed'=>true]);$assert(is_wp_error($conflict)&&'translation_source_read_conflict'===$conflict->get_error_code()&&['status'=>409,'retryable'=>true]===$conflict->get_error_data(),'Verified native1020 not retryable409');$assert(1===$failed_db->reads&&1===$failed_db->diagnostic_reads&&$failed_db->transaction_open,'Source conflict retried the read or cleared a borrowed transaction');}
[$metadata_conflict,$metadata_db]=$failure_case(['Code'=>1020],['fail_at'=>2]);$assert(is_wp_error($metadata_conflict)&&409===$metadata_conflict->get_error_data()['status']&&2===$metadata_db->reads&&1===$metadata_db->diagnostic_reads,'Metadata read1020 was retried or not classified');
foreach([1,2]as$fail_at){[$fenced,$fenced_db,$callback_called]=$failure_case(['Code'=>1020],['fenced'=>true,'fail_at'=>$fail_at]);$assert(is_wp_error($fenced)&&'translation_source_read_conflict'===$fenced->get_error_code()&&!$callback_called&&[]===$fenced_db->locks&&$fail_at===$fenced_db->reads,'Fence read1020 leaked a fence or entered callback');}
foreach([['Code'=>1213],['Code'=>1205],['Code'=>9999],['Code'=>'1020garbage'],['Code'=>1020.0],['Code'=>true],[],null,(object)['Code'=>1020]]as$diagnostic){[$unsafe,$unsafe_db]=$failure_case($diagnostic);$assert(is_wp_error($unsafe)&&'translation_database_unavailable'===$unsafe->get_error_code()&&503===$unsafe->get_error_data()['status']&&!($unsafe->get_error_data()['retryable']??false)&&1===$unsafe_db->reads,'Unverified native diagnostic admitted as retryable conflict');}
foreach([['diagnostic_error'=>'SHOW failed'],['diagnostic_error'=>null],['diagnostic_throws'=>true]]as$options){
    // An explicitly unknown diagnostic state must not be normalized into clean.
    [$unsafe,$unsafe_db]=$failure_case(['Code'=>1020],$options);
    $assert(is_wp_error($unsafe)&&503===$unsafe->get_error_data()['status']&&1===$unsafe_db->diagnostic_reads,'Failed SHOW ERRORS admitted a conflict');
}
[$unknown,$unknown_db]=$failure_case(['Code'=>1020],['read_error'=>null]);$assert(is_wp_error($unknown)&&503===$unknown->get_error_data()['status']&&0===$unknown_db->diagnostic_reads,'Unknown failed-read state used stale native diagnostics');
[$malformed,$malformed_db]=$failure_case(['Code'=>1020],['read_error'=>'','malformed_read'=>true]);$assert(is_wp_error($malformed)&&503===$malformed->get_error_data()['status']&&0===$malformed_db->diagnostic_reads,'Clean malformed result queried native diagnostics');
echo json_encode(['status'=>'passed','checks'=>$checks,'scope'=>'Bulk native source policy adapter, frozen bindings/context and actual thread-fence mechanics; no native DB/sanitizer claim'],JSON_THROW_ON_ERROR)."\n";
