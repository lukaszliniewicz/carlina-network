# Settings

This page lists the IARF_ constants that the Network reads or defines, and the values a site sets through filters.
It is generated from the code by `php ops/build-settings-doc.php`: `ops/settings-doc-render.php` finds each constant and
where it is read, and `ops/settings-constants.php` says what it is for. `tests/settings_doc_contract_test.php` fails when
the code reads a constant that the page does not describe.

A site sets a constant in `wp-config.php`, above the line that loads WordPress, as `define( 'IARF_NAME', value );`.
A constant that is not set keeps the default in the table.

## Settings the site sets

| Constant | What it does | Default | Read in |
|---|---|---|---|
| `IARF_CALENDAR_ICS_UID_DOMAIN` | Domain in the UID of meetings and events exported as ICS files. | The host name of the site. | `inc/services/class-meetings-service.php` and 1 more |
| `IARF_CAL_CWEBP_BIN` | Path to the cwebp program, which converts calendar pictures to WebP. | Empty: the Network tries /usr/bin/cwebp, /usr/local/bin/cwebp and cwebp on the path. | `inc/modules/events/calendar/includes/class-iarf-cal-protected-media.php` |
| `IARF_CAL_DISABLE_PUBLIC_CACHE` | Set to true to stop the calendar caching public event data. | Off: public calendar data is cached. | `inc/modules/events/calendar/includes/class-iarf-cal-helpers.php` |
| `IARF_CAL_PROTECTED_MEDIA_DIR` | Folder that holds the protected copies of calendar event pictures. | The folder .iarf-calendar-media beside the WordPress folder. | `inc/modules/events/calendar/includes/class-iarf-cal-protected-media.php` and 1 more |
| `IARF_EMAIL_ALLOWED_FROM_DOMAINS` | Domains that sender and reply addresses and list IDs may use. When defined, it replaces the filter iarf_email_allowed_from_domains. | Empty: any domain is allowed. | `inc/notifications/email/class-email-identity-resolver.php` |
| `IARF_EMAIL_BRAND_OVERRIDE` | An array of brand values for e-mails (legal_name, postal_address, logo_url, support_email, preference_center_url). Its keys are placed over the saved brand values. When defined, it replaces the filter iarf_email_brand_override. | None: the saved brand values are used. | `inc/notifications/email/class-email-brand.php` and 1 more |
| `IARF_EMAIL_DEFAULT_FROM_ADDRESS` | Sender address of the default e-mail identity. Defining it keeps the sender address of an existing deployment. | wordpress@ followed by the host name of the site, when that name is valid; otherwise empty. | `inc/notifications/email/class-email-identity-resolver.php` and 1 more |
| `IARF_EMAIL_DEFAULT_REPLY_TO` | Fixed reply-to address of the default e-mail identity. | The sender address. | `inc/notifications/email/class-email-identity-resolver.php` and 1 more |
| `IARF_EMAIL_IDENTITY_OVERRIDES` | Overrides for sender identities, such as names and addresses. When defined, it replaces the filter iarf_email_identity_overrides. | None. | `inc/notifications/email/class-email-identity-resolver.php` and 1 more |
| `IARF_EMAIL_MESSAGE_ID_DOMAIN` | Host name in the Message-ID header of e-mails the Network sends. | The host name of the site. | `inc/notifications/delivery.php` |
| `IARF_EMAIL_PROVIDER_EVENTS_ENABLED` | Set to true to handle the delivery reports of the e-mail provider (bounces and complaints). | Off. | `inc/notifications/email/class-email-cli-command.php` and 1 more |
| `IARF_EMAIL_REPLY_ACCEPTED_DOMAINS` | Other domains whose reply addresses are still accepted. When defined, it replaces the filter iarf_email_reply_accepted_domains. | None. | `inc/notifications/email/class-email-reply-address.php` |
| `IARF_EMAIL_REPLY_CURRENT_DOMAIN` | Domain of new reply-by-e-mail addresses. Defining it switches reply-by-e-mail on for that domain. | Empty: reply-by-e-mail is off. | `inc/notifications/email/class-email-admin-controller.php` and 2 more |
| `IARF_EMAIL_SCHEMA_AUTO_BOOTSTRAP` | Set to true to let the Network create the e-mail tables on its own. It has no effect while IARF_EMAIL_SCHEMA_MANAGED is true. | Off. | `inc/notifications/email/class-email-schema.php` |
| `IARF_EMAIL_SCHEMA_MANAGED` | Set to true when the site manages the e-mail tables itself, with the CLI commands after its own backup. The Network then does not change those tables on its own. | Off. | `inc/notifications/email/class-email-schema.php` |
| `IARF_EMAIL_SETTINGS_OVERRIDE` | An array merged over the saved e-mail settings. When defined, it replaces the filter iarf_email_settings_override. | None: the saved settings are used. | `inc/notifications/email/class-email-identity-resolver.php` and 1 more |
| `IARF_EMAIL_UNSUBSCRIBE_ENABLED` | Set to false to leave the one-click unsubscribe headers and links out of optional e-mails. When defined, it takes precedence over the filter iarf_email_unsubscribe_enabled. | On (true). | `inc/notifications/email/class-email-subscription-service.php` |
| `IARF_GOOGLE_CLIENT_ID` | Google OAuth client ID for sign-in with Google. | Empty. Google sign-in is off until both Google constants are set and the saved Google sign-in setting (option iarf_google_identity_v1) is on. | `inc/identity/class-google-identity-configuration.php` |
| `IARF_MEETING_ICS_UID_PREFIX` | Prefix of the UID of meetings in ICS calendar files. It is lower-cased. | meeting | `inc/services/class-meetings-service.php` |
| `IARF_NETWORK_DELETE_DATA_ON_UNINSTALL` | Set to true to drop the plugin's tables when the plugin is deleted. Only the value true does it. | Off: the tables stay. Settings, uploaded files and BuddyPress content stay in any case. | `uninstall.php` |
| `IARF_NETWORK_MEDIA_ENCRYPTION_KEY_ID` | ID of the current media encryption key. It is sanitised as a WordPress key: lower-case letters, digits, underscores and hyphens. | With several keys, the first key of IARF_NETWORK_MEDIA_ENCRYPTION_KEYS; a single key without an ID is named configured. | `inc/services/class-media-encryption-keyring.php` |
| `IARF_NETWORK_MEDIA_PRIVATE_DIR` | Folder for the protected media originals. | The folder .iarf-network-media beside the WordPress folder (see docs/INSTALL.md). | `inc/services/class-local-private-storage-driver.php` and 2 more |
| `IARF_NETWORK_MEDIA_STORAGE_DRIVER` | Storage driver to use first for media: local_private or encrypted_local. When the named driver is unavailable, media storage reports an error and does not fall back. | Empty: the first available driver of local_private and encrypted_local. | `inc/services/class-media-storage-manager.php` |
| `IARF_NETWORK_MEDIA_WORK_DIR` | Folder for derivatives and staging work of protected media. | The folder .iarf-network-media-work beside the WordPress folder. | `inc/services/class-media-private-folder.php` and 1 more |
| `IARF_NETWORK_MEETING_STORAGE_DIR` | Folder for meeting files as they are uploaded. | The folder .iarf-network-meetings beside the WordPress folder. | `inc/services/class-media-private-folder.php` and 1 more |
| `IARF_NETWORK_SCHEMA_MANAGED` | Set to true when the site manages the Network's database tables itself. The Network then keeps the manual upgrade commands in charge and changes nothing by itself. | Off. | `inc/class-schema-installers.php` |
| `IARF_RESVG_PATH` | Path to the resvg program, which renders SVG pictures. The environment variable of the same name is used when this is empty. | Empty: resvg is looked up on the path, when the server allows the program to run. | `inc/services/class-network-media-svg-helper.php` |
| `IARF_SAFE_HTTP_EGRESS_PROXY` | Outgoing HTTP proxy for the requests the Network makes to other services. | None: requests are sent directly. | `inc/integrations/class-safe-http-client.php` |
| `IARF_SOCKET_REDIS_CHANNEL` | Redis channel that the Network publishes realtime events to. The relay must read the same channel (its REDIS_CHANNEL). Letters, digits, colons, underscores and hyphens, up to 128 characters. | Empty: nothing is published. | `inc/chat-core.php` |
| `IARF_SOCKET_REDIS_DATABASE` | Redis database number for the realtime events, from 0 to 15. | 0. | `inc/chat-core.php` |
| `IARF_SOCKET_REDIS_HOST` | Host name or address of the Redis server for the realtime events. | None: without a valid host the realtime relay is not used. | `inc/chat-core.php` |
| `IARF_SOCKET_REDIS_PORT` | Port of the Redis server for the realtime events. | 6379. | `inc/chat-core.php` |
| `IARF_SOCKET_REDIS_PUBLISH_USERNAME` | Redis ACL user name that publishes the realtime events. Letters, digits, underscores and hyphens, up to 64 characters. | None: without it the realtime relay is not used. | `inc/chat-core.php` |
| `IARF_SOCKET_STATUS_HASH` | Redis hash that holds each member's online status. The Network reads it. | iarf:user_statuses | `iarf-network.php` |
| `IARF_SOCKET_URL` | Address of the realtime relay (the Socket.IO server in socket-server/). | Empty: iarf_socket_url() returns an empty string. | `inc/security-core.php` |
| `IARF_TRUSTED_PROXIES` | Addresses or ranges of the reverse proxies whose forwarded client address (X-Forwarded-For) is trusted. A list, or a string separated by commas or spaces. | None: no forwarded address is trusted. | `inc/security/client-address.php` |
| `IARF_TRUSTEE_DRIVE_GROUP_ID` | ID of the group whose Google Drive folders the trustee search covers. When defined, it is the first choice of the filter iarf_network_trustee_drive_group_id. | 0: the group is found by its slug (see the filter iarf_network_trustee_drive_group_slugs). | `inc/services/class-search-provider-drive.php` |
| `IARF_VAPID_PUBLIC_KEY` | Public key of the key pair for web push notifications (VAPID). Web push needs both keys. | None: web push is not offered. | `inc/security-core.php` |
| `IARF_ZOOM_HOST_USER` | Zoom user who hosts the Network's meetings. When defined, it replaces the value saved in the option iarf_zoom_host_user. | None: the saved option is used, which is empty until it is set. | `inc/lms/services/class-zoom-service.php` |

## Secrets

The page never shows a value. Secrets are set in the same way as the settings above.
The secrets that the secret provider reads (its list is in `inc/integrations/class-secret-provider.php`) take two companions:
`NAME_NEXT` holds the next value while the secret is rotated, and `NAME_KEY_ID` and `NAME_NEXT_KEY_ID` name the key:
letters, digits and `_.:-`, up to 128 characters, by default the purpose, the environment type and the slot, joined by hyphens.
A value shorter than 32 bytes counts as not set. A feature that needs a secret the provider does not hold answers with the
error `integration_not_configured` (HTTP 503).

| Constant | What it is | Default | Read through the secret provider | Read in |
|---|---|---|---|---|
| `IARF_CLOUDFLARE_ACCESS_CLIENT_ID` | Cloudflare Access service token ID for the calls to Pandrator. Optional. | None. See IARF_SOCKET_JWT_SECRET. | yes, as `pandrator_access_client_id` | `inc/integrations/class-secret-provider.php` |
| `IARF_CLOUDFLARE_ACCESS_CLIENT_SECRET` | Cloudflare Access service token secret for the calls to Pandrator. Optional. | None. See IARF_SOCKET_JWT_SECRET. | yes, as `pandrator_access_client_secret` | `inc/integrations/class-secret-provider.php` |
| `IARF_DOCS_SYNC_SERVICE_SECRET` | Shared secret for the signed requests of the documentation sync service (the Docs Viewer plugin). | None. See IARF_SOCKET_JWT_SECRET. | yes, as `document_sync` | `inc/integrations/class-secret-provider.php` |
| `IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET` | Secret that signs the delivery reports the e-mail provider sends to the Network. | None. See IARF_SOCKET_JWT_SECRET. | yes, as `email_provider_event_ingress` | `inc/integrations/class-secret-provider.php` and 1 more |
| `IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET_NEXT` | The next value of IARF_EMAIL_PROVIDER_EVENT_INGRESS_SECRET, set while the secret is rotated. | None. | no | `inc/notifications/email/class-email-provider-event-controller.php` |
| `IARF_GOOGLE_CLIENT_SECRET` | Google OAuth client secret for sign-in with Google. | Empty. See IARF_GOOGLE_CLIENT_ID. | no | `inc/identity/class-google-identity-configuration.php` |
| `IARF_GROUP_CONTACTS_HMAC_KEY` | Key for the keyed hashes of suppressed group contact addresses. It stays outside the database. | A key derived from the AUTH_KEY salt of the site. Without either key, nothing can be suppressed. | no | `inc/contacts/class-group-contacts-suppression.php` |
| `IARF_INBOUND_EMAIL_SERVICE_SECRET` | Shared secret for signed requests from the inbound e-mail service (post by reply). | None. See IARF_SOCKET_JWT_SECRET. | yes, as `inbound_email_service` | `inc/api/class-messaging-controller.php` and 1 more |
| `IARF_MEETING_ICS_SECRET` | Secret that signs the links to meeting calendar (ICS) files. | None. See IARF_SOCKET_JWT_SECRET. | yes, as `meeting_ics` | `inc/integrations/class-secret-provider.php` and 1 more |
| `IARF_NETWORK_MEDIA_ENCRYPTION_KEY` | The key that encrypts protected media files: 32 bytes (XChaCha20-Poly1305), written as base64. Use IARF_NETWORK_MEDIA_ENCRYPTION_KEYS to keep several keys. | None. The Network then creates a key on first use and keeps it in the options table (iarf_network_media_encryption_keys). A key defined here is used in its place. | no | `inc/services/class-media-encryption-keyring.php` |
| `IARF_NETWORK_MEDIA_ENCRYPTION_KEYS` | Several media encryption keys, as an array from key ID to base64 key. The current key is the one named by IARF_NETWORK_MEDIA_ENCRYPTION_KEY_ID. | None. See IARF_NETWORK_MEDIA_ENCRYPTION_KEY. | no | `inc/services/class-media-encryption-keyring.php` |
| `IARF_PANDRATOR_TOKEN` | Token for the Pandrator audio service, used when the Network works with it. Optional. | None. See IARF_SOCKET_JWT_SECRET. | yes, as `pandrator_token` | `inc/integrations/class-secret-provider.php` |
| `IARF_SOCKET_EVENT_SECRET` | Shared secret that signs the events the Network sends to the relay. | None. See IARF_SOCKET_JWT_SECRET. | yes, as `socket_event` | `inc/integrations/class-secret-provider.php` |
| `IARF_SOCKET_JWT_SECRET` | Signing secret for the member tokens that the realtime relay accepts. | None: the feature that needs it answers that the integration is not configured. | yes, as `socket_jwt` | `inc/integrations/class-secret-provider.php` and 1 more |
| `IARF_SOCKET_REDIS_PUBLISH_PASSWORD` | Password of the Redis user that publishes the realtime events. | None: without it the realtime relay is not used. | yes, as `socket_redis_publish` | `inc/chat-core.php` and 1 more |
| `IARF_SOCKET_SERVICE_SECRET` | Shared secret for the relay's authorisation requests to the Network. | None. See IARF_SOCKET_JWT_SECRET. | yes, as `socket_authorize` | `inc/integrations/class-secret-provider.php` and 1 more |
| `IARF_VAPID_PRIVATE_KEY` | Private key of the key pair for web push notifications (VAPID). Web push needs both keys. | None: web push is not offered. | no | `inc/security-core.php` |
| `IARF_ZOOM_CLIENT_SECRET` | Client secret of the Zoom app that the Network uses for meetings. | None. See IARF_SOCKET_JWT_SECRET. | yes, as `zoom_client` | `inc/integrations/class-secret-provider.php` and 1 more |
| `IARF_ZOOM_WEBHOOK_SECRET` | Secret that checks the webhook calls Zoom sends to the Network. | None. See IARF_SOCKET_JWT_SECRET. | yes, as `zoom_webhook` | `inc/integrations/class-secret-provider.php` and 1 more |

## Values set by a filter

Some values are not constants. Each is one filter with a neutral default, listed in `inc/site-values.php`. The site sets its own
value by adding to the filter, in a must-use plugin or a plugin of its own. This table is taken from the comments of that file.

| Function | Used for | Filter | Default |
|---|---|---|---|
| `iarf_network_organisation_name()` | Course and event descriptions for search engines and link previews, and the issuer of certificates | `iarf_network_organisation_name` | The network's name |
| `iarf_network_legacy_redirects()` | The template redirect for legacy public pages | `iarf_network_legacy_redirects` | No redirects |
| `iarf_network_nonindexable_paths()` | The sitemap query and the robots meta flags of the theme's document | `iarf_network_nonindexable_paths` | None |
| `iarf_network_seo_title_overrides()` | The theme's SEO document for pages the site names itself | `iarf_network_seo_title_overrides` | None |
| `iarf_network_robots_text()` | The robots.txt response | `iarf_network_robots_text` | An empty string, which keeps WordPress's text, including the sitemap line that the core sitemaps add |
| `iarf_network_admin_bar_hidden_everywhere()` | The admin bar rule in app-chrome.php | `iarf_network_admin_bar_hidden_everywhere` | False, so WordPress decides on the site's ordinary pages |
| `iarf_network_signin_login_url()` | The sign-in dialog of the calendar, which opens it in a new tab and returns to the page it came from | `iarf_network_signin_login_url` | WordPress's login address, with the return address |
| `iarf_network_signin_register_url()` | The sign-in dialog of the calendar | `iarf_network_signin_register_url` | The Network's registration address |
| `iarf_network_membership_paragraphs()` | The sign-in dialog of the calendar | `iarf_network_membership_paragraphs` | None, which leaves the block out |
| `iarf_network_own_organiser_names()` | The structured data of public calendar events | `iarf_network_own_organiser_names` | The organisation's name and the network's short name |
| `iarf_network_article_review_address()` | The notice of a submitted article | `iarf_network_article_review_address` | The site's administration address (Settings, General) |
| `iarf_network_default_event_image_id()` | The calendar's event display and its settings screen | `iarf_network_default_event_image_id` | 0, which shows no picture |
| `iarf_network_approval_intro()` | The approval e-mail | `iarf_network_approval_intro` | None |
| `iarf_network_approval_guide_sentence()` | The approval e-mail | `iarf_network_approval_guide_sentence` | A neutral sentence about the Network |
| `iarf_network_certificate_title()` | The certificate renderer | `iarf_network_certificate_title` | The network's short name followed by "Learning Certificate" |
| `iarf_network_http_user_agent()` | The safe HTTP client | `iarf_network_http_user_agent` | The product name and the site's address |

## Constants the Network defines for itself

The site does not set these. They are listed because the code reads them.

| Constant | What it is | Defined in |
|---|---|---|
| `IARF_ACTIVITY_ATTACHMENT_META` | Post meta key of the files attached to an activity post. | `inc/activity-uploads.php` |
| `IARF_ACTIVITY_ATTACHMENT_NAMES_META` | Post meta key of the display names of an activity post's attachments. | `inc/activity-uploads.php` |
| `IARF_ACTIVITY_ATTACHMENT_REFS_CHECKED_META` | Post meta key of the time the attachment references of an activity post were last checked. | `inc/activity-uploads.php` |
| `IARF_ACTIVITY_ATTACHMENT_REFS_META` | Post meta key of the attachment references of an activity post. | `inc/activity-uploads.php` |
| `IARF_ACTIVITY_INLINE_ATTACHMENT_META` | Post meta key of the attachments shown inline in an activity post. | `inc/activity-uploads.php` |
| `IARF_ACTIVITY_NOTIFICATION_MEDIA_RETRY_DELAY` | Delay before a notification that waits for media is tried again. | `inc/notifications/handlers-activity.php` |
| `IARF_ACTIVITY_NOTIFICATION_MEDIA_RETRY_LIMIT` | How many times a notification that waits for media is tried again. | `inc/notifications/handlers-activity.php` |
| `IARF_ACTIVITY_NOTIFICATION_OCCURRENCE_CONTEXT_VERSION` | Version number of the context stored with an activity notification. | `inc/notifications/handlers-activity.php` |
| `IARF_ACTIVITY_POLLS_DB_VERSION` | Version of the polls tables, compared by the upgrade command. | `inc/polls-core.php` |
| `IARF_ACTIVITY_UPLOAD_PENDING_META` | Post meta key that marks an activity post whose upload is still pending. | `inc/activity-uploads.php` |
| `IARF_AFTER_RESPONSE_BUDGET_SECONDS` | Seconds of work the Network may do after the response has gone to the visitor. | `inc/notifications/after-response.php` |
| `IARF_ANALYTICS_DB_VERSION` | Version of the analytics tables, compared by the upgrade command. | `inc/analytics-core.php` |
| `IARF_CAL_NETWORK_MODULE` | Set to true when the calendar runs inside the Network. | `inc/modules/events/class-events-module.php` |
| `IARF_CAL_NETWORK_PLUGIN_FILE` | The Network's main plugin file, as the calendar module knows it. | `inc/modules/events/class-events-module.php` |
| `IARF_CAL_PLUGIN_DIR` | Folder of the calendar module's files. | `inc/modules/events/calendar/iarf-cal.php` |
| `IARF_CAL_PLUGIN_URL` | Address of the calendar module's files. | `inc/modules/events/calendar/iarf-cal.php` |
| `IARF_CAL_VERSION` | Version of the calendar module. | `inc/modules/events/calendar/iarf-cal.php` |
| `IARF_CHAT_DB_VERSION` | Version of the chat tables, compared by the upgrade command. | `inc/chat-core.php` |
| `IARF_CHAT_INSTALL_STARTED_OPTION` | Name of the option that records that the chat tables' installation has started. | `inc/chat-core.php` |
| `IARF_CHAT_PUSH_AFTER_RESPONSE_DELAY` | Delay, after the response, before chat push notifications go out. | `inc/notifications/handlers-chat.php` |
| `IARF_CHAT_PUSH_BATCH_SIZE` | Number of chat push notifications sent in one batch. | `inc/notifications/handlers-chat.php` |
| `IARF_CHAT_PUSH_TIMEOUT_SECONDS` | Seconds a chat push request may take before it is given up. | `inc/notifications/handlers-chat.php` |
| `IARF_DIGEST_BATCH_SIZE` | Number of members a digest run reads in one batch. | `inc/notifications/digests.php` |
| `IARF_DIGEST_CHUNK_TIME_BUDGET` | Seconds one chunk of a digest run may spend on members. The filter iarf_digest_chunk_time_budget can change it. | `inc/notifications/digests.php` |
| `IARF_DIGEST_RUN_LOCK_TTL` | Seconds a digest run holds its lock (six hours). | `inc/notifications/digests.php` |
| `IARF_DIGEST_SCHEDULE_VERSION` | Version of the digest schedule. | `inc/notifications/digests.php` |
| `IARF_EMAIL_REPLY_CAPABILITY_DB_VERSION` | Version of the reply-by-e-mail capability table, compared by the upgrade command. | `inc/integrations/class-email-reply-capability-store.php` |
| `IARF_GROUP_HIERARCHY_DB_VERSION` | Version of the group hierarchy tables, compared by the upgrade command. | `inc/group-hierarchy-core.php` |
| `IARF_GROUP_MEETINGS_DB_VERSION` | Version of the group meetings tables, compared by the upgrade command. | `inc/meetings-core.php` |
| `IARF_GROUP_NOTIFICATION_BATCH_SIZE` | Number of members one group notification batch reaches. | `inc/notifications/handlers-activity.php` |
| `IARF_LOCALE_V1_HOOKS` | Set once the interface locale hooks are added, so that they are not added twice. | `inc/appearance-v1/locale.php` |
| `IARF_MAIL_LOCALE_HOOKS` | Set once the mail locale hooks are added, so that they are not added twice. | `inc/notifications/class-mail-locale.php` |
| `IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH` | Longest announcement text of a meeting. | `inc/meetings-core.php` |
| `IARF_MEETING_NOTIFICATION_SUBJECT_MAX_LENGTH` | Longest subject line of a meeting notification. | `inc/meetings-core.php` |
| `IARF_MENTION_COHORT_BATCH_SIZE` | Number of members one mention notification batch reaches. | `inc/notifications/handlers-mentions.php` |
| `IARF_MENTION_REACHED_META_KEY` | Meta key of the members a post has already notified about mentions. | `inc/notifications/mention-audience.php` |
| `IARF_NETWORK_API` | Number of the extension API. A name listed in docs/EXTENDING.md keeps its meaning under the same number. | `iarf-network.php` |
| `IARF_NETWORK_MEDIA_CLASSIFIED_META` | Post meta key of the time a media item was classified. | `inc/activity-uploads.php` |
| `IARF_NETWORK_MEDIA_DB_VERSION` | Version of the media tables, compared by the upgrade command. | `inc/media-core.php` |
| `IARF_NETWORK_MEDIA_GROUP_META` | Post meta key of the group a media item belongs to. | `inc/activity-uploads.php` |
| `IARF_NETWORK_MEDIA_OBJECT_META` | Post meta key of the media object an attachment refers to. | `inc/activity-uploads.php` |
| `IARF_NETWORK_MEDIA_OWNER_META` | Post meta key of the user who owns a media item. | `inc/activity-uploads.php` |
| `IARF_NETWORK_MEDIA_USAGE_META` | Post meta key of where a media item is used. | `inc/activity-uploads.php` |
| `IARF_NETWORK_MEDIA_VISIBILITY_META` | Post meta key of who may see a media item. | `inc/activity-uploads.php` |
| `IARF_NETWORK_REWRITE_RULES_VERSION` | Version of the Network's address rules, compared with the stored version. | `inc/rewrites.php` |
| `IARF_NETWORK_VERSION` | The Network's version. It must match the Version line of the plugin header; the extension contract test checks it. | `iarf-network.php` |
| `IARF_NOTIFICATION_AUDIENCE_MAX_USERS` | Most members one notification audience may hold. | `inc/notifications/audience.php` |
| `IARF_NOTIFICATION_AUDIENCE_META_KEY` | Meta key that stores a notification audience. | `inc/notifications/audience.php` |
| `IARF_NOTIFICATION_BATCH_WATCHDOG_DELAY` | Delay, in seconds, before a stalled notification batch is checked again. | `inc/notifications/delivery.php` |
| `IARF_NOTIFICATION_DELIVERY_DB_VERSION` | Version of the notification delivery tables, compared by the upgrade command. | `inc/notifications/delivery.php` |
| `IARF_NOTIFICATION_PREFERENCES_META_KEY` | User meta key of the member's notification preferences. | `inc/notifications/preferences.php` |
| `IARF_NOTIFICATION_PREFERENCES_VERSION` | Version of the notification preferences format. | `inc/notifications/preferences.php` |
| `IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META` | Post meta key of the earliest time a notification may go out. | `inc/notifications/delivery.php` |
| `IARF_NOTIFICATION_PUBLICATION_QUIET_WINDOW` | Seconds a newly published post waits before its notifications go out. | `inc/notifications/delivery.php` |
| `IARF_TOPICS_INDEX_DB_VERSION` | Version of the topic index tables, compared by the upgrade command. | `inc/topic-index-core.php` |
| `IARF_TOPIC_ACCESS_DB_VERSION` | Version of the topic access tables, compared by the upgrade command. | `inc/topic-access-core.php` |
| `IARF_WEBHOOK_EVENT_DB_VERSION` | Version of the webhook event table, compared by the upgrade command. | `inc/integrations/class-webhook-event-store.php` |
