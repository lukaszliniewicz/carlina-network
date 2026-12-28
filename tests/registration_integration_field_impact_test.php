<?php
/** Managed dynamic controls participate in candidate Native field impact analysis. */
require __DIR__ . '/profile_field_management_service_test.php';
$env=field_management_environment(true,true,true);
$definition=&$env['native']->definitions[42];$definition['native_type']='selectbox';$definition['supports_options']=true;
$definition['choices']=[['id'=>4201,'value'=>'one','order'=>1,'default'=>false],['id'=>4202,'value'=>'two','order'=>2,'default'=>false]];unset($definition);
$config=$env['configuration_store']->configuration;$config['schema_version']=2;
$data=IARF_Registration_Integration_Configuration::empty();
$data['controls']['custom.producer']=['kind'=>'single_choice','label'=>'Producer','help'=>'','choices'=>['ready'],'profile_outputs'=>['profile.name'],'output_revision'=>'1'];
$data['controls']['custom.pick']=['kind'=>'single_choice','label'=>'Pick','help'=>'','choices'=>[],'choice_source'=>['field_key'=>'profile.name','exclude_values'=>[]]];
$data['controls']['custom.after']=['kind'=>'text','label'=>'After','help'=>'','choices'=>[]];
$data['controls']['custom.last']=['kind'=>'text','label'=>'Last','help'=>'','choices'=>[]];
$data['transforms']['custom.producer']=['outputs'=>['profile.name'=>['cases'=>[],'default'=>['control_key'=>'custom.pick']]]];
$config['registration']['integrations']=$data;$env['configuration_store']->replace_configuration($config);
$admin=$env['service']->read_admin_state();
field_management_assert(!is_wp_error($admin)&&!array_key_exists('input_controls',$admin['integrations']['controls']['custom.producer']),'Computed compiler inputs remain outside public integration registry projections');
$form=field_management_form('profile.name');array_shift($form['sections'][0]['items']);
$form['sections'][0]['items']=array_merge($form['sections'][0]['items'],[
 ['id'=>'producer','kind'=>'control','control_key'=>'custom.producer','required'=>true],
 ['id'=>'pick','kind'=>'control','control_key'=>'custom.pick','required'=>true],
 ['id'=>'after','kind'=>'control','control_key'=>'custom.after','required'=>false,'when'=>['item_id'=>'pick','op'=>'eq','value'=>'one']],
 ['id'=>'last','kind'=>'control','control_key'=>'custom.last','required'=>false,'when'=>['item_id'=>'after','op'=>'eq','value'=>'ready']],
]);
$revision=$config['registration']['active_revision'];$env['snapshot_store']->snapshots[$revision]['composition']=$form;
[$config_revision,$native_signature,$original]=field_management_tokens($env['service'],'profile.name');
$policy=$env['policy'];$policy['choice_labels']=[['value'=>'one','label'=>'Current label']];$policy['retired_choices']=['two'];
$preview=$env['service']->preview_update('profile.name',['definition'=>null,'policy'=>$policy],$config_revision,$native_signature);
field_management_assert(!is_wp_error($preview)&&$preview['compatible'],'Current label and retirement candidate remains compatible');
field_management_assert($preview['impact']['active_form_items']===['producer','pick','after','last'],'Impact lists dynamic choice consumer, declared output producer, and transitive dependent items');
field_management_assert(in_array('The published registration form uses this field and will reflect these settings.',$preview['impact']['summary'],true)&&in_array('New selections of retired choices will be unavailable. Existing selections can be retained.',$preview['impact']['summary'],true),'Impact summary includes active registration and retired choice effects');
$policy['retired_choices']=['one','two'];
$empty=$env['service']->preview_update('profile.name',['definition'=>null,'policy'=>$policy],$config_revision,$native_signature);
field_management_assert(!is_wp_error($empty)&&!$empty['compatible'],'Candidate retiring every dynamic choice fails closed');
field_management_assert($env['configuration_store']->write_count===0&&$env['native']->update_calls===0,'Impact analysis performs no writes');
echo "Managed registration dynamic field impact fixtures passed.\n";
