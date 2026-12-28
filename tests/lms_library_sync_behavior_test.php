<?php
/** Retained root-author sync and item GET with inert REST and SQL-aware rollback controls. */
declare(strict_types=1);
define('IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true);
require __DIR__ . '/lms_course_lifecycle_transaction_test.php';
function sanitize_key($v): string { return strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$v)); }
/**
 * Sanitize a test string using the behavior covered by this fixture.
 *
 * @param mixed $value Value to sanitize.
 * @return string Sanitized value.
 */
function sanitize_text_field( $value ): string {
	$value = preg_replace( '/<[^>]*>/', '', (string) $value );
	return trim( $value );
}
function wp_json_encode($v) { return json_encode($v); }
function free_library_bump_public_cache_version(): void {
    if (!empty($GLOBALS['wpdb']->options['cache_throw'])) throw new RuntimeException('Private fixture cache diagnostic.');
    $GLOBALS['cache_bumps']++;
}
class Free_Library_Database {
    public static function instance() { return new self(); }
    public function ensure_author_role_index(): void {
        $GLOBALS['index_calls']++;
        if (!empty($GLOBALS['wpdb']->options['index_throw'])) throw new RuntimeException('Private fixture index diagnostic.');
    }
}
class IARF_LMS_Contributor_Service {
    public function required_course_library_relationship_payload($id): array {
        if (!empty($GLOBALS['wpdb']->options['roster_fail'])) throw new RuntimeException('Private fixture roster diagnostic.');
        return $this->payload();
    }
	/**
	 * Return the roster configured for the current fixture.
	 *
	 * @return array The fixture roster.
	 */
	private function payload(): array {
		return $GLOBALS['wpdb']->options['roster'] ?? array(
			array(
				'author_id'    => 2,
				'role'         => 'speaker',
				'display_name' => 'Guest label',
			),
		);
	}
}
class WP_REST_Request {
    public array $body=[];
    public function __construct(public string $method, public string $route) {}
    public function set_param($k,$v): void {}
}
class Sync_Test_Response {
    public function __construct(private int $status, private $data) {}
    public function is_error(): bool { return $this->status>=400; }
    public function get_status(): int { return $this->status; }
    public function get_data() { return $this->data; }
}
function rest_do_request($r) {
    $GLOBALS['rest_calls'][]=['method'=>$r->method,'route'=>$r->route,'body'=>$r->body];
    if ($r->method==='GET') {
        if (!empty($GLOBALS['wpdb']->options['get_throw'])) throw new RuntimeException('Private fixture transport diagnostic.');
        $status=$GLOBALS['wpdb']->options['get_status']??200;
        return new Sync_Test_Response($status, (array_key_exists('remote', $GLOBALS['wpdb']->options) ? $GLOBALS['wpdb']->options['remote'] : ['id'=>44, 'item_title'=>'Canonical Library title','structure'=>[], 'auxiliary'=>[]]));
    }
    throw new RuntimeException('Unexpected REST method.');
}
class Library_Sync_Test_DB extends IARF_Course_Lifecycle_Transaction_Test_DB {
    public array $course;
    public array $relations=[['item_id'=>44,'author_id'=>1,'author_role'=>'author','display_name'=>null]];
	/**
	 * Canonical author names keyed by author ID.
	 *
	 * @var array<int, string>
	 */
	public array $authors = array(
		1 => 'Old Author',
		2 => 'New Author',
	);
	/**
	 * The next simulated auto-increment ID for a relationship row.
	 *
	 * @var int
	 */
	public int $next_relation_id = 2;
    public string $item_author='Old Author';
    public array $writes=[];
    public array $unknown=[];
    private ?array $snapshot=null;
	/**
	 * Configure this database fixture.
	 *
	 * @param array $options Fixture options.
	 */
	public function __construct( array $options = array() ) {
		parent::__construct( $options );
		foreach ( array( 'free_library_items', 'free_library_authors', 'free_library_item_author_relationships' ) as $suffix ) {
			$this->engines[ 'wp_' . $suffix ] = 'InnoDB';
		}
		$this->authors = $this->authors + ( $options['author_names'] ?? array() );
		$this->course  = array_merge(
			array(
				'id'                 => 40,
				'library_item_id'    => 44,
				'library_sync_mode'  => 'linked',
				'library_sync_error' => 'Old error',
				'type'               => 'self-paced',
				'status'             => 'draft',
				'title'              => 'LMS copy',
				'description'        => 'LMS description',
				'show_in_library'    => 1,
				'image_url'          => '',
				'bp_group_id'        => 0,
			),
			$options['course'] ?? array()
		);
	}
    private function unsupported($query): never { $this->unknown[]=$query; throw new RuntimeException('Unsupported SQL in sync fixture.'); }
    public function get_row(string $q,$output=null) {
        if ($q==='SHOW ERRORS LIMIT 1') return parent::get_row($q,$output);
        $this->consume($q); $this->calls[]=['kind'=>'get_row','sql'=>$q]; $this->last_error='';
        if (!preg_match('/^SELECT (?:\*|id, library_item_id(?:, library_sync_mode)?) FROM wp_iarf_lms_courses WHERE id = 40$/',$q)) $this->unsupported($q);
        if (!empty($this->options['course_read_fail'])) { $this->last_error='Private fixture SQL SELECT host diagnostic.'; return null; }
        return !empty($this->options['course_missing'])?null:(object)$this->course;
    }
	/**
	 * Return a fixture scalar for the prepared query.
	 *
	 * @param string $query Prepared SQL.
	 * @return mixed Fixture scalar result.
	 */
	public function get_var( string $query ) {
		if ( 'SELECT @@session.autocommit' === $query ) {
			return parent::get_var( $query );
		}
		$this->calls[]    = array(
			'kind' => 'get_var',
			'sql'  => $query,
		);
		$this->last_error = '';
		$this->consume( $query );
		$query = preg_replace( '/`(wp_[a-z_]+)`/', '$1', $query );
		if ( preg_match( '/^SELECT id FROM wp_free_library_items WHERE id = 44(?: FOR UPDATE)?$/', $query ) ) {
			return ! empty( $this->options['item_missing'] ) ? null : '44';
		}
		if ( preg_match( '/^SELECT id FROM wp_free_library_authors WHERE id = (\d+)(?: LOCK IN SHARE MODE)?$/', $query, $matches ) ) {
			return ! empty( $this->options['author_missing'] ) && 2 === (int) $matches[1] ? null : $matches[1];
		}
		$this->unsupported( $query );
	}
	/**
	 * Return rows for schema inspection or the author-credit projection.
	 *
	 * @param string $query Prepared SQL.
	 * @param mixed  $output Requested row format.
	 * @return mixed Fixture rows or malformed configured result.
	 */
	public function get_results( string $query, $output = null ) {
		if ( str_contains( $query, 'information_schema.TABLES' ) ) {
			return parent::get_results( $query, $output );
		}
		$prepared         = $this->consume( $query );
		$this->calls[]    = array(
			'kind' => 'get_results',
			'sql'  => $query,
		);
		$this->last_error = '';
		$template         = 'SELECT a.name, r.display_name FROM %i a INNER JOIN %i r ON r.author_id = a.id WHERE r.item_id = %d ORDER BY r.sort_order ASC, r.id ASC';
		$expected         = 'SELECT a.name, r.display_name FROM `wp_free_library_authors` a INNER JOIN `wp_free_library_item_author_relationships` r ON r.author_id = a.id WHERE r.item_id = 44 ORDER BY r.sort_order ASC, r.id ASC';
		if (
			$prepared['sql'] !== $template
			|| $expected !== $query
			|| array( 'wp_free_library_authors', 'wp_free_library_item_author_relationships', 44 ) !== $prepared['bindings']
		) {
			$this->unsupported( $query );
		}
		if ( ! empty( $this->options['names_fail'] ) ) {
			$this->last_error = 'Private fixture SQL SELECT host diagnostic.';
			return array();
		}
		if ( ! empty( $this->options['names_malformed'] ) ) {
			return array( false );
		}
		if ( array_key_exists( 'joined_rows', $this->options ) ) {
			return $this->options['joined_rows'];
		}
		if ( ! empty( $this->options['joined_error'] ) ) {
			$this->last_error = 'Private fixture SQL SELECT host diagnostic.';
		}
		$relations = $this->relations;
		usort(
			$relations,
			static function ( $left, $right ) {
				$sort_order = ( (int) ( $left['sort_order'] ?? 0 ) ) <=> ( (int) ( $right['sort_order'] ?? 0 ) );
				return 0 !== $sort_order ? $sort_order : ( (int) ( $left['id'] ?? 0 ) <=> (int) ( $right['id'] ?? 0 ) );
			}
		);
		return array_map(
			function ( $relation ) {
				return (object) array(
					'name'         => $this->authors[ $relation['author_id'] ] ?? '',
					'display_name' => $relation['display_name'] ?? null,
				);
			},
			$relations
		);
	}
    public function get_col(string $q) {
        $this->consume($q); $this->calls[]=['kind'=>'get_col','sql'=>$q]; $this->last_error='';
        $q=preg_replace('/`(wp_[a-z_]+)`/', '$1', $q);
        if (!str_starts_with($q,'SELECT a.name FROM wp_free_library_authors a INNER JOIN wp_free_library_item_author_relationships r ')) $this->unsupported($q);
        if (!empty($this->options['names_fail'])) { $this->last_error='Private fixture SQL SELECT host diagnostic.'; return []; }
        if (!empty($this->options['names_malformed'])) return [false];
        return $this->relations?['New Author']:[];
    }
    public function query(string $q) {
        // Model legacy ordinary closure with completion_type=0; keep original query in trace.
        $original=$q;
        if ($q==='COMMIT') $q='COMMIT AND NO CHAIN NO RELEASE';
        if ($q==='ROLLBACK') $q='ROLLBACK AND NO CHAIN NO RELEASE';
        $was=$this->transaction_open;
        $result=parent::query($q);
        if ($original!==$q) $this->calls[count($this->calls)-1]['sql']=$original;
        if ($q==='START TRANSACTION' && !$was && $this->transaction_open) $this->snapshot=[$this->relations,$this->item_author];
        if ($q==='ROLLBACK AND NO CHAIN NO RELEASE' && !$this->transaction_open && $this->snapshot!==null) { [$this->relations,$this->item_author]=$this->snapshot; $this->snapshot=null; }
        if ($q==='COMMIT AND NO CHAIN NO RELEASE' && !$this->transaction_open) $this->snapshot=null;
        return $result;
    }
    public function delete($table,$where,$format=null) {
        $this->writes[]=['delete',$table,$where]; $this->last_error='';
        if ($table!=='wp_free_library_item_author_relationships') $this->unsupported($table);
        if (!empty($this->options['delete_fail'])) return false;
        $count=count($this->relations); $this->relations=[];
        if (!empty($this->options['delete_diagnostic'])) $this->last_error='Private fixture DELETE host diagnostic.';
        return $count;
    }
	/**
	 * Insert a fixture relationship row.
	 *
	 * @param string     $table  Table name.
	 * @param array      $data   Inserted values.
	 * @param array|null $format Insert formats.
	 * @return int|false Insert count or failure.
	 * @throws RuntimeException When an unsupported table is requested.
	 */
	public function insert( $table, $data, $format = null ) {
		$this->writes[]   = array( 'insert', $table, $data );
		$this->last_error = '';
		if ( 'wp_free_library_item_author_relationships' !== $table ) {
			$this->unsupported( $table );
		}
		if ( ! empty( $this->options['insert_throw'] ) ) {
			throw new RuntimeException( 'Private fixture insert diagnostic.' );
		}
		if ( ! empty( $this->options['insert_fail'] ) ) {
			return false;
		}
		$this->relations[] = array_merge(
			$data,
			array( 'id' => $this->next_relation_id++ )
		);
		if ( ! empty( $this->options['insert_diagnostic'] ) ) {
			$this->last_error = 'Private fixture INSERT host diagnostic.';
		}
		return 1;
	}
    public function update($table,$data,$where,$formats=null,$whereFormats=null) {
        $this->writes[]=['update',$table,$data,$where]; $this->last_error='';
        if ($table!=='wp_free_library_items') $this->unsupported($table);
        if (!empty($this->options['projection_fail'])) return false;
        $changed=$this->item_author!==$data['item_author']; $this->item_author=$data['item_author'];
        if (!empty($this->options['projection_diagnostic'])) $this->last_error='Private fixture UPDATE host diagnostic.';
        return $changed?1:0;
    }
}
$source=getenv('IARF_LIBRARY_SYNC_SOURCE')?:dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/lms/services/class-library-sync-service.php';
require $source;
$failed=[];$checks=0;$records=[];
function sync_check($v,$label): void { global $failed,$checks; $checks++; if (!$v) $failed[]=$label; }
function run_sync_case(string $name,array $options,string $method,callable $check): void {
    global $records;
    $GLOBALS['wpdb']=$db=new Library_Sync_Test_DB($options);
    $GLOBALS['rest_calls']=[]; $GLOBALS['remote_writes']=0; $GLOBALS['cache_bumps']=0; $GLOBALS['index_calls']=0;
    $before=[$db->relations,$db->item_author];
    try { $result=(new IARF_LMS_Library_Sync_Service())->$method(40); } catch (Throwable $e) { $result=$e; }
    $check($result,$db,$before);
    sync_check($db->unknown===[],$name.': no unknown fixture SQL');
    $records[$name]=['error'=>is_wp_error($result)?$result->get_error_code():(is_bool($result)?$result:get_debug_type($result)),'statements'=>count(array_filter($db->calls,fn($c)=>$c['kind']!=='prepare')),'writes'=>count($db->writes),'metadata_selects'=>count($db->admission_queries),'index_calls'=>$GLOBALS['index_calls'],'cache_bumps'=>$GLOBALS['cache_bumps'],'unknown_sql'=>$db->unknown,'exception'=>$result instanceof Throwable ? $result->getMessage() : null];
}
run_sync_case('linked_authors',[],'sync_course_author_relationships',function($r,$db,$before) {
    sync_check($r===true && $db->writes===[] && $GLOBALS['index_calls']===0 && $GLOBALS['cache_bumps']===0,'linked authors skip all canonical mutation and schema/cache hooks');
    sync_check(count(array_filter($db->calls,fn($c)=>$c['kind']!=='prepare'))===1 && $GLOBALS['rest_calls']===[],'linked authors only course read');
    sync_check([$db->relations,$db->item_author]===$before,'linked canonical relationships unchanged');
});
$owned=['course'=>['library_sync_mode'=>'owned']];
run_sync_case(
	'owned_healthy',
	$owned,
	'sync_course_author_relationships',
	function ( $result, $db ) {
		sync_check(
			true === $result && 'Guest label' === $db->item_author && 1 === count( $db->relations ) && 2 === $db->relations[0]['author_id'],
			'owned real replacement projects the display credit'
		);
		sync_check(
			'Guest label' === $db->relations[0]['display_name'] && 0 === $db->relations[0]['sort_order'],
			'owned relationship stores display credit and default sort order'
		);
		sync_check( ! $db->transaction_open && 1 === $GLOBALS['cache_bumps'], 'owned closure before cache bump' );
	}
);
$credit_roster       = array(
	array(
		'author_id'    => 3,
		'role'         => 'speaker',
		'display_name' => 'Sort twenty (early id)',
		'sort_order'   => 20,
	),
	array(
		'author_id'    => 4,
		'role'         => 'speaker',
		'display_name' => 'Tie first by id',
		'sort_order'   => 10,
	),
	array(
		'author_id'    => 5,
		'role'         => 'speaker',
		'display_name' => 'Tie second by id',
		'sort_order'   => 10,
	),
	array(
		'author_id'    => 6,
		'role'         => 'speaker',
		'display_name' => 'Zero clamped',
		'sort_order'   => -4,
	),
	array(
		'author_id'    => 7,
		'role'         => 'speaker',
		'display_name' => 'Default zero',
	),
	array(
		'author_id'    => 8,
		'role'         => 'speaker',
		'display_name' => '   ',
		'sort_order'   => 15,
	),
	array(
		'author_id'    => 9,
		'role'         => 'speaker',
		'display_name' => '0',
		'sort_order'   => 10,
	),
	array(
		'author_id'    => 10,
		'role'         => 'speaker',
		'display_name' => '   ',
		'sort_order'   => 30,
	),
	array(
		'author_id'    => 11,
		'role'         => 'speaker',
		'display_name' => 'Repeated credit',
		'sort_order'   => 30,
	),
	array(
		'author_id'    => 11,
		'role'         => 'editor',
		'display_name' => 'Repeated credit',
		'sort_order'   => 30,
	),
	array(
		'author_id'    => 13,
		'role'         => 'speaker',
		'display_name' => 'Literal\\backslash',
		'sort_order'   => 30,
	),
);
$credit_author_names = array(
	3  => 'Canonical three',
	4  => 'Canonical four',
	5  => 'Canonical five',
	6  => 'Canonical six',
	7  => 'Canonical default zero',
	8  => 'Canonical whitespace fallback',
	9  => 'Canonical zero',
	10 => '<script></script>',
	11 => 'Canonical eleven',
	12 => 'Canonical twelve',
	13 => 'Canonical thirteen',
);
$credit_author_facts = array(
	1 => 'Old Author',
	2 => 'New Author',
) + $credit_author_names;
$credit_options      = array_merge(
	$owned,
	array(
		'roster'       => $credit_roster,
		'author_names' => $credit_author_names,
	)
);
run_sync_case(
	'owned_credit_projection',
	$credit_options,
	'sync_course_author_relationships',
	function ( $result, $db ) use ( $credit_author_facts ) {
		$expected_author = 'Zero clamped, Default zero, Tie first by id, Tie second by id, 0, Canonical whitespace fallback, Sort twenty (early id), Repeated credit, Repeated credit, Literal\\backslash';
		sync_check(
			true === $result && $expected_author === $db->item_author,
			'credit projection orders by sort order then relationship id and preserves duplicate labels, zero, and backslashes'
		);
		$fields          = array(
			'item_id'      => true,
			'author_id'    => true,
			'author_role'  => true,
			'display_name' => true,
			'sort_order'   => true,
		);
		$actual_tuples   = array_map(
			function ( $relation ) use ( $fields ) {
				return array_intersect_key( $relation, $fields );
			},
			$db->relations
		);
		$expected_tuples = array(
			array(
				'item_id'      => 44,
				'author_id'    => 3,
				'author_role'  => 'speaker',
				'display_name' => 'Sort twenty (early id)',
				'sort_order'   => 20,
			),
			array(
				'item_id'      => 44,
				'author_id'    => 4,
				'author_role'  => 'speaker',
				'display_name' => 'Tie first by id',
				'sort_order'   => 10,
			),
			array(
				'item_id'      => 44,
				'author_id'    => 5,
				'author_role'  => 'speaker',
				'display_name' => 'Tie second by id',
				'sort_order'   => 10,
			),
			array(
				'item_id'      => 44,
				'author_id'    => 6,
				'author_role'  => 'speaker',
				'display_name' => 'Zero clamped',
				'sort_order'   => 0,
			),
			array(
				'item_id'      => 44,
				'author_id'    => 7,
				'author_role'  => 'speaker',
				'display_name' => 'Default zero',
				'sort_order'   => 0,
			),
			array(
				'item_id'      => 44,
				'author_id'    => 8,
				'author_role'  => 'speaker',
				'display_name' => null,
				'sort_order'   => 15,
			),
			array(
				'item_id'      => 44,
				'author_id'    => 9,
				'author_role'  => 'speaker',
				'display_name' => '0',
				'sort_order'   => 10,
			),
			array(
				'item_id'      => 44,
				'author_id'    => 10,
				'author_role'  => 'speaker',
				'display_name' => null,
				'sort_order'   => 30,
			),
			array(
				'item_id'      => 44,
				'author_id'    => 11,
				'author_role'  => 'speaker',
				'display_name' => 'Repeated credit',
				'sort_order'   => 30,
			),
			array(
				'item_id'      => 44,
				'author_id'    => 11,
				'author_role'  => 'editor',
				'display_name' => 'Repeated credit',
				'sort_order'   => 30,
			),
			array(
				'item_id'      => 44,
				'author_id'    => 13,
				'author_role'  => 'speaker',
				'display_name' => 'Literal\\backslash',
				'sort_order'   => 30,
			),
		);
		sync_check( $actual_tuples === $expected_tuples, 'distinct relationship tuples and normalized sort orders persist' );
		sync_check( array_column( $db->relations, 'id' ) === range( 2, 12 ), 'relationship IDs preserve insertion order for equal sort values' );
		sync_check( $db->authors === $credit_author_facts, 'canonical author facts remain unchanged' );
		sync_check( ! $db->transaction_open && 1 === $GLOBALS['cache_bumps'], 'credit projection commits before one success cache bump' );
	}
);
foreach (['delete_fail','delete_diagnostic','insert_fail','insert_throw','insert_diagnostic','names_fail','names_malformed','projection_fail','projection_diagnostic','author_missing','item_missing','roster_fail'] as $fault) {
    run_sync_case('owned_'.$fault,array_merge($owned,[$fault=>true]),'sync_course_author_relationships',function($r,$db,$before) {
        sync_check(is_wp_error($r),'owned failure refuses success');
        sync_check([$db->relations,$db->item_author]===$before && !$db->transaction_open,'owned failed work rolls back both tables');
        sync_check($GLOBALS['cache_bumps']===0,'owned failure no success cache hook');
        if (is_wp_error($r)) sync_check(!preg_match('/Private fixture|SELECT|INSERT|UPDATE|DELETE|host|diagnostic/',$r->get_error_message()),'owned error privacy');
    });
}
$malformed_credit_rows = array(
	'null'                      => null,
	'false'                     => false,
	'object'                    => (object) array(
		'name'         => 'Name',
		'display_name' => null,
	),
	'non_list'                  => array(
		1 => (object) array(
			'name'         => 'Name',
			'display_name' => null,
		),
	),
	'array_row'                 => array(
		array(
			'name'         => 'Name',
			'display_name' => null,
		),
	),
	'missing_property'          => array(
		(object) array( 'name' => 'Name' ),
	),
	'invalid_name_type'         => array(
		(object) array(
			'name'         => 42,
			'display_name' => null,
		),
	),
	'invalid_display_name_type' => array(
		(object) array(
			'name'         => 'Name',
			'display_name' => false,
		),
	),
);
foreach ( $malformed_credit_rows as $shape => $rows ) {
	run_sync_case(
		'owned_projection_' . $shape,
		array_merge(
			$owned,
			array( 'joined_rows' => $rows )
		),
		'sync_course_author_relationships',
		function ( $result, $db, $before ) use ( $shape ) {
			sync_check(
				is_wp_error( $result ) && 'lms_library_relationship_sync_failed' === $result->get_error_code(),
				'malformed joined ' . $shape . ' shape uses the finite sync error'
			);
			sync_check(
				array( $db->relations, $db->item_author ) === $before && ! $db->transaction_open,
				'malformed joined ' . $shape . ' shape rolls back exact state'
			);
			sync_check( 0 === $GLOBALS['cache_bumps'], 'malformed joined ' . $shape . ' shape skips the success cache hook' );
		}
	);
}
run_sync_case(
	'owned_projection_last_error',
	array_merge( $owned, array( 'joined_error' => true ) ),
	'sync_course_author_relationships',
	function ( $result, $db, $before ) {
		sync_check(
			is_wp_error( $result ) && 'lms_library_relationship_sync_failed' === $result->get_error_code(),
			'joined read diagnostic uses the finite sync error'
		);
		sync_check(
			array( $db->relations, $db->item_author ) === $before && ! $db->transaction_open && 0 === $GLOBALS['cache_bumps'],
			'joined read diagnostic rolls back exact state without a cache bump'
		);
		if ( is_wp_error( $result ) ) {
			sync_check(
				'Library author relationships could not be synchronized.' === $result->get_error_message(),
				'joined read diagnostic stays private'
			);
		}
	}
);
foreach ([['start_result'=>false],['transaction_open'=>true],['omit'=>'free_library_authors'],['engine_overrides'=>['free_library_items'=>'MyISAM']],['schema_diagnostic'=>'Private fixture engine diagnostic.']] as $i=>$fault) {
    run_sync_case('owned_admission_'.$i,array_merge($owned,$fault),'sync_course_author_relationships',function($r,$db,$before) {
        sync_check(is_wp_error($r) && $db->writes===[] && [$db->relations,$db->item_author]===$before,'owned admission prevents primary writes');
        sync_check($GLOBALS['cache_bumps']===0,'owned admission no success hook');
        if (!empty($db->options['transaction_open'])) sync_check($db->transaction_open && $GLOBALS['index_calls']===0,'caller transaction preserved before index DDL');
    });
}
run_sync_case('owned_commit_false',array_merge($owned,['commit_result'=>false,'commit_stays_active'=>true]),'sync_course_author_relationships',function($r,$db,$before) {
    sync_check(is_wp_error($r) && $r->get_error_code()==='lms_library_relationship_sync_commit_failed','failed commit finite error');
    sync_check([$db->relations,$db->item_author]===$before && $GLOBALS['cache_bumps']===0,'failed pending commit rollback/no success hook');
});
run_sync_case(
	'owned_commit_false_applied',
	array_merge( $owned, array( 'commit_result' => false ) ),
	'sync_course_author_relationships',
	function ( $result, $db ) {
		sync_check(
			is_wp_error( $result ) && 'lms_library_relationship_sync_commit_failed' === $result->get_error_code(),
			'applied ambiguous commit refuses success'
		);
		sync_check(
			! $db->transaction_open && 'Guest label' === $db->item_author && 0 === $GLOBALS['cache_bumps'],
			'ambiguous commit retains durable data without success hook'
		);
	}
);
run_sync_case('owned_rollback_false',array_merge($owned,['projection_fail'=>true,'rollback_result'=>false]),'sync_course_author_relationships',function($r,$db) {
    sync_check(is_wp_error($r) && $r->get_error_code()==='lms_library_relationship_sync_rollback_failed' && ($r->get_error_data()['retryable']??true)===false,'uncertain rollback reports finite nonretryable failure');
    sync_check($db->transaction_open && $GLOBALS['cache_bumps']===0,'uncertain rollback preserves active fence without success hook');
});
run_sync_case(
	'owned_cache_exception',
	array_merge( $owned, array( 'cache_throw' => true ) ),
	'sync_course_author_relationships',
	function ( $result, $db ) {
		sync_check(
			is_wp_error( $result ) && 'lms_library_relationship_sync_cache_pending' === $result->get_error_code() && true === ( $result->get_error_data()['committed'] ?? false ),
			'postcommit cache error states committed outcome'
		);
		sync_check( ! $db->transaction_open && 'Guest label' === $db->item_author, 'cache exception retains committed assignments' );
	}
);
$output=['checks'=>$checks,'failures'=>$failed,'cases'=>$records,'limits'=>'SQL-aware synthetic adapter with real sync/lifecycle methods; inert roster/REST/index/cache collaborators; no native DB/provider claim'];
$report=getenv('IARF_LIBRARY_SYNC_REPORT');if($report)file_put_contents($report,json_encode($output,JSON_PRETTY_PRINT)."\n");
if($failed){fwrite(STDERR,implode("\n",$failed)."\n");exit(1);}
echo 'LMS Library sync behavior passed: '.count($records).' cases / '.$checks." assertions.\n";
