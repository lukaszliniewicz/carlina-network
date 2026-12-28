<?php
/** Required assignments must remain complete when public author profiles are unavailable. */
declare(strict_types=1);
define('ABSPATH', dirname(__DIR__).'/');
require dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php';
class Required_Contributors_DB {
    public string $prefix='wp_';
    public string $last_error='';
    public array $queries=[];
    public array $bindings=[];
    public function __construct(public $rows, public string $fault='') {}
    public function prepare(string $sql,...$values): string { $this->bindings=$values;return $sql; }
    public function get_results(string $sql) {
        $this->queries[]=$sql;
        if ($this->fault==='throw') throw new RuntimeException('Private SQL transport diagnostic.');
        if ($this->fault==='diagnostic') $this->last_error='Private SQL driver diagnostic.';
        return $this->rows;
    }
}
$checks=0;
function required_contributors_check(bool $value,string $label): void { global $checks;$checks++;if(!$value)throw new RuntimeException($label); }
$rows=[(object)['library_author_id'=>'2','role'=>'organiser','display_name'=>null],(object)['library_author_id'=>'900','role'=>'speaker','display_name'=>'Guest']];
$GLOBALS['wpdb']=$db=new Required_Contributors_DB($rows);
$result=(new IARF_LMS_Contributor_Service())->required_course_library_relationship_payload(40);
required_contributors_check($result===[['author_id'=>2,'role'=>'organiser','display_name'=>''],['author_id'=>900,'role'=>'speaker','display_name'=>'Guest']],'All raw assignments survive, including a dangling profile reference.');
required_contributors_check($db->bindings===[40,'organiser'] && count($db->queries)===1,'Required read uses the supplied course and role binding once.');
required_contributors_check(str_contains($db->queries[0],'LOCK IN SHARE MODE') && str_contains($db->queries[0],'sort_order ASC, id ASC') && !str_contains($db->queries[0],'JOIN'),'Current assignments are locked and ordered without a profile join.');
$cases=[['empty',[], '',false],['null',null,'',true],['false',false,'',true],['diagnostic',$rows,'diagnostic',true],['throw',$rows,'throw',true],['scalar_row',['bad'],'',true],['invalid_id',[(object)['library_author_id'=>'x','role'=>'speaker']],'',true],['zero_id',[(object)['library_author_id'=>0,'role'=>'speaker']],'',true],['invalid_role',[(object)['library_author_id'=>2,'role'=>'manager']],'',true],['invalid_name',[(object)['library_author_id'=>2,'role'=>'speaker','display_name'=>false]],'',true]];
foreach($cases as [$name,$input,$fault,$refuse]) {
    $GLOBALS['wpdb']=new Required_Contributors_DB($input,$fault);
    try {$value=(new IARF_LMS_Contributor_Service())->required_course_library_relationship_payload(40);$error=null;}catch(Throwable $e){$value=null;$error=$e;}
    required_contributors_check($refuse ? $error instanceof RuntimeException : $value===[],$name.': required assignments have a finite result.');
    if($refuse && $fault!=='throw')required_contributors_check($error->getMessage()==='Could not read course contributors.',$name.': malformed/read diagnostics remain private.');
}
echo "Required course contributor read passed: $checks assertions.\n";
