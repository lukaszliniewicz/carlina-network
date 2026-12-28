<?php
if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		return $text;
	}
}
require_once __DIR__ . '/fixtures/iarf_registration_composition.php';
/** Managed integrations, real catalogue projection, and legacy membership parity. */
require __DIR__ . '/fixtures/example-profile-preset-catalogue.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-configuration-codec.php';
$managed = Example_Profile_Preset::configuration($catalogue);
preset_assert(!is_wp_error($managed), 'Template resolves current semantic roles');
$managed_registry = IARF_Registration_Integration_Configuration::registry($registry, $managed);
$omitted_registry=IARF_Registration_Integration_Configuration::registry($registry,IARF_Registration_Integration_Configuration::empty());
preset_assert(is_wp_error($compiler->compile(iarf_test_registration_composition(),$catalogue,$omitted_registry)), 'Managed omission cannot fall back to cached legacy control definitions');
$managed_schema = $compiler->compile(iarf_test_registration_composition(), $catalogue, $managed_registry);
preset_assert(!is_wp_error($managed_schema), 'Managed template compiles existing V1 composition');
$altered=$managed;$altered['transforms']['iarf.membership']['outputs']['iarf.organisation']['default']=['literal'=>$literals['individual']];
$altered_schema=$compiler->compile(iarf_test_registration_composition(),$catalogue,IARF_Registration_Integration_Configuration::registry($registry,$altered));
preset_assert(!is_wp_error($altered_schema)&&$altered_schema['revision']!==$managed_schema['revision'],'Rule-only changes bind output revision and invalidate stale form schemas');
$canonical=$managed;$canonical['controls']=array_reverse($canonical['controls'],true);$canonical['transforms']=array_reverse($canonical['transforms'],true);
preset_assert(IARF_Registration_Integration_Configuration::hash($canonical)===IARF_Registration_Integration_Configuration::hash($managed),'Canonical hashes ignore object-map insertion order');
$managed_transformers = IARF_Registration_Integration_Configuration::transformers(['iarf.membership' => static fn() => ['wrong' => 'canary'], 'external.control' => static fn() => []], $managed);
preset_assert(isset($managed_transformers['external.control']), 'Unrelated external transformer survives');
(new ReflectionProperty($service, 'transformers'))->setValue($service, $managed_transformers);
$managed_context = ['schema' => $managed_schema, 'catalogue' => $catalogue, 'profile_outputs' => $outputs];
foreach ($branches as [$membership,$organisation,$chapter,$expected_org,$expected_chapter]) {
    $input = $base + ['membership' => $membership];
    if ($organisation !== null) $input['organisation'] = $organisation;
    if ($chapter !== null) $input['chapter'] = $chapter;
    $validated = $answers->validate($managed_schema, $catalogue, $input);
    preset_assert(!is_wp_error($validated), 'Managed answer branch validates');
    $profiles = $transform->invoke($service, $validated, $managed_context);
    preset_assert(!is_wp_error($profiles) && $profiles['iarf.organisation'] === $expected_org && $profiles['iarf.chapter'] === $expected_chapter, 'Managed branch preserves exact persisted values');
}
foreach ([['org','individual'],['chapter','invited'],['individual','invited'],['org','chapter','invited']] as $membership) {
    $input = $base + ['membership' => $membership];
    if (in_array('org',$membership,true)) $input['organisation'] = $data['organisations'][0];
    if (in_array('chapter',$membership,true)) $input['chapter'] = $data['chapters'][0];
    $validated = $answers->validate($managed_schema,$catalogue,$input);
    preset_assert(!is_wp_error($validated) && is_wp_error($transform->invoke($service,$validated,$managed_context)), 'Managed V1 admission preserves exclusive membership rejection');
}
preset_assert(is_wp_error($managed_transformers['iarf.membership'](['controls'=>['iarf.membership'=>[]]],$catalogue)), 'Empty producer fails closed');
$changed_catalogue = $catalogue;
$changed_catalogue['fields']['iarf.organisation']['choices'][] = ['id'=>98989,'value'=>'New affiliation','label'=>'Current label','order'=>-1,'is_default'=>false];
array_unshift($changed_catalogue['fields']['iarf.organisation']['choices'], array_pop($changed_catalogue['fields']['iarf.organisation']['choices']));
$changed_catalogue['fields']['iarf.organisation']['policy']['retired_choices'] = [$data['organisations'][0]];
$changed_schema = $compiler->compile(iarf_test_registration_composition(),$changed_catalogue,$managed_registry);
preset_assert(!is_wp_error($changed_schema), 'Candidate choices compile');
$compiled_org = $changed_schema['sections'][2]['items'][1];
preset_assert($compiled_org['choices'][0] === ['value'=>'New affiliation','label'=>'Current label'] && !in_array($data['organisations'][0],array_column($compiled_org['choices'],'value'),true), 'Add, label, order and retirement propagate from candidate field');
$changed_validated = $answers->validate($changed_schema,$changed_catalogue,$base+['membership'=>['org'],'organisation'=>'New affiliation']);
$changed_context = ['schema'=>$changed_schema,'catalogue'=>$changed_catalogue,'profile_outputs'=>$outputs];
$changed_profiles = is_wp_error($changed_validated) ? $changed_validated : $transform->invoke($service,$changed_validated,$changed_context);
preset_assert(!is_wp_error($changed_profiles) && $changed_profiles['iarf.organisation']==='New affiliation','New affiliation submits through ordinary output validator');
preset_assert(is_wp_error($answers->validate($changed_schema,$changed_catalogue,$base+['membership'=>['org'],'organisation'=>$data['organisations'][0]])), 'Retired affiliation rejects new submissions');
$missing = $catalogue;unset($missing['fields']['iarf.organisation']);
preset_assert(is_wp_error($compiler->compile(iarf_test_registration_composition(),$missing,$managed_registry)), 'Missing source fails closed');
$empty = $catalogue;$empty['fields']['iarf.organisation']['choices']=[];
preset_assert(is_wp_error($compiler->compile(iarf_test_registration_composition(),$empty,$managed_registry)), 'Empty source fails closed');
$duplicates = $catalogue;$duplicates['fields']['iarf.organisation']['choices'][]=$duplicates['fields']['iarf.organisation']['choices'][0];
preset_assert(is_wp_error($compiler->compile(iarf_test_registration_composition(),$duplicates,$managed_registry)), 'Duplicate source values fail closed');
$duplicate_roles = $catalogue;$duplicate_roles['fields']['duplicate.role']=$catalogue['fields']['iarf.organisation'];
preset_assert(is_wp_error(Example_Profile_Preset::configuration($duplicate_roles)), 'Ambiguous semantic roles reject migration');
$unknown = $managed;$unknown['controls']['iarf.organisation']['choice_source']['field_key']='unknown.source';
preset_assert(is_wp_error(IARF_Registration_Integration_Configuration::validate_catalogue($unknown,$catalogue)), 'Unknown descriptor field rejects even unused definitions');
foreach (['unknown-key','bad-ref','oversize','wrong-output','array-ref','wrong-op','unknown-value'] as $case) {
    $bad = $managed;
    if ($case==='unknown-key') $bad['transforms']['iarf.membership']['unsafe']='no';
    if ($case==='bad-ref') $bad['transforms']['iarf.membership']['outputs']['iarf.organisation']['default']=['control_key'=>'password'];
    if ($case==='oversize') $bad['transforms']['iarf.membership']['outputs']['iarf.organisation']['cases']=array_fill(0,17,$bad['transforms']['iarf.membership']['outputs']['iarf.organisation']['cases'][0]);
    if ($case==='wrong-output') $bad['transforms']['iarf.membership']['outputs']['unbound.field']=$bad['transforms']['iarf.membership']['outputs']['iarf.organisation'];
    if ($case==='array-ref') $bad['transforms']['iarf.membership']['outputs']['iarf.organisation']['cases'][0]['when']['control_key']=[];
    if ($case==='wrong-op') $bad['transforms']['iarf.membership']['outputs']['iarf.organisation']['cases'][0]['when']['op']='equals';
    if ($case==='unknown-value') $bad['transforms']['iarf.membership']['outputs']['iarf.organisation']['cases'][0]['when']['value']='canary';
    preset_assert(is_wp_error(IARF_Registration_Integration_Configuration::validate_catalogue($bad,$catalogue)), 'Malformed or incompatible transform rejected: '.$case);
}
$config = $store->read()['configuration'];$config['schema_version']=2;$config['registration']['integrations']=$managed;
$bundle=IARF_Profile_Configuration_Codec::export($config,$catalogue,iarf_test_registration_composition());
preset_assert(!is_wp_error($bundle) && $bundle['registration_integrations']===$managed && !str_contains(json_encode($bundle),'field_id'), 'Export contains declarative integrations without numeric IDs');
$destination=$catalogue;$map=[];
foreach($destination['fields'] as $key=>&$field){$field['source']['field_id']+=5000;$map[$key]=$field['source']['field_id'];}unset($field);
$unrelated = profile_foundation_config();$unrelated['bindings']['other.stable']=['provider'=>'buddypress','field_id'=>999999,'semantic_role'=>null];$unrelated['policies']['other.stable']=profile_foundation_policy();
$bound=IARF_Profile_Configuration_Codec::bind($bundle,$map,$destination,$unrelated);
preset_assert(!is_wp_error($bound)&&$bound['registration']['integrations']===$managed&&isset($bound['bindings']['other.stable'])&&$bound['bindings']['iarf.organisation']['field_id']===$map['iarf.organisation'],'Roundtrip binds distinct Native IDs and preserves unrelated stable bindings');
$encoded = (new ReflectionMethod($store,'encode_configuration'))->invoke($store,$bound);
$database->set_raw($encoded);
$read=$store->read();
preset_assert($read['ok']&&$read['configuration']['registration']['integrations']===$managed,'Stored JSON preserves managed object maps and exact rules');
$managed_without_preset=apply_filters('iarf_registration_integrations',['choice_sources'=>[],'controls'=>[],'consents'=>[]]);
preset_assert(!isset($managed_without_preset['transformers']['iarf.membership'])&&!isset($managed_without_preset['controls']['iarf.membership']),'Managed configuration bypasses legacy preset registry data path');
// Stable-key binding follows semantic roles even when no IARF field key is present.
$renamed=$catalogue;
foreach(['organisation'=>'custom.affiliation','chapter'=>'custom.local'] as $role=>$key){$renamed['fields'][$key]=$renamed['fields']['iarf.'.$role];unset($renamed['fields']['iarf.'.$role]);$renamed['fields'][$key]['field_key']=$key;}
$custom=Example_Profile_Preset::configuration($renamed);
preset_assert(!is_wp_error($custom)&&$custom['controls']['iarf.organisation']['choice_source']['field_key']==='custom.affiliation'&&$custom['controls']['iarf.membership']['profile_outputs']===['custom.affiliation','custom.local'],'Template uses semantic roles and arbitrary stable keys');
preset_assert($GLOBALS['profile_foundation_setter_calls']===[]&&$GLOBALS['profile_foundation_actions']===[],'Managed compilation and transformations never invoke setters');
// Condition inputs must exist even when a branch would otherwise skip them.
$conditional = $managed;
foreach (['custom.guard','custom.reject'] as $key) $conditional['controls'][$key] = ['kind'=>'single_choice','label'=>'Guard','help'=>'','choices'=>['yes','no']];
$conditional['transforms']['iarf.membership']['outputs']['iarf.organisation'] = [
    'cases'=>[
        ['when'=>['control_key'=>'iarf.membership','op'=>'contains','value'=>'invited'],'value'=>['literal'=>$literals['invited_organisation']]],
        ['when'=>['control_key'=>'custom.guard','op'=>'equals','value'=>'yes'],'value'=>['control_key'=>'iarf.organisation']],
    ],
    'default'=>['literal'=>$literals['chapter_only']],
];
$conditional['transforms']['iarf.membership']['reject_when'][] = ['all'=>[
    ['control_key'=>'iarf.membership','op'=>'contains','value'=>'org'],
    ['control_key'=>'custom.reject','op'=>'equals','value'=>'yes'],
]];
$conditional_registry = IARF_Registration_Integration_Configuration::registry($registry,$conditional);
preset_assert($conditional_registry['controls']['iarf.membership']['input_controls']===['custom.guard','custom.reject','iarf.membership'],'Compiler metadata deduplicates and sorts case and rejection condition inputs');
preset_assert($conditional_registry['controls']['iarf.membership']['value_controls']===['iarf.chapter','iarf.organisation'],'Controls read only as values are listed separately');
preset_assert(!isset($conditional['controls']['iarf.membership']['input_controls']),'Computed condition metadata does not mutate portable definitions');
preset_assert(is_wp_error($compiler->compile(iarf_test_registration_composition(),$catalogue,$conditional_registry)),'Omitting declared condition controls rejects compilation');
$unchecked_registry=$conditional_registry;$unchecked_registry['controls']['iarf.membership']['input_controls']=[];
$unchecked_schema=$compiler->compile(iarf_test_registration_composition(),$catalogue,$unchecked_registry);
preset_assert(!is_wp_error($unchecked_schema)&&is_wp_error($compiler->profile_outputs($unchecked_schema,$catalogue,$conditional_registry)),'Profile output revalidation independently rejects omitted condition controls');
$conditional_form=iarf_test_registration_composition();
foreach(['custom.guard','custom.reject'] as $index=>$key) $conditional_form['sections'][2]['items'][]=['id'=>'guard-'.$index,'kind'=>'control','control_key'=>$key,'required'=>true];
$conditional_schema=$compiler->compile($conditional_form,$catalogue,$conditional_registry);
preset_assert(!is_wp_error($conditional_schema),'Present condition controls permit ordinary compilation');
preset_assert(!is_wp_error($compiler->profile_outputs($conditional_schema,$catalogue,$conditional_registry)),'Profile output revalidation accepts complete condition inputs');
$missing_value_form=$conditional_form;
unset($missing_value_form['sections'][2]['items'][1]);
$missing_value_form['sections'][2]['items']=array_values($missing_value_form['sections'][2]['items']);
$missing_value_error=$compiler->compile($missing_value_form,$catalogue,$conditional_registry,[],true);
preset_assert(is_wp_error($missing_value_error)&&'This integration is unavailable.'===($missing_value_error->get_error_data()['errors']['membership']??null),'Strict compilation rejects a form without a control referenced as a transform value, at the producer item');
preset_assert(!is_wp_error($compiler->compile($missing_value_form,$catalogue,$conditional_registry)),'Lenient compilation keeps a published form without that control working');
$condition_transform=IARF_Registration_Integration_Configuration::transformers([],$conditional)['iarf.membership'];
$missing_case=$condition_transform(['controls'=>['iarf.membership'=>['invited'],'custom.reject'=>'no']],$catalogue);
preset_assert(is_wp_error($missing_case)&&$missing_case->get_error_code()==='registration_values_invalid','Missing later case input fails before first matching case can short-circuit');
$missing_reject=$condition_transform(['controls'=>['iarf.membership'=>['individual'],'custom.guard'=>'no']],$catalogue);
preset_assert(is_wp_error($missing_reject)&&$missing_reject->get_error_code()==='registration_values_invalid','Missing rejection input fails before a false conjunction can short-circuit');
$nonmatching=$condition_transform(['controls'=>['iarf.membership'=>['individual'],'custom.guard'=>'no','custom.reject'=>'no']],$catalogue);
preset_assert(!is_wp_error($nonmatching)&&$nonmatching['iarf.organisation']===$literals['chapter_only'],'Present nonmatching condition selects default and permits missing unselected value reference');
$portable_metadata=$conditional;$portable_metadata['controls']['iarf.membership']['input_controls']=[];
preset_assert(is_wp_error(IARF_Registration_Integration_Configuration::validate($portable_metadata)),'Internal condition metadata is rejected in persisted/public integration data');
foreach ([['custom.guard','custom.guard'],[123],array_fill(0,129,'custom.guard'),'custom.guard'] as $inputs) {
    $bad_registry=$conditional_registry;$bad_registry['controls']['iarf.membership']['input_controls']=$inputs;
    preset_assert(is_wp_error($compiler->compile($conditional_form,$catalogue,$bad_registry)),'Malformed internal condition metadata rejects compiler input');
}
$bad_registry=$conditional_registry;$bad_registry['controls']['custom.guard']['input_controls']=[];
preset_assert(is_wp_error($compiler->compile($conditional_form,$catalogue,$bad_registry)),'Condition metadata is accepted only on derived declarations');
$linked_help = [
    'controls' => [ 'custom.help' => [ 'kind' => 'text', 'label' => 'Help', 'help' => 'Read [the help](/help/).', 'choices' => [] ] ],
    'consents' => [ 'custom.privacy' => [ 'label' => 'Privacy', 'help' => 'Read [the policy](https://example.org/policy).' ] ],
    'transforms' => [],
];
preset_assert(!is_wp_error(IARF_Registration_Integration_Configuration::validate($linked_help)), 'Control and consent help accept valid relative and absolute links');
$linked_help['consents']['custom.privacy']['help'] = 'Read [the policy](http://example.org/policy).';
preset_assert(is_wp_error(IARF_Registration_Integration_Configuration::validate($linked_help)), 'Consent help rejects an insecure link target');
$linked_help['consents']['custom.privacy']['help'] = 'Read [the policy](/policy).';
$linked_help['controls']['custom.help']['help'] = 'Read [the help](relative/path).';
preset_assert(is_wp_error(IARF_Registration_Integration_Configuration::validate($linked_help)), 'Control help rejects a malformed link target');
$path_cases=[];
$bad=$managed;$bad['controls']['iarf.membership']['help']='Read [the page](relative/path).';$path_cases[]=[$bad,'controls.iarf.membership.help'];
$bad=$managed;$bad['controls']['iarf.membership']['choices'][4]='';$path_cases[]=[$bad,'controls.iarf.membership.choices.4'];
$bad=$managed;$bad['consents']['newsletter']['label']='';$path_cases[]=[$bad,'consents.newsletter.label'];
$bad=$managed;$bad['transforms']['iarf.membership']['outputs']['iarf.organisation']['cases'][2]['value']='not-a-value';$path_cases[]=[$bad,'transforms.iarf.membership.outputs.iarf.organisation.cases.2.value'];
$bad=$managed;$bad['transforms']['iarf.membership']['reject_when'][]=[];$path_cases[]=[$bad,'transforms.iarf.membership.reject_when.'.count($managed['transforms']['iarf.membership']['reject_when'])];
foreach($path_cases as [$invalid_data,$expected_path]){
    $path_error=IARF_Registration_Integration_Configuration::validate($invalid_data);
    preset_assert(is_wp_error($path_error)&&$expected_path===($path_error->get_error_data()['path']??null)&&str_contains($path_error->get_error_message(),'at '.$expected_path.'.'),'Integration validation names the faulting path: '.$expected_path);
}
$unresolved=$managed;$unresolved['controls']['iarf.organisation']['choice_source']['field_key']='unknown.source';
$catalogue_path_error=IARF_Registration_Integration_Configuration::validate_catalogue($unresolved,$catalogue);
preset_assert(is_wp_error($catalogue_path_error)&&'controls.iarf.organisation.choice_source.field_key'===($catalogue_path_error->get_error_data()['path']??null),'Catalogue validation names the unresolved source field');
echo "Managed registration integration configuration passed ($assertions assertions total).\n";
