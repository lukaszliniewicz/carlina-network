<?php
/** Plain text from rich HTML keeps a gap between paragraphs, list items and lines (notifications, topic lists, search). */
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
$GLOBALS['checks'] = 0;
function __($text, $domain = '') { return $text; }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function esc_url($value) { return esc_html($value); }
function home_url($path = '') { return 'https://example.test' . $path; }
function get_bloginfo($field = '') { return 'Test Network'; }
function get_option($key, $default = false) { return $default; }
function wp_strip_all_tags($content) { return strip_tags((string) $content); }
function strip_shortcodes($content) { return preg_replace('/\[[^\]]+\]/', '', (string) $content); }
function apply_filters($hook, $content, ...$args) { return $content; }
// WordPress's own trimming, reduced to what it does for English: strip tags, cut at whitespace.
function wp_trim_words($text, $num_words = 55, $more = null) {
    $words = preg_split('/[\n\r\t ]+/', trim(strip_tags((string) $text)), -1, PREG_SPLIT_NO_EMPTY);
    if (count($words) <= $num_words) return implode(' ', $words);
    return implode(' ', array_slice($words, 0, $num_words)) . ($more ?? '&hellip;');
}
function check(bool $ok, string $message): void {
    ++$GLOBALS['checks'];
    if (!$ok) {
        fwrite(STDERR, "Plain text test failed: {$message}\n");
        exit(1);
    }
}
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';

$cases = [
    'paragraphs' => ['<p>Bring a question to the conversation.</p><p>Suggested reading: chapter one.</p>', 'Bring a question to the conversation. Suggested reading: chapter one.'],
    'line breaks' => ['<p>Kyoto<br>Tokyo<br />Osaka</br>Nara</p>', 'Kyoto Tokyo Osaka Nara'],
    'lists and headings' => ['<h3>Before</h3><ul><li>Read</li><li>Reflect</li></ul>', 'Before Read Reflect'],
    'inline tags stay joined' => ['<p>re<em>ad</em>ing, <strong>bold</strong>.</p>', 'reading, bold.'],
    'entities and hard spaces' => ['<p>Tokyo &amp; Kyoto&nbsp;&nbsp;today&amp;nbsp;and tomorrow</p>', 'Tokyo & Kyoto today and tomorrow'],
    'unlisted tags are not split' => ['<p>A <b>bold</b> <picture>pic</picture>ture.</p>', 'A bold picture.'],
    'empty' => ['', ''],
];
foreach ($cases as $label => [$html, $expected]) {
    check(iarf_plain_text($html) === $expected, "{$label}: got \"" . iarf_plain_text($html) . '"');
}

// Encoded output is for text that still goes through WordPress's tag stripping.
check(iarf_plain_text('<p>a &lt;b&gt; tag</p><p>Tea &amp; cake</p>', false) === 'a &lt;b&gt; tag Tea &amp; cake', 'encoded output keeps entities and the paragraph gap');

// Topic lists: the excerpt of a post and the latest reply (class-activity-service.php).
$post = '<p>I have just finished a small shelf for the seedling pots, and it left me wondering how other gardeners find the time to build all of theirs.</p><p>What is in your shed at the moment?</p>';
check(iarf_plain_text_excerpt($post, 45) === 'I have just finished a small shelf for the seedling pots, and it left me wondering how other gardeners find the time to build all of theirs. What is in your shed at the moment?', 'topic excerpt keeps the gap between paragraphs: ' . iarf_plain_text_excerpt($post, 45));
check(iarf_plain_text_excerpt($post, 12) === 'I have just finished a small shelf for the seedling pots, and...', 'a cut excerpt ends with three dots: ' . iarf_plain_text_excerpt($post, 12));
check(iarf_plain_text_excerpt('<p>Philosophy &amp; Theology</p><p>&lt;b&gt; is bold</p>', 12) === 'Philosophy & Theology <b> is bold', 'entities are decoded after the cut, so an escaped tag survives as text');
check(iarf_plain_text_excerpt('', 12) === '', 'an empty post gives an empty excerpt (the caller substitutes its own label)');
check(iarf_plain_text_excerpt('<p>&#160;</p><p>&nbsp;</p>', 12) === '', 'a post of hard spaces gives an empty excerpt: "' . iarf_plain_text_excerpt('<p>&#160;</p><p>&nbsp;</p>', 12) . '"');
check(iarf_plain_text_excerpt('<p>Tea&#160;&#160;today</p>', 12) === 'Tea today', 'an encoded hard space inside the text becomes one space');
// Not UTF-8 (a damaged row): the text is kept, not emptied.
check(iarf_plain_text("<p>caf\xE9</p><p>open</p>", false) === "caf\xE9 open", 'invalid UTF-8 keeps its text');
check(iarf_clean_notification_snippet('<p>First paragraph.</p><p>Second paragraph.</p>') === 'First paragraph. Second paragraph.', 'activity snippets must keep a space between paragraphs');

echo 'Plain text tests passed (' . $GLOBALS['checks'] . " checks).\n";
