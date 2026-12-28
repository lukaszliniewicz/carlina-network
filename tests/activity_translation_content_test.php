<?php
/** Native KSES + bounded DOM tests, without a database, HTTP or WordPress boot. */
declare(strict_types=1);
$core = '';
foreach (array((string) getenv('WP_CORE_PATH'), (string) getenv('HOME') . '/.cache/iarf-wp-core/7.1.3', '/var/www/html', '/usr/src/wordpress') as $candidate) {
    $candidate = rtrim($candidate, '/');
    if (str_ends_with($candidate, '/wp-includes')) $candidate = substr($candidate, 0, -strlen('/wp-includes'));
    if ('' !== $candidate && is_file($candidate . '/wp-includes/kses.php')) { $core = $candidate; break; }
}
if ('' === $core) { fwrite(STDERR, "FAIL activity translation content: no WordPress core found (WP_CORE_PATH, ~/.cache/iarf-wp-core/7.1.3, /var/www/html, /usr/src/wordpress).\n"); exit(1); }
define('ABSPATH',dirname(__DIR__).'/');
function apply_filters($hook,$value,...$args) { return $value; }
function did_action($hook): int { return 1; }
// PHP 8.4 array functions that kses calls; WordPress polyfills them in compat.php, which this loader does not boot (the declared floor is PHP 8.3).
if (!function_exists('array_any')) { function array_any(array $array, callable $callback): bool { foreach ($array as $key => $value) if ($callback($value, $key)) return true; return false; } }
if (!function_exists('array_all')) { function array_all(array $array, callable $callback): bool { foreach ($array as $key => $value) if (!$callback($value, $key)) return false; return true; } }
if (!function_exists('array_find')) { function array_find(array $array, callable $callback) { foreach ($array as $key => $value) if ($callback($value, $key)) return $value; return null; } }
if (!function_exists('array_find_key')) { function array_find_key(array $array, callable $callback) { foreach ($array as $key => $value) if ($callback($value, $key)) return $key; return null; } }
spl_autoload_register(static function(string $class)use($core):void { if(str_starts_with($class,'WP_HTML_')) { $file=$core.'/wp-includes/html-api/class-'.str_replace('_','-',strtolower($class)).'.php'; if(is_file($file))require_once $file; }});
if(is_file($core.'/wp-includes/class-wp-token-map.php'))require_once $core.'/wp-includes/class-wp-token-map.php';
if(is_file($core.'/wp-includes/html-api/html5-named-character-references.php'))require_once $core.'/wp-includes/html-api/html5-named-character-references.php';
require $core.'/wp-includes/kses.php';
final class WP_Error {
    public function __construct(private string $code='',private string $message='',private $data=null) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error($value):bool {return $value instanceof WP_Error;}
require dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/translation-v1/class-translation-contract-v1.php';
require dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/localization/class-activity-translation-content.php';
$checks=0;
$assert=static function(bool $ok,string $message)use(&$checks):void{++$checks;if(!$ok)throw new RuntimeException($message);};
$validate=static fn(string $source,string $target)=>IARF_Activity_Translation_Content::validate($source,$target);
$source='<p>Hello <strong>friend</strong>, <a href="https://example.org/a?x=1&amp;y=2" rel="nofollow">read</a>.</p><ul><li>One</li><li>Two</li></ul><blockquote>Quote</blockquote>';
$target='<p>Cześć <strong>przyjacielu</strong>, <a href="https://example.org/a?x=1&amp;y=2" rel="nofollow">czytaj</a>.</p><ul><li>Jeden</li><li>Dwa</li></ul><blockquote>Cytat</blockquote>';
$assert($target===$validate($source,$target),'Safe formatting/link translation rejected');
$assert(is_wp_error($validate($source,str_replace('example.org','evil.invalid',$target))),'URL changed');
$assert(is_wp_error($validate($source,str_replace('<strong>przyjacielu</strong>','przyjacielu',$target))),'Tag skeleton changed');
foreach (['<script>alert(1)</script>','<p onclick="x()">X</p>','<a href="javascript:alert(1)">X</a>','<a href="java&#x73;cript:alert(1)">X</a>','<!DOCTYPE html><p>X</p>','<!--x--><p>X</p>','<?php echo 1;?>','<iframe src="https://example.org"></iframe>','<p style="color:red">X</p>','<svg><script/></svg>'] as $unsafe) $assert(is_wp_error(IARF_Activity_Translation_Content::analyze($unsafe)),'Unsafe markup admitted: '.$unsafe);
$assert(is_wp_error($validate('<p>Hello @alice</p>','<p>Cześć @bob</p>')),'Text mention identity changed');
// A scoped analysis cache reuses exact markup only, inside one call, and never caches refusals.
$plain=IARF_Activity_Translation_Content::analyze($source);
$scoped_results=IARF_Activity_Translation_Content::with_analysis_cache(static function()use($source,$target,$validate,$assert){
    $first=IARF_Activity_Translation_Content::analyze($source);
    $assert($first===IARF_Activity_Translation_Content::analyze($source),'Scoped analysis differs on reuse');
    $assert($target===$validate($source,$target),'Scoped validation rejected safe target');
    $assert(is_wp_error($validate($source,str_replace('example.org','evil.invalid',$target))),'Scoped validation admitted changed URL');
    $assert(is_wp_error(IARF_Activity_Translation_Content::analyze('<script>x</script>'))&&is_wp_error(IARF_Activity_Translation_Content::analyze('<script>x</script>')),'Scoped cache admitted refused markup');
    $nested=IARF_Activity_Translation_Content::with_analysis_cache(static fn()=>IARF_Activity_Translation_Content::analyze($source));
    return [$first,$nested];
});
$assert($plain===$scoped_results[0]&&$plain===$scoped_results[1],'Scoped analysis differs from uncached analysis');
$scope=(new ReflectionClass(IARF_Activity_Translation_Content::class))->getProperty('scoped');
$assert(null===$scope->getValue(),'Analysis scope outlived its callback');
try{IARF_Activity_Translation_Content::with_analysis_cache(static function(){throw new RuntimeException('scoped failure');});$assert(false,'Scoped failure swallowed');}catch(RuntimeException $expected){$assert('scoped failure'===$expected->getMessage()&&null===$scope->getValue(),'Analysis scope survived a failure');}
$assert(is_wp_error($validate('<p><a href="/members/alice/" class="mention">@alice</a></p>','<p><a href="/members/alice/" class="mention">@bob</a></p>')),'Mention label changed');
$assert('<p>Tekst <code>echo "hi";</code></p>'===$validate('<p>Text <code>echo "hi";</code></p>','<p>Tekst <code>echo "hi";</code></p>'),'Code preservation refused');
$assert(is_wp_error($validate('<pre>hello\nworld</pre>','<pre>witaj\nworld</pre>')),'Pre text changed');
$assert('<p>Obraz<img src="https://example.org/a.png" alt="photo"></p>'===$validate('<p>Picture<img src="https://example.org/a.png" alt="photo"></p>','<p>Obraz<img src="https://example.org/a.png" alt="photo"></p>'),'Media identity preservation refused');
$assert(is_wp_error($validate('<p>A<img src="https://example.org/a.png"></p>','<p>B<img src="https://example.org/b.png"></p>')),'Media source changed');
// Link-preview cards keep their structure; only text nodes may change.
$card='<p>Read this</p><div class="my-3 border rounded-xl"><a href="https://example.org/a" target="_blank" rel="noopener noreferrer" class="block"><div class="aspect-video"><img src="https://example.org/i.jpg" class="w-full" alt="" /></div><div class="p-4 bg-white"><div class="text-xs">example.org</div><div class="font-bold">A title</div><div class="text-sm">A description</div></div></a></div>';
$card_target=str_replace(['Read this','A title','A description'],['Przeczytaj','Tytuł','Opis'],$card);
$assert($card_target===$validate($card,$card_target),'Link preview card translation rejected');
$assert(is_wp_error($validate($card,str_replace('https://example.org/a','https://evil.invalid/a',$card_target))),'Link preview href changed');
$mention='<p>Hi <span class="mention" data-type="mention" data-id="7" data-label="Ann">@Ann</span></p>';
$mention_target='<p>Cześć <span class="mention" data-type="mention" data-id="7" data-label="Ann">@Ann</span></p>';
$assert($mention_target===$validate($mention,$mention_target),'Mention span rejected');
$assert(is_wp_error($validate($mention,str_replace('@Ann','@Bob',$mention_target))),'Mention span text changed');
$typed_mention='<p><span data-type="mention" data-id="7">Ann</span></p>';
$assert(!is_wp_error($validate($typed_mention,$typed_mention)),'Typed mention without class rejected');
$assert(is_wp_error($validate($typed_mention,'<p><span data-type="mention" data-id="7">Bob</span></p>')),'data-type mention text not frozen');
$assert(is_wp_error(IARF_Activity_Translation_Content::analyze('<p><img src="https://example.org/i.jpg" data-iarf-viewer-url="javascript:alert(1)" alt=""></p>')),'Unsafe viewer URL admitted');
$assert(!is_wp_error(IARF_Activity_Translation_Content::analyze('<p><img src="https://example.org/i.jpg" data-iarf-viewer-url="https://example.org/view/1" data-iarf-download-url="https://example.org/a.jpg" data-iarf-attachment-id="4" data-iarf-media-kind="image" alt=""></p>')),'Safe attachment media attributes rejected');
$assert('<h3>Tytuł</h3><p>Opis</p>'===$validate('<h3>Title</h3><p>Body</p>','<h3>Tytuł</h3><p>Opis</p>'),'h3 rejected');
$figure='<figure><img src="https://example.org/i.jpg" alt=""><figcaption>A caption</figcaption></figure>';
$figure_target=str_replace('A caption','Podpis',$figure);
$assert($figure_target===$validate($figure,$figure_target),'figure/figcaption rejected');
$bp_source = "Hello <a class='bp-suggestions-mention' href='https://example.org/network/members/member/' rel='nofollow'>@member</a>.";
$bp_target = "Cześć <a class='bp-suggestions-mention' href='https://example.org/network/members/member/' rel='nofollow'>@member</a>.";
$assert($bp_target === $validate($bp_source, $bp_target), 'Native single-quoted BuddyPress mention rejected');
$assert(is_wp_error($validate($bp_source, str_replace('@member', 'hello @member', $bp_target))), 'Native BuddyPress mention label changed');
$assert(is_wp_error($validate($bp_source, str_replace('https://example.org/network/members/member/', 'javascript:alert(1)', $bp_target))), 'Sanitizer URL mutation admitted');
$assert(is_wp_error(IARF_Activity_Translation_Content::analyze("<a href='https://example.org' onclick='alert(1)'>Link</a>")), 'Sanitizer attribute stripping admitted');
$assert(is_wp_error(IARF_Activity_Translation_Content::analyze(str_repeat('x',262145))),'Byte limit not enforced');
$assert(is_wp_error(IARF_Activity_Translation_Content::analyze(str_repeat('<span>',34).'x'.str_repeat('</span>',34))),'DOM depth limit not enforced');
$assert(is_wp_error(IARF_Activity_Translation_Content::analyze("\xff")),'Invalid UTF8 admitted');
$assert('zh-Hant-TW'===IARF_Translation_Contract_V1::normalize_language('ZH-hant-tw'),'Language normalization');
$assert('pl-PL'===IARF_Translation_Contract_V1::normalize_language('pl-pl'),'Region normalization');
$assert(IARF_Translation_Contract_V1::fingerprint(['b'=>['z'=>1,'a'=>2],'a'=>3])===IARF_Translation_Contract_V1::fingerprint(['a'=>3,'b'=>['a'=>2,'z'=>1]]),'Canonical map order');
foreach (['','en_US','../en',str_repeat('a',36)] as $invalid) {try{IARF_Translation_Contract_V1::normalize_language($invalid);$assert(false,'Invalid language admitted');}catch(InvalidArgumentException $expected){$assert(true,'Invalid language');}}
try{IARF_Translation_Contract_V1::limits(['max_units'=>9]);$assert(false,'Limit expansion admitted');}catch(InvalidArgumentException $expected){$assert(true,'Limit expansion');}
$manifest=IARF_Translation_Contract_V1::manifest();$hash=$manifest['protocol_hash'];unset($manifest['protocol_hash']);
$assert(hash_equals($hash,IARF_Translation_Contract_V1::fingerprint($manifest)),'Manifest hash mismatch');
// The reviewed pin matches frontend/scripts/check-artifact.mjs. A sibling Site Platform
// checkout is optional evidence only (IARF_SITE_PLATFORM_ROOT); ordinary checks never need it.
$pinned='cc380f99a9dc1e3c9f0c1685f775ebceb4fc9cf27c9172196ea2ce02974e1f2f';
$assert(hash_file('sha256',dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/translation-v1/class-translation-contract-v1.php')===$pinned,'Pinned helper drift');
$canonical_root=rtrim((string)getenv('IARF_SITE_PLATFORM_ROOT'),'/');
if($canonical_root!==''){$canonical=$canonical_root.'/contracts/translation/v1/class-translation-contract-v1.php';$assert(is_file($canonical)&&hash_file('sha256',$canonical)===$pinned,'Canonical Site Platform helper differs from the reviewed pin');}
// The review helper is vendored byte for byte; Site Platform loads first on example.org.
$review_pinned='5e7bf8315ccf6e6b6e0b5144b17a190585f7c492038b5e4f137647dba55ddf3c';
$review_path=dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/review-v1/class-translation-review-v1.php';
$assert(is_file($review_path)&&hash_file('sha256',$review_path)===$review_pinned,'Pinned review helper drift');
if($canonical_root!==''){$canonical_review=$canonical_root.'/contracts/review/v1/class-translation-review-v1.php';$assert(is_file($canonical_review)&&hash_file('sha256',$canonical_review)===$review_pinned,'Canonical Site Platform review helper differs from the reviewed pin');}
// The appearance locale helper is vendored byte for byte; Site Platform loads first on example.org.
$locale_pinned='5da170289bfea01b540b313914bd302b00e0238ed40ef3e31d47f6e16aa62192';
$locale_path=dirname(__DIR__).'/wp-content/plugins/iarf-network/inc/appearance-v1/locale.php';
$assert(is_file($locale_path)&&hash_file('sha256',$locale_path)===$locale_pinned,'Pinned appearance locale helper drift');
if($canonical_root!==''){$canonical_locale=$canonical_root.'/contracts/appearance/v1/locale.php';$assert(is_file($canonical_locale)&&file_get_contents($canonical_locale)===file_get_contents($locale_path),'Canonical Site Platform appearance locale helper differs from the vendored copy');}
echo json_encode(['status'=>'passed','checks'=>$checks,'native_kses_sha256'=>hash_file('sha256',$core.'/wp-includes/kses.php'),'canonical_helper_checked'=>$canonical_root!=='','scope'=>'Native KSES and DOM/protocol only; no native DB/runtime claim'],JSON_THROW_ON_ERROR)."\n";
