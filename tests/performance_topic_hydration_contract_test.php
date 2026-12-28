<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$file = 'wp-content/plugins/iarf-network/inc/services/class-activity-service.php';
$repositoryFile = 'wp-content/plugins/iarf-network/inc/services/class-activity-topic-repository.php';
$topicEndpointsFile = 'wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-topic-endpoints.php';
$path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file);
$repositoryPath = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $repositoryFile);
$topicEndpointsPath = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $topicEndpointsFile);
$contents = is_file($path) ? file_get_contents($path) : false;
$repository = is_file($repositoryPath) ? file_get_contents($repositoryPath) : false;
$topicEndpoints = is_file($topicEndpointsPath) ? file_get_contents($topicEndpointsPath) : false;

if ($contents === false || $repository === false || $topicEndpoints === false) {
    fwrite(STDERR, "Cannot read Activity topic projection sources.\n");
    exit(1);
}

$checks = [
    'topic row summary hydrator exists' => [ $contents, '/private\s+function\s+hydrate_topic_row_summaries\s*\(/' ],
    'topic root bulk fetch exists' => [ $repository, '/public\s+function\s+root_rows\s*\(/' ],
    'topic latest bulk fetch exists' => [ $repository, '/public\s+function\s+latest_rows\s*\(/' ],
    'topic fetches use unioned limited selects' => [ $repository, '/UNION\s+ALL/i' ],
];

$failures = [];

foreach ($checks as $name => [ $source, $pattern ]) {
    if (!preg_match($pattern, $source)) {
        $failures[] = $name;
    }
}

$functionRanges = [
    'get_group_topics' => 'get_shared_group_topic_thread',
    'get_tagged_topics' => 'get_all_tags',
    'get_global_topics' => 'delete_whole_topic',
];

foreach ($functionRanges as $function => $nextFunction) {
    $start = strpos($topicEndpoints, 'public function ' . $function);
    $end = strpos($topicEndpoints, 'public function ' . $nextFunction, $start ?: 0);

    if ($start === false || $end === false) {
        $failures[] = "{$function} range not found";
        continue;
    }

    $body = substr($topicEndpoints, $start, $end - $start);
    if (!preg_match('/hydrate_topic_row_summaries\s*\(/', $body)) {
        $failures[] = "{$function} does not use bulk topic hydration";
    }
    if (preg_match('/->get_row\s*\(/', $body)) {
        $failures[] = "{$function} still performs per-topic get_row queries";
    }
}

if ($failures) {
    fwrite(STDERR, "Topic hydration performance contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Topic hydration performance contract passed.\n";
