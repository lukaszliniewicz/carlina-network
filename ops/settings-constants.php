<?php

/**
 * What docs/SETTINGS.md says about each IARF_ constant that the plugin reads or defines.
 *
 * ops/settings-doc-render.php finds the constants in the code and where they are read or defined. This file says what
 * each one is for. tests/settings_doc_contract_test.php fails when the code reads a constant that is not listed here,
 * when a listed one is no longer in the code, or when a group does not match the code.
 *
 * group: 'site' when the site sets the constant (wp-config.php or a must-use file); 'network' when the plugin defines
 * it for itself. secret: true for a secret; the page never shows a value.
 *
 * @return array<string, array{group: string, meaning: string, default?: string, secret?: bool}>
 */

return [
    // Settings the site sets.
    'IARF_CAL_CWEBP_BIN' => [
        'group' => 'site',
        'meaning' => 'Path to the cwebp program, which converts calendar pictures to WebP.',
        'default' => 'Empty: the Network tries /usr/bin/cwebp, /usr/local/bin/cwebp and cwebp on the path.',
    ],
    'IARF_CAL_DISABLE_PUBLIC_CACHE' => [
        'group' => 'site',
        'meaning' => 'Set to true to stop the calendar caching public event data.',
        'default' => 'Off: public calendar data is cached.',
    ],
    'IARF_CAL_PROTECTED_MEDIA_DIR' => [
        'group' => 'site',
        'meaning' => 'Folder that holds the protected copies of calendar event pictures.',
        'default' => 'The folder .iarf-calendar-media beside the WordPress folder.',
    ],
    'IARF_CALENDAR_ICS_UID_DOMAIN' => [
        'group' => 'site',
        'meaning' => 'Domain in the UID of meetings and events exported as ICS files.',
        'default' => 'The host name of the site.',
    ],
    'IARF_EMAIL_ALLOWED_FROM_DOMAINS' => [
        'group' => 'site',
        'meaning' => 'Domains that sender and reply addresses and list IDs may use. When defined, it replaces the filter iarf_email_allowed_from_domains.',
        'default' => 'Empty: any domain is allowed.',
    ],
    'IARF_EMAIL_BRAND_OVERRIDE' => [
        'group' => 'site',
        'meaning' => 'An array of brand values for e-mails (legal_name, postal_address, logo_url, support_email, preference_center_url). Its keys are placed over the saved brand values. When defined, it replaces the filter iarf_email_brand_override.',
        'default' => 'None: the saved brand values are used.',
    ],
    'IARF_EMAIL_DEFAULT_FROM_ADDRESS' => [
        'group' => 'site',
        'meaning' => 'Sender address of the default e-mail identity. Defining it keeps the sender address of an existing deployment.',
        'default' => 'wordpress@ followed by the host name of the site, when that name is valid; otherwise empty.',
    ],
    'IARF_EMAIL_DEFAULT_REPLY_TO' => [
        'group' => 'site',
        'meaning' => 'Fixed reply-to address of the default e-mail identity.',
        'default' => 'The sender address.',
    ],
    'IARF_EMAIL_IDENTITY_OVERRIDES' => [
        'group' => 'site',
        'meaning' => 'Overrides for sender identities, such as names and addresses. When defined, it replaces the filter iarf_email_identity_overrides.',
        'default' => 'None.',
    ],
    'IARF_EMAIL_MESSAGE_ID_DOMAIN' => [
        'group' => 'site',
        'meaning' => 'Host name in the Message-ID header of e-mails the Network sends.',
        'default' => 'The host name of the site.',
    ],
    'IARF_EMAIL_PROVIDER_EVENTS_ENABLED' => [
        'group' => 'site',
        'meaning' => 'Set to true to handle the delivery reports of the e-mail provider (bounces and complaints).',
        'default' => 'Off.',
    ],
    'IARF_EMAIL_REPLY_ACCEPTED_DOMAINS' => [
        'group' => 'site',
        'meaning' => 'Other domains whose reply addresses are still accepted. When defined, it replaces the filter iarf_email_reply_accepted_domains.',
        'default' => 'None.',
    ],
    'IARF_EMAIL_REPLY_CURRENT_DOMAIN' => [
        'group' => 'site',
        'meaning' => 'Domain of new reply-by-e-mail addresses. Defining it switches reply-by-e-mail on for that domain.',
        'default' => 'Empty: reply-by-e-mail is off.',
    ],
    'IARF_EMAIL_SETTINGS_OVERRIDE' => [
        'group' => 'site',
        'meaning' => 'An array merged over the saved e-mail settings. When defined, it replaces the filter iarf_email_settings_override.',
        'default' => 'None: the saved settings are used.',
    ],
    'IARF_EMAIL_UNSUBSCRIBE_ENABLED' => [
        'group' => 'site',
        'meaning' => 'Set to false to leave the one-click unsubscribe headers and links out of optional e-mails. When defined, it takes precedence over the filter iarf_email_unsubscribe_enabled.',
        'default' => 'On (true).',
    ],
    'IARF_EMAIL_SCHEMA_AUTO_BOOTSTRAP' => [
        'group' => 'site',
        'meaning' => 'Set to true to let the Network create the e-mail tables on its own. It has no effect while IARF_EMAIL_SCHEMA_MANAGED is true.',
        'default' => 'Off.',
    ],
    'IARF_EMAIL_SCHEMA_MANAGED' => [
        'group' => 'site',
        'meaning' => 'Set to true when the site manages the e-mail tables itself, with the CLI commands after its own backup. The Network then does not change those tables on its own.',
        'default' => 'Off.',
    ],
    'IARF_NETWORK_SCHEMA_MANAGED' => [
        'group' => 'site',
        'meaning' => 'Set to true when the site manages the Network\'s database tables itself. The Network then keeps the manual upgrade commands in charge and changes nothing by itself.',
        'default' => 'Off.',
    ],
    'IARF_GOOGLE_CLIENT_ID' => [
        'group' => 'site',
        'meaning' => 'Google OAuth client ID for sign-in with Google.',
        'default' => 'Empty. Google sign-in is off until both Google constants are set and the saved Google sign-in setting (option iarf_google_identity_v1) is on.',
    ],
    'IARF_GOOGLE_CLIENT_SECRET' => [
        'group' => 'site',
        'meaning' => 'Google OAuth client secret for sign-in with Google.',
        'default' => 'Empty. See IARF_GOOGLE_CLIENT_ID.',
        'secret' => true,
    ],
    'IARF_GROUP_CONTACTS_HMAC_KEY' => [
        'group' => 'site',
        'meaning' => 'Key for the keyed hashes of suppressed group contact addresses. It stays outside the database.',
        'default' => 'A key derived from the AUTH_KEY salt of the site. Without either key, nothing can be suppressed.',
        'secret' => true,
    ],
    'IARF_MEETING_ICS_UID_PREFIX' => [
        'group' => 'site',
        'meaning' => 'Prefix of the UID of meetings in ICS calendar files. It is lower-cased.',
        'default' => 'meeting',
    ],
    'IARF_NETWORK_DELETE_DATA_ON_UNINSTALL' => [
        'group' => 'site',
        'meaning' => 'Set to true to drop the plugin\'s tables when the plugin is deleted. Only the value true does it.',
        'default' => 'Off: the tables stay. Settings, uploaded files and BuddyPress content stay in any case.',
    ],
    'IARF_NETWORK_MEDIA_ENCRYPTION_KEY' => [
        'group' => 'site',
        'meaning' => 'The key that encrypts protected media files: 32 bytes (XChaCha20-Poly1305), written as base64. Use IARF_NETWORK_MEDIA_ENCRYPTION_KEYS to keep several keys.',
        'default' => 'None. The Network then creates a key on first use and keeps it in the options table (iarf_network_media_encryption_keys). A key defined here is used in its place.',
        'secret' => true,
    ],
    'IARF_NETWORK_MEDIA_ENCRYPTION_KEYS' => [
        'group' => 'site',
        'meaning' => 'Several media encryption keys, as an array from key ID to base64 key. The current key is the one named by IARF_NETWORK_MEDIA_ENCRYPTION_KEY_ID.',
        'default' => 'None. See IARF_NETWORK_MEDIA_ENCRYPTION_KEY.',
        'secret' => true,
    ],
    'IARF_NETWORK_MEDIA_ENCRYPTION_KEY_ID' => [
        'group' => 'site',
        'meaning' => 'ID of the current media encryption key. It is sanitised as a WordPress key: lower-case letters, digits, underscores and hyphens.',
        'default' => 'With several keys, the first key of IARF_NETWORK_MEDIA_ENCRYPTION_KEYS; a single key without an ID is named configured.',
    ],
    'IARF_NETWORK_MEDIA_PRIVATE_DIR' => [
        'group' => 'site',
        'meaning' => 'Folder for the protected media originals.',
        'default' => 'The folder .iarf-network-media beside the WordPress folder (see docs/INSTALL.md).',
    ],
    'IARF_NETWORK_MEDIA_WORK_DIR' => [
        'group' => 'site',
        'meaning' => 'Folder for derivatives and staging work of protected media.',
        'default' => 'The folder .iarf-network-media-work beside the WordPress folder.',
    ],
    'IARF_NETWORK_MEETING_STORAGE_DIR' => [
        'group' => 'site',
        'meaning' => 'Folder for meeting files as they are uploaded.',
        'default' => 'The folder .iarf-network-meetings beside the WordPress folder.',
    ],
    'IARF_NETWORK_MEDIA_STORAGE_DRIVER' => [
        'group' => 'site',
        'meaning' => 'Storage driver to use first for media: local_private or encrypted_local. When the named driver is unavailable, media storage reports an error and does not fall back.',
        'default' => 'Empty: the first available driver of local_private and encrypted_local.',
    ],
    'IARF_RESVG_PATH' => [
        'group' => 'site',
        'meaning' => 'Path to the resvg program, which renders SVG pictures. The environment variable of the same name is used when this is empty.',
        'default' => 'Empty: resvg is looked up on the path, when the server allows the program to run.',
    ],
    'IARF_SAFE_HTTP_EGRESS_PROXY' => [
        'group' => 'site',
        'meaning' => 'Outgoing HTTP proxy for the requests the Network makes to other services.',
        'default' => 'None: requests are sent directly.',
    ],
    'IARF_SOCKET_REDIS_CHANNEL' => [
        'group' => 'site',
        'meaning' => 'Redis channel that the Network publishes realtime events to. The relay must read the same channel (its REDIS_CHANNEL). Letters, digits, colons, underscores and hyphens, up to 128 characters.',
        'default' => 'Empty: nothing is published.',
    ],
    'IARF_SOCKET_REDIS_DATABASE' => [
        'group' => 'site',
        'meaning' => 'Redis database number for the realtime events, from 0 to 15.',
        'default' => '0.',
    ],
    'IARF_SOCKET_REDIS_HOST' => [
        'group' => 'site',
        'meaning' => 'Host name or address of the Redis server for the realtime events.',
        'default' => 'None: without a valid host the realtime relay is not used.',
    ],
    'IARF_SOCKET_REDIS_PORT' => [
        'group' => 'site',
        'meaning' => 'Port of the Redis server for the realtime events.',
        'default' => '6379.',
    ],
    'IARF_SOCKET_REDIS_PUBLISH_USERNAME' => [
        'group' => 'site',
        'meaning' => 'Redis ACL user name that publishes the realtime events. Letters, digits, underscores and hyphens, up to 64 characters.',
        'default' => 'None: without it the realtime relay is not used.',
    ],
    'IARF_SOCKET_REDIS_PUBLISH_PASSWORD' => [
        'group' => 'site',
        'meaning' => 'Password of the Redis user that publishes the realtime events.',
        'default' => 'None: without it the realtime relay is not used.',
        'secret' => true,
    ],
    'IARF_SOCKET_STATUS_HASH' => [
        'group' => 'site',
        'meaning' => 'Redis hash that holds each member\'s online status. The Network reads it.',
        'default' => 'iarf:user_statuses',
    ],
    'IARF_SOCKET_URL' => [
        'group' => 'site',
        'meaning' => 'Address of the realtime relay (the Socket.IO server in socket-server/).',
        'default' => 'Empty: iarf_socket_url() returns an empty string.',
    ],
    'IARF_TRUSTED_PROXIES' => [
        'group' => 'site',
        'meaning' => 'Addresses or ranges of the reverse proxies whose forwarded client address (X-Forwarded-For) is trusted. A list, or a string separated by commas or spaces.',
        'default' => 'None: no forwarded address is trusted.',
    ],
    'IARF_TRUSTEE_DRIVE_GROUP_ID' => [
        'group' => 'site',
        'meaning' => 'ID of the group whose Google Drive folders the trustee search covers. When defined, it is the first choice of the filter iarf_network_trustee_drive_group_id.',
        'default' => '0: the group is found by its slug (see the filter iarf_network_trustee_drive_group_slugs).',
    ],
    'IARF_VAPID_PUBLIC_KEY' => [
        'group' => 'site',
        'meaning' => 'Public key of the key pair for web push notifications (VAPID). Web push needs both keys.',
        'default' => 'None: web push is not offered.',
    ],
    'IARF_VAPID_PRIVATE_KEY' => [
        'group' => 'site',
        'meaning' => 'Private key of the key pair for web push notifications (VAPID). Web push needs both keys.',
        'default' => 'None: web push is not offered.',
        'secret' => true,
    ],
    'IARF_ZOOM_HOST_USER' => [
        'group' => 'site',
        'meaning' => 'Zoom user who hosts the Network\'s meetings. When defined, it replaces the value saved in the option iarf_zoom_host_user.',
        'default' => 'None: the saved option is used, which is empty until it is set.',
    ],
    'IARF_SOCKET_JWT_SECRET' => [
        'group' => 'site',
        'meaning' => 'Signing secret for the member tokens that the realtime relay accepts.',
        'default' => 'None: the feature that needs it answers that the integration is not configured.',
        'secret' => true,
    ],
    'IARF_SOCKET_SERVICE_SECRET' => [
        'group' => 'site',
        'meaning' => 'Shared secret for the relay\'s authorisation requests to the Network.',
        'default' => 'None. See IARF_SOCKET_JWT_SECRET.',
        'secret' => true,
    ],
    'IARF_SOCKET_EVENT_SECRET' => [
        'group' => 'site',
        'meaning' => 'Shared secret that signs the events the Network sends to the relay.',
        'default' => 'None. See IARF_SOCKET_JWT_SECRET.',
        'secret' => true,
    ],
    'IARF_INBOUND_EMAIL_SERVICE_SECRET' => [
        'group' => 'site',
        'meaning' => 'Shared secret for signed requests from the inbound e-mail service (post by reply).',
        'default' => 'None. See IARF_SOCKET_JWT_SECRET.',
        'secret' => true,
    ],
    'IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET' => [
        'group' => 'site',
        'meaning' => 'Secret that signs the delivery reports the e-mail provider sends to the Network.',
        'default' => 'None. See IARF_SOCKET_JWT_SECRET.',
        'secret' => true,
    ],
    'IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET_NEXT' => [
        'group' => 'site',
        'meaning' => 'The next value of IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET, set while the secret is rotated.',
        'default' => 'None.',
        'secret' => true,
    ],
    'IARF_ZOOM_WEBHOOK_SECRET' => [
        'group' => 'site',
        'meaning' => 'Secret that checks the webhook calls Zoom sends to the Network.',
        'default' => 'None. See IARF_SOCKET_JWT_SECRET.',
        'secret' => true,
    ],
    'IARF_ZOOM_CLIENT_SECRET' => [
        'group' => 'site',
        'meaning' => 'Client secret of the Zoom app that the Network uses for meetings.',
        'default' => 'None. See IARF_SOCKET_JWT_SECRET.',
        'secret' => true,
    ],
    'IARF_PANDRATOR_TOKEN' => [
        'group' => 'site',
        'meaning' => 'Token for the Pandrator audio service, used when the Network works with it. Optional.',
        'default' => 'None. See IARF_SOCKET_JWT_SECRET.',
        'secret' => true,
    ],
    'IARF_CLOUDFLARE_ACCESS_CLIENT_ID' => [
        'group' => 'site',
        'meaning' => 'Cloudflare Access service token ID for the calls to Pandrator. Optional.',
        'default' => 'None. See IARF_SOCKET_JWT_SECRET.',
        'secret' => true,
    ],
    'IARF_CLOUDFLARE_ACCESS_CLIENT_SECRET' => [
        'group' => 'site',
        'meaning' => 'Cloudflare Access service token secret for the calls to Pandrator. Optional.',
        'default' => 'None. See IARF_SOCKET_JWT_SECRET.',
        'secret' => true,
    ],
    'IARF_DOCS_SYNC_SERVICE_SECRET' => [
        'group' => 'site',
        'meaning' => 'Shared secret for the signed requests of the documentation sync service (the Docs Viewer plugin).',
        'default' => 'None. See IARF_SOCKET_JWT_SECRET.',
        'secret' => true,
    ],
    'IARF_MEETING_ICS_SECRET' => [
        'group' => 'site',
        'meaning' => 'Secret that signs the links to meeting calendar (ICS) files.',
        'default' => 'None. See IARF_SOCKET_JWT_SECRET.',
        'secret' => true,
    ],

    // Constants the plugin defines for itself. A site has no reason to set them.
    'IARF_NETWORK_VERSION' => [ 'group' => 'network', 'meaning' => 'The Network\'s version. It must match the Version line of the plugin header; the extension contract test checks it.' ],
    'IARF_NETWORK_API' => [ 'group' => 'network', 'meaning' => 'Number of the extension API. A name listed in docs/EXTENDING.md keeps its meaning under the same number.' ],
    'IARF_NETWORK_REWRITE_RULES_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the Network\'s address rules, compared with the stored version.' ],
    'IARF_CAL_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the calendar module.' ],
    'IARF_CAL_PLUGIN_DIR' => [ 'group' => 'network', 'meaning' => 'Folder of the calendar module\'s files.' ],
    'IARF_CAL_PLUGIN_URL' => [ 'group' => 'network', 'meaning' => 'Address of the calendar module\'s files.' ],
    'IARF_CAL_NETWORK_MODULE' => [ 'group' => 'network', 'meaning' => 'Set to true when the calendar runs inside the Network.' ],
    'IARF_CAL_NETWORK_PLUGIN_FILE' => [ 'group' => 'network', 'meaning' => 'The Network\'s main plugin file, as the calendar module knows it.' ],
    'IARF_LOCALE_V1_HOOKS' => [ 'group' => 'network', 'meaning' => 'Set once the interface locale hooks are added, so that they are not added twice.' ],
    'IARF_MAIL_LOCALE_HOOKS' => [ 'group' => 'network', 'meaning' => 'Set once the mail locale hooks are added, so that they are not added twice.' ],
    'IARF_EMAIL_REPLY_CAPABILITY_DB_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the reply-by-e-mail capability table, compared by the upgrade command.' ],
    'IARF_WEBHOOK_EVENT_DB_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the webhook event table, compared by the upgrade command.' ],
    'IARF_ACTIVITY_POLLS_DB_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the polls tables, compared by the upgrade command.' ],
    'IARF_ANALYTICS_DB_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the analytics tables, compared by the upgrade command.' ],
    'IARF_CHAT_DB_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the chat tables, compared by the upgrade command.' ],
    'IARF_GROUP_HIERARCHY_DB_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the group hierarchy tables, compared by the upgrade command.' ],
    'IARF_GROUP_MEETINGS_DB_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the group meetings tables, compared by the upgrade command.' ],
    'IARF_NETWORK_MEDIA_DB_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the media tables, compared by the upgrade command.' ],
    'IARF_NOTIFICATION_DELIVERY_DB_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the notification delivery tables, compared by the upgrade command.' ],
    'IARF_TOPIC_ACCESS_DB_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the topic access tables, compared by the upgrade command.' ],
    'IARF_TOPICS_INDEX_DB_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the topic index tables, compared by the upgrade command.' ],
    'IARF_CHAT_INSTALL_STARTED_OPTION' => [ 'group' => 'network', 'meaning' => 'Name of the option that records that the chat tables\' installation has started.' ],
    'IARF_DIGEST_SCHEDULE_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the digest schedule.' ],
    'IARF_DIGEST_BATCH_SIZE' => [ 'group' => 'network', 'meaning' => 'Number of members a digest run reads in one batch.' ],
    'IARF_DIGEST_CHUNK_TIME_BUDGET' => [ 'group' => 'network', 'meaning' => 'Seconds one chunk of a digest run may spend on members. The filter iarf_digest_chunk_time_budget can change it.' ],
    'IARF_DIGEST_RUN_LOCK_TTL' => [ 'group' => 'network', 'meaning' => 'Seconds a digest run holds its lock (six hours).' ],
    'IARF_AFTER_RESPONSE_BUDGET_SECONDS' => [ 'group' => 'network', 'meaning' => 'Seconds of work the Network may do after the response has gone to the visitor.' ],
    'IARF_ACTIVITY_NOTIFICATION_MEDIA_RETRY_DELAY' => [ 'group' => 'network', 'meaning' => 'Delay before a notification that waits for media is tried again.' ],
    'IARF_ACTIVITY_NOTIFICATION_MEDIA_RETRY_LIMIT' => [ 'group' => 'network', 'meaning' => 'How many times a notification that waits for media is tried again.' ],
    'IARF_ACTIVITY_NOTIFICATION_OCCURRENCE_CONTEXT_VERSION' => [ 'group' => 'network', 'meaning' => 'Version number of the context stored with an activity notification.' ],
    'IARF_GROUP_NOTIFICATION_BATCH_SIZE' => [ 'group' => 'network', 'meaning' => 'Number of members one group notification batch reaches.' ],
    'IARF_MENTION_COHORT_BATCH_SIZE' => [ 'group' => 'network', 'meaning' => 'Number of members one mention notification batch reaches.' ],
    'IARF_CHAT_PUSH_AFTER_RESPONSE_DELAY' => [ 'group' => 'network', 'meaning' => 'Delay, after the response, before chat push notifications go out.' ],
    'IARF_CHAT_PUSH_BATCH_SIZE' => [ 'group' => 'network', 'meaning' => 'Number of chat push notifications sent in one batch.' ],
    'IARF_CHAT_PUSH_TIMEOUT_SECONDS' => [ 'group' => 'network', 'meaning' => 'Seconds a chat push request may take before it is given up.' ],
    'IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH' => [ 'group' => 'network', 'meaning' => 'Longest announcement text of a meeting.' ],
    'IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH' => [ 'group' => 'network', 'meaning' => 'Longest subject line of a meeting notification.' ],
    'IARF_NOTIFICATION_AUDIENCE_MAX_USERS' => [ 'group' => 'network', 'meaning' => 'Most members one notification audience may hold.' ],
    'IARF_NOTIFICATION_AUDIENCE_META_KEY' => [ 'group' => 'network', 'meaning' => 'Meta key that stores a notification audience.' ],
    'IARF_NOTIFICATION_BATCH_WATCHDOG_DELAY' => [ 'group' => 'network', 'meaning' => 'Delay, in seconds, before a stalled notification batch is checked again.' ],
    'IARF_NOTIFICATION_PREFERENCES_META_KEY' => [ 'group' => 'network', 'meaning' => 'User meta key of the member\'s notification preferences.' ],
    'IARF_NOTIFICATION_PREFERENCES_VERSION' => [ 'group' => 'network', 'meaning' => 'Version of the notification preferences format.' ],
    'IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META' => [ 'group' => 'network', 'meaning' => 'Post meta key of the earliest time a notification may go out.' ],
    'IARF_NOTIFICATION_PUBLICATION_QUIET_WINDOW' => [ 'group' => 'network', 'meaning' => 'Seconds a newly published post waits before its notifications go out.' ],
    'IARF_MENTION_REACHED_META_KEY' => [ 'group' => 'network', 'meaning' => 'Meta key of the members a post has already notified about mentions.' ],
    'IARF_ACTIVITY_ATTACHMENT_META' => [ 'group' => 'network', 'meaning' => 'Post meta key of the files attached to an activity post.' ],
    'IARF_ACTIVITY_ATTACHMENT_NAMES_META' => [ 'group' => 'network', 'meaning' => 'Post meta key of the display names of an activity post\'s attachments.' ],
    'IARF_ACTIVITY_ATTACHMENT_REFS_META' => [ 'group' => 'network', 'meaning' => 'Post meta key of the attachment references of an activity post.' ],
    'IARF_ACTIVITY_ATTACHMENT_REFS_CHECKED_META' => [ 'group' => 'network', 'meaning' => 'Post meta key of the time the attachment references of an activity post were last checked.' ],
    'IARF_ACTIVITY_INLINE_ATTACHMENT_META' => [ 'group' => 'network', 'meaning' => 'Post meta key of the attachments shown inline in an activity post.' ],
    'IARF_ACTIVITY_UPLOAD_PENDING_META' => [ 'group' => 'network', 'meaning' => 'Post meta key that marks an activity post whose upload is still pending.' ],
    'IARF_NETWORK_MEDIA_CLASSIFIED_META' => [ 'group' => 'network', 'meaning' => 'Post meta key of the time a media item was classified.' ],
    'IARF_NETWORK_MEDIA_GROUP_META' => [ 'group' => 'network', 'meaning' => 'Post meta key of the group a media item belongs to.' ],
    'IARF_NETWORK_MEDIA_OBJECT_META' => [ 'group' => 'network', 'meaning' => 'Post meta key of the media object an attachment refers to.' ],
    'IARF_NETWORK_MEDIA_OWNER_META' => [ 'group' => 'network', 'meaning' => 'Post meta key of the user who owns a media item.' ],
    'IARF_NETWORK_MEDIA_USAGE_META' => [ 'group' => 'network', 'meaning' => 'Post meta key of where a media item is used.' ],
    'IARF_NETWORK_MEDIA_VISIBILITY_META' => [ 'group' => 'network', 'meaning' => 'Post meta key of who may see a media item.' ],
];
