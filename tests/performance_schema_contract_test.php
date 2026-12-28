<?php

declare(strict_types=1);

$root = dirname(__DIR__);

$checks = [
    'chat message pagination index' => [
        'file' => 'wp-content/plugins/iarf-network/inc/chat-core.php',
        'pattern' => '/KEY\s+thread_id_id\s*\(\s*thread_id\s*,\s*id\s*\)/i',
    ],
    'chat last-message index' => [
        'file' => 'wp-content/plugins/iarf-network/inc/chat-core.php',
        'pattern' => '/KEY\s+thread_created\s*\(\s*thread_id\s*,\s*created_at\s*\)/i',
    ],
    'poll public lookup index' => [
        'file' => 'wp-content/plugins/iarf-network/inc/polls-core.php',
        'pattern' => '/KEY\s+slug_token\s*\(\s*slug\s*,\s*token\s*\)/i',
    ],
    'poll token uniqueness matches the deployed schema' => [
        'file' => 'wp-content/plugins/iarf-network/inc/polls-core.php',
        'pattern' => '/UNIQUE\s+KEY\s+token\s*\(\s*token\s*\)/i',
    ],
    'poll participant lookup index' => [
        'file' => 'wp-content/plugins/iarf-network/inc/polls-core.php',
        'pattern' => '/KEY\s+poll_participant\s*\(\s*poll_id\s*,\s*participant_key\s*\)/i',
    ],
    'poll vote user index' => [
        'file' => 'wp-content/plugins/iarf-network/inc/polls-core.php',
        'pattern' => '/KEY\s+poll_user\s*\(\s*poll_id\s*,\s*user_id\s*\)/i',
    ],
    'meetings artifact ordering index' => [
        'file' => 'wp-content/plugins/iarf-network/inc/meetings-core.php',
        'pattern' => '/KEY\s+meeting_sort\s*\(\s*meeting_id\s*,\s*sort_order\s*,\s*id\s*\)/i',
    ],
    'meetings one-time backfill guard' => [
        'file' => 'wp-content/plugins/iarf-network/inc/meetings-core.php',
        'pattern' => '/IARF_GROUP_MEETINGS_DB_VERSION/',
    ],
    'lms course catalog index' => [
        'file' => 'wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php',
        'pattern' => '/KEY\s+status_created\s*\(\s*status\s*,\s*created_at\s*\)/i',
    ],
    'lms enrollment course status index' => [
        'file' => 'wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php',
        'pattern' => '/KEY\s+course_status\s*\(\s*course_id\s*,\s*status\s*\)/i',
    ],
    'lms legacy migration version guard' => [
        'file' => 'wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php',
        'pattern' => '/version_compare\s*\(\s*\$current_version\s*,\s*[\'"]1\.4\.0[\'"]\s*,\s*[\'"]<[\'"]\s*\)/',
    ],
    'notification delivery idempotency key' => [
        'file' => 'wp-content/plugins/iarf-network/inc/notifications/delivery.php',
        'pattern' => '/PRIMARY KEY\s+\(\s*source_type\s*,\s*source_id\s*,\s*recipient_id\s*,\s*channel\s*\)/i',
    ],
    'notification retry scan index' => [
        'file' => 'wp-content/plugins/iarf-network/inc/notifications/delivery.php',
        'pattern' => '/KEY\s+status_updated\s*\(\s*status\s*,\s*updated_at\s*\)/i',
    ],
    'notification schema version guard' => [
        'file' => 'wp-content/plugins/iarf-network/inc/notifications/delivery.php',
        'pattern' => '/IARF_NOTIFICATION_DELIVERY_DB_VERSION/',
    ],
];

$failures = [];

foreach ($checks as $name => $check) {
    $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $check['file']);
    $contents = is_file($path) ? file_get_contents($path) : false;

    if ($contents === false || !preg_match($check['pattern'], $contents)) {
        $failures[] = $name . ' missing in ' . $check['file'];
    }
}

if ($failures) {
    fwrite(STDERR, "Schema performance contract failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Schema performance contract passed (" . count($checks) . " checks).\n";
