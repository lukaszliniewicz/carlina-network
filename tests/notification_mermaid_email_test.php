<?php
/** Mermaid must become email-safe links before body/history/preview stripping. */
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
$GLOBALS['checks'] = 0;
$GLOBALS['rows'] = [
    100 => ['id' => 100, 'type' => 'activity_update'],
    101 => ['id' => 101, 'type' => 'activity_comment', 'item_id' => 100],
];
#[AllowDynamicProperties]
class BP_Activity_Activity {
    public int $id = 0;
    public function __construct(int $id) { foreach ($GLOBALS['rows'][$id] ?? [] as $key => $value) $this->{$key} = $value; }
}
function __($text, $domain = '') { return $text; }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function esc_url($value) { return esc_html($value); }
function home_url($path = '') { return 'https://example.test' . $path; }
function get_bloginfo($field = '') { return $field === 'language' ? 'en' : 'Test Network'; }
function get_option($key, $default = false) { return $default; }
function get_theme_mod($key) { return 0; }
function wp_parse_args($args, $defaults) { return array_merge($defaults, $args); }
function wp_strip_all_tags($content) { return strip_tags((string) $content); }
function strip_shortcodes($content) { return preg_replace('/\[[^\]]+\]/', '', (string) $content); }
function wpautop($content) { return '<p>' . $content . '</p>'; }
function wp_kses_post($content) { return $content; }
function wp_specialchars_decode($content, $flags = ENT_QUOTES) { return html_entity_decode($content, $flags, 'UTF-8'); }
function bp_activity_get_meta($id, $key, $single = true) { return ''; }
function iarf_get_activity_attachments($id) { return []; }
function apply_filters($hook, $content, ...$args) { return str_replace('[free-library-activity-card id="7"]', $GLOBALS['figure'], $content); }
function check(bool $ok, string $message): void {
    ++$GLOBALS['checks'];
    if (!$ok) throw new RuntimeException($message);
}
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';

$source = "flowchart TD\n PRIVATE_SOURCE_A[One] --> PRIVATE_SOURCE_B[Two]";
$figure = '<figure class="iarf-mermaid"><div class="iarf-mermaid-header"><span>Diagram</span><strong class="iarf-mermaid-title">A diagram</strong></div><div class="iarf-mermaid-stage"><pre class="iarf-mermaid-source"><code class="language-mermaid">' . esc_html($source) . '</code></pre></div><figcaption>Caption</figcaption></figure>';
$GLOBALS['figure'] = $figure;
$forms = [
    'editor figure' => $figure,
    'markdown HTML' => '<pre><code class="language-mermaid">' . esc_html($source) . '</code></pre>',
    'single quoted classes' => "<pre class='extra mermaid'>" . esc_html($source) . '</pre>',
    'unquoted standalone code' => '<code class=language-mermaid>' . esc_html($source) . '</code>',
    'mixed case' => '<PRE><CODE class="LANGUAGE-MERMAID">' . esc_html($source) . '</CODE></PRE>',
    'shortcode' => '[iarf_mermaid title="Example"]' . $source . '[/iarf_mermaid]',
    'backtick fence' => "\n```mermaid\n" . $source . "\n```\n",
    'tilde fence' => "\n~~~mermaid\n" . $source . "\n~~~\n",
];
foreach ($forms as $label => $markup) {
    $content = '<p>Before: Łukasz &amp; friends.</p>' . "\n" . $markup . "\n" . '<p>After: still here.</p>';
    $html = iarf_enrich_email_content(101, $content);
    check(!str_contains($html, 'PRIVATE_SOURCE') && !str_contains($html, 'flowchart TD'), "$label: email must not expose Mermaid code.");
    check(substr_count($html, 'View diagram online') === 1, "$label: exactly one placeholder per diagram.");
    check(str_contains($html, 'https://example.test/network/activity/100/'), "$label: reply diagram links to its root discussion.");
    check(str_contains($html, 'Before: Łukasz') && str_contains($html, 'After: still here.'), "$label: surrounding content must survive.");
    $snippet = iarf_clean_notification_snippet($content);
    check(!str_contains($snippet, 'PRIVATE_SOURCE') && str_contains($snippet, 'Diagram (view online)'), "$label: subject and preheader snippets must not expose source.");
    $history = iarf_build_conversation_history_html([['id' => 101, 'activity_type' => 'activity_comment', 'name' => 'Member', 'content' => $content, 'date' => '14 September 2026']]);
    check(!str_contains($history, 'PRIVATE_SOURCE') && substr_count($history, 'View diagram online') === 1, "$label: history must replace diagrams BEFORE stripping tags.");
    check(str_contains($history, '/network/activity/100/'), "$label: history retains the activity deep link.");
}
$multiple = iarf_prepare_notification_diagrams($figure . '<p>Between</p>' . $figure, 100);
check(substr_count($multiple, 'View diagram online') === 2 && str_contains($multiple, '<p>Between</p>'), 'Multiple diagrams get independent placeholders.');
check(iarf_prepare_notification_diagrams($multiple, 100) === $multiple, 'Repeated email processing must be idempotent.');
$ordinary = '<p>Mermaid is discussed here.</p><pre><code class="language-php">echo "mermaid";</code></pre><figure class="photo">Photo</figure><code data-class="language-mermaid">Literal example</code>';
check(iarf_prepare_notification_diagrams($ordinary, 100) === $ordinary, 'Ordinary prose, code and figures must remain byte-for-byte unchanged.');
$large = '<p>Opening</p>' . str_replace(esc_html($source), esc_html(str_repeat($source . "\n", 1200)), $figure) . '<p>Ending</p>';
$large_html = iarf_prepare_notification_diagrams($large, 100);
check(!str_contains($large_html, 'PRIVATE_SOURCE') && str_contains($large_html, '<p>Opening</p>') && str_contains($large_html, '<p>Ending</p>'), 'Large diagrams must not truncate surrounding content or leak source.');
check(preg_last_error() === PREG_NO_ERROR, 'Large diagram processing must not exhaust PCRE limits.');
$expanded = iarf_render_notification_activity_content('[free-library-activity-card id="7"]', 100);
check(!str_contains($expanded, 'PRIVATE_SOURCE') && str_contains($expanded, 'View diagram online'), 'Diagrams introduced by activity/card filters must also be replaced.');
$chat_history = iarf_build_conversation_history_html([['id' => 101, 'name' => 'Member', 'content' => $figure, 'date' => '14 September 2026']]);
check(!str_contains($chat_history, '/network/activity/'), 'Unmarked chat IDs must not become unrelated activity links.');
$template = iarf_get_email_template(['title' => 'New reply', 'content' => $figure, 'link' => 'https://example.test/discussion']);
check(!str_contains($template, 'PRIVATE_SOURCE') && str_contains($template, 'href="https://example.test/discussion"'), 'The final template also protects callers that bypass activity enrichment.');
echo 'Mermaid notification email tests passed (' . $GLOBALS['checks'] . " checks).\n";
