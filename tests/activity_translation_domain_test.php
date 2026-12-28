<?php
/** SQL-aware state/transaction tests; no native database or sanitizer claim. */
declare(strict_types=1);
define('IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true);
require __DIR__ . '/lms_course_lifecycle_transaction_test.php';
function get_current_user_id(): int { return 7; }
function user_can($actor, $cap): bool { return 7 === $actor && 'manage_options' === $cap; }
function get_option($key, $default = false) { return ['iarf_activity_translations_schema_version'=>2, 'iarf_activity_translations_enabled'=>true][$key] ?? $default; }
// Domain inputs below are safe literal paragraphs; native KSES is independently tested.
function wp_kses($html, $allowed, $protocols): string { return $html; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, (int) $flags); }
function wp_is_serving_rest_request(): bool { return (bool) ($GLOBALS['domain_person'] ?? false); }
function wp_validate_auth_cookie($cookie = '', $scheme = '') { return empty($GLOBALS['domain_person']) ? 0 : 7; }
function wp_verify_nonce($nonce, $action): bool { return 'wp_rest' === $action && 'domain-nonce' === $nonce; }
function domain_person(bool $person): void { $GLOBALS['domain_person'] = $person; $GLOBALS['wp_rest_auth_cookie'] = $person; $GLOBALS['wp_rest_application_password_uuid'] = $person ? '' : '00000000-0000-4000-8000-000000000001'; $_SERVER['HTTP_X_WP_NONCE'] = 'domain-nonce'; unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['PHP_AUTH_USER']); }
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-activity-translation-service.php';

final class TranslationDomainDB extends IARF_Course_Lifecycle_Transaction_Test_DB {
    public function __construct(array $options=[]) { parent::__construct(array_merge(['array_rows'=>true],$options)); foreach(['bp_activity','bp_activity_meta','bp_groups','iarf_activity_translations','iarf_translation_runs','iarf_translation_batches','iarf_translation_versions','iarf_translation_suggestions'] as $name)$this->engines['wp_'.$name]='InnoDB'; }
    public array $heads = [];
    public array $head_reads = [];
    public array $versions = [];
    public int $insert_id = 0;
    public bool $fail_version = false;
    public bool $fail_write = false;
    private array $before = [];
    public function get_results(string $query, $output = null) {
        if (!str_contains($query, 'state_json FROM')) return parent::get_results($query, $output);
        $this->head_reads[]=$query;
        $prepared = $this->consume($query);
        $bindings = $prepared['bindings']; array_shift($bindings);
        $language = str_contains($query, 'target_language=') ? array_pop($bindings) : null;
        return array_values(array_filter($this->heads, static fn($head) => in_array((int)$head['activity_id'], $bindings, true) && (null === $language || $head['target_language'] === $language)));
    }
    public function get_row(string $query, $output = null) {
        if (str_contains($query, 'FROM `wp_iarf_translation_versions`')) {
            $bindings = $this->consume($query)['bindings'];
            [, $kind, $key, $language] = $bindings;
            $rows = array_values(array_filter($this->versions, static fn($row) => $row['source_kind'] === $kind && $row['source_key'] === $key && $row['target_language'] === $language && (null !== $row['written_by'] || null !== $row['accepted_by'])));
            usort($rows, static fn($a, $b) => $b['id'] <=> $a['id']);
            return $rows[0] ?? null;
        }
        return parent::get_row($query, $output);
    }
    public function query(string $query) {
        if (str_starts_with($query, 'UPDATE') && str_contains($query, 'replaced_at')) {
            if ($this->fail_version) { $this->last_error = 'injected version failure'; return false; }
            $bindings = $this->consume($query)['bindings'];
            [, $at, $kind, $key, $language] = $bindings;
            $closed = 0;
            foreach ($this->versions as &$version) {
                if ($version['source_kind'] === $kind && $version['source_key'] === $key && $version['target_language'] === $language && null === $version['replaced_at']) { $version['replaced_at'] = $at; ++$closed; }
            }
            unset($version);
            return $closed;
        }
        if (str_contains($query, 'iarf_translation_versions')) {
            if ($this->fail_version) { $this->last_error = 'injected version failure'; return false; }
            $this->versions[] = $this->version_row($query);
            $this->insert_id = max(array_column($this->versions, 'id') ?: [0]);
            return 1;
        }
        if ('START TRANSACTION' === $query) { $this->before = [$this->heads, $this->versions]; }
        if ('ROLLBACK AND NO CHAIN NO RELEASE' === $query) { [$this->heads, $this->versions] = $this->before; }
        if (str_starts_with($query, 'INSERT INTO')) {
            $prepared = $this->consume($query);
            if ($this->fail_write) { $this->last_error='injected failure'; return false; }
            [, $id, $language, $working, $active, $state] = $prepared['bindings'];
            $decoded = json_decode($state, true, 64, JSON_THROW_ON_ERROR);
            $columns = IARF_Translation_Record::columns('activity', ['state' => $decoded]);
            $this->heads[$id.':'.$language] = array_merge(['activity_id'=>$id,'target_language'=>$language,'working_revision'=>$working,'active_revision'=>$active,'state_json'=>$state], $columns);
            return 1;
        }
        return parent::query($query);
    }
    private function version_row(string $query): array {
        $start = strpos($query, 'VALUES (');
        $list = substr($query, $start + 8, -1);
        $values = []; $current = ''; $quoted = false;
        for ($i = 0, $length = strlen($list); $i < $length; $i++) {
            $char = $list[$i];
            if ($quoted) { if ('\\' === $char && $i + 1 < $length) { $current .= $char . $list[++$i]; continue; } if ("'" === $char) $quoted = false; $current .= $char; continue; }
            if ("'" === $char) { $quoted = true; $current .= $char; continue; }
            if (',' === $char) { $values[] = $this->version_value(trim($current)); $current = ''; continue; }
            $current .= $char;
        }
        $values[] = $this->version_value(trim($current));
        $columns = ['source_kind','source_key','target_language','title','html','unit_hashes','source_hash','mode','written_by','accepted_by','accepted_at','accepted_via','published_by','published_at','replaced_at','machine_check','worker'];
        $row = array_combine($columns, $values);
        $row['id'] = (max(array_column($this->versions, 'id') ?: [0])) + 1;
        return $row;
    }
    private function version_value(string $token) {
        if ('NULL' === $token) return null;
        if (preg_match('/^-?\d+$/', $token)) return (int) $token;
        if (str_starts_with($token, "'") && str_ends_with($token, "'")) return stripcslashes(substr($token, 1, -1));
        return $token;
    }
}
final class TranslationDomainSource {
    public function transactional_tables(): array {return ['wp_bp_activity','wp_bp_activity_meta','wp_bp_groups'];}
    public int $locks = 0;
    public array $snapshot_reads = [];
    public array $missing_ids = [];
    public array $unavailable_ids = [];
    public bool $fail_bulk_read = false;
    public int $bulk_reads = 0;
    public string $body = '<p>Hello</p>';
    public ?string $title = null;
    public string $binding = 'private';
    public string $context = 'parent';
    public bool $denied = false;
    public function with_locks(array $ids, callable $callback) { ++$this->locks; return $callback(); }
    public function snapshot(int $id, string $language, int $actor, bool $locked = false) {
        $this->snapshot_reads[]=['id'=>$id,'locked'=>$locked];
        if (isset($this->unavailable_ids[$id])) return new WP_Error($this->unavailable_ids[$id]['code'],'Unavailable',['status'=>$this->unavailable_ids[$id]['status']]);
        if (in_array($id,$this->missing_ids,true)) return new WP_Error('translation_source_unavailable','Unavailable',['status'=>404]);
        if ($this->denied) return new WP_Error('translation_source_unavailable','Denied',['status'=>404]);
        $snapshot=['activity_id'=>$id,'source_language'=>$language,'source_html'=>$this->body,'source_hash'=>hash('sha256',$this->body),'binding'=>['group_status'=>$this->binding],'binding_hash'=>hash('sha256',$this->binding),'context'=>[],'context_hash'=>hash('sha256',$this->context)];
        if(null!==$this->title&&''!==$this->title){$snapshot['title']=$this->title;$snapshot['title_source_hash']=IARF_Translation_Contract_V1::fingerprint(['format'=>'plain','text'=>$this->title]);}
        return $snapshot;
    }
    public function snapshots(array $ids, string $language, int $actor, bool $locked = false) {
        $units=[]; foreach($ids as $id) { $unit=$this->snapshot($id,$language,$actor,$locked); if(is_wp_error($unit))return $unit; $units[$id]=$unit; } return $units;
    }
    public function snapshots_with_errors(array $ids, string $language, int $actor, bool $locked = false) { ++$this->bulk_reads;if($this->fail_bulk_read)return new WP_Error('translation_database_unavailable','Read failed',['status'=>503]);$units=[];$errors=[];foreach($ids as$id){$unit=$this->snapshot($id,$language,$actor,$locked);if(is_wp_error($unit))$errors[$id]=['code'=>$unit->get_error_code(),'status'=>$unit->get_error_data()['status']];else$units[$id]=$unit;}return ['units'=>$units,'errors'=>$errors]; }
}
$checks=0;
$assert=static function(bool $ok,string $message)use(&$checks):void { ++$checks; if(!$ok)throw new RuntimeException($message); };
$db=new TranslationDomainDB(); $source=new TranslationDomainSource(); $service=new IARF_Activity_Translation_Service($db,$source);
$base=['activity_id'=>11,'source_language'=>'en','target_language'=>'pl'];
$command=static function(string $action,array $extra)use($service,$base,$assert):array { $result=$service->execute($action,array_merge($base,$extra),7); $assert(!is_wp_error($result),'Unexpected '.$action.' error: '.(is_wp_error($result)?$result->get_error_code():'')); return $result; };
$guards=array_intersect_key($source->snapshot(11,'en',7),array_flip(['source_hash','binding_hash','context_hash']));
$save=array_merge($guards,['expected_working_revision'=>0,'idempotency_key'=>'save-a','html'=>'<p>Cześć A</p>']);
$a=$command('save_draft',$save); $assert(1===$a['working_revision'] && 0===$a['active_revision'],'Draft heads');
$retry=$command('save_draft',$save); $assert(1===$retry['working_revision'],'Save replay reapplied');
$denied=$service->execute('transition',array_merge($base,$guards,['expected_working_revision'=>1,'expected_active_revision'=>0,'idempotency_key'=>'unapproved','status'=>'activate']),7);
$assert(is_wp_error($denied) && 'translation_approval_required'===$denied->get_error_code(),'Unapproved activation admitted');
$approved=$command('transition',array_merge($guards,['expected_working_revision'=>1,'expected_active_revision'=>0,'idempotency_key'=>'approve-a','status'=>'approved']));
$active=$command('transition',array_merge($guards,['expected_working_revision'=>2,'expected_active_revision'=>0,'idempotency_key'=>'activate-a','status'=>'activate']));
$assert(1===$active['active_revision'] && 2===$active['translations']['pl']['active_working_revision'],'Active heads');
$b=$command('save_draft',array_merge($guards,['expected_working_revision'=>2,'idempotency_key'=>'save-b','html'=>'<p>Cześć B</p>']));
$active_a_with_draft_b_heads=$db->heads;
$view=$service->resolve_for_view([11],'pl',7);
$assert('<p>Cześć A</p>'===$view[11]['html'],'Draft B exposed or active A withdrawn');
$old=$service->execute('save_draft',array_merge($base,$save),7); $assert(is_wp_error($old)&&'translation_idempotency_conflict'===$old->get_error_code(),'Old replay overwrote B');
$source->context='changed'; $view=$service->resolve_for_view([11],'pl',7); $assert('active'===$view[11]['status']&&'<p>Cześć A</p>'===($view[11]['html']??null),'Root or parent drift withdrew a published reply translation'); $source->context='parent';
$source->binding='public'; $view=$service->resolve_for_view([11],'pl',7); $assert('stale'===$view[11]['status']&&!isset($view[11]['html']),'Scope drift served target'); $source->binding='private';
$source->denied=true;$denied_view=$service->resolve_for_view([11],'pl',0);$assert(!is_wp_error($denied_view)&&'unavailable'===$denied_view[11]['status']&&'source_unavailable'===$denied_view[11]['reason']&&!isset($denied_view[11]['html']),'Native denial bypassed');$source->denied=false;
$internal=$command('transition',array_merge($guards,['expected_working_revision'=>3,'expected_active_revision'=>1,'idempotency_key'=>'run-activate','status'=>'activate','activation_policy'=>'validated_private_run','run_id'=>str_repeat('a',36),'batch_id'=>str_repeat('b',36)]));
$assert('validated_private_run'===$internal['translations']['pl']['active']['activation_policy'],'Machine provenance misrepresented');
$assert('<p>Cześć B</p>'===$service->resolve_for_view([11],'pl',7)[11]['html'],'Private run did not activate B');
// Any launched target language is served; the read path never assumes Polish.
$de_base=['activity_id'=>11,'source_language'=>'en','target_language'=>'de'];
$de_save=$service->execute('save_draft',array_merge($de_base,$guards,['expected_working_revision'=>0,'idempotency_key'=>'save-de','html'=>'<p>Hallo</p>']),7);
$assert(!is_wp_error($de_save),'A non-Polish target draft was refused');
$de_approved=$service->execute('transition',array_merge($de_base,$guards,['expected_working_revision'=>1,'expected_active_revision'=>0,'idempotency_key'=>'approve-de','status'=>'approved']),7);
$de_activated=$service->execute('transition',array_merge($de_base,$guards,['expected_working_revision'=>2,'expected_active_revision'=>0,'idempotency_key'=>'activate-de','status'=>'activate']),7);
$assert(!is_wp_error($de_approved)&&!is_wp_error($de_activated)&&1===$de_activated['active_revision'],'A non-Polish target did not activate');
$assert('<p>Hallo</p>'===$service->resolve_for_view([11],'de',7)[11]['html'],'resolve_for_view does not serve a non-Polish target');
$assert('de'===$service->resolve_for_view([11],'de',7)[11]['language']&&'<p>Cześć B</p>'===$service->resolve_for_view([11],'pl',7)[11]['html'],'A German target disturbed the Polish target');
$assert('unavailable'===$service->resolve_for_view([11],'hu',7)[11]['status'],'An unlaunched target invented HTML');
$unpublished=$command('transition',array_merge($guards,['expected_working_revision'=>3,'expected_active_revision'=>2,'idempotency_key'=>'unpublish','status'=>'unpublish']));
$assert(3===$unpublished['active_revision'] && 'unavailable'===$service->resolve_for_view([11],'pl',7)[11]['status'],'Unpublish heads/serve');
$db->fail_write=true;
$failed=$service->execute('save_draft',array_merge($base,$guards,['expected_working_revision'=>3,'idempotency_key'=>'failure','html'=>'<p>C</p>']),7);
$assert(is_wp_error($failed) && false===$db->transaction_open,'Write failure did not roll back'); $db->fail_write=false;
$assert(3===$command('list',[])['working_revision'],'Failed write changed head');
$outer=$service->guard([11],function()use($service,$assert){ $nested=$service->guard([11],static fn()=>['ok'=>true]);$assert(['ok'=>true]===$nested,'Admitted nested guard rejected'); $unknown=$service->guard([12],static fn()=>['unsafe'=>true]);$assert(is_wp_error($unknown),'Nested admission widened');return ['ok'=>true]; });
$assert(['ok'=>true]===$outer,'Outer guard failed');
$starts=count(array_filter($db->calls,static fn($call)=>'query'===$call['kind']&&'START TRANSACTION'===$call['sql']));
$commits=count(array_filter($db->calls,static fn($call)=>'query'===$call['kind']&&'COMMIT AND NO CHAIN NO RELEASE'===$call['sql']));
$assert($starts===$source->locks && $commits<$starts,'Nested transaction commit or missed rollback');
$db->transaction_open=true; $assert(is_wp_error($service->guard([11],static fn()=>['bad'=>true])),'Borrowed transaction admitted'); $db->transaction_open=false;
$assert(is_wp_error($service->execute('list',$base,8)),'Foreign principal admitted');
$uncertain_db=new TranslationDomainDB(['commit_result'=>false,'commit_stays_active'=>false]);
$uncertain=new IARF_Activity_Translation_Service($uncertain_db,$source);
$result=$uncertain->execute('save_draft',array_merge($base,$save),7);
$assert(is_wp_error($result) && true===($result->get_error_data()['reconciliation_required']??false),'Uncertain commit claimed success');

$empty=$service->guard([],function()use($service,$assert){$assert(['ok'=>true]===$service->guard([],static fn()=>['ok'=>true]),'Nested empty owner not reused');$assert(is_wp_error($service->guard([11],static fn()=>['bad'=>true])),'Empty owner admitted unknown source');return ['journal'=>true];});
$assert(['journal'=>true]===$empty,'Journal-only owned transaction refused');
$source->missing_ids=[404];$source->snapshot_reads=[];$db->head_reads=[];$before_heads=$db->heads;
$control_count=static function(string $sql)use($db):int{return count(array_filter($db->calls,static fn($call)=>'query'===$call['kind']&&$sql===$call['sql']));};
$before_starts=$control_count('START TRANSACTION');$before_commits=$control_count('COMMIT AND NO CHAIN NO RELEASE');$before_locks=$source->locks;
$journal=$service->guard([],function()use($service,$base,$guards,$assert){
    $bulk=$service->execute('sources',['activity_ids'=>[11,404],'source_language'=>'en','target_language'=>'pl'],7);
    $assert(!is_wp_error($bulk)&&isset($bulk['units'][11])&&404===($bulk['errors'][404]['status']??null)&&!isset($bulk['units'][404]),'Journal source refresh failed or missing source leaked');
    foreach(['source','list']as$action){$read=$service->execute($action,$base,7);$assert(!is_wp_error($read)&&11===$read['activity_id'],'Journal '.$action.' read refused');$missing=$service->execute($action,array_merge($base,['activity_id'=>404]),7);$assert(is_wp_error($missing)&&404===$missing->get_error_data()['status'],'Journal '.$action.' missing source not404');}
    foreach(['save_draft','transition']as$action){$write=$service->execute($action,array_merge($base,$guards,['expected_working_revision'=>3,'expected_active_revision'=>3,'html'=>'<p>Forbidden</p>','status'=>'draft','idempotency_key'=>'journal-write']),7);$assert(is_wp_error($write)&&'translation_transaction_unavailable'===$write->get_error_code(),'Journal-only owner admitted '.$action);}
    return ['journal'=>true];
});
$assert(['journal'=>true]===$journal,'Journal callback did not complete');
$assert([]===array_filter($source->snapshot_reads,static fn($read)=>$read['locked']),'Journal source refresh acquired source row locks');
$assert([]===array_filter($db->head_reads,static fn($query)=>str_contains($query,'FOR UPDATE')),'Journal source refresh acquired translation head locks');
$assert($before_locks+1===$source->locks&&$before_starts+1===$control_count('START TRANSACTION')&&$before_commits+1===$control_count('COMMIT AND NO CHAIN NO RELEASE'),'Journal refresh nested a fence or committed its own transaction');
$assert($before_heads===$db->heads,'Journal read/write rejection changed a target head');
$source->snapshot_reads=[];$db->head_reads=[];
$admitted_read=$service->guard([11],static fn()=>$service->execute('list',$base,7));
$assert(!is_wp_error($admitted_read)&&true===$source->snapshot_reads[0]['locked']&&str_contains($db->head_reads[0],'FOR UPDATE'),'Admitted source read lost owned row locks');
$db->engines['wp_bp_activity']='MyISAM';$assert(is_wp_error($service->guard([],static fn()=>['bad'=>true])),'Nontransactional native storage admitted');$db->engines['wp_bp_activity']='InnoDB';

$mixed_db=new TranslationDomainDB();$mixed_db->heads=$active_a_with_draft_b_heads;
foreach([12,13,14,15]as$id)$mixed_db->heads[$id.':pl']=array_replace($mixed_db->heads['11:pl'],['activity_id'=>$id]);
$mixed_source=new TranslationDomainSource();$mixed_source->missing_ids=[15];$mixed_source->unavailable_ids=[12=>['code'=>'translation_source_unsupported','status'=>422],13=>['code'=>'translation_source_unavailable','status'=>404],14=>['code'=>'translation_source_drift','status'=>409]];
$mixed_service=new IARF_Activity_Translation_Service($mixed_db,$mixed_source);$mixed=$mixed_service->resolve_for_view([11,12,13,14,15],'pl',7);
$assert(!is_wp_error($mixed)&&'<p>Cześć A</p>'===($mixed[11]['html']??null),'Unavailable feed entries suppressed eligible active A or exposed draft B');
foreach([12,13,14,15]as$id)$assert('unavailable'===$mixed[$id]['status']&&'source_unavailable'===$mixed[$id]['reason']&&!isset($mixed[$id]['html']),'Unavailable source '.$id.' leaked target HTML or private failure detail');
$assert(1===$mixed_source->bulk_reads&&1===count($mixed_db->head_reads)&&5===count($mixed_source->snapshot_reads),'Mixed projection added per-item source/head queries');
$mixed_source->context='changed';$stale=$mixed_service->resolve_for_view([11,12,13],'pl',7);
$assert(!is_wp_error($stale)&&'active'===$stale[11]['status']&&'<p>Cześć A</p>'===($stale[11]['html']??null)&&!isset($stale[13]['html']),'Mixed projection withdrew A on a context move or served denied HTML');$mixed_source->context='parent';
$mixed_source->fail_bulk_read=true;$infrastructure=$mixed_service->resolve_for_view([11,12],'pl',7);
$assert(is_wp_error($infrastructure)&&503===$infrastructure->get_error_data()['status'],'Global source infrastructure failure produced partial projection');$mixed_source->fail_bulk_read=false;
$mixed_source->unavailable_ids[13]=['code'=>'translation_database_unavailable','status'=>503];$unit_infrastructure=$mixed_service->resolve_for_view([11,13],'pl',7);
$assert(is_wp_error($unit_infrastructure)&&503===$unit_infrastructure->get_error_data()['status'],'Per-unit infrastructure failure produced partial projection');
// Roots without an active target carry no target text: no source snapshot or native view check is needed.
$draft_only_state=json_decode($mixed_db->heads['11:pl']['state_json'],true,64,JSON_THROW_ON_ERROR);$draft_only_state['active']=null;
$sparse_db=new TranslationDomainDB();$sparse_db->heads=['11:pl'=>$mixed_db->heads['11:pl'],'12:pl'=>array_replace($mixed_db->heads['11:pl'],['activity_id'=>12,'active_revision'=>0,'state_json'=>json_encode($draft_only_state,JSON_THROW_ON_ERROR)])];
$sparse_source=new TranslationDomainSource();$sparse_source->unavailable_ids=[12=>['code'=>'translation_database_unavailable','status'=>503],13=>['code'=>'translation_source_unavailable','status'=>404]];
$sparse=(new IARF_Activity_Translation_Service($sparse_db,$sparse_source))->resolve_for_view([11,12,13],'pl',7);
$assert(!is_wp_error($sparse)&&'<p>Cześć A</p>'===($sparse[11]['html']??null)&&'current'===$sparse[11]['reason'],'Active root lost beside roots without active targets');
foreach([12,13]as$id)$assert('unavailable'===$sparse[$id]['status']&&'no_active_translation'===$sparse[$id]['reason']&&!isset($sparse[$id]['html']),'Root '.$id.' without an active target misreported');
$assert(1===$sparse_source->bulk_reads&&[11]===array_column($sparse_source->snapshot_reads,'id'),'Roots without an active target were source-read');
$none_source=new TranslationDomainSource();$none_source->fail_bulk_read=true;$none_db=new TranslationDomainDB();$none_db->heads=['12:pl'=>$sparse_db->heads['12:pl']];
$none=(new IARF_Activity_Translation_Service($none_db,$none_source))->resolve_for_view([12,13],'pl',7);
$assert(!is_wp_error($none)&&0===$none_source->bulk_reads&&'no_active_translation'===$none[12]['reason']&&'no_active_translation'===$none[13]['reason']&&1===count($none_db->head_reads),'Page without active targets read sources');
$assert(is_wp_error($mixed_service->resolve_for_view(range(1,101),'pl',7)),'View admitted over100 IDs');
$key_db=new TranslationDomainDB();$key_source=new TranslationDomainSource();$key_service=new IARF_Activity_Translation_Service($key_db,$key_source);
foreach(['','has space',' ',str_repeat('x',129),"line\nbreak",'ą']as$key){$invalid_key=$key_service->execute('save_draft',array_merge($base,$save,['idempotency_key'=>$key]),7);$assert(is_wp_error($invalid_key)&&'translation_idempotency_invalid'===$invalid_key->get_error_code(),'Invalid protocol key admitted');}
foreach([1,128]as$index=>$length){$valid_key=$key_service->execute('save_draft',array_merge($base,$save,['expected_working_revision'=>$index,'idempotency_key'=>str_repeat('k',$length),'html'=>'<p>Boundary '.$index.'</p>']),7);$assert(!is_wp_error($valid_key)&&$index+1===$valid_key['working_revision'],'Valid protocol key boundary rejected');}
// A person's save is a person's text; a token's is a model's, and the live
// version history records who wrote and who accepted each live text.
$mode_db=new TranslationDomainDB();$mode_source=new TranslationDomainSource();$mode_service=new IARF_Activity_Translation_Service($mode_db,$mode_source);
$mode_base=['activity_id'=>21,'source_language'=>'en','target_language'=>'pl'];
$mode_guards=array_intersect_key($mode_source->snapshot(21,'en',7),array_flip(['source_hash','binding_hash','context_hash']));
$mode_run=static function(string $action,array $extra)use($mode_service,$mode_base,$assert):array{$result=$mode_service->execute($action,array_merge($mode_base,$extra),7);$assert(!is_wp_error($result),'Unexpected '.$action.' error: '.(is_wp_error($result)?$result->get_error_code():''));return $result;};
$mode_state=static fn():array=>json_decode($mode_db->heads['21:pl']['state_json'],true,64,JSON_THROW_ON_ERROR);
domain_person(true);
$p=$mode_run('save_draft',array_merge($mode_guards,['expected_working_revision'=>0,'idempotency_key'=>'person-save','html'=>'<p>Osoba A</p>']));
$mode=$mode_state();
$assert('person'===$mode['working']['written_as']&&7===$mode['working']['written_by'],'A browser save is a person\'s');
$assert(IARF_Translation_Record::unit_hashes('activity',['body'=>$mode_source->body])===$mode['working']['unit_hashes']&&IARF_Translation_Record::activity_digest($mode_source->body)===$mode['working']['source_digest'],'A save records the English it was made against');
$assert('person'===$mode_db->heads['21:pl']['working_written_as']&&'draft'===$mode_db->heads['21:pl']['working_status']&&1===$mode_db->heads['21:pl']['has_draft']&&null===$mode_db->heads['21:pl']['live_mode'],'The mirrored columns describe a person draft');
domain_person(false);
$noop=$mode_run('save_draft',array_merge($mode_guards,['expected_working_revision'=>1,'idempotency_key'=>'model-noop','html'=>'<p>Osoba A</p>']));
$mode=$mode_state();
$assert(1===$noop['working_revision']&&'person'===$mode['working']['written_as'],'An identical save writes nothing and cannot relabel a person\'s text');
$m=$mode_run('save_draft',array_merge($mode_guards,['expected_working_revision'=>1,'idempotency_key'=>'model-save','html'=>'<p>Model A</p>','replace_person_version'=>true]));
$mode=$mode_state();
$assert('model'===$mode['working']['written_as']&&null===$mode['working']['written_by'],'A token save is a model\'s');
$mode_run('transition',array_merge($mode_guards,['expected_working_revision'=>2,'expected_active_revision'=>0,'idempotency_key'=>'model-approve','status'=>'approved']));
$model_active=$mode_run('transition',array_merge($mode_guards,['expected_working_revision'=>3,'expected_active_revision'=>0,'idempotency_key'=>'model-activate','status'=>'activate']));
$mode=$mode_state();
$assert('model_direct'===$mode['active']['activation_policy']&&'model'===$mode['active']['mode'],'A token activation of an approved text is a direct model activation');
$assert(null===$mode['active']['accepted_by']&&null===$mode['active']['accepted_via']&&null===$mode['active']['accepted_at']&&null===$mode['active']['written_by'],'A model activation records no person');
$assert(1===count($mode_db->versions)&&'model'===$mode_db->versions[0]['mode']&&7===$mode_db->versions[0]['published_by']&&null===$mode_db->versions[0]['written_by'],'A model activation inserts a model version');
$assert('model'===$mode_db->heads['21:pl']['live_mode']&&1===$mode_db->heads['21:pl']['live_version_id']&&0===$mode_db->heads['21:pl']['has_draft'],'The live columns point at the model version');
domain_person(true);
$mode_run('save_draft',array_merge($mode_guards,['expected_working_revision'=>3,'idempotency_key'=>'person-b','html'=>'<p>Osoba B</p>']));
$mode_run('transition',array_merge($mode_guards,['expected_working_revision'=>4,'expected_active_revision'=>1,'idempotency_key'=>'person-approve','status'=>'approved']));
$mode_run('transition',array_merge($mode_guards,['expected_working_revision'=>5,'expected_active_revision'=>1,'idempotency_key'=>'person-activate','status'=>'activate']));
$mode=$mode_state();
$assert('human_approved'===$mode['active']['activation_policy']&&'review'===$mode['active']['mode'],'A person activation is a review');
$assert(7===$mode['active']['accepted_by']&&'person'===$mode['active']['accepted_via']&&7===$mode['active']['written_by']&&null!==$mode['active']['accepted_at'],'A person activation records who accepted it');
$assert(2===count($mode_db->versions)&&'review'===$mode_db->versions[1]['mode']&&7===$mode_db->versions[1]['written_by']&&7===$mode_db->versions[1]['accepted_by'],'A person activation inserts a review version');
$assert(null!==$mode_db->versions[0]['replaced_at'],'A new activation closes the previous live version');
$assert(2===$mode_db->heads['21:pl']['live_version_id'],'The live slot points at the newest version');
domain_person(false);
$mode_run('save_draft',array_merge($mode_guards,['expected_working_revision'=>5,'idempotency_key'=>'model-draft-c','html'=>'<p>Wersja C</p>','replace_person_version'=>true]));
$assert(1===$mode_db->heads['21:pl']['has_draft']&&'review'===$mode_db->heads['21:pl']['live_mode'],'A draft over a person version is a draft beside the live text');
$mode_run('transition',array_merge($mode_guards,['expected_working_revision'=>6,'expected_active_revision'=>2,'idempotency_key'=>'person-unpublish','status'=>'unpublish','replace_person_version'=>true]));
$mode=$mode_state();
$assert(null===$mode['active']&&null!==$mode_db->versions[1]['replaced_at']&&null===$mode_db->heads['21:pl']['live_mode']&&null===$mode_db->heads['21:pl']['live_version_id'],'Unpublish closes the live version');
$mode_run('transition',array_merge($mode_guards,['expected_working_revision'=>6,'expected_active_revision'=>3,'idempotency_key'=>'model-approve-c','status'=>'approved']));
$mode_db->fail_version=true;
$failed_activation=$mode_service->execute('transition',array_merge($mode_base,$mode_guards,['expected_working_revision'=>7,'expected_active_revision'=>3,'idempotency_key'=>'failed-activation','status'=>'activate']),7);
$assert(is_wp_error($failed_activation),'A failed version insert refuses the activation');
$mode=$mode_state();
$assert(null===$mode['active']&&2===count($mode_db->versions)&&null===$mode_db->heads['21:pl']['live_version_id'],'A failed version insert rolls the activation back');
$mode_db->fail_version=false;

// A person's work is refused to a token unless it says replace_person_version.
$guard_db=new TranslationDomainDB();$guard_source=new TranslationDomainSource();$guard_service=new IARF_Activity_Translation_Service($guard_db,$guard_source);
$guard_base=['activity_id'=>31,'source_language'=>'en','target_language'=>'pl'];
$guard_guards=array_intersect_key($guard_source->snapshot(31,'en',7),array_flip(['source_hash','binding_hash','context_hash']));
$guard_run=static function(string $action,array $extra)use($guard_service,$guard_base){return $guard_service->execute($action,array_merge($guard_base,$extra),7);};
domain_person(true);
$guard_run('save_draft',array_merge($guard_guards,['expected_working_revision'=>0,'idempotency_key'=>'guard-person-save','html'=>'<p>Osoba</p>']));
$guard_run('transition',array_merge($guard_guards,['expected_working_revision'=>1,'expected_active_revision'=>0,'idempotency_key'=>'guard-person-approve','status'=>'approved']));
$guard_run('transition',array_merge($guard_guards,['expected_working_revision'=>2,'expected_active_revision'=>0,'idempotency_key'=>'guard-person-activate','status'=>'activate']));
domain_person(false);
$guard_refused=$guard_run('save_draft',array_merge($guard_guards,['expected_working_revision'=>2,'idempotency_key'=>'guard-model-save','html'=>'<p>Model</p>']));
$assert(is_wp_error($guard_refused)&&'translation_person_version_present'===$guard_refused->get_error_code()&&['body']===($guard_refused->get_error_data()['passages']??null),'A token cannot overwrite a person\'s working text');
$assert('person'===json_decode($guard_db->heads['31:pl']['state_json'],true,64,JSON_THROW_ON_ERROR)['working']['written_as'],'A refused write changed the person\'s working text');
$guard_replaced=$guard_run('save_draft',array_merge($guard_guards,['expected_working_revision'=>2,'idempotency_key'=>'guard-model-replace','html'=>'<p>Model</p>','replace_person_version'=>true]));
$assert(!is_wp_error($guard_replaced)&&'model'===$guard_replaced['translations']['pl']['working']['written_as'],'replace_person_version lets a token replace the working text');
$guard_run('transition',array_merge($guard_guards,['expected_working_revision'=>3,'expected_active_revision'=>1,'idempotency_key'=>'guard-model-approve','status'=>'approved']));
$guard_blocked=$guard_run('transition',array_merge($guard_guards,['expected_working_revision'=>4,'expected_active_revision'=>1,'idempotency_key'=>'guard-model-activate','status'=>'activate']));
$assert(is_wp_error($guard_blocked)&&'translation_person_version_present'===$guard_blocked->get_error_code()&&['body']===($guard_blocked->get_error_data()['passages']??null),'A token cannot activate over a live person passage');
$guard_activated=$guard_run('transition',array_merge($guard_guards,['expected_working_revision'=>4,'expected_active_revision'=>1,'idempotency_key'=>'guard-model-activate-replace','status'=>'activate','replace_person_version'=>true]));
$assert(!is_wp_error($guard_activated)&&2===$guard_activated['active_revision'],'replace_person_version lets a token activate over it');
$assert(2===count($guard_db->versions)&&null!==$guard_db->versions[0]['replaced_at']&&'model'===$guard_db->versions[1]['mode'],'The person version stays in the history after replacement');

$unpublish_db=new TranslationDomainDB();$unpublish_source=new TranslationDomainSource();$unpublish_service=new IARF_Activity_Translation_Service($unpublish_db,$unpublish_source);
$unpublish_base=['activity_id'=>32,'source_language'=>'en','target_language'=>'pl'];
$unpublish_guards=array_intersect_key($unpublish_source->snapshot(32,'en',7),array_flip(['source_hash','binding_hash','context_hash']));
$unpublish=static function(string $action,array $extra)use($unpublish_service,$unpublish_base){return $unpublish_service->execute($action,array_merge($unpublish_base,$extra),7);};
domain_person(true);
$unpublish('save_draft',array_merge($unpublish_guards,['expected_working_revision'=>0,'idempotency_key'=>'unpublish-person-save','html'=>'<p>Osoba</p>']));
$unpublish('transition',array_merge($unpublish_guards,['expected_working_revision'=>1,'expected_active_revision'=>0,'idempotency_key'=>'unpublish-person-approve','status'=>'approved']));
$unpublish('transition',array_merge($unpublish_guards,['expected_working_revision'=>2,'expected_active_revision'=>0,'idempotency_key'=>'unpublish-person-activate','status'=>'activate']));
domain_person(false);
$unpublish_refused=$unpublish('transition',array_merge($unpublish_guards,['expected_working_revision'=>2,'expected_active_revision'=>1,'idempotency_key'=>'unpublish-model','status'=>'unpublish']));
$assert(is_wp_error($unpublish_refused)&&'translation_person_version_present'===$unpublish_refused->get_error_code(),'A token cannot unpublish a person\'s live text');
$unpublish_replaced=$unpublish('transition',array_merge($unpublish_guards,['expected_working_revision'=>2,'expected_active_revision'=>1,'idempotency_key'=>'unpublish-model-replace','status'=>'unpublish','replace_person_version'=>true]));
$assert(!is_wp_error($unpublish_replaced)&&null===$unpublish_replaced['translations']['pl']['active']&&null!==$unpublish_db->versions[0]['replaced_at'],'replace_person_version allows the unpublish and keeps the version');
domain_person(true);
$person_own=$unpublish('save_draft',array_merge($unpublish_guards,['expected_working_revision'=>2,'idempotency_key'=>'person-own-save','html'=>'<p>Osoba B</p>']));
$assert(!is_wp_error($person_own)&&'person'===$person_own['translations']['pl']['working']['written_as'],'A person is not refused their own working text');

$drift_db=new TranslationDomainDB();$drift_source=new TranslationDomainSource();$drift_service=new IARF_Activity_Translation_Service($drift_db,$drift_source);
$drift_base=['activity_id'=>33,'source_language'=>'en','target_language'=>'pl'];
$drift_guards=array_intersect_key($drift_source->snapshot(33,'en',7),array_flip(['source_hash','binding_hash','context_hash']));
$drift=static function(string $action,array $extra)use($drift_service,$drift_base){return $drift_service->execute($action,array_merge($drift_base,$extra),7);};
domain_person(true);
$drift('save_draft',array_merge($drift_guards,['expected_working_revision'=>0,'idempotency_key'=>'drift-person-save','html'=>'<p>Osoba</p>']));
$drift('transition',array_merge($drift_guards,['expected_working_revision'=>1,'expected_active_revision'=>0,'idempotency_key'=>'drift-person-approve','status'=>'approved']));
$drift('transition',array_merge($drift_guards,['expected_working_revision'=>2,'expected_active_revision'=>0,'idempotency_key'=>'drift-person-activate','status'=>'activate']));
$drift_source->body='<p>Hello again</p>';
$drift_new=array_intersect_key($drift_source->snapshot(33,'en',7),array_flip(['source_hash','binding_hash','context_hash']));
domain_person(false);
$drift_unpublish=$drift('transition',array_merge($drift_new,['expected_working_revision'=>2,'expected_active_revision'=>1,'idempotency_key'=>'drift-model-unpublish','status'=>'unpublish']));
$assert(!is_wp_error($drift_unpublish)&&null===$drift_unpublish['translations']['pl']['active'],'A passage whose English changed is not protected');

// A version insert binds its text; a literal percent or %s cannot become a placeholder.
$percent_db=new TranslationDomainDB();$percent_source=new TranslationDomainSource();$percent_service=new IARF_Activity_Translation_Service($percent_db,$percent_source);
$percent_base=['activity_id'=>34,'source_language'=>'en','target_language'=>'pl'];
$percent_guards=array_intersect_key($percent_source->snapshot(34,'en',7),array_flip(['source_hash','binding_hash','context_hash']));
$percent=static function(string $action,array $extra)use($percent_service,$percent_base){return $percent_service->execute($action,array_merge($percent_base,$extra),7);};
domain_person(true);
$percent_save=$percent('save_draft',array_merge($percent_guards,['expected_working_revision'=>0,'idempotency_key'=>'percent-save','html'=>'<p>100% i %s oraz %d</p>']));
$assert(!is_wp_error($percent_save),'a translation with percent signs saves');
$percent('transition',array_merge($percent_guards,['expected_working_revision'=>1,'expected_active_revision'=>0,'idempotency_key'=>'percent-approve','status'=>'approved']));
$percent_active=$percent('transition',array_merge($percent_guards,['expected_working_revision'=>2,'expected_active_revision'=>0,'idempotency_key'=>'percent-activate','status'=>'activate']));
$assert(!is_wp_error($percent_active)&&'<p>100% i %s oraz %d</p>'===$percent_db->versions[0]['html'],'a version insert keeps literal percent text');

// The same text after an English change is a real save bound to the new English.
$same_db=new TranslationDomainDB();$same_source=new TranslationDomainSource();$same_service=new IARF_Activity_Translation_Service($same_db,$same_source);
$same_base=['activity_id'=>35,'source_language'=>'en','target_language'=>'pl'];
$same_guards=array_intersect_key($same_source->snapshot(35,'en',7),array_flip(['source_hash','binding_hash','context_hash']));
$same=static function(string $action,array $extra)use($same_service,$same_base){return $same_service->execute($action,array_merge($same_base,$extra),7);};
domain_person(false);
$same('save_draft',array_merge($same_guards,['expected_working_revision'=>0,'idempotency_key'=>'same-first','html'=>'<p>Same</p>']));
$same_source->body='<p>Hello again</p>';
$same_new=array_intersect_key($same_source->snapshot(35,'en',7),array_flip(['source_hash','binding_hash','context_hash']));
$same_again=$same('save_draft',array_merge($same_new,['expected_working_revision'=>1,'idempotency_key'=>'same-second','html'=>'<p>Same</p>']));
$assert(!is_wp_error($same_again)&&2===$same_again['working_revision'],'the same text after an English change is a real activity save');
$same_state=json_decode($same_db->heads['35:pl']['state_json'],true,64,JSON_THROW_ON_ERROR);
$assert($same_new['source_hash']===$same_state['working']['source_hash'],'the re-saved working text is bound to the new English');
$assert(IARF_Translation_Record::unit_hashes('activity',['body'=>'<p>Hello again</p>'])==$same_state['working']['unit_hashes'],'the re-saved working text fingerprints the new English');

// A titled root post: the one native `title` key walks source, draft, activation and view; a title edit withholds only the title.
$title_db=new TranslationDomainDB();$title_source=new TranslationDomainSource();$title_source->title='Hello topic';$title_service=new IARF_Activity_Translation_Service($title_db,$title_source);
$title_base=['activity_id'=>41,'source_language'=>'en','target_language'=>'pl'];
$title_guards=array_intersect_key($title_source->snapshot(41,'en',7),array_flip(['source_hash','binding_hash','context_hash']));
domain_person(false);
$title_run=static function(string $action,array $extra)use($title_service,$title_base){return $title_service->execute($action,array_merge($title_base,$extra),7);};
$assert(!is_wp_error($title_run('save_draft',array_merge($title_guards,['expected_working_revision'=>0,'idempotency_key'=>'title-save','html'=>'<p>Cześć</p>','title'=>'Temat powitania']))),'A titled draft with a translated title was refused');
$assert(!is_wp_error($title_run('transition',array_merge($title_guards,['expected_working_revision'=>1,'expected_active_revision'=>0,'idempotency_key'=>'title-approve','status'=>'approved']))),'A titled draft was not approved');
$assert(!is_wp_error($title_run('transition',array_merge($title_guards,['expected_working_revision'=>2,'expected_active_revision'=>0,'idempotency_key'=>'title-activate','status'=>'activate']))),'A titled draft was not activated');
$title_view=$title_service->resolve_for_view([41],'pl',7);
$assert('<p>Cześć</p>'===($title_view[41]['html']??null)&&'Temat powitania'===($title_view[41]['title']??null),'The view serves the translated title from the source title key');
$title_source->title='Other topic';
$title_view=$title_service->resolve_for_view([41],'pl',7);
$assert('<p>Cześć</p>'===($title_view[41]['html']??null)&&!isset($title_view[41]['title']),'A stored title edit withholds the title but keeps the body live');
$untitled_source=new TranslationDomainSource();$untitled_service=new IARF_Activity_Translation_Service(new TranslationDomainDB(),$untitled_source);
$untitled_guards=array_intersect_key($untitled_source->snapshot(42,'en',7),array_flip(['source_hash','binding_hash','context_hash']));
$unexpected_title=$untitled_service->execute('save_draft',array_merge(['activity_id'=>42,'source_language'=>'en','target_language'=>'pl'],$untitled_guards,['expected_working_revision'=>0,'idempotency_key'=>'unexpected-title','html'=>'<p>Cześć</p>','title'=>'Temat']),7);
$assert(is_wp_error($unexpected_title)&&'translation_title_invalid'===$unexpected_title->get_error_code(),'A title sent for an untitled post was admitted');

echo json_encode(['status'=>'passed','checks'=>$checks,'scope'=>'SQL-aware state and owned transaction controls; no native DB/sanitizer claim'],JSON_THROW_ON_ERROR)."\n";
