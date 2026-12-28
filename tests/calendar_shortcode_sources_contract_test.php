<?php

function extract_function_definition($source, $function_name) {
    $tokens = token_get_all($source);
    $offset = 0;

    foreach ($tokens as $index => $token) {
        $token_text = is_array($token) ? $token[1] : $token;
        if (is_array($token) && T_FUNCTION === $token[0]) {
            $name_index = $index + 1;
            while (isset($tokens[$name_index]) && is_array($tokens[$name_index]) && T_WHITESPACE === $tokens[$name_index][0]) {
                $name_index++;
            }

            if (isset($tokens[$name_index]) && is_array($tokens[$name_index]) && T_STRING === $tokens[$name_index][0] && $function_name === $tokens[$name_index][1]) {
                $depth = 0;
                $body_started = false;
                $end_offset = $offset;

                for ($body_index = $index; isset($tokens[$body_index]); $body_index++) {
                    $body_token = $tokens[$body_index];
                    $body_text = is_array($body_token) ? $body_token[1] : $body_token;
                    $end_offset += strlen($body_text);

                    if ('{' === $body_token) {
                        $depth++;
                        $body_started = true;
                    } elseif ('}' === $body_token && $body_started) {
                        $depth--;
                        if (0 === $depth) {
                            return substr($source, $offset, $end_offset - $offset);
                        }
                    }
                }

                break;
            }
        }

        $offset += strlen($token_text);
    }

    throw new RuntimeException('Could not find function ' . $function_name . ' in production source.');
}

final class WP_Post {
    public $post_content;

    public function __construct($post_content) {
        $this->post_content = $post_content;
    }
}

function apply_filters($hook_name, $value) {
    if ('iarf_cal_shortcode_sources' !== $hook_name) {
        throw new RuntimeException('Unexpected filter hook: ' . $hook_name);
    }

    $GLOBALS['shortcode_filter_input'] = $value;
    $filter = $GLOBALS['shortcode_filter'];
    return is_callable($filter) ? $filter($value) : $value;
}

function iarf_cal_get_calendar_shortcode_modes($content) {
    $GLOBALS['parsed_sources'][] = $content;

    $source_modes = array(
        'post-carousel' => array('carousel'),
        'post-full' => array('normal'),
        'contributed-carousel' => array('carousel'),
        'contributed-full' => array('normal'),
    );

    return isset($source_modes[$content]) ? $source_modes[$content] : array();
}

$calendar_source = dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php';
$production_source = file_get_contents($calendar_source);
if (false === $production_source) {
    throw new RuntimeException('Could not read production source: ' . $calendar_source);
}

eval(extract_function_definition($production_source, 'iarf_cal_shortcode_modes_are_carousel_only'));
eval(extract_function_definition($production_source, 'iarf_cal_get_current_shortcode_modes'));

function expect_same($expected, $actual, $case_name) {
    if ($expected !== $actual) {
        throw new RuntimeException($case_name . ' failed: expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function run_case($post_content, $filter = null) {
    global $post;

    $post = null === $post_content ? null : new WP_Post($post_content);
    $GLOBALS['shortcode_filter'] = $filter;
    $GLOBALS['parsed_sources'] = array();
    $GLOBALS['shortcode_filter_input'] = null;

    return iarf_cal_get_current_shortcode_modes();
}

expect_same(array(), run_case(null), 'absent source');
expect_same(array(), $GLOBALS['shortcode_filter_input'], 'absent source reaches filter as empty list');

expect_same(array('carousel'), run_case('post-carousel'), 'post-only carousel');
expect_same(array('normal'), run_case('post-full'), 'post-only full');

expect_same(
    array('carousel'),
    run_case(null, function ($sources) {
        $sources[] = 'contributed-carousel';
        return $sources;
    }),
    'contributed carousel'
);

$mixed_modes = run_case('post-carousel', function ($sources) {
    $sources[] = 'contributed-full';
    return $sources;
});
expect_same(array('carousel', 'normal'), $mixed_modes, 'mixed sources merge modes');
expect_same(false, iarf_cal_shortcode_modes_are_carousel_only($mixed_modes), 'full mode wins for mixed sources');

expect_same(
    array('normal'),
    run_case('post-full', function ($sources) {
        $sources[] = 42;
        $sources[] = null;
        $sources[] = false;
        $sources[] = new stdClass();
        return $sources;
    }),
    'malformed source entries are ignored'
);

expect_same(
    array(),
    run_case('post-full', function () {
        return 'not-an-array';
    }),
    'malformed filter result is ignored'
);

expect_same(
    array('carousel'),
    run_case('post-carousel', function ($sources) {
        $sources[] = 'contributed-carousel';
        return $sources;
    }),
    'duplicate modes are removed'
);

echo "shortcode source contract passed\n";
