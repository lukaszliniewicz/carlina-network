<?php
/** Real rename/grant functions with strict persistence faults; no native database or providers. */
declare(strict_types=1);
define('ABSPATH', dirname(__DIR__).'/');
function add_action($hook,$callback,$priority=10,$args=1){}
function sanitize_text_field($value){return trim(strip_tags((string)$value));}
function current_time($type){return '2026-10-06 12:00:00';}
function buddypress(){return (object)['activity'=>(object)['table_name'=>'wp_bp_activity','table_name_meta'=>'wp_bp_activity_meta']];}
/** The table's collation reads capitals and these accents as one title. */
function ra_same_title(string $a,string $b): bool {
 $key=static fn(string $t): string=>strtr(mb_strtolower($t,'UTF-8'),['é'=>'e','è'=>'e','á'=>'a','ó'=>'o','ö'=>'o','ü'=>'u']);
 return $key($a)===$key($b);
}
function ra_root(int $id,string $title,int $group=42): object { return (object)['id'=>$id,'item_id'=>$group,'type'=>'activity_update','title'=>$title]; }
final class RenameDB {
 public string $prefix='wp_';public string $last_error='';public array $rows=[];public array $roots=[];public array $events=[];public string $fault='';private int $reads=0;private int $next_id=100;private array $bound=[];private string $prepared='';
 public function prepare($sql,...$args){$this->bound=$args;$i=0;$this->prepared=preg_replace_callback('/%[ids]/',function($m)use($args,&$i){if(!array_key_exists($i,$args))throw new RuntimeException('Missing binding');$v=$args[$i++];return match($m[0]){'%i'=>'`'.$v.'`','%d'=>(string)(int)$v,default=>"'".str_replace("'","''",(string)$v)."'"};},$sql);if($i!==count($args))throw new RuntimeException('Extra binding');return $this->prepared;}
 public function get_results($sql){$this->events[]=['read',$sql];$this->reads++;
  if(($this->fault==='read_diagnostic'&&$this->reads===1)||($this->fault==='readback_diagnostic'&&$this->reads===2)){$this->last_error='private SQL error';return null;}
  if($this->fault==='read_throw'&&$this->reads===1)throw new RuntimeException('private SQL exception');
  $sql=preg_replace('/\s+/',' ',trim($sql));
  if(!preg_match("/^SELECT (?:id,user_id,granted_by,source_activity_id,status,topic_title|user_id,granted_by,source_activity_id,status|user_id) FROM `?wp_iarf_topic_access`? WHERE group_id ?= ?(\\d+) AND topic_title ?= ?'((?:[^']|'')*)'(?: AND user_id ?= ?(\\d+))?(?: FOR UPDATE)?$/",$sql,$m))throw new RuntimeException('Unknown read');
  $title=str_replace("''","'",$m[2]);return array_values(array_map(fn($r)=>clone$r,array_filter($this->rows,fn($r)=>(int)$r->group_id===(int)$m[1]&&ra_same_title($r->topic_title,$title)&&(!isset($m[3])||(int)$r->user_id===(int)$m[3]))));
 }
 public function get_var($sql){$this->events[]=['root',$sql];
  if($this->fault==='root_check_fault'){$this->last_error='private SQL error';return null;}
  $sql=preg_replace('/\s+/',' ',trim($sql));
  if(!preg_match("/^SELECT a\\.id FROM wp_bp_activity a JOIN wp_bp_activity_meta m ON a\\.id = m\\.activity_id WHERE a\\.component = 'groups' AND a\\.item_id = (\\d+) AND a\\.type != 'activity_comment' AND a\\.id != (\\d+) AND m\\.meta_key = 'iarf_topic_title' AND m\\.meta_value = '((?:[^']|'')*)' LIMIT 1$/",$sql,$m))throw new RuntimeException('Unknown root read');
  $title=str_replace("''","'",$m[3]);
  foreach($this->roots as$root)if((int)$root->item_id===(int)$m[1]&&(int)$root->id!==(int)$m[2]&&ra_same_title($root->title,$title))return(string)$root->id;
  return null;
 }
 public function query($sql){
  if($sql!==$this->prepared)throw new RuntimeException('Unknown write');
  if(preg_match("/^UPDATE `wp_iarf_topic_access` SET topic_title='((?:[^']|'')*)' WHERE group_id=(\\d+) AND topic_title='((?:[^']|'')*)'$/",$sql,$m)){
   $this->events[]=['update',$sql];if($this->fault==='respell_false')return false;if($this->fault==='respell_noapply_zero')return 0;
   $new=str_replace("''","'",$m[1]);$group=(int)$m[2];$old=str_replace("''","'",$m[3]);$changed=0;
   foreach($this->rows as$r)if((int)$r->group_id===$group&&ra_same_title($r->topic_title,$old)){$r->topic_title=$new;$changed++;}
   return $changed;
  }
  if(preg_match("/^DELETE FROM `wp_iarf_topic_access` WHERE group_id=(\\d+) AND id IN \\(([0-9,]+)\\)$/",$sql,$m)){
   $this->events[]=['delete',$sql];if($this->fault==='delete_false')return false;if($this->fault==='delete_noapply_zero')return 0;
   $ids=array_map('intval',explode(',',$m[2]));$before=count($this->rows);
   $this->rows=array_values(array_filter($this->rows,fn($r)=>(int)$r->group_id!==(int)$m[1]||!in_array((int)$r->id,$ids,true)));
   return $before-count($this->rows);
  }
  $this->events[]=['copy',$sql];if(!str_starts_with(ltrim($sql),'INSERT INTO wp_iarf_topic_access'))throw new RuntimeException('Unknown write');
  if($this->fault==='copy_false')return false;if($this->fault==='copy_throw')throw new RuntimeException('private SQL exception');if($this->fault==='copy_noapply_success')return 1;
  [$group,$title,$user,$by,$source]=$this->bound;$existing=null;foreach($this->rows as$r)if((int)$r->group_id===(int)$group&&ra_same_title($r->topic_title,$title)&&(int)$r->user_id===(int)$user)$existing=$r;
  if($existing){$existing->status='active';$existing->granted_by=$by;if((int)$source>0)$existing->source_activity_id=$source;}
  else$this->rows[]=(object)['id'=>$this->next_id++,'group_id'=>$group,'topic_title'=>$title,'user_id'=>$user,'granted_by'=>$by,'source_activity_id'=>$source,'status'=>'active'];
  if($this->fault==='copy_diagnostic')$this->last_error='private SQL diagnostic';return $existing?0:1;
 }
}
$source=getenv('IARF_TOPIC_ACCESS_RENAME_TEST_SOURCE')?:dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/topic-access-core.php';require$source;
$case='all';foreach(array_slice($argv,1)as$arg)if(str_starts_with($arg,'--case='))$case=substr($arg,7);
$checks=0;$results=[];$failures=[];
function ra_check($ok,$label){global$checks;$checks++;if(!$ok)throw new RuntimeException($label);}
$names=['healthy','bulk','read_diagnostic','read_throw','copy_false','copy_throw','copy_diagnostic','copy_noapply_success','readback_diagnostic','delete_false','delete_noapply_zero','empty_destination','unchanged','capitals','respell_false','respell_noapply_zero','kept_by_other_root','clear_kept_by_other_root','taken_destination','taken_by_grants','root_check_fault'];
foreach($names as$name){if($case!=='all'&&$name!==$case)continue;
 $wpdb=new RenameDB();$wpdb->rows=[(object)['id'=>1,'group_id'=>42,'topic_title'=>'Old','user_id'=>8,'granted_by'=>7,'source_activity_id'=>91,'status'=>'active'],(object)['id'=>2,'group_id'=>42,'topic_title'=>'Old','user_id'=>9,'granted_by'=>7,'source_activity_id'=>0,'status'=>'revoked']];
 if($name==='bulk'){$wpdb->rows=[];for($i=0;$i<50;$i++)$wpdb->rows[]=(object)['id'=>1+$i,'group_id'=>42,'topic_title'=>'Old','user_id'=>8+$i,'granted_by'=>7,'source_activity_id'=>91+$i,'status'=>'active'];}
 if($name==='taken_by_grants')$wpdb->rows[]=(object)['id'=>3,'group_id'=>42,'topic_title'=>'New','user_id'=>10,'granted_by'=>7,'source_activity_id'=>0,'status'=>'active'];
 $renamed=ra_root(5,'New');
 $wpdb->roots=match($name){'empty_destination'=>[],'clear_kept_by_other_root'=>[ra_root(6,'Old')],'kept_by_other_root'=>[$renamed,ra_root(6,'Old')],'taken_destination'=>[$renamed,ra_root(7,'New')],default=>[$renamed]};
 $wpdb->fault=$name;
 $destination=match($name){'empty_destination','clear_kept_by_other_root'=>'','unchanged'=>'Old','capitals','respell_false','respell_noapply_zero'=>'old',default=>'New'};

 try{$result=iarf_topic_access_rename_topic(42,'Old',$destination,5);
  $old=array_values(array_filter($wpdb->rows,fn($r)=>$r->topic_title==='Old'));$new=array_values(array_filter($wpdb->rows,fn($r)=>$r->topic_title==='New'));
  if($name==='capitals'){ra_check($result===true,'Capitals rename succeeds');ra_check(array_map(fn($r)=>[(int)$r->id,(int)$r->user_id,$r->status,$r->topic_title],$wpdb->rows)===[[1,8,'active','old'],[2,9,'revoked','old']],'Capitals rename keeps each grant row and takes the new spelling');ra_check(!array_filter($wpdb->events,fn($e)=>in_array($e[0],['copy','delete'],true)),'Capitals rename copies and removes nothing');}
  elseif(in_array($name,['kept_by_other_root','clear_kept_by_other_root'],true)){ra_check($result===true,$name.' success');ra_check(array_map(fn($r)=>[(int)$r->id,$r->topic_title,$r->status],$wpdb->rows)===[[1,'Old','active'],[2,'Old','revoked']],$name.' leaves the grants with the other post on the old title');ra_check(!array_filter($wpdb->events,fn($e)=>in_array($e[0],['copy','delete'],true)),$name.' copies and removes nothing');}
  elseif($name==='taken_destination'){ra_check($result===true,$name.' success');ra_check($wpdb->rows===[],'Old grants are removed and none reaches the taken title');}
  elseif($name==='taken_by_grants'){ra_check($result===true,$name.' success');ra_check(array_map(fn($r)=>[(int)$r->id,$r->topic_title,(int)$r->user_id],$wpdb->rows)===[[3,'New',10]],'Old grants are removed and the taken title keeps only its own grant');ra_check(!array_filter($wpdb->events,fn($e)=>$e[0]==='copy'),'Old grants were copied to a taken title');}
  elseif(in_array($name,['healthy','bulk','empty_destination','unchanged'],true)){ra_check($result===true,$name.' success');if($name==='unchanged')ra_check(count($old)===2&&count($wpdb->events)===0,'No-op preserves rows');elseif($name==='empty_destination')ra_check($old===[]&&$new===[],'Empty destination deletes verified old grants');else{ra_check($old===[]&&count($new)===($name==='bulk'?50:1)&&$new[0]->status==='active','Healthy active copy and old removal');ra_check((int)$new[0]->source_activity_id===91&&(int)$new[0]->granted_by===7,'Grant source/actor preserved');if($name==='bulk')foreach($new as$r)ra_check((int)$r->source_activity_id===(int)$r->user_id+83&&(int)$r->granted_by===7&&$r->status==='active','Bulk identity preserved');}}
  else{ra_check($result===false,$name.' failure reported');ra_check(count($old)===2,$name.' old grants retained');if(!str_starts_with($name,'delete_'))ra_check(!array_filter($wpdb->events,fn($e)=>$e[0]==='delete'),$name.' destructive delete skipped');if($name==='root_check_fault')ra_check(!array_filter($wpdb->events,fn($e)=>in_array($e[0],['copy','delete'],true)),'A failed root check still moved grants');}
  $results[$name]=['result'=>$result,'old_rows'=>count($old),'new_rows'=>count($new),'reads'=>count(array_filter($wpdb->events,fn($e)=>$e[0]==='read')),'roots'=>count(array_filter($wpdb->events,fn($e)=>$e[0]==='root')),'copies'=>count(array_filter($wpdb->events,fn($e)=>$e[0]==='copy')),'updates'=>count(array_filter($wpdb->events,fn($e)=>$e[0]==='update')),'deletes'=>count(array_filter($wpdb->events,fn($e)=>$e[0]==='delete'))];
 }catch(Throwable$e){$failures[$name]=$e->getMessage();}
}
echo json_encode(['fixture'=>'topic_access_rename','assertions'=>$checks,'cases'=>$results,'failures'=>$failures],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";exit($failures?1:0);
