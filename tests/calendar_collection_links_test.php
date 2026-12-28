<?php
/**
 * Calendar collection items keep their links without per-item target hints.
 *
 * WordPress 6.7 computes targetHints for each item's self link by matching it
 * to its route and running every method's permission check, about 10 ms an
 * event on this site. The events controller builds the same `_links` itself
 * and skips that work. The real controller is loaded from a temporary copy
 * with its require_once lines stripped, as in the generic monthly test.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

$plugin_root = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
$calendar    = $plugin_root . '/inc/modules/events/calendar/includes';
$abspath     = rtrim(sys_get_temp_dir(), '/') . '/iarf-collection-links-' . bin2hex(random_bytes(6));
mkdir($abspath, 0777, true);

define('ABSPATH', $abspath . '/');

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        public $code;
        public $message;
        public $data;

        public function __construct($code = '', $message = '', $data = array())
        {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_code()
        {
            return $this->code;
        }

        public function get_error_message()
        {
            return $this->message;
        }

        public function get_error_data()
        {
            return $this->data;
        }
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing)
    {
        return $thing instanceof WP_Error;
    }
}
if (!function_exists('__')) {
    function __($text, $domain = null)
    {
        return $text;
    }
}
if (!function_exists('add_action')) {
    function add_action($hook, $callback = null, $priority = 10, $accepted = 1)
    {
        return true;
    }
}
if (!function_exists('add_filter')) {
    function add_filter($hook, $callback = null, $priority = 10, $accepted = 1)
    {
        return true;
    }
}
if (!class_exists('WP_REST_Controller')) {
    class WP_REST_Controller
    {
        protected $namespace;
        protected $rest_base;
        public $schema;
    }
}

require_once $calendar . '/rest-api/trait-iarf-cal-worship-series-revision.php';

if (!class_exists('IARF_Request_Idempotency_Store')) {
    class IARF_Request_Idempotency_Store
    {
    }
}
if (!class_exists('IARF_Request_Idempotency_Claim')) {
    class IARF_Request_Idempotency_Claim
    {
    }
}

$controller_source = (string) file_get_contents($calendar . '/rest-api/class-iarf-cal-rest-events-controller.php');
$controller_source = preg_replace('/^require_once .*$/m', '', $controller_source);
$controller_copy = $abspath . '/class-iarf-cal-rest-events-controller-harness.php';
file_put_contents($controller_copy, $controller_source);
require_once $controller_copy;


if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        private $data;
        private array $links = array();

        public function __construct($data = null)
        {
            $this->data = $data;
        }

        public function get_data()
        {
            return $this->data;
        }

        public function add_link(string $rel, string $href, array $attributes = array()): void
        {
            $this->links[$rel][] = array('href' => $href, 'attributes' => $attributes);
        }

        public function get_links(): array
        {
            return $this->links;
        }
    }
}

function collection_links_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Collection links failed: {$message}\n");
        exit(1);
    }
}

$controller = new IARF_Cal_REST_Events_Controller();
$response   = new WP_REST_Response(array('id' => 42, 'title' => 'Sunday service'));
$response->add_link('self', 'https://example.test/wp-json/iarf-cal/v1/events/42');
$response->add_link('collection', 'https://example.test/wp-json/iarf-cal/v1/events', array('embeddable' => true));
$item = $controller->prepare_response_for_collection($response);

collection_links_assert(42 === ($item['id'] ?? null) && 'Sunday service' === ($item['title'] ?? null), 'the item data must be unchanged');
collection_links_assert(
    array(
        'self'       => array(array('href' => 'https://example.test/wp-json/iarf-cal/v1/events/42')),
        'collection' => array(array('embeddable' => true, 'href' => 'https://example.test/wp-json/iarf-cal/v1/events')),
    ) === ($item['_links'] ?? null),
    'links must keep their relations, hrefs and attributes, without target hints: ' . json_encode($item['_links'] ?? null)
);
collection_links_assert('not a response' === $controller->prepare_response_for_collection('not a response'), 'a non-response passes through untouched');
$bare = $controller->prepare_response_for_collection(new WP_REST_Response(array('id' => 7)));
collection_links_assert(array('id' => 7) === $bare, 'an item without links gets no _links key');

echo "Collection links: all assertions passed\n";
