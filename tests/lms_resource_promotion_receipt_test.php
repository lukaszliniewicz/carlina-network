<?php
/** Publication-only receipts must never bypass ordinary Library readers. */
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
class WP_Error {
    public function __construct(public string $code, public string $message = '', public array $data = []) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/lms/services/class-resource-publication-service.php';
$method = (new ReflectionClass(IARF_LMS_Resource_Publication_Service::class))->getMethod('promoted_delivery_from_receipt');
$assert = static function($condition,$message): void {
    if (!$condition) throw new RuntimeException($message);
};
$tracks = [
    ['id'=>93,'course_id'=>63,'entity_type'=>'attachment','entity_id'=>110,'role'=>'main','readiness_status'=>'ready','sources'=>[
        ['library_version_id'=>900,'readiness_status'=>'ready'],
        ['library_version_id'=>901,'readiness_status'=>'ready'],
        ['library_version_id'=>999,'readiness_status'=>'draft'],
    ]],
];
$receipt = ['media_track_versions'=>['93'=>[953,954]]];
$get = static fn($t,$r,$a=110,$s=901,$c=63) => $method->invoke(null,$a,$s,$c,$t,$r);
$assert(954 === $get($tracks,$receipt), 'Exact source row index must bind to its promoted version.');
$assert(953 === $get($tracks,$receipt,110,900), 'Multiple ready sources must map in original index order.');
$assert(is_wp_error($get($tracks,['media_track_versions'=>[]])), 'Missing receipt must fail closed.');
$assert(is_wp_error($get($tracks,['media_track_versions'=>['93'=>[954]]])), 'Truncated receipt must fail closed.');
$assert(is_wp_error($get($tracks,['media_track_versions'=>['93'=>[954,953]]],110,888)), 'Missing selected source must fail closed.');
$assert(is_wp_error($get($tracks,['media_track_versions'=>['93'=>[953,'954']]])), 'String projected version id must fail closed.');
$assert(is_wp_error($get($tracks,['media_track_versions'=>['93'=>[953,0]]])), 'Zero projected version id must fail closed.');
$assert(is_wp_error($get($tracks,$receipt,111)), 'Other attachment cannot reuse source receipt.');
$assert(is_wp_error($get($tracks,$receipt,110,901,64)), 'Other course cannot reuse source receipt.');
$twice = array_merge($tracks,[array_replace($tracks[0],['id'=>94])]);
$assert(is_wp_error($get($twice,['media_track_versions'=>['93'=>[953,954],'94'=>[955,956]]])), 'Multiple selected main sources must fail as ambiguous.');
echo "LMS promoted resource receipt regression passed.\n";
