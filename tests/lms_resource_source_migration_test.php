<?php
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');
function sanitize_key($v) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)$v)); }
function sanitize_text_field($v) { return trim((string)$v); }
function esc_url_raw($v) { return (string)$v; }
function wp_json_encode($v, $flags=0) { return json_encode($v,$flags); }
function current_time($type='mysql') { return '2026-09-14 14:00:00'; }
class WP_Error { public function __construct(public $code, public $message='', public $data=[]) {} public function get_error_code(){return $this->code;} }
function is_wp_error($v) { return $v instanceof WP_Error; }
class WP_CLI { public static function add_command(...$args) {} }
class Free_Library_Media_Service {
    public static int $playback_checks=0;
    public function validate_version_playback($version) { self::$playback_checks++; return true; }
}
class ResourceMigrationDB {
    public string $prefix='wp_';
    public string $last_error='';
    public int $insert_id=1000;
    public array $inserted=[];
    public function prepare($query,...$args) {
        foreach ($args as $a) $query=preg_replace_callback('/%[ds]/',fn($m)=>$m[0]==='%d'?(string)(int)$a:"'".addslashes((string)$a)."'",$query,1);
        return $query;
    }
    public function get_row($query,$mode=null) {
        if (str_contains($query,'free_library_items WHERE slug=')) return ['id'=>707,'lms_mode'=>1,'extra_data'=>'{"lms_media_source_container":true,"lms_course_id":63}','status'=>'draft','is_unlisted'=>1,'visibility'=>'private'];
        if (str_contains($query,'WHERE id=')) return $this->inserted[$this->insert_id]??null;
        return null;
    }
    public function insert($table,$data) { $this->insert_id++;$this->inserted[$this->insert_id]=['id'=>$this->insert_id]+$data;return 1; }
}
$GLOBALS['wpdb']=new ResourceMigrationDB();
$base=dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/lms/';
require_once $base.'class-lms-migration-command.php';
require_once $base.'services/class-publication-service.php';
function check($ok,$message) { if(!$ok) throw new RuntimeException($message); }
$blocked=[
 'https://example.org/wp-json/iarf-lms/v1/courses/63/attachments/118/download?_wpnonce=old',
 'https://other-origin.test/subdir/wp-json/iarf-lms/v1/courses/63/syllabus/121/download/media',
 'https://example.org/wp-json/free-library/v1/downloads/version/898?inline=1',
 'https://example.org/?rest_route=%2Ffree-library%2Fv1%2Fdownloads%2Fitem%2F651',
];
foreach($blocked as $url) check(IARF_LMS_Media_Source_URL_Policy::is_delivery_url($url),'Delivery URL not recognized');
foreach(['https://example.org/file.pdf?token=ordinary','https://example.org/library/item/example/','https://example.org/network/courses/example/',''] as $url) check(!IARF_LMS_Media_Source_URL_Policy::is_delivery_url($url),'Ordinary URL was rejected');
$migration=new IARF_LMS_Migration_Command();
$ensure=new ReflectionMethod($migration,'ensure_library_version');
$run=function($entity,$filename,$mime,$provider='google_drive',$url='drive-file')use($ensure,$migration){
 $result=['library_versions_created'=>0];
 $descriptor=['provider'=>$provider,'provider_ref'=>$url,'source_url'=>$url,'original_filename'=>$filename,'is_encrypted'=>1];
 $audit=['checked'=>true,'valid'=>['drive-file'],'metadata'=>['drive-file'=>['mime_type'=>$mime]]];
 $args=[63,$entity,110,'main','en','original',$descriptor,null,$audit,&$result];
 return $ensure->invokeArgs($migration,$args);
};
foreach([['resource.pdf','application/pdf'],['slides.pptx','application/vnd.openxmlformats-officedocument.presentationml.presentation']] as [$name,$mime]) {
 $v=$run('attachment',$name,$mime);
 check(!is_wp_error($v),'Document migration rejected a valid Drive attachment');
 check($v['source_type']==='google_drive'&&$v['is_encrypted']===1&&$v['file_type']===$mime,'Document type/encryption was lost');
}
check(Free_Library_Media_Service::$playback_checks===0,'Attachments must not run video playback validation');
$v=$run('syllabus','not-a-video.pdf','application/pdf');check(is_wp_error($v)&&$v->code==='drive_source_not_video','Syllabus video validation was weakened');
$v=$run('syllabus','recording.mp4','video/mp4');check(!is_wp_error($v)&&Free_Library_Media_Service::$playback_checks===1,'Playable video validation no longer runs');
$before=count($GLOBALS['wpdb']->inserted);
foreach($blocked as $url){$v=$run('attachment','slides.pptx','','url',$url);check(is_wp_error($v)&&$v->code==='derived_media_delivery_url','Migration accepted a circular source');}
check(count($GLOBALS['wpdb']->inserted)===$before,'Rejected URLs created Library versions');
$infer=new ReflectionMethod($migration,'infer_file_type');
check($infer->invoke($migration,'main','slides.pptx','','','attachment')==='pptx','Attachment fallback type incorrectly inferred as video');
$verified=new ReflectionMethod($migration,'version_provider_is_verified');
check(!$verified->invoke($migration,['source_type'=>'url','source_value'=>$blocked[0]],[]),'Provider audit accepted a circular source');
$pub=(new ReflectionClass(IARF_LMS_Publication_Service::class))->newInstanceWithoutConstructor();
$validate=new ReflectionMethod($pub,'validate_durable_media_sources');
$tracks=[['entity_type'=>'attachment','entity_id'=>118,'readiness_status'=>'ready','sources'=>[['library_version_id'=>898,'provider'=>'url','source_url'=>$blocked[0],'readiness_status'=>'ready']]]];
$v=$validate->invoke($pub,$tracks,[898=>['source_type'=>'url','source_value'=>$blocked[0]]]);
check(is_wp_error($v)&&$v->code==='derived_media_delivery_url','Publication accepted a circular source');
check($validate->invoke($pub,$tracks,[898=>['source_type'=>'google_drive','source_value'=>'drive-file']])===true,'Request-time player URL was confused with canonical source');
echo "LMS resource source migration regression tests passed.\n";
