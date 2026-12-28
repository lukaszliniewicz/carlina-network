<?php
/** Request-only reader links: exact published version, one query, no permission shortcuts. */
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
$GLOBALS['catalogue_url'] = 'https://example.test/library/';
function free_library_get_catalogue_url() { return $GLOBALS['catalogue_url']; }
function get_current_user_id() { return 0; }
function rest_url( $path = '' ) { return 'https://network.example.test/wp-json/' . ltrim( (string) $path, '/' ); }
function esc_url_raw( $url ) { return (string) $url; }
class WP_Error {
    private $code; private $message; private $data;
    public function __construct( $code = '', $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
    public function add_data( $data ) { $this->data = $data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
class ResourceReaderDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $reads = 0;
    public array $rows = [];
    public array $args = [];
    public function prepare($sql,$args) { $this->args=$args; return $sql; }
    public function get_results($sql) {
        $this->reads++;
        foreach (["i.status = 'publish'", "v.readiness_status = 'ready'", "v.source_type IN ('google_drive','local_file','media_library_id')"] as $guard) {
            if (!str_contains($sql,$guard)) throw new RuntimeException('Reader publication/source guard missing');
        }
        return $this->rows;
    }
}
require_once dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/lms/services/class-resource-reader-service.php';
function check_reader($ok,$message) { if(!$ok) throw new RuntimeException($message); }
$wpdb=new ResourceReaderDB();
$version=fn($id,$item,$source,$type,$name)=>(object)['id'=>$id,'item_id'=>$item,'source_version_id'=>$source,'source_type'=>'google_drive','file_type'=>$type,'original_filename'=>$name];
$wpdb->rows=[
    $version(962,651,898,'pptx','slides.pptx'),
    $version(963,652,899,'application/pdf','source.pdf'),
    $version(964,653,900,'application/epub+zip','source.epub'),
    $version(990,655,899,'pdf','same-source-wrong-item.pdf'),
];
$material                  = fn( $item )=> (object) array(
	'id'              => $item,
	'library_item_id' => $item,
	'download_url'    => 'https://example.test/wp-json/iarf-lms/v1/courses/63/attachments/' . $item . '/download',
);
$availability_course=(object)[
    'id'=>63,
    'media_tracks'=>[
        ['entity_type'=>'attachment','entity_id'=>651,'role'=>'main','readiness_status'=>'ready','is_default'=>true,'sources'=>[['library_version_id'=>898,'readiness_status'=>'ready','is_default'=>true]]],
        ['entity_type'=>'attachment','entity_id'=>652,'role'=>'main','readiness_status'=>'failed','is_default'=>true,'sources'=>[['library_version_id'=>899,'readiness_status'=>'ready','is_default'=>true]]],
        ['entity_type'=>'attachment','entity_id'=>653,'role'=>'main','readiness_status'=>'ready','is_default'=>false,'sources'=>[['library_version_id'=>900,'readiness_status'=>'ready','is_default'=>false]]],
    ],
    'course_materials'=>[(object)['id'=>651,'library_item_id'=>651,'file_version_id'=>0,'gdrive_file_id'=>'','url'=>'','download_url'=>'https://example.test/wp-json/iarf-lms/v1/courses/63/attachments/651/download','download_available'=>false,'title'=>'Course PDF','description'=>'Course description']],
    'syllabus'=>[[
        'attachments'=>[(object)['id'=>652,'library_item_id'=>652,'file_version_id'=>0,'gdrive_file_id'=>'','url'=>rest_url('iarf-lms/v1/courses/63/attachments/652/download').'?_wpnonce=old','download_url'=>'https://example.test/wp-json/iarf-lms/v1/courses/63/attachments/652/download','download_available'=>true,'title'=>'Failed PDF','description'=>'Failed description']],
        'occurrences'=>[['attachments'=>[['id'=>653,'library_item_id'=>0,'file_version_id'=>0,'gdrive_file_id'=>'','url'=>'','download_available'=>false,'title'=>'Occurrence PDF','description'=>'Occurrence description']]]],
    ]],
];
$reads_before_availability=$wpdb->reads;
IARF_LMS_Resource_Reader_Service::annotate_download_sources($availability_course);
check_reader($availability_course->course_materials[0]->download_available===true,'Ready canonical working source was not exposed as available');
check_reader($availability_course->syllabus[0]['attachments'][0]->download_available===false,'Stale availability survived a failed main track and derived URL');
check_reader($availability_course->syllabus[0]['occurrences'][0]['attachments'][0]['download_available']===true,'Snapshot-like array tracks or nested occurrence attachments were not annotated');
check_reader($wpdb->reads===$reads_before_availability,'Availability annotation performed a database read');
check_reader($availability_course->course_materials[0]->title==='Course PDF'&&$availability_course->course_materials[0]->description==='Course description'&&$availability_course->course_materials[0]->id===651&&$availability_course->course_materials[0]->library_item_id===651,'Availability annotation changed material metadata or identifiers');
check_reader($availability_course->course_materials[0]->download_url==='https://example.test/wp-json/iarf-lms/v1/courses/63/attachments/651/download'&&!property_exists($availability_course->course_materials[0],'library_version_id'),'Availability annotation changed the projected URL or exposed a raw source ID');
$course                                      = (object) array(
	'capabilities'     => array( 'can_view_content' => true ),
	'media_tracks'     => $availability_course->media_tracks,
	'course_materials' => array( $material( 651 ), $material( 652 ) ),
	'syllabus'         => array(
		(object) array(
			'attachments' => array( $material( 653 ) ),
			'occurrences' => array( array( 'attachments' => array( (array) $material( 652 ) ) ) ),
		),
	),
);
$course->media_tracks[1]['readiness_status'] = 'ready';
IARF_LMS_Resource_Reader_Service::enrich_course($course);
check_reader($wpdb->reads===1,'Reader performed per-material queries');
check_reader($wpdb->args===[651,652,653],'Reader did not deduplicate item IDs');
check_reader(!isset($course->course_materials[0]->reader_url),'PowerPoint offered as readable');
check_reader($course->course_materials[1]->reader_url==='https://example.test/library/reader/963','PDF did not resolve the exact published copy');
check_reader($course->course_materials[1]->reader_format==='pdf','PDF format missing');
check_reader($course->syllabus[0]->attachments[0]->reader_format==='epub','EPUB unavailable');
check_reader($course->syllabus[0]->occurrences[0]['attachments'][0]['reader_format']==='pdf','Occurrence or array shape not handled');
check_reader(!str_contains($course->course_materials[1]->reader_url,'nonce'),'Reader link contains credentials');
check_reader( ! isset( $course->course_materials[1]->file_version_id ) && 899 === $course->media_tracks[1]['sources'][0]['library_version_id'], 'Reader changed canonical source or added a flat DTO pin' );
$course->course_materials[1]->file_version_id=9999;
IARF_LMS_Resource_Reader_Service::enrich_course($course);
check_reader( isset( $course->course_materials[1]->reader_url ), 'Obsolete mirror changed the canonical reader' );
$course->media_tracks[1]['sources'][0]['library_version_id'] = 9999;
IARF_LMS_Resource_Reader_Service::enrich_course( $course );
check_reader( ! isset( $course->course_materials[1]->reader_url ), 'Unpublished canonical replacement retained stale reader URL' );
$wpdb->rows[]=$version(966,653,900,'epub','duplicate.epub');
IARF_LMS_Resource_Reader_Service::enrich_course($course);
check_reader(!isset($course->syllabus[0]->attachments[0]->reader_url),'Ambiguous published versions were guessed');
$course->course_materials                                    = array( $material( 652 ) );
$course->media_tracks[1]['sources'][0]['library_version_id'] = 963;
IARF_LMS_Resource_Reader_Service::enrich_course($course);
check_reader($course->course_materials[0]->reader_url==='https://example.test/library/reader/963','Linked exact version not supported');
foreach ( array(
	array(),
	array(
		array(
			'entity_type'      => 'attachment',
			'entity_id'        => 652,
			'role'             => 'subtitle',
			'readiness_status' => 'ready',
			'sources'          => array(
				array(
					'library_version_id' => 963,
					'readiness_status'   => 'ready',
				),
			),
		),
	),
) as $tracks ) {
	$course->media_tracks = $tracks;
	$reads                = $wpdb->reads;
	IARF_LMS_Resource_Reader_Service::enrich_course( $course );
	IARF_LMS_Resource_Reader_Service::annotate_download_sources( $course );
	check_reader( ! isset( $course->course_materials[0]->reader_url ) && ! $course->course_materials[0]->download_available && $wpdb->reads === $reads, 'Missing canonical main was restored by obsolete mirrors or queried Library versions' );
}
$course->capabilities['can_view_content']=false;$reads=$wpdb->reads;
IARF_LMS_Resource_Reader_Service::enrich_course($course);
check_reader(!isset($course->course_materials[0]->reader_url)&&$wpdb->reads===$reads,'Unauthorized viewer received reader links or queries');
$course->capabilities=['can_view_content'=>true,'can_translate'=>true];
IARF_LMS_Resource_Reader_Service::enrich_course($course);
check_reader($wpdb->reads===$reads,'Translator provider redaction contract changed');
$course->capabilities=['can_view_content'=>true];$GLOBALS['catalogue_url']='';
IARF_LMS_Resource_Reader_Service::enrich_course($course);
check_reader($wpdb->reads===$reads,'Missing Library installation should fall back to download');
echo "LMS resource reader projection tests passed.\n";
