<?php
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
$hooks=[]; $policy_calls=[]; $policy_result=false;
function add_filter($name,$callback,$priority=10,$args=1) { $GLOBALS['hooks'][$name]=[$callback,$priority,$args]; }
if (!in_array('--missing-policy',$argv,true)) {
    function iarf_user_can_view_activity($activity,$user) {
        $GLOBALS['policy_calls'][]=[$activity,$user];
        if ($GLOBALS['policy_result'] instanceof Throwable) throw $GLOBALS['policy_result'];
        return $GLOBALS['policy_result'];
    }
}
class WP_REST_Request {
    public function __construct(private string $method,private string $route){}
    public function get_method(){return $this->method;}
    public function get_route(){return $this->route;}
}
class WP_REST_Response {
    public array $headers=['Vary'=>'Origin'];
    public function __construct(private int $status=200){}
    public function get_status(){return $this->status;}
    public function header($name,$value,$replace=true){$this->headers[$name]=!$replace&&isset($this->headers[$name])?$this->headers[$name].', '.$value:$value;}
}
require dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/services/activity/class-activity-buddypress-read-adapter.php';
$checks=0;
$assert=static function($ok,$message)use(&$checks){++$checks;if(!$ok)throw new RuntimeException($message);};
$reply=(object)['id'=>11,'type'=>'activity_comment','item_id'=>10];
$root=(object)['id'=>10,'type'=>'activity_update'];
IARF_Activity_BuddyPress_Read_Adapter::register_hooks();
$assert($hooks['bp_activity_user_can_read'][1]===PHP_INT_MAX&&$hooks['bp_activity_user_can_read'][2]===3,'Native signature/priority');
$assert(!IARF_Activity_BuddyPress_Read_Adapter::can_read(false,7,$reply),'Native denial widened');
if (function_exists('iarf_user_can_view_activity')) {
    $policy_result=true;
    $assert(IARF_Activity_BuddyPress_Read_Adapter::can_read(true,0,$root),'Canonical public root denied');
    $policy_result=false;
    $assert(!IARF_Activity_BuddyPress_Read_Adapter::can_read(true,0,$root),'Canonical hidden site root bypassed');
} else {
    $assert(!IARF_Activity_BuddyPress_Read_Adapter::can_read(true,0,$root),'Missing root policy opened access');
}
$assert(!IARF_Activity_BuddyPress_Read_Adapter::can_read(true,0,$reply),'Anonymous denied root bypass');
if (function_exists('iarf_user_can_view_activity')) {
    $assert($policy_calls[count($policy_calls)-1]===[$reply,0],'BuddyPress hook identity argument order');
    $policy_result=true;
    $assert(IARF_Activity_BuddyPress_Read_Adapter::can_read(true,'7',$reply),'Canonical member/guest exception lost');
    $assert($policy_calls[count($policy_calls)-1]===[$reply,7],'Explicit native viewer not preserved');
    $policy_result=false;
    $assert(!IARF_Activity_BuddyPress_Read_Adapter::can_read(true,7,$reply),'Revoked root access bypassed');
    $policy_result=new RuntimeException('private policy diagnostic');
    $assert(!IARF_Activity_BuddyPress_Read_Adapter::can_read(true,7,$reply),'Policy failure opened access');
    $policy_result=(object)['error'=>'unavailable'];
    $assert(!IARF_Activity_BuddyPress_Read_Adapter::can_read(true,7,$reply),'Truthy error opened access');
}
foreach([-1,'not-a-user',null] as $actor)$assert(!IARF_Activity_BuddyPress_Read_Adapter::can_read(true,$actor,$reply),'Unproven actor accepted');
$assert(!IARF_Activity_BuddyPress_Read_Adapter::can_read(true,7,(object)['type'=>'activity_comment']),'Missing activity identity accepted');
$assert(!IARF_Activity_BuddyPress_Read_Adapter::can_read(1,7,$reply),'Unexpected native grant accepted');
$request=new WP_REST_Request('GET','/buddypress/v1/activity/11');
$response=new WP_REST_Response(401);
$assert(IARF_Activity_BuddyPress_Read_Adapter::denied_response($response,null,$request)===$response,'Response identity changed');
$assert(str_contains($response->headers['Cache-Control'],'no-store'),'Anonymous denial cacheable');
$assert($response->headers['Vary']==='Origin, Authorization, Cookie','Existing Vary lost');
foreach([[200,'GET','/buddypress/v1/activity/11'],[401,'GET','/buddypress/v1/activity'],[401,'POST','/buddypress/v1/activity/11'],[401,'GET','/other/v1/activity/11']] as [$status,$method,$route]){
    $response=new WP_REST_Response($status);
    IARF_Activity_BuddyPress_Read_Adapter::denied_response($response,null,new WP_REST_Request($method,$route));
    $assert(!isset($response->headers['Cache-Control']),'Unrelated cache policy changed');
}
echo json_encode(['status'=>'passed','checks'=>$checks,'missing_policy'=>!function_exists('iarf_user_can_view_activity'),'scope'=>'Native hook contract only; HTTP/native-root policy qualified separately'])."\n";
